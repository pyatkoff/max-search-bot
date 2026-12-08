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
    reader = Path('audit/telegram-tg4086314-direct-readonly.py').read_bytes()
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
    if report.get('posts') != int(os.environ['TARGET_COUNT']):
        raise SafeStop('TARGET_COUNT_CHANGED')
    return {'schema': 1, 'wave': os.environ['TARGET_SCOPE'], 'asof': report['finished_at_utc'],
            'target_list_sha256': os.environ['TARGET_LIST_SHA256'], 'target_count': report['posts'],
            **report['source'], 'server_writes': False, 'advertising_writes': False, 'token_exported': False}


if __name__ == "__main__":
    with tempfile.TemporaryDirectory() as work:
        result = public_summary(execute(Path(work)))
    text = json.dumps(result, ensure_ascii=False, sort_keys=True, allow_nan=False)
    Path("telegram-active-direct-feed.json").write_text(text + "\n", encoding="utf-8")
    print(text)
