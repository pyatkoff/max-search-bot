"""Read-only checks around the APP publisher's existing checkout and locked migrations.

Prepare from two trusted local APP trees before locking. The *caller* must
own the normal monitor, catalogue and style locks and the Manager3 operation
lock throughout. No acquisition, checkout, receipt publication or UI switch.
The writer state precedes smoke and diagnostics. It is never installation
evidence for a rebind or permission to resume after a process interruption.
"""
from dataclasses import dataclass, field
from hashlib import sha256
import json
import os
import re
from pathlib import Path
import stat
from threading import Lock
from typing import Callable

import deploy_app_writer_state as writer
from manager3_build_source import ReceivedObservation, ReceivedSwitch, _checkout, _digest
from manager3_ui_pair import (CheckedPairCore, PreparedPairCore, _check_core_source, _check_intent,
                              _check_window, _operation, _pair_state)
import manager3_ui_package as ui
from manager3_ui_snapshot import _exclusive, _identity, _same


def _expected(repo, sha):
    # Reuse the APP issuer's complete Git/working-tree inventory outside
    # the lock. Exact canonical bytes also reject duplicate keys and bools.
    record = dict(schema='anytour.app-writer-state.v1', app_sha=sha, pending=0,
                  checksum_mismatch=0, dependencies_sha256=writer.inventory(repo, sha))
    return (json.dumps(record, sort_keys=True, separators=(',', ':')) + '\n').encode('ascii')


_DEPLOY_GUARDS = ('.github/workflows/deploy.yml', 'tools/deploy_locked_migrations.sh',
                  'tools/deploy_hotel_catalogue_guard.sh')
_PUBLISHER_FILES = (
    *_DEPLOY_GUARDS,
    'tools/manager3_app_core.py', 'tools/manager3_app_switch.py', 'tools/manager3_app_admission.js',
    'tools/manager3_app_publish.js', 'tools/manager3_app_delivery.py', 'tools/manager3_app_close.js',
    'tools/release_slot_close.js', 'tools/manager3_app_history.js', 'tools/release_priority.js',
    'tools/deployment_release.js', '.github/workflows/modeled-conversion-value-export.yml',
    'tools/manager3_app_transport.sh', '.github/workflows/manager3-ui-route.yml',
    'tools/deploy_app_writer_state.py', 'tools/deploy_monitor_lock.sh', 'tools/run_deploy_sync.py',
    'tools/manager3_restore_history.js', 'tools/manager3_restore_history.py', 'tools/manager3_ui_preflight.py',
)


def _check_publisher_source(candidate_repo, installed, candidate):
    if ui.git(candidate_repo, 'diff', '--no-ext-diff', '--no-textconv', '--no-renames',
              '--ignore-submodules=none', '--name-only', '-z', installed, candidate, '--', *_PUBLISHER_FILES):
        raise ValueError('review changed APP publisher contracts')


def prepare(pair, installed_repo, candidate_repo, candidate):
    """candidate_repo must include the installed ancestor and the candidate's checked-out files."""
    core = pair.prepare_next_core(candidate_repo, candidate)
    installed = pair.current.expected.installed
    _check_publisher_source(candidate_repo, installed, candidate)
    return _Plan(core, _expected(installed_repo, installed), _expected(candidate_repo, candidate))


@dataclass(frozen=True)
class _Locks:
    app: Path
    app_fd: int
    hotel_fd: int
    style_fd: int
    fd: int

    @property
    def monitor(self):
        return self.app.parent.parent / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'

    @property
    def private(self):
        return self.app.parent / 'max-search-bot-private-logs'

    def check(self):
        _exclusive(self.monitor, self.app_fd, 'APP')
        identities = []
        for name, fd in (('hotel-catalogue-releases', self.hotel_fd),
                         ('manager2-style-releases', self.style_fd),
                         ('manager3-ui-releases', self.fd)):
            directory = self.private / name
            lock = directory / 'operation.lock'
            _exclusive(lock, fd, name)
            if 'pending.json' in os.listdir(directory):
                raise ValueError('pending APP component')
            identities.append(_identity(lock))
        return tuple(identities)

    def receipt(self, expected):
        path = self.private / 'app-writer-state.json'
        identity = _identity(path)
        info = path.lstat()
        if info.st_mode != (stat.S_IFREG | 0o600) or info.st_uid != os.geteuid():
            raise ValueError('invalid private APP writer receipt')
        _same(path, expected)
        if _identity(path) != identity:
            raise ValueError('changed APP writer receipt')
        return identity


@dataclass(frozen=True)
class _Plan:
    core: PreparedPairCore
    installed: bytes
    candidate: bytes

    def before_checkout(self, app, *, app_fd, hotel_fd, style_fd, fd, active_version,
                        publisher_sha256, read_intent):
        """Check immediately before deploy_invalidate_writer_state. Keep the window in memory."""
        locks = _Locks(app, app_fd, hotel_fd, style_fd, fd)
        identities = locks.check()
        prior = locks.receipt(self.installed)
        # Read the decision before the pair checks. The final decision inside
        # capture_for_rebind is followed by another UI and journal read.
        _check_intent(self.core._checkout_intent(active_version, publisher_sha256, read_intent), read_intent)
        evidence, checked = self.core.capture_for_rebind(
            app, fd, monitor=locks.monitor, app_fd=app_fd, active_version=active_version,
            publisher_sha256=publisher_sha256, read_intent=read_intent)
        if locks.receipt(self.installed) != prior or locks.check() != identities:
            raise ValueError('changed APP publisher window')
        return evidence, _Window(checked, locks, identities, self.candidate, publisher_sha256, read_intent)


@dataclass(frozen=True)
class _Window:
    checked: CheckedPairCore
    locks: _Locks
    identities: tuple
    expected: bytes
    publisher: str
    read_intent: Callable[[], dict]

    def after_migrations(self):
        """Observe only, after deploy_locked_migrations and before the publisher releases its locks."""
        core, active = self.checked.prepared, self.checked.active_version
        intent = core._checkout_intent(active, self.publisher, self.read_intent)
        if _digest(intent) != self.checked.checkout_sha256:
            raise ValueError('different APP checkout')
        locks = self.locks
        # The new installation record cannot exist yet. Reuse the normal
        # journal and lock checks with a local observer, never a fake record.
        # Bracket all decisions, including the last, with the original
        # receipt identity. _check_window rereads files after each callback.
        if locks.check() != self.identities:
            raise ValueError('changed APP publisher locks')
        initial = locks.receipt(self.expected)
        _check_intent(intent, self.read_intent)
        continuity = _check_window(self, locks.app, locks.fd, locks.monitor, locks.app_fd,
                                   active, intent, self.read_intent)
        if continuity != self.checked.continuity:
            raise ValueError('changed Manager3 pair across APP migration')
        if locks.receipt(self.expected) != initial or locks.check() != self.identities:
            raise ValueError('changed APP publisher locks')
        return dict(phase='after_migrations_observation_only', candidate=core.candidate,
                    intent_sha256=self.checked.checkout_sha256, writer_sha256=sha256(self.expected).hexdigest(),
                    manager3_admitted=False, perform_actions=False)

    def observe(self, app, fd, *, active_version):
        core = self.checked.prepared
        active, retained = core.pair.current.expected, core.pair.successor.expected
        if active_version != active.receipt[2]:
            active, retained = retained, active
        if active_version != active.receipt[2] or self.locks.check() != self.identities:
            raise ValueError('unexpected APP publisher window')
        _checkout(app, core.candidate)
        receipt = self.locks.receipt(self.expected)
        files = _pair_state(app, fd, self.locks.private / 'manager3-ui-releases', active, retained)
        _checkout(app, core.candidate)
        if self.locks.receipt(self.expected) != receipt:
            raise ValueError('unstable APP writer receipt')
        return receipt, files

    def recheck(self, app, fd, observed, *, active_version):
        if self.observe(app, fd, active_version=active_version) != observed:
            raise ValueError('changed APP migration observation')


def prepare_first_switch(received, installed_repo):
    """Prepare outside the APP window, from a receiver-verified v3 transfer."""
    if not isinstance(received, ReceivedSwitch):
        raise ValueError('missing received Manager3 switch')
    snapshot = received.expected
    if (not snapshot.receipt or snapshot.receipt[0] != snapshot.installed
            or 'reader.js' not in dict(snapshot.files)):
        raise ValueError('expected first Manager3 interface on this CORE')
    return _FirstPlan(received, _expected(installed_repo, snapshot.installed))


@dataclass(frozen=True)
class _FirstPlan:
    received: ReceivedSwitch
    writer_state: bytes

    def observe_core_source(self, repo, candidate):
        """Offline comparison only, before locks. Never admit a checkout or change the return base."""
        installed, source, version = self.received.expected.receipt
        _check_core_source(repo, candidate, self.received)
        _check_publisher_source(repo, installed, candidate)
        # An empty diff cannot establish that the APP guards existed in the
        # reviewed base. Compare with the trusted publisher outside the candidate.
        installed_guards = ui.read_blobs(repo, installed, _DEPLOY_GUARDS, mode_only=_PUBLISHER_FILES)
        if any(data != (ui.ROOT / name).read_bytes() for name, data in installed_guards.items()):
            raise ValueError('unreviewed APP guards')
        return dict(phase='first_core_source_observation_only', installed=installed, candidate=candidate,
                    source=source, version=version, merge=self.received.merge,
                    review_sha256=self.received.review_digest, record_sha256=self.received.record_digest,
                    manager3_admitted=False, perform_actions=False)

    def intent(self, *, active, target, publisher_sha256):
        """Expected facts only. Never use as a substitute for the publisher's decision."""
        base, source, version = self.received.expected.receipt
        if ((active, target) not in (('bundled', version), (version, 'bundled'))
                or not isinstance(publisher_sha256, str) or not re.fullmatch('[a-f0-9]{64}', publisher_sha256)):
            raise ValueError('invalid first Manager3 direction or publisher')
        return dict(operation='first_manager3_interface', active=active, target=target,
                    installed=base, source=source, merge=self.received.merge,
                    publisher_sha256=publisher_sha256, review_sha256=self.received.review_digest,
                    record_sha256=self.received.record_digest, revoked=False)

    def capture(self, app, *, app_fd, hotel_fd, style_fd, fd, active, target, publisher_sha256, read_intent):
        """Bind the unspent slot before the sole publisher reserves it. No acquisition or write."""
        locks = _Locks(app, app_fd, hotel_fd, style_fd, fd)
        intent = self.intent(active=active, target=target, publisher_sha256=publisher_sha256)
        if not callable(read_intent):
            raise ValueError('missing Manager3 publisher')
        _check_intent(intent, read_intent)
        held = locks.check()
        state = locks.receipt(self.writer_state)
        history = locks.private / 'manager3-ui-operations'
        slot = history / 'available'
        if history.resolve(strict=True) != history:
            raise ValueError('invalid Manager3 history')
        entries = os.listdir(history)
        if ('pending' in entries or 'confirmed-' + target in entries or 'available' not in entries
                or slot.resolve(strict=True) != slot or os.listdir(slot)):
            raise ValueError('unavailable Manager3 attempt')
        journal = _identity(history), _identity(slot)
        observed = self.received.first_switch(app, fd)
        if observed.state != ('bundled' if active == 'bundled' else 'v3'):
            raise ValueError('different active Manager3 interface')
        window = _FirstWindow(self, locks, held, state, observed, journal, active, target,
                              publisher_sha256, read_intent)
        window._recheck(observed)
        if journal != (_identity(history), _identity(slot)):
            raise ValueError('changed Manager3 attempt')
        return window


@dataclass(frozen=True)
class _FirstWindow:
    plan: _FirstPlan
    locks: _Locks
    held: tuple
    state: tuple
    observed: ReceivedObservation
    journal: tuple
    active: str
    target: str
    publisher: str
    read_intent: Callable[[], dict]
    # Even an error from the very first rename consumes this captured window.
    _attempt: object = field(default_factory=Lock, init=False, repr=False, compare=False)

    def _recheck(self, observed):
        locks = self.locks
        intent = self.plan.intent(active=self.active, target=self.target, publisher_sha256=self.publisher)
        # Re-read both independent authorities. The last callback must not
        # mask replacement of a staged asset, pointer, APP receipt or lock.
        for _ in range(2):
            _check_intent(intent, self.read_intent)
            self.plan.received.recheck_first_switch(locks.app, locks.fd, observed)
        _check_intent(intent, self.read_intent)
        self.plan.received.expected.recheck_first_switch(locks.app, locks.fd, observed.files)
        _checkout(locks.app, intent['installed'])
        if locks.check() != self.held or locks.receipt(self.plan.writer_state) != self.state:
            raise ValueError('changed APP window for Manager3')
        return intent

    def _reservation(self):
        history = self.locks.private / 'manager3-ui-operations'
        slot = history / 'pending'
        names = os.listdir(history)
        if (_identity(history)[:2] != self.journal[0][:2] or _identity(slot)[:2] != self.journal[1][:2]
                or 'available' in names or 'confirmed-' + self.target in names
                or os.listdir(slot) != ['operation.json']):
            raise ValueError('foreign Manager3 reservation')
        return _identity(history), _identity(slot), _identity(slot / 'operation.json')

    def _verify_attempt(self, observed, reservation):
        digest = _digest(self._recheck(observed))
        record = self.locks.private / 'manager3-ui-operations/pending/operation.json'
        _same(record, _operation(self.active, self.target, digest))
        if self._reservation() != reservation:
            raise ValueError('changed Manager3 reservation')
        return digest

    def check_reserved(self):
        """Observe only this in-process reservation. Never adopt a pre-existing pending attempt."""
        reservation = self._reservation()
        digest = self._verify_attempt(self.observed, reservation)
        return _ReservedFirst(self, reservation, digest)


@dataclass(frozen=True)
class _ReservedFirst:
    window: _FirstWindow
    reservation: tuple
    intent_sha256: str

    def observe_result(self):
        """After a single publisher action, before unlock. Never write, retry or confirm."""
        window = self.window
        locks = window.locks
        after = window.plan.received.first_switch(locks.app, locks.fd)
        if after.state != ('bundled' if window.target == 'bundled' else 'v3'):
            raise ValueError('unexpected Manager3 target')
        if after.files.retained_identity() != window.observed.files.retained_identity():
            raise ValueError('changed retained Manager3 files')
        if window._verify_attempt(after, self.reservation) != self.intent_sha256:
            raise ValueError('changed Manager3 publisher intent')
        return dict(phase='first_switch_observation_only', active=window.active, target=window.target,
                    installed=window.plan.received.expected.installed,
                    writer_sha256=sha256(window.plan.writer_state).hexdigest(),
                    intent_sha256=self.intent_sha256, manager3_admitted=False, perform_actions=False)
