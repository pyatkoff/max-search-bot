#!/usr/bin/env python3
"""Forced SSH command for the AnyTour local Qwen HTTP subset.

The caller sends one ASCII JSON line followed by EOF. The bridge's 75-second
POSIX alarm covers input, loopback HTTP, and output. No request or response data
is logged. Discard stdout unless the process exits successfully.
"""

import http.client
import json
import math
import os
import signal
import sys


COMMAND = "anytour-qwen-model-v1"
GET_PATHS = ("/health", "/v1/models")
POST_PATH = "/v1/chat/completions"
DEFAULT_PORT = 8088
MODEL_PORTS = {
    "qwen4-anytour": DEFAULT_PORT,
    "qwen35-4B": 8089,
    "qwen35-9B": 8090,
}
MAX_TOKENS = 420
POST_FIELDS = {
    "model", "messages", "temperature", "max_tokens", "stream",
    "response_format", "chat_template_kwargs",
}
MAX_LINE_BYTES = 65 * 1024
MAX_PAYLOAD_BYTES = 10000
MAX_RESPONSE_BYTES = 24576
CONNECT_TIMEOUT_SECONDS = 2
DEADLINE_SECONDS = 75


def unique_object(items):
    result = {}
    for key, value in items:
        if key in result:
            raise ValueError("duplicate key")
        result[key] = value
    return result


def reject_constant(_value):
    raise ValueError("non-JSON constant")


def decode_json(value):
    return json.loads(
        value, object_pairs_hook=unique_object, parse_constant=reject_constant
    )


def validate_completion(payload):
    if not isinstance(payload, dict) or set(payload) - POST_FIELDS:
        raise ValueError("unexpected completion fields")

    model = payload.get("model")
    tokens = payload.get("max_tokens")
    temperature = payload.get("temperature")
    if (
        not isinstance(model, str)
        or model not in MODEL_PORTS
        or payload.get("stream") is not False
        or type(tokens) is not int
        or not 1 <= tokens <= MAX_TOKENS
        or type(temperature) not in (int, float)
        or not math.isfinite(temperature)
    ):
        raise ValueError("invalid completion options")

    template = payload.get("chat_template_kwargs")
    if (
        not isinstance(template, dict)
        or set(template) != {"enable_thinking"}
        or template["enable_thinking"] is not False
        or (
            "response_format" in payload
            and payload["response_format"] != {"type": "json_object"}
        )
    ):
        raise ValueError("invalid completion format")

    messages = payload.get("messages")
    if not isinstance(messages, list) or len(messages) not in (1, 2):
        raise ValueError("invalid messages")
    roles = ("user",) if len(messages) == 1 else ("system", "user")
    for message, role in zip(messages, roles):
        if (
            not isinstance(message, dict)
            or set(message) != {"role", "content"}
            or message["role"] != role
            or not isinstance(message["content"], str)
        ):
            raise ValueError("invalid text message")
    return MODEL_PORTS[model]


def parse_request(source):
    line = source.readline(MAX_LINE_BYTES + 1)
    if len(line) > MAX_LINE_BYTES or not line.endswith(b"\n") or source.read(1):
        raise ValueError("invalid input frame")

    message = decode_json(line.decode("ascii"))
    if not isinstance(message, dict) or set(message) != {"path", "payload"}:
        raise ValueError("invalid input object")

    path = message["path"]
    payload = message["payload"]
    if path in GET_PATHS and payload is None:
        return "GET", path, None, DEFAULT_PORT
    if path != POST_PATH or not isinstance(payload, str):
        raise ValueError("invalid path or body")

    encoded = payload.encode("utf-8")
    if len(encoded) > MAX_PAYLOAD_BYTES:
        raise ValueError("invalid completion body")
    port = validate_completion(decode_json(payload))
    return "POST", path, encoded, port


def request_local(method, path, payload, port):
    connection = http.client.HTTPConnection(
        "127.0.0.1", port, timeout=CONNECT_TIMEOUT_SECONDS
    )
    try:
        connection.connect()
        connection.sock.settimeout(DEADLINE_SECONDS)
        headers = {"Accept": "application/json", "Connection": "close"}
        if payload is not None:
            headers["Content-Type"] = "application/json"
        connection.request(method, path, body=payload, headers=headers)

        response = connection.getresponse()
        declared_size = response.length
        if response.status != 200 or (
            declared_size is not None and declared_size > MAX_RESPONSE_BYTES
        ):
            raise ValueError("unaccepted HTTP response")
        body = response.read(MAX_RESPONSE_BYTES + 1)
        if len(body) > MAX_RESPONSE_BYTES or (
            declared_size is not None and len(body) != declared_size
        ):
            raise ValueError("unaccepted response size")
        return body
    finally:
        connection.close()


def deadline_expired(_signal_number, _frame):
    raise TimeoutError("bridge deadline")


def run(command, source, destination, *, deadline_seconds=DEADLINE_SECONDS):
    if command != COMMAND:
        return 1
    previous_handler = signal.signal(signal.SIGALRM, deadline_expired)
    try:
        signal.setitimer(signal.ITIMER_REAL, deadline_seconds)
        body = request_local(*parse_request(source))
        if destination.write(body) != len(body):
            return 1
        destination.flush()
        return 0
    except Exception:
        return 1
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        signal.signal(signal.SIGALRM, previous_handler)


def main():
    try:
        with open(os.devnull, "wb", buffering=0) as sink:
            os.dup2(sink.fileno(), 2)
        return run(
            os.environ.get("SSH_ORIGINAL_COMMAND"), sys.stdin.buffer, sys.stdout.buffer
        )
    except Exception:
        return 1


if __name__ == "__main__":
    sys.exit(main())
