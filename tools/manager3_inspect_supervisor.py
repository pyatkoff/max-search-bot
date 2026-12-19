"""Read-only availability of a persistent Manager3 service for the deployment account."""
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


SCHEMA = 'anytour.manager3-inspect-supervisor.v1'
APP = '1a4b40cb3fc9ac1eb4b281afd5fedabb21345968'
WAIT = 120.0
# Fixed exit codes only. No path, exception or private byte crosses the channel.
stage = 20
UI = 'dade204fc3be1c9586c5451d00eb93f5f6c2c6ef72c4d32bee7aceadb34ff516-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd'
SERVER = '9304e34ccee2731dd1e4ff035297d3e783fe6d11e9a4900cc7b3e80fe34a603e-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd'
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
            for state, version, run, sequence, pr, source in [
                    (ui_state,UI,UI_RUN,20,2136,'92485990563f64ef553024035de2ee51ae2098cc'),
                    (php_state,SERVER,PHP_RUN,3,2137,'9eb7473b0c942556fc2f7bb102f359d3415ec10d')]:
                require(state.ready and state.sequence == sequence and state.active == version
                        and len(state.stack) == 1 and state.stack[0]['previous'] == 'bundled'
                        and state.stack[0]['pr'] == pr and state.stack[0]['source'] == source
                        and state.stack[0]['version'] == version and run in state.runs)
            return ui_state, php_state, locks.check(), locks.receipt(expected), _identity(monitor)

        stage = 27
        before = observe()
        stage = 30
        result = supervisor()
        stage = 34
        require(observe() == before)
    require(_expected(app, APP) == expected and checkout() == original)
    return dict(schema=SCHEMA, phase='observed', app=APP, ui=UI, server=SERVER,
                capabilities=result, perform_actions=False)


def supervisor():
    """Only the current unprivileged account. No unit or account configuration changes."""
    uid = os.geteuid()
    require(uid != 0 and uid == os.getuid())
    runtime = Path('/run/user') / str(uid)
    try:
        info = runtime.lstat()
        owned = (stat.S_ISDIR(info.st_mode) and info.st_uid == uid
                 and stat.S_IMODE(info.st_mode) == 0o700 and runtime.resolve(strict=True) == runtime)
    except OSError:
        owned = False

    def status(command, env):
        try:
            proc = subprocess.run(command, env=env, stdin=subprocess.DEVNULL,
                                  stderr=subprocess.DEVNULL, stdout=subprocess.PIPE, timeout=4)
            return proc.stdout.strip() if proc.returncode == 0 else b''
        except (OSError, subprocess.TimeoutExpired):
            return b''

    env = {'PATH':'/usr/bin:/bin','LC_ALL':'C','SYSTEMD_PAGER':'cat'}
    linger = status(['/usr/bin/loginctl','show-user',str(uid),'--property=Linger','--value'],env)
    manager = False
    if owned:
        # The SSH ambient environment was cleared. Only a verified canonical
        # directory belonging to this uid may provide the per-user bus.
        manager = status(['/usr/bin/systemctl','--user','is-system-running'],
                         dict(env,XDG_RUNTIME_DIR=str(runtime))) == b'running'
    return dict(runtime_owned=owned, user_manager=manager, linger_known=linger in (b'yes',b'no'),
                linger=linger == b'yes', persistent_candidate=manager and linger == b'yes')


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
