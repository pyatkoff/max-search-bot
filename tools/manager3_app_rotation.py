"""One checked publish, restore or retire in the installed APP publisher's lock window.

The existing history is append-only. A pending attempt is never resumed here.
Only PHP's isolated readback temporarily releases the innermost lock.
"""
from dataclasses import dataclass
import fcntl
import json
from hashlib import sha256
import os

from manager3_app_core import _Locks, _FirstPlan
from manager3_app_switch import Unknown, _outer
from manager3_build_source import _digest
from manager3_ui_journal import next_operation, observe
from manager3_ui_pair import _hashes, _sync_dir
import manager3_ui_package as ui
import manager3_ui_preflight as page
from manager3_ui_snapshot import _identity, _same


def _require(ok):
    if not ok:
        raise ValueError('unconfirmed Manager3 rotation')


def _intent(plan, publisher):
    received = plan.received
    base, source, version = received.expected.receipt
    owner = {key: publisher[key] for key in ('slot', 'pr', 'base', 'source', 'version', 'previous')}
    previous, action = publisher['previous'], publisher['action']
    _require(action in ('publish', 'restore', 'retire') and (base, source, version) ==
             (owner['base'], owner['source'], owner['version']) and base == received.expected.installed)
    if action == 'retire':
        active, target = previous, 'bundled'
    else:
        active, target = (previous, version) if action == 'publish' else (version, previous)
    operation = 'manager3_server_rotation' if publisher.get('server') is True else 'manager3_interface_rotation'
    return dict(operation=operation, action=action, run_id=publisher['run_id'],
                active=active, target=target, installed=base, source=source, merge=received.merge,
                publisher_sha256=_digest(owner), review_sha256=received.review_digest,
                record_sha256=received.record_digest, revoked=False)


@dataclass(frozen=True)
class _Window:
    locks: _Locks
    plan: _FirstPlan
    held: tuple
    monitor: tuple
    writer: tuple
    core: tuple
    server: bool = False
    companion: object = None

    def snapshot(self, **phase):
        # The twelve CORE inputs and read API files came from Git before
        # locking. Compare bytes here, without launching a process.
        received = self.plan.received
        app = self.locks.app
        received._current(app)
        if self.server or 'manager3-server' in os.listdir(self.locks.private):
            peer = observe(app, self.locks.fd, installed=received.expected.installed, server=not self.server)
            _require(peer == self.companion)
        else:
            _require(self.companion is None)
        state = observe(app, self.locks.fd, installed=received.expected.installed, server=self.server, **phase)
        for path, data in received.expected.core:
            _same(app / path, data)
        received._current(app)
        _require(self.core == tuple(_identity(app / path) for path, _ in received.expected.core)
                 and self.locks.check() == self.held and _identity(self.locks.monitor) == self.monitor
                 and self.locks.receipt(self.plan.writer_state) == self.writer)
        return state


def _preserved(before, after):
    # Existing confirmation and release files cannot be replaced even
    # with identical bytes. Only the pointer and slot may move.
    prefix = 'manager3-server/' if 'manager3-server' in before.identities else 'manager3-ui-'
    root, history = prefix + 'releases', prefix + 'operations'
    for path, identity in before.identities.items():
        if path in (root, history):
            _require(after.identities[path][:2] == identity[:2])
        elif path == root + '/current' and before.active != after.active:
            continue
        elif path.startswith((history + '/available', history + '/pending')) and path not in after.identities:
            continue
        else:
            _require(after.identities.get(path) == identity)


def _reserve(history, wire, slot):
    pending = history / 'pending'
    (history / 'available').rename(pending)
    _sync_dir(history)
    _require(_identity(pending)[:2] == slot[:2] and pending.resolve(strict=True) == pending
             and not os.listdir(pending))
    with open(pending / 'operation.json', 'xb',
              opener=lambda name, flags: os.open(name, flags, 0o600)) as stream:
        stream.write(wire)
        stream.flush()
        opened = os.fstat(stream.fileno())
        os.fsync(stream.fileno())
    _sync_dir(pending)
    _sync_dir(history)
    return opened.st_dev, opened.st_ino, opened.st_ctime_ns


def _verify_page(window, root, active, target, served, retained):
    locks = window.locks
    files = {}
    if target != 'bundled':
        for name in ui.INTERFACE:
            with (root / target / name).open('rb') as stream:
                files[name] = stream.read(ui.MAX_BYTES + 1)
        _require(_hashes(files) == served)
    fcntl.flock(locks.fd, fcntl.LOCK_UN)
    try:
        _outer(window, window.monitor)
        loaded = page._observe(locks.app, files, target if files else None)
        _require(_hashes(loaded) == served)
        for name in ui.INTERFACE:
            url = f'{page.ENDPOINT}?asset={name}&release={active}'
            if active == 'bundled':
                url += '&sha=' + retained[name]
            _require(sha256(page._php(locks.app, url)).hexdigest() == retained[name])
    finally:
        _outer(window, window.monitor)
        fcntl.flock(locks.fd, fcntl.LOCK_EX | fcntl.LOCK_NB)


def rotate(plan, locks, pin, publisher, staged, live):
    """Called once after the challenge, while the publisher holds all four locks."""
    core = tuple(_identity(locks.app / path) for path, _ in plan.received.expected.core)
    server = publisher.get('server') is True
    container = locks.private / 'manager3-server'
    exists = container.name in os.listdir(locks.private)
    peer = None
    if server or exists:
        peer = observe(locks.app, locks.fd, installed=publisher['base'], server=not server)
        _require(publisher['run_id'] not in peer.runs and 'grant_at' in publisher['slot'])
        if peer.slot:
            _require(publisher['slot']['grant_at'] > peer.slot.get('grant_at', peer.slot['updated_at']))
    window = _Window(locks, plan, locks.check(), _identity(locks.monitor), locks.receipt(plan.writer_state),
                     core, server, peer)
    if server:
        root, history = container / 'releases', container / 'operations'
        if not exists:
            # Bootstrap an empty pair together under the same four locks, before reservation.
            _require(peer.sequence and publisher['action'] == 'publish' and publisher['previous'] == 'bundled')
            new = staged.parent / 'empty-server'
            new.mkdir(mode=0o700)
            for path in (new / 'releases', new / 'operations', new / 'operations/available'):
                path.mkdir(mode=0o700)
            for path in (new / 'operations/available', new / 'operations', new / 'releases', new):
                _sync_dir(path)
            plan.received._current(locks.app)
            for path, data in plan.received.expected.core:
                _same(locks.app / path, data)
            _require(locks.check() == window.held and live() is True)
            new.rename(container)
            _sync_dir(locks.private)
            _sync_dir(new.parent)
    else:
        root = locks.private / 'manager3-ui-releases'
        history = locks.private / 'manager3-ui-operations'
    available, pending = history / 'available', history / 'pending'
    current, version = root / 'current', pin['version']
    intent = _intent(plan, publisher)
    active, target = intent['active'], intent['target']
    before = window.snapshot()
    read = json.loads(dict(plan.received.expected.files)['manifest.json']).get('read')
    prior = before.profiles.get(active)
    # A change of server profile may never replace a single client byte.
    # Returning to the default profile requires the exact stack restore.
    if intent['action'] == 'publish' and prior != read:
        _require(prior is None and read is not None and
                 pin['assets'] == (pin['bundled'] if active == 'bundled' else before.assets[active]))
    if intent['action'] == 'retire':
        _require(prior == read)
        # The PR on the installed APP proves the exact current UI again.
        # Its version is recorded but never assigned to the pointer. Reject
        # drift before reserving, while the old page is still available.
        _require(before.active == active and before.assets.get(active) == pin['assets'])
    wire = next_operation(before, intent, publisher)
    slot = _identity(available)
    confirmed = history / f'confirmed-rotation-{before.sequence+1:08d}'
    for name, data in plan.received.expected.files:
        _same(staged / name, data)
    replacement = staged.parent / 'next'
    if 'bundled' not in (active, target):
        replacement.symlink_to(root / target)
    _require(before == window.snapshot() and active == before.active and live() is True)

    try:
        # Reserve before adding any new directory to the immutable registry.
        operation = _reserve(history, wire, slot)
        if version not in before.assets:
            _require(publisher['action'] in ('publish', 'retire') and version not in os.listdir(root))
            staged.rename(root / version)
            _sync_dir(root)
            _sync_dir(staged.parent)
        ready = window.snapshot(pending=wire)
        _preserved(before, ready)
        _require(ready.assets[version] == pin['assets'] and ready.active == active
                 and _identity(pending)[:2] == slot[:2] and _identity(pending / 'operation.json') == operation)
        retained = pin['bundled'] if active == 'bundled' else ready.assets[active]
        served = pin['bundled'] if target == 'bundled' else ready.assets[target]
        _require(live() is True)
        if target == 'bundled':
            current.unlink()
        elif active == 'bundled':
            current.symlink_to(root / target)
        else:
            _require(replacement.readlink() == root / target)
            replacement.replace(current)
            _sync_dir(replacement.parent)
        _sync_dir(root)
        switched = window.snapshot(pending=wire, switched=True)
        _preserved(ready, switched)
        _require(switched.active == target and _identity(pending / 'operation.json') == operation)
        # Server snapshots verify every byte under the lock. Only the web worker
        # may run the approved PHP, never the privileged deployment process.
        if not server:
            _verify_page(window, root, active, target, served, retained)
        _require(switched == window.snapshot(pending=wire, switched=True) and live() is True)

        pending.rename(confirmed)
        _sync_dir(history)
        recorded = window.snapshot(confirmed=wire)
        _preserved(switched, recorded)
        _require(recorded.sequence == before.sequence + 1 and recorded.active == target
                 and _identity(confirmed)[:2] == slot[:2] and _identity(confirmed / 'operation.json') == operation)
        available.mkdir(mode=0o700)
        _sync_dir(history)
        final = window.snapshot()
        _preserved(recorded, final)
        _require(final.active == target and final.tip == recorded.tip)
        profile = {}
        if read is not None:
            previous = final.profiles.get(publisher['previous'])
            profile['previous_profile'] = 'conditional' if previous is None else previous['transcript']
        return dict(phase='rotation_confirmed', active=active, target=target, previous=publisher['previous'],
                    installed=intent['installed'], writer_sha256=sha256(plan.writer_state).hexdigest(),
                    intent_sha256=_digest(intent), manager3_admitted=False, perform_actions=False,
                    served=served, retained=retained, **profile)
    except BaseException as exc:
        raise Unknown('Manager3 rotation requires reconciliation') from exc
