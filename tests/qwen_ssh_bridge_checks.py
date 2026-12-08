#!/usr/bin/env python3
"""Verify that the forced bridge selects only explicitly enrolled models."""

import importlib.util
import io
import json
from pathlib import Path
import unittest
from unittest.mock import patch


path = Path(__file__).resolve().parents[1] / "tools" / "anytour_qwen_model.py"
spec = importlib.util.spec_from_file_location("qwen_bridge", path)
bridge = importlib.util.module_from_spec(spec)
spec.loader.exec_module(bridge)


class RoutingTest(unittest.TestCase):
    def request(self, path, payload):
        body = None if payload is None else json.dumps(payload)
        line = json.dumps({"path": path, "payload": body}).encode("ascii") + b"\n"
        return io.BytesIO(line)

    def completion(self, alias, **overrides):
        return {
            "model": alias,
            "messages": [{"role": "user", "content": "Synthetic test."}],
            "temperature": 0,
            "max_tokens": 64,
            "stream": False,
            "chat_template_kwargs": {"enable_thinking": False},
            **overrides,
        }

    def test_exact_aliases_select_fixed_local_ports(self):
        for alias, port in [
            ("qwen4-anytour", 8088), ("qwen35-4B", 8089), ("qwen35-9B", 8090)
        ]:
            with self.subTest(alias=alias), patch.object(
                bridge, "request_local", return_value=b'{"ok":true}'
            ) as request:
                output = io.BytesIO()
                frame = self.request(bridge.POST_PATH, self.completion(alias))
                self.assertEqual(0, bridge.run(bridge.COMMAND, frame, output))
                self.assertEqual(("POST", bridge.POST_PATH), request.call_args.args[:2])
                self.assertEqual(port, request.call_args.args[3])
                self.assertEqual(b'{"ok":true}', output.getvalue())

    def test_existing_health_and_model_discovery_keep_qwen4(self):
        for path in ("/health", "/v1/models"):
            self.assertEqual(("GET", path, None, 8088), bridge.parse_request(self.request(path, None)))

    def test_refuses_unknown_aliases_and_route_overrides(self):
        for payload in [
            self.completion("qwen35-4b"), self.completion("http://127.0.0.1:8090"),
            self.completion(["qwen35-9B"]), self.completion("qwen35-9B", port=22),
            self.completion("qwen35-9B", stream=True),
        ]:
            frame = self.request(bridge.POST_PATH, payload)
            with self.assertRaises(ValueError):
                bridge.parse_request(frame)
        for path in ("/v1/chat/completions?port=8090", "/v1/models/9B"):
            with self.assertRaises(ValueError):
                bridge.parse_request(self.request(path, None))


if __name__ == "__main__":
    unittest.main()
