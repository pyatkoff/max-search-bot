#!/usr/bin/env python3
"""Resume approved, private archive batches on the local Qwen endpoint."""

import argparse
import fcntl
import hashlib
import json
import os
import re
import stat
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path

MODEL = "qwen4-anytour"
ENDPOINT = "http://127.0.0.1:8088/v1/chat/completions"
ID = re.compile(r"[a-z0-9][a-z0-9_-]{0,62}\Z")
LIMIT = 256 * 1024
ACTIONS = {"clarify", "answer_question", "check_offer", "prepare_selection", "no_contact"}


class LocalOnly(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def encode(obj):
    return json.dumps(obj, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()


def digest(obj):
    return hashlib.sha256(encode(obj)).hexdigest()


def read_private(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
    with os.fdopen(fd, "rb") as stream:
        info = os.fstat(stream.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
            raise ValueError("private_file_required")
        data = stream.read(LIMIT + 1)
    if not data or len(data) > LIMIT:
        raise ValueError("file_size")
    return json.loads(data)


def atomic_write(path, data, exclusive=False):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as f:
        tmp = Path(f.name)
        try:
            f.write(encode(data) + b"\n")
            f.flush()
            os.fsync(f.fileno())
            if exclusive:
                os.link(tmp, path)
            else:
                os.replace(tmp, path)
            dir_fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(dir_fd)
            finally:
                os.close(dir_fd)
        finally:
            tmp.unlink(missing_ok=True)


def private_directory(path):
    path.mkdir(mode=0o700, exist_ok=True)
    info = path.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
        raise ValueError("private_directory_required")


def prepare_batch(path):
    batch = read_private(path)
    if not isinstance(batch, dict) or set(batch) != {"system", "dialogues"}:
        raise ValueError("batch_shape")
    system = batch["system"]
    dialogues = batch["dialogues"]
    if not isinstance(system, str) or not system.strip() or len(system) > 8000:
        raise ValueError("prompt")
    if not isinstance(dialogues, dict) or not 1 <= len(dialogues) <= 10:
        raise ValueError("dialogues")
    jobs = []
    for name, dialogue in sorted(dialogues.items()):
        if not ID.fullmatch(name) or not isinstance(dialogue, list) or not 1 <= len(dialogue) <= 80:
            raise ValueError("dialogue")
        prefix = []
        for msg in dialogue:
            if (
                not isinstance(msg, dict) or set(msg) != {"role", "text"}
                or msg["role"] not in ("customer", "manager", "bot")
                or not isinstance(msg["text"], str) or len(msg["text"]) > 3000
            ):
                raise ValueError("message")
            prefix.append(msg)
            if msg["role"] == "customer" and msg["text"].strip():
                user = encode({"history_complete": False, "messages": prefix}).decode()
                if len(user.encode()) > 18000:
                    raise ValueError("prefix_too_long")
                jobs.append((name, len(prefix), system, user))
    if not 1 <= len(jobs) <= 100:
        raise ValueError("steps")
    return jobs, digest(batch)


def request_qwen(system, user):
    arguments = {
        "model": MODEL, "stream": False, "temperature": 0, "max_tokens": 420,
        "messages": [{"role": "system", "content": system}, {"role": "user", "content": user}],
        "response_format": {"type": "json_object"},
        "chat_template_kwargs": {"enable_thinking": False},
    }
    request = urllib.request.Request(
        ENDPOINT, data=encode(arguments), headers={"Content-Type": "application/json"},
    )
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), LocalOnly())
    with opener.open(request, timeout=70) as response:
        payload = response.read(24577)
    if len(payload) > 24576:
        raise ValueError("response_length")
    result = json.loads(payload)
    choice, = result["choices"]
    if result["model"] != MODEL or choice["finish_reason"] != "stop":
        raise ValueError("model_or_response")
    proposal = json.loads(choice["message"]["content"])
    if (
        not isinstance(proposal, dict) or set(proposal) != {"next_action", "draft", "rationale"}
        or proposal["next_action"] not in ACTIONS
        or not isinstance(proposal["rationale"], str) or not proposal["rationale"].strip()
        or (proposal["draft"] is not None and not isinstance(proposal["draft"], str))
        or (proposal["next_action"] == "no_contact" and proposal["draft"] is not None)
        or (proposal["next_action"] in ("clarify", "answer_question") and not (proposal["draft"] or "").strip())
    ):
        raise ValueError("proposal")
    return proposal


def process(root, run, infer=request_qwen):
    queue = root / "queue"
    records = root / "records"
    seals = root / "batches"
    for directory in (root, queue, records, seals):
        private_directory(directory)
    with (root / "worker.lock").open("a") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return {"status": "busy"}
        totals = dict(ready=0, pending=0, unknown=0, failed=0, invalid_batches=0)
        tasks = []
        batches = sorted(queue.glob("*.json"))
        if len(batches) > 100:
            return {"status": "archive_required", "batches": len(batches)}
        for path in batches:
            try:
                if not ID.fullmatch(path.stem):
                    raise ValueError("batch_name")
                jobs, batch_sha = prepare_batch(path)
                seal = seals / (path.stem + ".json")
                pinned = read_private(seal) if seal.exists() else None
                if pinned is not None and pinned != {"sha256": batch_sha}:
                    raise ValueError("batch_changed")
                if pinned is None and run:
                    atomic_write(seal, {"sha256": batch_sha}, exclusive=True)
            except (OSError, ValueError, TypeError):
                totals["invalid_batches"] += 1
                continue
            for name, number, system, user in jobs:
                key = digest([MODEL, batch_sha, name, number])
                claim = records / (key + ".started")
                result = records / (key + ".json")
                if result.exists():
                    item = read_private(result)
                    if not isinstance(item, dict) or item.get("status") not in ("ready", "failed"):
                        raise ValueError("invalid_result")
                    totals[item["status"]] += 1
                elif claim.exists():
                    totals["unknown"] += 1
                else:
                    totals["pending"] += 1
                    tasks.append((claim, result, path.stem, name, number, system, user))
        if not run:
            return {"status": "readback", **totals}
        if not tasks:
            return {"status": "idle", **totals}
        claim, result, batch, name, number, system, user = tasks[0]
        item = {"model": MODEL, "batch": batch, "dialogue": name, "step": number,
                "input_sha256": digest([system, user]), "started_at": int(time.time())}
        atomic_write(claim, item, exclusive=True)
        started = time.monotonic()
        try:
            item.update(status="ready", proposal=infer(system, user))
        except (ValueError, KeyError, TypeError, OSError):
            item.update(status="failed")
        item["seconds"] = round(time.monotonic() - started, 3)
        atomic_write(result, item, exclusive=True)
        totals[item["status"]] += 1
        totals["pending"] -= 1
        return {"status": item["status"], **totals}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("command", choices=("status", "tick"))
    parser.add_argument("root", type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    try:
        if not args.root.is_absolute() or args.root != args.root.resolve():
            raise ValueError("root_required")
        state = process(args.root, args.command == "tick")
        print(encode(state).decode())
    except (OSError, ValueError, TypeError):
        print('{"status":"blocked"}')
        raise SystemExit(1)


if __name__ == "__main__":
    main()
