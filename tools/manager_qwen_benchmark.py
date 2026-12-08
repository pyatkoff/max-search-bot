#!/usr/bin/env python3
"""Measure Qwen4 on the VPS with synthetic text only.

API baseline: python3 tools/manager_qwen_benchmark.py api
CPU comparison: python3 tools/manager_qwen_benchmark.py cpu /path/to/llama-bench /path/to/model.gguf
Run the CPU matrix when there is headroom for another model mapping. The tool
does not start or reconfigure the running llama-server or change the cron.
"""

import argparse
import http.client
import json
import math
import statistics
import subprocess
import sys
import time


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


def cpu_benchmark(binary, model):
    command = [binary, "-m", model, "-ngl", "0", "-r", "3", "-o", "json",
               "-p", ",".join(map(str, PROMPT_LENGTHS)), "-n", str(GENERATED_LENGTH),
               "-t", ",".join(map(str, THREADS))]
    completed = subprocess.run(command, capture_output=True, check=True, text=True, timeout=900)
    output = json.loads(completed.stdout)
    expected = {(threads, prompt, 0) for threads in THREADS for prompt in PROMPT_LENGTHS}
    expected.update((threads, 0, GENERATED_LENGTH) for threads in THREADS)
    scores = {}
    for row in output:
        key = (row["n_threads"], row["n_prompt"], row["n_gen"])
        if key not in expected or key in scores or not positive_number(row["avg_ts"]):
            raise ValueError("invalid or duplicate llama-bench result")
        scores[key] = round(row["avg_ts"], 3)
    if scores.keys() != expected:
        raise ValueError("incomplete llama-bench matrix")
    matrix = [
        {"threads": threads, "prompt_tokens": prompt, "generated_tokens": generated, "tokens_per_second": speed}
        for (threads, prompt, generated), speed in sorted(scores.items())
    ]
    return {"mode": "cpu", "build_commit": output[0]["build_commit"], "matrix": matrix}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest="mode", required=True)
    api = modes.add_parser("api", help="measure the running localhost Qwen API")
    api.add_argument("--port", type=int, default=8088)
    cpu = modes.add_parser("cpu", help="run the CPU thread matrix with llama-bench")
    cpu.add_argument("binary")
    cpu.add_argument("model")
    args = parser.parse_args()
    if args.mode == "api" and not 1 <= args.port <= 65535:
        parser.error("--port must be between 1 and 65535")
    try:
        report = api_benchmark(args.port) if args.mode == "api" else cpu_benchmark(args.binary, args.model)
    except (OSError, http.client.HTTPException, subprocess.SubprocessError, TypeError, ValueError, KeyError) as error:
        # Neither the provider response nor paths should be published in receipts.
        print(f"benchmark_failed: {type(error).__name__}", file=sys.stderr)
        return 1
    print(json.dumps(report, allow_nan=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
