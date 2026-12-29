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
FIELDS = ['Id', 'Name', 'Status', 'State']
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
        params = {'FieldNames': FIELDS, 'TextCampaignFieldNames': ['CounterIds'],
                  'UnifiedCampaignFieldNames': ['CounterIds']}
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


def account(row, pattern):
    item = {key: row.get(key) for key in ('Login', 'ClientId', 'ClientInfo', 'Type', 'Archived')}
    wanted = AUTH_INPUT['expected'].lower().replace('.', '-')
    item['target_login'] = any((s or '').lower().replace('.', '-') == wanted for s in
                               [row.get('Login')] + [r.get('Login') for r in row.get('Representatives') or []])
    item['organization'] = (row.get('Organization') or {}).get('Name')
    reps = row.get('Representatives') or []
    item['edit_campaigns'] = [g.get('Value') for g in row.get('Grants') or []
                              if g.get('Privilege') == 'EDIT_CAMPAIGNS']
    item['representative_role'] = next((r.get('Role') for r in reps
        if (r.get('Login') or '').lower().replace('.', '-') == AUTH_INPUT['login'].lower().replace('.', '-')), None)
    item['available_types'] = row.get('AvailableCampaignTypes')
    item['chief'] = next((r.get('Login') for r in reps if r.get('Role') == 'CHIEF'), None)
    item['project_label'] = any(pattern.search(v or '') for v in
                                (item['Login'], item['ClientInfo'], item['organization'], item['chief']))
    item['matching_aliases'] = [r['Login'] for r in reps if pattern.search(r.get('Login') or '')]
    return item


def counters(row):
    for key in ['TextCampaign', 'UnifiedCampaign']:
        ids = (row.get(key) or {}).get('CounterIds') or {}
        if isinstance(ids, dict):
            ids = ids.get('Items') or []
        if isinstance(ids, list):
            yield from ids


def collect(output, token, selector):
    prefix, number, counter = selector.split(':')
    mask = ''.join('[' + a + b + ']' for a, b in zip(prefix, 'мах')) if prefix == 'max' else prefix
    pattern = re.compile(r'(?<![a-zа-яё0-9])' + mask + r'[\s._/-]*' + number + r'(?![0-9])', re.I)
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    own = pages(opener, output, token, 'clients')
    if own is None:
        output['status'] = 'profile_error'
        return
    if len(own) != 1:
        raise Stop('UNEXPECTED_PROFILE_COUNT')
    profile = output['profile'] = account(own[0], pattern)
    if profile['ClientId'] != output['privileges']['ClientId'] or profile['Login'].lower().replace('.', '-') != AUTH_INPUT['login'].lower().replace('.', '-'):
        raise Stop('PROFILE_MISMATCH')
    clients = pages(opener, output, token, 'agencyclients')
    output['agency_listed'] = clients is not None
    accounts = [account(row, pattern) for row in (clients or [])]
    if profile['Type'] in ('CLIENT', 'SUBCLIENT'):
        accounts.insert(0, profile)
    output['resolved'] = {}
    for selected in (AUTH_INPUT['expected'], AUTH_INPUT['original']):
        scoped = pages(opener, output, token, 'clients', selected)
        if scoped is None:
            continue
        if len(scoped) != 1:
            raise Stop('AMBIGUOUS_ACCOUNT')
        scoped_item = output['resolved'][selected] = account(scoped[0], pattern)
        if not any(scoped_item['ClientId'] == a['ClientId'] for a in accounts):
            accounts.append(scoped_item)
    output['accounts'] = accounts
    targets = [a for a in accounts if a['target_login'] or a['project_label'] or a['matching_aliases']]
    if not targets:
        targets = accounts if len(accounts) <= 40 else []
    if not any(a['Login'].lower().replace('.', '-') == AUTH_INPUT['expected'].lower().replace('.', '-') for a in targets):
        targets = [{'Login': AUTH_INPUT['expected'], 'target_login': True, 'project_label': False}] + targets
    if profile['Type'] == 'CLIENT' and not any(a['Login'] == profile['Login'] for a in targets):
        targets.append(profile)
    output['checks'] = []
    for item in targets:
        login = item['Login']
        check = {'login': login, 'status': 'pending'}
        output['checks'].append(check)
        scope = None if login == profile['Login'] else login
        rows = pages(opener, output, token, 'campaigns', scope)
        if rows is None:
            check['status'] = 'yandex_error'
            continue
        by_name = {r['Id'] for r in rows if pattern.search(r['Name'])}
        by_counter = {r['Id'] for r in rows if counter in map(str, counters(r))}
        check.update(status='ok', count=len(rows), name_matches=sorted(by_name),
                     counter_matches=sorted(by_counter),
                     campaigns=[{k: row[k] for k in FIELDS} for row in rows
                                if item['target_login'] or item['project_label'] or item.get('matching_aliases') or by_name or by_counter])
    output['status'] = 'complete'


def timeout(*_):
    raise Stop('TIME_BUDGET')


def main():
    logging.disable(logging.CRITICAL)
    output = {'selector': None, 'requests': [], 'installed_sha': None}
    token = None
    signal.signal(signal.SIGALRM, timeout)
    signal.alarm(150)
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
