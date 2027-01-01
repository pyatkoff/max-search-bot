#!/usr/bin/env python3
"""Native flock regressions using private fixtures; no SSH or production access."""

import fcntl
import hashlib
import json
import os
from pathlib import Path
import shlex
import subprocess
import sys
import tempfile
import time
import unittest


ROOT = Path(__file__).resolve().parents[1]
GUARD = (ROOT / "tools/deploy_monitor_lock.sh").read_text()
JOURNAL_BINDING = "deploy_monitor_journal=/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl"
WAIT_BINDING = "deploy_monitor_wait_seconds=2100"


class DeployMonitorLockRegression(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix="deploy-monitor-lock-")
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.journal = self.root / "monitor.jsonl"
        self.original = b'{"pending":{"status":"requires_reconciliation"}}\n'
        self.journal.write_bytes(self.original)
        self.sequence = 0

    def guard(self, journal=None, wait=10):
        # Bind only the fixed test fixture; production has no bypass/path override.
        self.assertEqual(GUARD.count(JOURNAL_BINDING), 1)
        self.assertEqual(GUARD.count(WAIT_BINDING), 1)
        return GUARD.replace(
            JOURNAL_BINDING,
            "deploy_monitor_journal=" + shlex.quote(str(journal or self.journal)),
        ).replace(WAIT_BINDING, "deploy_monitor_wait_seconds=" + str(wait))

    def start(self, script, *, cwd=None, env=None):
        self.sequence += 1
        script_file = self.root / ("script-%s.sh" % self.sequence)
        output_file = self.root / ("output-%s.log" % self.sequence)
        script_file.write_text(script)
        with script_file.open("rb") as source, output_file.open("wb") as output:
            process = subprocess.Popen(
                ["bash", "-s"], stdin=source, stdout=output,
                stderr=subprocess.STDOUT, cwd=cwd, env=env,
            )

        def stop():
            if process.poll() is None:
                process.terminate()
                try:
                    process.wait(timeout=2)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=2)

        self.addCleanup(stop)
        return process, output_file

    def wait_for(self, predicate, output):
        deadline = time.monotonic() + 5
        while not predicate():
            if time.monotonic() >= deadline:
                self.fail("fixture did not reach expected state: " + output.read_text())
            time.sleep(0.01)

    def finish(self, process, output, expected=0):
        self.assertEqual(process.wait(timeout=5), expected, output.read_text())

    def assert_locked(self, journal=None):
        with (journal or self.journal).open("rb") as contender:
            with self.assertRaises(BlockingIOError):
                fcntl.flock(contender, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def assert_unlocked(self):
        with self.journal.open("rb") as contender:
            fcntl.flock(contender, fcntl.LOCK_EX | fcntl.LOCK_NB)
            fcntl.flock(contender, fcntl.LOCK_UN)

    def test_waits_for_monitor_and_preserves_pending_journal(self):
        marker = self.root / "checkout-mutated"
        inode = self.journal.stat().st_ino
        with self.journal.open("rb") as monitor:
            fcntl.flock(monitor, fcntl.LOCK_EX)
            process, output = self.start(self.guard() + "\n: > " + shlex.quote(str(marker)))
            self.wait_for(lambda: "lock=waiting" in output.read_text(), output)
            self.assertFalse(marker.exists())
            self.assertIsNone(process.poll())
            fcntl.flock(monitor, fcntl.LOCK_UN)
            self.finish(process, output)
        self.assertTrue(marker.exists())
        self.assertEqual(self.journal.read_bytes(), self.original)
        self.assertEqual(self.journal.stat().st_ino, inode)
        self.assert_unlocked()

    def test_lock_covers_body_and_nonzero_exit_releases_it(self):
        entered, release = self.root / "entered", self.root / "release"
        body = "\n: > %s\nfor ((n=0; n<500; n++)); do\n  [[ -e %s ]] && exit 23\n  sleep 0.01\ndone\nexit 24\n" % (
            shlex.quote(str(entered)), shlex.quote(str(release)),
        )
        process, output = self.start(self.guard() + body)
        self.wait_for(entered.exists, output)
        self.assert_locked()
        release.touch()
        self.finish(process, output, 23)
        self.assert_unlocked()
        self.assertEqual(self.journal.read_bytes(), self.original)

    def test_timeout_has_no_checkout_write_and_does_not_interrupt_monitor(self):
        marker = self.root / "checkout-mutated"
        with self.journal.open("rb") as monitor:
            fcntl.flock(monitor, fcntl.LOCK_EX)
            process, output = self.start(self.guard(wait=1) + "\n: > " + shlex.quote(str(marker)))
            self.finish(process, output, 75)
            self.assertFalse(marker.exists())
            self.assert_locked()
        self.assertEqual(self.journal.read_bytes(), self.original)
        self.assert_unlocked()

    def test_replaced_inode_while_waiting_refuses_checkout_change(self):
        marker = self.root / "checkout-mutated"
        with self.journal.open("rb") as monitor:
            fcntl.flock(monitor, fcntl.LOCK_EX)
            process, output = self.start(self.guard() + "\n: > " + shlex.quote(str(marker)))
            self.wait_for(lambda: "lock=waiting" in output.read_text(), output)
            old_journal = self.root / "old-journal.jsonl"
            self.journal.rename(old_journal)
            self.journal.write_bytes(b"replacement\n")
            fcntl.flock(monitor, fcntl.LOCK_UN)
            self.finish(process, output, 1)
        self.assertFalse(marker.exists())
        self.assertIn("journal inode changed", output.read_text())
        self.assertEqual(old_journal.read_bytes(), self.original)
        self.assertEqual(self.journal.read_bytes(), b"replacement\n")

    def test_missing_or_unsafe_journal_fails_without_creating_it(self):
        missing = self.root / "missing"
        symlink = self.root / "symlink"
        symlink.symlink_to(self.journal)
        directory = self.root / "directory"
        directory.mkdir()
        fifo = self.root / "fifo"
        os.mkfifo(fifo)
        for candidate in (missing, symlink, directory, fifo):
            with self.subTest(candidate=candidate.name):
                marker = self.root / ("checkout-" + candidate.name)
                process, output = self.start(self.guard(candidate) + "\n: > " + shlex.quote(str(marker)))
                self.finish(process, output, 1)
                self.assertFalse(marker.exists())
        self.assertFalse(missing.exists())
        self.assertEqual(self.journal.read_bytes(), self.original)

    def test_real_sync_scripts_hold_locks_through_checkout_and_migration_proof(self):
        # Execute each unchanged workflow run block with local fake transports and
        # Git/PHP/curl commands. This catches acquiring the guard in a child shell,
        # sending it after reset, or breaking the remote script's quoting.
        for workflow, step, next_step, bundle_prefix, case in (
            ("deploy.yml", "Sync canonical production checkout", "Apply database migrations", "max-search-production", "clean"),
            ("deploy.yml", "Sync canonical production checkout", "Apply database migrations", "max-search-production", "fence_denied"),
            ("deploy.yml", "Sync canonical production checkout", "Apply database migrations", "max-search-production", "pending"),
            ("deploy-standby.yml", "Sync standby checkout", "Normalize standby runtime configuration", "max-search-bot", "clean"),
        ):
            with self.subTest(workflow=workflow, case=case):
                work = self.root / (workflow + "-" + case)
                work.mkdir()
                (work / "tools").mkdir()
                (work / "tools/deploy_monitor_lock.sh").write_text(self.guard())
                if workflow == "deploy.yml":
                    catalogue_guard = (ROOT / "tools/deploy_hotel_catalogue_guard.sh").read_bytes()
                    (work / "tools/deploy_hotel_catalogue_guard.sh").write_bytes(catalogue_guard)
                    private_logs = work.parent / "max-search-bot-private-logs"
                    private_logs.mkdir(exist_ok=True)
                    writer_state = private_logs / "app-writer-state.json"
                    writer_state.write_text("predecessor")
                    runner = (ROOT / "tools/run_deploy_sync.py").read_bytes()
                    (work / "tools/run_deploy_sync.py").write_bytes(runner)
                    migrations = (ROOT / "tools/deploy_locked_migrations.sh").read_text()
                    (work / "tools/deploy_locked_migrations.sh").write_text(
                        migrations.replace("/usr/bin/php ", "php ")
                    )
                fence = (ROOT / "tools/check_public_runtime_log_fence.sh").read_bytes()
                (work / "tools/check_public_runtime_log_fence.sh").write_bytes(fence)
                binary = work / "bin"
                binary.mkdir()
                entered, release = work / "reset-entered", work / "reset-release"
                migrations_entered = work / "migrations-entered"
                status_entered, status_release = work / "status-entered", work / "status-release"
                state_entered, state_release = work / "seal-entered", work / "seal-release"
                stubs = {
                    "ssh": 'if [[ "${@: -1}" == bash\\ -c* ]]; then exec bash -c "${@: -1}"; fi\nexec bash -s\n',
                    "scp": "exit 0\n",
                    "php": (
                        'case "$1:${2:-}" in\n'
                        '  tools/conversation_db.php:migrate) : > "$FIXTURE_MIGRATIONS" ;;\n'
                        '  tools/conversation_db.php:migration-status)\n'
                        '    [[ "$3" == --require-clean ]]\n'
                        '    : > "$FIXTURE_STATUS"\n'
                        '    for ((n=0; n<500; n++)); do\n'
                        '      if [[ -e "$FIXTURE_STATUS_RELEASE" ]]; then\n'
                        '        [[ "$FIXTURE_CASE" != pending ]]\n'
                        '        printf "PENDING: 0\\nCHECKSUM_MISMATCH: 0\\n"\n'
                        '        exit 0\n'
                        '      fi\n'
                        '      sleep 0.01\n'
                        '    done\n'
                        '    exit 24 ;;\n'
                        'esac\n'
                    ),
                    "curl": 'if [[ "$FIXTURE_CASE" == fence_denied ]]; then printf 200; else printf 403; fi\n',
                    "python3": (
                        'if [[ "$*" != "-B tools/deploy_app_writer_state.py $EXPECTED_SHA" ]]; then\n'
                        f'  exec {shlex.quote(sys.executable)} "$@"\n'
                        'fi\n'
                        "[[ \"$(cat)\" == $'PENDING: 0\\nCHECKSUM_MISMATCH: 0' ]]\n"
                        ': > "$FIXTURE_STATE_ENTERED"\n'
                        'for ((n=0; n<500; n++)); do\n'
                        '  if [[ -e "$FIXTURE_STATE_RELEASE" ]]; then\n'
                        '    printf "%s\\n" "$EXPECTED_SHA" > "$FIXTURE_WRITER_STATE"\n'
                        '    exit 0\n'
                        '  fi\n'
                        '  sleep 0.01\n'
                        'done\n'
                        'exit 24\n'
                    ),
                    "git": (
                        'case "$1" in\n'
                        '  diff|fetch|cat-file) exit 0 ;;\n'
                        '  rev-parse) printf "%s\\n" "$EXPECTED_SHA" ;;\n'
                        '  reset) : > "$FIXTURE_ENTERED"\n'
                        '    for ((n=0; n<500; n++)); do\n'
                        '      [[ -e "$FIXTURE_RELEASE" ]] && exit 0\n'
                        '      sleep 0.01\n'
                        '    done\n'
                        '    exit 24 ;;\n'
                        '  *) exit 25 ;;\n'
                        'esac\n'
                    ),
                }
                for name, content in stubs.items():
                    target = binary / name
                    target.write_text("#!/usr/bin/env bash\nset -euo pipefail\n" + content)
                    target.chmod(0o700)
                text = (ROOT / ".github/workflows" / workflow).read_text()
                block = text.split("      - name: " + step, 1)[1].split("      - name: " + next_step, 1)[0]
                if workflow == "deploy.yml":
                    self.assertIn("checkout_deadline=$(( $(date +%s) + 45 * 60 ))", block)
                    self.assertNotIn("timeout-minutes: 45", block)
                else:
                    self.assertIn("timeout-minutes: 45", block)
                self.assertIn("ServerAliveInterval=15", block)
                self.assertIn("ServerAliveCountMax=4", block)
                script = "\n".join(line[10:] for line in block.split("        run: |\n", 1)[1].splitlines())
                script = script.replace("/var/www/anytoour/data/www/app.anytoour.ru", str(work))
                script = script.replace("/tmp/" + bundle_prefix, str(work / bundle_prefix))
                environment = dict(os.environ, PATH=str(binary) + os.pathsep + os.environ["PATH"],
                    RUNNER_TEMP=str(work), EXPECTED_SHA="1" * 40,
                    DEPLOY_USER="fixture", DEPLOY_HOST="fixture",
                    STANDBY_DEPLOY_USER="fixture", STANDBY_DEPLOY_HOST="fixture",
                    FIXTURE_ENTERED=str(entered), FIXTURE_RELEASE=str(release),
                    FIXTURE_MIGRATIONS=str(migrations_entered), FIXTURE_STATUS=str(status_entered),
                    FIXTURE_STATUS_RELEASE=str(status_release), FIXTURE_CASE=case,
                    FIXTURE_STATE_ENTERED=str(state_entered), FIXTURE_STATE_RELEASE=str(state_release),
                    FIXTURE_WRITER_STATE=str(work.parent / "max-search-bot-private-logs/app-writer-state.json"))
                with self.journal.open("rb") as monitor:
                    fcntl.flock(monitor, fcntl.LOCK_EX)
                    process, output = self.start(script, cwd=work, env=environment)
                    self.wait_for(lambda: "lock=waiting" in output.read_text(), output)
                    self.assertFalse(entered.exists())
                    fcntl.flock(monitor, fcntl.LOCK_UN)
                    self.wait_for(entered.exists, output)
                    self.assert_locked()
                    if workflow == "deploy.yml":
                        catalogue_lock = work.parent / "max-search-bot-private-logs/hotel-catalogue-releases/operation.lock"
                        self.assert_locked(catalogue_lock)
                        self.assertFalse(writer_state.exists())
                    release.touch()
                    if workflow == "deploy.yml" and case != "fence_denied":
                        self.wait_for(status_entered.exists, output)
                        self.assertTrue(migrations_entered.exists())
                        self.assert_locked()
                        self.assert_locked(catalogue_lock)
                        status_release.touch()
                    if workflow == "deploy.yml" and case == "clean":
                        self.wait_for(state_entered.exists, output)
                        self.assertFalse(writer_state.exists())
                        self.assert_locked()
                        self.assert_locked(catalogue_lock)
                        state_release.touch()
                    self.finish(process, output, 0 if case == "clean" else 1)
                if workflow == "deploy.yml":
                    receipt = work / "locked-migrations.receipt"
                    if case == "clean":
                        self.assertEqual(receipt.read_text(), "app_migration_pending_zero=" + "1" * 40 + "\n")
                        self.assertEqual(writer_state.read_text(), "1" * 40 + "\n")
                    else:
                        self.assertFalse(receipt.exists())
                        self.assertFalse(writer_state.exists())
                        self.assertFalse(state_entered.exists())
                    if case == "fence_denied":
                        self.assertFalse(migrations_entered.exists())
                        self.assertFalse(status_entered.exists())
                    with catalogue_lock.open("rb") as contender:
                        fcntl.flock(contender, fcntl.LOCK_EX | fcntl.LOCK_NB)
                self.assert_unlocked()
                self.assertEqual(self.journal.read_bytes(), self.original)


    def test_feed_checkout_and_telegram_rollback_preserve_untracked_exports(self):
        app = self.root / "app"
        app.mkdir()
        (self.root / "max-search-bot-private-logs").mkdir()
        guard = ROOT / "tools/deploy_hotel_catalogue_guard.sh"
        service, endpoint, rule = "services/HotelOfferFeed.php", "feed/hotel-offers.php", "feed/.htaccess"
        helper, data = "services/Max190FeedSupplement.php", "resources/max190-feed-supplement.json"
        (app / "resources").mkdir()
        rule_bytes = (b"# Install last and only in an otherwise unconfigured feed directory.\n"
                      b"RewriteEngine On\nRewriteRule ^hotel-posts-(?:max|all)\\.xml$ hotel-offers.php [END]\n")
        telegram_rule = rule_bytes.replace(b"max|all", b"max|all|telegram")
        installed_rule = (ROOT / rule).read_bytes()
        self.assertIn(installed_rule, (rule_bytes, telegram_rule))

        def git(*args):
            return subprocess.check_output(["git", *args], cwd=app, text=True).strip()

        def commit():
            git("-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid", "commit", "-qm", "test")
            return git("rev-parse", "HEAD")

        git("init", "-q", "--object-format=sha1")
        (app / "services").mkdir()
        (app / "services/baseline.php").write_bytes(b"baseline")
        (app / "resources/baseline.json").write_bytes(b"{}")
        git("add", "services", "resources")
        original = commit()
        (app / "feed").mkdir()
        exports = {app / f"feed/hotel-posts-{name}.xml": name.encode() for name in ("max", "all", "telegram")}
        for path, body in exports.items():
            path.write_bytes(body)
        # A shallow CI checkout only contains one release. Keep its actual
        # files and exact guard pins. Substitute fixture hashes solely for
        # the unavailable historical pair (or the next pair on rollback).
        code = guard.read_text()
        guard = self.root / "catalogue-guard.sh"
        releases = {
            rule_bytes: {endpoint: "57ef1220ab3d95b93057940b913cbe73dead14e4",
                         service: "613de1409612b98fafdfa66cb14029ee8d633786"},
            telegram_rule: {endpoint: "5d85635a6143c1a47e000275c25b0b1816e2d948",
                            service: "ffd0b089e450994bdda968f471bdb9b669135b14"},
        }

        def pair(version):
            nonlocal code
            for name, pin in releases[version].items():
                self.assertEqual(code.count(pin), 1)
                if installed_rule == version and version != telegram_rule:
                    (app / name).write_bytes((ROOT / name).read_bytes())
                    self.assertEqual(git("hash-object", name), pin)
                else:
                    (app / name).write_bytes(b"fixture " + version + name.encode())
                    code = code.replace(pin, git("hash-object", name))

        pair(rule_bytes)
        git("add", service, endpoint)
        prepared = commit()
        (app / rule).write_bytes(rule_bytes)
        git("add", rule)
        active = commit()
        pair(telegram_rule)
        guard.write_text(code)
        git("add", service, endpoint)
        mixed = commit()
        (app / rule).write_bytes(telegram_rule)
        git("add", rule)
        telegram = commit()
        (app / service).write_bytes(b"fixture prior READY renderer")
        code = code.replace("69e4718544ae88d4cd983dfdf1c3a18dceda4da1", git("hash-object", service))
        guard.write_text(code)
        git("add", service)
        ready = commit()
        (app / service).write_bytes(b"fixture prior exclusions renderer")
        code = code.replace("79af9d83d01873f7d25c3cdb95dc6f0f1fa2931d", git("hash-object", service))
        guard.write_text(code)
        git("add", service)
        excluded = commit()
        (app / service).write_bytes(b"fixture prior Telegram originals renderer")
        code = code.replace("334c8c1e9d208a2ad818ee2b3485531bd9e23dbf", git("hash-object", service))
        guard.write_text(code)
        git("add", service)
        originals = commit()
        (app / service).write_bytes(b"fixture prior five-pause renderer")
        code = code.replace("296754eca584e433489a1193f6f377432ed349b3", git("hash-object", service))
        guard.write_text(code)
        git("add", service)
        paused = commit()
        (app / service).write_bytes(b"fixture prior 47-exclusion renderer")
        code = code.replace("f759043d998df4662cef68563617f74c11325b85", git("hash-object", service))
        guard.write_text(code)
        git("add", service)
        removed47 = commit()
        (app / service).write_bytes(b"fixture prior 22-originals renderer")
        code = code.replace("77c4158f4e906c23b1af3a7e26edd7e9f5d75d3d", git("hash-object", service))
        guard.write_text(code)
        git("add", service)
        recovered = commit()
        for path in (endpoint, service, helper, data):
            (app / path).write_bytes((ROOT / path).read_bytes())
        (app / service).write_bytes(b"fixture prior expanded renderer")
        code = code.replace("0b89cbd762f37caf59490bac2fa75c9d766b891a", git("hash-object", service))
        guard.write_text(code)
        git("add", endpoint, service, helper)
        partial = commit()
        git("add", data)
        expanded = commit()
        (app / service).write_bytes(b"fixture prior priced-only renderer")
        code = code.replace("5125107b6c92d921487d3613d1254f41b1642afd", git("hash-object", service))
        guard.write_text(code)
        git("add", service)
        priced = commit()
        (app / service).write_bytes((ROOT / service).read_bytes())
        git("add", service)
        archived = commit()
        (app / data).write_bytes(b"unapproved dataset")
        git("add", data)
        corrupt = commit()
        (app / data).write_bytes((ROOT / data).read_bytes())
        git("add", data)
        (app / "other").write_bytes(b"unrelated")
        git("add", "other")
        next_release = commit()
        (app / rule).write_bytes(b"unknown\n")
        git("add", rule)
        altered = commit()
        git("checkout", "-q", "--detach", telegram)
        git("add", "-f", "feed/hotel-posts-telegram.xml")
        tracked = commit()
        git("checkout", "-q", "--detach", original)
        for path, body in exports.items():
            path.write_bytes(body)
        script = self.guard() + '\nsource "$1"\ndeploy_hotel_catalogue_guard "$PWD" "$2"\ngit checkout -q --detach "$2"\n'

        def release(target, allow):
            before = git("rev-parse", "HEAD")
            result = subprocess.run(["bash", "-c", script, "test", guard, target],
                                    cwd=app, text=True, capture_output=True, timeout=5)
            self.assertEqual(result.returncode == 0, allow, result.stdout + result.stderr)
            if not allow:
                self.assertIn("hotel_feed_guard=refused", result.stderr)
            self.assertEqual(git("rev-parse", "HEAD"), target if allow else before)
            for path, body in exports.items():
                self.assertEqual(path.read_bytes(), body)

        release(active, False)
        release(telegram, False)
        for name in (endpoint, service, rule):
            path = app / name
            path.write_bytes(b"existing file")
            release(prepared, False)
            self.assertEqual(path.read_bytes(), b"existing file")
            path.unlink()
            path.symlink_to("missing")
            release(prepared, False)
            self.assertTrue(path.is_symlink())
            path.unlink()
        (app / "feed").rename(app / "original-feed")
        (app / "feed").symlink_to("original-feed")
        release(prepared, False)
        (app / "feed").unlink()
        (app / "original-feed").rename(app / "feed")
        release(prepared, True)
        (app / rule).write_bytes(b"new local rule")
        release(active, False)
        (app / rule).unlink()
        release(telegram, False)
        release(active, True)
        release(mixed, False)
        release(tracked, False)
        tg = app / "feed/hotel-posts-telegram.xml"
        body = exports.pop(tg)
        tg.unlink()
        release(telegram, False)
        tg.symlink_to("hotel-posts-max.xml")
        release(telegram, False)
        self.assertTrue(tg.is_symlink())
        tg.unlink()
        tg.touch()
        release(telegram, False)
        tg.write_bytes(body)
        exports[tg] = body
        release(ready, False)
        release(telegram, True)
        release(ready, True)
        release(originals, False)
        release(excluded, True)
        release(paused, False)
        release(originals, True)
        body = exports.pop(tg)
        tg.unlink()
        release(paused, False)
        tg.write_bytes(body)
        exports[tg] = body
        release(paused, True)
        release(recovered, False)
        release(removed47, True)
        body = exports.pop(tg)
        tg.unlink()
        release(recovered, False)
        tg.write_bytes(body)
        exports[tg] = body
        release(expanded, False)
        release(recovered, True)
        for name in (data, helper):
            path = app / name
            path.write_bytes(b"untracked")
            release(expanded, False)
            self.assertEqual(path.read_bytes(), b"untracked")
            path.unlink()
        release(partial, False)
        release(corrupt, False)
        release(priced, False)
        release(expanded, True)
        release(archived, False)
        body = exports.pop(tg)
        tg.unlink()
        release(priced, False)
        tg.write_bytes(body)
        exports[tg] = body
        release(priced, True)
        body = exports.pop(tg)
        tg.unlink()
        release(archived, False)
        tg.write_bytes(body)
        exports[tg] = body
        release(archived, True)
        release(expanded, False)
        for name in (data, helper):
            path = app / name
            path.write_bytes(b"drift")
            release(priced, False)
            path.write_bytes((ROOT / name).read_bytes())
        release(next_release, True)
        release(corrupt, False)
        release(partial, False)
        release(removed47, False)
        release(recovered, False)
        release(priced, True)
        release(expanded, True)
        release(recovered, True)
        for target in (tracked, mixed, altered, original, prepared):
            release(target, False)
        for name in (service, endpoint, rule):
            path = app / name
            original_bytes = path.read_bytes()
            path.write_bytes(b"uncommitted change")
            release(active, False)
            self.assertEqual(path.read_bytes(), b"uncommitted change")
            path.write_bytes(original_bytes)
        release(ready, False)
        release(excluded, False)
        release(originals, False)
        release(paused, False)
        release(removed47, True)
        release(paused, True)
        release(originals, True)
        release(excluded, True)
        release(ready, True)
        release(telegram, True)
        release(active, True)
        release(original, False)
        release(prepared, True)
        release(original, True)

    def test_writer_state_seals_exact_installed_bytes(self):
        app = self.root / "app"
        app.mkdir()
        private_logs = self.root / "max-search-bot-private-logs"
        private_logs.mkdir()
        state = private_logs / "app-writer-state.json"
        files = {}
        for folder in ("config", "integrations", "migrations", "services", "tools"):
            dependency = app / folder / "dependency"
            dependency.parent.mkdir()
            dependency.write_text(folder)
            files[f"{folder}/dependency"] = hashlib.sha256(folder.encode()).hexdigest()
        feed_reader = app / "hotel-posts-telegram-main19.php"
        feed_code = b"<?php /* fixture feed reader */"
        feed_reader.write_bytes(feed_code)
        files[feed_reader.name] = hashlib.sha256(feed_code).hexdigest()
        (app / "config.php").write_bytes(b"fixture local configuration")
        subprocess.run(["git", "init", "-q"], cwd=app, check=True)
        subprocess.run(["git", "add", "."], cwd=app, check=True)
        subprocess.run(["git", "-c", "user.name=Fixture", "-c", "user.email=fixture@example.invalid",
                        "commit", "-qm", "dependencies"], cwd=app, check=True)
        sha = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=app, text=True).strip()

        def run(expected_sha, schema="PENDING: 0\nCHECKSUM_MISMATCH: 0\n"):
            return subprocess.run([sys.executable, "-B", str(ROOT / "tools/deploy_app_writer_state.py"), expected_sha],
                                  cwd=app, input=schema, text=True, capture_output=True)

        self.assertNotEqual(run(sha, "PENDING: 1\nCHECKSUM_MISMATCH: 0\n").returncode, 0)
        self.assertNotEqual(run("0" * 40).returncode, 0)
        self.assertFalse(state.exists())
        dependency = app / "services/dependency"
        dependency.write_text("out-of-band change")
        self.assertNotEqual(run(sha).returncode, 0)
        self.assertFalse(state.exists())

        dependency.write_text("services")
        feed_reader.write_bytes(b"changed reader")
        self.assertNotEqual(run(sha).returncode, 0)
        self.assertFalse(state.exists())

        feed_reader.write_bytes(feed_code)
        result = run(sha)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(state.read_text()), {
            "schema": "anytour.app-writer-state.v1", "app_sha": sha, "pending": 0, "checksum_mismatch": 0,
            "dependencies_sha256": files,
        })
        self.assertEqual(state.stat().st_mode & 0o777, 0o600)
        self.assertNotEqual(run(sha).returncode, 0)


def load_tests(loader, tests, pattern):
    tests.addTests(loader.discover(str(ROOT / "tests/price"), pattern="test_*.py"))
    return tests


if __name__ == "__main__":
    unittest.main(verbosity=2)

