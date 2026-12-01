#!/usr/bin/env python3
"""Build unsigned v1 evidence from trusted Git objects, without a candidate checkout.

The caller separately proves release CI and the deployer checks the actual
installed predecessor under its lock. Run this script from the authority's
own checkout. No application PHP or files from a candidate worktree are used.
"""
import argparse
from pathlib import Path
import subprocess
import sys

# python -I excludes the script directory. Trust only this file's sibling.
sys.path.insert(0, str(Path(__file__).resolve().parent))
import price_publisher_compatibility as compat

# Read-only server observation 46372620913, plus the carrier with signed mode.
REFERENCE_APP = "6e0e1976c78ad9ede7e82458a6e3f5d6a2bed456"
FILES_SHA256 = "e610778c0d0d7a018f15050e774833295e2c764d8f428499139248384699f40a"
FIXTURE_SHA256 = "92e70de6445219a319916338d6449b5c98b57407980d724bf5cdc337ae180e9f"
PUBLISHER_COMMIT = "cf50387de969b3d41bf9d037e006aaa0e0e8f1a0"


def evidence(repo, installed, release):
    compat.require(compat.git(repo, "rev-parse", "--is-shallow-repository").strip() == b"false",
                   "complete APP commit graph required")
    compat.require(not compat.git(repo, "for-each-ref", "--format=%(refname)", "refs/replace/"),
                   "substituted Git objects are not authoritative")
    compat.commit(repo, REFERENCE_APP)
    compat.commit(repo, installed)
    compat.commit(repo, release)
    compat.git(repo, "merge-base", "--is-ancestor", REFERENCE_APP, installed)
    compat.git(repo, "merge-base", "--is-ancestor", installed, release)
    reference = compat.git(repo, "ls-tree", "-r", "-z", REFERENCE_APP, "--", *compat.FILES)
    migrations = compat.git(repo, "ls-tree", "-z", REFERENCE_APP, "--", "migrations")
    compat.require(migrations.startswith(b"040000 tree "), "reference migrations tree missing")

    for revision in dict.fromkeys((installed, release)):
        # Refuse even a common drift on both endpoints. The full migrations tree
        # covers new migrations outside the six PRICE SQL files.
        compat.require(compat.git(repo, "ls-tree", "-z", revision, "--", "migrations") == migrations,
                       "migrations require separate schema admission")
        # Production owns the local config.php directly required by the editor.
        compat.require(not compat.git(repo, "ls-tree", "-z", revision, "--", "config.php"),
                       "APP tracks the production config.php")
        # Compare tree entries before reading any blobs. An outsized replacement
        # or non-regular entry is refused without buffering candidate content.
        tree = compat.git(repo, "ls-tree", "-r", "-z", revision, "--", *compat.FILES)
        compat.require(tree == reference, "PRICE dependency bytes need independent review")

    files = compat.tracked_blobs(repo, release)
    compat.require(compat.sha256(compat.canonical(files)) == FILES_SHA256,
                   "PRICE reference SHA-256 differs from the observed inventory")

    return {
        "app_commit": release,
        "baseline_commit": installed,
        "changed_contract_files": [],
        "contract": compat.CONTRACT,
        "files": files,
        "fixture_sha256": FIXTURE_SHA256,
        "migration_delta": [],
        "publisher_commit": PUBLISHER_COMMIT,
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("object_repo", type=Path)
    parser.add_argument("installed")
    parser.add_argument("release")
    args = parser.parse_args()
    try:
        record = evidence(args.object_repo.resolve(strict=True), args.installed, args.release)
    except (OSError, ValueError, TypeError, subprocess.SubprocessError) as error:
        parser.exit(1, f"PRICE closure refused: {error}\n")
    sys.stdout.buffer.write(compat.canonical(record))


if __name__ == "__main__":
    main()
