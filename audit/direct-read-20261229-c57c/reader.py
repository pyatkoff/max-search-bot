"""Read Campaigns.get on the Direct host. The runner supplies CLIENT_LOGIN."""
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
URL = 'https://api.direct.yandex.com/json/v501/campaigns'
FIELDS = ['Id', 'Name', 'Status', 'State']
LIMIT = 1000
MAX_BYTES = 2 * 1024 * 1024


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
    return token


def read_page(opener, output, token, offset):
    payload = {'method': 'get', 'params': {'SelectionCriteria': {}, 'FieldNames': FIELDS,
               'Page': {'Limit': LIMIT, 'Offset': offset}}}
    request = urllib.request.Request(URL, data=json.dumps(payload).encode('ascii'),
        headers={'Accept': 'application/json', 'Accept-Language': 'ru',
                 'Content-Type': 'application/json; charset=utf-8',
                 'Authorization': 'Bearer ' + token, 'Client-Login': output['client_login']},
        method='POST')
    output['http_status'] = None
    try:
        try:
            response = opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            status = output['http_status'] = response.getcode()
            if 300 <= status < 400:
                raise Stop('REDIRECT_REJECTED')
            raw = response.read(MAX_BYTES + 1)
            request_id = response.headers.get('RequestId')
    except OSError:
        raise Stop('HTTPS_READ_FAILED') from None
    if len(raw) > MAX_BYTES:
        raise Stop('RESPONSE_TOO_LARGE')
    try:
        body = json.loads(raw)
    except ValueError:
        raise Stop('NON_JSON_RESPONSE') from None
    if not isinstance(body, dict):
        raise Stop('INVALID_RESPONSE_SHAPE')
    if 'error' in body:
        error = body['error']
        if not isinstance(error, dict) or type(error.get('error_code')) not in (str, int):
            raise Stop('INVALID_ERROR_SHAPE')
        fields = {key: error.get(key) for key in ('error_code', 'error_string', 'error_detail')}
        fields['request_id'] = error.get('request_id') or request_id
        if any(value is not None and type(value) not in (int, str) for value in fields.values()):
            raise Stop('INVALID_ERROR_SHAPE')
        output.update(status='yandex_error', error=fields)
        return None
    if status != 200:
        raise Stop('HTTP_REQUEST_REJECTED')
    if not isinstance(body.get('result'), dict):
        raise Stop('INVALID_RESPONSE_SHAPE')
    return body['result']


def collect(output, token):
    opener = urllib.request.build_opener(NoRedirect())
    rows, seen, offset = [], set(), 0
    while True:
        result = read_page(opener, output, token, offset)
        if result is None:
            return
        page = result.get('Campaigns')
        if not isinstance(page, list) or len(page) > LIMIT:
            raise Stop('INVALID_CAMPAIGNS')
        for row in page:
            if (not isinstance(row, dict) or type(row.get('Id')) is not int or row['Id'] <= 0
                    or any(not isinstance(row.get(key), str) for key in FIELDS[1:])):
                raise Stop('INVALID_CAMPAIGN')
            if row['Id'] in seen:
                raise Stop('DUPLICATE_CAMPAIGN')
            seen.add(row['Id'])
            rows.append({key: row[key] for key in FIELDS})
        if 'LimitedBy' not in result:
            output.update(status='ok', campaigns=rows)
            return
        next_offset = result['LimitedBy']
        if type(next_offset) is not int or next_offset <= offset or not page:
            raise Stop('INVALID_PAGINATION')
        offset = next_offset


def timeout(*_):
    raise Stop('TIME_BUDGET')


def main():
    logging.disable(logging.CRITICAL)
    output = {'client_login': None, 'http_status': None, 'installed_sha': None}
    token = None
    signal.signal(signal.SIGALRM, timeout)
    signal.alarm(90)
    try:
        login = globals().get('CLIENT_LOGIN')
        if not isinstance(login, str) or not re.fullmatch(r'[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}', login):
            raise Stop('INVALID_LOGIN')
        output['client_login'] = login
        token = load_local_config(output)
        collect(output, token)
    except Stop as error:
        output.update(status='local_error', error=str(error))
    except Exception:
        output.update(status='local_error', error='LOCAL_READER_FAILED')
    finally:
        signal.alarm(0)
    if output['status'] != 'ok':
        output.pop('campaigns', None)
    # Sanitize decoded strings before JSON encoding, including echoed error text.
    def clean(value):
        if isinstance(value, str) and token:
            return value.replace(token, '[REDACTED]')
        if isinstance(value, dict):
            return {key: clean(item) for key, item in value.items()}
        if isinstance(value, list):
            return [clean(item) for item in value]
        return value

    print(json.dumps(clean(output), ensure_ascii=True, allow_nan=False, separators=(',', ':')))


if __name__ == '__main__':
    main()
