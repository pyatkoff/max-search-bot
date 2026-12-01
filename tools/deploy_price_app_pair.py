#!/usr/bin/python3 -I
"""Checkout-stage transaction for the existing, already enabled signed PRICE publisher.

Invoke from the trusted deployment payload after the normal catalogue guard,
inside its original FD8 and FD9 critical section, in place of the checkout
reset. Both signed receipts must already exist. PHP selects evidence/<HEAD>.json,
so the only mutable selection here is the existing APP checkout. This primitive
does not install a publisher, stage evidence, touch a journal or undo later
deployment stages.
"""
import argparse
import base64
from dataclasses import dataclass
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile

ROOT = Path("/var/www/anytoour/data/www/app.anytoour.ru")
PRIVATE = Path("/var/www/anytoour/data/price-publisher-compatibility-v1")
STORE = Path("/var/lib/anytour-price-publisher")
JOURNAL = Path("/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl")
ENV = {"PATH": "/usr/bin:/bin", "LC_ALL": "C", "GIT_TERMINAL_PROMPT": "0"}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def git(root, *args, pass_fds=()):
    return subprocess.run(
        ["/usr/bin/git", "--no-replace-objects", "-c", "core.hooksPath=/dev/null",
         "-c", "core.fsmonitor=false", "-C", str(root), *args],
        env=ENV, capture_output=True, check=True, timeout=120, pass_fds=pass_fds).stdout


def locked_file(fd, path):
    named, held = path.lstat(), os.fstat(fd)
    require(path.resolve(strict=True) == path and stat.S_ISREG(named.st_mode)
            and os.path.samestat(named, held), "deployment lock inode changed")
    # flock(1) acquired the lock through the inherited open-file description.
    # An independently opened descriptor on the same inode is insufficient.
    ident = (os.major(held.st_dev), os.minor(held.st_dev), held.st_ino)
    for line in Path(f"/proc/self/fdinfo/{fd}").read_text().splitlines():
        fields = line.split()
        if (len(fields) == 9 and fields[0] == "lock:" and
                fields[2:5] == ["FLOCK", "ADVISORY", "WRITE"] and fields[-2:] == ["0", "EOF"]):
            major, minor, inode = fields[6].split(":")
            if (int(major, 16), int(minor, 16), int(inode)) == ident:
                return
    raise ValueError(f"original exclusive deployment lock on FD{fd} required")


def trust_directory(path, owners):
    info = path.lstat()
    require(stat.S_ISDIR(info.st_mode) and info.st_uid in owners
            and not info.st_mode & 0o022, "untrusted directory: " + str(path))


def trusted_bytes(path, owner, limit):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as source:
        info = os.fstat(fd)
        require(stat.S_ISREG(info.st_mode) and info.st_uid == owner
                and not info.st_mode & 0o222 and 0 < info.st_size <= limit,
                "untrusted release file: " + str(path))
        data = source.read(limit + 1)
        require(len(data) == info.st_size, "release file changed during read")
        return data


@dataclass(frozen=True)
class Authorities:
    root: Path
    private: Path
    store: Path
    anchor: Path
    anchor_uid: int
    package: str
    verifier: str
    key: str
    fixture: str
    publisher: str

    def verify(self, revision, receipt_pin, *, installed=False, against=None):
        for directory in (self.private, self.store):
            require(directory != self.anchor and directory.is_relative_to(self.anchor)
                    and not directory.is_relative_to(self.root), "invalid external trust path")
            for parent in directory.parents:
                owners = {self.anchor_uid} if directory == self.store else {self.anchor_uid, os.geteuid()}
                trust_directory(parent, owners)
                if parent == self.anchor:
                    break
        owner = self.private.lstat().st_uid
        trust_directory(self.private, {self.anchor_uid, os.geteuid()})
        trust_directory(self.private / "evidence", {owner})
        installer = self.store.lstat().st_uid
        trust_directory(self.store, {installer})
        trust_directory(self.store / "releases", {installer})
        package = self.store / "releases" / (self.package + ".php")
        require(trusted_bytes(self.store / "active.sha256", installer, 65) ==
                (self.package + "\n").encode(), "active publisher selection changed")
        require(digest(trusted_bytes(package, installer, 8 * 1024 * 1024)) == self.package,
                "active publisher bytes differ")
        verifier, key = self.private / "verify.py", self.private / "public.pem"
        source = trusted_bytes(verifier, owner, 256 * 1024)
        public_key = trusted_bytes(key, owner, 16384)
        require(digest(source) == self.verifier and digest(public_key) == self.key,
                "external trust pin changed")
        receipt = self.private / "evidence" / (revision + ".json")
        raw = trusted_bytes(receipt, owner, 16384)
        require(digest(raw) == receipt_pin, "receipt for APP differs from release pin")
        # Execute exactly the checked verifier and pass the same checked key to
        # OpenSSL even if a release installer replaces either pathname mid-read.
        with tempfile.TemporaryDirectory(prefix="price-checkout-key-") as scratch:
            key_copy = Path(scratch) / "public.pem"
            key_copy.write_bytes(public_key)
            command = ["/usr/bin/python3", "-I", "-", "verify", str(receipt), str(key_copy),
                       self.fixture, self.publisher, str(self.root), revision, "--package-file", str(package)]
            if against is not None:
                command += ["--against", against]
            if installed:
                command.append("--installed")
            response = subprocess.run(command, input=source, env=ENV, capture_output=True, check=True, timeout=120)
        require(json.loads(response.stdout) == {"status": "compatible", "app_commit": revision,
                "evidence_sha256": receipt_pin}, "external verifier did not accept the pinned bytes")
        payload = json.loads(base64.b64decode(json.loads(raw)["payload"], validate=True))
        require(payload["admission"]["publisher_package_sha256"] == self.package,
                "signed package differs from selected generation")
        return payload["baseline_commit"]


def checkout_state(root):
    require(root.resolve(strict=True) == root and
            os.fsdecode(git(root, "rev-parse", "--show-toplevel").rstrip(b"\n")) == str(root),
            "canonical APP worktree required")
    require(not git(root, "for-each-ref", "--count=1", "refs/replace/"), "substituted Git objects")
    for path in ("index.lock", "MERGE_HEAD", "CHERRY_PICK_HEAD", "REVERT_HEAD", "rebase-merge",
                 "rebase-apply", "sequencer", "BISECT_START"):
        location = Path(os.fsdecode(git(root, "rev-parse", "--git-path", path).rstrip(b"\n")))
        require(not os.path.lexists(root / location), "unfinished Git operation")
    flags = git(root, "ls-files", "-v", "-z").split(b"\0")
    require(all(x.startswith(b"H ") for x in flags if x), "hidden or unmerged index entries")
    require(not git(root, "status", "--porcelain=v1", "-z", "--untracked-files=no",
                    "--ignore-submodules=none"), "APP tracked worktree differs")
    return git(root, "rev-parse", "HEAD").decode("ascii").strip()


def _reset(root, target):
    # Git checks untracked and ignored collisions in the checkout itself,
    # including directory/file replacements. Preserve the deployer's branch.
    ref = os.fsdecode(git(root, "rev-parse", "--symbolic-full-name", "HEAD").rstrip(b"\n"))
    if ref == "HEAD":
        selection = ["--detach"]
    else:
        require(ref.startswith("refs/heads/"), "unexpected APP branch")
        branch = ref[len("refs/heads/"):]
        git(root, "check-ref-format", "--branch", branch)
        selection = ["--no-track", "-B", branch]
    # Even if the coordinator dies, the Git child retains both original flocks.
    git(root, "checkout", "--no-overwrite-ignore", "--no-recurse-submodules",
        *selection, target, pass_fds=(8, 9))


def transition(action, old, new, old_receipt, new_receipt, package, verifier, key, fixture, publisher,
               *, root=ROOT, private=PRIVATE, store=STORE, journal=JOURNAL, anchor=Path("/"), anchor_uid=0):
    require(action == "apply", "a completed deployment requires fresh admission")
    require(old != new and all(re.fullmatch("[0-9a-f]{40}", v) for v in (old, new, publisher))
            and all(re.fullmatch("[0-9a-f]{64}", v) for v in
                    (old_receipt, new_receipt, package, verifier, key, fixture)), "invalid release pins")
    guard = Authorities(root, private, store, anchor, anchor_uid, package, verifier, key, fixture, publisher)

    def locks():
        locked_file(9, journal)
        locked_file(8, root.parent / "max-search-bot-private-logs/hotel-catalogue-releases/operation.lock")

    locks()
    head = checkout_state(root)
    require(head in (old, new), "unexpected installed APP")
    git(root, "merge-base", "--is-ancestor", old, new)
    guard.verify(old, old_receipt, installed=head == old)
    baseline = guard.verify(new, new_receipt, installed=head == new, against=old if head == old else None)
    require(baseline == old, "signed forward edge does not match the previous APP")
    locks()
    require(checkout_state(root) == head, "checkout changed during admission")
    if head == new:
        return "already_installed"
    _reset(root, new)
    try:
        locks()
        require(checkout_state(root) == new, "checkout did not finish cleanly")
        guard.verify(new, new_receipt, installed=True)
        locks()
    except Exception as error:
        # Compensate only our own completed reset in this original sync invocation.
        # A failed reset, dirty/unknown state or lost lock never authorizes retry.
        locks()
        require(checkout_state(root) == new, "ambiguous checkout; owner recovery required")
        guard.verify(old, old_receipt)
        locks()
        _reset(root, old)
        require(checkout_state(root) == old, "previous checkout not restored")
        guard.verify(old, old_receipt, installed=True)
        locks()
        raise ValueError("candidate failed after checkout; original signed APP restored") from error
    return "installed"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("old", "new", "old_receipt", "new_receipt", "package", "verifier",
                 "key", "fixture", "publisher"):
        parser.add_argument(name)
    print(transition("apply", **vars(parser.parse_args())))


if __name__ == "__main__":
    try:
        main()
    except (OSError, subprocess.SubprocessError, ValueError) as error:
        sys.exit("PRICE checkout refused: " + str(error))
