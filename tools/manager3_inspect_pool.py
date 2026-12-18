"""Temporary private Manager3 pool, with no access to production sessions or business data."""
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
        result = trial(private)
        stage = 34
        require(observe() == before)
    require(_expected(app, APP) == expected and checkout() == original)
    return dict(schema=SCHEMA, phase='stopped', app=APP, ui=UI, server=SERVER,
                capabilities=result, perform_actions=False)


DIGEST = '6e359f7db5f27156acb2f539cb3a072ebd4af6fc9a103faf295b8177c5d89b5e'
KIT_DIGEST = '64440a435705c16ee2c3db747d249f88302029a9177fa3a4459daa38a9cb05d9'
SIGNER_DIGEST = '78d3f53621df7a60cb67ebf25509129bcd59debfb00296a6e2b82b6118372771'
INVENTORY = ['reader/ReadStore.php', 'reader/Runtime.php', 'reader/ViewerFile.php', 'reader/bundle/Manager3ReadHttp.php', 'reader/bundle/Manager3ReadPortV1.php', 'reader/bundle/Manager3ReadV1.php', 'reader/bundle/manager3.css', 'reader/bundle/manager3.js', 'reader/bundle/reader.css', 'reader/bundle/reader.js', 'reader/bundle/runtime.json', 'reader/bundle/workspace.php', 'reader/index.php', 'writer/Manager3ReadV1.php', 'writer/Receiver.php', 'writer/Sync.php', 'writer/ViewerFile.php']

def exchange(endpoint, entry, uri, method, body, cookie='', binding='', prior=''):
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
    if prior:
        variables['HTTP_X_MANAGER3_TRANSCRIPT'] = prior
    if cookie:
        variables['HTTP_COOKIE'] = cookie
    if binding:
        variables['HTTP_X_MANAGER3_BINDING'] = binding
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


def exercise(root, endpoint, entry, timer):
    global stage
    import base64
    import selectors
    writer = root/'writer'
    state = root/'reader'/'state'
    issuer = root/'issuer'
    common = [timer,'-k','1s','3s','php','-d','auto_prepend_file=','-d','auto_append_file=',
              '-d','display_errors=0','-d','log_errors=0','-d','allow_url_fopen=0']
    child = dict(cwd=str(writer),stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,timeout=5)
    options = common + ['-d','open_basedir='+str(writer)+':'+str(state)]
    stage = 36
    with subprocess.Popen([timer,'-k','1s','11s']+common[4:]+['-d','open_basedir='+str(issuer),'sync.php'],
            cwd=str(issuer), stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL) as signer:
        def signed(mode=None, **kw):
            if mode:
                signer.stdin.write(json.dumps(dict(mode=mode,**kw)).encode()+b'\n')
                signer.stdin.flush()
            with selectors.DefaultSelector() as selector:
                selector.register(signer.stdout,selectors.EVENT_READ)
                require(selector.select(2))
                return base64.b64decode(signer.stdout.readline(8192).strip(),validate=True)
        keys = signed()
        require(len(keys) == 64 and keys[:32] != keys[32:])
        with (writer/'authorities.pub').open('xb') as f:
            f.write(keys)
        (writer/'authorities.pub').chmod(0o400)
        with (writer/'pilot.json').open('xb') as f:
            f.write(json.dumps(dict(actor=7,role='manager',until=int(time.time())+180),separators=(',',':')).encode())
        (writer/'pilot.json').chmod(0o400)
        provision = """umask(0077);
require 'Sync.php';
$keys = file_get_contents('authorities.pub');
$s = new Manager3Sync(dirname(getcwd()).'/reader/state',substr($keys,0,32),substr($keys,32));
$s->enroll(7);"""
        require(subprocess.run(options+['-r',provision],input=b'',check=True,**child).stdout == b'')
        def receive(cmd, wire, denied=False):
            response = subprocess.run(options+['Receiver.php',cmd],input=wire,**child)
            require(response.returncode == (1 if denied else 0))
            if denied:
                require(response.stdout == b'')
            elif cmd == 'login':
                require(re.fullmatch(rb'[a-f0-9]{128}\n',response.stdout))
                return response.stdout.strip()
            else:
                require(response.stdout == b'ok\n')
        message = signed('view')
        receive('view',signed('view',actor=8),True)
        receive('view',message)
        receive('expire',b'')
        login = signed('login')
        token = receive('login',login)
        receive('login',login,True)
        stage = 37
        cookie = '__Host-manager3='+token.decode('ascii')
        code, _, page = exchange(endpoint,entry,'/manager/manager3-preview.php','GET',b'',cookie)
        require(code == 200 and page.count(b'/manager3/static/') >= 4 and token not in page)
        def post(data,binding='',expected=200,prior=''):
            code,headers,raw = exchange(endpoint,entry,'/manager/manager3-read.php','POST',
                json.dumps(data,separators=(',',':')).encode(),cookie,binding,prior)
            require(code == expected and b'x-manager3-server: '+SERVER.encode() in headers and token not in raw)
            if code == 200 and data['action'] == 'attachment':
                require(raw == b'Synthetic file')
                return
            value = json.loads(raw)
            if code != 200:
                require(value == {'ok':False,'error':'unavailable'})
            if data['action']=='conversation' and not prior and code == 200:
                tag, = [h.split(b': ',1)[1] for h in headers if h.startswith(b'x-manager3-transcript: ')]
                require(re.fullmatch(rb'[a-f0-9]{64}',tag))
                return value,tag.decode()
            return value
        proof = post(dict(action='session'))
        require(proof['ok'] is True and proof['actorId'] == 7 and
                all(re.fullmatch('[a-f0-9]{64}',proof[k]) for k in ('csrf','binding')))
        binding = proof['binding']
        inbox = dict(action='inbox',csrf=proof['csrf'])
        require(post(inbox,binding)['conversations'][0]['id'] == 9)
        detail = dict(action='conversation',csrf=proof['csrf'],conversation_id=9)
        conversation, tag = post(detail,binding)
        require(conversation['conversation']['display_name'] == 'Synthetic')
        require(post(detail,binding,prior=tag)['same_transcript'] is True)
        stage = 38
        media = dict(detail,action='attachment',message_id=11,attachment=0,revision='b'*64)
        post(media,binding)
        receive('view',signed('empty',seq=2))
        require(post(inbox,binding)['conversations']==[])
        post(media,binding,403)
        receive('view',signed('view',seq=3))
        post(media,binding)
        stage = 39
        receive('view',signed('revoke',seq=4))
        receive('view',message,True)
        receive('login',signed('login'),True)
        for data in (dict(action='session'),inbox,detail,media):
            post(data,'' if data['action']=='session' else binding,403)
        post(detail,binding,403,prior=tag)
        code,_,page = exchange(endpoint,entry,'/manager/manager3-preview.php','GET',b'',cookie)
        require(code == 302 and not page)
        stage = 40
        receive('view',signed('view',seq=5,generation=2,ttl=2))
        token = receive('login',signed('login',generation=2))
        cookie = '__Host-manager3='+token.decode('ascii')
        require(post(dict(action='session'))['ok'] is True)
        time.sleep(2.1)
        post(dict(action='session'),expected=403)
        receive('expire',b'')
        local = state/(token[:64].decode('ascii')+'.view')
        header,body = local.read_bytes().split(b'\n')
        record = json.loads(header[65:])
        require(record['sequence']==5 and record['generation']==2 and record['role']=='revoked'
                and record['deadline']==0 and not record['sessions'] and not record['consumed']
                and body==b'[[],[]]')
        receive('view',signed('view',seq=6,generation=2),True)
        require(signer.communicate(timeout=3)[0] == b'' and signer.returncode == 0)


def trial(private):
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
    stage = 31
    from io import BytesIO
    from zipfile import ZipFile, ZIP_STORED
    packet = base64.b64decode(KIT,validate=True)
    require(sha256(packet).hexdigest()==KIT_DIGEST)
    with tempfile.TemporaryDirectory(prefix='m3-',dir=str(private)) as tmp:
        root = Path(tmp)
        require(root.resolve(strict=True) == root and re.fullmatch(r'[A-Za-z0-9._/-]+', tmp)
                and stat.S_IMODE(root.stat().st_mode) == 0o700)
        def emit(path, content):
            with path.open('xb') as f:
                f.write(content)
            path.chmod(0o400)

        reader = root/'reader'
        for name in ('reader','reader/state','reader/bundle','writer','issuer'):
            (root/name).mkdir(mode=0o700)
        with ZipFile(BytesIO(packet)) as archive:
            require(archive.namelist()==sorted(INVENTORY) and not archive.comment)
            for info in archive.infolist():
                require(info.filename == info.orig_filename and info.compress_type == ZIP_STORED
                        and 0 < info.file_size == info.compress_size <= 1048576
                        and not (info.flag_bits or info.extra or info.comment)
                        and info.external_attr == 0o100400 << 16)
                emit(root/info.filename,archive.read(info))
        manifest = (reader/'bundle'/'runtime.json').read_bytes()
        require(sha256(manifest).hexdigest()==DIGEST)
        files = json.loads(manifest)['files']
        signer = base64.b64decode(SIGNER,validate=True)
        require(sha256(signer).hexdigest()==SIGNER_DIGEST)
        emit(root/'issuer'/'sync.php',signer)
        stage = 32
        entry = reader/'index.php'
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
chdir = {reader}
clear_env = yes
security.limit_extensions = .php
php_admin_value[open_basedir] = {reader}
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = off
php_admin_flag[allow_url_fopen] = off
php_admin_flag[session.auto_start] = off
php_admin_value[disable_functions] = exec,system,passthru,shell_exec,proc_open,popen,pcntl_exec
""".encode())
        # External lifetime bound also applies on lost SSH or parent termination.
        process = subprocess.Popen([timer,'-k','2s','16s',binary,'-n','-d','extension=fileinfo','-F','-y',str(config)],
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
            exercise(root, endpoint, entry, timer)
            require(process.poll() is None)
        finally:
            if process.poll() is None:
                process.send_signal(signal.SIGTERM)
            process.wait(timeout=20)
        stage = 35
        require(process.returncode in (0, -signal.SIGTERM, 143) and not os.path.lexists(endpoint))
    require(not os.path.lexists(tmp))
    return dict(private_pool=True, assets=True, page_denied=True, api_denied=True, stopped=True, cleaned=True,
                signed_login=True, signed_view=True, revoked=True, media=True, conditional=True, refreshed=True, replay_denied=True, expiry_cleanup=True)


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
