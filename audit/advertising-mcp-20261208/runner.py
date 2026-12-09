"""Use the established SSH transport and seal aggregate evidence."""
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding
from cryptography.hazmat.primitives.ciphers.aead import AESGCM

PIN = "SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0"
ROOT = "/var/www/anytoour/data/www/d.anytoour.ru"


class Stop(Exception):
    pass


def execute(work):
    if not all(os.environ.get(key) for key in ("SSH_HOST", "SSH_USER", "SSH_KEY")):
        raise Stop("ESTABLISHED_SSH_SETTINGS_UNAVAILABLE")
    host, user = os.environ["SSH_HOST"], os.environ["SSH_USER"]
    port = os.environ.get("SSH_PORT") or "22"
    if (not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9.-]{0,253}", host)
            or not re.fullmatch(r"[A-Za-z0-9_-]+", user)
            or not re.fullmatch(r"[1-9][0-9]{0,4}", port) or int(port) > 65535):
        raise Stop("SSH_TARGET_INVALID")
    encoded = os.environ["SSH_KEY"].strip().replace("\r", "")
    try:
        private = (encoded.replace("\\n", "\n") if "PRIVATE KEY" in encoded
                   else base64.b64decode(encoded).decode())
        key = work / "key"
        key.write_text(private.rstrip() + "\n")
        key.chmod(0o600)
    except (OSError, ValueError):
        raise Stop("SSH_KEY_FORMAT_INVALID") from None
    scan = subprocess.run(["ssh-keyscan", "-p", port, "-T", "8", "-t", "ed25519,ecdsa,rsa", host],
                          capture_output=True, text=True, timeout=30)
    trusted = []
    for line in scan.stdout.splitlines():
        fields = line.split()
        if len(fields) >= 3 and not fields[0].startswith("#"):
            pin = "SHA256:" + base64.b64encode(hashlib.sha256(
                base64.b64decode(fields[2])).digest()).decode().rstrip("=")
            if pin == PIN:
                trusted.append(line)
    if not trusted:
        raise Stop("HOST_CONTINUITY_PIN_MISMATCH_STOP")
    known = work / "known_hosts"
    known.write_text("\n".join(trusted) + "\n")

    root = Path("audit/advertising-mcp-20261208")
    files = {"reader": root / "reader.py", "collect": root / "collect.py",
             "live": root / "live.py"}
    payload = b"import base64, sys, types\n"
    pinned = json.loads(os.environ["REVIEWED_PAYLOAD"])
    for name, file in files.items():
        data = file.read_bytes()
        if hashlib.sha256(data).hexdigest() != pinned.get(name):
            raise Stop("REVIEWED_SOURCE_CHANGED")
        if name == "collect":
            data = data.partition(b'if __name__ == "__main__":')[0] + b"\nsave_report = save\n"
        if name == "live":
            data = data.replace(b"from reader import dispatch, save_report",
                                b"from reader import dispatch\nfrom collect import save_report")
        compile(data, name, "exec")
        payload += f"module = types.ModuleType({name!r})\n".encode()
        payload += f"sys.modules[{name!r}] = module\n".encode()
        payload += f"exec(compile(base64.b64decode({base64.b64encode(data)!r}), {name!r}, 'exec'), module.__dict__)\n".encode()
    ssh = ["ssh", "-F", "/dev/null", "-p", port, "-i", str(key),
           "-o", "IdentitiesOnly=yes", "-o", "BatchMode=yes", "-o", "StrictHostKeyChecking=yes",
           "-o", "UserKnownHostsFile=" + str(known), "-o", "GlobalKnownHostsFile=/dev/null",
           "-o", "ConnectTimeout=12", f"{user}@{host}", f"cd {ROOT} && .venv/bin/python -I -B -"]
    process = subprocess.run(ssh, input=payload, capture_output=True, timeout=240)
    if process.returncode:
        detail = process.stderr[:16000].decode(errors="replace")
        causes = (
            ("Permission denied", "SSH_AUTHENTICATION_OR_PERMISSION_FAILED"),
            ("Host key verification failed", "SSH_HOST_VERIFICATION_FAILED"),
            ("No such file or directory", "SERVER_DIRECTORY_OR_PYTHON_MISSING"),
            ("Could not resolve", "SSH_DNS_FAILED"),
            ("Connection timed out", "SSH_CONNECTION_TIMEOUT"),
            ("Connection refused", "SSH_CONNECTION_REFUSED"),
            ("ModuleNotFoundError", "SERVER_PYTHON_IMPORT_UNAVAILABLE"),
            ("ImportError", "SERVER_PYTHON_IMPORT_FAILED"),
            ("AttributeError", "SERVER_PYTHON_ATTRIBUTE_ERROR"),
            ("TypeError", "SERVER_PYTHON_TYPE_ERROR"),
            ("SyntaxError", "SERVER_PYTHON_SYNTAX_ERROR"),
            ("OSError", "SERVER_PYTHON_OS_ERROR"),
            ("ValueError", "SERVER_PYTHON_VALUE_ERROR"),
            ("KeyError", "SERVER_PYTHON_KEY_ERROR"),
            ("Traceback", "SERVER_PYTHON_TRACEBACK"),
        )
        for marker, category in causes:
            if marker in detail:
                frames = re.findall(r'File "(reader|collect|live|<stdin>)", line ([0-9]{1,4})', detail)
                trace = '_'.join(name.replace('<stdin>', 'stdin') + line for name, line in frames[-5:])
                raise Stop(category + ('_' + trace if trace else ''))
        raise Stop(f"ESTABLISHED_SERVER_COMMAND_FAILED_{process.returncode}")
    if len(process.stdout) > 24000:
        raise Stop("AGGREGATE_SIZE_BOUND")
    report = json.loads(process.stdout)
    if report.get("start") != "2026-12-01" or report.get("end") != "2026-12-07":
        raise Stop("REPORT_SCOPE_MISMATCH")
    return report


def main():
    os.umask(0o077)
    with tempfile.TemporaryDirectory(dir=os.environ["RUNNER_TEMP"]) as folder:
        try:
            report = execute(Path(folder))
        except Stop as exc:
            print("SERVER_ROUTE_STATUS=" + str(exc))
            return 1
        except (OSError, ValueError, subprocess.TimeoutExpired):
            print("SERVER_ROUTE_STATUS=TRANSPORT_FAILED")
            return 1
    # Only population counts in fixed time windows may appear in the private CI log.
    survey = report.get("http_logs", {})
    reach = survey.get("visits_with_any_non_success_in_next_minutes", {})
    cohort_size = report.get("cohort", {}).get("signed_visits")
    summary = {"observed": False}
    if (type(cohort_size) is int and 0 < cohort_size <= 100 and isinstance(reach, dict)
            and set(reach) == {"499", "503"}
            and all(isinstance(row, dict) and set(row) == {"5", "60", "1440"}
                    and all(type(value) is int and 0 <= value <= cohort_size for value in row.values())
                    for row in reach.values())):
        summary = {"observed": True, "population": cohort_size, "temporal_overlap": reach,
                   "log_scan_not_clipped": survey.get("truncated_files") == 0
                   and survey.get("budget_reached") is False
                   and survey.get("unreadable_files") == 0}
    print("APPLE_WEBHOOK_TIME_CHECK=" + json.dumps(summary, separators=(",", ":"), allow_nan=False))
    public = serialization.load_pem_public_key(base64.b64decode(os.environ["REPORT_PUBLIC_KEY_B64"]))
    payload = json.dumps(report, ensure_ascii=False, allow_nan=False).encode()
    nonce, key = os.urandom(12), AESGCM.generate_key(bit_length=256)
    sha = os.environ["GITHUB_SHA"]
    aad = ("advertising-audit-20261208:" + sha).encode()
    wrapped = public.encrypt(key, padding.OAEP(mgf=padding.MGF1(hashes.SHA256()),
                                              algorithm=hashes.SHA256(), label=None))
    cipher = AESGCM(key).encrypt(nonce, payload, aad)
    sealed = {name: base64.b64encode(value).decode() for name, value in
              (("aad", aad), ("nonce", nonce), ("wrapped", wrapped), ("cipher", cipher))}
    print("SERVER_ROUTE_STATUS=SEALED")
    print("AD_MCP_RECEIPT=" + json.dumps(sealed, separators=(",", ":")))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
