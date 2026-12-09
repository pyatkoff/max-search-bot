"""Package regression using only local synthetic Git repositories."""
import hashlib
import json
from pathlib import Path
import subprocess
from tempfile import TemporaryDirectory
import unittest
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
from manager2_ui_package import ASSETS, build, changed_assets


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


if __name__ == "__main__":
    unittest.main()
