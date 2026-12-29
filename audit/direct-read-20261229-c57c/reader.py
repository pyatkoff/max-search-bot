"""Refresh the existing connection diagnostics, keeping credentials and invitation intact."""
import hashlib, stat, fcntl, tempfile
import json
import logging
import os
from pathlib import Path
import re
import subprocess
import urllib.error
import urllib.request

ROOT = Path('/var/www/anytoour/data/www/d.anytoour.ru')
PINS = {"gate.php": "304c6a5c77a04c1e831dc997de3858e5e8a01def328d8824a52ffcc553e94736", "handle.php": "ace14bb4db81bebdb754e90bfb173aa4dd931fe2adae5b3184a1b3b263fa4a15", "page.html": "b388e5feb527182a5754bf675fa9088c7c65e144419a9aaae4bb2b0173c88ec2"}

class Stop(Exception):
    """Only fixed local error codes may cross this boundary."""


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def load_local_config(output):
    from dotenv import dotenv_values
    if Path.cwd() != ROOT or ROOT.resolve() != ROOT:
        raise Stop('EXACT_DIRECTORY_REQUIRED')
    envfile = ROOT / '.env'
    if envfile.is_symlink() or not envfile.is_file() or envfile.stat().st_size > 65536:
        raise Stop('LOCAL_ENV_NOT_CONFIRMED')
    safe_env = {'PATH': '/usr/local/bin:/usr/bin:/bin', 'HOME': os.environ.get('HOME', '/'),
                'GIT_OPTIONAL_LOCKS': '0', 'GIT_TERMINAL_PROMPT': '0',
                'GIT_CONFIG_NOSYSTEM': '1', 'GIT_CONFIG_GLOBAL': '/dev/null'}

    def git(*args):
        process = subprocess.run(['git', '--no-optional-locks', '-c', 'core.fsmonitor=false',
            '-c', 'core.hooksPath=/dev/null', '-C', str(ROOT), *args],
            capture_output=True, text=True, timeout=10, env=safe_env)
        if process.returncode or len(process.stdout) > 4096:
            raise Stop('PROJECT_IDENTITY_CHECK_FAILED')
        return process.stdout.strip()

    if git('rev-parse', '--show-toplevel') != str(ROOT):
        raise Stop('PROJECT_IDENTITY_MISMATCH')
    if git('config', '--get', 'remote.origin.url') not in (
        'git@github.com:pyatkoff/yandex-direct-autopilot.git',
        'https://github.com/pyatkoff/yandex-direct-autopilot.git',
        'https://github.com/pyatkoff/yandex-direct-autopilot'):
        raise Stop('PROJECT_IDENTITY_MISMATCH')
    sha = git('rev-parse', 'HEAD')
    if not re.fullmatch('[0-9a-f]{40}', sha):
        raise Stop('INVALID_INSTALLED_REVISION')
    output['installed_sha'] = sha
    cfg = dotenv_values(envfile, interpolate=False)

    def conf(key, default=''):
        return os.environ.get(key, cfg.get(key, default))

    if str(conf('READ_ONLY')).lower() != 'true':
        raise Stop('READ_ONLY_NOT_TRUE')
    if str(conf('YANDEX_DIRECT_SANDBOX', 'false')).lower() not in ('false', '0'):
        raise Stop('SANDBOX_ENABLED')
    token = conf('YANDEX_OAUTH_TOKEN')
    if not isinstance(token, str) or not re.fullmatch(r'[!-~]+', token):
        raise Stop('LOCAL_TOKEN_MISSING_OR_INVALID')
    base = ROOT.parents[1]
    if Path.home() != base or base.resolve() != base or base.stat().st_uid != os.geteuid():
        raise Stop('UNEXPECTED_BASE')
    if not os.access(ROOT, os.W_OK) or ROOT.stat().st_uid != os.geteuid():
        raise Stop('ROOT_NOT_WRITABLE')
    cid = conf('YANDEX_CLIENT_ID') or ''
    if not re.fullmatch('[a-fA-F0-9]{32}',cid) or cid == token:
        raise Stop('INVALID_APPLICATION')
    if base != Path('/var/www/anytoour/data') or base.stat().st_mode & 0o022 or envfile.stat().st_mode & 0o077:
        raise Stop('INSECURE_PARENT')
    return cid, token


NEW = {'handle.php': 'a93fd03cb417e64730568ee4cc8f4478d519898623f2d137e8efb3a17c70473c',
       'page.html': '7843f9ff2eda567b0d483106da855e5680db56c3b036f43b9aa63505f07161e0'}


def check(path, mode=0o600, directory=False):
    st = path.lstat()
    valid = stat.S_ISDIR(st.st_mode) if directory else (stat.S_ISREG(st.st_mode) and st.st_nlink == 1)
    if not valid or stat.S_IMODE(st.st_mode) != mode or st.st_uid != os.geteuid() or path.resolve() != path:
        raise Stop('UNEXPECTED_PERMISSIONS')


def digest(data):
    return hashlib.sha256(data).hexdigest()


def replace(path, expected, data):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as f:
        temp = Path(f.name)
        try:
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
            check(temp)
            check(path)
            if temp.read_bytes() != data or path.read_bytes() != expected:
                raise Stop('CHANGED_ON_DISK')
            os.replace(temp, path)
        finally:
            temp.unlink(missing_ok=True)


def control(token):
    # The original profile only. No campaign operations, redirects or raw responses.
    body = json.dumps({'method': 'get', 'params': {'FieldNames': [
        'ClientId', 'Login', 'Type', 'Archived', 'Grants', 'Representatives']}}).encode()
    req = urllib.request.Request('https://api.direct.yandex.com/json/v5/clients', data=body, headers={
        'Content-Type': 'application/json; charset=utf-8', 'Accept-Language': 'ru',
        'Accept': 'application/json', 'Authorization': 'Bearer ' + token})
    try:
        try:
            res = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect()).open(req, timeout=12)
        except urllib.error.HTTPError as ex:
            res = ex
        with res:
            data = json.loads(res.read(524288))
            if 'error' in data:
                code = data['error']['error_code']
                return {'http': res.status, 'code': code if type(code) is int else None}
            [row] = data['result']['Clients']
            return {'http': res.status, 'login': bool(row.get('Login')),
                    'id_format': type(row.get('ClientId')).__name__,
                    'recognized': row.get('Type') in ['CLIENT','SUBCLIENT','AGENCY'],
                    'active': row.get('Archived') != 'YES'}
    except Exception:
        return {'result': 'inconclusive'}


def update(out):
    app, token = load_local_config(out)
    private = ROOT.parents[1] / '.anytour-direct-profiles'
    conn = private / 'connect'
    entry = ROOT / 'direct-connect.php'
    check(private, 0o700, True)
    check(conn, 0o700, True)
    check(entry, 0o644)
    if digest(entry.read_bytes()) != PINS['gate.php']:
        raise Stop('ENTRY_CHANGED')
    if set(ASSETS) != set(NEW) or any(digest(ASSETS[n]) != NEW[n] for n in NEW):
        raise Stop('ASSET_MISMATCH')
    check(conn / 'attempts')
    with (conn / 'attempts').open('rb') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        check(conn / 'ticket.json')
        ticket = json.loads((conn / 'ticket.json').read_bytes())
        if ticket['client_id'] != app or not re.fullmatch('[a-zA-Z0-9.-]{3,48}', ticket['login']):
            raise Stop('APP_OR_TICKET_CHANGED')
        profile = private / (ticket['login'].lower().replace('.', '-') + '.json')
        if os.path.lexists(profile):
            raise Stop('ALREADY_CONNECTED')
        check(conn / 'pkce')
        out['attempts'] = os.fstat(lock.fileno()).st_size // 65
        old = {}
        for n in NEW:
            check(conn / n)
            old[n] = (conn / n).read_bytes()
            if digest(old[n]) != PINS[n]:
                raise Stop('SOURCE_CHANGED')
        done = []
        try:
            for n in NEW:
                replace(conn / n, old[n], ASSETS[n])
                done.append(n)
            for n in NEW:
                check(conn / n)
                if (conn / n).read_bytes() != ASSETS[n]:
                    raise Stop('READBACK_FAILED')
        except Exception:
            for n in reversed(done):
                replace(conn / n, ASSETS[n], old[n])
            raise
        out['status'] = 'updated'
    out['original_profile_control'] = control(token)


if __name__ == '__main__':
    os.umask(0o077)
    logging.disable(logging.CRITICAL)
    output = {}
    try:
        update(output)
    except Stop as exc:
        output = {'status': str(exc)}
    except Exception as exc:
        output = {'status': 'UPDATE_CHECK_FAILED', 'kind': type(exc).__name__}
    print(json.dumps(output))
