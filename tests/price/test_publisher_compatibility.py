"""Run with python3 -m unittest discover -s tests/price from the APP checkout."""

import base64
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "tools"))
import price_publisher_compatibility as compat
import price_admission_release as release


class PublisherCompatibilityTest(unittest.TestCase):
    publisher = "a" * 40

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.temp = Path(temp.name)
        self.root = self.temp / "app"
        self.root.mkdir()
        self.git("init", "-q")
        self.git("config", "user.name", "Fixture")
        self.git("config", "user.email", "fixture@example.test")
        for file in compat.FILES:
            self.write(file, "fixture\n")
        self.outside = ("manager/ui.js", "services/ChannelPostReconciliationService.php",
                        "services/ChannelPostWebhookConfigService.php", "services/ChannelPostMediaService.php")
        for file in self.outside:
            self.write(file, "fixture\n")
        self.base = self.commit("accepted APP")
        ancestor = patch.object(compat, "ACCEPTED_ANCESTOR", self.base)
        ancestor.start()
        self.addCleanup(ancestor.stop)

        self.private = self.temp / "private.pem"
        self.public = self.temp / "public.pem"
        compat.run(["openssl", "genpkey", "-algorithm", "ED25519", "-out", str(self.private)])
        compat.run(["openssl", "pkey", "-in", str(self.private), "-pubout", "-out", str(self.public)])
        self.fixture = self.temp / "trusted.php"
        self.fixture.write_bytes(b"trusted fixture")
        self.fixture_sha = compat.sha256(self.fixture.read_bytes())

    def write(self, file, content):
        path = self.root / file
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content)

    def git(self, *args):
        return compat.git(self.root, *args).decode().strip()

    def commit(self, message):
        self.git("add", ".")
        self.git("commit", "-qm", message)
        return self.git("rev-parse", "HEAD")

    def prepare(self, candidate, fixture_ok=True, baseline=None):
        original = subprocess.run

        def execute(args, *other, **options):
            if args[0] == "/fixture/php":
                result = compat.FIXTURE_OK if fixture_ok else b"bad behavior\n"
                return subprocess.CompletedProcess(args, 0, result, b"")
            return original(args, *other, **options)

        with patch.object(compat.shutil, "which", return_value="/fixture/php"), \
             patch.object(compat.subprocess, "run", side_effect=execute):
            return compat.prepare(self.root, baseline or self.base, candidate, self.fixture, self.publisher)

    def sign(self, record):
        return compat.seal(compat.canonical(record), self.private, self.fixture_sha, self.publisher)

    def verify(self, candidate, signed, **options):
        return compat.verify(self.root, candidate, signed, self.public, self.fixture_sha, self.publisher, **options)

    def test_consumer_package_stays_pinned_across_independent_components(self):
        baseline = self.prepare(self.base)
        for file in self.outside:
            self.write(file, "independent MAX, Telegram or Manager2 edit\n")
        head = self.commit("unrelated APP edits")
        record = self.prepare(head)
        self.assertEqual(record["files"], baseline["files"])
        self.assertEqual(record["changed_contract_files"], [])
        signed = self.sign(record)
        self.git("checkout", "--detach", self.base)
        self.assertEqual(self.verify(head, signed, against=self.base)["app_commit"], head)
        self.assertEqual(self.git("rev-parse", "HEAD"), self.base)
        self.git("checkout", "--detach", head)
        self.verify(head, signed, installed=True)

    def test_shared_dependency_requires_exact_proof_and_new_signature(self):
        old = self.sign(self.prepare(self.base))
        parser = "integrations/ChannelPostIncomingAdapter.php"
        self.write(parser, "shared parser change\n")
        head = self.commit("shared parser change")
        with self.assertRaisesRegex(ValueError, "fixture failed"):
            self.prepare(head, fixture_ok=False)
        with self.assertRaisesRegex(ValueError, "commit mismatch"):
            self.verify(head, old)
        record = self.prepare(head)
        self.assertEqual(record["changed_contract_files"], [parser])
        self.verify(head, self.sign(record), installed=True)

    def test_damaged_wrong_key_or_wrong_fixture_evidence_is_rejected(self):
        signed = self.sign(self.prepare(self.base))
        envelope = compat.json.loads(signed)
        payload = compat.json.loads(base64.b64decode(envelope["payload"], validate=True))
        payload["baseline_commit"] = "f" * 40
        envelope["payload"] = base64.b64encode(compat.canonical(payload)).decode("ascii")
        with self.assertRaises(subprocess.CalledProcessError):
            self.verify(self.base, compat.canonical(envelope))
        with self.assertRaisesRegex(ValueError, "fixture mismatch"):
            compat.verify(self.root, self.base, signed, self.public, "f" * 64, self.publisher)
        other = self.temp / "other.pem"
        other_public = self.temp / "other-pub.pem"
        compat.run(["openssl", "genpkey", "-algorithm", "ED25519", "-out", str(other)])
        compat.run(["openssl", "pkey", "-in", str(other), "-pubout", "-out", str(other_public)])
        with self.assertRaises(subprocess.CalledProcessError):
            compat.verify(self.root, self.base, signed, other_public, self.fixture_sha, self.publisher)

    def test_signed_evidence_for_another_price_publisher_is_refused(self):
        record = self.prepare(self.base)
        signed = self.sign(record)
        with self.assertRaisesRegex(ValueError, "PRICE publisher commit mismatch"):
            compat.verify(self.root, self.base, signed, self.public, self.fixture_sha, "f" * 40)

    def test_rollback_needs_fresh_proof_for_the_actual_predecessor(self):
        old = self.sign(self.prepare(self.base))
        self.write(self.outside[0], "independent release\n")
        head = self.commit("independent release")
        with self.assertRaisesRegex(ValueError, "predecessor mismatch"):
            self.verify(self.base, old, against=head)
        self.git("checkout", "--detach", self.base)
        rollback = self.sign(self.prepare(self.base, baseline=head))
        self.git("checkout", "--detach", head)
        self.assertEqual(self.verify(self.base, rollback, against=head)["app_commit"], self.base)

    def test_signed_release_checks_observed_bundle_and_source_ci(self):
        package = self.temp / "publisher.php"
        package.write_bytes(b"approved bundle")
        source_ci = dict(repository="pyatkoff/max-search-bot", repository_id=1342493152,
                         candidate_sha=self.base, pr_base_sha=self.base, pr_head_sha=self.base,
                         tested_merge_sha=self.base, tree_sha=self.git("rev-parse", "HEAD^{tree}"),
                         pr_number=100, guard_run_id=101, regression_run_id=102,
                         guard_attempt=1, regression_attempt=1)
        record = self.prepare(self.base)
        key_hash = compat.sha256(self.public.read_bytes())
        with patch.object(release.closure, "PUBLISHER_COMMIT", self.publisher), \
             patch.object(release.closure, "FIXTURE_SHA256", self.fixture_sha):
            with self.assertRaisesRegex(ValueError, "independent CI evidence"):
                release.sign_checked(compat.canonical(record), self.private, key_hash)
            record["admission"] = {"ci": source_ci, "publisher_package_sha256": compat.sha256(package.read_bytes())}
            with self.assertRaisesRegex(ValueError, "external public key"):
                release.sign_checked(compat.canonical(record), self.private, "0" * 64)
            signed = release.sign_checked(compat.canonical(record), self.private, key_hash)
            self.verify(self.base, signed, installed=True, package_file=package)
            with self.assertRaisesRegex(ValueError, "bound publisher package"):
                self.verify(self.base, signed, installed=True)
            package.write_bytes(b"different bundle")
            with self.assertRaisesRegex(ValueError, "package digest mismatch"):
                self.verify(self.base, signed, installed=True, package_file=package)
            source_ci["candidate_sha"] = "0" * 40
            with self.assertRaisesRegex(ValueError, "different release"):
                release.sign_checked(compat.canonical(record), self.private, key_hash)

    def test_migration_mutation_is_refused_and_diff_is_bound(self):
        self.write("migrations/105_other_component.sql", "-- requires existing schema review")
        head = self.commit("new migration")
        record = self.prepare(head)
        self.assertEqual(record["migration_delta"], ["migrations/105_other_component.sql"])
        self.git("checkout", "--detach", self.base)
        with self.assertRaisesRegex(ValueError, "separate PRICE schema admission"):
            self.verify(head, self.sign(record), against=self.base)
        self.git("checkout", "--detach", head)
        record["migration_delta"] = []
        with self.assertRaisesRegex(ValueError, "delta differs"):
            self.verify(head, self.sign(record))
        self.write("migrations/033_channel_post_context.sql", "changed schema\n")
        incompatible = self.commit("disallowed migration mutation")
        with self.assertRaisesRegex(ValueError, "applied PRICE migration changed"):
            self.prepare(incompatible)

    def test_unsigned_drift_and_tracked_symlink_are_refused(self):
        signed = self.sign(self.prepare(self.base))
        path = "services/MaxTransport.php"
        self.write(path, "modified checkout\n")
        with self.assertRaisesRegex(ValueError, "working tree drift"):
            self.verify(self.base, signed, installed=True)
        (self.root / path).unlink()
        (self.root / path).symlink_to(self.outside[0])
        head = self.commit("invalid linked runtime code")
        with self.assertRaisesRegex(ValueError, "invalid PRICE contract file"):
            self.prepare(head)


if __name__ == "__main__":
    unittest.main()
