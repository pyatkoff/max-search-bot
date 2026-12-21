"""Fixed-account, GET-method-only Metrika visit readiness buckets.

Stream over the established strict-pinned SSH path; stdout is private input to
the encrypted report runner. No installed application imports or database use.
The project/env/credential checks below are copied unchanged from the accepted
2026-10-22 collector (3faf4f780de7b1dde85a9884c35ba3b45b84ec8b).
"""
from __future__ import annotations

from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
import signal
import ssl
import subprocess
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlsplit
from urllib.request import Request, build_opener, HTTPSHandler, HTTPRedirectHandler, ProxyHandler

ROOT = Path('/var/www/anytoour/data/www/d.anytoour.ru')
REPOSITORY = 'pyatkoff/yandex-direct-autopilot'
LOGIN = 'anytour2024tp'
BASE = 'https://api.direct.yandex.com/json/v501/'
TASK_ID = 'direct-max2-speed-stage-20261221'
MAX_RESPONSE = 2 * 1024 * 1024
TOTAL_SECONDS = 180
ENV_NAMES = {'YANDEX_OAUTH_TOKEN', 'YANDEX_DIRECT_CLIENT_LOGIN', 'READ_ONLY', 'YANDEX_DIRECT_SANDBOX'}
CLIENT_PAYLOAD = {'method': 'get', 'params': {'FieldNames': ['Login', 'ClientId']}}
COHORT = (715826855,715826790,715778593)
FIXED_CALLS = (('clients', CLIENT_PAYLOAD),)


class SafeError(Exception):
    def __init__(self, code):
        super().__init__(code)
        self.code = code


def fail(code):
    raise SafeError(code)


def stamp():
    return datetime.now(timezone.utc).isoformat()


def read_small(path, limit=1024 * 1024):
    if path.is_symlink() or not path.is_file() or path.resolve() != path:
        fail('PROJECT_FILE_IDENTITY_MISMATCH')
    with path.open('rb') as stream:
        raw = stream.read(limit + 1)
    if len(raw) > limit:
        fail('PROJECT_FILE_OVERSIZED')
    try:
        return raw.decode('utf-8-sig')
    except UnicodeError:
        fail('PROJECT_FILE_ENCODING')


def git(*args):
    try:
        result = subprocess.run(
            ['git', '--no-optional-locks', '-c', 'core.fsmonitor=false', '-c',
             'core.untrackedCache=false', '-C', str(ROOT), *args],
            env={'PATH': os.defpath, 'LANG': 'C', 'GIT_OPTIONAL_LOCKS': '0',
                 'GIT_CONFIG_GLOBAL': os.devnull, 'GIT_CONFIG_SYSTEM': os.devnull,
                 'GIT_TERMINAL_PROMPT': '0'},
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True,
            check=True, timeout=15)
        if len(result.stdout) > 16384:
            fail('PROJECT_GIT_OUTPUT_OVERSIZED')
        return result.stdout.strip()
    except (subprocess.SubprocessError, OSError):
        fail('PROJECT_GIT_CHECK_FAILED')


def origin_matches(value):
    if value.startswith('git@github.com:'):
        path = value[len('git@github.com:'):]
    else:
        parsed = urlsplit(value)
        if parsed.scheme not in {'https', 'ssh'} or parsed.hostname != 'github.com':
            return False
        path = parsed.path.lstrip('/')
    if path.endswith('.git'):
        path = path[:-4]
    return path == REPOSITORY


def parse_env(text):
    """Parse whitelisted dotenv assignments without interpolation or execution."""
    found = {}
    for line in text.splitlines():
        match = re.fullmatch(r'\s*(?:export\s+)?([A-Za-z_][A-Za-z_0-9]*)\s*=\s*(.*?)\s*', line)
        if not match:
            continue
        key, raw = match.groups()
        key = key.upper()
        if key not in ENV_NAMES:
            continue
        if key in found:
            fail('DUPLICATE_WHITELISTED_ENV_NAME')
        if raw.startswith(('"', "'")):
            quote = raw[0]
            match = re.fullmatch(re.escape(quote) + r'(.*?)' + re.escape(quote) + r'\s*(?:#.*)?', raw)
            if not match or '\\' in match.group(1):
                fail('UNSUPPORTED_WHITELISTED_ENV_VALUE')
            value = match.group(1)
        else:
            value = re.split(r'\s+#', raw, maxsplit=1)[0].strip()
        if '\n' in value or '\r' in value or len(value) > 8192:
            fail('INVALID_WHITELISTED_ENV_VALUE')
        found[key] = value
    if found.get('READ_ONLY', '').lower() != 'true':
        fail('EXPLICIT_READ_ONLY_REQUIRED')
    if found.get('YANDEX_DIRECT_SANDBOX', 'false').lower() != 'false':
        fail('PRODUCTION_API_REQUIRED')
    if found.get('YANDEX_DIRECT_CLIENT_LOGIN') != LOGIN:
        fail('EXACT_CLIENT_LOGIN_REQUIRED')
    token = found.get('YANDEX_OAUTH_TOKEN', '')
    if not token or token != token.strip() or any(ord(c) < 33 or ord(c) > 126 for c in token):
        fail('OAUTH_TOKEN_UNAVAILABLE_OR_MALFORMED')
    return token


def credentials():
    if not ROOT.is_absolute() or not ROOT.is_dir() or ROOT.resolve() != ROOT or ROOT.is_symlink():
        fail('PROJECT_ROOT_IDENTITY_MISMATCH')
    if Path(git('rev-parse', '--show-toplevel')).resolve() != ROOT:
        fail('PROJECT_GIT_ROOT_MISMATCH')
    if not origin_matches(git('config', '--get', 'remote.origin.url')):
        fail('PROJECT_REMOTE_MISMATCH')
    project = read_small(ROOT / 'pyproject.toml')
    section = re.search(r'(?ms)^\[project\]\s*\n(.*?)(?=^\[|\Z)', project)
    if not section or not re.search(r'''(?m)^name\s*=\s*['"]anytour-yandex-autopilot['"]\s*$''', section.group(1)):
        fail('PROJECT_PACKAGE_MISMATCH')
    installed_sha = git('rev-parse', 'HEAD')
    if not re.fullmatch(r'[0-9a-f]{40}', installed_sha):
        fail('PROJECT_SHA_MALFORMED')
    token = parse_env(read_small(ROOT / '.env'))
    return token, installed_sha



def encoded_payload(payload):
    try:
        return json.dumps(payload, ensure_ascii=False, sort_keys=True,
                          separators=(',', ':'), allow_nan=False).encode('utf-8')
    except (TypeError, ValueError):
        fail('REQUEST_PAYLOAD_INVALID')


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, request, fp, code, msg, headers, newurl):
        fail('API_REDIRECT_REFUSED')


class API:
    """Exactly the five fixed read calls, in order; no automatic retry."""

    def __init__(self, token, deadline, report):
        self._token = token
        self.deadline = deadline
        self.calls = 0
        self.report = report
        self.opener = build_opener(
            ProxyHandler({}), HTTPSHandler(context=ssl.create_default_context()),
            NoRedirect())

    def post(self, service, payload):
        if self.calls >= len(FIXED_CALLS):
            fail('FIXED_REQUEST_BUDGET_EXHAUSTED')
        if not isinstance(payload, dict) or payload.get('method') != 'get':
            fail('READ_ONLY_FIXED_ENDPOINT_AND_PAYLOAD_REQUIRED')
        allowed_service, allowed_payload = FIXED_CALLS[self.calls]
        body = encoded_payload(payload)
        if service != allowed_service or body != encoded_payload(allowed_payload):
            fail('READ_ONLY_FIXED_ENDPOINT_AND_PAYLOAD_REQUIRED')
        remaining = self.deadline - time.monotonic()
        if remaining <= 0:
            fail('TOTAL_TIME_BUDGET_REACHED')
        request = Request(BASE + allowed_service, data=body, headers={
            'Authorization': 'Bearer ' + self._token,
            'Client-Login': LOGIN,
            'Accept-Language': 'ru',
            'Content-Type': 'application/json; charset=utf-8'}, method='POST')
        record = {'service': allowed_service, 'api_method': 'get',
                  'http': None, 'response_bytes': None}
        self.report['requests'].append(record)
        self.calls += 1
        try:
            with self.opener.open(request, timeout=max(1, min(30, remaining))) as response:
                status = response.status
                raw = response.read(MAX_RESPONSE + 1)
        except HTTPError as exc:
            status = exc.code
            try:
                raw = exc.read(MAX_RESPONSE + 1)
            finally:
                exc.close()
        except SafeError:
            raise
        except (URLError, OSError, TimeoutError):
            fail('API_READ_TRANSPORT_FAILED')
        record['http'] = status
        record['response_bytes'] = len(raw)
        if len(raw) > MAX_RESPONSE:
            fail('API_RESPONSE_OVERSIZED')
        try:
            decoded = raw.decode('utf-8-sig')
            if self._token in decoded:
                fail('TOKEN_IN_API_RESPONSE_REFUSED')
            result = json.loads(decoded)
        except SafeError:
            raise
        except (UnicodeError, ValueError):
            fail('API_RESPONSE_NOT_JSON')
        if not isinstance(result, dict):
            fail('API_RESPONSE_SHAPE_INVALID')
        if status != 200 or 'error' in result or 'errors' in result:
            error = result.get('error')
            if isinstance(error, dict):
                code = error.get('error_code')
                if type(code) is int or (isinstance(code, str) and re.fullmatch(r'[0-9]{1,10}', code)):
                    record['api_error_code'] = code
            fail('API_READ_REJECTED')
        if not isinstance(result.get('result'), dict):
            fail('API_RESULT_MISSING')
        return result


def collect(api, report):
    client_body = api.post('clients', CLIENT_PAYLOAD)
    clients = client_body['result'].get('Clients')
    if (not isinstance(clients, list) or len(clients) != 1
            or not isinstance(clients[0], dict)
            or clients[0].get('Login') != LOGIN
            or type(clients[0].get('ClientId')) is not int
            or clients[0]['ClientId'] <= 0):
        fail('EXACT_CLIENT_NOT_RETURNED')
    report['client_login_verified'] = True


def collect_counter(api,report):
    from urllib.parse import urlencode
    if api.calls!=1 or not report.get('client_login_verified') or 'visit_statistics' in report:
        fail('VISIT_REPORT_SCOPE')
    deadline=min(api.deadline-3,time.monotonic()+70)
    out=report['visit_statistics']={'as_of':stamp(),'reports':{}}
    def get(label,dims,metrics,filters):
        slot=out['reports'][label]=dict(status='INVALID',http=None)
        if len(out['reports'])>8:fail('COUNTER_BUDGET')
        left=deadline-time.monotonic()
        if left<1:slot['status']='BUDGET';return
        p=dict(ids='98615635',date1='2026-12-21',date2='2026-12-21',accuracy='full',timezone='+03:00',
               limit='32',include_undefined='true',dimensions=','.join(dims),metrics=','.join(metrics),filters=filters)
        req=Request('https://api-metrika.yandex.net/stat/v1/data?'+urlencode(p),
            headers={'Authorization':'OAuth '+api._token,'Accept-Language':'ru'},method='GET')
        try:
            with api.opener.open(req,timeout=min(15,left)) as res:
                slot['http']=res.status
                data=res.read(MAX_RESPONSE+1)
            if len(data)>MAX_RESPONSE or res.status!=200 or api._token.encode() in data:return
            obj=json.loads(data)
            if obj.get('sampled') is not False or obj.get('sample_share',1)!=1:slot['status']='SAMPLE';return
            if obj.get('total_rows')!=len(obj['data']) or len(obj['data'])>32:slot['status']='TRUNCATED';return
            if obj['query']['metrics']!=metrics or len(obj['totals'])!=len(metrics):return
            valid=lambda vals:all(type(x) in (int,float) and 0<=x<=1e9 and int(x)==x for x in vals)
            if not valid(obj['totals']):return
            sums=[0]*len(metrics)
            group={}
            for row in obj['data']:
                vals=row['metrics'];fields=row['dimensions']
                if len(fields)!=len(dims) or len(vals)!=len(metrics) or not valid(vals):return
                if fields[0].get('name')!='2026-12-21':return
                bucket='visits'
                if len(dims)>1:
                    bucket=fields[1].get('name')
                    valid_buckets=(('page','bridge','before_post','registration','navigation_wait','display')
                                   if label=='b_stage_paid' else ('le700','701_900','901_1200','1201_2000','gt2000','timeout'))
                    if bucket not in valid_buckets:
                        slot['status']='UNKNOWN_BUCKET';return
                if bucket in group:return
                group[bucket]=[int(x) for x in vals]
                for i,v in enumerate(vals):sums[i]+=int(v)
            slot.update(status='OK' if obj['totals']==sums else 'NON_ADDITIVE',totals=obj['totals'],sums=sums,counts=group,metrics=metrics)
        except HTTPError as ex:
            slot.update(status='HTTP',http=ex.code);ex.close()
        except (URLError,TimeoutError,OSError):slot['status']='TRANSPORT'
        except SafeError:raise
        except Exception:slot['status']='SHAPE'
    date=['ym:s:date']
    buckets=date+['ym:s:paramsLevel3']
    metrics=['ym:s:visits','ym:s:goal687931224visits']
    landing="ym:s:startURL=@'tour-max.ru/new/max2/'"
    marker=" AND ym:s:paramsLevel1=='max2_timing_v1' AND ym:s:paramsLevel2=='ready'"
    campaign='('+' OR '.join("ym:s:startURL=@'campaign="+str(c)+"'" for c in COHORT)+')'
    # Moscow visit-start windows are disjoint. They do not identify a cached browser build.
    for prefix,start,end in (('a','17:10:17','18:29:45'),('b','18:29:45','19:15:10')):
        filt=landing+" AND ym:s:dateTime>='2026-12-21 "+start+"' AND ym:s:dateTime<'2026-12-21 "+end+"'"
        paid=filt+' AND '+campaign
        if prefix=='b':
            get('b_all',date,metrics,filt)
            stage=" AND ym:s:paramsLevel1=='max2_slow_v1' AND ym:s:paramsLevel2=='stage'"
            get('b_stage_paid',buckets,['ym:s:visits'],paid+stage)
        get(prefix+'_paid',date,metrics,paid)
        get(prefix+'_ready_paid',buckets,['ym:s:visits'],paid+marker)
        get(prefix+'_ready_confirmed',buckets,['ym:s:visits'],paid+marker+" AND ym:s:goal==687931224")
    out['finished_at']=stamp()


def main():
    report = {'schema': 1, 'task_id': TASK_ID, 'client_login': LOGIN,
              'started_at_utc': stamp(), 'status': 'READ_FAILED',
              'server_writes': False, 'advertising_writes': False,
              'database_opened': False, 'token_exported': False,
              'client_login_verified': False,
              'requests': [], 'errors': []}
    token = None

    def timed_out(_signum, _frame):
        fail('TOTAL_TIME_BUDGET_REACHED')

    signal.signal(signal.SIGALRM, timed_out)
    signal.alarm(TOTAL_SECONDS)
    try:
        token, installed_sha = credentials()
        report['installed_sha'] = installed_sha
        report['local_config_verified'] = True
        api = API(token, time.monotonic() + TOTAL_SECONDS, report)
        collect(api, report)
        collect_counter(api,report)
        complete=all(
            item['status']=='OK' for item in report['visit_statistics']['reports'].values())
        report['status']='COLLECTED' if complete else 'PARTIAL'
    except SafeError as exc:
        report['errors'].append({'code': exc.code})
    except Exception:
        report['errors'].append({'code': 'LOCAL_READER_FAILED'})
    finally:
        signal.alarm(0)
        report['finished_at_utc'] = stamp()
    encoded = json.dumps(report, ensure_ascii=False, allow_nan=False)
    if token and token in encoded:
        # Never emit a value derived from the secret, even into ciphertext.
        report={k:report[k] for k in ('server_writes','database_opened','advertising_writes','token_exported','task_id','client_login')}
        report['errors'] = [{'code': 'TOKEN_EXPORT_GUARD_STOP'}]
        report['status'] = 'READ_FAILED'
        encoded = json.dumps(report, ensure_ascii=False, allow_nan=False)
    print(encoded)


if __name__ == '__main__':
    main()
