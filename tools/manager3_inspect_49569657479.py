"""One read-only observation of APP #2058 after the unconfirmed #2059 publish.

Feed the reviewed source to python3 -I -S -B - in the installed APP root.
No command-line parameters, network, grants, publication or write authority.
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


SCHEMA = 'anytour.manager3-inspect.v1'
APP = '262a32293263964372d1e559d8c7cc9a3da0717f'
BASE = '99302834933c9154587458ab3c2a6c2fb0d43657'
FAILED = '49569657479'
WAIT = 14.5
# The two original confirmation archives and the prior legacy pair determine
# the journal tip. With the canonical reader this commits to every operation,
# including its slot, source, merge, review, APP receipt and predecessor.
TIP = '6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af'
WRITER = '93ac05f39de7c2e7b8f10724d554565432a250978ee7f11dbee2101b5485df48'
PUBLISHED = (
    ('49538479731', 2052, 'd55c631d6e7790f62f1559a0dd25cb4be6a0bdb0',
     '847b9e6b462a93088a607fe79baee89599f1d3a94b3eece2a6b5f5400e01a2c4-7b45c396ed991a1224bd4608a7671efbe3d95307da9d0e3010c15e9a32345e21'),
    ('49539748819', 2053, '7ba5fc12fe24e147228c3d5bc55f03f5a666be22',
     '12a4fae0b9571622688abf67da2eea467af92a78eff19600772fd31894755e73-7b45c396ed991a1224bd4608a7671efbe3d95307da9d0e3010c15e9a32345e21'),
)
MODULES = ('manager3_ui_package', 'manager3_ui_snapshot', 'manager3_ui_preflight',
           'manager3_restore_history', 'manager3_build_source', 'manager3_ui_pair',
           'deploy_app_writer_state', 'manager3_app_core', 'manager3_ui_journal')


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
    deadline = time.monotonic() + WAIT
    while time.monotonic() < deadline:
        with ExitStack() as stack:
            try:
                descriptors = tuple(acquire(stack, path) for path in paths)
            except BlockingIOError:
                pass
            else:
                require(time.monotonic() < deadline)
                yield descriptors
                return
        remaining = deadline - time.monotonic()
        if remaining > 0:
            time.sleep(min(0.25, remaining))
    raise BlockingIOError('busy')


def inspect(app):
    sources = bind(app)
    from manager3_app_core import _Locks, _expected
    from manager3_build_source import _checkout, READ_API
    from manager3_ui_snapshot import _identity, _same
    import manager3_ui_journal as journal
    import manager3_ui_package as ui
    import manager3_ui_preflight as page

    # Resolve Git objects and inventory the entire writer before locking.
    journal.require_compatible(app, BASE, APP)
    expected = _expected(app, APP)
    require(sha256(expected).hexdigest() == WRITER)
    sources.update(ui.read_blobs(app, APP, (*ui.INTERFACE_CORE, *READ_API)))
    private = app.parent / 'max-search-bot-private-logs'
    monitor = app.parent.parent / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'
    root = private / 'manager3-ui-releases'
    runs = [row[0] for row in PUBLISHED]
    previous, active = (row[3] for row in PUBLISHED)

    def checkout():
        _checkout(app, APP)
        for name, data in sources.items():
            _same(app / name, data)
        return tuple(_identity(app / name) for name in (*sources, '.git/HEAD'))

    original = checkout()
    paths = (monitor, private / 'hotel-catalogue-releases/operation.lock',
             private / 'manager2-style-releases/operation.lock', root / 'operation.lock')
    with locked(paths) as descriptors:
        locks = _Locks(app, *descriptors)

        def observe():
            require(checkout() == original)
            state = journal.observe(app, locks.fd, installed=APP)
            require(state.ready and state.tip == TIP and state.sequence == 2 and state.active == active
                    and state.runs == set(runs) and FAILED not in state.runs and len(state.stack) == 2)
            for record, (_, pr, source, version), prior in zip(state.stack, PUBLISHED, ('bundled', previous)):
                require((record['base'], record['pr'], record['source'], record['version'], record['previous'])
                        == (BASE, pr, source, version, prior))
            return state, locks.check(), locks.receipt(expected), _identity(monitor)

        before = observe()
        state = before[0]
        reader = journal._Read()
        files = {name: reader.read(root / active / name, 1 << 20) for name in ui.INTERFACE}
        # PHP acquires its own shared flock. Retain all outer exclusive
        # locks and a shared inner description throughout the local read.
        fcntl.flock(locks.fd, fcntl.LOCK_SH | fcntl.LOCK_NB)
        journal._Read().check_lock(root, locks.fd, 'READ')
        loaded = page._observe(app, files, active)
        for name in ui.INTERFACE:
            require(sha256(loaded[name]).hexdigest() == state.assets[active][name])
            data = page._php(app, f'{page.ENDPOINT}?asset={name}&release={previous}')
            require(sha256(data).hexdigest() == state.assets[previous][name])
        journal._Read().check_lock(root, locks.fd, 'READ')
        fcntl.flock(locks.fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        require(observe() == before)

    require(git('rev-parse', '--verify', 'HEAD^{commit}') == (APP + '\n').encode())
    require(_expected(app, APP) == expected and checkout() == original)
    return dict(schema=SCHEMA, phase='confirmed_before_failed_publish', installed=APP, failed_run=FAILED,
                active=active, previous=previous, runs=runs, sequence=2, tip=TIP, writer_sha256=WRITER,
                pending=False, failed_run_in_journal=False, php_assets=8, perform_actions=False)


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
    return int(result['phase'] == 'unconfirmed')


if __name__ == '__main__':
    sys.exit(main())
