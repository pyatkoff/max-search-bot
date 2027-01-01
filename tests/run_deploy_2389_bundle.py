#!/usr/bin/env python3
"""Offline workflow test. Synthetic Git objects, no production transport or writes."""
import os
from pathlib import Path
import subprocess
import tempfile
import textwrap
import unittest

ROOT = Path(__file__).resolve().parents[1]
BASE = "7a940b2191567b1af2de146730dda169aa3cc231"
FAILED = "e4beb607975d2e49330b20fd5e108d0395e3e006"
APP = "/var/www/anytoour/data/www/app.anytoour.ru"


class Recovery(unittest.TestCase):
    def git(self, repo, *args, data=None):
        return subprocess.check_output(["git", "-C", str(repo), *args],
                                       input=data, text=True, env=self.env).strip()

    def fixture(self, repo, text, parent=""):
        blob = self.git(repo, "hash-object", "-w", "--stdin", data=text)
        tree = self.git(repo, "mktree", data=f"100644 blob {blob}\tversion\n")
        who = "test <test@example.invalid> 1000000000 +0000"
        body = f"tree {tree}\n" + (f"parent {parent}\n" if parent else "")
        body += f"author {who}\ncommitter {who}\n\n{text}\n"
        return self.git(repo, "hash-object", "-t", "commit", "-w", "--stdin", data=body)

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.app = self.root / "production"
        self.src = self.root / "runner"
        self.tools = self.src / "tools"
        binary = self.root / "bin"
        for folder in self.app, self.src, self.tools, binary:
            folder.mkdir()
        self.env = dict(PATH=f"{binary}:/usr/bin:/bin", GIT_CONFIG_GLOBAL="/dev/null",
                        GIT_CONFIG_NOSYSTEM="1", GIT_ALLOW_PROTOCOL="file", LC_ALL="C",
                        RUNNER_TEMP=str(self.root), DEPLOY_USER="test", DEPLOY_HOST="invalid",
                        TEST_APP=str(self.app), MODE="")
        for repo in self.app, self.src:
            self.git(repo, "init", "-q")
            self.base = self.fixture(repo, "installed")
            self.git(repo, "update-ref", "HEAD", self.base)
        self.git(self.app, "read-tree", "-u", "--reset", "HEAD")
        self.failed = self.fixture(self.src, "failed", self.base)
        self.next = self.fixture(self.src, "recovery", self.failed)
        self.git(self.src, "update-ref", "HEAD", self.next)
        self.env.update(EXPECTED_SHA=self.next, EXPECTED_CHECKOUT_SHA=self.base,
                        PREVIOUS_MAIN_SHA=self.failed)
        self.bundle = self.root / "production-deploy.bundle"
        self.uploaded = self.root / "uploaded"

        def redirect(text):
            return (text.replace(BASE, self.base).replace(FAILED, self.failed)
                    .replace(APP, str(self.app))
                    .replace("/tmp/max-search-production-", str(self.root / "bundle-")))

        workflow = redirect((ROOT / ".github/workflows/deploy.yml").read_text())

        def block(name):
            step = workflow.split("      - name: " + name + "\n", 1)[1].split("\n      - name:", 1)[0]
            self.assertIn("EXPECTED_CHECKOUT_SHA: ${{ steps.release_plan.outputs.expected_checkout_sha }}", step)
            self.assertIn("PREVIOUS_MAIN_SHA: ${{ github.event.before }}", step)
            return textwrap.dedent(step.split("        run: |\n", 1)[1])

        self.build = block("Build exact deployment bundle")
        self.sync = block("Sync canonical production checkout")
        helper = "tools/deploy_2389_bundle.sh"
        (self.src / helper).write_text(redirect((ROOT / helper).read_text()))
        (self.tools / "check_public_runtime_log_fence.sh").write_text("exit 0\n")
        (self.tools / "deploy_monitor_lock.sh").write_text("""
set -euo pipefail
exec 9< "$RUNNER_TEMP/production-deploy.bundle"
flock -x 9
if [[ "$MODE" == drift ]]; then echo changed > "$TEST_APP/.git/HEAD"; fi
""")
        (self.tools / "deploy_hotel_catalogue_guard.sh").write_text("""
deploy_hotel_catalogue_guard() { test -e /proc/$$/fd/9; }
""")
        (self.tools / "deploy_locked_migrations.sh").write_text("""
deploy_manager3_core_guard() {
  if [[ "$MODE" == late ]]; then echo changed > .git/HEAD; fi
  if [[ "$MODE" == wrong_fetch ]]; then cp .git/refs/heads/* .git/FETCH_HEAD; fi
  if [[ "$MODE" == shrinking ]]; then touch "$RUNNER_TEMP/low"; fi
  return 0
}
deploy_invalidate_writer_state() { touch "$RUNNER_TEMP/writer"; }
deploy_locked_migrations() { :; }
""")
        (self.tools / "run_deploy_sync.py").write_text(
            "import os,sys\nos.execl('/bin/bash','bash',sys.argv[1])\n")
        for name, script in {
            "ssh-keyscan": 'echo "test host"',
            "ssh-keygen": 'cat >/dev/null; echo "256 $(if [[ $MODE == wrong_key ]]; then echo wrong; else echo SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0; fi)"',
            "ssh": '[[ "$*" == *StrictHostKeyChecking=yes* ]]; test "${!#}" = "bash -se"\nexec bash -se',
            "php": "exit 0",
            "scp": """
touch "$RUNNER_TEMP/uploaded"
remote="${!#}"
cp "$RUNNER_TEMP/production-deploy.bundle" "${remote#*:}"
if [[ "$MODE" == corrupt ]]; then printf x >> "${remote#*:}"; fi
""",
            "df": """
space=500000
if [[ "$MODE" == low || -e "$RUNNER_TEMP/low" ]]; then space=73728; fi
if [[ "$MODE" == inodes && "$1" == -Pi ]]; then space=2; fi
echo header
echo "test 10 5 $space 50% /"
""",
        }.items():
            stub = binary / name
            stub.write_text("#!/bin/bash\nset -eu\n" + script + "\n")
            stub.chmod(0o700)

    def step(self, script, ok=True, **extra):
        run = subprocess.run(["bash", "-c", script], cwd=self.src,
                             env={**self.env, **extra}, capture_output=True, text=True, timeout=15)
        self.assertEqual(run.returncode == 0, ok, run.stderr + run.stdout)

    def test_exact_delta_reaches_real_checkout(self):
        self.step(self.build)
        self.assertEqual(self.git(self.app, "bundle", "list-heads", self.bundle), self.next + " HEAD")
        self.assertFalse((self.app / ".git/objects" / self.next[:2] / self.next[2:]).exists())
        self.step(self.sync)
        self.assertEqual(self.git(self.app, "rev-parse", "FETCH_HEAD"), self.next)
        self.assertEqual(self.git(self.app, "rev-parse", "HEAD"), self.next)
        self.assertEqual((self.app / "version").read_text(), "recovery")
        self.assertTrue((self.root / "writer").exists())

    def test_invalid_inputs_never_upload(self):
        for bad in (dict(EXPECTED_CHECKOUT_SHA=""), dict(PREVIOUS_MAIN_SHA=""),
                    dict(EXPECTED_SHA=self.failed)):
            self.step(self.build, False, **bad)
            self.assertFalse(self.bundle.exists())
        self.step(self.build)
        for mode in ("low", "inodes", "wrong_key"):
            self.step(self.sync, False, MODE=mode)
        self.step(self.sync, False, EXPECTED_CHECKOUT_SHA="")
        self.step(self.sync, False, PREVIOUS_MAIN_SHA="")
        self.assertFalse(self.uploaded.exists())

    def test_full_path_unchanged_but_recovery_rejects_full_bundle(self):
        self.step(self.build, PREVIOUS_MAIN_SHA="0" * 40, EXPECTED_CHECKOUT_SHA="")
        self.assertEqual(self.bundle.read_bytes().splitlines()[1], (self.next + " HEAD").encode())
        self.step(self.sync, False)
        self.assertFalse(self.uploaded.exists())

    def after_upload_failure(self, mode):
        self.step(self.build)
        self.step(self.sync, False, MODE=mode)
        self.assertTrue(self.uploaded.exists())
        self.assertFalse((self.root / "writer").exists())
        self.assertEqual((self.app / "version").read_text(), "installed")

    def test_locked_drift(self):
        self.after_upload_failure("drift")

    def test_corrupt_transfer(self):
        self.after_upload_failure("corrupt")

    def test_late_drift(self):
        self.after_upload_failure("late")

    def test_fetched_wrong_head(self):
        self.after_upload_failure("wrong_fetch")

    def test_space_lost_before_switch(self):
        self.after_upload_failure("shrinking")


if __name__ == "__main__":
    unittest.main()
