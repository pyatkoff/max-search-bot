"""Rehearse two pinned Manager3 v3 versions on a disposable copy of one installed APP."""
import argparse
from contextlib import contextmanager
from dataclasses import astuple, dataclass, replace
import fcntl
from functools import partial
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import secrets
import stat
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
    state = active.active_v3(app, fd)
    identity = tuple(map(_identity, paths))
    for name, data in retained.files:
        _same(other / name, data)
    if identity != tuple(map(_identity, paths)):
        raise ValueError('changed retained Manager3 version')
    if state != active.active_v3(app, fd):
        raise ValueError('stale Manager3 active version')
    return state, identity


def _hashes(files):
    return {name: sha256(data).hexdigest() for name, data in files.items()}


def _check_core_source(repo, candidate, first, *others):
    """Compare a first v3 or both reviewed versions with committed APP objects only."""
    installed = first.expected.installed
    if (not isinstance(candidate, str) or not re.fullmatch('[a-f0-9]{40}', candidate)
            or candidate == installed or ui.git(repo, 'cat-file', '-t', candidate) != b'commit\n'):
        raise ValueError('expected a new full CORE commit ID')
    ui.git(repo, 'merge-base', '--is-ancestor', installed, candidate)
    paths = (*ui.INTERFACE_CORE, *READ_API)
    core = tuple(ui.read_blobs(repo, candidate, paths).items())
    if any(version.expected.installed != installed or version.expected.core != core
           for version in (first, *others)):
        raise ValueError('incompatible Manager3 CORE')
    # Indirect dependencies still require separate review. Compare only
    # committed trees, never a runtime configuration or the working tree.
    if ui.git(repo, 'diff', '--no-ext-diff', '--no-textconv', '--ignore-submodules=none',
              '--no-renames', '--name-only', '-z', installed, candidate, '--',
              'manager', 'manager3', 'services', 'integrations', 'migrations', 'ai',
              'tools/manager3_ui_package.py', 'tools/manager3_ui_snapshot.py',
              'tools/manager3_build_source.py', 'tools/manager3_ui_pair.py', 'config', 'config.php'):
        raise ValueError('review changed Manager3 contracts')


@dataclass(frozen=True)
class ReceivedPair:
    """Read-only evidence for the existing publisher. Never infer the intended direction."""
    current: ReceivedSwitch
    successor: ReceivedSwitch
    fixture_digest: str
    rebind_sha256: str | None = None

    def observe(self, app, fd, *, active_version):
        active, retained = self.current.expected, self.successor.expected
        if not self.rebind_sha256 and any(item.receipt[0] != item.installed for item in (active, retained)):
            raise ValueError('missing Manager3 pair rebind')
        if active_version == retained.receipt[2]:
            active, retained = retained, active
        if active_version != active.receipt[2]:
            raise ValueError('unexpected Manager3 active version')
        registry = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        self.successor._current(app)
        state = _pair_state(app, fd, registry, active, retained)
        self.successor._current(app)
        # A fresh merge of the same retained bytes must invalidate rollback evidence too.
        binding = (self.fixture_digest, self.successor.record_digest, self.current.merge, self.successor.merge,
                   self.rebind_sha256)
        return binding, state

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
        _check_core_source(repo, candidate, self.current, self.successor)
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

        binding = dict(publisher_sha256=publisher_sha256, fixture_sha256=self.fixture_digest,
                       installed=active.expected.installed, record_sha256=active.record_digest,
                       active=side(active), retained=side(target), revoked=False)
        if self.rebind_sha256 is not None:
            binding['rebind_sha256'] = self.rebind_sha256
        return binding


@dataclass(frozen=True)
class PreparedPairCore:
    """Read-only pre-check for the existing APP publisher. No switch or checkout."""
    pair: ReceivedPair
    candidate: str

    def check_before_checkout(self, app, fd, **context):
        evidence, _ = self.capture_for_rebind(app, fd, **context)
        return evidence

    def _checkout_intent(self, active_version, publisher_sha256, read_intent):
        return dict(self.pair._binding(active_version, publisher_sha256, read_intent),
                    operation='retain_manager3_pair', candidate=self.candidate)

    def capture_for_rebind(self, app, fd, *, monitor, app_fd, active_version,
                           publisher_sha256, read_intent):
        intent = self._checkout_intent(active_version, publisher_sha256, read_intent)
        continuity = _check_window(self.pair, app, fd, monitor, app_fd, active_version, intent, read_intent)
        digest = _digest(intent)
        evidence = dict(phase='before_checkout_observation_only', intent=intent, intent_sha256=digest,
                        manager3_admitted=False, perform_actions=False)
        return evidence, CheckedPairCore(self, active_version, continuity, digest)

    def resume_after_checkout(self, app, fd, *, monitor, app_fd, active_version, publisher_sha256,
                              record_digest, read_record, read_intent, read_checkpoint):
        """Read only, after independently rebuilding the reviewed pair and checking the candidate.

        The original publisher must authenticate its private pre-checkout digest
        and a fresh resume decision locally. Never derive either from the live
        tree, the public receipt or a pending operation. No checkout or retry.
        """
        if not callable(read_checkpoint):
            raise ValueError('missing private Manager3 checkpoint')
        checkout = self._checkout_intent(active_version, publisher_sha256, read_intent)
        digest = _digest(checkout)

        def verify(continuity):
            expected = _checkpoint_digest(digest, continuity)
            observed = read_checkpoint()
            if not isinstance(observed, str) or observed != expected:
                raise ValueError('changed private Manager3 checkpoint across checkout')

        return self._observe_rebind(
            app, fd, monitor=monitor, app_fd=app_fd, active_version=active_version,
            publisher_sha256=publisher_sha256, record_digest=record_digest, read_record=read_record,
            read_intent=read_intent, checkout_sha256=digest, operation='resume_manager3_pair', verify=verify)

    def _observe_rebind(self, app, fd, *, monitor, app_fd, active_version, publisher_sha256,
                        record_digest, read_record, read_intent, checkout_sha256, operation, verify):
        def update(item):
            return replace(item, expected=replace(item.expected, installed=self.candidate),
                           record_digest=record_digest, read_record=read_record)

        if not callable(read_record):
            raise ValueError('missing Manager3 installation receipt')
        old = self.pair
        pair = ReceivedPair(update(old.current), update(old.successor), old.fixture_digest)
        intent = dict(pair._binding(active_version, publisher_sha256, read_intent),
                      operation=operation, checkout_sha256=checkout_sha256)
        pair = replace(pair, rebind_sha256=_digest(intent))
        _check_window(pair, app, fd, monitor, app_fd, active_version, intent, read_intent, verify)
        return pair


def _checkpoint_digest(checkout_sha256, continuity):
    journal, (active, retained) = continuity
    return _digest(dict(schema='anytour.manager3-pair-checkpoint.v1', checkout_sha256=checkout_sha256,
                        journal=journal, active=astuple(active), retained=retained))


@dataclass(frozen=True)
class CheckedPairCore:
    prepared: PreparedPairCore
    active_version: str
    continuity: tuple
    checkout_sha256: str

    def private_checkpoint_sha256(self):
        """For the publisher's authenticated local storage only, before checkout."""
        return _checkpoint_digest(self.checkout_sha256, self.continuity)

    def rebind(self, app, fd, *, monitor, app_fd, record_digest, read_record, publisher_sha256, read_intent):
        """Recheck the same pair against the publisher's independently authenticated new APP record."""
        def verify(continuity):
            if continuity != self.continuity:
                raise ValueError('changed Manager3 pair across checkout')

        return self.prepared._observe_rebind(
            app, fd, monitor=monitor, app_fd=app_fd, active_version=self.active_version,
            publisher_sha256=publisher_sha256, record_digest=record_digest, read_record=read_record,
            read_intent=read_intent, checkout_sha256=self.checkout_sha256, operation='rebind_manager3_pair',
            verify=verify)


def _check_window(pair, app, fd, monitor, app_fd, active_version, intent, read_intent, verify=None):
    history = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-operations'
    available = history / 'available'

    def idle():
        _exclusive(monitor, app_fd, 'APP')
        if os.path.samestat(os.fstat(app_fd), os.fstat(fd)):
            raise ValueError('distinct APP and Manager3 locks required')
        # The last installation read in pair.recheck runs after the UI file
        # checks. Both original lock descriptions must still be held then.
        _locked(history.parent / 'manager3-ui-releases', fd)
        # A crash before writing operation.json also blocks checkout.
        if ('pending' in os.listdir(history) or available.resolve(strict=True) != available
                or os.listdir(available)):
            raise ValueError('pending Manager3 attempt')
        confirmations = []
        for name in sorted(os.listdir(history)):
            if name.startswith('confirmed-'):
                operation = history / name / 'operation.json'
                if operation.resolve(strict=True) != operation:
                    raise ValueError('invalid Manager3 confirmation')
                confirmations.append((name, _identity(operation.parent), _identity(operation)))
        return _identity(monitor)[:2], _identity(history), _identity(available), tuple(confirmations)

    journal = idle()
    state = pair.observe(app, fd, active_version=active_version)
    _, files = state
    continuity = journal, files
    for _ in range(2):
        _check_intent(intent, read_intent)
        if verify is not None:
            verify(continuity)
        pair.recheck(app, fd, state, active_version=active_version)
        if idle() != journal:
            raise ValueError('changed Manager3 operation history')
    # A revocation can arrive during the last installation read. Do not
    # return a resumed pair based on a decision preceding that read.
    if intent['operation'] == 'resume_manager3_pair':
        _check_intent(intent, read_intent)
        if idle() != journal:
            raise ValueError('changed Manager3 operation history')
    # The APP receipt changes across checkout, both UI directories,
    # pointer, operation lock and all compatible CORE files must survive.
    return continuity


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
def _pair_locks(monitor, lock):
    with monitor.open('rb') as owner, lock.open('rb') as inner:
        app_fd, fd = owner.fileno(), inner.fileno()
        fcntl.flock(app_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        _exclusive(monitor, app_fd, 'APP')
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        _exclusive(lock, fd, 'Manager3')
        yield app_fd, fd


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

        writer = partial(_pair_locks, monitor, lock)

        @contextmanager
        def switch(app_fd, fd, version, check, verify, *, intent_sha256=None, read_intent=None, rebound=None):
            """Keep both directions fenced until the caller accepts the readback."""
            if not re.fullmatch('[0-9a-f]{64}-[0-9a-f]{64}', version):
                raise ValueError('invalid fixture target')
            _exclusive(monitor, app_fd, 'APP')
            prior = _locked(registry, fd)
            # Keep every earlier confirmation. Only an independently rebound
            # pair can use a fresh per-APP target, never a new publisher ID.
            scope = ''
            if rebound is not None:
                if not rebound.rebind_sha256 or not intent_sha256:
                    raise ValueError('expected rebound Manager3 pair')
                scope = rebound.current.expected.installed + '-'
            confirmed = history / ('confirmed-' + scope + version)
            names = os.listdir(history)
            if (confirmed.name in names or 'pending' in names
                    or not available.is_dir() or available.resolve(strict=True) != available or os.listdir(available)):
                raise FileExistsError('already attempted')
            source = Path(prior).name if prior else ''
            if (not re.fullmatch('[0-9a-f]{64}-[0-9a-f]{64}', source) or source == version
                    or prior != str(registry / source)):
                raise ValueError('invalid fixture source')
            if rebound is not None:
                state = rebound.observe(app, fd, active_version=source)
            wire = _operation(source, version, intent_sha256)
            available.rename(pending)
            with journal.open('xb') as stream:
                stream.write(wire)
                stream.flush()
                os.fsync(stream.fileno())
            _sync_dir(pending)
            _sync_dir(history)
            journal_id = _identity(journal)
            attempt = top / 'unconfirmed'
            attempt.mkdir()
            staged = attempt / 'next'
            staged.symlink_to(registry / version)
            observation = check(version)
            # The bare package rehearsal has no publisher. A received switch
            # must bind its fresh decision to the durable attempt before writing.
            def recheck(active):
                if isinstance(observation, dict) or intent_sha256 is not None or read_intent is not None:
                    if (not isinstance(observation, dict) or not intent_sha256 or not callable(read_intent)
                            or observation.get('intent_sha256') != intent_sha256
                            or _digest(observation.get('intent')) != intent_sha256):
                        raise ValueError('different Manager3 journal intent')
                    _check_intent(observation['intent'], read_intent)
                    intent = observation['intent']
                    if rebound is not None:
                        if intent != rebound._intent(source, version, intent['publisher_sha256'], read_intent):
                            raise ValueError('different Manager3 journal binding')
                        rebound.recheck(app, fd, state, active_version=active)
                    elif 'rebind_sha256' in intent:
                        raise ValueError('missing Manager3 journal binding')
                _same(journal, wire)
                if _identity(journal) != journal_id:
                    raise ValueError('changed Manager3 journal')
                _exclusive(monitor, app_fd, 'APP')

            recheck(source)
            if staged.readlink() != registry / version or _locked(registry, fd) != prior:
                raise ValueError('changed fixture target')
            staged.replace(registry / 'current')
            _sync_dir(registry)
            result = verify()
            if rebound is not None:
                state = rebound.observe(app, fd, active_version=version)
            yield observation, result
            recheck(version)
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


def _private_digest(path):
    identity = _identity(path)
    if not stat.S_ISREG(path.lstat().st_mode) or path.resolve(strict=True) != path:
        raise ValueError('invalid private Manager3 checkpoint')
    with open(path, 'rb', opener=lambda name, flags: os.open(
            name, flags | os.O_NOFOLLOW | os.O_NONBLOCK)) as stream:
        info = os.fstat(stream.fileno())
        if (info.st_mode != (stat.S_IFREG | 0o600) or info.st_uid != os.geteuid()
                or info.st_nlink != 1 or info.st_size != 64):
            raise ValueError('invalid private Manager3 checkpoint')
        raw = stream.read(65)
    if not re.fullmatch(rb'[0-9a-f]{64}', raw):
        raise ValueError('invalid private Manager3 checkpoint bytes')
    if _identity(path) != identity or identity != (info.st_dev, info.st_ino, info.st_ctime_ns):
        raise ValueError('changed private Manager3 checkpoint')
    return raw.decode('ascii'), identity


def _private_directory(path):
    info = path.lstat()
    if (info.st_mode != (stat.S_IFDIR | 0o700) or info.st_uid != os.geteuid()
            or path.resolve(strict=True) != path):
        raise ValueError('invalid private Manager3 checkpoint directory')
    return _identity(path)


def _checkpoint_seal(spent, publisher, checkout, digest, identity):
    return _digest(dict(schema='anytour.manager3-publisher-checkpoint.v1',
                        publisher_sha256=publisher, checkout_sha256=checkout,
                        checkpoint_sha256=digest, directory=_private_directory(spent), file=identity))


def _checkpoint_completion(custody, ack, identity):
    # The original APP installer must attest to this exact successful
    # save. Neither visible file proves its own fsync completed.
    return _digest(dict(schema='anytour.manager3-publisher-ack.v1',
                        ack_sha256=ack, directory=_private_directory(custody), file=identity))


def _read_checkpoint(app, registry, app_fd, fd, publisher, checkout, read_seal, record_digest=None):
    monitor = app.parent / 'monitor.jsonl'
    private = app.parent / 'publisher'
    spent = private / 'spent'
    custody = app.parent / 'publisher-receipts'
    record = spent / 'checkpoint'
    receipt = custody / 'ack'
    _exclusive(monitor, app_fd, 'APP')
    _locked(registry, fd)
    expected = read_seal() if callable(read_seal) else None
    _private_directory(private)
    _private_directory(spent)
    _private_directory(custody)
    if (not isinstance(expected, str) or os.listdir(private) != ['spent']
            or os.listdir(spent) != ['checkpoint'] or os.listdir(custody) != ['ack']):
        raise ValueError('missing private Manager3 checkpoint acknowledgement')
    digest, identity = _private_digest(record)
    ack, receipt_id = _private_digest(receipt)
    confirmed = _checkpoint_completion(custody, ack, receipt_id)
    if record_digest is not None:
        confirmed = _digest(dict(record_sha256=record_digest, completion_sha256=confirmed))
    if (ack != _checkpoint_seal(spent, publisher, checkout, digest, identity)
            or confirmed != expected or _identity(record) != identity):
        raise ValueError('changed private Manager3 checkpoint')
    _exclusive(monitor, app_fd, 'APP')
    _locked(registry, fd)
    return digest


def _verified_resume_intent(cached, read_owner, *, root, identity):
    """Only an independent, live owner can confirm a cached recovery decision.

    The caller supplies the trusted channel. The challenge only correlates a
    response to this read. It cannot authenticate the owner or grant a write.
    """
    # Keep the same root throughout this observation. A rename away
    # and back can preserve every child, including both locked files.
    # Filesystem identity is only an interruption check, never authority.
    if _private_directory(root) != identity:
        raise ValueError('changed Manager3 recovery root')
    challenge = secrets.token_hex(32)
    reply = read_owner(challenge)
    if _private_directory(root) != identity:
        raise ValueError('changed Manager3 recovery root')
    expected = dict(challenge=challenge, decision_sha256=_digest(cached), revoked=False)
    if (not isinstance(reply, dict) or reply.get('revoked') is not False or reply != expected
            or not isinstance(cached, dict) or set(cached) != {'nonce', 'installation', 'intent'}
            or not isinstance(cached['intent'], dict)
            or cached['intent'].get('operation') != 'resume_manager3_pair'
            or cached['intent'].get('revoked') is not False):
        raise ValueError('stale Manager3 publisher recovery decision')
    return cached['intent']


def _resume_checkpoint(app, registry, prepared, app_fd, fd, *, active_version, publisher_sha256,
                       read_intent, read_seal, record_digest, read_record):
    """Read-only fixture recovery. Requires fresh owner evidence and both existing locks."""
    checkout = prepared._checkout_intent(active_version, publisher_sha256, read_intent)

    def checkpoint():
        return _read_checkpoint(app, registry, app_fd, fd, publisher_sha256, _digest(checkout), read_seal, record_digest)

    return prepared.resume_after_checkout(
        app, fd, app_fd=app_fd, monitor=app.parent / 'monitor.jsonl', active_version=active_version,
        publisher_sha256=publisher_sha256, read_intent=read_intent, read_checkpoint=checkpoint,
        record_digest=record_digest, read_record=read_record)


@contextmanager
def _disposable_publisher():
    """One synthetic checkout attempt. No path, lease, checkout or UI writer of its own."""
    with _disposable_registry() as (app, registry, writer, switch, _):
        monitor = app.parent / 'monitor.jsonl'
        private = app.parent / 'publisher'
        available = private / 'available'
        spent = private / 'spent'
        record = spent / 'checkpoint'
        custody = app.parent / 'publisher-receipts'
        receipt = custody / 'ack'
        custody.mkdir(mode=0o700)
        private.mkdir(mode=0o700)
        available.mkdir(mode=0o700)
        _sync_dir(private)
        _sync_dir(app.parent)
        provisioned = _identity(private), _identity(available), _identity(custody)

        def write(path, digest):
            output = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            try:
                if os.write(output, digest.encode('ascii')) != 64:
                    raise OSError('short Manager3 checkpoint write')
                os.fsync(output)
                info = os.fstat(output)
            finally:
                os.close(output)
            _sync_dir(path.parent)
            return info.st_dev, info.st_ino, info.st_ctime_ns

        def save(prepared, app_fd, fd, *, active_version, publisher_sha256, read_intent):
            context = dict(monitor=monitor, app_fd=app_fd, active_version=active_version,
                           publisher_sha256=publisher_sha256, read_intent=read_intent)
            evidence, checked = prepared.capture_for_rebind(app, fd, **context)
            if (_private_directory(private) != provisioned[0] or os.listdir(private) != ['available']
                    or _private_directory(available) != provisioned[1] or os.listdir(available)
                    or _private_directory(custody) != provisioned[2] or os.listdir(custody)):
                raise FileExistsError('already attempted Manager3 checkpoint')
            # Consume the pre-provisioned slot durably before any record I/O.
            # No cleanup, retry or reconstruction after loss or uncertainty.
            available.rename(spent)
            _sync_dir(private)
            _check_intent(evidence['intent'], read_intent)
            _exclusive(monitor, app_fd, 'APP')
            _locked(registry, fd)
            digest = checked.private_checkpoint_sha256()
            identity = write(record, digest)
            _, fresh = prepared.capture_for_rebind(app, fd, **context)
            if (fresh.private_checkpoint_sha256() != digest or _private_digest(record) != (digest, identity)
                    or _private_directory(custody) != provisioned[2] or os.listdir(custody)):
                raise ValueError('changed private Manager3 checkpoint before acknowledgement')
            ack = _checkpoint_seal(spent, publisher_sha256, checked.checkout_sha256, digest, identity)
            _check_intent(evidence['intent'], read_intent)
            _exclusive(monitor, app_fd, 'APP')
            _locked(registry, fd)
            confirmed = _checkpoint_completion(custody, ack, write(receipt, ack))
            _, fresh = prepared.capture_for_rebind(app, fd, **context)
            stored = _read_checkpoint(app, registry, app_fd, fd, publisher_sha256, checked.checkout_sha256,
                                      lambda: confirmed)
            if stored != fresh.private_checkpoint_sha256():
                raise ValueError('changed private Manager3 checkpoint before checkout')
            return evidence, confirmed

        resume = partial(_resume_checkpoint, app, registry)
        yield app, registry, writer, switch, save, resume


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
        # Another writer during the PHP readback ends this observation.
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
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
