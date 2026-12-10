#!/usr/bin/env python3
"""Build a versioned package of static Manager UI from checked Git objects."""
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
MANAGER3_ASSETS = ("manager3/assets/manager3.css", "manager3/assets/manager3.js")
COMPONENTS = {"manager2": ASSETS, "manager3": MANAGER3_ASSETS}
SHA = re.compile(r"[a-f0-9]{40}")
MAX_ASSET_BYTES = 1024 * 1024


def git(repo, *args):
    return subprocess.check_output(
        ["git", "-C", str(repo), *args], stderr=subprocess.DEVNULL, timeout=30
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


def build(repo, base, source, output, component="manager2"):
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
    parser.add_argument("--component", choices=tuple(COMPONENTS), default="manager2")
    parser.add_argument("--output", type=Path)
    args = parser.parse_args()
    try:
        if args.output is None:
            print(args.component + "-ui" if changed_assets(args.repository, args.base, args.source, args.component) else "core")
        else:
            print(build(args.repository, args.base, args.source, args.output, args.component))
    except (ValueError, OSError, subprocess.SubprocessError, UnicodeError):
        parser.exit(1, args.component.capitalize() + " package refused\n")


if __name__ == "__main__":
    main()
