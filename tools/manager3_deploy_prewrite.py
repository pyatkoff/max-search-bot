"""Existing Deploy only. Inspect the first staged v3. Never activate or authorize it."""
import fcntl
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys

sys.path.append(str(Path(__file__).resolve().parent))
import manager3_ui_package as ui
from manager3_ui_snapshot import ExpectedStyles, _same


def held(path, fd, mode):
    named = path.lstat()
    if (path.resolve(strict=True) != path.absolute() or not stat.S_ISREG(named.st_mode)
            or named.st_nlink != 1 or not os.path.samestat(named, os.fstat(fd))):
        raise ValueError('changed lock')
    info = Path(f'/proc/self/fdinfo/{fd}').read_text()
    if not any(row[:1] == ['lock:'] and row[2:5] == ['FLOCK', 'ADVISORY', mode]
               and row[7:] == ['0', 'EOF'] for row in map(str.split, info.splitlines())):
        raise ValueError('lock not held')


def inspect(app, candidate, monitor):
    private = app.parent / 'max-search-bot-private-logs'
    registry = private / 'manager3-ui-releases'

    def locks(mode):
        held(monitor, 9, 'WRITE')
        held(private / 'hotel-catalogue-releases/operation.lock', 8, 'WRITE')
        held(private / 'manager2-style-releases/operation.lock', 7, 'WRITE')
        held(registry / 'operation.lock', 6, mode)
        return set(os.listdir(registry))

    names = locks('READ')
    if names == {'operation.lock'}:
        return None
    if 'current' in names or 'pending.json' in names or not re.fullmatch('[a-f0-9]{40}', candidate):
        raise ValueError('unexpected Manager3 state')
    base = ui.git(app, 'rev-parse', 'HEAD').decode().strip()
    first, source, tree = ui.git(app, 'show', '-s', '--no-notes', '--format=%P %T', candidate).decode().split()
    if first != base or ui.git(app, 'rev-parse', source + '^{tree}').decode().strip() != tree:
        raise ValueError('unexpected Manager3 merge')
    receipt, files = ui.package(app, base, source, interface=True)
    version = receipt['version']
    if names != {'operation.lock', 'receipt.json', version}:
        raise ValueError('unexpected Manager3 stage')
    core = ui.read_blobs(app, base, ui.INTERFACE_CORE)
    expected = ExpectedStyles(base, (base, source, version), tuple(files.items()), tuple(core.items()))

    # No wait with readers blocked. A flock upgrade can drop the shared
    # lock, so inspect the complete state again after obtaining exclusivity.
    fcntl.flock(6, fcntl.LOCK_EX | fcntl.LOCK_NB)
    if locks('WRITE') != names or set(os.listdir(registry / version)) != set(files):
        raise ValueError('changed Manager3 stage')
    _same(registry / 'receipt.json', json.dumps(receipt, sort_keys=True).encode())
    observed = expected.first_switch(app, 6)
    if observed.state != 'bundled' or ui.git(app, 'rev-parse', 'HEAD').decode().strip() != base:
        raise ValueError('changed Manager3 base')
    expected.recheck_first_switch(app, 6, observed)
    if locks('WRITE') != names:
        raise ValueError('changed Manager3 locks')
    return receipt


if __name__ == '__main__':
    os.environ.update(GIT_ALLOW_PROTOCOL='', GIT_NO_LAZY_FETCH='1', GIT_OPTIONAL_LOCKS='0')
    try:
        result = inspect(Path.cwd(), sys.argv[1], Path(sys.argv[2]))
    except (OSError, ValueError, subprocess.SubprocessError):
        sys.exit('manager3_v3=refused')
    if result:
        # A local receipt cannot replace fresh independent #1122 reads.
        # Do not let an ordinary APP reset stand in for the pending switch.
        sys.exit('manager3_v3=verified publisher_required')
