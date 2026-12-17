"""Read-only, single-use Manager3 process prerequisites for the installed APP."""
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


SCHEMA = 'anytour.manager3-inspect-process.v1'
APP = '116957270e363507bd886cc73d6237c8302f07a7'
WAIT = 120.0
# Fixed exit codes only. No path, exception or private byte crosses the channel.
stage = 20
UI = 'fe8983601b93fc20865e749147fd945e45bb1affb31d323c592f20a18d29794a-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461'
SERVER = '2e1af37c352dff113dd83429f67da17ac002d5252aa769b194648ce44da675a7-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461'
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

    # Resolve Git objects and inventory the entire writer before locking.

    expected = _expected(app, APP)
    sources.update(ui.read_blobs(app, APP, (*ui.INTERFACE_CORE, *READ_API, ui.READ_PROFILE)))
    require(sources[ui.READ_PROFILE] == ui.DEFAULT_READ)
    private = app.parent / 'max-search-bot-private-logs'
    monitor = app.parent.parent / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'
    root = private / 'manager3-ui-releases'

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
            require(checkout() == original)
            ui_state = journal.observe(app, locks.fd, installed=APP)
            php_state = journal.observe(app, locks.fd, installed=APP, server=True)
            for state, version, run, sequence in [(ui_state, UI, '50154442754', 18),
                                                   (php_state, SERVER, '50155177940', 1)]:
                require(state.ready and state.sequence == sequence and state.active == version
                        and len(state.stack) == 1 and state.stack[0]['previous'] == 'bundled'
                        and state.stack[0]['version'] == version and run in state.runs)
            return ui_state, php_state, locks.check(), locks.receipt(expected), _identity(monitor)

        stage = 27
        before = observe()
        stage = 30
        result = capabilities()
        stage = 34
        require(observe() == before)
    require(_expected(app, APP) == expected and checkout() == original)
    return dict(schema=SCHEMA, phase='observed', app=APP, ui=UI, server=SERVER,
                capabilities=result, perform_actions=False)


def capabilities():
    # Fixed local checks only. No configuration reads, service starts or writes.
    import shutil
    def available(name):
        return shutil.which(name, path='/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin') is not None

    versions = ('', '8.2', '8.3', '8.4', '8.5')
    report = dict(fpm=any(available('php-fpm'+v) for v in versions),
                  cgi=any(available('php-cgi'+v) for v in versions))
    report['user_manager'] = False
    if available('systemctl'):
        proc = subprocess.run(['systemctl', '--user', 'is-system-running'], stdin=subprocess.DEVNULL,
                              stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=5)
        report['user_manager'] = proc.returncode == 0 and proc.stdout.strip() == b'running'
    code = '''echo json_encode([PHP_VERSION_ID>=80200,extension_loaded("pdo_sqlite"),
        extension_loaded("sodium"),function_exists("stream_socket_server"),function_exists("proc_open")]);'''
    output = subprocess.check_output(['php','-r',code],stdin=subprocess.DEVNULL,
                                     stderr=subprocess.DEVNULL,timeout=5)
    flags = json.loads(output)
    require(type(flags) is list and len(flags)==5 and all(type(v) is bool for v in flags))
    report.update(zip(('php82','sqlite','sodium','unix_stream','cli_proc'),flags))
    return report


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
