"""Reuse established SSH credentials and continuity pin; publish ciphertext only."""
import base64
import hashlib
import json
import os
import re
import subprocess
import tempfile
from pathlib import Path

PIN = 'SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0'


class SafeStop(Exception):
    pass


def execute(work):
    if not all(os.environ.get(k) for k in ('SSH_KEY', 'SSH_HOST', 'SSH_USER')):
        raise SafeStop('ESTABLISHED_SSH_SETTINGS_UNAVAILABLE')
    try:
        raw = os.environ['SSH_KEY'].replace('\r', '')
        raw = raw.replace('\\n', '\n') if 'PRIVATE KEY' in raw else base64.b64decode(raw).decode()
        key = work / 'key'
        key.write_text(raw.rstrip() + '\n')
        key.chmod(0o600)
    except Exception:
        raise SafeStop('SSH_KEY_FORMAT_INVALID') from None
    host = os.environ['SSH_HOST']
    user = os.environ['SSH_USER']
    if not re.fullmatch(r'[A-Za-z0-9_.:-]+', host) or host.startswith('-') or not re.fullmatch(r'[A-Za-z0-9_-]+', user):
        raise SafeStop('SSH_TARGET_INVALID')
    scan = subprocess.run(['ssh-keyscan', '-T', '10', '-t', 'ed25519,ecdsa,rsa', host],
                          capture_output=True, text=True, timeout=35)
    matches = []
    for line in scan.stdout.splitlines():
        fields = line.split()
        if len(fields) < 3 or fields[0].startswith('#'):
            continue
        try:
            fp = 'SHA256:' + base64.b64encode(hashlib.sha256(base64.b64decode(fields[2])).digest()).decode().rstrip('=')
        except Exception:
            continue
        if fp == PIN:
            matches.append(line)
    if not matches:
        raise SafeStop('HOST_CONTINUITY_PIN_MISMATCH_STOP')
    known = work / 'known_hosts'
    known.write_text('\n'.join(matches) + '\n')
    reader = Path('audit/telegram-v36-direct-readonly.py').read_bytes()
    if hashlib.sha256(reader).hexdigest() != os.environ['READER_SHA256']:
        raise SafeStop('REVIEWED_READER_CHANGED')
    compile(reader, 'fixed-yandex-access-reader', 'exec')
    options = ['-i', str(key), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes',
               '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' + str(known),
               '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'ConnectTimeout=15',
               '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=2']
    remote = 'cd /var/www/anytoour/data/www/d.anytoour.ru && .venv/bin/python -I -B -'
    with (work / 'report.json').open('wb') as output, (work / 'error').open('wb') as error:
        try:
            process = subprocess.run(['ssh', *options, user + '@' + host, remote], input=reader,
                                     stdout=output, stderr=error, timeout=280)
        except subprocess.TimeoutExpired:
            raise SafeStop('SSH_EXECUTION_TIMEOUT') from None
    if process.returncode:
        detail = (work / 'error').read_text(errors='replace')[:8000]
        if 'No such file or directory' in detail or "can't cd" in detail:
            raise SafeStop('REMOTE_DIRECTORY_OR_VENV_MISSING')
        if 'Permission denied' in detail:
            raise SafeStop('SSH_AUTHENTICATION_OR_PERMISSION_FAILED')
        if 'Host key verification failed' in detail:
            raise SafeStop('HOST_VERIFICATION_FAILED')
        raise SafeStop('SSH_EXECUTION_FAILED')
    path = work / 'report.json'
    if path.stat().st_size > 4_000_000:
        raise SafeStop('REPORT_SIZE_BOUND')
    report = json.loads(path.read_bytes())
    if report.get('probe_id') != 'anytour-telegram-v36-ads-20261208':
        raise SafeStop('REPORT_SCOPE_MISMATCH')
    if any(report.get(k) is not False for k in ('server_writes', 'advertising_writes', 'database_opened', 'token_exported')):
        raise SafeStop('REPORT_SAFETY_FLAGS_INVALID')
    return report


def public_summary(report):
    if report.get("posts") != int(os.environ["TARGET_COUNT"]):
        raise SafeStop("TARGET_COUNT_CHANGED")
    direct = report.get("direct") or {}
    publisher = report.get("publisher") or {}
    fields = ("telegram_direct", "telegram_canonical", "max_canonical", "combined_canonical")
    def mids(values):
        return sorted({str(mid) for mid in values if re.fullmatch(r"[1-9][0-9]{0,9}", str(mid))}, key=int)
    def feed(item):
        if not isinstance(item, dict):
            return {"state": "unavailable"}
        fields = {key: item[key] for key in ("state", "type", "offers", "collections", "status", "source_read", "publisher", "origin", "items", "updated_at") if key in item}
        return fields | {"literal_matches": mids(item.get("literal", {})), "resolved_posts": mids(item.get("resolved_posts", []))}
    listed_telegram = direct.get("separate_telegram_feed") or {}
    extra = feed(listed_telegram.get("metadata")) if listed_telegram.get("listed_by_eligible_ads_and_groups") is True else {}
    projected = (report.get("telegram_projection") or {}).get("candidates", {})
    resolved_targets = [
        match.group(1) for item in projected.values()
        if (match := re.fullmatch(r"https://t\.me/anytour/([1-9][0-9]{0,9})", item.get("live") or ""))
    ]
    return {
        "schema": 1,
        "wave": os.environ["TARGET_SCOPE"],
        "target_list_sha256": os.environ["TARGET_LIST_SHA256"],
        "asof": report.get("finished_at_utc"),
        "status": report.get("status"),
        "service_error_codes": [row.get("code") for row in report.get("errors", []) if row.get("code")],
        "target_count": report["posts"],
        "active_campaigns": direct.get("active_campaigns"),
        "inspected": direct.get("inspected"),
        "route_states": direct.get("route_states"),
        "direct_matching_mids": mids([mid for mid, evidence in direct.get("matches", {}).items() if evidence]
                                    + [mid for mid, evidence in direct.get("literal_matches", {}).items() if evidence]
                                    + extra.get("literal_matches", []) + extra.get("resolved_posts", []) + resolved_targets),
        "source_states": {str(key): feed(item) for key, item in (direct.get("feeds") or {}).items()},
        "source_serving_cache_read": direct.get("serving_cache_read"),
        "known_telegram_feed": feed((direct.get("separate_telegram_feed") or {}).get("metadata")),
        "publisher": {key: {"state": publisher.get(key, {}).get("state"),
                             "offers": publisher.get(key, {}).get("offers"),
                             "sha256": publisher.get(key, {}).get("sha256"),
                             "matching_mids": mids(publisher.get(key, {}).get("literal", {}))}
                      for key in fields},
        "projection_state": (report.get("telegram_projection") or {}).get("state"),
        "server_writes": False,
        "advertising_writes": False,
        "database_opened": False,
        "token_exported": False,
    }


if __name__ == "__main__":
    with tempfile.TemporaryDirectory() as work:
        result = public_summary(execute(Path(work)))
    text = json.dumps(result, ensure_ascii=False, sort_keys=True, allow_nan=False)
    Path("telegram-v36-ads.json").write_text(text + "\n", encoding="utf-8")
    print(text)
