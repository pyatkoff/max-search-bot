#!/usr/bin/env python3
"""Exercise retained Manager2 provenance and bytes without network or activation."""
from copy import deepcopy
from hashlib import sha256
import io
import json
from pathlib import Path
import sys
import tempfile
import unittest
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
from manager2_ui_retained import ASSETS, OWNER, REPOSITORY, WORKFLOW, extract_verified, original_receipt

CORE, SOURCE = "a" * 40, "b" * 40


def archive(write):
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w") as package:
        write(package)
    return buf.getvalue()


class RetainedPackage(unittest.TestCase):
    def setUp(self):
        self.assets = {path.rsplit("/", 1)[1]: path.encode() for path in ASSETS}
        self.manifest = json.dumps({
            "schema": "anytour.manager2-ui.v1", "base": CORE, "source": SOURCE,
            "assets": {name: sha256(data).hexdigest() for name, data in self.assets.items()},
        }).encode()
        self.version = sha256(self.manifest).hexdigest()
        self.zip = archive(self.write_package)
        self.run = {
            "id": 41, "path": WORKFLOW, "event": "workflow_dispatch", "head_branch": "main",
            "head_sha": CORE, "run_attempt": 1, "status": "completed", "conclusion": "success",
            "actor": {"id": OWNER}, "triggering_actor": {"id": OWNER},
            "repository": {"full_name": REPOSITORY}, "head_repository": {"full_name": REPOSITORY},
        }
        self.jobs = {"total_count": 1, "jobs": [
            {"name": "package", "run_id": 41, "run_attempt": 1, "status": "completed", "conclusion": "success"},
        ]}
        self.artifact = {
            "id": 85, "expired": False, "name": "manager2-ui-" + self.version,
            "workflow_run": {"id": 41, "head_sha": CORE}, "size_in_bytes": len(self.zip),
            "digest": "sha256:" + sha256(self.zip).hexdigest(),
        }

    def write_package(self, package, changes=None):
        for name, data in {**self.assets, "manifest.json": self.manifest, **(changes or {})}.items():
            package.writestr(name, data)

    def test_exact_original(self):
        result = original_receipt(self.run, self.jobs, self.artifact, 41, 85, 100, CORE)
        self.assertEqual(result["manifest_sha256"], self.version)
        self.assertEqual(result["archive_sha256"], sha256(self.zip).hexdigest())
        with tempfile.TemporaryDirectory() as root:
            out = Path(root) / "checked"
            extract_verified(self.zip, result["archive_sha256"], self.version, CORE, SOURCE, out)
            self.assertEqual({p.name: p.read_bytes() for p in out.iterdir()},
                             {**self.assets, "manifest.json": self.manifest})

    def test_refuses_wrong_owner_workflow_core_attempt_and_failed_job(self):
        for key, invalid in (("actor", {"id": 99}), ("path", "other.yml"),
                             ("head_sha", SOURCE), ("run_attempt", 2), ("event", "push")):
            with self.subTest(key=key), self.assertRaises(ValueError):
                original_receipt({**self.run, key: invalid}, self.jobs, self.artifact, 41, 85, 100, CORE)
        jobs = deepcopy(self.jobs)
        jobs["jobs"][0]["conclusion"] = "failure"
        with self.assertRaises(ValueError):
            original_receipt(self.run, jobs, self.artifact, 41, 85, 100, CORE)

    def test_refuses_other_run_artifact_expired_or_missing_digest(self):
        for key, invalid in (("workflow_run", {"id": 42, "head_sha": CORE}),
                             ("expired", True), ("id", 86), ("digest", "")):
            with self.subTest(key=key), self.assertRaises(ValueError):
                original_receipt(self.run, self.jobs, {**self.artifact, key: invalid}, 41, 85, 100, CORE)

    def test_refuses_archive_digest_source_changed_assets_and_extra_path(self):
        changed_asset = archive(lambda z: self.write_package(z, {"admin.css": b"changed"}))
        extra_path = archive(lambda z: self.write_package(z, {"../escape.js": b"no"}))
        cases = [
            (self.zip, "e" * 64, SOURCE),
            (self.zip, sha256(self.zip).hexdigest(), "c" * 40),
            (changed_asset, sha256(changed_asset).hexdigest(), SOURCE),
            (extra_path, sha256(extra_path).hexdigest(), SOURCE),
        ]
        for data, digest, source in cases:
            with self.subTest(data=data[:16], source=source), tempfile.TemporaryDirectory() as root:
                output = Path(root) / "checked"
                with self.assertRaises(ValueError):
                    extract_verified(data, digest, self.version, CORE, source, output)
                self.assertFalse(output.exists())


if __name__ == "__main__":
    unittest.main()
