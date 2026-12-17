"""Read-only observation of the committed independent publication in #2100.

Checks only. No UI command, grant, network call or slot mutation. An authenticated
caller must match the history, writer and both resource sets to original archives.
"""
from contextlib import ExitStack, contextmanager
import fcntl
from hashlib import sha1, sha256
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import time
import types


SCHEMA = 'anytour.manager3-inspect-2100.v1'
APP = 'e2abef8d9692bd67f67c1ed0ac14a97c239db931'
WAIT = 14.5
# Fixed exit codes only. No path, exception or private byte crosses the channel.
stage = 20
# The last two records at #2060 already bound the original legacy pair.
PREFIX_COUNT = 2
PREFIX_TIP = '6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af'
RUNS = ('49636033238', '49658199036', '49659206910', '49660402444',
        '49668877913', '49676956943', '49689105478', '49696262569', '49850575632', '49909874713', '50025828278')
ACTIVE = 'faa780e75da6df096fea64ae2cdaf1d19f69726b9a4e479dfc5cedc2e58b170e-bc49cb19be136ad2b49f8d5bd7f1062ad8e342563997196de292082a6ab68d1f'
RETAINED = '5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b'
REFUSED = '7fb0ae074d80b9479fef0079564f075122a7e537173a1f22da5ec6c08356bd95-412b3bf353ad5e2f0a79578e5dfae32ca9b5360b43404564fe129120a65e3bfa'
MODULES = ('manager3_ui_package', 'manager3_ui_snapshot', 'manager3_ui_preflight',
           'manager3_restore_history', 'manager3_build_source', 'manager3_ui_journal',
           'manager3_ui_pair', 'deploy_app_writer_state', 'manager3_app_core')


def require(ok):
    if not ok:
        raise ValueError('unconfirmed')


def git(*args):
    return subprocess.check_output(['git', '--no-replace-objects', *args],
                                   stdin=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10)


def bind(app):
    """Use only the original commit's Python blobs, without importing local caches."""
    require(git('rev-parse', '--verify', 'HEAD^{commit}') == (APP + '\n').encode())
    require(git('rev-parse', '--show-toplevel') == os.fsencode(app) + b'\n')
    sources = {}
    for name in MODULES:
        path = 'tools/' + name + '.py'
        entry = git('ls-tree', '-lz', APP, '--', path)
        m = re.fullmatch(rb'100644 blob ([0-9a-f]{40}) +([0-9]+)\t' + re.escape(path.encode()) + rb'\0', entry)
        require(m and 0 < int(m[2]) <= 65536)
        data = git('cat-file', 'blob', m[1].decode())
        require(len(data) == int(m[2]) and sha1(b'blob ' + m[2] + b'\0' + data).hexdigest().encode() == m[1])
        sources[path] = data
        module = types.ModuleType(name)
        module.__file__ = str(app / path)
        sys.modules[name] = module
        exec(compile(data, module.__file__, 'exec'), vars(module))
    return sources


def acquire(stack, path):
    before = path.lstat()
    require(stat.S_ISREG(before.st_mode) and before.st_nlink == 1 and path.resolve(strict=True) == path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    stack.callback(os.close, fd)
    require(os.path.samestat(before, os.fstat(fd)))
    fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    return fd


@contextmanager
def locked(paths):
    """Retry only initial nonblocking flock contention, without holding PRICE while waiting."""
    global stage
    deadline = time.monotonic() + WAIT
    while time.monotonic() < deadline:
        with ExitStack() as stack:
            try:
                opened = []
                for index, path in enumerate(paths):
                    stage = 21
                    opened.append(acquire(stack, path))
                descriptors = tuple(opened)
            except BlockingIOError:
                stage = 22 + index
            else:
                require(time.monotonic() < deadline)
                yield descriptors
                return
        remaining = deadline - time.monotonic()
        if remaining > 0:
            time.sleep(min(0.25, remaining))
    raise BlockingIOError('busy')


def inspect(app):
    global stage
    stage = 20
    sources = bind(app)
    from manager3_app_core import _Locks, _expected
    from manager3_build_source import _checkout, READ_API
    from manager3_ui_snapshot import _identity, _same
    import manager3_ui_journal as journal
    import manager3_ui_package as ui
    import manager3_ui_preflight as page

    # Resolve Git objects and inventory the entire writer before locking.
    from manager3_restore_history import bundled_digests
    expected = _expected(app, APP)
    bundled_digests(app, APP)
    sources.update(ui.read_blobs(app, APP, (*ui.INTERFACE_CORE, *READ_API, ui.READ_PROFILE)))
    require(sources[ui.READ_PROFILE] == ui.DEFAULT_READ)
    private = app.parent / 'max-search-bot-private-logs'
    monitor = app.parent.parent / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'
    root = private / 'manager3-ui-releases'
    history = private / 'manager3-ui-operations'

    def checkout():
        _checkout(app, APP)
        for name, data in sources.items():
            _same(app / name, data)
        return tuple(_identity(app / name) for name in (*sources, '.git/HEAD'))

    original = checkout()
    paths = (monitor, private / 'hotel-catalogue-releases/operation.lock',
             private / 'manager2-style-releases/operation.lock', root / 'operation.lock')
    with locked(paths) as descriptors:
        stage = 26
        locks = _Locks(app, *descriptors)

        def observe():
            global stage
            stage = 26
            require(checkout() == original)
            stage = 27
            state = journal.observe(app, locks.fd, installed=APP)
            stage = 28
            require(state.ready and state.sequence == PREFIX_COUNT + len(RUNS)
                    and state.active == ACTIVE and len(state.stack) == 2
                    and state.stack[0]['previous'] == 'bundled' and state.stack[0]['version'] == RETAINED
                    and state.stack[1]['previous'] == RETAINED and state.stack[1]['version'] == ACTIVE
                    and state.profiles[ACTIVE] == json.loads(ui.FULL_READ) and state.profiles[RETAINED] is None
                    and state.assets[ACTIVE] == state.assets[RETAINED]
                    and RETAINED in state.assets and REFUSED not in state.assets)
            # observe has validated every transition. Bind the exact order again to
            # the original intent digests, including already restored UI versions.
            reader = journal._Read()
            parent = PREFIX_TIP
            intents = []
            for sequence, run in enumerate(RUNS, PREFIX_COUNT + 1):
                data = journal._record(reader, history, f'{journal.ROTATION}{sequence:08d}')
                record = json.loads(data)
                require(record['parent'] == parent and record['intent']['run_id'] == run)
                intents.append(record['intent_sha256'])
                parent = sha256(data).hexdigest()
            require(parent == state.tip and '49875425629' not in state.runs)
            require(record['schema'] == 'anytour.manager3-ui-rotation.v2'
                    and record['intent']['action'] == 'publish' and record['intent']['target'] == ACTIVE
                    and record['owner']['slot'] == state.slot)
            stage = 29
            return state, intents, locks.check(), locks.receipt(expected), _identity(monitor)

        before = observe()
        stage = 30
        state, intents = before[:2]
        reader = journal._Read()
        files = {name: reader.read(root / ACTIVE / name, 1 << 20) for name in ui.INTERFACE}
        # PHP acquires a shared flock. Retain all three outer locks throughout.
        fcntl.flock(locks.fd, fcntl.LOCK_SH | fcntl.LOCK_NB)
        journal._Read().check_lock(root, locks.fd, 'READ')
        stage = 31
        loaded = page._observe(app, files, ACTIVE)
        stage = 32
        for name in ui.INTERFACE:
            require(sha256(loaded[name]).hexdigest() == state.assets[ACTIVE][name])
            data = page._php(app, f'{page.ENDPOINT}?asset={name}&release={RETAINED}')
            require(sha256(data).hexdigest() == state.assets[RETAINED][name])
        journal._Read().check_lock(root, locks.fd, 'READ')
        stage = 33
        fcntl.flock(locks.fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        after = observe()
        stage = 34
        require(after == before)

    require(git('rev-parse', '--verify', 'HEAD^{commit}') == (APP + '\n').encode())
    require(_expected(app, APP) == expected and checkout() == original)
    return dict(schema=SCHEMA, phase='observed', installed=APP, active=ACTIVE, previous=RETAINED,
                profile='full', previous_profile='conditional',
                sequence=state.sequence, prefix=PREFIX_TIP, intents=intents, writer_sha256=sha256(expected).hexdigest(),
                served=state.assets[ACTIVE], retained=state.assets[RETAINED], confirmed_run=RUNS[-1], pending=False,
                php_assets=8, perform_actions=False)


def main():
    try:
        require(sys.argv == ['-'] and sys.flags.isolated and sys.flags.no_site and sys.flags.dont_write_bytecode)
        # Suppress child Git/PHP diagnostics even on failure. No local log files.
        sink = os.open(os.devnull, os.O_WRONLY)
        if sink != 2:
            os.dup2(sink, 2)
            os.close(sink)
        path = os.environ['PATH']
        os.environ.clear()
        os.environ.update(PATH=path, GIT_NO_LAZY_FETCH='1', GIT_NO_REPLACE_OBJECTS='1', GIT_ALLOW_PROTOCOL='',
                          GIT_OPTIONAL_LOCKS='0', GIT_CONFIG_GLOBAL='/dev/null', GIT_CONFIG_NOSYSTEM='1')
        result = inspect(Path.cwd())
    except BaseException:
        result = dict(schema=SCHEMA, phase='unconfirmed', perform_actions=False)
    print(json.dumps(result, sort_keys=True, separators=(',', ':')))
    return stage if result['phase'] == 'unconfirmed' else 0


if __name__ == '__main__':
    sys.exit(main())
