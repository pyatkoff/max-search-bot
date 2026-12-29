"""Read only integration capabilities and the public application identifier."""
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
    cid = conf('YANDEX_CLIENT_ID') or ''
    secret_names = ('YANDEX_CLIENT_SECRET', 'YANDEX_OAUTH_CLIENT_SECRET', 'YANDEX_APP_SECRET')
    safe_id = (isinstance(cid, str) and re.fullmatch('[a-fA-F0-9]{32}', cid)
               and cid != token and all(cid != conf(n) for n in secret_names))
    output['public_id'] = cid if safe_id else None
    output['app_id_configured'] = bool(cid)
    output['app_secret_configured'] = any(bool(conf(n)) for n in secret_names)
    output['other_direct_profiles'] = sum(1 for name in set(cfg) | set(os.environ)
        if name != 'YANDEX_OAUTH_TOKEN' and
        re.fullmatch(r'(?:YANDEX|DIRECT|YA_DIRECT)_[A-Z0-9_]*TOKEN[A-Z0-9_]*', name)
        and bool(conf(name)))
    output['oauth_callback_configured'] = any(bool(conf(n)) for n in
        ('YANDEX_REDIRECT_URI', 'YANDEX_OAUTH_REDIRECT_URI', 'YANDEX_OAUTH_CALLBACK_URL'))
    output['has_server_auth_helpers'] = any(
        p.is_file() for p in (ROOT / 'tools').glob('*oauth*'))
    home = Path.home()
    output['private_config_possible'] = (home.is_absolute() and home.is_dir()
        and home.resolve() == home and home.stat().st_uid == os.geteuid()
        and home != ROOT and not str(home).startswith(str(ROOT)+'/')
        and not '/www/' in str(home) and os.access(home, os.W_OK))
    output['status'] = 'observed'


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
