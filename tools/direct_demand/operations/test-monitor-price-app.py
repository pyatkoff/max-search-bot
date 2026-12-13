"""No checkout changes, provider calls, credentials or live journals."""
import hashlib
import importlib.util
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location("app_check", ROOT / "check-monitor-price-app.py")
check = importlib.util.module_from_spec(spec)
spec.loader.exec_module(check)


class AppCompatibility(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        with tempfile.TemporaryDirectory() as d:
            bundle = Path(d) / "hook.php"
            subprocess.run([sys.executable, str(ROOT / "build-monitor-price-hook.py"), str(bundle)],
                           check=True, stdout=subprocess.DEVNULL)
            cls.source = bundle.read_text()
        cls.base, cls.runtime, cls.writers, cls.promoted, cls.recovery = check.constraints(cls.source)

    def setUp(self):
        self.files = {**self.runtime, **self.promoted, **self.recovery, check.WRITER: self.writers["route"]}

    def failures(self):
        return check.mismatches(self.files, self.runtime, self.writers, self.promoted, self.recovery)

    def test_current_and_writer_drift(self):
        self.assertEqual(len(self.runtime), 23)
        self.assertEqual(self.failures(), [])
        self.files[check.WRITER] = "f" * 40
        self.assertEqual(self.failures(), ["route", "attempt", "promoted_writer"])

    def test_tail_alone_is_insufficient(self):
        only_tail, = set(self.writers["promoted_writer"]) - {self.writers["route"]}
        self.files[check.WRITER] = only_tail
        self.assertEqual(self.failures(), ["route", "attempt"])

    def test_missing_or_wrong_inputs(self):
        for label, pins in [("runtime", self.runtime), ("promoted_files", self.promoted),
                            ("telegram_recovery", self.recovery)]:
            for path in pins:
                with self.subTest(path=path):
                    original = self.files.pop(path)
                    self.assertEqual(self.failures(), [label])
                    self.files[path] = "f" * 40
                    self.assertEqual(self.failures(), [label])
                    self.files[path] = original

    def test_changed_pin_layout_is_unknown(self):
        for token, replacement in (
            (":" + check.WRITER, ":services/Other.php"),
            ("=>$writer,", "=>$writer, 'services/Extra.php' => $writer,"),
            ("$pins[$registry] = $targetBlob;", "$pins[$registry] = $targetBlob; $pins['extra'] = $writer;"),
        ):
            with self.subTest(token=token), self.assertRaises(ValueError):
                check.constraints(self.source.replace(token, replacement))

    def test_bad_digest_and_invalid_revision_never_read_git(self):
        bundle = self.source.encode()
        digest = hashlib.sha256(bundle).hexdigest()
        with patch.object(check, "git") as git:
            for data, app in [(bundle + b"!", self.base), (bundle, "HEAD"), (bundle, "--help")]:
                with self.assertRaises(ValueError):
                    check.compare(data, digest, app)
            git.assert_not_called()

    def test_git_tree_rejects_symlink_even_with_matching_object(self):
        entries = b"".join(f"100644 blob {sha}\t{path}\0".encode() for path, sha in self.files.items())
        bundle = self.source.encode()
        digest = hashlib.sha256(bundle).hexdigest()
        for mode, expected in [(b"100644", []), (b"120000", ["route", "attempt", "promoted_writer"])]:
            tree = entries.replace(b"100644 blob " + self.files[check.WRITER].encode(),
                                   mode + b" blob " + self.files[check.WRITER].encode())
            with patch.object(check, "git", side_effect=[b"commit\n", b"", tree]):
                self.assertEqual(check.compare(bundle, digest, self.base)["mismatches"], expected)

    def test_incomplete_or_ambiguous_hook(self):
        for part in ("HOOK_RUNTIME_PINS_B64=", "function hook_route_provider_url(",
                     "function hook_attempt_readback(", "function hook_native_promoted(",
                     "in_array($writer,", "$targetBlob ==="):
            with self.subTest(part=part), self.assertRaises(ValueError):
                check.constraints(self.source.replace(part, "missing"))
        with self.assertRaises(ValueError):
            check.constraints(self.source * 2)


if __name__ == "__main__":
    unittest.main()
