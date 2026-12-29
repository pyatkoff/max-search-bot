"""Check the Direct site PHP runtime with one temporary no-credential handler."""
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
    output['status'] = 'observed'
    output['existing_endpoint'] = os.path.lexists(ROOT / 'direct-connect.php')
    output['other_web_roots'] = [p for p in ['public','htdocs','web','public_html'] if (ROOT/p).is_dir()]
    output['site_rules'] = (ROOT / '.htaccess').is_file()
    marker = os.urandom(16).hex()
    script = """<?php
    ini_set('display_errors','0');
    header('Cache-Control: no-store');
    header('Content-Type: application/json');
    $dir=dirname(__DIR__,2);
    echo json_encode(array('nonce'=>'MARK', 'version'=>PHP_VERSION_ID,
        'https'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off',
        'proxy_https'=>isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO']==='https',
        'curl'=>function_exists('curl_init'), 'crypto'=>function_exists('hash_hmac'),
        'writable'=>@is_writable($dir), 'readable'=>@is_readable($dir),
        'own'=>function_exists('posix_geteuid') ? @fileowner($dir)===posix_geteuid() : null,
        'link'=>function_exists('link'), 'is_root'=>realpath($_SERVER['DOCUMENT_ROOT'])===__DIR__));
    """.replace('MARK',marker)
    dest = ROOT / ('direct-connect-check-'+os.urandom(12).hex()+'.php')
    with dest.open('xb') as f:
        saved = os.fstat(f.fileno())
        f.write(script.encode())
        os.fchmod(f.fileno(),0o644)
    try:
        try:
            opener = urllib.request.build_opener(NoRedirect())
            with opener.open('https://d.anytoour.ru/'+dest.name,timeout=10) as r:
                output['http'] = r.getcode()
                buf = r.read(4096)
                if buf.startswith(b'<?php'):
                    output['runtime']='STATIC'
                elif (v:=json.loads(buf)).get('nonce')==marker:
                    output['runtime']='PHP'
                    output['capabilities']={k:x for k,x in v.items() if type(x) in (bool,int,type(None))}
        except urllib.error.HTTPError as e:
            output['http']=e.code
        except Exception as e:
            output['error_type']=type(e).__name__
    finally:
        if os.path.samestat(saved,dest.lstat()):
            dest.unlink()
            output['removed']=True


if __name__ == '__main__':
    logging.disable(logging.CRITICAL)
    output = {}
    try:
        load_local_config(output)
    except Stop as exc:
        output = {'status': str(exc)}
    except Exception:
        output = {'status': 'METADATA_UNAVAILABLE'}
    print(json.dumps(output))
