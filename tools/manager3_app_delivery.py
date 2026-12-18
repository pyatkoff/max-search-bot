"""One authenticated APP connection, one reviewed interface, no checkout or migration.

The runner sends a bounded Git projection. The installed receiver rebuilds in
private storage. No remote authority reads run while holding any lock.
"""
from contextlib import ExitStack
from datetime import datetime, timedelta, timezone
import fcntl
from hashlib import sha256
import json
import os
from pathlib import Path
import re
import secrets
import stat
import sys
import tempfile
import time

import manager3_ui_package as ui
import manager3_ui_preflight as page
from manager3_build_source import _digest, observe_source, prepare_received_switch
from manager3_restore_history import LIMIT, send, receive
from manager3_ui_pair import _lineage, _sync_dir, _hashes, _operation
from manager3_ui_snapshot import _exclusive, _same
from manager3_app_core import _Locks, prepare_first_switch

HEADER = 256 * 1024
WINDOW = 5
MONITOR_PREFLIGHT = 30
LOCK_WAIT = 1
LOCK_POLL = 0.025
ROTATIONS = ('publish', 'restore', 'retire')


def require(ok):
    if not ok:
        raise ValueError('unconfirmed Manager3 operation')


def pins(publisher):
    base, source, merge = [publisher[k] for k in ('base', 'source', 'merge')]
    require(all(re.fullmatch('[a-f0-9]{40}', s) for s in (base, source, merge)))
    version = r'[a-f0-9]{64}-[a-f0-9]{64}'
    require(re.fullmatch(version, publisher['version']))
    if publisher['action'] in ROTATIONS:
        previous = publisher['previous']
        require(previous != publisher['version'] and (previous == 'bundled' or re.fullmatch(version, previous)))
        if publisher['action'] == 'retire':
            require(previous != 'bundled' and not previous.endswith('-' + sha256(base.encode()).hexdigest()))
    else:
        require(publisher['action'] in ('activate', 'rollback'))
    return base, source, merge


def prepare(repo, publisher, rehearse):
    base, source, merge = pins(publisher)
    require(ui.git(repo, 'rev-parse', 'HEAD').decode().strip() == merge)
    tree = ui.git(repo, 'rev-parse', source + '^{tree}').decode().strip()
    require(ui.git(repo, 'show', '-s', '--no-notes', '--format=%P %T', merge).decode().strip()
            == ' '.join((base, source, tree)))
    if publisher.get('server') is True:
        import manager3_server
        return manager3_server.prepare(repo, publisher, rehearse)
    # An open, asset-only PR. The merge is GitHub's tested merge ref, never
    # a fabricated commit, installation SHA, mixed review or production reset.
    proof = observe_source(repo, base, source, source)
    require(proof['version'] == publisher['version'])
    require(publisher['action'] in ROTATIONS or 'read_manifest' not in proof)
    require(proof['assets'] != proof['bundled'] or 'read_manifest' in proof)
    if 'read_manifest' in proof and publisher.get('previous') == 'bundled':
        require(proof['assets'] == proof['bundled'])
    _lineage(repo, base, source, proof['changed'])
    if rehearse:
        check = page.preflight(repo, base, source, interface=True)
        require(check['before'] == check['restored'] == proof['bundled']
                and check['v3'] == check['retained'] == proof['assets'])
    return {**proof, 'merge': merge}


def build(repo, decision):
    publisher = decision['publisher']
    pin = prepare(repo, publisher, False)
    if publisher.get('server') is True:
        import manager3_server
        packet = manager3_server.project(repo, pin['base'], pin['source'])[1]
    else:
        with tempfile.TemporaryDirectory() as work:
            packet = send(repo, pin['base'], pin['source'], Path(work) / 'package')
    require(sha256(packet).hexdigest() == pin['transfer_sha256'])
    merge = ui.git(repo, 'cat-file', 'commit', pin['merge'])
    require(0 < len(merge) <= LIMIT - len(packet))
    meta = dict(decision=decision, pin=pin, commit_bytes=len(merge), packet_bytes=len(packet))
    wire = (json.dumps(meta, separators=(',', ':'), ensure_ascii=False) + '\n').encode()
    require(len(wire) <= HEADER)
    return wire + merge + packet


def _open_lock(stack, path):
    return stack.enter_context(open(path, 'rb', opener=lambda p, flags:
                               os.open(p, flags | os.O_NOFOLLOW | os.O_NONBLOCK))).fileno()


class InitialLockBusy(BlockingIOError):
    """Diagnostic only. Never a receipt or authority to retry a failed command."""
    def __init__(self, index):
        super().__init__()
        # Same order as _acquire. The contended resource does not identify its holder.
        self.lock = ('monitor', 'catalogue', 'style', 'manager3')[index]


def _lock_set(stack, paths, live, cutoff, poll=LOCK_POLL):
    # Keep the original open descriptions across pauses so an unlinked inode
    # cannot be reused. Only actual flock contention may enter the wait path.
    fds = [_open_lock(stack, path) for path in paths]
    while True:
        live()
        for path, fd in zip(paths, fds):
            named = path.lstat()
            require(stat.S_ISREG(named.st_mode) and named.st_nlink == 1
                    and path.resolve(strict=True) == path and os.path.samestat(named, os.fstat(fd)))
        for index, fd in enumerate(fds):
            try:
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                for held in reversed(fds[:index]):
                    fcntl.flock(held, fcntl.LOCK_UN)
                left = cutoff - time.monotonic()
                if left <= 0:
                    raise InitialLockBusy(index)
                time.sleep(min(poll, left))
                live()
                if time.monotonic() >= cutoff:
                    raise InitialLockBusy(index)
                break
        else:
            break
    for path, fd in zip(paths, fds):
        _exclusive(path, fd, 'APP')
    live()
    return fds


def _monitor(app):
    return app.parent.parent / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'


def _wait_before_challenge(app, grant, expires):
    # No challenge, reservation or write lease exists here. Release this
    # probe before network I/O. Only the later full lock set can admit work.
    def valid():
        require(grant <= datetime.now(timezone.utc) < expires)

    with ExitStack() as probe:
        _lock_set(probe, [_monitor(app)], valid, time.monotonic() + MONITOR_PREFLIGHT, poll=0.25)


def _acquire(stack, app, temp, publisher, live, deadline, expires, plan, staged):
    private = app.parent / 'max-search-bot-private-logs'
    root, history = private / 'manager3-ui-releases', private / 'manager3-ui-operations'
    names = os.listdir(private)
    fresh_registry = root.name not in names and history.name not in names
    if fresh_registry:
        require('manager3-server' not in names and not publisher.get('server'))
    paths = [_monitor(app),
             private / 'hotel-catalogue-releases/operation.lock',
             private / 'manager2-style-releases/operation.lock']
    if not fresh_registry:
        require(root.resolve(strict=True) == root and history.resolve(strict=True) == history)
        paths.append(root / 'operation.lock')

    # One budget for the entire set. Keep at least half the remaining
    # authority for the switch. The initial legacy pair never waits.
    start = time.monotonic()
    remaining = min(deadline - start, (expires - datetime.now(timezone.utc)).total_seconds())
    wait = min(LOCK_WAIT, remaining / 2) if publisher['action'] in ROTATIONS else 0
    fds = _lock_set(stack, paths, live, start + wait)
    if fresh_registry:
        names = os.listdir(private)
        require(root.name not in names and history.name not in names)
        require(publisher['action'] == 'activate' or
                (publisher['action'] == 'publish' and publisher.get('previous') == 'bundled'))
        # Publish only complete directories, with the lock already held.
        spool, fresh = temp / root.name, temp / history.name
        spool.mkdir(mode=0o700)
        fresh.mkdir(mode=0o700)
        (fresh / 'available').mkdir(mode=0o700)
        with (spool / 'operation.lock').open('xb') as stream:
            os.fsync(stream.fileno())
        fd = _open_lock(stack, spool / 'operation.lock')
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        _exclusive(spool / 'operation.lock', fd, 'APP')
        fds.append(fd)
        for path in (fresh / 'available', fresh, spool):
            _sync_dir(path)
        # The first rename creates durable publisher state. Check the APP
        # again after any lock wait, before either directory becomes visible.
        locks = _Locks(app, *fds)
        held = locks.outer()
        writer = locks.receipt(plan.writer_state)
        plan.received._current(app)
        for name, data in plan.received.expected.core:
            _same(app / name, data)
        for name, data in plan.received.expected.files:
            _same(staged / name, data)
        plan.received._current(app)
        _exclusive(spool / 'operation.lock', fd, 'APP')
        require(locks.receipt(plan.writer_state) == writer and locks.outer() == held)
        require(not {root.name, history.name}.intersection(os.listdir(private)))
        live()
        for directory in (fresh, spool):
            directory.rename(private / directory.name)
            _sync_dir(private)
            _sync_dir(temp)
    else:
        require(root.resolve(strict=True) == root and history.resolve(strict=True) == history)
    return _Locks(app, *fds)


def verify_page(app, pin, version):
    # Isolated PHP CLI, the installed loader and the exact four linked URLs.
    # No HTTP request, manager login, private conversation or customer write.
    expected = pin['bundled'] if version == 'bundled' else pin['assets']
    if version == 'bundled':
        served = page._observe(app, {})
    else:
        served = page._observe(app, {key: (app.parent / 'max-search-bot-private-logs' /
                                          'manager3-ui-releases' / version / key).read_bytes()
                                     for key in ui.INTERFACE}, version)
    require(_hashes(served) == expected)
    if version == 'bundled':
        retained = {name: page._php(app, f"{page.ENDPOINT}?asset={name}&release={pin['version']}")
                    for name in ui.INTERFACE}
        require(_hashes(retained) == pin['assets'])
    return True


def install(app, temp, meta, stream, refresh):
    decision, pin = meta['decision'], meta['pin']
    publisher, record = decision['publisher'], decision['record']
    base, source, merge = pins(publisher)
    require(pin['base'] == base and pin['source'] == pin['reviewed'] == source and pin['merge'] == merge
            and publisher['version'] == pin['version'] and _digest(record) == publisher['record_sha256'])
    m, n = meta['commit_bytes'], meta['packet_bytes']
    require(type(m) is int and type(n) is int and min(m, n) > 0 and m + n <= LIMIT)
    checkout, repo = temp / 'merge.git', temp / 'source.git'
    checkout.mkdir()
    ui.git(checkout, 'init', '-q', '--bare', '--template=')
    require(ui.git(checkout, 'hash-object', '-w', '-t', 'commit', '--stdin',
                   input=stream.read(m)).decode().strip() == merge)
    packet = stream.read(n)
    require(len(packet) == n and sha256(packet).hexdigest() == pin['transfer_sha256'])
    server = publisher.get('server') is True
    receipt = receive(repo, base, source, merge, checkout, packet=packet, server=server)
    require(all(receipt[k] == pin[k] for k in ('version', 'assets', 'bundled', 'transfer_sha256')))
    if server:
        import manager3_server
        require(receipt == pin)
        switch = manager3_server.switch(app, repo, pin, publisher, record)
    else:
        switch = prepare_received_switch(repo, pin, installed=base, installed_repo=app,
                                         record_digest=publisher['record_sha256'], read_record=lambda: record)
    plan = prepare_first_switch(switch, app, server=server)
    manifest = dict(switch.expected.files)['manifest.json'].decode()
    if server:
        require(pin.get('server_manifest') == manifest)
    elif 'read' in json.loads(manifest):
        require(publisher['action'] in ROTATIONS and pin.get('read_manifest') == manifest)
        if publisher['previous'] == 'bundled':
            require(pin['assets'] == pin['bundled'])
    else:
        require('read_manifest' not in pin and pin['assets'] != pin['bundled'])
    version = pin['version']
    staged = temp / 'package' / version
    for name in staged.iterdir():
        with name.open('rb') as file:
            os.fsync(file.fileno())
    _sync_dir(staged)
    expires = datetime.fromisoformat(publisher['expires_at'].replace('Z', '+00:00'))
    grant = None
    if 'grant_at' in publisher['slot']:
        grant = datetime.strptime(publisher['slot']['grant_at'], '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=timezone.utc)
        require(expires == grant + timedelta(minutes=30) and grant <= datetime.now(timezone.utc) < expires)
        if publisher['action'] in ROTATIONS:
            _wait_before_challenge(app, grant, expires)
    authority, issued_ms = refresh(decision)
    require(authority == decision and type(issued_ms) is int)
    # Account for transport latency. Do not start a new lease on receipt.
    left = WINDOW - (time.time() - issued_ms / 1000)
    require(0 < left <= WINDOW)
    deadline = time.monotonic() + left

    def live():
        now = datetime.now(timezone.utc)
        require(time.monotonic() < deadline and now < expires and (grant is None or grant <= now))
        return True

    live()
    with ExitStack() as stack:
        locks = _acquire(stack, app, temp, publisher, live, deadline, expires, plan, staged)
        if publisher['action'] in ROTATIONS:
            from manager3_app_rotation import rotate
            result = rotate(plan, locks, pin, publisher, staged, live)
        else:
            result = first_switch(plan, locks, pin, publisher, staged, live)
    return dict(result, command_sha256=_digest(publisher), source=source, run_id=publisher['run_id'],
                pr=publisher['pr'], version=version, review_sha256=pin['review_sha256'])


def first_switch(plan, locks, pin, publisher, staged, live):
    from manager3_app_switch import execute
    app, private = locks.app, locks.private
    root, history = private / 'manager3-ui-releases', private / 'manager3-ui-operations'
    version = pin['version']
    active, target = ('bundled', version) if publisher['action'] == 'activate' else (version, 'bundled')
    # The two commands have distinct run IDs. Only the same acquisition of
    # the same PR can reverse the original operation, even for equal bytes.
    owner = {key: publisher[key] for key in ('slot', 'pr', 'base', 'source', 'version')}
    args = dict(active=active, target=target, publisher_sha256=_digest(owner))
    intent = plan.intent(**args)

    def read_intent():
        live()
        if target == 'bundled':
            forward = plan.intent(active='bundled', target=version, publisher_sha256=args['publisher_sha256'])
            prior = private / 'manager3-ui-operations' / ('confirmed-' + version) / 'operation.json'
            _same(prior, _operation('bundled', version, _digest(forward)))
        return intent

    expected = {'available'} if active == 'bundled' else {'available', 'confirmed-' + version}
    require(set(os.listdir(history)) == expected and 'pending.json' not in os.listdir(root))
    if active == 'bundled':
        require('current' not in os.listdir(root))
        if version not in os.listdir(root):
            staged.rename(root / version)
            _sync_dir(root)
            _sync_dir(staged.parent)
    window = plan.capture(app, app_fd=locks.app_fd, hotel_fd=locks.hotel_fd, style_fd=locks.style_fd, fd=locks.fd,
                          **args, read_intent=read_intent)
    result = execute(window, before_write=live)
    confirmed = result.confirm(lambda: verify_page(app, pin, target))
    return dict(confirmed, served=pin['bundled'] if target == 'bundled' else pin['assets'])


def receive_command(app, stream):
    private = app.parent / 'max-search-bot-private-logs'
    require(private.resolve(strict=True) == private and private.is_dir())
    header = stream.readline(HEADER + 1)
    require(len(header) <= HEADER and header.endswith(b"\n"))
    meta = json.loads(header)

    def refresh(decision):
        nonce = secrets.token_hex(32)
        print(json.dumps(dict(challenge=nonce)), flush=True)
        reply = json.loads(stream.readline(HEADER + 1))
        issued = reply.get('issued_ms')
        require(reply == dict(challenge=nonce, decision=decision, issued_ms=issued))
        return reply['decision'], issued

    with tempfile.TemporaryDirectory(dir=private) as work:
        return install(app, Path(work), meta, stream, refresh)


if __name__ == '__main__':
    mode = None
    os.umask(0o077)
    try:
        mode, = sys.argv[1:]
        if mode == 'receive':
            print(json.dumps(receive_command(Path.cwd(), sys.stdin.buffer)), flush=True)
        elif mode == 'prepare':
            print(json.dumps(prepare(Path('candidate').resolve(), json.load(sys.stdin), True)))
        elif mode == 'build':
            sys.stdout.buffer.write(build(Path('candidate').resolve(), json.load(sys.stdin)))
        else:
            raise ValueError('mode')
    except Exception as error:
        label = type(error).__name__
        if type(error) is InitialLockBusy:
            label += ' lock=' + error.lock
        print('Manager3 delivery stopped: ' + label, file=sys.stderr)
        sys.exit(75 if mode == 'receive' else 1)
