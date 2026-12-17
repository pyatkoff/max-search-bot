"""Temporary private Manager3 pool, with no access to sessions or business data."""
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


SCHEMA = 'anytour.manager3-inspect-pool.v1'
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
        result = trial(private, app)
        stage = 34
        require(observe() == before)
    require(_expected(app, APP) == expected and checkout() == original)
    return dict(schema=SCHEMA, phase='stopped', app=APP, ui=UI, server=SERVER,
                capabilities=result, perform_actions=False)


DIGEST = '6ca468035e4db7b20674d9b193d97f488ad3fa9787cbdb14c4748735af825702'
MANIFEST = '{"schema":"anytour.manager3-runtime.v1","base":"116957270e363507bd886cc73d6237c8302f07a7","ui":"fe8983601b93fc20865e749147fd945e45bb1affb31d323c592f20a18d29794a-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461","server":"2e1af37c352dff113dd83429f67da17ac002d5252aa769b194648ce44da675a7-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461","profile":"conditional","files":{"Manager3ReadHttp.php":"bfcc240c2f97d9cf5391b5b5f3b25f332a4b5c661f4bad1fd87cdd896276766e","Manager3ReadPortV1.php":"1c46e9262a86c8e0ffe5996bc3f2555a8d4a1e01da53edbdc2abfc7e38a86e45","Manager3ReadV1.php":"b2bd11e6381b83a60626460ecd4228a5908c5a9f7b24440461f2aa1adf317de4","manager3.css":"d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997","manager3.js":"2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19","reader.css":"0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f","reader.js":"fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729","workspace.php":"2eff47c41f710e126cf53bfee6c13c2cb9551ece7c1f232369269ad4229e6ff0"}}'
HOST_PINS = {'Runtime.php': '4249530e550f06b7c8fc1ad3aded051551747cdb1524c9f0bfbd4cade7c6910c', 'ReadStore.php': 'a09e56bdfba41bc73c4562a89afb26d0ec02feb9e011dc0b9de029b434b56947'}


# No public listener, APP include path, database, cookie or client data.
# Only the pinned bundle, two reviewed host files and a fixed private entry.
def exchange(endpoint, entry, uri, method, body):
    import socket
    import struct

    def frame(kind, data):
        return struct.pack('!BBHHBB', 1, kind, 1, len(data), 0, 0) + data

    def size(n):
        return bytes([n]) if n < 128 else struct.pack('!I', n | 0x80000000)

    variables = dict(SCRIPT_FILENAME=str(entry), SCRIPT_NAME='/index.php', REQUEST_URI=uri,
                     REQUEST_METHOD=method, SERVER_PROTOCOL='HTTP/1.1', HTTP_HOST='localhost',
                     REMOTE_ADDR='127.0.0.1', SERVER_NAME='localhost', SERVER_PORT='443', HTTPS='on',
                     CONTENT_LENGTH=str(len(body)), CONTENT_TYPE='application/json',
                     HTTP_X_MANAGER3_READ='1', HTTP_SEC_FETCH_SITE='same-origin')
    params = b''.join(size(len(k))+size(len(v))+k.encode()+v.encode() for k,v in variables.items())
    request = frame(1,struct.pack('!HB5x',1,0))+frame(4,params)+frame(4,b'')
    if body:
        request += frame(5,body)
    request += frame(5,b'')
    out = bytearray()
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
        conn.settimeout(2)
        conn.connect(str(endpoint))
        conn.sendall(request)
        with conn.makefile('rb') as reader:
            for _ in range(256):
                v,kind,rid,length,pad,_ = struct.unpack('!BBHHBB', reader.read(8))
                require(v == 1 and rid == 1 and kind in (3,6))
                data = reader.read(length)
                require(len(data) == length and len(reader.read(pad)) == pad)
                if kind == 3:
                    require(len(data) == 8 and data[:5] == bytes(5))
                    break
                out.extend(data)
                require(len(out) <= 1052672)
            else:
                require(False)
    head, sep, payload = bytes(out).partition(b'\r\n\r\n')
    headers = head.lower().split(b'\r\n')
    require(sep and b'cache-control: no-store' in headers
            and not any(h.startswith(b'set-cookie:') for h in headers))
    status = [int(h.split()[1]) for h in headers if h.startswith(b'status:')]
    return (status or [200])[0], headers, payload


def trial(private, app):
    global stage
    import base64
    import shutil
    import signal
    import tempfile

    require(os.geteuid() != 0 and private.resolve(strict=True) == private
            and private.stat().st_uid == os.geteuid() and not private.stat().st_mode & 0o077)
    os.umask(0o077)
    search = '/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin'
    binary = None
    for suffix in ('8.5','8.4','8.3','8.2',''):
        exe = shutil.which('php-fpm'+suffix, path=search)
        if exe is None:
            continue
        version = subprocess.check_output([exe,'-n','-v'],stdin=subprocess.DEVNULL,
                                          stderr=subprocess.DEVNULL,timeout=3)
        if re.match(rb'PHP 8\.[2345]\.[0-9]+',version):
            binary = exe
            break
    timer = shutil.which('timeout',path=search)
    require(binary and timer)
    # Optional installed module in a child process only. Never modify php.ini.
    def available(exe):
        result = subprocess.run([exe,'-n','-d','extension=pdo','-d','extension=pdo_sqlite','-m'],
                                cwd='/',stdin=subprocess.DEVNULL,stdout=subprocess.PIPE,
                                stderr=subprocess.DEVNULL,timeout=4)
        return result.returncode == 0 and b'pdo_sqlite' in result.stdout.splitlines()
    cli_sqlite, fpm_sqlite = available('php'), available(binary)
    stage = 31
    manifest = MANIFEST.encode()
    require(sha256(manifest).hexdigest() == DIGEST)
    files = json.loads(manifest)['files']
    with tempfile.TemporaryDirectory(prefix='m3-',dir=str(private)) as tmp:
        root = Path(tmp)
        require(root.resolve(strict=True) == root and re.fullmatch(r'[A-Za-z0-9._/-]+', tmp)
                and stat.S_IMODE(root.stat().st_mode) == 0o700)
        def emit(path, content):
            with path.open('xb') as f:
                f.write(content)
            path.chmod(0o400)

        directory = root / 'bundle'
        directory.mkdir(mode=0o700)
        emit(directory/'runtime.json',manifest)
        for name, digest in files.items():
            if name == 'workspace.php':
                src = app/'manager3'/name
            elif name == 'Manager3ReadPortV1.php':
                src = app/'services'/name
            elif name.endswith('.php'):
                src = private/'manager3-server'/'releases'/SERVER/name
            else:
                src = private/'manager3-ui-releases'/UI/name
            require(src.resolve(strict=True) == src and src.is_file() and src.stat().st_size <= 1048576)
            content = src.read_bytes()
            require(sha256(content).hexdigest() == digest)
            emit(directory/name,content)
        for name, digest in HOST_PINS.items():
            content = base64.b64decode(HOST_FILES[name],validate=True)
            require(sha256(content).hexdigest() == digest)
            emit(root/name,content)
        stage = 32
        entry = root/'index.php'
        emit(entry,("""<?php
if (PHP_SAPI !== 'fpm-fcgi' || ini_get('open_basedir') !== __DIR__
    || session_status() === PHP_SESSION_ACTIVE || !empty($_COOKIE)) exit;
require __DIR__.'/Runtime.php';
Manager3Runtime::servePrivate(__DIR__.'/bundle','"""+DIGEST+"""',__DIR__.'/absent.sqlite');
""").encode())
        endpoint = root/'s'
        config = root/'pool.conf'
        require(len(str(endpoint)) < 104)
        emit(config, f"""[global]
daemonize = no
error_log = {root}/trial.log
[manager3]
listen = {endpoint}
listen.mode = 0600
pm = static
pm.max_children = 1
request_terminate_timeout = 3s
chdir = {root}
clear_env = yes
security.limit_extensions = .php
php_admin_value[open_basedir] = {root}
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = off
php_admin_flag[allow_url_fopen] = off
php_admin_flag[session.auto_start] = off
php_admin_value[disable_functions] = exec,system,passthru,shell_exec,proc_open,popen,pcntl_exec
""".encode())
        # External lifetime bound also applies on lost SSH or parent termination.
        process = subprocess.Popen([timer,'-k','2s','16s',binary,'-n','-F','-y',str(config)],
                                   cwd=tmp, env={'PATH':search}, stdin=subprocess.DEVNULL,
                                   stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            deadline = time.monotonic()+4
            while not endpoint.exists():
                require(process.poll() is None and time.monotonic() < deadline)
                time.sleep(.05)
            require(endpoint.lstat().st_mode == stat.S_IFSOCK | 0o600)
            stage = 33
            for name,digest in files.items():
                if name.endswith('.php'):
                    continue
                url = '/manager3/static/'+digest+'/'+name
                code, headers, payload = exchange(endpoint,entry,url,'GET',b'')
                require(code == 200 and sha256(payload).hexdigest() == digest)
            code, headers, payload = exchange(endpoint,entry,'/manager/manager3-preview.php','GET',b'')
            require(code == 302 and b'location: /manager/' in headers and not payload)
            code, headers, payload = exchange(endpoint,entry,'/manager/manager3-read.php','POST',b'{"action":"session"}')
            require(code == 401 and json.loads(payload) == {'ok':False,'error':'unavailable'}
                    and b'x-manager3-server: '+SERVER.encode() in headers and process.poll() is None)
        finally:
            if process.poll() is None:
                process.send_signal(signal.SIGTERM)
            process.wait(timeout=20)
        stage = 35
        require(process.returncode in (0, -signal.SIGTERM, 143) and not os.path.lexists(endpoint)
                and not (root/'absent.sqlite').exists())
    require(not os.path.lexists(tmp))
    return dict(private_pool=True, assets=True, page_denied=True, api_denied=True, stopped=True, cleaned=True,
                cli_sqlite=cli_sqlite, fpm_sqlite=fpm_sqlite)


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
