"""Install just the separately authorized web entry and short-lived private connection ticket."""
import secrets, hashlib, urllib.parse, stat, time
import json
import logging
import os
from pathlib import Path
import re
import signal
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
    if hashlib.sha256(cid.encode()).hexdigest() != AUTH_INPUT.get('app_hash'):
        raise Stop('APPLICATION_CHANGED')
    if not re.fullmatch('[a-zA-Z0-9.-]{3,48}',AUTH_INPUT.get('login','')):
        raise Stop('INVALID_PROFILE')
    if not re.fullmatch('[a-f0-9]{64}', AUTH_INPUT.get('invite_hash','')):
        raise Stop('INVALID_HASH')
    if base != Path('/var/www/anytoour/data') or base.stat().st_mode & 0o022:
        raise Stop('INSECURE_PARENT')
    if envfile.stat().st_mode & 0o077:
        raise Stop('APPLICATION_CONFIG_PERMISSIONS')
    return cid


def directory(path, made):
    if not os.path.lexists(path):
        path.mkdir(mode=0o700)
        made.append((path,path.lstat()))
    st = path.lstat()
    if not stat.S_ISDIR(st.st_mode) or st.st_uid!=os.geteuid() or stat.S_IMODE(st.st_mode)!=0o700:
        raise Stop('INSECURE_DIRECTORY')


def create(path, data, made, mode=0o600):
    with path.open('xb') as f:
        made.append((path,os.fstat(f.fileno())))
        f.write(data)
        f.flush()
        os.fchmod(f.fileno(),mode)
        os.fsync(f.fileno())
    if path.read_bytes()!=data or stat.S_IMODE(path.stat().st_mode)!=mode:
        raise Stop('READBACK_FAILED')


def verify_public(output):
    opener=urllib.request.build_opener(NoRedirect())
    uri='https://d.anytoour.ru/direct-connect.php'
    with opener.open(uri,timeout=12) as res:
        data=res.read(64000)
        if res.status!=200 or b'<!doctype html>' not in data or b'<?php' in data or b'X-Direct-Connect' not in data:
            raise Stop('WEB_ENTRY_FAILED')
        if not res.headers.get('Content-Security-Policy') or 'no-store' not in res.headers.get('Cache-Control',''):
            raise Stop('WEB_HEADERS_FAILED')
        output['web_get']=res.status
    headers={'Origin':'https://d.anytoour.ru','Content-Type':'application/json','X-Direct-Connect':'1'}
    body=json.dumps({'action':'start','invite':'x'*43}).encode()
    try:
        opener.open(urllib.request.Request(uri,data=body,headers=headers),timeout=10)
    except urllib.error.HTTPError as error:
        output['invalid_request_http']=error.code
        if error.code==403 and json.loads(error.read(256)).get('error')=='invalid_invite':
            output['denied_invalid_invite']=True
            return
    raise Stop('PUBLIC_GUARD_FAILED')


def install(out, made):
    app=load_local_config(out)
    private=ROOT.parents[1]/'.anytour-direct-profiles'
    conn=private/'connect'
    dest=ROOT/'direct-connect.php'
    login=AUTH_INPUT['login']
    profile=private/(login.lower().replace('.','-')+'.json')
    if any(os.path.lexists(path) for path in (dest,conn,profile)):
        raise Stop('EXISTING_FILE_NOT_REPLACED')
    if set(ASSETS)!=set(PINS):
        raise Stop('ASSET_MISSING')
    for name,pin in PINS.items():
        if hashlib.sha256(ASSETS[name]).hexdigest()!=pin:
            raise Stop('ASSET_CHANGED')
    cfg={'id':secrets.token_hex(16),'login':login,'client_id':app,'expires':int(time.time())+86400,
         'invite_hash':AUTH_INPUT['invite_hash']}
    directory(private,made)
    directory(conn,made)
    for name in ['handle.php','page.html']:
        create(conn/name,ASSETS[name],made)
    create(conn/'pkce',secrets.token_urlsafe(48).encode(),made)
    create(conn/'ticket.json',json.dumps(cfg).encode(),made)
    create(conn/'attempts',b'',made)
    temp=conn/'entry.php'
    create(temp,ASSETS['gate.php'],made,0o644)
    os.link(temp,dest,follow_symlinks=False)
    made.append((dest,dest.lstat()))
    temp.unlink()
    if dest.read_bytes()!=ASSETS['gate.php']:
        raise Stop('GATEWAY_MISMATCH')
    verify_public(out)
    out.update(status='installed',expires=cfg['expires'],profile_exists=os.path.lexists(profile))


def rollback(made):
    ok=True
    for p,saved in reversed(made):
        try:
            if not os.path.lexists(p):
                continue
            if not os.path.samestat(saved,p.lstat()):
                ok=False
                continue
            if stat.S_ISDIR(saved.st_mode):
                p.rmdir()
            else:
                p.unlink()
        except OSError:
            ok=False
    return ok


if __name__=='__main__':
    os.umask(0o077)
    logging.disable(logging.CRITICAL)
    output={'selector':AUTH_INPUT['selector']}
    made=[]
    try:
        install(output,made)
    except Exception as exc:
        output['status']=str(exc) if isinstance(exc,Stop) else type(exc).__name__
        output['rolled_back']=rollback(made)
    print(json.dumps(output))
