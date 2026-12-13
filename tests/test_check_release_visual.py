"""Run with python3 -B tests/test_check_release_visual.py."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tools"))
import check_release_visual as visual

BASE, HEAD = "a" * 40, "b" * 40
SOURCE = (ROOT / visual.WORKFLOW).read_text()
CHECKS = [dict(name=name, run=10+i, job=100+i)
          for i, name in enumerate(("regression", "guard", "screenshots"))]
SNAPSHOT = dict(status="candidate_for_existing_publisher", release_authority=False, pr=12,
                base=BASE, policy_sha=BASE, head=HEAD, trigger_run=10, trigger_attempt=1,
                observed_checks=CHECKS[:2])


class VisualProof(unittest.TestCase):
    def test_snapshot(self):
        with patch.object(visual, "git", side_effect=AssertionError("unexpected Git call")):
            for change in (dict(pr=13), dict(pr=12.0), dict(base=HEAD), dict(policy_sha=HEAD),
                           dict(head=BASE), dict(release_authority=True), dict(status="hold"),
                           dict(trigger_run=12), dict(observed_checks=CHECKS[1:]),
                           dict(observed_checks=CHECKS + CHECKS[:1]),
                           dict(observed_checks=CHECKS[:2] + [dict(CHECKS[2], run=True)])):
                with self.subTest(change=change), self.assertRaises(visual.Hold):
                    visual.inspect({**SNAPSHOT, **change}, 12, BASE, HEAD)
            full = dict(SNAPSHOT, observed_checks=CHECKS, trigger_run=12)
            self.assertEqual(visual.inspect(full, 12, BASE, HEAD), "screenshots_observed")

    def test_policy(self):
        rules = visual.visual_rules(SOURCE)
        for path in ("manager3/scripts/a.js", "manager3/a\nb", "manager2/ui.css",
                     "services/ManagerTourSelection.php", "tests/run_manager_tour_a_regression.php",
                     ".github/workflows/ci-change-scope.yml", "tests/visual/.hidden"):
            self.assertTrue(visual.matches(path, rules), path)
        for path in ("manager2/README.md", "manager3/README.md", "extensions/selection-collector/README.md",
                     "services/ManagerTourSelection/x.php", "docs/manager3/a.js"):
            self.assertFalse(visual.matches(path, rules), path)
        for pattern in ("foo/**/bar", "foo?", "[ab]", "!!test"):
            with self.assertRaises(visual.Hold):
                visual.visual_rules(SOURCE.replace("manager3/**", pattern))

    def test_incomplete(self):
        for replies in ([HEAD], [BASE, ""], [BASE, "truncated"], [BASE, "a\0a\0"],
                        [BASE, "docs/a\0", SOURCE.replace("always()", "false")]):
            with patch.object(visual, "git", side_effect=replies), self.assertRaises(visual.Hold):
                visual.inspect(SNAPSHOT, 12, BASE, HEAD)

    def test_cli_full_tree(self):
        with tempfile.TemporaryDirectory() as tmp:
            def git(*args):
                return subprocess.check_output(["git", *args], cwd=tmp, text=True).strip()

            def commit():
                git("add", ".")
                git("-c", "user.name=Test", "-c", "user.email=test@example.invalid",
                    "-c", "commit.gpgsign=false", "commit", "-qm", "fixture")
                return git("rev-parse", "HEAD")

            def check(base, head, reason, code):
                snap = dict(SNAPSHOT, base=base, policy_sha=base, head=head)
                result = subprocess.run([sys.executable, visual.__file__, "12", base, head],
                                        input=json.dumps(snap), capture_output=True, cwd=tmp, text=True)
                self.assertEqual(result.returncode, code, result.stderr)
                self.assertEqual(json.loads(result.stdout), dict(status="hold" if code else "checked",
                                                                  reason=reason, release_authority=False))

            git("init", "-q")
            workflow = Path(tmp, visual.WORKFLOW)
            workflow.parent.mkdir(parents=True)
            workflow.write_text(SOURCE)
            ui = Path(tmp, "manager3/ui.js")
            ui.parent.mkdir()
            ui.write_text("fixture")
            base = commit()
            readme = ui.with_name("README.md")
            readme.write_text("notes")
            docs = commit()
            check(base, docs, "outside_visual_paths", 0)
            ui.rename(Path(tmp, "outside.txt"))
            moved = commit()
            check(docs, moved, "screenshots_missing", 1)
            for i in range(301):
                Path(tmp, f"docs-{i}").write_text("notes")
            Path(tmp, "outside.txt").rename(ui)
            large = commit()
            check(moved, large, "screenshots_missing", 1)
            check(large, moved, "base_not_integrated", 1)
            check(base, "c"*40, "evidence_unavailable", 1)
            readme.write_text("updated notes")
            git("add", ".")
            git("update-index", "--add", "--cacheinfo", f"160000,{base},manager3/nested")
            git("-c", "user.name=Test", "-c", "user.email=test@example.invalid",
                "-c", "commit.gpgsign=false", "commit", "-qm", "gitlink")
            with patch.dict(os.environ, GIT_CONFIG_COUNT="1", GIT_CONFIG_KEY_0="diff.ignoreSubmodules",
                            GIT_CONFIG_VALUE_0="all"):
                check(large, git("rev-parse", "HEAD"), "screenshots_missing", 1)


if __name__ == "__main__":
    unittest.main()
