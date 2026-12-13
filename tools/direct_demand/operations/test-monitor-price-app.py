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
        cls.base, cls.runtime, cls.writers, cls.promoted, cls.recovery, (_, cls.legacy) = check.constraints(cls.source)

    def setUp(self):
        self.files = {**self.runtime, **self.promoted, **self.recovery, check.WRITER: self.writers["route"][0]}

    def failures(self):
        return check.mismatches(self.files, self.runtime, self.writers, self.promoted, self.recovery)

    def paired_source(self):
        # Exercise the alternate builder layout with synthetic IDs. No PHP runs.
        source = self.source
        writer, = self.writers["route"]
        second = "a" * 40
        for name, error in (("reader", "hook_runtime_changed_stop"), ("publicReader", "hook_runtime_changed")):
            call = "hook_git(['hash-object','--',$" + name + "],'" + error + "')"
            source = source.replace(call + "==='" + writer + "'",
                                    "in_array(" + call + ",\n        ['" + writer + "','" + second + "'],true)")
        source = source.replace("    $registry = '" + check.REGISTRY + "';",
                                "    $transferred = ($permit['promoted_targets_blob'] ?? null) === $transferBlob;\n"
                                "    $registry = $transferred\n        ? '" + check.TRANSFER + "' : '" + check.REGISTRY + "';")
        source = source.replace("    $legacy = $targetBlob",
                                "    $maintenance = hook_git(['rev-parse', $installed.':" + check.MAINTENANCE
                                + "'], 'hook_promoted_app_not_installed');\n"
                                "    $expandedApp = $maintenance === '" + "b" * 40 + "';\n"
                                "    $legacy = $targetBlob")
        return source.replace("    if ($legacy) {", "    if ($expandedApp) {\n"
                              "        hook_need($targetBlob === ($transferred ? $transferBlob : 'other'), 'stop');\n"
                              "    } elseif ($legacy) {")

    def paired_report(self, extra=b""):
        bundle = self.paired_source().encode()
        tree = b"".join(f"100644 blob {sha}\t{path}\0".encode() for path, sha in self.files.items())
        with patch.object(check, "git", side_effect=[b"commit\n", b"", tree + extra]):
            return check.compare(bundle, hashlib.sha256(bundle).hexdigest(), self.base)

    def test_two_readers_do_not_expand_the_final_writer_set(self):
        report = self.paired_report()
        self.assertEqual(report["scope"], "ordinary_registry_only")
        self.assertEqual(report["mismatches"], [])
        self.files[check.WRITER] = "a" * 40
        self.assertEqual(self.paired_report()["mismatches"], ["promoted_writer"])
        other, = set(self.writers["promoted_writer"]) - set(self.writers["route"])
        self.files[check.WRITER] = other
        self.assertEqual(self.paired_report()["mismatches"], ["route", "attempt"])

    def test_unsupported_routes_are_unknown(self):
        # The permit selects the route. An additional file alone does not.
        extra = f"100644 blob {'e'*40}\t{check.TRANSFER}\0".encode()
        self.assertEqual(self.paired_report(extra)["mismatches"], [])
        for path, sha in ((check.MAINTENANCE, "b" * 40), (check.REGISTRY, self.legacy)):
            with self.subTest(path=path), patch.dict(self.files, {path: sha}), self.assertRaises(ValueError):
                self.paired_report()

    def test_unrecognized_reader_or_registry_is_unknown(self):
        source = self.paired_source()
        for token, changed in (("a" * 40 + "'],true)", "a" * 40 + "'],false)"), ("a"*40, "e"*40),
                               ("a"*40, self.writers["route"][0]), (check.TRANSFER, "other"),
                               ("$registry = $transferred", "$registry = !$transferred")):
            with self.subTest(changed=changed), self.assertRaises(ValueError):
                self.assertIn(token, source)
                check.constraints(source.replace(token, changed, 1))

    def test_current_and_writer_drift(self):
        self.assertEqual(len(self.runtime), 23)
        self.assertEqual(self.failures(), [])
        self.files[check.WRITER] = "f" * 40
        self.assertEqual(self.failures(), ["route", "attempt", "promoted_writer"])

    def test_tail_alone_is_insufficient(self):
        only_tail, = set(self.writers["promoted_writer"]) - set(self.writers["route"])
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
