"""Read Campaigns.get on the Direct host. The runner supplies a private project selector."""
import stat
import time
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
BASE = 'https://api.direct.yandex.com/json/'
SERVICES = {'clients': 'v5/clients', 'agencyclients': 'v5/agencyclients', 'campaigns': 'v501/campaigns'}
FIELDS = ['Id', 'State', 'Type']
LIMIT = 1000
MAX_BYTES = 6 * 1024 * 1024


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
    base = ROOT.parents[1] / '.anytour-direct-profiles'
    def private(path, directory=False):
        st = path.lstat()
        if path.resolve() != path or st.st_uid != os.geteuid() or stat.S_IMODE(st.st_mode) != (0o700 if directory else 0o600):
            raise Stop('PROFILE_PERMISSIONS')
        if directory and stat.S_ISDIR(st.st_mode):
            return
        if directory or not stat.S_ISREG(st.st_mode) or st.st_nlink != 1 or st.st_size > 65536:
            raise Stop('PROFILE_FORMAT')
        return json.loads(path.read_bytes())
    private(base, True)
    private(base / 'connect', True)
    ticket = private(base / 'connect' / 'ticket.json')
    login = AUTH_INPUT['login']
    if (not re.fullmatch('[a-zA-Z0-9.-]{3,48}', login) or ticket['login'] != login
            or ticket['client_id'] != conf('YANDEX_CLIENT_ID') or ticket['invite_hash'] != AUTH_INPUT['invite_hash']):
        raise Stop('PROFILE_BINDING_CHANGED')
    label = login.lower().replace('.', '-')
    profile = private(base / (label + '.json'))
    if (profile['connection_id'] != ticket['id'] or profile['YANDEX_CLIENT_ID'] != ticket['client_id']
            or profile['YANDEX_DIRECT_CLIENT_LOGIN'].lower().replace('.', '-') != label
            or profile['expires_at'] <= time.time()):
        raise Stop('UNEXPECTED_PROFILE')
    output['privileges'] = {k:profile.get(k) for k in ('READ_ONLY','user_role','advertiser_edit_grant','ClientId')}
    token = profile['YANDEX_OAUTH_TOKEN']
    if not isinstance(token, str) or not re.fullmatch(r'[!-~]+', token):
        raise Stop('LOCAL_TOKEN_MISSING_OR_INVALID')
    return token


def page(opener, output, token, service, params, login=None):
    if service not in SERVICES or (service == 'agencyclients' and login):
        raise Stop('INVALID_CONTEXT')
    headers = {'Accept': 'application/json', 'Accept-Language': 'ru',
               'Content-Type': 'application/json; charset=utf-8', 'Authorization': 'Bearer ' + token}
    if login:
        if not re.fullmatch(r'[!-~]{1,255}', login):
            raise Stop('INVALID_API_LOGIN')
        headers['Client-Login'] = login
    data = json.dumps({'method': 'get', 'params': params}).encode('ascii')
    request = urllib.request.Request(BASE + SERVICES[service], data=data, headers=headers, method='POST')
    trace = {'service': service, 'client_login': login}
    output['requests'].append(trace)
    try:
        try:
            response = opener.open(request, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            status = trace['http_status'] = response.getcode()
            if 300 <= status < 400:
                raise Stop('REDIRECT_REJECTED')
            raw = response.read(MAX_BYTES + 1)
            request_id = trace['request_id'] = response.headers.get('RequestId')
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
        trace['error'] = fields
        return None
    if status != 200:
        raise Stop('HTTP_REQUEST_REJECTED')
    if not isinstance(body.get('result'), dict):
        raise Stop('INVALID_RESPONSE_SHAPE')
    return body['result']


def pages(opener, output, token, service, login=None):
    campaign = service == 'campaigns'
    bucket = 'Campaigns' if campaign else 'Clients'
    params = {'FieldNames': ['ClientId', 'Login', 'ClientInfo', 'Type', 'Archived', 'Representatives'],
              'OrganizationFieldNames': ['Name']}
    if service == 'clients':
        params['FieldNames'] += ['Grants', 'AvailableCampaignTypes']
    if campaign:
        params = {'FieldNames': FIELDS}
    items, seen, offset = [], set(), 0
    if service != 'clients':
        params['SelectionCriteria'] = {}
    while True:
        if service != 'clients':
            params['Page'] = {'Limit': LIMIT, 'Offset': offset}
        result = page(opener, output, token, service, params, login)
        if (result is None and service == 'clients' and
                str(output['requests'][-1].get('error', {}).get('error_code')) == '8000'):
            params = {'FieldNames': ['ClientId', 'Login', 'ClientInfo', 'Type', 'Archived', 'Grants', 'Representatives']}
            result = page(opener, output, token, service, params, login)
        if result is None:
            return None
        rows = result.get(bucket)
        if not isinstance(rows, list) or len(rows) > LIMIT:
            raise Stop('INVALID_PAGE')
        output['requests'][-1]['rows'] = len(rows)
        for row in rows:
            if not isinstance(row, dict):
                raise Stop('INVALID_ROW')
            key = row.get('Id' if campaign else 'ClientId')
            if isinstance(key, str) and key.isdecimal():
                key = row["Id" if campaign else "ClientId"] = int(key)
            if type(key) is not int or key <= 0 or key in seen:
                raise Stop('INVALID_OR_DUPLICATE_ID')
            seen.add(key)
            if campaign and any(not isinstance(row.get(k), str) for k in FIELDS[1:]):
                raise Stop('INVALID_CAMPAIGN')
            if not campaign and (not row.get('Login') or not isinstance(row['Login'], str)):
                raise Stop('INVALID_ACCOUNT')
            items.append(row)
        if 'LimitedBy' not in result:
            return items
        new = result['LimitedBy']
        if service == 'clients' or type(new) is not int or new <= offset or not rows:
            raise Stop('INVALID_PAGINATION')
        offset = new


def collect(output, token, selector):
    scoped = AUTH_INPUT['accounts'].split(',')
    if not 1 <= len(scoped) <= 50 or len(set(scoped)) != len(scoped) or not all(
            re.fullmatch(r'[a-zA-Z0-9._-]{1,63}', x) for x in scoped):
        raise Stop('INVALID_SCOPED_CLIENTS')
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    own = pages(opener, output, token, 'clients')
    if not own or len(own) != 1 or own[0]['ClientId'] != output['privileges']['ClientId'] or (
            own[0]['Login'].lower().replace('.', '-') != AUTH_INPUT['login'].lower().replace('.', '-')):
        raise Stop('PROFILE_MISMATCH')
    accounts = output['accounts'] = []
    for login in scoped:
        account = {'login': login}
        accounts.append(account)
        rows = pages(opener, output, token, 'clients', login)
        if rows is not None:
            if len(rows) != 1:
                raise Stop('AMBIGUOUS_RESULT')
            r = rows[0]
            account.update({k: r.get(k) for k in ['Login', 'ClientInfo', 'Type', 'ClientId', 'Archived']})
            account['same_as_owner'] = r['ClientId'] == own[0]['ClientId']
            account['edit_campaigns'] = [g.get('Value') for g in r.get('Grants') or []
                                         if g.get('Privilege') == 'EDIT_CAMPAIGNS']
            account['unified'] = 'UNIFIED_CAMPAIGN' in (r.get('AvailableCampaignTypes') or [])
        campaigns = pages(opener, output, token, 'campaigns', login)
        if campaigns is not None:
            account['campaign_count'] = len(campaigns)
            account['state_on'] = sum(c['State'] == 'ON' for c in campaigns)
            if login == AUTH_INPUT['expected']:
                account['campaign_types'] = [[c['Id'], c['Type']] for c in campaigns]
    output['status'] = 'complete'


def timeout(*_):
    raise Stop('TIME_BUDGET')


def main():
    logging.disable(logging.CRITICAL)
    output = {'selector': None, 'requests': [], 'installed_sha': None}
    token = None
    signal.signal(signal.SIGALRM, timeout)
    signal.alarm(210)
    try:
        selector = AUTH_INPUT.get('selector')
        if not isinstance(selector, str) or not re.fullmatch(r'[a-z]{2,12}:\d{1,5}:\d{1,12}', selector):
            raise Stop('INVALID_SCOPE')
        output['selector'] = selector
        token = load_local_config(output)
        collect(output, token, selector)
    except Stop as error:
        output.update(status='local_error', error=str(error))
    except Exception:
        output.update(status='local_error', error='LOCAL_READER_FAILED')
    finally:
        signal.alarm(0)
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
