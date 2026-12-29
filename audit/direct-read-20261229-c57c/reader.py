"""Check only the private storage boundary for an extra Direct profile."""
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
    import platform, shutil, sys, stat
    base = ROOT.parents[1]
    if Path.home()!=base or base.resolve()!=base or base.stat().st_uid!=os.geteuid() or base.stat().st_mode & 0o022:
        raise Stop('HOME_MISMATCH')
    output.update(arch=platform.machine(), libc=platform.libc_ver(), python=platform.python_version(),
                  free_mb=shutil.disk_usage(base).free//1048576, root_user=os.geteuid()==0,
                  node=shutil.which("node"), sqlite=shutil.which("sqlite3"), tar=shutil.which("tar"),
                  quota=bool(shutil.which("quota")), py_exec=sys.executable)
    if output['node']:
        p=subprocess.run([output['node'],'--version'],cwd=base,env=safe_env,capture_output=True,timeout=4)
        if p.returncode==0 and re.fullmatch(rb'v[0-9.]+\s*',p.stdout):
            output['node_version']=p.stdout.decode().strip()
    output['paths']={}
    for rel in ('.anytour-direct-profiles','.anytour-direct-profiles/connect/ticket.json',
                '.local','.local/bin','.local/share','.local/share/ohmy-seo-direct',
                '.agents','.agents/skills','.agents/skills/ohmy-seo-mcp','.agents/skills/yandex-direct',
                '.agents/skills/direct-operator','.codex','.codex/skills','.codex/config.toml','.ohmy-seo'):
        path=base/rel
        if os.path.lexists(path):
            st=path.lstat()
            output['paths'][rel]=[path.resolve()==path,st.st_uid==os.geteuid(),oct(stat.S_IMODE(st.st_mode))]
    output['status']='ready'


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
