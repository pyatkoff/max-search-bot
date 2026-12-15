"""Rehearse two pinned Manager3 v3 versions on a disposable copy of one installed APP."""
import argparse
from dataclasses import replace
import fcntl
from hashlib import sha256
import json
import os
from pathlib import Path
import subprocess
import tempfile

import manager3_ui_package as ui
import manager3_ui_preflight as page
from manager3_build_source import READ_API, _changed, _digest, observe_source
from manager3_restore_history import MAX_COMMITS
from manager3_ui_snapshot import ExpectedStyles, _identity, _same


def _pair_state(app, fd, registry, active, retained):
    # Check both immutable directories. The inactive one may be needed by a
    # previously opened page or by rollback. Never follow a replacement.
    other = registry / retained.receipt[2]
    paths = [other, *(other / name for name, _ in retained.files)]
    state = active.first_switch(app, fd)
    if state.state != 'v3':
        raise ValueError('expected active Manager3 v3')
    identity = tuple(map(_identity, paths))
    for name, data in retained.files:
        _same(other / name, data)
    if identity != tuple(map(_identity, paths)):
        raise ValueError('changed retained Manager3 version')
    active.recheck_first_switch(app, fd, state)
    return state, identity


def _hashes(files):
    return {name: sha256(data).hexdigest() for name, data in files.items()}


def _lineage(repo, base, head, allowed):
    # Endpoint equality alone misses an extra path edited and reverted
    # between the two releases. Inspect every parent edge, without path filters.
    graph = ui.git(repo, 'rev-list', '--parents', '--max-count=' + str(MAX_COMMITS + 1),
                   base + '..' + head).decode('ascii').splitlines()
    if not graph or len(graph) > MAX_COMMITS:
        raise ValueError('invalid Manager3 review history')
    for row in graph:
        child, *parents = row.split()
        if not parents:
            raise ValueError('incomplete Manager3 review history')
        for parent in parents:
            if ui.git(repo, 'diff', '--no-ext-diff', '--ignore-submodules=none',
                      '--no-renames', '--name-only', '-z', parent, child, '--'):
                _changed(repo, parent, child, allowed)


def _review(repo, base, reviewed, snapshot, *, previous=None):
    _, source, version = snapshot.receipt
    proof = observe_source(repo, base, reviewed, source)
    files = dict(snapshot.files)
    assets = _hashes({name: files[name] for name in ui.INTERFACE})
    if (proof['base'], proof['reviewed'], proof['source'], proof['version'], proof['assets']) != (
            base, reviewed, source, version, assets):
        raise ValueError('different Manager3 review snapshot')
    # Imports disappear from the bundle. Check the delivered bytes as well as the raw inputs.
    if previous is not None:
        prior = dict(previous.files)
        if any(assets[name] == proof['bundled'][name] and prior[name] != files[name]
               for name in ui.INTERFACE):
            raise ValueError('implicit Manager3 asset rollback')
    _lineage(repo, base, source, proof['changed'])
    _lineage(repo, base, reviewed, proof['changed'] + proof['review_only'])
    return {key: proof[key] for key in ('reviewed', 'source', 'version', 'changed', 'review_only',
                                        'review_sha256', 'transfer_sha256')}


def rehearse(repo, base, current, successor, *, current_reviewed, next_reviewed):
    """The reviewer supplies both reviewed IDs separately from each (source, version)."""
    with tempfile.TemporaryDirectory() as tmp:
        top = Path(tmp).resolve()
        app = top / 'app'
        registry = top / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.mkdir(parents=True)
        pointer = registry / 'current'
        snapshots = [ExpectedStyles.prepare(repo, base, active=(base, source, version), interface=True)
                     for source, version in (current, successor)]
        api = ui.read_blobs(repo, base, READ_API)
        first, second = (replace(s, core=(*s.core, *api.items())) for s in snapshots)
        if current[1] == successor[1]:
            raise ValueError('unchanged Manager3 interface')
        try:
            ui.git(repo, 'merge-base', '--is-ancestor', current[0], successor[0])
        except subprocess.CalledProcessError as error:
            raise ValueError('stale Manager3 successor') from error
        installed = dict(first.core)
        # Do not let a rebuilt reader silently discard one changed module.
        prior = ui.read_blobs(repo, current[0], ui.INTERFACE_INPUTS)
        proposed = ui.read_blobs(repo, successor[0], ui.INTERFACE_INPUTS)
        if any(prior[path] != installed[path] and proposed[path] == installed[path] for path in ui.INTERFACE_INPUTS):
            raise ValueError('implicit Manager3 input rollback')
        reviews = [_review(repo, base, current_reviewed, first),
                   _review(repo, base, next_reviewed, second, previous=first)]
        try:
            ui.git(repo, 'merge-base', '--is-ancestor', current_reviewed, next_reviewed)
        except subprocess.CalledProcessError as error:
            raise ValueError('stale Manager3 review') from error
        for path in (*ui.LOADER, 'manager3/workspace.php'):
            if installed[path] != (page.ROOT / path).read_bytes():
                raise ValueError('unreviewed Manager3 PHP')
        for path, data in installed.items():
            dest = app / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(data)
        for index, snapshot in enumerate(snapshots):
            _, source, version = snapshot.receipt
            build = top / str(index)
            ui.prepare(repo, base, source, build, interface=True)
            ui.verify(repo, base, source, build, interface=True)
            (build / version).rename(registry / version)

        # Only this disposable registry is writable. Real PHP readers take
        # a shared lock so release the writer during each page observation.
        readings = []
        with (registry / 'operation.lock').open('xb') as lock:
            fd = lock.fileno()
            fcntl.flock(fd, fcntl.LOCK_EX)
            if first.first_switch(app, fd).state != 'bundled':
                raise ValueError('unexpected Manager3 fixture')
            pointer.symlink_to(registry / current[1])
            for index, (active, retained) in enumerate(((first, second), (second, first), (first, second))):
                state = _pair_state(app, fd, registry, active, retained)
                fcntl.flock(fd, fcntl.LOCK_UN)
                visible = page._observe(app, dict(active.files), active.receipt[2])
                other = {name: page._php(app, f'{page.ENDPOINT}?asset={name}&release={retained.receipt[2]}')
                         for name in ui.INTERFACE}
                expected = dict(retained.files)
                if any(other[name] != expected[name] for name in ui.INTERFACE):
                    raise ValueError('lost retained Manager3 asset')
                fcntl.flock(fd, fcntl.LOCK_EX)
                if state != _pair_state(app, fd, registry, active, retained):
                    raise ValueError('stale Manager3 pair')
                readings.append(dict(version=active.receipt[2], assets=_hashes(visible),
                                     retained=retained.receipt[2], retained_assets=_hashes(other)))
                if index < 2:
                    staged = top / 'next'
                    staged.symlink_to(registry / retained.receipt[2])
                    staged.replace(pointer)

        before, switched, restored = readings
        if (before != restored or before['assets'] != switched['retained_assets']
                or switched['assets'] != restored['retained_assets']):
            raise ValueError('incomplete Manager3 restoration')
        proof = dict(schema='anytour.manager3-pair-fixture.v2', base=base, reviews=reviews,
                     core_sha256=_digest(_hashes(installed)), current_source=current[0],
                     next_source=successor[0], before=before, switched=switched, restored=restored)
        return dict(**proof, fixture_sha256=_digest(proof), manager3_admitted=False, perform_actions=False)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument('--repository', type=Path, required=True)
    for name in ('base', 'current-source', 'current-version', 'current-reviewed',
                 'next-source', 'next-version', 'next-reviewed'):
        parser.add_argument('--' + name, required=True)
    args = parser.parse_args()
    os.environ.update(GIT_ALLOW_PROTOCOL='', GIT_NO_LAZY_FETCH='1')
    try:
        print(json.dumps(rehearse(args.repository, args.base, (args.current_source, args.current_version),
                                  (args.next_source, args.next_version), current_reviewed=args.current_reviewed,
                                  next_reviewed=args.next_reviewed), sort_keys=True))
    except (OSError, ValueError, subprocess.SubprocessError):
        parser.exit(1, 'Manager3 offline pair refused\n')
