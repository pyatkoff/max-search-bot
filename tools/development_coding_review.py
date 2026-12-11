#!/usr/bin/env python3
"""Independently check one producer patch in a separate disposable DEV sandbox.

The caller authenticates actual producer/reviewer runs and artifact digests.
This program neither acquires a claim nor attests canonical queue acceptance.
Never run candidate tests in a trusted controller or production environment.
"""
import argparse
import json
import os
import re
import stat
import subprocess
from pathlib import Path

from development_coding_pilot import (
    MAX_OUTPUT, Refused, SHA, candidate_tree, digest, git, inspect_patch,
    parse_spec, run_command, verify_base,
)

HEX64 = re.compile(r"[0-9a-f]{64}\Z")
RUN = re.compile(r"[A-Za-z0-9_-]{1,128}\Z")
PATCH_LIMIT = 128 * 1024
RECEIPT_LIMIT = 32768


def read_bounded(path, maximum):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        if not stat.S_ISREG(os.fstat(stream.fileno()).st_mode):
            raise Refused("artifact_not_regular")
        data = stream.read(maximum + 1)
    if not data or len(data) > maximum:
        raise Refused("artifact_size")
    return data


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise Refused("duplicate_receipt_field")
        result[key] = value
    return result


def check_proposal(raw, expected, spec, spec_hash, patch):
    if not HEX64.fullmatch(expected) or not raw or len(raw) > RECEIPT_LIMIT or digest(raw) != expected:
        raise Refused("producer_receipt_digest")
    p = json.loads(raw, object_pairs_hook=unique_object)
    if not isinstance(p, dict) or p.get("outcome") != "candidate_for_review" or p.get("release_authority") is not False:
        raise Refused("producer_not_candidate")
    if (p.get("task_id"), p.get("base_sha"), p.get("spec_sha256")) != (spec["task_id"], spec["base_sha"], spec_hash):
        raise Refused("producer_spec_mismatch")
    if type(p.get("test_exit")) is not int or p["test_exit"] != 0:
        raise Refused("producer_test_failed")
    if not isinstance(p.get("candidate_tree"), str) or not SHA.fullmatch(p["candidate_tree"]):
        raise Refused("producer_tree")
    if not isinstance(p.get("trace_sha256"), str) or not HEX64.fullmatch(p["trace_sha256"]):
        raise Refused("producer_trace")
    if not isinstance(p.get("thread_id"), str) or not p["thread_id"]:
        raise Refused("producer_thread")
    paths = p.get("paths")
    if (not isinstance(paths, list) or not paths or not all(isinstance(x, str) for x in paths)
            or paths != sorted(set(paths)) or not set(paths) <= set(spec["allowed_paths"])):
        raise Refused("producer_paths")
    if not patch or len(patch) > PATCH_LIMIT or p.get("patch_sha256") != digest(patch):
        raise Refused("producer_patch_digest")
    return p


def tree_paths(root, base, tree, allowed):
    rows = git(root, "diff-tree", "-r", "--raw", "--no-abbrev", "--no-renames", "-z", base, tree).split(b"\0")
    if rows[-1] != b"" or len(rows) < 3 or len(rows) % 2 != 1:
        raise Refused("tree_diff_invalid")
    paths = []
    for i in range(0, len(rows) - 1, 2):
        fields = rows[i].split()
        if (len(fields) != 5 or fields[0] not in (b":100644", b":100755")
                or fields[1] != fields[0][1:] or fields[-1] != b"M"):
            raise Refused("tree_non_modification")
        name = rows[i + 1].decode("utf-8", "strict")
        if name not in allowed or name in paths:
            raise Refused("tree_out_of_scope")
        paths.append(name)
    return sorted(paths)


def review(root, output, raw_spec, spec_hash, patch, raw_proposal, proposal_hash,
           producer_run, reviewer_run, *, driver=run_command):
    if not RUN.fullmatch(producer_run) or not RUN.fullmatch(reviewer_run) or producer_run == reviewer_run:
        raise Refused("distinct_original_runs_required")
    spec = parse_spec(raw_spec, spec_hash)
    proposal = check_proposal(raw_proposal, proposal_hash, spec, spec_hash, patch)
    root, output = Path(root).resolve(), Path(output).resolve()
    if root == output or root in output.parents or output in root.parents:
        raise Refused("receipt_must_be_separate")
    verify_base(root, spec)
    # Apply only in an independent scratch index first, before executing any test.
    derived = candidate_tree(root, spec, patch)
    paths = tree_paths(root, spec["base_sha"], derived, spec["allowed_paths"])
    if derived != proposal["candidate_tree"] or paths != proposal["paths"]:
        raise Refused("independent_tree_mismatch")
    output.mkdir(mode=0o700, parents=False, exist_ok=False)
    result = {"task_id": spec["task_id"], "spec_sha256": spec_hash,
              "base_sha": spec["base_sha"], "producer_run_id": producer_run,
              "reviewer_run_id": reviewer_run, "producer_receipt_sha256": proposal_hash,
              "patch_sha256": digest(patch), "candidate_tree": derived, "paths": paths,
              "outcome": "unknown", "release_authority": False, "queue_accepted": False}
    try:
        git(root, "apply", "--index", "--check", "--whitespace=error", data=patch)
        git(root, "apply", "--index", "--whitespace=error", data=patch)
        before, before_paths = inspect_patch(root, spec)
        if before_paths != paths or candidate_tree(root, spec, before) != derived:
            raise Refused("applied_tree_mismatch")
        exit_code = driver(spec["test_argv"], root, output / "test.stdout", output / "test.stderr", b"", 120)
        after, after_paths = inspect_patch(root, spec)
        if after != before or after_paths != paths or candidate_tree(root, spec, after) != derived:
            raise Refused("review_test_mutated_source")
        result.update(test_exit=exit_code,
                      test_stdout_sha256=digest(read_bounded(output / "test.stdout", MAX_OUTPUT)) if (output / "test.stdout").stat().st_size else digest(b""),
                      test_stderr_sha256=digest(read_bounded(output / "test.stderr", MAX_OUTPUT)) if (output / "test.stderr").stat().st_size else digest(b""),
                      outcome="source_verified" if exit_code == 0 else "source_rejected")
    except Refused as e:
        result["reason"] = str(e)
    except (OSError, ValueError, TypeError, subprocess.SubprocessError):
        result["reason"] = "review_unavailable_or_unknown"
    temporary = output / "review.tmp"
    temporary.write_text(json.dumps(result, sort_keys=True) + "\n")
    os.replace(temporary, output / "review.json")
    return result


def main():
    p = argparse.ArgumentParser(description=__doc__)
    for arg in ("workspace", "result-dir", "spec", "patch", "producer-receipt"):
        p.add_argument("--" + arg, required=True, type=Path)
    for arg in ("spec-sha256", "producer-receipt-sha256", "producer-run-id", "reviewer-run-id"):
        p.add_argument("--" + arg, required=True)
    p.add_argument("--isolated-review-approved", action="store_true", required=True)
    a = p.parse_args()
    try:
        r = review(a.workspace, a.result_dir, read_bounded(a.spec, 32768), a.spec_sha256,
                   read_bounded(a.patch, PATCH_LIMIT), read_bounded(a.producer_receipt, RECEIPT_LIMIT),
                   a.producer_receipt_sha256, a.producer_run_id, a.reviewer_run_id)
    except (Refused, FileExistsError, OSError, ValueError, TypeError, subprocess.SubprocessError):
        print('{"outcome":"refused_or_existing","queue_accepted":false,"release_authority":false}')
        return 2
    print(json.dumps({"outcome": r["outcome"], "queue_accepted": False, "release_authority": False}))
    return 0 if r["outcome"] == "source_verified" else 1


if __name__ == "__main__":
    raise SystemExit(main())
