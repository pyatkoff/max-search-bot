#!/usr/bin/env python3
"""Measure the existing Qwen4 service on the VPS.

Synthetic API baseline: python3 tools/manager_qwen_benchmark.py api
Private paired replay: python3 tools/manager_qwen_benchmark.py compare-archive WORKER ROOT
Context and cache replay: python3 tools/manager_qwen_benchmark.py compare-context WORKER ROOT
Run with --save-review for private case fingerprints and draft review.
On APP, add --transport app-ssh and run under the existing APP worker account.
Use its authorized private replay input. This transport reports end-to-end
latency and available provider metrics with default caching. The direct VPS
transport measures first content and controls cache reuse.
Run compare-installed-archive on APP to use its existing authorized replay
receipts directly, with no copy of archive messages between machines.
Optional --use-focus reads the private archive ROOT/context-focus.json. Its
keys are those case fingerprints, with records of selected zero-based keep indices
and conditions such as {"dates":{"turn":4,"quote":"15 июня"}}.
CPU comparison: python3 tools/manager_qwen_benchmark.py cpu /path/to/llama-bench /path/to/model.gguf
Add --quick for a short screening run. Incomplete CPU runs report validated rows
and return a nonzero exit status.
Run the CPU matrix when there is headroom for another model mapping. The tool
does not start or reconfigure the running llama-server or change the cron.
Private replay inputs and responses are never included in the output.
"""

import argparse
import hashlib
import http.client
import json
import math
import os
import re
import runpy
import stat
import statistics
import subprocess
import sys
import tempfile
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


def archive_case_bank(worker, root):
    # Reuse the same input permissions, shape checks and chronological prefixes as the replay.
    prepare_batch = runpy.run_path(str(worker))["prepare_batch"]
    return [(path.name, prepare_batch(path)[0])
            for path in sorted((root / "queue").glob("*.json"), reverse=True)]


def archive_cases(worker, root):
    cases = []
    seen = set()
    batches = archive_case_bank(worker, root)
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


def completion_payload(system, prompt, thinking, max_tokens, stream):
    return {
        "model": MODEL, "stream": stream, "temperature": 0, "max_tokens": max_tokens,
        "messages": [{"role": "system", "content": system}, {"role": "user", "content": prompt}],
        "response_format": {"type": "json_object"},
        "chat_template_kwargs": {"enable_thinking": thinking},
    }


def stream_sample(port, system, prompt, thinking, max_tokens, *, cache_prompt=None):
    payload = completion_payload(system, prompt, thinking, max_tokens, True)
    payload["stream_options"] = {"include_usage": True}
    payload["timings_per_token"] = True
    if cache_prompt is not None:
        payload["cache_prompt"] = cache_prompt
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

    proposal = accepted_proposal("".join(content), finish)
    return {
        "cached_prompt_tokens": cache_tokens(timings, usage),
        "prompt_ms": timings.get("prompt_ms"),
        "started_at": round(started_at, 3),
        "elapsed_ms": round((time.monotonic() - started) * 1000),
        "first_generated_ms": first_generated, "first_visible_ms": first_visible,
        "completion_tokens": usage.get("completion_tokens"), "prompt_tokens": usage.get("prompt_tokens"),
        "generation_tok_per_s": timings.get("predicted_per_second"), "finish": finish,
        "valid": proposal is not None,
    }, proposal


def accepted_proposal(content, finish):
    if finish != "stop" or not isinstance(content, str):
        return None
    try:
        candidate = json.loads(content)
    except ValueError:
        return None
    if not isinstance(candidate, dict) or set(candidate) != {"next_action", "draft", "rationale"}:
        return None
    action, draft, rationale = (candidate[field] for field in ("next_action", "draft", "rationale"))
    if (action in ("clarify", "answer_question", "check_offer", "prepare_selection", "no_contact")
            and isinstance(rationale, str) and rationale.strip()
            and (draft is None or isinstance(draft, str))
            and (action != "no_contact" or draft is None)
            and (action not in ("clarify", "answer_question") or (draft or "").strip())):
        return candidate
    return None


def cache_tokens(timings, usage):
    count = timings.get("cache_n")
    if type(count) is int and count >= 0:
        return count
    details = usage.get("prompt_tokens_details")
    count = details.get("cached_tokens") if isinstance(details, dict) else None
    return count if type(count) is int and count >= 0 else None


def app_bridge_command():
    return ["/usr/bin/php", str(Path(__file__).with_name("manager_qwen_benchmark_bridge.php"))]


def app_ssh_sample(system, prompt, reference=None):
    payload = completion_payload(system, prompt, False, 420, False)
    request = json.dumps(payload, ensure_ascii=False, separators=(",", ":"), allow_nan=False).encode()
    if len(request) > 10000:
        raise ValueError("benchmark payload exceeds the APP bridge limit")
    command = app_bridge_command()
    if reference is not None:
        command.append("archive-sample")
        request = reference.encode("ascii") + b"\n" + request
    started = time.monotonic()
    process = subprocess.run(
        command, input=request, stdout=subprocess.PIPE,
        stderr=subprocess.DEVNULL, check=True, timeout=85,
    )
    elapsed_ms = round((time.monotonic() - started) * 1000)
    if len(process.stdout) > 24576:
        raise ValueError("APP bridge response exceeds size limit")
    response = json.loads(process.stdout)
    choice, = response["choices"]
    if response["model"] != MODEL:
        raise ValueError("unexpected model")
    finish = choice["finish_reason"]
    proposal = accepted_proposal(choice["message"].get("content"), finish)
    usage = response.get("usage") or {}
    timings = response.get("timings") or {}
    return {
        "elapsed_ms": elapsed_ms, "first_generated_ms": None, "first_visible_ms": None,
        "completion_tokens": usage.get("completion_tokens"), "prompt_tokens": usage.get("prompt_tokens"),
        "cached_prompt_tokens": cache_tokens(timings, usage), "prompt_ms": timings.get("prompt_ms"),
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



# These labels select cases for review. They do not prove that a request changed.
CHANGE_FIELDS = {
    "dates": re.compile(r"\b(?:дат[уы]|вылет\w*|\d{1,2}[./]\d{1,2}|\d{1,2}\s+(?:январ\w*|феврал\w*|март\w*|апрел\w*|ма[йяе]|июн\w*|июл\w*|август\w*|сентябр\w*|октябр\w*|ноябр\w*|декабр\w*))\b", re.I),
    "budget": re.compile(r"\b(?:бюджет\w*|тыс\w*|руб\w*|дороже|дешевле)\b|₽", re.I),
    "destination": re.compile(r"\b(?:направлени\w*|стран[ауые]|турци\w*|егип\w*|таиланд\w*|оаэ|вьетнам\w*|мальдив\w*|шри[ -]ланк\w*)\b", re.I),
}
CHANGE_CUE = re.compile(
    r"\b(?:вместо|друг\w*|лучше|тогда|поменя\w*|передум\w*|перенес\w*|"
    r"исправ\w*|теперь|всё-таки|все-таки|можно|если|вариант\w*|не)\b",
    re.I,
)
BOT_GREETINGS = {"здравствуйте", "добрый день", "добрый вечер", "доброе утро", "привет"}
COMPACT_SCHEMA = (
    "\n\nmessages: [роль, текст] или [роль, текст, метаданные] в исходном порядке."
)
SHORT_STYLE = (
    "\nЕсли запрос простой, ответь одной-двумя короткими фразами. "
    "Оставь rationale одной фразой. Сохрани существенные условия и нужное уточнение."
)


def source_change_cues(prompt):
    messages = json.loads(prompt)["messages"]
    last = messages[-1]
    if last["role"] not in ("customer", "tourist") or not CHANGE_CUE.search(last["text"]):
        return []
    prior = " ".join(row["text"] for row in messages[:-1] if row["role"] in ("customer", "tourist"))
    return [label for label, pattern in CHANGE_FIELDS.items()
            if pattern.search(last["text"]) and pattern.search(prior)]


def compact_turn(row):
    turn = [row["role"], row["text"]]
    metadata = {key: value for key, value in row.items() if key not in {"role", "text"}}
    if metadata:
        turn.append(metadata)
    return turn


def compact_context(prompt):
    source = json.loads(prompt)
    messages = source["messages"]
    # Preserve all distinct conditions and explanations. Only a fixed phrase
    # from the bot can be omitted, and the most recent four turns stay intact.
    retained = [
        compact_turn(row) for index, row in enumerate(messages)
        if index >= len(messages) - 4 or row["role"] != "bot"
        or set(row) != {"role", "text"}
        or row["text"].strip().rstrip("!. ").casefold() not in BOT_GREETINGS
    ]
    compact = {**source, "messages": retained}
    return json.dumps(compact, ensure_ascii=False, separators=(",", ":"))


def context_case_id(system, prompt):
    return hashlib.sha256((system + "\n" + prompt).encode()).hexdigest()


def focused_context(prompt, focus):
    source = json.loads(prompt)
    messages = source["messages"]
    if (not isinstance(focus, dict) or set(focus) != {"keep", "conditions"}
            or not isinstance(focus["keep"], list)
            or not isinstance(focus["conditions"], dict)
            or not focus["conditions"] or focus["conditions"].keys() - CHANGE_FIELDS.keys()):
        raise ValueError("invalid focused context")
    keep = set(range(max(0, len(messages) - 4), len(messages)))
    for index in focus["keep"]:
        if type(index) is not int or not 0 <= index < len(messages):
            raise ValueError("focused turn outside admitted prefix")
        keep.add(index)
    conditions = {}
    for field, evidence in focus["conditions"].items():
        if not isinstance(evidence, dict) or set(evidence) != {"turn", "quote"}:
            raise ValueError("invalid condition evidence")
        index, quote = evidence["turn"], evidence["quote"]
        if (type(index) is not int or not 0 <= index < len(messages)
                or messages[index]["role"] not in ("customer", "tourist")
                or not isinstance(quote, str) or not quote.strip() or len(quote) > 160
                or quote not in messages[index]["text"]):
            raise ValueError("condition not quoted from an admitted customer turn")
        keep.add(index)
        conditions[field] = quote
    compact = {**source, "messages": [compact_turn(messages[i]) for i in sorted(keep)],
               "current_conditions": conditions}
    if len(keep) < len(messages):
        compact["history_incomplete"] = True
    return json.dumps(compact, ensure_ascii=False, separators=(",", ":"))


def require_private_root(root):
    mode = root.stat()
    if not root.is_dir() or root.resolve() != root or mode.st_uid != os.getuid() or mode.st_mode & 0o077:
        raise ValueError("archive root must be a private canonical directory")


def read_context_focus(root):
    require_private_root(root)
    with os.fdopen(os.open(root / "context-focus.json", os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), "rb") as handle:
        mode = os.fstat(handle.fileno())
        if not stat.S_ISREG(mode.st_mode) or mode.st_uid != os.getuid() or mode.st_mode & 0o077:
            raise ValueError("focus annotations must be private")
        raw = handle.read(65537)
    if len(raw) > 65536:
        raise ValueError("focus annotations exceed size limit")
    focus = json.loads(raw)
    if not isinstance(focus, dict) or not 1 <= len(focus) <= 5 or any(
            not re.fullmatch(r"[0-9a-f]{64}", key) for key in focus):
        raise ValueError("invalid focus annotations")
    return focus


def context_cases(worker, root, focus, limit):
    candidates = []
    for _, jobs in archive_case_bank(worker, root):
        latest = {}
        for name, _, system, prompt in jobs:
            candidates.append((system, prompt, latest.get(name), source_change_cues(prompt)))
            latest[name] = (system, prompt)
    return choose_context_cases(candidates, focus, limit)


def choose_context_cases(candidates, focus, limit):
    if focus:
        chosen = [item for item in candidates if context_case_id(*item[:2]) in focus]
        if len(chosen) != len(focus) or {context_case_id(*item[:2]) for item in chosen} != focus.keys():
            raise ValueError("focus annotations do not match unique current archive steps")
        return chosen
    # Select a candidate in each requested category first, then fill up to the
    # requested case budget.
    selected = []
    for label in CHANGE_FIELDS:
        match = next((index for index in reversed(range(len(candidates)))
                      if label in candidates[index][3] and index not in selected), None)
        if match is not None:
            selected.append(match)
    selected.extend(index for index in reversed(range(len(candidates))) if index not in selected)
    if not selected:
        raise ValueError("insufficient archive steps")
    return [candidates[index] for index in selected[:limit]]


def context_sample(port, system, prompt, cache_prompt, app_ssh=False, reference=None):
    try:
        if app_ssh:
            return app_ssh_sample(system, prompt, reference)
        return stream_sample(port, system, prompt, False, 420, cache_prompt=cache_prompt)
    except (OSError, http.client.HTTPException, subprocess.SubprocessError,
            TypeError, ValueError, KeyError) as error:
        return {"error": type(error).__name__, "valid": False}, None


def write_private_review(root, records):
    require_private_root(root)
    with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", dir=root) as handle:
        json.dump(records, handle, ensure_ascii=False, allow_nan=False)
        handle.flush()
        os.fsync(handle.fileno())
        target = root / ("context-review-" + Path(handle.name).name + ".json")
        os.link(handle.name, target)
    return target.name


def compare_context(port, worker, root, save_review=False, use_focus=False, limit=5, app_ssh=False, installed=None):
    if save_review or app_ssh:
        require_private_root(root)
    focus = read_context_focus(root) if use_focus else {}
    selected = context_cases(worker, root, focus, limit) if installed is None else installed
    cases = [(system, prompt, prior, cues, None) for system, prompt, prior, cues in selected] if installed is None else selected
    warmup = 'Клиент: «Есть ли туры с вылетом из Санкт-Петербурга?»'
    if app_ssh:
        # Fail before archive generation when the pinned APP route is unavailable.
        app_ssh_sample(SYSTEM, warmup)
    else:
        measure_api(port, warmup)
    samples_key = "default_cache" if app_ssh else "cold"
    results, private_review = [], []
    warm = None
    for index, (system, prompt, prior, cues, reference) in enumerate(cases):
        case_id = context_case_id(system, prompt)
        compact = focused_context(prompt, focus[case_id]) if focus else compact_context(prompt)
        schema = COMPACT_SCHEMA
        if focus:
            schema += (
                "\ncurrent_conditions — выдержки из последних применимых сообщений клиента. "
                "Учитывай оговорки клиента. У разных направлений или поездок могут быть разные условия."
            )
        variants = [
            ("current", system, prompt),
            ("compact", system + schema, compact),
            ("compact_short", system + schema + SHORT_STYLE, compact),
        ]
        offset = index % len(variants)
        samples, proposals = {}, {}
        for name, instructions, user in variants[offset:] + variants[:offset]:
            samples[name], proposals[name] = context_sample(port, instructions, user, False, app_ssh, reference)
            samples[name]["input_bytes"] = len(instructions.encode()) + len(user.encode())
        current = proposals["current"]
        for name in ("compact", "compact_short"):
            other = proposals[name]
            samples[name]["same_action"] = bool(current and other and current["next_action"] == other["next_action"])
            samples[name]["same_draft"] = bool(current and other and current["draft"] == other["draft"])
        results.append({"case": index + 1, "change_cues": cues, samples_key: samples})
        if save_review:
            private_review.append({"case": index + 1, "fingerprint": case_id, "change_cues": cues,
                                   "original_context": json.loads(prompt), "compact_context": json.loads(compact),
                                   "proposals": proposals})
        if not app_ssh and not focus and warm is None and prior is not None and prior[0] == system:
            seed, _ = context_sample(port, system + COMPACT_SCHEMA, compact_context(prior[1]), True)
            if "error" not in seed:
                warmed, _ = context_sample(port, system + COMPACT_SCHEMA, compact, True)
                warm = {"case": index + 1, "cold": samples["compact"], "warm": warmed}
    status = "incomplete" if any("error" in sample for case in results
                                 for sample in case[samples_key].values()) else "complete"
    report = {"mode": "compare-context", "status": status, "cases": results, "next_step_cache": warm,
              "transport": "app_ssh" if app_ssh else "local_stream",
              "cache_control": "provider_default" if app_ssh else "explicit",
              "context_profile": "annotated" if focus else "compact_encoding",
              "quality_review": "pending", "change_cues_are_unverified": True}
    if save_review:
        report["private_review_file"] = write_private_review(root, private_review)
    return report


def compare_installed_archive(save_review, limit):
    root = Path(__file__).resolve().parents[3] / "private" / "anytour-archive-qwen-replay"
    require_private_root(root)
    result = subprocess.run(
        app_bridge_command() + ["archive-list"], stdout=subprocess.PIPE,
        stderr=subprocess.DEVNULL, check=True, timeout=30,
    )
    if len(result.stdout) > 150000:
        raise ValueError("archive inputs exceed size limit")
    cases = []
    for reference, messages in json.loads(result.stdout):
        if not re.fullmatch(r"[0-9a-f]{64}\.[0-9a-f]{64}", reference):
            raise ValueError("unexpected archive reference")
        system, user = messages
        if system["role"] != "system" or user["role"] != "user":
            raise ValueError("unexpected archive request")
        prompt = user["content"]
        cases.append((system["content"], prompt, None, source_change_cues(prompt), reference))
    if not cases:
        return {"mode": "compare-installed-archive", "status": "archive_cases_unavailable", "cases": []}
    selected = choose_context_cases(cases, {}, limit)
    return compare_context(None, None, root, save_review, app_ssh=True, installed=selected)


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
    context = modes.add_parser("compare-context", help="compare compact context and shorter responses on private archive steps")
    context.add_argument("worker", type=Path)
    context.add_argument("root", type=Path)
    context.add_argument("--port", type=int, default=8088)
    context.add_argument("--transport", choices=("local", "app-ssh"), default="local")
    context.add_argument("--use-focus", action="store_true", help="use privately annotated conditions and source turns")
    context.add_argument("--cases", type=int, choices=range(5, 31), default=5, metavar="5–30")
    context.add_argument("--save-review", action="store_true", help="write private comparison cases inside the archive root")
    installed = modes.add_parser("compare-installed-archive", help="use private APP archive replay receipts")
    installed.add_argument("--cases", type=int, choices=range(1, 13), default=5, metavar="1–12")
    installed.add_argument("--save-review", action="store_true", help="retain the comparison in the private archive root")
    cpu = modes.add_parser("cpu", help="run the CPU thread matrix with llama-bench")
    cpu.add_argument("binary")
    cpu.add_argument("model")
    cpu.add_argument("--quick", action="store_true", help="screen threads on 384 prompt and 48 generation tokens")
    args = parser.parse_args()
    if args.mode in ("api", "compare-archive", "compare-context") and not 1 <= args.port <= 65535:
        parser.error("--port must be between 1 and 65535")
    try:
        if args.mode == "api":
            report = api_benchmark(args.port)
        elif args.mode == "compare-archive":
            report = compare_archive(args.port, args.worker, args.root)
        elif args.mode == "compare-context":
            report = compare_context(args.port, args.worker, args.root, args.save_review,
                                     args.use_focus, args.cases, args.transport == "app-ssh")
        elif args.mode == "compare-installed-archive":
            report = compare_installed_archive(args.save_review, args.cases)
        else:
            report = cpu_benchmark(args.binary, args.model, args.quick)
    except (OSError, http.client.HTTPException, subprocess.SubprocessError, TypeError, ValueError, KeyError) as error:
        # Neither the provider response nor paths should be published in receipts.
        print(f"benchmark_failed: {type(error).__name__}", file=sys.stderr)
        return 1
    print(json.dumps(report, allow_nan=False))
    return 1 if args.mode in ("cpu", "compare-context", "compare-installed-archive") and report["status"] != "complete" else 0


if __name__ == "__main__":
    sys.exit(main())
