"""One initial Manager3 pointer change for the existing locked publisher.

No CLI. Caller owns the trusted operation, live admission, recovery decision and
outer journal. Local confirmation does not close #1122 or prove public delivery.
"""
from hashlib import sha256
import json
import os

from manager3_deploy_prewrite import held
import manager3_ui_package as ui
from manager3_ui_snapshot import _same, _identity


class Replay(ValueError):
    """The operation may have run. Only read-only inspection is safe."""


def _intent(observer, action):
    base, source, version = observer.expected.receipt
    op = sha256((observer.merge + '/' + action).encode()).hexdigest()
    return dict(action=action, operation=op, repository_sha=observer.merge,
                package=dict(base=base, source=source, version=version))


def _wire(intent):
    return json.dumps(intent, sort_keys=True).encode()


def _sync(directory):
    fd = os.open(directory, os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def _save(path, wire):
    fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    with os.fdopen(fd, 'wb') as stream:
        stream.write(wire)
        stream.flush()
        os.fsync(fd)
    _sync(path.parent)


def _state(observer, monitor):
    app = observer.app
    private = app.parent / 'max-search-bot-private-logs'
    root = private / 'manager3-ui-releases'
    base, source, version = observer.expected.receipt
    held(monitor, 9, 'WRITE')
    held(private / 'hotel-catalogue-releases/operation.lock', 8, 'WRITE')
    held(private / 'manager2-style-releases/operation.lock', 7, 'WRITE')
    held(root / 'operation.lock', 6, 'WRITE')
    observed = observer.expected.first_switch(app, 6)
    names = {'operation.lock', 'receipt.json', version}
    if observed.state == 'v3':
        names.add('current')
    if (set(os.listdir(root)) != names or set(os.listdir(root / version)) != dict(observer.expected.files).keys()
            or ui.git(app, 'rev-parse', 'HEAD').decode().strip() != base):
        raise ValueError('changed Manager3 switch inputs')
    _same(root / 'receipt.json', _wire(dict(base=base, source=source, version=version)))
    return observed


def inspect_attempt(observer, monitor):
    """Observe the actual pointer without completing, repeating or undoing anything."""
    private = observer.app.parent / 'max-search-bot-private-logs'
    intent = _intent(observer, observer.action)
    if intent['operation'] != observer.operation:
        raise ValueError('different Manager3 operation')
    _same(private / (observer.operation + '.attempt'), _wire(intent))
    return _state(observer, monitor).state


def perform(observer, monitor, confirm):
    """Synchronous final admission under the existing publisher locks.

    confirm must revalidate the exact operation, revocation, PRICE, CORE writer
    and publisher. Never supply a cached observation or a default approval.
    """
    private = observer.app.parent / 'max-search-bot-private-logs'
    root = private / 'manager3-ui-releases'
    before = _state(observer, monitor)
    action = observer.action
    if action not in ('activate', 'restore'):
        raise ValueError('unknown Manager3 operation')
    intent = _intent(observer, action)
    wire = _wire(intent)
    op = intent['operation']
    if op != observer.operation:
        raise ValueError('different Manager3 operation')
    attempt = private / (op + '.attempt')
    confirmed = private / (op + '.confirmed')
    if os.path.lexists(attempt) or os.path.lexists(confirmed):
        raise Replay('existing Manager3 attempt')
    activating = action == 'activate'
    if before.state != ('bundled' if activating else 'v3'):
        raise ValueError('unexpected Manager3 starting state')
    if not activating:
        prior = _intent(observer, 'activate')
        previous = private / (prior['operation'] + '.attempt')
        _same(previous, _wire(prior))
        original = _identity(previous)

    _save(attempt, wire)
    journal = _identity(attempt)
    if confirm(json.loads(wire)) is not True:
        raise ValueError('Manager3 operation not admitted')
    _same(attempt, wire)
    if (_state(observer, monitor) != before or os.path.lexists(confirmed)
            or _identity(attempt) != journal):
        raise ValueError('changed Manager3 operation')
    pointer = root / 'current'
    if activating:
        pointer.symlink_to(root / intent['package']['version'])
    else:
        _same(previous, _wire(prior))
        if _identity(previous) != original:
            raise ValueError('changed Manager3 activation journal')
        pointer.unlink()
    _sync(root)
    _same(attempt, wire)
    observer.observe_locked()
    _save(confirmed, _wire(dict(intent=intent, snapshot=observer.snapshot_digest())))
    return 'v3' if activating else 'bundled'


def check_confirmation(observer, fd=6):
    """Rejoin the original local observation before and after the asset reads."""
    intent = _intent(observer, observer.action)
    if intent['operation'] != observer.operation:
        raise ValueError('different Manager3 operation')
    private = observer.app.parent / 'max-search-bot-private-logs'
    result = observer.observe_locked(fd)
    _same(private / (observer.operation + '.attempt'), _wire(intent))
    _same(private / (observer.operation + '.confirmed'),
          _wire(dict(intent=intent, snapshot=observer.snapshot_digest())))
    return result
