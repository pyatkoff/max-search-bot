"""Rehearse a one-step Manager3 rebuild from bundled, offline and without release authority."""
import argparse
import fcntl
from hashlib import sha256
import json
import os
from pathlib import Path
import subprocess
import tempfile

import manager3_ui_package as ui
import manager3_ui_preflight as page
from manager3_restore_history import bundled_digests
from manager3_ui_snapshot import ExpectedStyles


def rehearse(repo, *, original, rebuilt):
    """Both triples are (base, source, version) from independent, pinned observations."""
    base = rebuilt[0]
    if original[0] == base:
        raise ValueError('expected a different APP')
    old, new = (ExpectedStyles.prepare(repo, base, active=pin, interface=True)
                for pin in (original, rebuilt))
    core = dict(new.core)
    for path in (*ui.LOADER, 'manager3/workspace.php'):
        if core[path] != (page.ROOT / path).read_bytes():
            raise ValueError('unreviewed Manager3 PHP')
    if ui.read_profile_base(repo, original[0]) != ui.read_profile_base(repo, base):
        raise ValueError('changed Manager3 profile baseline')
    prior, current = (dict(item.files) for item in (old, new))
    manifest = json.loads(current['manifest.json'])
    if json.loads(prior['manifest.json']).get('read') != manifest.get('read'):
        raise ValueError('changed Manager3 read profile')
    if any(prior[name] != current[name] for name in ui.INTERFACE):
        raise ValueError('changed Manager3 asset')
    # A publish from bundled cannot switch the profile and client bytes together.
    bundled = bundled_digests(repo, base)
    if 'read' in manifest and manifest['assets'] != bundled:
        raise ValueError('separate profile publish required')

    with tempfile.TemporaryDirectory() as tmp:
        top = Path(tmp).resolve()
        app = top / 'app'
        root = top / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        root.mkdir(parents=True)
        for path, data in core.items():
            dest = app / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(data)
        for package in (old, new):
            directory = root / package.receipt[2]
            directory.mkdir()
            for name, data in package.files:
                (directory / name).write_bytes(data)

        fallback = ExpectedStyles.prepare(repo, base, active=None)
        pointer = root / 'current'
        with (root / 'operation.lock').open('xb') as lock:
            fd = lock.fileno()
            previous = fallback
            for state in (old, fallback, new, fallback):
                fcntl.flock(fd, fcntl.LOCK_EX)
                previous.verify_locked(app, fd)
                version = state.receipt[2] if state.receipt else None
                if version:
                    pointer.symlink_to(root / version)
                else:
                    pointer.unlink()
                state.verify_locked(app, fd)
                fcntl.flock(fd, fcntl.LOCK_UN)
                # The PHP reader takes its own shared lock, including for previously opened tabs.
                served = page._observe(app, dict(state.files), version)
                hashes = {name: sha256(data).hexdigest() for name, data in served.items()}
                if hashes != (manifest['assets'] if version else bundled):
                    raise ValueError('unexpected Manager3 page')
                for name in ui.INTERFACE:
                    url = f'{page.ENDPOINT}?asset={name}&release='
                    for pin in (original, rebuilt):
                        if page._php(app, url + pin[2]) != prior[name]:
                            raise ValueError('lost Manager3 release URL')
                    if sha256(page._php(app, url + 'bundled&sha=' + bundled[name])).hexdigest() != bundled[name]:
                        raise ValueError('lost Manager3 bundled URL')
                previous = state

    return dict(phase='offline_rehearsal_only', original=original, rebuilt=rebuilt,
                profile=manifest.get('read', {}).get('transcript', 'conditional'),
                assets=manifest['assets'], core=manifest['core'], bundled=bundled,
                manager3_admitted=False, perform_actions=False)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument('--repository', type=Path, required=True)
    for option in ('--original', '--rebuilt'):
        parser.add_argument(option, required=True, nargs=3, metavar=('APP', 'SOURCE', 'VERSION'))
    args = parser.parse_args()
    os.environ.update(GIT_ALLOW_PROTOCOL='', GIT_NO_LAZY_FETCH='1')
    try:
        print(json.dumps(rehearse(args.repository, original=args.original, rebuilt=args.rebuilt)))
    except (ValueError, OSError, subprocess.SubprocessError):
        parser.exit(1, 'Manager3 offline return rehearsal refused\n')
