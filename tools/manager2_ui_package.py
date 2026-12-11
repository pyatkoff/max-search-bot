#!/usr/bin/env python3
"""Build a versioned package of static Manager UI from checked Git objects."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess

ASSETS = (
    "manager2/assets/admin.css",
    "manager2/assets/manager2.css",
    "manager2/assets/manager2.js",
    "manager2/assets/reply-editor.js",
    "manager2/assets/request-profile-panel.js",
)
MANAGER3_ASSETS = ("manager3/assets/manager3.css", "manager3/assets/manager3.js")
COMPONENTS = {"manager2": ASSETS, "manager3": MANAGER3_ASSETS}
SHA = re.compile(r"[a-f0-9]{40}")
DIGEST = re.compile(r"[a-f0-9]{64}")
MAX_ASSET_BYTES = 1024 * 1024


def git(repo, *args):
    return subprocess.check_output(
        ["git", "--no-replace-objects", "-C", str(repo), *args],
        env={key: value for key, value in os.environ.items() if not key.startswith("GIT_")},
        stderr=subprocess.DEVNULL, timeout=30
    )


def changed_assets(repo, base, source, component="manager2"):
    assets = COMPONENTS.get(component)
    if assets is None or not SHA.fullmatch(base) or not SHA.fullmatch(source):
        return ()
    try:
        if any(git(repo, "rev-parse", sha + "^{commit}").decode().strip() != sha
               for sha in (base, source)):
            return ()
        git(repo, "merge-base", "--is-ancestor", base, source)
        raw = git(repo, "diff", "--name-status", "-z", "--no-renames", base, source, "--")
        if not raw:
            return ()
        fields = raw.decode("ascii").removesuffix("\0").split("\0")
        if len(fields) % 2:
            return ()
        changes = tuple(zip(fields[::2], fields[1::2]))
        if any(status != "M" or path not in assets for status, path in changes):
            return ()
        # Both endpoints must contain ordinary existing assets, including unchanged members.
        for sha in (base, source):
            for path in assets:
                entry = git(repo, "ls-tree", sha, "--", path)
                if not re.fullmatch(rb"100644 blob [a-f0-9]{40}\t" + re.escape(path.encode()) + rb"\n", entry):
                    return ()
    except (subprocess.SubprocessError, UnicodeError):
        return ()
    return tuple(sorted(path for _, path in changes))


def package_bytes(repo, base, source, component="manager2"):
    changes = changed_assets(repo, base, source, component)
    if not changes:
        raise ValueError(component + "_requires_core")
    files = {}
    manifest = {"schema": "anytour." + component + "-ui.v1", "base": base}
    # Preserve the installed M2 wire format. M3.1 has an ordered three-key
    # reader contract; its exact source must be proven by the existing artifact
    # admission/receipt, not inferred from the content digest alone.
    if component == "manager2":
        manifest["source"] = source
    manifest["assets"] = {}
    for path in COMPONENTS[component]:
        name = path.rsplit("/", 1)[1]
        if not 0 < int(git(repo, "cat-file", "-s", f"{source}:{path}")) <= MAX_ASSET_BYTES:
            raise ValueError("invalid_" + component + "_asset_size")
        data = git(repo, "show", f"{source}:{path}")
        data.decode("utf-8")
        files[name] = data
        manifest["assets"][name] = hashlib.sha256(data).hexdigest()
    wire = (json.dumps(manifest, separators=(",", ":"), sort_keys=component == "manager2") + "\n").encode()
    return files, wire


def build(repo, base, source, output, component="manager2"):
    files, wire = package_bytes(repo, base, source, component)
    output.mkdir(mode=0o700)
    for name, data in files.items():
        (output / name).write_bytes(data)
    (output / "manifest.json").write_bytes(wire)
    return hashlib.sha256(wire).hexdigest()


def file_identity(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_size,
            info.st_mtime_ns, info.st_ctime_ns)


def verify_member(directory_fd, name, expected):
    before = os.stat(name, dir_fd=directory_fd, follow_symlinks=False)
    if not stat.S_ISREG(before.st_mode) or before.st_size != len(expected):
        raise ValueError("invalid_ui_package_member")
    fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory_fd)
    with os.fdopen(fd, "rb") as stream:
        opened = os.fstat(stream.fileno())
        if file_identity(opened) != file_identity(before):
            raise ValueError("ui_package_member_changed")
        actual = stream.read(len(expected) + 1)
        final = os.fstat(stream.fileno())
    named = os.stat(name, dir_fd=directory_fd, follow_symlinks=False)
    if (actual != expected or file_identity(final) != file_identity(before)
            or file_identity(named) != file_identity(before)):
        raise ValueError("ui_package_member_changed")


def verify(repo, base, source, directory, expected_manifest_sha, component="manager2"):
    """Verify already downloaded bytes against exact Git objects, without writing.

    This is content proof, not GitHub artifact-ID, archive, CI or activation
    authority. The existing publisher must authenticate those independently
    and keep the verified private staging directory through its transport.
    """
    if not DIGEST.fullmatch(expected_manifest_sha):
        raise ValueError("invalid_ui_manifest_digest")
    files, wire = package_bytes(repo, base, source, component)
    actual_digest = hashlib.sha256(wire).hexdigest()
    if actual_digest != expected_manifest_sha:
        raise ValueError("ui_manifest_source_mismatch")
    expected = {**files, "manifest.json": wire}
    directory = Path(directory).absolute()
    if directory.resolve(strict=True) != directory:
        raise ValueError("invalid_ui_package_directory")
    fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        before = os.fstat(fd)
        if (file_identity(before) != file_identity(directory.lstat())
                or set(os.listdir(fd)) != set(expected)):
            raise ValueError("ui_package_members_changed")
        for name, content in expected.items():
            verify_member(fd, name, content)
        if (set(os.listdir(fd)) != set(expected)
                or file_identity(os.fstat(fd)) != file_identity(before)
                or file_identity(directory.lstat()) != file_identity(before)):
            raise ValueError("ui_package_directory_changed")
    finally:
        os.close(fd)
    return {"component": component, "base": base, "source": source,
            "manifest_sha256": actual_digest,
            "version": actual_digest + "-" + hashlib.sha256(base.encode("ascii")).hexdigest(),
            "members": len(expected)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repository", type=Path, required=True)
    parser.add_argument("--base", required=True)
    parser.add_argument("--source", required=True)
    parser.add_argument("--component", choices=tuple(COMPONENTS), default="manager2")
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--output", type=Path)
    mode.add_argument("--verify-directory", type=Path)
    parser.add_argument("--expected-manifest-sha")
    args = parser.parse_args()
    if (args.verify_directory is None) != (args.expected_manifest_sha is None):
        parser.error("--verify-directory and --expected-manifest-sha must be supplied together")
    try:
        if args.verify_directory is not None:
            print(json.dumps(verify(args.repository, args.base, args.source, args.verify_directory,
                                    args.expected_manifest_sha, args.component), separators=(",", ":")))
        elif args.output is None:
            print(args.component + "-ui" if changed_assets(args.repository, args.base, args.source, args.component) else "core")
        else:
            print(build(args.repository, args.base, args.source, args.output, args.component))
    except (ValueError, OSError, subprocess.SubprocessError, UnicodeError):
        parser.exit(1, args.component.capitalize() + " package refused\n")


if __name__ == "__main__":
    main()
