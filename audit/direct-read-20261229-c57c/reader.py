"""Read Campaigns.get on the Direct host. The runner supplies a private project selector."""
import csv
import io
import secrets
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
SERVICES = {'clients': 'v501/clients', 'agencyclients': 'v501/agencyclients', 'campaigns': 'v501/campaigns',
            'compatibility': 'v5/campaigns', 'changes': 'v501/changes', 'reports': 'v501/reports'}
FIELDS = ['Id', 'Name', 'Type', 'State', 'Status']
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
    method = 'checkCampaigns' if service == 'changes' else 'get'
    if service == 'reports':
        headers.pop('Accept')
        headers.update({'skipReportHeader':'true','skipColumnHeader':'false','skipReportSummary':'true',
                        'processingMode':'auto'})
        data = json.dumps({'params': params}).encode('ascii')
    else:
        data = json.dumps({'method': method, 'params': params}).encode('ascii')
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
            if service == 'reports' and status in [201, 202]:
                retry = response.headers.get('retryIn', '5')
                return {'wait': max(2, int(retry)) if retry.isdecimal() else 5}
            raw = response.read(MAX_BYTES + 1)
            request_id = trace['request_id'] = response.headers.get('RequestId')
    except OSError:
        raise Stop('HTTPS_READ_FAILED') from None
    if len(raw) > MAX_BYTES:
        raise Stop('RESPONSE_TOO_LARGE')
    if service == 'reports' and status == 200 and not raw.lstrip().startswith(b'{'):
        return {'tsv': raw.decode('utf-8-sig')}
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


def report(call, account):
    fields = ['CampaignId', 'CampaignName', 'CampaignType', 'Impressions', 'Clicks']
    params = {'SelectionCriteria': {}, 'FieldNames': fields,
              'ReportName': 'Campaign reconciliation ' + secrets.token_hex(8),
              'ReportType': 'CAMPAIGN_PERFORMANCE_REPORT', 'DateRangeType': 'ALL_TIME',
              'Format': 'TSV', 'IncludeVAT': 'YES'}
    deadline = time.monotonic() + 115
    while True:
        reply = call('reports', params, account)
        if reply is None:
            err = call.last_error if hasattr(call, 'last_error') else None
            if 'CampaignType' in fields and err in ('8000','8001','8002','8003'):
                fields.remove('CampaignType')
                params['ReportName'] = 'Campaign reconciliation ' + secrets.token_hex(8)
                continue
            return None
        if 'wait' not in reply:
            break
        if time.monotonic() + reply['wait'] > deadline:
            raise Stop('REPORT_PENDING')
        time.sleep(reply['wait'])
    table = csv.DictReader(io.StringIO(reply['tsv']), delimiter='\t', quoting=csv.QUOTE_NONE)
    if set(table.fieldnames or []) != set(fields):
        raise Stop('REPORT_HEADER')
    result = []
    for row in table:
        identifier = row.get('CampaignId') or ''
        if not identifier.isdecimal() or not row.get('CampaignName'):
            raise Stop('REPORT_ROW')
        result.append({'Id': int(identifier), 'Name': row['CampaignName'], 'Type': row.get('CampaignType')})
    return result


def collect(output, token, selector):
    scoped = AUTH_INPUT['accounts'].split(',')
    target = AUTH_INPUT['expected']
    if (not 1 <= len(scoped) <= 50 or len(set(scoped)) != len(scoped) or target not in scoped
            or not all(re.fullmatch(r'[a-zA-Z0-9._-]{1,63}', x) for x in scoped)):
        raise Stop('INVALID_SCOPED_CLIENTS')
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())

    def call(service, params, account=None):
        response = page(opener, output, token, service, params, account)
        call.last_error = str(output['requests'][-1].get('error', {}).get('error_code'))
        return response

    clientfields = ['ClientId', 'Login', 'ClientInfo', 'Type', 'CreatedAt', 'Archived']
    own = call('clients', {'FieldNames': clientfields})
    if not own or len(own['Clients']) != 1 or own['Clients'][0]['ClientId'] != output['privileges']['ClientId'] or (
            own['Clients'][0]['Login'].lower().replace('.', '-') != AUTH_INPUT['login'].lower().replace('.', '-')):
        raise Stop('PROFILE_MISMATCH')
    match = call('clients', {'FieldNames': clientfields}, target)
    if (not match or len(match['Clients']) != 1 or match['Clients'][0]['Login'] != target or
            str(match['Clients'][0]['ClientId']) != AUTH_INPUT['client_id']):
        raise Stop('TARGET_MISMATCH')
    output['client'] = match['Clients'][0]
    output['captured_at'] = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime())
    output['issues'] = {}

    def record(label, query):
        try:
            output[label] = query()
        except Stop as exc:
            output['issues'][label] = str(exc)
        except Exception as exc:
            output['issues'][label] = type(exc).__name__

    def campaigns(service, account, criteria, extended=False):
        rows, seen, offset = [], set(), 0
        while True:
            params = {'SelectionCriteria': criteria, 'FieldNames': FIELDS, 'Page': {'Offset': offset, 'Limit': LIMIT}}
            if extended:
                params.update(TextCampaignFieldNames=['CounterIds'], UnifiedCampaignFieldNames=['CounterIds'])
            result = call(service, params, account)
            if result is None:
                return None
            block = result.get('Campaigns', [])
            if not isinstance(block, list):
                raise Stop('UNKNOWN_CAMPAIGN_SHAPE')
            for item in block:
                if type(item.get('Id')) is not int or item['Id'] in seen:
                    raise Stop('INVALID_CAMPAIGN_ID')
                if not all(isinstance(item.get(k), str) for k in FIELDS[1:]):
                    raise Stop('INCOMPLETE_CAMPAIGN')
                seen.add(item['Id'])
                rows.append(item)
            if 'LimitedBy' not in result:
                return rows
            if type(result['LimitedBy']) is not int or result['LimitedBy'] <= offset or not block:
                raise Stop('INVALID_PAGINATION')
            offset = result['LimitedBy']

    record('all', lambda: campaigns('campaigns', target, {}))
    record('archive', lambda: campaigns('campaigns', target, {'States': ['ARCHIVED']}))
    record('drafts', lambda: campaigns('campaigns', target, {'Statuses': ['DRAFT']}))
    record('other_version', lambda: campaigns('compatibility', target, {}))
    start = (output['client'].get('CreatedAt') or '2015-01-01')[:10] + 'T00:00:00Z'

    def changes():
        result = call('changes', {'Timestamp': start}, target)
        if result is None:
            return None
        return [r['CampaignId'] for r in result.get('Campaigns', []) if type(r.get('CampaignId')) is int]
    record('changed_since_creation', changes)
    record('statistics', lambda: report(call, target))

    known = {r['Id'] for r in output.get('all') or []}
    more = {r['Id'] for key in ['archive', 'drafts', 'other_version', 'statistics'] for r in output.get(key) or []}
    more.update(output.get('changed_since_creation') or [])
    missing = sorted(more - known)
    output['supplemental_ids'] = missing
    if missing:
        output['by_id'] = []
        for i in range(0, len(missing), 100):
            block = campaigns('campaigns', target, {'Ids': missing[i:i+100]})
            if block is not None:
                output['by_id'].extend(block)

    def agency_list():
        result = call('agencyclients', {'SelectionCriteria': {}, 'FieldNames': clientfields, 'Page': {'Limit': 1000, 'Offset': 0}})
        if result is None:
            return None
        return result['Clients']
    record('agency_clients', agency_list)

    prefix, number, counter = selector.split(':')
    mask = ''.join('[' + a + b + ']' for a, b in zip(prefix, 'мах')) if prefix == 'max' else prefix
    name = re.compile(mask + r'[\s._/-]*' + number + r'(?![0-9])', re.I)

    def has_counter(row):
        for kind in ('TextCampaign','UnifiedCampaign'):
            ids = (row.get(kind) or {}).get('CounterIds') or {}
            if isinstance(ids, dict):
                ids = ids.get('Items') or []
            if isinstance(ids, list) and counter in map(str, ids):
                return True
        return False

    def scan(account):
        rows = campaigns('campaigns', account, {}, True)
        if rows is None:
            return None
        return {'total': len(rows), 'related': [
            {**{k: row[k] for k in FIELDS}, 'counter_match': has_counter(row)}
            for row in rows if has_counter(row) or name.search(row['Name'])]}
    for account in scoped:
        if account != target:
            record('related_' + account, lambda: scan(account))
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
