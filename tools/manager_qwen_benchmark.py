#!/usr/bin/env python3
"""Measure the existing Qwen4 service on the VPS.

Synthetic API baseline: python3 tools/manager_qwen_benchmark.py api
Private paired replay: python3 tools/manager_qwen_benchmark.py compare-archive WORKER ROOT
CPU comparison: python3 tools/manager_qwen_benchmark.py cpu /path/to/llama-bench /path/to/model.gguf
Add --quick for a short screening run. Incomplete CPU runs report validated rows
and return a nonzero exit status.
Run the CPU matrix when there is headroom for another model mapping. The tool
does not start or reconfigure the running llama-server or change the cron.
Private replay inputs and responses are never included in the output.
"""

import argparse
import http.client
import json
import math
import runpy
import statistics
import subprocess
import sys
import time
from pathlib import Path


THREADS = (4, 8, 12, 16)
PROMPT_LENGTHS = (512, 2048)
GENERATED_LENGTH = 128
MODEL = "qwen4-anytour"
SYSTEM = (
    'Подготовь частный черновик менеджера на русском. Верни JSON с полями '
    'next_action, draft и rationale. Используй только известные условия тура, '
    'не придумывай цену и не подтверждай наличие. Пиши кратко.'
)
SAMPLES = (
    'Клиент: «Ищем тур в Турцию». Менеджер: «Откуда вылетаете?» '
    'Клиент: «Из Москвы. Двое взрослых и ребёнок 8 лет».',
    'Клиент: «Изначально хотели Египет из Казани на 9 ночей, двое взрослых. '
    'Теперь выбрали Турцию. Бюджет до 180 тысяч, остальные условия те же».',
    'Менеджер ранее отправил подборку для вылета из Москвы 15 июня, 7 ночей, '
    'двое взрослых. Клиент: «Подборка не открывается. Можно проверить её?»',
)
PROFILES = (("current", False, 420), ("short", False, 160), ("thinking", True, 420))


def positive_number(value):
    return type(value) in (float, int) and math.isfinite(value) and value > 0


def measure_api(port, prompt):
    payload = {
        "model": MODEL, "stream": False, "temperature": 0, "max_tokens": 420,
        "messages": [{"role": "system", "content": SYSTEM}, {"role": "user", "content": prompt}],
        "response_format": {"type": "json_object"},
        "chat_template_kwargs": {"enable_thinking": False},
        "timings_per_token": True,
    }
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=75)
    started = time.monotonic()
    try:
        connection.request("POST", "/v1/chat/completions", json.dumps(payload).encode(),
                           {"Content-Type": "application/json"})
        response = connection.getresponse()
        if response.status != 200:
            raise ValueError(f"API HTTP {response.status}")
        raw = response.read(65537)
        if len(raw) > 65536:
            raise ValueError("API response exceeds size limit")
    finally:
        connection.close()
    elapsed_ms = round((time.monotonic() - started) * 1000)
    result = json.loads(raw)
    choice, = result["choices"]
    if result["model"] != MODEL or choice["finish_reason"] != "stop":
        raise ValueError("unexpected model or incomplete reply")
    draft = json.loads(choice["message"]["content"])
    if not isinstance(draft, dict) or set(draft) != {"next_action", "draft", "rationale"}:
        raise ValueError("unexpected draft schema")
    usage = result.get("usage", {})
    timings = result.get("timings", {})
    samples = {"elapsed_ms": elapsed_ms}
    for key in ("prompt_tokens", "completion_tokens"):
        value = usage.get(key)
        samples[key] = value if type(value) is int and value >= 0 else None
    for key in ("prompt_per_second", "predicted_per_second", "prompt_ms", "predicted_ms"):
        value = timings.get(key)
        samples[key] = value if positive_number(value) else None
    return samples


def api_benchmark(port):
    measure_api(port, 'Клиент: «Есть ли туры с вылетом из Санкт-Петербурга?»')
    samples = [measure_api(port, prompt) for prompt in SAMPLES]
    elapsed = sorted(sample["elapsed_ms"] for sample in samples)
    return {
        "mode": "api", "samples": samples,
        "median_elapsed_ms": statistics.median(elapsed),
        "max_elapsed_ms": elapsed[-1],
        "generation_timing_samples": sum(sample["predicted_per_second"] is not None for sample in samples),
    }


def archive_cases(worker, root):
    # Reuse the same input permissions, shape checks and chronological prefixes as the replay.
    prepare_batch = runpy.run_path(str(worker))["prepare_batch"]
    cases = []
    seen = set()
    batches = [(path.name, prepare_batch(path)[0])
               for path in sorted((root / "queue").glob("*.json"), reverse=True)]
    for terminal_step in (True, False):
        for batch, jobs in batches:
            candidates = list({job[0]: job for job in jobs}.values()) if terminal_step else jobs
            for name, step, system, prompt in candidates:
                key = batch, name, step
                if key not in seen:
                    seen.add(key)
                    cases.append((system, prompt))
                if len(cases) == 5:
                    return cases
    raise ValueError("insufficient archive steps")


def stream_sample(port, system, prompt, thinking, max_tokens):
    payload = {
        "model": MODEL, "stream": True, "temperature": 0, "max_tokens": max_tokens,
        "messages": [{"role": "system", "content": system}, {"role": "user", "content": prompt}],
        "response_format": {"type": "json_object"},
        "chat_template_kwargs": {"enable_thinking": thinking},
        "stream_options": {"include_usage": True}, "timings_per_token": True,
    }
    started_at = time.time()
    started = time.monotonic()
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=75)
    first_generated = first_visible = finish = None
    content = []
    usage = timings = {}
    ended = False
    received = 0
    try:
        connection.request("POST", "/v1/chat/completions", json.dumps(payload).encode(),
                           {"Content-Type": "application/json"})
        response = connection.getresponse()
        if response.status != 200:
            raise ValueError(f"API HTTP {response.status}")
        for line in response:
            received += len(line)
            if received > 2**20:
                raise ValueError("API stream exceeds size limit")
            if not line.startswith(b"data:"):
                continue
            event = line[5:].strip()
            if event == b"[DONE]":
                ended = True
                break
            chunk = json.loads(event)
            if chunk.get("model", MODEL) != MODEL:
                raise ValueError("unexpected model")
            usage = chunk.get("usage") or usage
            timings = chunk.get("timings") or timings
            for choice in chunk.get("choices", []):
                delta = choice.get("delta", {})
                visible = delta.get("content")
                elapsed = round((time.monotonic() - started) * 1000)
                if first_generated is None and (visible or delta.get("reasoning_content")):
                    first_generated = elapsed
                if visible:
                    if first_visible is None:
                        first_visible = elapsed
                    content.append(visible)
                finish = choice.get("finish_reason") or finish
    finally:
        connection.close()
    if not ended or finish is None:
        raise ValueError("incomplete stream")

    proposal = None
    if finish == "stop":
        try:
            candidate = json.loads("".join(content))
        except ValueError:
            candidate = None
        if isinstance(candidate, dict) and set(candidate) == {"next_action", "draft", "rationale"}:
            action, draft, rationale = (candidate[field] for field in ("next_action", "draft", "rationale"))
            if (action in ("clarify", "answer_question", "check_offer", "prepare_selection", "no_contact")
                    and isinstance(rationale, str) and rationale.strip()
                    and (draft is None or isinstance(draft, str))
                    and (action != "no_contact" or draft is None)
                    and (action not in ("clarify", "answer_question") or (draft or "").strip())):
                proposal = candidate
    return {
        "started_at": round(started_at, 3),
        "elapsed_ms": round((time.monotonic() - started) * 1000),
        "first_generated_ms": first_generated, "first_visible_ms": first_visible,
        "completion_tokens": usage.get("completion_tokens"), "prompt_tokens": usage.get("prompt_tokens"),
        "generation_tok_per_s": timings.get("predicted_per_second"), "finish": finish,
        "valid": proposal is not None,
    }, proposal


def compare_archive(port, worker, root):
    cases = archive_cases(worker, root)
    measure_api(port, 'Клиент: «Есть ли туры с вылетом из Санкт-Петербурга?»')
    rows = []
    for index, (system, prompt) in enumerate(cases):
        samples, proposals = {}, {}
        offset = index % len(PROFILES)
        for name, thinking, max_tokens in PROFILES[offset:] + PROFILES[:offset]:
            try:
                samples[name], proposals[name] = stream_sample(port, system, prompt, thinking, max_tokens)
            except (OSError, http.client.HTTPException, TypeError, ValueError, KeyError) as error:
                samples[name], proposals[name] = {"error": type(error).__name__, "valid": False}, None
        current = proposals["current"]
        for name in ("short", "thinking"):
            other = proposals[name]
            samples[name]["same_proposal"] = bool(current and other and current == other)
            samples[name]["same_draft_and_action"] = bool(current and other and all(
                current[key] == other[key] for key in ("draft", "next_action")))
        rows.append(samples)
    return {"mode": "compare-archive", "cases": rows}


def cpu_benchmark(binary, model, quick=False):
    prompt_lengths, generation_length = ((384,), 48) if quick else (PROMPT_LENGTHS, GENERATED_LENGTH)
    repeats = 1 if quick else 3
    command = ["stdbuf", "-oL", binary, "-m", model, "-ngl", "0", "-r", str(repeats), "-o", "jsonl",
               "-p", ",".join(map(str, prompt_lengths)), "-n", str(generation_length),
               "-t", ",".join(map(str, THREADS))]
    if quick:
        command.append("--no-warmup")
    try:
        completed = subprocess.run(command, capture_output=True, timeout=510 if quick else 900)
        stdout, returncode = completed.stdout, completed.returncode
        status = "failed" if returncode else "complete"
    except subprocess.TimeoutExpired as error:
        stdout, returncode, status = error.stdout or b"", None, "timeout"

    # A terminated process can leave an unterminated JSON fragment. Keep only
    # whole records in that case, and validate every row we retain.
    lines = stdout.splitlines(keepends=True)
    if status != "complete" and lines and not lines[-1].endswith(b"\n"):
        lines.pop()
    output = [json.loads(line) for line in lines if line.strip()]
    expected = {(threads, prompt, 0) for threads in THREADS for prompt in prompt_lengths}
    expected.update((threads, 0, generation_length) for threads in THREADS)
    scores = {}
    builds = set()
    for row in output:
        key = (row["n_threads"], row["n_prompt"], row["n_gen"])
        if key not in expected or key in scores or not positive_number(row["avg_ts"]):
            raise ValueError("invalid or duplicate llama-bench result")
        scores[key] = round(row["avg_ts"], 3)
        builds.add(row["build_commit"])
    if len(builds) > 1:
        raise ValueError("mixed llama-bench builds")
    if status == "complete" and scores.keys() != expected:
        status = "incomplete"
    matrix = [
        {"threads": threads, "prompt_tokens": prompt, "generated_tokens": generated, "tokens_per_second": speed}
        for (threads, prompt, generated), speed in sorted(scores.items())
    ]
    return {"mode": "cpu", "status": status, "exit_code": returncode, "repeats": repeats,
            "build_commit": next(iter(builds), None), "matrix": matrix}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest="mode", required=True)
    api = modes.add_parser("api", help="measure the running localhost Qwen API")
    api.add_argument("--port", type=int, default=8088)
    compare = modes.add_parser("compare-archive", help="compare private archive replay settings")
    compare.add_argument("worker", type=Path)
    compare.add_argument("root", type=Path)
    compare.add_argument("--port", type=int, default=8088)
    cpu = modes.add_parser("cpu", help="run the CPU thread matrix with llama-bench")
    cpu.add_argument("binary")
    cpu.add_argument("model")
    cpu.add_argument("--quick", action="store_true", help="screen threads on 384 prompt and 48 generation tokens")
    args = parser.parse_args()
    if args.mode in ("api", "compare-archive") and not 1 <= args.port <= 65535:
        parser.error("--port must be between 1 and 65535")
    try:
        if args.mode == "api":
            report = api_benchmark(args.port)
        elif args.mode == "compare-archive":
            report = compare_archive(args.port, args.worker, args.root)
        else:
            report = cpu_benchmark(args.binary, args.model, args.quick)
    except (OSError, http.client.HTTPException, subprocess.SubprocessError, TypeError, ValueError, KeyError) as error:
        # Neither the provider response nor paths should be published in receipts.
        print(f"benchmark_failed: {type(error).__name__}", file=sys.stderr)
        return 1
    print(json.dumps(report, allow_nan=False))
    return 1 if args.mode == "cpu" and report["status"] != "complete" else 0


if __name__ == "__main__":
    sys.exit(main())
