#!/usr/bin/env python3
"""Seal the installed writer inputs from the lock-owning APP deployment."""

import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile


DEPENDENCY_ROOTS = ("config", "integrations", "migrations", "services", "tools")
CONTENT_DEPENDENCY_FILES = ("hotel-posts-telegram-main19.php",)
MAX_DEPENDENCY_BYTES = 8 * 1024 * 1024
MAX_DEPENDENCIES = 2048


def git(app, *args):
    return subprocess.check_output(["git", "-C", str(app), *args], timeout=15)


def inventory(app, sha):
    result = {}
    records = git(app, "ls-tree", "-rz", "--full-tree", sha, "--", *DEPENDENCY_ROOTS, *CONTENT_DEPENDENCY_FILES)
    if not records or not records.endswith(b"\0"):
        raise ValueError("installed dependency inventory is empty or incomplete")
    entries = records[:-1].split(b"\0")
    if len(entries) > MAX_DEPENDENCIES:
        raise ValueError("installed dependency inventory exceeds its limit")

    for entry in entries:
        metadata, raw_path = entry.split(b"\t", 1)
        mode, kind, expected_blob = metadata.split()
        name = raw_path.decode("ascii")
        parts = name.split("/")
        if (mode not in (b"100644", b"100755") or kind != b"blob"
                or not re.fullmatch(r"[a-zA-Z0-9._/-]+", name)
                or (parts[0] not in DEPENDENCY_ROOTS and name not in CONTENT_DEPENDENCY_FILES)
                or any(p in ("", ".", "..") for p in parts)
                or name in result):
            raise ValueError("invalid installed dependency entry")
        path = app / name
        before = path.lstat()
        if path.resolve(strict=True) != path or not stat.S_ISREG(before.st_mode) or before.st_size > MAX_DEPENDENCY_BYTES:
            raise ValueError("invalid installed dependency file")
        with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), "rb") as stream:
            opened = os.fstat(stream.fileno())
            if (opened.st_dev, opened.st_ino, opened.st_ctime_ns) != (before.st_dev, before.st_ino, before.st_ctime_ns):
                raise ValueError("installed dependency changed during opening")
            raw = stream.read(before.st_size + 1)
            final = os.fstat(stream.fileno())
        named = path.lstat()
        if (len(raw) != before.st_size or final.st_ctime_ns != before.st_ctime_ns
                or (named.st_dev, named.st_ino, named.st_ctime_ns) != (before.st_dev, before.st_ino, before.st_ctime_ns)):
            raise ValueError("installed dependency changed during hashing")
        header = f"blob {len(raw)}\0".encode("ascii")
        if hashlib.sha1(header + raw).hexdigest().encode("ascii") != expected_blob:
            raise ValueError("installed dependency differs from the deployment commit")
        result[name] = hashlib.sha256(raw).hexdigest()

    if {name.split("/", 1)[0] for name in result if "/" in name} != set(DEPENDENCY_ROOTS):
        raise ValueError("installed dependency inventory is missing a root")
    return result


def publish(app, expected_sha, closed_schema):
    if (not re.fullmatch(r"[0-9a-f]{40}", expected_sha)
            or closed_schema != "PENDING: 0\nCHECKSUM_MISMATCH: 0\n"
            or git(app, "rev-parse", "HEAD").decode("ascii").strip() != expected_sha):
        raise ValueError("installed commit or migration proof did not match")
    directory = app.parent / "max-search-bot-private-logs"
    if not directory.is_dir() or directory.resolve(strict=True) != directory:
        raise ValueError("invalid private receipt directory")
    receipt = directory / "app-writer-state.json"
    if receipt.exists() or receipt.is_symlink():
        raise ValueError("previous writer state was not invalidated")

    dependencies = inventory(app, expected_sha)
    if git(app, "rev-parse", "HEAD").decode("ascii").strip() != expected_sha:
        raise ValueError("installed commit changed during hashing")

    record = {
        "schema": "anytour.app-writer-state.v1",
        "app_sha": expected_sha,
        "pending": 0,
        "checksum_mismatch": 0,
        "dependencies_sha256": dependencies,
    }
    temporary = None
    try:
        with tempfile.NamedTemporaryFile(mode="w", encoding="ascii", dir=directory,
                                         prefix=".app-writer-state-", delete=False) as stream:
            temporary = Path(stream.name)
            json.dump(record, stream, sort_keys=True, separators=(",", ":"))
            stream.write("\n")
            stream.flush()
            os.fsync(stream.fileno())
        directory_fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            os.replace(temporary, receipt)
            try:
                os.fsync(directory_fd)
            except OSError:
                receipt.unlink()
                raise
        finally:
            os.close(directory_fd)
    finally:
        if temporary is not None:
            temporary.unlink(missing_ok=True)
    return len(dependencies)


if __name__ == "__main__":
    try:
        if len(sys.argv) != 2:
            raise ValueError("expected exactly one application SHA")
        dependencies = publish(Path.cwd(), sys.argv[1], sys.stdin.read(100))
        print(f"app_writer_state_sha={sys.argv[1]} dependencies={dependencies}")
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        print(f"app_writer_state_error={error}", file=sys.stderr)
        sys.exit(1)
