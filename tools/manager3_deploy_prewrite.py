"""Existing Deploy only. Inspect the first staged v3. Never activate or authorize it."""
import fcntl
import hashlib
import signal
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys

sys.path.append(str(Path(__file__).resolve().parent))
import manager3_ui_package as ui
from manager3_ui_snapshot import PreparedInterface, _same


def held(path, fd, mode):
    named = path.lstat()
    if (path.resolve(strict=True) != path.absolute() or not stat.S_ISREG(named.st_mode)
            or named.st_nlink != 1 or not os.path.samestat(named, os.fstat(fd))):
        raise ValueError('changed lock')
    info = Path(f'/proc/self/fdinfo/{fd}').read_text()
    if not any(row[:1] == ['lock:'] and row[2:5] == ['FLOCK', 'ADVISORY', mode]
               and row[7:] == ['0', 'EOF'] for row in map(str.split, info.splitlines())):
        raise ValueError('lock not held')


def exchange(request, response):
    digest = hashlib.sha256(request.encode()).hexdigest()
    expected_reply = f'manager3_v3_{response}={digest}\n'.encode()
    print(request, flush=True)
    signal.alarm(50)
    try:
        if sys.stdin.buffer.readline(len(expected_reply) + 1) != expected_reply:
            sys.exit('manager3_v3=publisher_required')
    finally:
        signal.alarm(0)
    return digest


def inspect_slot(app, candidate, monitor, *, active, observed_probe=None, prepared=None):
    """Observe exactly one specified edge. The CLI never requests a restore."""
    private = app.parent / 'max-search-bot-private-logs'
    registry = private / 'manager3-ui-releases'

    def locks(mode):
        held(monitor, 9, 'WRITE')
        held(private / 'hotel-catalogue-releases/operation.lock', 8, 'WRITE')
        held(private / 'manager2-style-releases/operation.lock', 7, 'WRITE')
        held(registry / 'operation.lock', 6, mode)
        return set(os.listdir(registry))

    names = locks('READ')
    if not active and names == {'operation.lock'}:
        return None
    if ('current' in names) != active or 'pending.json' in names or not re.fullmatch('[a-f0-9]{40}', candidate):
        raise ValueError('unexpected Manager3 state')
    base = ui.git(app, 'rev-parse', 'HEAD').decode().strip()
    first, source, tree = ui.git(app, 'show', '-s', '--no-notes', '--format=%P %T', candidate).decode().split()
    if first != base or ui.git(app, 'rev-parse', source + '^{tree}').decode().strip() != tree:
        raise ValueError('unexpected Manager3 merge')
    # The observation-only CLI never accepts a prepared result over the wire.
    if prepared is None:
        prepared = PreparedInterface(app, base, source, observation_only=True)
    if type(prepared) is not PreparedInterface:
        raise ValueError('invalid Manager3 precheck')
    receipt = prepared.receipt_for(base, source)
    expected = prepared.expected
    version = receipt['version']
    if names != {'operation.lock', 'receipt.json', version} | ({'current'} if active else set()):
        raise ValueError('unexpected Manager3 stage')

    def verify_stage(previous=None):
        fcntl.flock(6, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if locks('WRITE') != names or set(os.listdir(registry / version)) != dict(expected.files).keys():
            raise ValueError('changed Manager3 stage')
        _same(registry / 'receipt.json', json.dumps(receipt, sort_keys=True).encode())
        observed = expected.first_switch(app, 6)
        if observed.state != ('v3' if active else 'bundled') or ui.git(app, 'rev-parse', 'HEAD').decode().strip() != base:
            raise ValueError('changed Manager3 base')
        if (previous is not None and observed != previous) or locks('WRITE') != names:
            raise ValueError('changed Manager3 stage')
        return observed

    observed = verify_stage()
    # Do not block PHP readers during runner I/O. Both lock conversions may
    # drop the lock. Recheck the staged identities and all bytes on return.
    fcntl.flock(6, fcntl.LOCK_SH | fcntl.LOCK_NB)
    if locks('READ') != names:
        raise ValueError('changed Manager3 locks')
    probe = f'manager3_v3_probe={candidate}:{base}:{source}:{version}:{os.urandom(32).hex()}'
    print('manager3_v3=verified', flush=True)
    digest = exchange(probe, 'observed')
    verify_stage(observed)
    if observed_probe is not None:
        observed_probe(digest)
    return receipt


if __name__ == '__main__':
    os.environ.update(GIT_ALLOW_PROTOCOL='', GIT_NO_LAZY_FETCH='1', GIT_OPTIONAL_LOCKS='0')
    try:
        result = inspect_slot(Path.cwd(), sys.argv[1], Path(sys.argv[2]), active=False)
    except (OSError, ValueError, subprocess.SubprocessError):
        sys.exit('manager3_v3=refused')
    if result:
        # The observed slot does not authorize an installation or APP fallback.
        sys.exit('manager3_v3=slot_observed switch_disabled')
