"""Package regression using only local synthetic Git repositories."""
import hashlib
import json
import os
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import unittest
import sys
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
from manager2_ui_package import ASSETS, MANAGER3_ASSETS, build, changed_assets, verify


class PackageTest(unittest.TestCase):
    def setUp(self):
        tree = TemporaryDirectory()
        self.addCleanup(tree.cleanup)
        self.root = Path(tree.name)
        self.repo = self.root / "source"
        self.repo.mkdir()
        self.git("init", "-q")
        self.git("config", "user.name", "Fixture")
        self.git("config", "user.email", "fixture@example.invalid")
        for path in (*ASSETS, "manager/api.php", "migrations/001.sql"):
            file = self.repo / path
            file.parent.mkdir(parents=True, exist_ok=True)
            file.write_text("original " + path + "\n")
        self.base = self.commit()

    def git(self, *args):
        return subprocess.check_output(["git", "-C", str(self.repo), *args]).decode().strip()

    def commit(self):
        self.git("add", "-A")
        self.git("commit", "-qm", "fixture")
        return self.git("rev-parse", "HEAD")

    def test_isolated_changes_package_all_the_exact_committed_bytes(self):
        path = ASSETS[-1]
        (self.repo / path).write_text("candidate")
        source = self.commit()
        (self.repo / path).write_text("dirty working tree")
        self.assertEqual(changed_assets(self.repo, self.base, source), (path,))
        output = self.root / "package"
        version = build(self.repo, self.base, source, output)
        manifest = (output / "manifest.json").read_bytes()
        body = json.loads(manifest)
        self.assertEqual(version, hashlib.sha256(manifest).hexdigest())
        self.assertEqual((body["base"], body["source"]), (self.base, source))
        self.assertEqual((output / Path(path).name).read_text(), "candidate")
        self.assertEqual(set(body["assets"]), {Path(name).name for name in ASSETS})
        for name, digest in body["assets"].items():
            self.assertEqual(hashlib.sha256((output / name).read_bytes()).hexdigest(), digest)
        self.assertEqual(manifest, (json.dumps(body, separators=(",", ":"), sort_keys=True) + "\n").encode())

    def test_shared_mixed_added_deleted_and_unknown_sources_require_core(self):
        for index, name in enumerate(("manager/api.php", "migrations/001.sql", "manager2/index.php")):
            (self.repo / name).write_text("new shared code")
            (self.repo / ASSETS[0]).write_text(f"style {index}")
            source = self.commit()
            self.assertEqual(changed_assets(self.repo, self.base, source), ())
            self.git("reset", "--hard", self.base)
        (self.repo / ASSETS[0]).unlink()
        deleted = self.commit()
        self.assertEqual(changed_assets(self.repo, self.base, deleted), ())
        self.assertEqual(changed_assets(self.repo, self.base, "origin/main"), ())
        self.assertEqual(changed_assets(self.repo, deleted, self.base), ())
        self.assertEqual(changed_assets(self.repo, self.base, self.base), ())

    def test_symlink_cannot_replace_a_reviewed_asset(self):
        path = self.repo / ASSETS[0]
        path.unlink()
        path.symlink_to("../../manager/api.php")
        source = self.commit()
        self.assertEqual(changed_assets(self.repo, self.base, source), ())

    def foundation(self):
        for name in MANAGER3_ASSETS:
            file = self.repo / name
            file.parent.mkdir(parents=True, exist_ok=True)
            file.write_text("original " + name + "\n")
        return self.commit()

    def test_manager3_foundation_requires_core(self):
        foundation = self.foundation()
        self.assertEqual(changed_assets(self.repo, self.base, foundation, "manager3"), ())
        self.assertEqual(changed_assets(self.repo, self.base, foundation), ())

    def test_manager3_exact_bytes_and_ordered_reader_contract(self):
        base = self.foundation()
        path = MANAGER3_ASSETS[0]
        (self.repo / path).write_text("/* новый стиль */", encoding="utf-8")
        source = self.commit()
        (self.repo / path).write_text("uncommitted")
        self.assertEqual(changed_assets(self.repo, base, source, "manager3"), (path,))
        self.assertEqual(changed_assets(self.repo, base, source), ())
        output = self.root / "m3-package"
        digest = build(self.repo, base, source, output, "manager3")
        raw = (output / "manifest.json").read_bytes()
        manifest = json.loads(raw)
        self.assertEqual(digest, hashlib.sha256(raw).hexdigest())
        self.assertEqual(list(manifest), ["schema", "base", "assets"])
        self.assertEqual(manifest["schema"], "anytour.manager3-ui.v1")
        self.assertEqual(manifest["base"], base)
        self.assertEqual(list(manifest["assets"]), ["manager3.css", "manager3.js"])
        self.assertEqual({p.name for p in output.iterdir()}, {"manifest.json", "manager3.css", "manager3.js"})
        self.assertEqual((output / "manager3.css").read_text(encoding="utf-8"), "/* новый стиль */")
        for name, pin in manifest["assets"].items():
            self.assertEqual(hashlib.sha256((output / name).read_bytes()).hexdigest(), pin)
        second = self.root / "repeat-package"
        self.assertEqual(build(self.repo, base, source, second, "manager3"), digest)
        self.assertEqual(raw, (second / "manifest.json").read_bytes())

    def test_manager3_refuses_mixed_or_cross_component_changes(self):
        base = self.foundation()
        for path in (ASSETS[0], "manager/api.php", "manager3/index.php", "migrations/001.sql", "tools/test.js"):
            other = self.repo / path
            other.parent.mkdir(parents=True, exist_ok=True)
            other.write_text("shared or non-allowlisted change")
            (self.repo / MANAGER3_ASSETS[0]).write_text("style")
            source = self.commit()
            self.assertEqual(changed_assets(self.repo, base, source, "manager3"), ())
            self.assertEqual(changed_assets(self.repo, base, source), ())
            with self.assertRaises(ValueError):
                build(self.repo, base, source, self.root / "refused", "manager3")
            self.assertFalse((self.root / "refused").exists())
            self.git("reset", "--hard", base)

    def test_manager3_refuses_delete_rename_symlink_and_mode_change(self):
        base = self.foundation()
        path = self.repo / MANAGER3_ASSETS[0]
        mutations = (
            lambda: path.unlink(),
            lambda: path.rename(path.with_suffix(".old")),
            lambda: (path.unlink(), path.symlink_to("../../manager/api.php")),
            lambda: path.chmod(0o755),
        )
        for mutate in mutations:
            mutate()
            source = self.commit()
            self.assertEqual(changed_assets(self.repo, base, source, "manager3"), ())
            self.git("reset", "--hard", base)

    def test_manager3_refuses_bad_sources_and_missing_members(self):
        base = self.foundation()
        (self.repo / MANAGER3_ASSETS[0]).write_text("style")
        source = self.commit()
        for left, right in ((base, base), (source, base), ("main", source), (base, "0" * 40)):
            self.assertEqual(changed_assets(self.repo, left, right, "manager3"), ())
        self.assertEqual(changed_assets(self.repo, base, source, "unknown"), ())
        (self.repo / MANAGER3_ASSETS[1]).unlink()
        partial = self.commit()
        (self.repo / MANAGER3_ASSETS[0]).write_text("next style")
        incomplete = self.commit()
        self.assertEqual(changed_assets(self.repo, partial, incomplete, "manager3"), ())

    def test_manager3_refuses_invalid_or_unbounded_asset_bytes(self):
        base = self.foundation()
        for content in (b"", b"\xff", b"x" * (1024 * 1024 + 1)):
            (self.repo / MANAGER3_ASSETS[0]).write_bytes(content)
            source = self.commit()
            with self.assertRaises((ValueError, UnicodeError)):
                build(self.repo, base, source, self.root / "refused", "manager3")
            self.assertFalse((self.root / "refused").exists())
            self.git("reset", "--hard", base)

    def package_fixture(self, component="manager3"):
        base = self.foundation() if component == "manager3" else self.base
        asset = (MANAGER3_ASSETS if component == "manager3" else ASSETS)[0]
        (self.repo / asset).write_text("approved CSS")
        source = self.commit()
        output = self.root / "package"
        approved = build(self.repo, base, source, output, component)
        return base, source, output, approved, Path(asset).name

    def test_verify_exact_source_for_both_components(self):
        # Separate tests per component need separate fixture roots.
        base, source, output, approved, name = self.package_fixture("manager2")
        expected = {p.name: (p.read_bytes(), p.stat().st_mtime_ns) for p in output.iterdir()}
        receipt = verify(self.repo, base, source, output, approved, "manager2")
        self.assertEqual(receipt, {"component": "manager2", "base": base, "source": source,
                                  "manifest_sha256": approved,
                                  "version": approved + "-" + hashlib.sha256(base.encode()).hexdigest(),
                                  "members": 6})
        self.assertEqual(expected, {p.name: (p.read_bytes(), p.stat().st_mtime_ns) for p in output.iterdir()})

    def test_manager3_verify_ignores_dirty_worktree_and_binds_expected_source(self):
        base, source, output, approved, name = self.package_fixture()
        (self.repo / MANAGER3_ASSETS[0]).write_text("later worktree")
        receipt = verify(self.repo, base, source, output, approved, "manager3")
        self.assertEqual(receipt["source"], source)
        self.assertEqual(receipt["members"], 3)
        later = self.commit()
        with self.assertRaises(ValueError):
            verify(self.repo, base, later, output, approved, "manager3")
        with self.assertRaises(ValueError):
            verify(self.repo, source, source, output, approved, "manager3")
        with self.assertRaises(ValueError):
            verify(self.repo, base, source, output, "a" * 64, "manager3")
        with self.assertRaises(ValueError):
            verify(self.repo, base, source, output, "not-a-digest", "manager3")

    def test_verify_refuses_self_consistent_forged_manifest(self):
        base, source, output, approved, name = self.package_fixture()
        payload = b"forged payload"
        (output / name).write_bytes(payload)
        manifest = json.loads((output / "manifest.json").read_bytes())
        manifest["assets"][name] = hashlib.sha256(payload).hexdigest()
        wire = (json.dumps(manifest, separators=(",", ":")) + "\n").encode()
        (output / "manifest.json").write_bytes(wire)
        forged = hashlib.sha256(wire).hexdigest()
        for pin in (approved, forged):
            with self.assertRaises(ValueError):
                verify(self.repo, base, source, output, pin, "manager3")

    def test_verify_refuses_changed_bytes_extra_or_missing_members(self):
        base, source, output, approved, name = self.package_fixture()
        asset = output / name
        original = asset.read_bytes()
        asset.write_bytes(b"x" * len(original))
        with self.assertRaises(ValueError):
            verify(self.repo, base, source, output, approved, "manager3")
        asset.write_bytes(original)
        extra = output / "unexpected.txt"
        extra.write_text("unexpected")
        with self.assertRaises(ValueError):
            verify(self.repo, base, source, output, approved, "manager3")
        extra.unlink()
        asset.unlink()
        with self.assertRaises(ValueError):
            verify(self.repo, base, source, output, approved, "manager3")
        asset.write_bytes(original)
        self.assertEqual(verify(self.repo, base, source, output, approved, "manager3")["members"], 3)

    def test_verify_refuses_symlink_and_fifo_without_following_or_waiting(self):
        base, source, output, approved, name = self.package_fixture()
        asset = output / name
        original = asset.read_bytes()
        target = self.root / "outside"
        target.write_bytes(original)
        asset.unlink()
        asset.symlink_to(target)
        with self.assertRaises((ValueError, OSError)):
            verify(self.repo, base, source, output, approved, "manager3")
        asset.unlink()
        os.mkfifo(asset)
        with self.assertRaises((ValueError, OSError)):
            verify(self.repo, base, source, output, approved, "manager3")
        asset.unlink()
        asset.write_bytes(original)
        alias = self.root / "alias"
        alias.symlink_to(output, target_is_directory=True)
        with self.assertRaises((ValueError, OSError)):
            verify(self.repo, base, source, alias, approved, "manager3")

    def test_verify_refuses_mixed_source_and_ignores_git_environment_and_replace_refs(self):
        base, source, output, approved, name = self.package_fixture()
        (self.repo / "manager/api.php").write_text("mixed")
        mixed = self.commit()
        with self.assertRaises(ValueError):
            verify(self.repo, base, mixed, output, approved, "manager3")
        self.git("replace", source, mixed)
        with patch.dict(os.environ, {"GIT_DIR": str(self.root / "missing"),
                                     "GIT_WORK_TREE": str(self.root),
                                     "GIT_NAMESPACE": "invalid"}):
            self.assertEqual(verify(self.repo, base, source, output, approved, "manager3")["source"], source)

    def test_verify_cli_requires_complete_inputs_and_is_read_only(self):
        base, source, output, approved, name = self.package_fixture()
        cli = Path(__file__).resolve().parents[1] / "tools/manager2_ui_package.py"
        args = [sys.executable, "-B", str(cli), "--repository", str(self.repo),
                "--base", base, "--source", source, "--component", "manager3"]
        command = args + ["--verify-directory", str(output), "--expected-manifest-sha", approved]
        result = subprocess.run(command, capture_output=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout)["manifest_sha256"], approved)
        for extra in (["--verify-directory", str(output)], ["--expected-manifest-sha", approved],
                      ["--verify-directory", str(output), "--expected-manifest-sha", approved,
                       "--output", str(self.root / "new")]):
            self.assertNotEqual(subprocess.run(args + extra, capture_output=True, timeout=10).returncode, 0)
        self.assertFalse((self.root / "new").exists())


if __name__ == "__main__":
    unittest.main()
