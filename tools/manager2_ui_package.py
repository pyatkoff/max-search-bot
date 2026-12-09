#!/usr/bin/env python3
"""Build a versioned package of the static Manager2 interface from checked Git objects."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess

ASSETS = (
    "manager2/assets/admin.css",
    "manager2/assets/manager2.css",
    "manager2/assets/manager2.js",
    "manager2/assets/reply-editor.js",
    "manager2/assets/request-profile-panel.js",
)
SHA = re.compile(r"[a-f0-9]{40}")
MAX_ASSET_BYTES = 1024 * 1024


def git(repo, *args):
    return subprocess.check_output(
        ["git", "-C", str(repo), *args], stderr=subprocess.DEVNULL, timeout=30
    )


def changed_assets(repo, base, source):
    if not SHA.fullmatch(base) or not SHA.fullmatch(source):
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
    except (subprocess.SubprocessError, UnicodeError):
        return ()
    if len(fields) % 2:
        return ()
    changes = tuple(zip(fields[::2], fields[1::2]))
    if any(status != "M" or path not in ASSETS for status, path in changes):
        return ()
    # Even an unchanged file is shipped as a member of the same version.
    for path in ASSETS:
        entry = git(repo, "ls-tree", source, "--", path)
        if not re.fullmatch(rb"100644 blob [a-f0-9]{40}\t" + re.escape(path.encode()) + rb"\n", entry):
            return ()
    return tuple(sorted(path for _, path in changes))


def build(repo, base, source, output):
    changes = changed_assets(repo, base, source)
    if not changes:
        raise ValueError("manager2_requires_core")
    files = {}
    manifest = {"schema": "anytour.manager2-ui.v1", "base": base, "source": source, "assets": {}}
    for path in ASSETS:
        name = path.rsplit("/", 1)[1]
        if not 0 < int(git(repo, "cat-file", "-s", f"{source}:{path}")) <= MAX_ASSET_BYTES:
            raise ValueError("invalid_manager2_asset_size")
        data = git(repo, "show", f"{source}:{path}")
        data.decode("utf-8")
        files[name] = data
        manifest["assets"][name] = hashlib.sha256(data).hexdigest()
    wire = (json.dumps(manifest, separators=(",", ":"), sort_keys=True) + "\n").encode()
    output.mkdir(mode=0o700)
    for name, data in files.items():
        (output / name).write_bytes(data)
    (output / "manifest.json").write_bytes(wire)
    return hashlib.sha256(wire).hexdigest()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repository", type=Path, required=True)
    parser.add_argument("--base", required=True)
    parser.add_argument("--source", required=True)
    parser.add_argument("--output", type=Path)
    args = parser.parse_args()
    try:
        if args.output is None:
            print("manager2-ui" if changed_assets(args.repository, args.base, args.source) else "core")
        else:
            print(build(args.repository, args.base, args.source, args.output))
    except (ValueError, OSError, subprocess.SubprocessError, UnicodeError):
        parser.exit(1, "Manager2 package refused\n")


if __name__ == "__main__":
    main()
