import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
import price_admission_closure as closure
import price_publisher_compatibility as compat


class ClosureTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.repo = Path(temp.name)
        self.git("init", "-q")
        self.git("config", "user.name", "PRICE test")
        self.git("config", "user.email", "fixture@example.test")
        for filename in compat.FILES:
            self.put(filename, "original bytes")
        self.base = self.commit("reference")
        self.start_patch(closure, "REFERENCE_APP", self.base)
        self.start_patch(compat, "ACCEPTED_ANCESTOR", self.base)
        self.start_patch(closure, "FILES_SHA256",
                         compat.sha256(compat.canonical(compat.tracked_blobs(self.repo, self.base))))

    def start_patch(self, obj, name, value):
        replacement = patch.object(obj, name, value)
        replacement.start()
        self.addCleanup(replacement.stop)

    def git(self, *args):
        return compat.git(self.repo, *args).decode().strip()

    def put(self, filename, text):
        path = self.repo / filename
        path.parent.mkdir(exist_ok=True, parents=True)
        path.write_text(text)

    def commit(self, msg):
        self.git("add", "-A")
        self.git("commit", "-qm", msg)
        return self.git("rev-parse", "HEAD")

    def issue(self, installed, release):
        return closure.evidence(self.repo, installed, release)

    def test_independent_component_edits_bind_exact_predecessor_and_release(self):
        for path in ("manager2/ui.js", "telegram_webhook.php",
                     "services/ChannelPostMediaService.php"):
            self.put(path, "unrelated APP change")
        new = self.commit("independent APP updates")
        record = self.issue(self.base, new)
        self.assertEqual(record["files"], self.issue(self.base, self.base)["files"])
        self.assertEqual(compat.payload_from(compat.canonical(record), closure.FIXTURE_SHA256,
                                             closure.PUBLISHER_COMMIT), record)
        self.assertEqual((record["app_commit"], record["baseline_commit"]), (new, self.base))
        # Neither checkout nor workspace bytes may be used as a trusted object.
        self.put("services/MaxTransport.php", "uncommitted content")
        self.assertEqual(self.issue(self.base, new), record)

    def test_shared_drift_is_refused_even_if_present_in_both_commits(self):
        self.put("services/MaxTransport.php", "changed shared behavior")
        changed = self.commit("change PRICE bytes")
        self.put("manager2/ui.js", "independent")
        newer = self.commit("retain drift")
        for pair in ((self.base, changed), (changed, changed), (changed, newer)):
            with self.subTest(pair=pair), self.assertRaisesRegex(ValueError, "dependency bytes"):
                self.issue(*pair)

    def test_additional_migration_refused_on_either_endpoint(self):
        self.put("migrations/999_component.sql", "-- change another component's schema")
        changed = self.commit("new migration")
        for pair in ((self.base, changed), (changed, changed)):
            with self.subTest(pair=pair), self.assertRaisesRegex(ValueError, "separate schema"):
                self.issue(*pair)

    def test_tracked_production_config_and_symbolic_link_refused(self):
        self.put("config.php", "worktree now tracks private configuration path")
        changed = self.commit("track config")
        with self.assertRaisesRegex(ValueError, "production config"):
            self.issue(self.base, changed)
        self.git("rm", "config.php")
        target = self.repo / "project.php"
        target.unlink()
        target.symlink_to("manager2/ui.js")
        symlink = self.commit("link runtime contract")
        with self.assertRaisesRegex(ValueError, "dependency bytes"):
            self.issue(self.base, symlink)

    def test_automatic_signing_refuses_downgrade_and_divergence(self):
        self.put("manager2/ui.js", "first release")
        installed = self.commit("installed")
        self.git("checkout", "--detach", self.base)
        self.put("telegram_webhook.php", "divergent release")
        divergent = self.commit("divergent")
        for release in (self.base, divergent):
            with self.subTest(release=release), self.assertRaises(subprocess.CalledProcessError):
                self.issue(installed, release)

    def test_unrelated_history_and_substituted_objects_refused(self):
        self.git("checkout", "--orphan", "unrelated")
        self.git("commit", "-qm", "foreign root")
        other = self.git("rev-parse", "HEAD")
        with self.assertRaises(subprocess.CalledProcessError):
            self.issue(self.base, other)
        self.git("replace", self.base, other)
        with self.assertRaisesRegex(ValueError, "substituted Git objects"):
            self.issue(self.base, self.base)


if __name__ == "__main__":
    unittest.main()
