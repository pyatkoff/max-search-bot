"""One bundled ↔ v3 transition by the existing locked APP publisher.

There is no resume/repair path. Any interruption after the first mutation
requires independent reconciliation, including a lost final acknowledgement.
The publisher must retain its lease and all four lock descriptions until the
page check and confirmation are complete.
"""
from dataclasses import dataclass, field
import fcntl
import json
import os
import re
import stat
from threading import Lock

from manager3_app_core import _FirstWindow, _ReservedFirst
from manager3_build_source import _digest
from manager3_ui_pair import _operation, _sync_dir
from manager3_ui_snapshot import FirstSwitch, _exclusive, _identity, _same


class Unknown(RuntimeError):
    """Stop the publisher with the attempt held. Never repeat or automatically reverse it."""


def _outer(window, monitor):
    locks = window.locks
    _exclusive(locks.monitor, locks.app_fd, 'APP')
    if _identity(locks.monitor) != monitor:
        raise ValueError('changed APP monitor')
    for name, fd, expected in (
            ('hotel-catalogue-releases', locks.hotel_fd, window.held[0]),
            ('manager2-style-releases', locks.style_fd, window.held[1])):
        root = locks.private / name
        path = root / 'operation.lock'
        _exclusive(path, fd, name)
        if _identity(path) != expected or 'pending.json' in os.listdir(root):
            raise ValueError('changed outer APP lock')


def _prior(window, slot):
    # This publisher performs exactly one first switch and its return. No
    # unrelated confirmation or orphaned live pointer can start a new pair.
    history = window.locks.private / 'manager3-ui-operations'
    entries = {slot}
    if window.target == 'bundled':
        entries.add('confirmed-' + window.active)
    if history.resolve(strict=True) != history or set(os.listdir(history)) != entries:
        raise ValueError('unexpected Manager3 operation history')
    if window.target != 'bundled':
        return ()
    prior = history / ('confirmed-' + window.active)
    path = prior / 'operation.json'
    if (prior.resolve(strict=True) != prior or os.listdir(prior) != ['operation.json']
            or path.resolve(strict=True) != path):
        raise ValueError('invalid Manager3 activation record')
    identity = _identity(prior), _identity(path)
    info = path.lstat()
    if info.st_mode != (stat.S_IFREG | 0o600) or info.st_nlink != 1 or info.st_size > 1024:
        raise ValueError('invalid Manager3 activation file')
    with path.open('rb') as stream:
        raw = stream.read(1025)
    record = json.loads(raw)
    digest = record.get('intent_sha256') if isinstance(record, dict) else None
    if (not isinstance(digest, str) or not re.fullmatch('[a-f0-9]{64}', digest)
            or raw != _operation('bundled', window.active, digest)
            or identity != (_identity(prior), _identity(path))):
        raise ValueError('different Manager3 activation record')
    return identity


def _reserve(window, history, monitor):
    intent = window._recheck(window.observed)
    record = _operation(window.active, window.target, _digest(intent))
    _outer(window, monitor)
    available, pending = history / 'available', history / 'pending'
    prior = _prior(window, 'available')
    if (available.resolve(strict=True) != available or os.listdir(available)
            or (_identity(history), _identity(available)) != window.journal):
        raise ValueError('changed Manager3 available slot')
    if not window._attempt.acquire(blocking=False):
        raise Unknown('already attempted Manager3 switch')
    try:
        available.rename(pending)
        _sync_dir(history)
        if (_identity(pending)[:2] != window.journal[1][:2] or pending.resolve(strict=True) != pending
                or os.listdir(pending)):
            raise ValueError('changed Manager3 pending directory')
        with open(pending / 'operation.json', 'xb',
                  opener=lambda name, flags: os.open(name, flags, 0o600)) as stream:
            stream.write(record)
            stream.flush()
            opened = os.fstat(stream.fileno())
            os.fsync(stream.fileno())
        reservation = window._reservation()
        if reservation[2] != (opened.st_dev, opened.st_ino, opened.st_ctime_ns):
            raise ValueError('changed Manager3 journal during sync')
        _sync_dir(pending)
        _sync_dir(history)
        return reservation, prior
    except BaseException as exc:
        raise Unknown('Manager3 reservation requires reconciliation') from exc


def execute(window, *, before_write=None):
    """Use a live capture only. Optional publisher refresh must return literal True."""
    if not isinstance(window, _FirstWindow):
        raise ValueError('expected captured Manager3 APP window')
    if before_write is not None and not callable(before_write):
        raise ValueError('expected Manager3 publisher refresh callback')
    if window._attempt.locked():
        raise Unknown('already attempted Manager3 switch')
    version = window.plan.received.expected.receipt[2]
    if not re.fullmatch(r'[a-f0-9]{64}-[a-f0-9]{64}', version):
        raise ValueError('invalid Manager3 interface version')
    locks = window.locks
    monitor = _identity(locks.monitor)
    history = locks.private / 'manager3-ui-operations'
    registry = locks.private / 'manager3-ui-releases'
    current = registry / 'current'
    reservation, prior = _reserve(window, history, monitor)
    try:
        if before_write is not None and before_write() is not True:
            raise ValueError('Manager3 publisher refresh refused')
        reserved = window.check_reserved()
        if reserved.reservation != reservation or _prior(window, 'pending') != prior:
            raise ValueError('different Manager3 reservation')
        _outer(window, monitor)
        # The only forward source is bundled (absent current). symlink
        # installs atomically and cannot overwrite an unexpected entry.
        # The reverse unlinks just that verified link, retaining all assets.
        if window.target == 'bundled':
            current.unlink()
        else:
            current.symlink_to(registry / version)
        files = window.plan.received.expected.first_switch(locks.app, locks.fd)
        _sync_dir(registry)
        observed = _verify(reserved, files, monitor, prior)
        return _Result(reserved, files, monitor, prior, tuple(observed.items()))
    except BaseException as exc:
        raise Unknown('Manager3 switch requires reconciliation') from exc


def _verify(reserved, files, monitor, prior):
    window = reserved.window
    locks = window.locks
    observed = reserved.observe_result()
    if _prior(window, 'pending') != prior:
        raise ValueError('changed Manager3 activation proof')
    window.plan.received.expected.recheck_first_switch(locks.app, locks.fd, files)
    _outer(window, monitor)
    return observed


@dataclass(frozen=True)
class _Result:
    _reserved: _ReservedFirst
    _files: FirstSwitch
    _monitor: tuple
    _prior: tuple
    _observed: tuple
    _consumed: object = field(default_factory=Lock, init=False, repr=False, compare=False)

    @property
    def observation(self):
        """A copy of the pre-page evidence, never authority to acknowledge a page."""
        return dict(self._observed)

    def confirm(self, check_page):
        """Run the publisher's no-argument page check once. Only literal True accepts."""
        if not self._consumed.acquire(blocking=False):
            raise Unknown('already attempted Manager3 confirmation')
        window = self._reserved.window
        locks = window.locks
        try:
            _verify(self._reserved, self._files, self._monitor, self._prior)
            fcntl.flock(locks.fd, fcntl.LOCK_UN)
            try:
                _outer(window, self._monitor)
                accepted = check_page()
            finally:
                _outer(window, self._monitor)
                fcntl.flock(locks.fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if accepted is not True:
                raise ValueError('Manager3 page not verified')
            observed = _verify(self._reserved, self._files, self._monitor, self._prior)
            history = locks.private / 'manager3-ui-operations'
            confirmed = history / ('confirmed-' + window.target)
            (history / 'pending').rename(confirmed)
            _sync_dir(history)
            # Do not reopen the slot until the exact confirmation is durable.
            operation = confirmed / 'operation.json'
            _same(operation, _operation(window.active, window.target, self._reserved.intent_sha256))
            original, slot, record = self._reserved.reservation
            if (_identity(history)[:2] != original[:2] or _identity(confirmed)[:2] != slot[:2]
                    or _identity(operation) != record or os.listdir(confirmed) != ['operation.json']
                    or _prior(window, confirmed.name) != self._prior):
                raise ValueError('changed Manager3 confirmation')
            (history / 'available').mkdir(mode=0o700)
            _sync_dir(history)
            return dict(observed, phase='first_switch_confirmed')
        except BaseException as exc:
            raise Unknown('Manager3 confirmation requires reconciliation') from exc
