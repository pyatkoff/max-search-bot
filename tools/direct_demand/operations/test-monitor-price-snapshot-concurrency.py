"""Exercise the actual PHP transport and decoder against an isolated local HTTPS monitor."""
import json
import os
from pathlib import Path
import shutil
import socket
import ssl
import subprocess
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlsplit

OPS = Path(__file__).resolve().parent
PHP = os.environ.get("PHP_BINARY") or shutil.which("php")
assert PHP, "PHP CLI with curl is required"

# Production URL, TLS, handle, timeouts and cURL multi code are exercised unchanged.
# Route fixture handles to a private loopback server, trusting only its test CA.
HARNESS = r"""<?php
namespace SnapshotFixture;
use CurlHandle;
use DateTimeImmutable;
use RuntimeException;
require $argv[1].'/monitor-price-hook-contract.php';
function curl_init(string $url): CurlHandle {
    $handle = \curl_init($url);
    \curl_setopt_array($handle, [
        CURLOPT_CONNECT_TO => ['anytoour.ru:443:127.0.0.1:'.$GLOBALS['argv'][2]],
        CURLOPT_CAINFO => $GLOBALS['argv'][3],
        CURLOPT_NOPROXY => '*',
    ]);
    return $handle;
}
$driver = file_get_contents($argv[1].'/monitor-price-after-collection.php');
function functions_between(string $driver, string $start, string $end): string {
    $a = strpos($driver, 'function '.$start.'(');
    $b = strpos($driver, 'function '.$end.'(', $a);
    return substr($driver, $a, $b - $a);
}
eval('namespace '.__NAMESPACE__.'; use CurlHandle; use DateTimeImmutable; use RuntimeException; '.
    functions_between($driver, 'hook_need', 'hook_git').
    functions_between($driver, 'hook_get_handle', 'hook_child').
    functions_between($driver, 'hook_snapshot_batch', 'hook_output_and_exit'));
$rows = array_map(static fn($id) => ['tourvisor_hotel_id' => $id], range(1, (int)$argv[5]));
try {
    $reader = $argv[4] === 'serial' ? static fn($url) => hook_get($url) : null;
    $result = hook_snapshots($rows, new DateTimeImmutable('2026-12-01'), $reader);
    echo json_encode(['ids' => array_keys($result), 'hash' => hash('sha256', serialize($result))]);
} catch (\Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
"""


class Monitor(ThreadingHTTPServer):
    daemon_threads = True

    def reset(self, mode):
        self.mode = mode
        self.active = self.peak = 0
        self.started = []
        self.finished = []
        self.lock = threading.Lock()


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        server = self.server
        url = urlsplit(self.path)
        query = parse_qs(url.query)
        ids = [int(value[0]) for key, value in query.items() if key.startswith("tourvisorHotelIds[")]
        assert url.path == "/data/hotel-monitor-prices-read-v1.php"
        assert query["departureId"] == ["1"] and query["dateFrom"] == ["2026-12-02"]
        assert query["dateTo"] == ["2027-11-30"] and self.headers["Cache-Control"] == "no-cache"
        with server.lock:
            server.started.append(ids)
            server.active += 1
            server.peak = max(server.peak, server.active)
        try:
            first, size, mode = ids[0], len(ids), server.mode
            if mode == "normal":
                time.sleep(0.16 if first in (1, 51) else 0.08)
            status = 200
            if first == 1 and size == 25:
                if mode in ("retry", "second_failure"):
                    status = 503
                elif mode == "disconnect":
                    self.connection.shutdown(socket.SHUT_RDWR)
                    return
                elif mode == "redirect":
                    status = 302
                elif mode == "extra":
                    ids = [*ids, 1000000]
                elif mode == "duplicate":
                    ids = [*ids, first]
                elif mode in ("missing", "ordered_errors"):
                    ids = ids[1:]
            if mode == "second_failure" and first == 6 and size == 5:
                status = 503
            body = json.dumps({"ok": True, "items": [{"tourvisorHotelId": n} for n in ids]}).encode()
            if first == 26 and mode in ("malformed", "ordered_errors"):
                body = b"{"
            if first == 1 and size == 25 and mode == "oversize":
                body = b"x" * 4_000_001
            self.send_response(status)
            if status == 302:
                self.send_header("Location", "/forbidden")
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
        finally:
            with server.lock:
                server.finished.append(first)
                server.active -= 1


with tempfile.TemporaryDirectory() as scratch:
    tmp = Path(scratch)
    cert, key, client = (tmp / name for name in ("cert.pem", "key.pem", "fixture.php"))
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                    "-subj", "/CN=anytoour.ru", "-addext", "subjectAltName=DNS:anytoour.ru",
                    "-keyout", str(key), "-out", str(cert)], check=True, capture_output=True)
    client.write_text(HARNESS)
    server = Monitor(("127.0.0.1", 0), Handler)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(cert, key)
    server.socket = tls.wrap_socket(server.socket, server_side=True)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()

    def run(mode, width="paired", count=50, ca=cert):
        server.reset(mode)
        start = time.monotonic()
        result = subprocess.run([PHP, str(client), str(OPS), str(server.server_port), str(ca), width,
                                 str(count)], capture_output=True, text=True, timeout=10, check=True)
        return json.loads(result.stdout), time.monotonic() - start

    try:
        reference, serial = run("normal", "serial", 100)
        assert reference["ids"] == list(range(1, 101)) and server.peak == 1
        batches = [list(range(i, i + 25)) for i in (1, 26, 51, 76)]
        assert server.started == batches
        paired, parallel = run("normal", count=100)
        assert paired == reference and server.peak == 2 and server.finished == [26, 1, 76, 51]
        assert sorted(server.started) == batches
        assert parallel < serial
        assert run("normal", count=61)[0]["ids"] == list(range(1, 62))
        for mode in ("retry", "disconnect", "redirect", "oversize"):
            result, _ = run(mode)
            assert result["ids"] == list(range(1, 51))
            assert sorted(server.started) == sorted(batches[:2] + [list(range(n, n+5)) for n in range(1, 26, 5)])
        for mode, error in (("missing", "hook_monitor_identity_missing"), ("duplicate", "hook_monitor_identity_missing"),
                            ("extra", "hook_monitor_batch_identity_changed"), ("malformed", "Syntax error"), ("ordered_errors", "hook_monitor_identity_missing"),
                            ("second_failure", "hook_http_read_failed")):
            result, _ = run(mode, count=80)
            assert result == {"error": error}, (mode, result)
            expected = batches[:2] + ([list(range(1, 6)), list(range(6, 11))] if mode == "second_failure" else [])
            assert sorted(server.started) == sorted(expected)
        # A valid but untrusted fixture certificate fails before the HTTP handler.
        other_cert = tmp / "other.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=Other", "-keyout", str(tmp / "other.key"), "-out", str(other_cert)],
                       capture_output=True, check=True)
        assert run("untrusted", ca=other_cert)[0] == {"error": "hook_http_read_failed"}
        assert server.started == []
        print(f"PRICE_SNAPSHOT_TLS_OK cases=14 max_active=2 identical_sha256={reference['hash']} "
              f"fixture_serial_ms={serial*1000:.0f} fixture_paired_ms={parallel*1000:.0f}")
    finally:
        server.shutdown()
        server.server_close()
        thread.join()
