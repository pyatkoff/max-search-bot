#!/usr/bin/env python3
"""One admitted source-only job in a disposable, externally isolated DEV checkout.

Not a queue, authorization service, production operator or GitHub publisher.
The existing dispatcher must authenticate the claim, budget and immutable spec.
Only run the CLI on a dedicated sandbox with a pinned Codex installation.
"""
import argparse
import hashlib
import json
import os
import re
import resource
import signal
import stat
import subprocess
import tempfile
from pathlib import Path


MAX_OUTPUT = 4 * 1024 * 1024
PATH = re.compile(r"(?:docs|services|manager3|tests)/[A-Za-z0-9_./-]+\Z")
SHA = re.compile(r"[0-9a-f]{40}\Z")
TASK = re.compile(r"[A-Za-z0-9_-]{1,80}\Z")
FIELDS = {"task_id", "base_sha", "allowed_paths", "prompt", "test_argv"}


class Refused(Exception):
    pass


def digest(data):
    return hashlib.sha256(data).hexdigest()


def parse_spec(raw, expected):
    if len(raw) > 32768 or digest(raw) != expected:
        raise Refused("spec_digest_or_size")
    s = json.loads(raw)
    if not isinstance(s, dict) or set(s) != FIELDS:
        raise Refused("spec_fields")
    if not isinstance(s["task_id"], str) or not TASK.fullmatch(s["task_id"]):
        raise Refused("task_id")
    if not isinstance(s["base_sha"], str) or not SHA.fullmatch(s["base_sha"]):
        raise Refused("base_sha")
    paths = s["allowed_paths"]
    if not isinstance(paths, list) or not 1 <= len(paths) <= 8:
        raise Refused("paths")
    for p in paths:
        if not isinstance(p, str) or not PATH.fullmatch(p) or any(
            x in ("", ".", "..") or x.startswith(".") for x in p.split("/")
        ):
            raise Refused("path_scope")
    if len(set(paths)) != len(paths):
        raise Refused("duplicate_path")
    prompt = s["prompt"]
    if not isinstance(prompt, str) or not 1 <= len(prompt) <= 16000:
        raise Refused("prompt")
    # The acceptance command is part of the already reviewed, hash-bound spec.
    # Even permitted test code must execute inside the isolated DEV environment.
    argv = s["test_argv"]
    if not isinstance(argv, list) or len(argv) != 2 or not all(
        isinstance(x, str) and 0 < len(x) <= 512 and "\x00" not in x for x in argv
    ) or argv[0] not in ("php", "python3", "node") or not re.fullmatch(
        r"tests/[A-Za-z0-9_./-]+", argv[1]
    ) or any(x in ("", ".", "..") or x.startswith(".") for x in argv[1].split("/")) or argv[1] in paths:
        raise Refused("test_contract")
    return s


def git(root, *args, env=None, data=None):
    # Never invoke a shell. The caller provides a trusted disposable Git repo.
    p = subprocess.run(["git", "-c", "core.hooksPath=/dev/null", *args],
                       cwd=root, env=env, input=data, stdout=subprocess.PIPE,
                       stderr=subprocess.PIPE, timeout=30, check=False)
    if p.returncode:
        raise Refused("git_check_failed")
    return p.stdout


def regular(root, name):
    p = root / name
    if not p.is_file() or p.resolve() != p or not stat.S_ISREG(p.lstat().st_mode):
        raise Refused("non_regular_path")


def verify_base(root, spec):
    if git(root, "rev-parse", "--show-toplevel").decode().strip() != str(root):
        raise Refused("not_repo_root")
    if git(root, "rev-parse", "HEAD").decode().strip() != spec["base_sha"]:
        raise Refused("base_changed")
    if git(root, "remote").strip():
        raise Refused("remote_present")
    if git(root, "status", "--porcelain=v1", "-z", "--untracked-files=all", "--ignored=matching"):
        raise Refused("dirty_base")
    for name in spec["allowed_paths"] + [spec["test_argv"][1]]:
        regular(root, name)
        git(root, "ls-files", "--error-unmatch", "--", name)


def inspect_patch(root, spec):
    if git(root, "rev-parse", "HEAD").decode().strip() != spec["base_sha"]:
        raise Refused("head_moved")
    if git(root, "remote").strip():
        raise Refused("remote_present")
    status = git(root, "status", "--porcelain=v1", "-z", "--untracked-files=all", "--ignored=matching")
    if not status:
        raise Refused("empty_patch")
    changed = []
    for row in status.rstrip(b"\0").split(b"\0"):
        if row[:3] not in (b" M ", b"M  ", b"MM "):
            raise Refused("non_modification")
        name = row[3:].decode("utf-8", "strict")
        if name not in spec["allowed_paths"] or name in changed:
            raise Refused("out_of_scope")
        regular(root, name)
        changed.append(name)
    if git(root, "diff", "--summary", "HEAD", "--"):
        raise Refused("mode_or_type_change")
    git(root, "diff", "--check", "HEAD", "--")
    patch = git(root, "diff", "--no-ext-diff", "--no-textconv", "--no-renames", "HEAD", "--")
    if not patch or len(patch) > 128 * 1024 or b"Binary files " in patch:
        raise Refused("patch_size_or_binary")
    return patch, sorted(changed)


def candidate_tree(root, spec, patch):
    # Compute the proposed tree without committing or replacing the working index.
    with tempfile.TemporaryDirectory(prefix="dev-pilot-index-") as temp:
        env = dict(os.environ, GIT_INDEX_FILE=str(Path(temp) / "index"))
        git(root, "read-tree", spec["base_sha"], env=env)
        git(root, "apply", "--cached", "--check", env=env, data=patch)
        git(root, "apply", "--cached", env=env, data=patch)
        tree = git(root, "write-tree", env=env).decode().strip()
    if not SHA.fullmatch(tree):
        raise Refused("tree_unavailable")
    return tree


def run_command(argv, cwd, out, err, stdin, timeout):
    def limit():
        resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_OUTPUT, MAX_OUTPUT))
    # The outer sandbox still supplies the OS isolation. Do not inherit APP
    # environment or production credentials. Test subprocess gets no model key.
    names = ("PATH", "LANG", "LC_ALL", "TZ", "HOME", "CODEX_HOME", "OPENAI_API_KEY") if argv[0] == "codex" else ("PATH", "LANG", "LC_ALL", "TZ")
    env = {k: os.environ[k] for k in names if k in os.environ}
    if argv[0] != "codex":
        env["HOME"] = "/nonexistent"
        env["PYTHONDONTWRITEBYTECODE"] = "1"
    with out.open("xb") as stdout, err.open("xb") as stderr:
        p = subprocess.Popen(argv, cwd=cwd, env=env, stdin=subprocess.PIPE, stdout=stdout,
                             stderr=stderr, start_new_session=True, preexec_fn=limit)
        try:
            p.communicate(input=stdin, timeout=timeout)
        except subprocess.TimeoutExpired:
            os.killpg(p.pid, signal.SIGKILL)
            p.wait()
            raise Refused("timeout_unknown")
    if out.stat().st_size >= MAX_OUTPUT or err.stat().st_size >= MAX_OUTPUT:
        raise Refused("output_limit_unknown")
    return p.returncode


def parse_trace(raw):
    if not raw or len(raw) >= MAX_OUTPUT:
        raise Refused("trace_unavailable")
    events = [json.loads(x) for x in raw.splitlines() if x.strip()]
    starts = [x.get("thread_id") for x in events if x.get("type") == "thread.started"]
    ends = [x for x in events if x.get("type") == "turn.completed"]
    if len(starts) != 1 or not isinstance(starts[0], str) or not starts[0] or len(ends) != 1 or any(
        x.get("type") in ("error", "turn.failed") for x in events
    ):
        raise Refused("turn_not_confirmed")
    return starts[0]


def execute(root, result_dir, raw, expected, agent_argv, *, driver=run_command):
    root = Path(root).resolve()
    result_dir = Path(result_dir).resolve()
    spec = parse_spec(raw, expected)
    if result_dir == root or root in result_dir.parents or result_dir in root.parents:
        raise Refused("receipt_must_be_separate")
    verify_base(root, spec)
    # A local once-only output guard. The existing DEV claim is still authoritative.
    result_dir.mkdir(mode=0o700, parents=False, exist_ok=False)
    (result_dir / "spec.json").write_bytes(raw)
    (result_dir / "started.json").write_text(json.dumps({"task_id": spec["task_id"], "spec_sha256": expected}))
    receipt = {"task_id": spec["task_id"], "spec_sha256": expected,
               "base_sha": spec["base_sha"], "release_authority": False,
               "outcome": "unknown"}
    try:
        prompt = "Work only on these existing files: " + ", ".join(spec["allowed_paths"]) + "\nDo not commit, push or deploy.\n" + spec["prompt"]
        code = driver(agent_argv, root, result_dir / "agent.jsonl", result_dir / "agent.stderr", prompt.encode(), 600)
        if code != 0:
            raise Refused("agent_nonzero_unknown")
        receipt["thread_id"] = parse_trace((result_dir / "agent.jsonl").read_bytes())
        patch, paths = inspect_patch(root, spec)
        code = driver(spec["test_argv"], root, result_dir / "test.stdout", result_dir / "test.stderr", b"", 120)
        after, after_paths = inspect_patch(root, spec)
        if patch != after or paths != after_paths:
            raise Refused("test_mutated_source")
        (result_dir / "candidate.patch").write_bytes(patch)
        receipt.update(patch_sha256=digest(patch), candidate_tree=candidate_tree(root, spec, patch), paths=paths, test_exit=code,
                       trace_sha256=digest((result_dir / "agent.jsonl").read_bytes()),
                       outcome="candidate_for_review" if code == 0 else "terminal_blocked")
    except Refused as e:
        receipt["reason"] = str(e)
    except (OSError, ValueError, TypeError, AttributeError, subprocess.SubprocessError):
        receipt["reason"] = "execution_unavailable_or_unknown"
    # This is an executor report, never a queue acceptance or release receipt.
    tmp = result_dir / "receipt.tmp"
    tmp.write_text(json.dumps(receipt, sort_keys=True) + "\n")
    os.replace(tmp, result_dir / "receipt.json")
    return receipt


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--workspace", required=True, type=Path)
    p.add_argument("--result-dir", required=True, type=Path)
    p.add_argument("--spec", required=True, type=Path)
    p.add_argument("--spec-sha256", required=True)
    p.add_argument("--isolated-dev-approved", action="store_true", required=True)
    a = p.parse_args()
    # This flag records caller intent; it is not proof of OS isolation or budget.
    try:
        r = execute(a.workspace, a.result_dir, a.spec.read_bytes(), a.spec_sha256,
                    ["codex", "exec", "--json", "--sandbox", "workspace-write", "--ask-for-approval", "never", "-"])
    except (Refused, FileExistsError, OSError, ValueError, subprocess.SubprocessError):
        print('{"outcome":"refused_or_existing","release_authority":false}')
        return 2
    print(json.dumps({"outcome": r["outcome"], "release_authority": False, "task_id": r["task_id"]}))
    return 0 if r["outcome"] == "candidate_for_review" else 1


if __name__ == "__main__":
    raise SystemExit(main())
