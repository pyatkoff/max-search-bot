"""Single locked APP checkout observation for #2144. No database or application bootstrap."""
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



APP = '1a4b40cb3fc9ac1eb4b281afd5fedabb21345968'
CANDIDATE = '46319c70a6d9560eed855f815a1da5fad2c5a034'
FULL = '4ae6ec756d6c147478c4c353c85f2f3a93ae0a8eed8224ea30018965fa682b0a'
CONTRACT = '55566279929bef1567b5eae4354fdb179665f0ce5c9efc665acd2b0ae85b83cf'
WAIT = 90.0
stage = 20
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


def digest(data):
    return sha256(data).hexdigest()


def candidate(journal):
    # The refused deployment fetched this commit before its Manager3 guard.
    require(git('rev-parse', '--verify', CANDIDATE + '^1').decode().strip() == APP)
    require(digest(git('diff', *journal.CONTRACT_DIFF, APP, CANDIDATE)) == FULL)
    changes = git('diff', *journal.CONTRACT_DIFF, APP, CANDIDATE, '--', *journal.CONTRACT_PATHS)
    require(digest(changes) == CONTRACT)
    try:
        journal.check_contract_diff(changes)
    except ValueError:
        return True
    raise ValueError('unexpected compatibility')


def verify_active(journal, app, snapshot, server):
    if snapshot.active == journal.BUNDLED:
        require(not snapshot.stack)
        return
    require(snapshot.stack and snapshot.active == snapshot.stack[-1]['version'])
    keys = journal.SERVER_CORE if server else journal.INTERFACE_CORE
    reader = journal._Read()
    files = {path: reader.read(app / path, 1 << 20) for path in keys}
    for owner in snapshot.stack[-2:]:
        git('merge-base', '--is-ancestor', owner['base'], APP)
        journal._verify_tree(app, owner['base'], files)
    journal._verify_tree(app, APP, files)
    journal._verify_tree(app, CANDIDATE, files)


def inspect(app):
    global stage
    sources = bind(app)
    from manager3_app_core import _Locks, _expected
    from manager3_build_source import _checkout
    from manager3_ui_snapshot import _identity, _same
    import manager3_ui_journal as journal
    expected = _expected(app, APP)
    private = app.parent / 'max-search-bot-private-logs'
    monitor = app.parent.parent / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'
    root = private / 'manager3-ui-releases'

    def checkout():
        _checkout(app, APP)
        for args in ([], ['--cached']):
            git('diff', '--quiet', '--no-ext-diff', '--no-textconv', *args, 'HEAD', '--')
        for name, data in sources.items():
            _same(app / name, data)
        require(not os.path.lexists(app / 'migrations/117_max2_hotel_entry_receipts.sql'))
        require(not os.path.lexists(app / 'services/Max2HotelEntryReceipt.php'))
        require(_expected(app, APP) == expected)
        return tuple(_identity(app / name) for name in (*sources, '.git/HEAD'))

    original = checkout()
    paths = (monitor, private / 'hotel-catalogue-releases/operation.lock',
             private / 'manager2-style-releases/operation.lock', root / 'operation.lock')
    with locked(paths) as descriptors:
        locks = _Locks(app, *descriptors)

        def observe():
            global stage
            stage = 26
            require(checkout() == original)
            stage = 27
            ui = journal.observe(app, locks.fd, installed=APP)
            server = journal.observe(app, locks.fd, installed=APP, server=True)
            require(ui.ready and server.ready and ui.sequence > 0 and server.sequence > 0)
            require(ui.runs.isdisjoint(server.runs))
            stage = 28
            verify_active(journal, app, ui, False)
            verify_active(journal, app, server, True)
            stage = 29
            return ui, server, locks.check(), locks.receipt(expected), _identity(monitor)

        before = observe()
        stage = 30
        rejected = candidate(journal)
        after = observe()
        stage = 31
        require(before == after)
        ui, server = before[:2]
        result = dict(installed=APP, candidate=CANDIDATE, tracked_clean=True,
                      exact_inputs=True, journal_stable=True, pending=False,
                      writer_preserved=True, writer_sha256=digest(expected),
                      migrations_sha256=digest(git('ls-tree','-rz',APP,'--','migrations')),
                      migration_file_117_absent=True, database_queried=False,
                      guard_contract_rejected=rejected,
                      guard_active_conflict=rejected and (bool(ui.stack) or bool(server.stack)),
                      contract_sha256=CONTRACT, changes_sha256=FULL, perform_actions=False)
        for label, snap in (('ui',ui),('server',server)):
            result[label+'_active'] = bool(snap.stack)
            result[label+'_version_sha256'] = digest(snap.active.encode())
            result[label+'_journal_sha256'] = snap.tip
            result[label+'_packages_sha256'] = digest(journal._wire(snap.assets))
    return result


def main():
    try:
        require(sys.argv == ['-'] and sys.flags.isolated and sys.flags.no_site and sys.flags.dont_write_bytecode)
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
        print('{"confirmed":false}')
        return stage
    print(json.dumps(result, sort_keys=True, separators=(',', ':')))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
