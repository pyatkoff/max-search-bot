"""Rehearse two pinned Manager3 v3 versions on a disposable copy of one installed APP."""
import argparse
from contextlib import contextmanager
from dataclasses import dataclass, replace
import fcntl
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

import manager3_ui_package as ui
import manager3_ui_preflight as page
from manager3_build_source import (READ_API, ReceivedSwitch, _changed, _digest, observe_source,
                                   prepare_received_switch)
from manager3_restore_history import MAX_COMMITS
from manager3_ui_snapshot import ExpectedStyles, _exclusive, _identity, _locked, _same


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


@dataclass(frozen=True)
class ReceivedPair:
    """Read-only evidence for the existing publisher. Never infer the intended direction."""
    current: ReceivedSwitch
    successor: ReceivedSwitch
    fixture_digest: str

    def observe(self, app, fd, *, active_version):
        active, retained = self.current.expected, self.successor.expected
        if active_version == retained.receipt[2]:
            active, retained = retained, active
        if active_version != active.receipt[2]:
            raise ValueError('unexpected Manager3 active version')
        registry = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        self.successor._current(app)
        state = _pair_state(app, fd, registry, active, retained)
        self.successor._current(app)
        # A fresh merge of the same retained bytes must invalidate rollback evidence too.
        return self.fixture_digest, self.successor.record_digest, self.current.merge, self.successor.merge, state

    def recheck(self, app, fd, observed, *, active_version):
        if self.observe(app, fd, active_version=active_version) != observed:
            raise ValueError('stale received Manager3 pair')

    def check_before_write(self, app, fd, observed, *, active_version, target_version,
                           publisher_sha256, read_intent):
        """Read-only check under the sole publisher's existing lock.

        The publisher pins its own operation digest independently of the transfer.
        read_intent must reread its authenticated local decision without network
        access, returning no intent on expiry or uncertainty. No write or grant.
        """
        intent = self._intent(active_version, target_version, publisher_sha256, read_intent)
        self.recheck(app, fd, observed, active_version=active_version)
        for _ in range(2):
            _check_intent(intent, read_intent)
            self.recheck(app, fd, observed, active_version=active_version)
        return dict(phase='before_write_observation_only', intent=intent, intent_sha256=_digest(intent),
                    manager3_admitted=False, perform_actions=False)

    def prepare_next_core(self, repo, candidate):
        """Resolve only the APP's Git objects before locking. UI source trees may be absent."""
        installed = self.current.expected.installed
        if (not isinstance(candidate, str) or not re.fullmatch('[a-f0-9]{40}', candidate)
                or candidate == installed or ui.git(repo, 'cat-file', '-t', candidate) != b'commit\n'):
            raise ValueError('expected a new full CORE commit ID')
        ui.git(repo, 'merge-base', '--is-ancestor', installed, candidate)
        paths = (*ui.INTERFACE_CORE, *READ_API)
        core = tuple(ui.read_blobs(repo, candidate, paths).items())
        if any(version.expected.core != core for version in (self.current, self.successor)):
            raise ValueError('incompatible Manager3 CORE')
        # Indirect dependencies still require separate review. Compare only
        # committed trees, never a runtime configuration or the working tree.
        if ui.git(repo, 'diff', '--no-ext-diff', '--no-textconv', '--ignore-submodules=none',
                  '--no-renames', '--name-only', '-z', installed, candidate, '--',
                  'manager', 'manager3', 'services', 'integrations', 'migrations', 'ai',
                  'tools/manager3_ui_package.py', 'tools/manager3_ui_snapshot.py',
                  'tools/manager3_build_source.py', 'tools/manager3_ui_pair.py', 'config.php'):
            raise ValueError('review changed Manager3 contracts')
        return PreparedPairCore(self, candidate)

    def _intent(self, active_version, target_version, publisher_sha256, read_intent):
        binding = self._binding(active_version, publisher_sha256, read_intent)
        target = binding.pop('retained')
        if target['version'] != target_version:
            raise ValueError('invalid Manager3 transition')
        return dict(binding, target=target)

    def _binding(self, active_version, publisher_sha256, read_intent):
        if (not isinstance(publisher_sha256, str) or not re.fullmatch('[0-9a-f]{64}', publisher_sha256)
                or not callable(read_intent)):
            raise ValueError('invalid Manager3 publisher')
        active, target = self.current, self.successor
        if active_version == target.expected.receipt[2]:
            active, target = target, active
        if active_version != active.expected.receipt[2]:
            raise ValueError('invalid Manager3 transition')

        def side(item):
            _, source, version = item.expected.receipt
            return dict(source=source, version=version, merge=item.merge, review_sha256=item.review_digest)

        return dict(publisher_sha256=publisher_sha256, fixture_sha256=self.fixture_digest,
                    installed=active.expected.installed, record_sha256=active.record_digest,
                    active=side(active), retained=side(target), revoked=False)


@dataclass(frozen=True)
class PreparedPairCore:
    """Read-only pre-check for the existing APP publisher. No switch or checkout."""
    pair: ReceivedPair
    candidate: str

    def check_before_checkout(self, app, fd, *, monitor, app_fd, active_version,
                              publisher_sha256, read_intent):
        # The publisher owns both descriptors and the fresh local decision.
        # An intent to switch UI is never an intent to retain it across CORE.
        intent = dict(self.pair._binding(active_version, publisher_sha256, read_intent),
                      operation='retain_manager3_pair', candidate=self.candidate)
        history = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-operations'
        available = history / 'available'

        def idle():
            _exclusive(monitor, app_fd, 'APP')
            if os.path.samestat(os.fstat(app_fd), os.fstat(fd)):
                raise ValueError('distinct APP and Manager3 locks required')
            # The registry's pending.json and the durable attempt are distinct.
            # Even after a crash before writing operation.json, refuse checkout.
            if ('pending' in os.listdir(history) or available.resolve(strict=True) != available
                    or os.listdir(available)):
                raise ValueError('pending Manager3 attempt')
            return _identity(history), _identity(available)

        journal = idle()
        state = self.pair.observe(app, fd, active_version=active_version)
        for _ in range(2):
            _check_intent(intent, read_intent)
            self.pair.recheck(app, fd, state, active_version=active_version)
            if idle() != journal:
                raise ValueError('changed Manager3 operation history')
        return dict(phase='before_checkout_observation_only', intent=intent, intent_sha256=_digest(intent),
                    manager3_admitted=False, perform_actions=False)


def _check_intent(intent, read_intent):
    decision = read_intent()
    if not isinstance(decision, dict) or decision.get('revoked') is not False or decision != intent:
        raise ValueError('stale Manager3 publisher intent')


def prepare_received_pair(repo, preparation, *, current, fixture_sha256, installed_repo,
                          installed, record_digest, read_record):
    """Called inside inspectPairedBuild, before locking, with the publisher's own fixture digest.

    The receiver supplies its independently verified A. The recovered B checkout
    need not contain A's tree. No transfer can authorize a pointer change.
    """
    fields = {'base', 'source', 'version', 'reviewed', 'review_sha256', 'transfer_sha256', 'merge'}
    if (not isinstance(current, ReceivedSwitch) or current.record_digest != record_digest
            or current.expected.installed != installed
            or not isinstance(fixture_sha256, str) or not re.fullmatch('[0-9a-f]{64}', fixture_sha256)
            or not isinstance(preparation, dict)
            or set(preparation) != {'pin', 'pair', 'manager3_admitted', 'perform_actions'}
            or not isinstance(preparation['pin'], dict) or set(preparation['pin']) != fields
            or preparation['manager3_admitted'] is not False or preparation['perform_actions'] is not False):
        raise ValueError('invalid received Manager3 pair')
    successor = prepare_received_switch(repo, preparation['pin'], installed_repo=installed_repo,
                                        installed=installed, record_digest=record_digest, read_record=read_record)
    a, b = current.expected, successor.expected
    if (not a.receipt or a.receipt[0] != installed or a.receipt[2] == b.receipt[2] or a.core != b.core
            or preparation['pair'] != dict(fixture_sha256=fixture_sha256,
                core_sha256=_digest(_hashes(dict(b.core))), rollback_version=a.receipt[2],
                rollback_review_sha256=current.review_digest, next_version=b.receipt[2],
                next_review_sha256=successor.review_digest)):
        raise ValueError('different received Manager3 pair')
    return ReceivedPair(current, successor, fixture_sha256)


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


def _operation(active, target, intent_sha256):
    # The publisher can reconstruct this exact record without trusting any
    # journal fields as authority, paths or instructions to repeat the write.
    record = dict(schema='anytour.manager3-ui-attempt.v1', active=active, target=target,
                  intent_sha256=intent_sha256)
    return (json.dumps(record, sort_keys=True, separators=(',', ':')) + '\n').encode()


def _sync_dir(directory):
    fd = os.open(directory, os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


@contextmanager
def _disposable_registry():
    """Only expose operations bound to this temporary tree, never a caller-supplied path."""
    with tempfile.TemporaryDirectory() as tmp:
        top = Path(tmp).resolve()
        app = top / 'app'
        registry = top / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.mkdir(parents=True)
        # Provision once, outside the writer's disposable staging area. Never
        # bootstrap a missing journal on restart, even if current looks right.
        history = registry.parent / 'manager3-ui-operations'
        available = history / 'available'
        available.mkdir(parents=True)
        pending = history / 'pending'
        journal = pending / 'operation.json'
        _sync_dir(registry.parent)

        # The installed APP holds the monitor journal flock (deploy_monitor_lock.sh,
        # FD 9) across checkout and migrations. Model that existing outer mutex,
        # never the real monitor journal or a caller-supplied path. PHP needs to
        # share the inner Manager3 lock while the publisher still owns the outer.
        monitor = top / 'monitor.jsonl'
        monitor.touch(exist_ok=False)
        lock = registry / 'operation.lock'
        lock.touch(exist_ok=False)

        @contextmanager
        def writer():
            with monitor.open('rb') as owner, lock.open('rb') as inner:
                app_fd, fd = owner.fileno(), inner.fileno()
                fcntl.flock(app_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
                _exclusive(monitor, app_fd, 'APP')
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
                yield app_fd, fd

        @contextmanager
        def switch(app_fd, fd, version, check, verify, *, intent_sha256=None, read_intent=None):
            """Keep both directions fenced until the caller accepts the readback."""
            if not re.fullmatch('[0-9a-f]{64}-[0-9a-f]{64}', version):
                raise ValueError('invalid fixture target')
            _exclusive(monitor, app_fd, 'APP')
            prior = _locked(registry, fd)
            confirmed = history / ('confirmed-' + version)
            if (confirmed.exists() or pending.exists() or not available.is_dir()
                    or available.resolve(strict=True) != available):
                raise FileExistsError('already attempted')
            source = Path(prior).name if prior else ''
            if (not re.fullmatch('[0-9a-f]{64}-[0-9a-f]{64}', source) or source == version
                    or prior != str(registry / source)):
                raise ValueError('invalid fixture source')
            wire = _operation(source, version, intent_sha256)
            available.rename(pending)
            with journal.open('xb') as stream:
                stream.write(wire)
                stream.flush()
                os.fsync(stream.fileno())
            _sync_dir(pending)
            _sync_dir(history)
            attempt = top / 'unconfirmed'
            attempt.mkdir()
            staged = attempt / 'next'
            staged.symlink_to(registry / version)
            observation = check(version)
            # The bare package rehearsal has no publisher. A received switch
            # must bind its fresh decision to the durable attempt before writing.
            def recheck():
                if isinstance(observation, dict) or intent_sha256 is not None or read_intent is not None:
                    if (not isinstance(observation, dict) or not intent_sha256 or not callable(read_intent)
                            or observation.get('intent_sha256') != intent_sha256
                            or _digest(observation.get('intent')) != intent_sha256):
                        raise ValueError('different Manager3 journal intent')
                    _check_intent(observation['intent'], read_intent)
                _same(journal, wire)
                _exclusive(monitor, app_fd, 'APP')

            recheck()
            if staged.readlink() != registry / version or _locked(registry, fd) != prior:
                raise ValueError('changed fixture target')
            staged.replace(registry / 'current')
            _sync_dir(registry)
            result = verify()
            yield observation, result
            recheck()
            if _locked(registry, fd) != str(registry / version):
                raise ValueError('changed fixture readback')
            attempt.rmdir()
            pending.rename(confirmed)
            _sync_dir(history)
            available.mkdir()
            _sync_dir(history)

        def reconcile(app_fd, fd, received, *, active_version, target_version, publisher_sha256, read_intent):
            """Read both installed versions only. A matching page cannot acknowledge a write."""
            intent = received._intent(active_version, target_version, publisher_sha256, read_intent)
            digest = _digest(intent)
            wire = _operation(active_version, target_version, digest)
            versions = {item.expected.receipt[2]: item.expected for item in (received.current, received.successor)}
            _exclusive(monitor, app_fd, 'APP')
            pointer = _locked(registry, fd)
            current = next((v for v in versions if pointer == str(registry / v)), None)
            if current is None:
                raise ValueError('unexpected Manager3 pointer')
            other = target_version if current == active_version else active_version
            state = received.observe(app, fd, active_version=current)
            identity = _identity(journal)

            def recheck():
                _check_intent(intent, read_intent)
                _same(journal, wire)
                if available.exists() or _identity(journal) != identity:
                    raise ValueError('changed Manager3 journal')
                received.recheck(app, fd, state, active_version=current)
                _exclusive(monitor, app_fd, 'APP')

            recheck()
            reading = _read_versions(app, fd, registry, versions[current], versions[other])
            recheck()
            return dict(phase='unconfirmed_observation_only', observed=current, readings_sha256=_digest(reading),
                        intent_sha256=digest, journal_sha256=sha256(wire).hexdigest(),
                        manager3_admitted=False, perform_actions=False)

        yield app, registry, writer, switch, reconcile


def _read_versions(app, fd, registry, active, retained):
    state = _pair_state(app, fd, registry, active, retained)
    fcntl.flock(fd, fcntl.LOCK_UN)
    try:
        visible = page._observe(app, dict(active.files), active.receipt[2])
        other = {name: page._php(app, f'{page.ENDPOINT}?asset={name}&release={retained.receipt[2]}')
                 for name in ui.INTERFACE}
        expected = dict(retained.files)
        if any(other[name] != expected[name] for name in ui.INTERFACE):
            raise ValueError('lost retained Manager3 asset')
    finally:
        fcntl.flock(fd, fcntl.LOCK_EX)
    if state != _pair_state(app, fd, registry, active, retained):
        raise ValueError('stale Manager3 pair')
    return dict(version=active.receipt[2], assets=_hashes(visible),
                retained=retained.receipt[2], retained_assets=_hashes(other))


def rehearse(repo, base, current, successor, *, current_reviewed, next_reviewed):
    """The reviewer supplies both reviewed IDs separately from each (source, version)."""
    with _disposable_registry() as (app, registry, writer, switch, _):
        top = app.parent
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
        with writer() as (app_fd, fd):
            if first.first_switch(app, fd).state != 'bundled':
                raise ValueError('unexpected Manager3 fixture')
            pointer.symlink_to(registry / current[1])
            readings.append(_read_versions(app, fd, registry, first, second))
            for active, retained in ((first, second), (second, first)):
                with switch(app_fd, fd, retained.receipt[2],
                            lambda _: _pair_state(app, fd, registry, active, retained),
                            lambda: _read_versions(app, fd, registry, retained, active)) as (_, result):
                    readings.append(result)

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
