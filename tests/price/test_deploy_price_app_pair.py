"""Offline cutover regressions using real Git, Ed25519 and Linux flock."""

import base64
from contextlib import contextmanager
import fcntl
import hashlib
import json
import os
from pathlib import Path
import signal
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

TOOLS = Path(__file__).resolve().parents[2] / "tools"
sys.path.insert(0, str(TOOLS))

import deploy_price_app_pair as pair
import price_publisher_compatibility as compat


def digest(data):
    return hashlib.sha256(data).hexdigest()


def sealed(path, data):
    path.write_bytes(data)
    path.chmod(0o444)
    return digest(data)


class AppReceiptPairTest(unittest.TestCase):
    publisher = "a" * 40
    fixture = digest(b"trusted PHP fixture")

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.anchor = Path(tmp.name).resolve()
        self.root = self.anchor / "app"
        self.private = self.anchor / "private"
        self.store = self.anchor / "store"
        self.evidence = self.private / "evidence"
        self.releases = self.store / "releases"
        self.journal = self.anchor / "operation.jsonl"
        self.catalogue = (self.root.parent / "max-search-bot-private-logs" /
                          "hotel-catalogue-releases" / "operation.lock")
        self.catalogue.parent.mkdir(parents=True)
        self.catalogue.touch()
        self.journal.write_bytes(b'{"operation":"unresolved","retry":false}\n')
        for path in (self.root, self.evidence, self.releases):
            path.mkdir(parents=True)
        self.git("init", "-q")
        self.git("config", "user.email", "fixture@example.test")
        self.git("config", "user.name", "PRICE test")
        for name in compat.FILES:
            target = self.root / name
            target.parent.mkdir(exist_ok=True, parents=True)
            target.write_text("stable fixture bytes\n")
        self.base = self.commit("first fixture generation")
        for name in ("max/album.txt", "telegram/routes.txt", "manager2/ui.txt"):
            target = self.root / name
            target.parent.mkdir()
            target.write_text("old\n")
        (self.root / ".gitignore").write_text("manager2/release.conf\n")
        self.old = self.commit("accepted independent components")
        for target in (self.root / "max/album.txt", self.root / "telegram/routes.txt",
                       self.root / "manager2/ui.txt"):
            target.write_text("new\n")
        (self.root / "manager2/release.conf").write_text("published configuration\n")
        self.git("add", "--force", "manager2/release.conf")
        self.new = self.commit("independent MAX, Telegram and Manager2 changes")
        self.git("checkout", "--detach", "-q", self.old)

        # Preserve every verifier check. Pin its lineage to the isolated test repo.
        verifier = (TOOLS / "price_publisher_compatibility.py").read_text()
        self.assertEqual(verifier.count(compat.ACCEPTED_ANCESTOR), 1)
        self.verifier = sealed(self.private / "verify.py",
                               verifier.replace(compat.ACCEPTED_ANCESTOR, self.base).encode())
        self.secret = self.anchor / "test-key.pem"
        public = self.private / "public.pem"
        compat.run(["openssl", "genpkey", "-algorithm", "Ed25519", "-out", str(self.secret)])
        compat.run(["openssl", "pkey", "-in", str(self.secret), "-pubout", "-out", str(public)])
        public.chmod(0o444)
        self.key = digest(public.read_bytes())
        package = b"fixture sealed PHP bundle\n"
        self.package = digest(package)
        sealed(self.releases / (self.package + ".php"), package)
        sealed(self.store / "active.sha256", (self.package + "\n").encode())
        self.old_proof = self.issue(self.old, self.base)
        self.new_proof = self.issue(self.new, self.old)

    def git(self, *args):
        return compat.git(self.root, *args).decode().strip()

    def commit(self, message):
        self.git("add", ".")
        self.git("commit", "-qm", message)
        return self.git("rev-parse", "HEAD")

    def receipt(self, revision):
        return self.evidence / (revision + ".json")

    def issue(self, revision, predecessor):
        # Synthetic source CI metadata belongs only to this local test key. The
        # actual verifier still checks the signature, Git objects and package.
        ci = dict(repository="pyatkoff/max-search-bot", repository_id=1342493152,
                  candidate_sha=revision, pr_base_sha=predecessor, pr_head_sha=revision,
                  tested_merge_sha=revision, tree_sha=self.git("rev-parse", revision + "^{tree}"),
                  pr_number=123, regression_run_id=456, guard_run_id=789,
                  regression_attempt=1, guard_attempt=1)
        payload = dict(app_commit=revision, baseline_commit=predecessor, contract=compat.CONTRACT,
                       publisher_commit=self.publisher, files=compat.tracked_blobs(self.root, revision),
                       fixture_sha256=self.fixture, migration_delta=[], changed_contract_files=[],
                       admission={"ci": ci, "publisher_package_sha256": self.package})
        path = self.receipt(revision)
        if path.exists():
            path.unlink()
        return sealed(path, compat.seal(compat.canonical(payload), self.secret,
                                        self.fixture, self.publisher))

    @contextmanager
    def locked_fd(self, number, path, mode):
        # Preserve a descriptor inherited from the surrounding test runner.
        try:
            saved = os.dup(number)
        except OSError:
            saved = None
        fd = os.open(path, os.O_RDONLY)
        try:
            if mode is not None:
                fcntl.flock(fd, mode)
            if fd != number:
                os.dup2(fd, number)
            yield
        finally:
            if fd != number:
                os.close(fd)
            if saved is None:
                os.close(number)
            else:
                os.dup2(saved, number)
                os.close(saved)

    @contextmanager
    def descriptor(self, path=None, lock=fcntl.LOCK_EX, catalogue_mode=fcntl.LOCK_EX):
        with self.locked_fd(9, path or self.journal, lock), self.locked_fd(8, self.catalogue, catalogue_mode):
            yield

    def transition(self, action, **change):
        values = dict(old=self.old, new=self.new, old_receipt=self.old_proof,
                      new_receipt=self.new_proof, package=self.package, verifier=self.verifier,
                      key=self.key, fixture=self.fixture, publisher=self.publisher)
        values.update(change)
        return pair.transition(action, *values.values(), root=self.root, private=self.private,
                               store=self.store, journal=self.journal, anchor=self.anchor,
                               anchor_uid=os.getuid())

    def current(self):
        head = self.git("rev-parse", "HEAD")
        return head, digest(self.receipt(head).read_bytes())

    def test_apply_selects_sealed_receipt_by_live_head_and_rejects_standalone_rollback(self):
        initial = {p: p.read_bytes() for p in (self.journal, self.receipt(self.old),
                   self.receipt(self.new), self.store / "active.sha256")}
        with self.descriptor():
            self.assertEqual(self.transition("apply"), "installed")
            self.assertEqual(self.current(), (self.new, self.new_proof))
            # A completed release cannot use the forward receipt to start rollback.
            with self.assertRaises(ValueError):
                self.transition("rollback")
            with self.assertRaises((ValueError, subprocess.CalledProcessError)):
                self.transition("apply", old=self.new, new=self.old,
                                old_receipt=self.new_proof, new_receipt=self.old_proof)
            self.assertEqual(self.current(), (self.new, self.new_proof))
            with self.assertRaises(subprocess.CalledProcessError):
                self.git("symbolic-ref", "-q", "HEAD")
            with self.journal.open("rb") as contender:
                with self.assertRaises(BlockingIOError):
                    fcntl.flock(contender, fcntl.LOCK_EX | fcntl.LOCK_NB)
        self.assertEqual(self.git("status", "--porcelain"), "")
        self.assertEqual({p: p.read_bytes() for p in initial}, initial)

    def test_checkout_preserves_attached_branch_and_allows_tracked_layout_change(self):
        live = "fixture/live-app"
        self.git("checkout", "-qb", live, self.old)
        layout = self.root / "manager2/ui.txt"
        layout.unlink()
        layout.mkdir()
        (layout / "index.txt").write_text("independent UI module\n")
        self.new = self.commit("convert a tracked Manager2 file to a directory")
        self.new_proof = self.issue(self.new, self.old)
        self.git("reset", "--hard", self.old)
        with self.descriptor():
            self.assertEqual(self.transition("apply"), "installed")
        self.assertEqual(self.git("symbolic-ref", "HEAD"), "refs/heads/" + live)
        self.assertEqual(self.git("rev-parse", live), self.new)
        self.assertEqual(self.current(), (self.new, self.new_proof))
        self.assertEqual((layout / "index.txt").read_text(), "independent UI module\n")

    def test_catalogue_guard_lock_is_also_required(self):
        with self.descriptor(catalogue_mode=None), self.assertRaises((ValueError, RuntimeError, OSError)):
            self.transition("apply")
        self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_wrong_descriptor_no_lock_shared_lock_and_rotated_inode(self):
        unrelated = self.anchor / "wrong-journal"
        unrelated.touch()
        for path, mode in ((unrelated, fcntl.LOCK_EX), (self.journal, None),
                           (self.journal, fcntl.LOCK_SH)):
            with self.subTest(path=path, lock=mode), self.descriptor(path, mode):
                with self.assertRaises((ValueError, RuntimeError, OSError)):
                    self.transition("apply")
                self.assertEqual(self.current(), (self.old, self.old_proof))
        with self.descriptor():
            self.journal.rename(self.anchor / "rotated")
            self.journal.write_bytes(b'new inode\n')
            with self.assertRaises((ValueError, RuntimeError, OSError)):
                self.transition("apply")
            self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_ignored_untracked_configuration_collision_preserves_live_bytes(self):
        local = self.root / "manager2/release.conf"
        local.write_text("server-owned configuration\n")
        self.assertEqual(self.git("status", "--porcelain"), "")
        self.assertEqual(self.git("check-ignore", "manager2/release.conf"), "manager2/release.conf")
        with self.descriptor(), self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
            self.transition("apply")
        self.assertEqual(local.read_text(), "server-owned configuration\n")
        self.assertEqual(self.git("show", self.new + ":manager2/release.conf"), "published configuration")
        self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_ignored_file_created_after_preflight_is_preserved_by_git_itself(self):
        reset = pair._reset
        local = self.root / "manager2/release.conf"

        def create_then_switch(root, target):
            local.write_text("created while deploy held the monitor lock\n")
            reset(root, target)

        with self.descriptor(), patch.object(pair, "_reset", side_effect=create_then_switch):
            with self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
                self.transition("apply")
        self.assertEqual(local.read_text(), "created while deploy held the monitor lock\n")
        self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_trust_file_rotation_after_hash_does_not_change_executed_verifier_or_key(self):
        run = subprocess.run
        accepted = []

        def rotate_before_exec(args, **kwargs):
            if args[:2] != ["/usr/bin/python3", "-I"]:
                return run(args, **kwargs)
            self.assertEqual(accepted, [])
            # Rotate both file names after the helper pins their bytes, just
            # before the OS starts the real verifier. Both replacements are inert.
            for name, content in (("verify.py", b"# pending generation\n"),
                                  ("public.pem", b"pending public key\n")):
                replacement = self.private / (name + ".next")
                sealed(replacement, content)
                replacement.replace(self.private / name)
            result = run(args, **kwargs)
            accepted.append(json.loads(result.stdout))
            return result

        with self.descriptor(), patch.object(pair.subprocess, "run", side_effect=rotate_before_exec):
            with self.assertRaisesRegex(ValueError, "external trust pin changed"):
                self.transition("apply")
        # The first call really used the pinned source and key. The next fresh
        # check sees the rotation and stops before any checkout mutation.
        self.assertEqual(accepted, [{"status": "compatible", "app_commit": self.old,
                                     "evidence_sha256": self.old_proof}])
        self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_tampered_receipt_rejected_even_if_claimed_digest_matches(self):
        path = self.receipt(self.new)
        envelope = json.loads(path.read_bytes())
        signature = bytearray(base64.b64decode(envelope["signature"]))
        signature[0] ^= 1
        envelope["signature"] = base64.b64encode(signature).decode()
        path.unlink()
        bad = sealed(path, compat.canonical(envelope))
        with self.descriptor(), self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
            self.transition("apply", new_receipt=bad)
        self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_receipts_must_link_exact_predecessor_and_candidate(self):
        self.new_proof = self.issue(self.new, self.base)
        with self.descriptor(), self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
            self.transition("apply")
        self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_dirty_or_later_checkout_cannot_be_overwritten(self):
        tracked = self.root / "manager2/ui.txt"
        with self.descriptor():
            tracked.write_text("local change\n")
            with self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
                self.transition("apply")
            self.assertEqual(tracked.read_text(), "local change\n")
            third = self.commit("later independent release")
            with self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
                self.transition("apply")
            self.assertEqual(self.git("rev-parse", "HEAD"), third)

    def test_changed_selection_or_wrong_pin_refuses_before_checkout(self):
        with self.descriptor():
            for field in ("old_receipt", "new_receipt", "package", "verifier", "key"):
                with self.subTest(field=field), self.assertRaises((ValueError, RuntimeError, OSError,
                                                                   subprocess.CalledProcessError)):
                    self.transition("apply", **{field: "0" * 64})
                self.assertEqual(self.current(), (self.old, self.old_proof))
            active = self.store / "active.sha256"
            active.unlink()
            sealed(active, b"0" * 64 + b"\n")
            with self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
                self.transition("apply")
            self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_collector_opened_same_generation_before_native_deploy_lock(self):
        selected = (self.store / "active.sha256").read_text().strip()
        package = self.releases / (selected + ".php")
        with package.open("rb") as collector, self.descriptor(lock=None):
            # This is how the remote deploy shell locks its inherited FD9.
            subprocess.run(["flock", "--exclusive", "--nonblock", "9"],
                           pass_fds=(9,), check=True)
            self.transition("apply")
            self.assertEqual(self.current(), (self.new, self.new_proof))
            self.assertEqual(digest(collector.read()), self.package)
            proof = subprocess.run(
                [sys.executable, "-I", str(self.private / "verify.py"), "verify",
                 str(self.receipt(self.new)), str(self.private / "public.pem"),
                 self.fixture, self.publisher, str(self.root), self.new,
                 "--installed", "--package-file", str(package)],
                check=True, capture_output=True, text=True)
            self.assertEqual(json.loads(proof.stdout)["app_commit"], self.new)

    def test_verified_failure_after_switch_compensates_under_original_lock(self):
        reset = pair._reset
        verify = pair.Authorities.verify
        observed = []

        def switch(root, target):
            with self.journal.open("rb") as contender:
                with self.assertRaises(BlockingIOError):
                    fcntl.flock(contender, fcntl.LOCK_EX | fcntl.LOCK_NB)
            reset(root, target)
            observed.append(self.current())

        def fail_postcheck(guard, revision, pin, **options):
            if revision == self.new and options.get("installed"):
                raise OSError("fixture post-check failed")
            return verify(guard, revision, pin, **options)

        with self.descriptor(), patch.object(pair, "_reset", side_effect=switch), \
                patch.object(pair.Authorities, "verify", fail_postcheck):
            with self.assertRaises((ValueError, RuntimeError, subprocess.CalledProcessError)):
                self.transition("apply")
        self.assertEqual(observed, [(self.new, self.new_proof), (self.old, self.old_proof)])
        self.assertEqual(self.current(), (self.old, self.old_proof))

    def test_sigkill_after_checkout_allows_readback_without_second_mutation(self):
        verify = pair.Authorities.verify

        def kill_after_switch(guard, revision, pin, **options):
            if revision == self.new and options.get("installed"):
                os.kill(os.getpid(), signal.SIGKILL)
            return verify(guard, revision, pin, **options)

        pid = os.fork()
        if pid == 0:
            try:
                with self.descriptor(), patch.object(pair.Authorities, "verify", kill_after_switch):
                    self.transition("apply")
            finally:
                os._exit(1)
        _, status = os.waitpid(pid, 0)
        self.assertEqual(os.waitstatus_to_exitcode(status), -signal.SIGKILL)
        self.assertEqual(self.current(), (self.new, self.new_proof))
        with self.descriptor(), patch.object(pair, "_reset", side_effect=AssertionError("unexpected replay")):
            self.assertEqual(self.transition("apply"), "already_installed")
            with self.assertRaises(ValueError):
                self.transition("rollback")
        self.assertEqual(self.current(), (self.new, self.new_proof))

    def test_uncertain_partial_checkout_preserves_evidence_for_recovery(self):
        reset = pair._reset
        touched = self.root / "manager2/ui.txt"

        def fail_dirty(root, target):
            reset(root, target)
            touched.write_text("unverified partial state\n")
            raise OSError("fixture: checkout interrupted")

        with self.descriptor(), patch.object(pair, "_reset", side_effect=fail_dirty) as reset_calls:
            with self.assertRaises((ValueError, RuntimeError, OSError, subprocess.CalledProcessError)):
                self.transition("apply")
        self.assertEqual(reset_calls.call_count, 1)
        self.assertEqual(self.git("rev-parse", "HEAD"), self.new)
        self.assertEqual(touched.read_text(), "unverified partial state\n")
        with self.descriptor(), patch.object(pair, "_reset", side_effect=AssertionError("unsafe retry")):
            with self.assertRaises((ValueError, RuntimeError, OSError, subprocess.CalledProcessError)):
                self.transition("apply")
