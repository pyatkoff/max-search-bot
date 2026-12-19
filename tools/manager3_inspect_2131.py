"""Read-only observation of the failed UI publication in #2131.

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


SCHEMA = 'anytour.manager3-inspect-2131.v1'
APP = 'd725f69297d0118576ddbe7d9e905d7283288ce0'
WAIT = 120.0
# Fixed exit codes only. No path, exception or private byte crosses the channel.
stage = 20
# The last two records at #2060 already bound the original legacy pair.
PREFIX_COUNT = 2
PREFIX_TIP = '6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af'
RUNS = ('49636033238', '49658199036', '49659206910', '49660402444',
        '49668877913', '49676956943', '49689105478', '49696262569',
        '49850575632', '49909874713', '50025828278', '50041968530',
        '50065195875', '50074856522', '50129521645', '50154442754', '50170113264')
SERVER_RUNS = ('50155177940', '50169319220')
FAILED = '50195204461'
EARLIER_FAILED = '50182456144'
RETAINED = 'fe8983601b93fc20865e749147fd945e45bb1affb31d323c592f20a18d29794a-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461'
SERVER = '2e1af37c352dff113dd83429f67da17ac002d5252aa769b194648ce44da675a7-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461'
REFUSED = 'b72ee681c44b6fe238c389839dc30d815b05e81832a5532c6e5c18801c27ac11-cf083113231c345219c35966775e31d7d960929008425f99e491b38cf4863081'
EARLIER_REFUSED = '91ce691f646262362f00b22f0950b758796240aff65360a5bee4f1719458b33c-280c5ebe7ebba01d466f3241904d3846e708e69f295cb7abfb5c02827019c429'
# Derived from the six original archives and APP #2130, cross-checked against #2127.
EXPECTED = '3b4426b7cd72cb7576b69e2c2ad23927191fa1ebbae3a4668e82c78426d615f5'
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
    expected = _expected(app, APP)
    sources.update(ui.read_blobs(app, APP, (*ui.INTERFACE_CORE, *READ_API, ui.READ_PROFILE)))
    require(sources[ui.READ_PROFILE] == ui.DEFAULT_READ)
    server_bundled = {name: sha256(sources['services/' + name]).hexdigest()
                      for name in journal.SERVER_FILES}
    private = app.parent / 'max-search-bot-private-logs'
    monitor = app.parent.parent / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'
    root = private / 'manager3-ui-releases'
    history = private / 'manager3-ui-operations'
    server_history = private / 'manager3-server/operations'

    def chain(state, directory, runs, retained, prefix_count, prefix_tip, schema):
        # The installed reader checks every transition, file and manifest.
        # Independently pin the ordered suffix and its last restored version.
        require(state.ready and state.sequence == prefix_count + len(runs)
                and state.active == 'bundled' and not state.stack
                and retained in state.assets and state.profiles[retained] is None
                and state.runs.isdisjoint((FAILED, EARLIER_FAILED))
                and REFUSED not in state.assets and EARLIER_REFUSED not in state.assets)
        reader = journal._Read()
        parent = prefix_tip
        intents = []
        for sequence, run in enumerate(runs, prefix_count + 1):
            data = journal._record(reader, directory, f'{journal.ROTATION}{sequence:08d}')
            record = json.loads(data)
            require(record['parent'] == parent and record['intent']['run_id'] == run)
            intents.append(record['intent_sha256'])
            parent = sha256(data).hexdigest()
        require(intents and parent == state.tip and record['schema'] == schema
                and record['intent']['action'] == 'restore'
                and record['intent']['active'] == retained and record['intent']['target'] == 'bundled'
                and record['owner']['slot'] == state.slot)
        return intents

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
            server = journal.observe(app, locks.fd, installed=APP, server=True)
            stage = 28
            intents = chain(state, history, RUNS, RETAINED, PREFIX_COUNT, PREFIX_TIP,
                            'anytour.manager3-ui-rotation.v2')
            server_intents = chain(server, server_history, SERVER_RUNS, SERVER, 0,
                                   sha256(b'').hexdigest(), 'anytour.manager3-server-rotation.v1')
            require(state.runs.isdisjoint(server.runs))
            stage = 29
            return state, server, intents, server_intents, locks.check(), locks.receipt(expected), _identity(monitor)

        before = observe()
        stage = 30
        state, server, intents, server_intents = before[:4]
        reader = journal._Read()
        files = {name: reader.read(root / RETAINED / name, 1 << 20) for name in ui.INTERFACE}
        # PHP acquires a shared flock. Retain all three outer locks throughout.
        # Read the APP's static resources only. Never include independent PHP.
        fcntl.flock(locks.fd, fcntl.LOCK_SH | fcntl.LOCK_NB)
        journal._Read().check_lock(root, locks.fd, 'READ')
        stage = 31
        loaded = page._observe(app, {})
        bundled = {name: sha256(loaded[name]).hexdigest() for name in ui.INTERFACE}
        stage = 32
        for name in ui.INTERFACE:
            data = page._php(app, f'{page.ENDPOINT}?asset={name}&release={RETAINED}')
            require(data == files[name] and sha256(data).hexdigest() == state.assets[RETAINED][name])
        journal._Read().check_lock(root, locks.fd, 'READ')
        stage = 33
        fcntl.flock(locks.fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        after = observe()
        stage = 34
        require(after == before)

    require(git('rev-parse', '--verify', 'HEAD^{commit}') == (APP + '\n').encode())
    require(_expected(app, APP) == expected and checkout() == original)
    result = dict(schema=SCHEMA, phase='observed', installed=APP, active='bundled', previous=RETAINED,
                  sequence=state.sequence, prefix=PREFIX_TIP, intents=intents, writer_sha256=sha256(expected).hexdigest(),
                  served=bundled, retained=state.assets[RETAINED], server_active='bundled', server_previous=SERVER,
                  server_sequence=server.sequence, server_intents=server_intents, server_served=server_bundled,
                  server_retained=server.assets[SERVER], failed_run_in_journal=False, pending=False,
                  php_assets=8, perform_actions=False)
    require(sha256(journal._wire(result)).hexdigest() == EXPECTED)
    return result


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
