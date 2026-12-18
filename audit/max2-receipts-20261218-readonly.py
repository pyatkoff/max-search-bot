"""Fixed-counter, fixed-dates GET-only Metrika reader; streamed to the existing server."""
import json
import math
import os
import re
import signal
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path('/var/www/anytoour/data/www/d.anytoour.ru')
COUNTER = 98615635
DATE1, DATE2 = '2026-12-11', '2026-12-18'
MAX_ATTEMPTS, MAX_BYTES = 32, 4_000_000
RESULT = {'counter_id': COUNTER, 'date1': DATE1, 'date2': DATE2,
          'started_at_utc': datetime.now(timezone.utc).isoformat(),
          'server_writes': False, 'advertising_writes': False,
          'database_opened': False, 'token_exported': False,
          'requests': [], 'errors': [], 'goals': [], 'scopes': {}}


class Stop(Exception):
    def __init__(self, code, http=None):
        self.info = {'code': code, 'http': http}


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def finite_count(value):
    if type(value) not in (int, float) or not math.isfinite(value) or value < 0:
        raise Stop('INVALID_COUNT')
    return value


def quality(body):
    return {k: body.get(k) for k in ('sampled', 'sample_share', 'sample_size',
                                   'sample_space', 'data_lag', 'total_rows')}


def load_local_config():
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
        p = subprocess.run(['git', '--no-optional-locks', '-c', 'core.fsmonitor=false',
                            '-c', 'core.hooksPath=/dev/null', '-C', str(ROOT), *args],
                           capture_output=True, text=True, timeout=10, env=safe_env)
        if p.returncode:
            raise Stop('PROJECT_IDENTITY_CHECK_FAILED')
        return p.stdout.strip()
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
    RESULT['installed_sha'] = sha
    cfg = dotenv_values(envfile, interpolate=False)
    def conf(key, default=''):
        return os.environ.get(key, cfg.get(key, default))
    if str(conf('READ_ONLY')).lower() != 'true':
        raise Stop('READ_ONLY_NOT_TRUE')
    if str(conf('YANDEX_DIRECT_SANDBOX', 'false')).lower() not in ('false', '0'):
        raise Stop('SANDBOX_ENABLED')
    token = conf('YANDEX_OAUTH_TOKEN')
    if not isinstance(token, str) or not token.strip() or re.search(r'\s', token):
        raise Stop('LOCAL_TOKEN_MISSING_OR_INVALID')
    RESULT['local_config_verified'] = True
    return token


def make_reader(token):
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    allowed = {'/management/v1/counter/' + str(COUNTER),
               '/management/v1/counter/' + str(COUNTER) + '/goals', '/stat/v1/data'}
    def get(path, params=None):
        if path not in allowed:
            raise Stop('ENDPOINT_NOT_ALLOWED')
        if path == '/stat/v1/data' and (not params or params.get('ids') != str(COUNTER)
                                      or params.get('date1') != DATE1 or params.get('date2') != DATE2):
            raise Stop('REPORT_SCOPE_MISMATCH')
        url = 'https://api-metrika.yandex.net' + path
        if params:
            url += '?' + urllib.parse.urlencode(params)
        request = urllib.request.Request(url, headers={'Authorization': 'OAuth ' + token,
                                                     'Accept-Language': 'ru'}, method='GET')
        for attempt in range(3):
            if len(RESULT['requests']) >= MAX_ATTEMPTS:
                raise Stop('REQUEST_BUDGET')
            try:
                with opener.open(request, timeout=15) as response:
                    status, headers = response.status, response.headers
                    raw = response.read(MAX_BYTES + 1)
            except urllib.error.HTTPError as error:
                status, headers = error.code, error.headers
                raw = error.read(MAX_BYTES + 1)
            except Exception:
                raise Stop('HTTPS_READ_FAILED') from None
            RESULT['requests'].append({'endpoint': path, 'http': status})
            if len(raw) > MAX_BYTES:
                raise Stop('RESPONSE_TOO_LARGE', status)
            if status in (429, 500, 502, 503, 504) and attempt < 2:
                delay = headers.get('Retry-After', '2')
                delay = int(delay) if re.fullmatch(r'[0-9]{1,2}', delay) else 2
                if delay <= 8:
                    time.sleep(max(1, delay))
                    continue
            if status != 200:
                raise Stop('API_READ_REJECTED', status)
            try:
                body = json.loads(raw)
            except Exception:
                raise Stop('NON_JSON_RESPONSE', status) from None
            if not isinstance(body, dict) or body.get('errors') or body.get('error'):
                raise Stop('API_RESPONSE_ERROR', status)
            return body
        raise Stop('RETRY_LIMIT')
    return get


TARGETS = {687941321: 'anytour_modeled_value_v2_max2', 687931224: 'max2ok'}
METRICS = ('reaches', 'visits', 'users', 'convertedRUBRevenue')
ATTRS = ('cross_device_last_significant', 'lastsign')


def collect(get):
    counter = get('/management/v1/counter/' + str(COUNTER)).get('counter', {})
    if str(counter.get('id')) != str(COUNTER):
        raise Stop('EXACT_COUNTER_NOT_RETURNED')
    RESULT['counter'] = {k: counter.get(k) for k in ('id', 'time_zone_name', 'time_zone_offset', 'status')}
    goals = get('/management/v1/counter/' + str(COUNTER) + '/goals').get('goals')
    if not isinstance(goals, list) or len(goals) > 1000:
        raise Stop('GOAL_CATALOG_BOUND')
    selected = {}
    for goal in goals:
        if not isinstance(goal, dict):
            raise Stop('INVALID_CATALOG')
        ident = goal.get('id')
        terms = [goal.get('name')] + [c.get('url') for c in (goal.get('conditions') or []) if isinstance(c, dict)]
        hits = [n for n in TARGETS.values() if n in terms]
        if ident not in TARGETS and not hits:
            continue
        if type(ident) != int or ident <= 0 or ident in selected:
            raise Stop('INVALID_GOAL_ID')
        if ident not in TARGETS or hits != [TARGETS[ident]] or goal.get('type') != 'action':
            raise Stop('GOAL_BINDING_CONFLICT')
        selected[ident] = {k: goal.get(k) for k in ('id', 'name', 'type', 'date', 'is_retargeting', 'default_price')}
        selected[ident]['target_match'] = hits
    RESULT['goals'] = list(selected.values())
    if set(selected) != set(TARGETS):
        raise Stop('CHECK_GOAL_BINDINGS')
    base = {'ids':str(COUNTER), 'date1':DATE1, 'date2':DATE2, 'accuracy':'full',
            'limit':'1000', 'currency':'RUB', 'include_undefined':'true'}
    def report(key, dimensions, metrics, filters=None):
        params = dict(base, dimensions=','.join(dimensions), metrics=','.join(metrics))
        if filters:
            params['filters'] = filters
        try:
            body = get('/stat/v1/data', params)
            data = body.get('data')
            totals = body.get('totals')
            if not isinstance(data,list) or len(data)>1000 or not isinstance(totals,list) or len(totals)!=len(metrics):
                raise Stop('REPORT_FORMAT')
            if body.get('query',{}).get('metrics',metrics)!=metrics:
                raise Stop('UNEXPECTED_METRICS')
            if body.get('sampled') is not False or body.get('sample_share', 1) != 1:
                raise Stop('SAMPLED_DATA')
            if body.get('total_rows') != len(data):
                raise Stop('ROWS_TRUNCATED')
            for n in totals:
                finite_count(n)
            rows = []
            for row in data:
                given = row.get('dimensions',[])
                values = row.get('metrics',[])
                if len(given)!=len(dimensions) or len(values)!=len(metrics):
                    raise Stop('METRIC_ROW_FORMAT')
                for n in values:
                    finite_count(n)
                keys = []
                for dim, field in zip(dimensions,given):
                    if dim == 'ym:s:date':
                        date = field.get('name')
                        if not isinstance(date,str) or not DATE1 <= date <= DATE2:
                            raise Stop('UNEXPECTED_DATE')
                        keys.append(date)
                    elif dim.endswith('AdvEngine'):
                        keys.append(field.get('id') if field.get('id') in ('ya_direct','ya_undefined') else 'other')
                    elif dim.endswith('DirectClickOrder'):
                        cid = str(field.get('id') or '')
                        keys.append(cid if cid.isdigit() else 'other')
                    else:
                        raise Stop('DIMENSION_NOT_ALLOWED')
                rows.append([keys, values])
            for i, metric in enumerate(metrics):
                if not metric.endswith('users') and not math.isclose(sum(row[1][i] for row in rows), totals[i], abs_tol=0.005):
                    raise Stop('TOTALS_MISMATCH')
            out = {'metrics':metrics,'dimensions':dimensions,'filters':filters,
                   'totals':totals,'rows':rows,'quality':quality(body)}
            RESULT['scopes'][key] = out
            return out
        except Stop as e:
            RESULT['errors'].append({'stage':key, **e.info})
            if e.info['http'] in (401,403,429) or e.info['code'] in ('TIME_BUDGET','REQUEST_BUDGET'):
                raise
            return None

    metrics = ['ym:s:goal'+str(g)+suffix for g in sorted(selected) for suffix in METRICS]
    dates = ['ym:s:date']
    if not report('all',dates,metrics):
        metrics = [m for m in metrics if not m.endswith('convertedRUBRevenue')]
        if not report('counts',dates,metrics):
            raise Stop('REPORT_UNAVAILABLE')
    # Reciprocal visit filters. The opposite goal's visits measure intersection.
    for name, goal in (('max2ok', 687931224), ('common', 687941321)):
        report('within_'+name, dates, metrics, 'ym:s:goal=='+str(goal))
    for attr in ATTRS:
        engine = 'ym:s:'+attr+'AdvEngine'
        sources = report('source_'+attr, [engine], ['ym:s:visits'])
        if not sources or not any(k==['ya_direct'] for k, v in sources['rows']):
            continue
        cond = engine+"=='ya_direct'"
        if not report('direct_'+attr, dates, metrics, cond):
            continue
        for name, goal in (('max2ok', 687931224), ('common', 687941321)):
            report('direct_within_'+name+'_'+attr,dates,metrics,cond+' AND ym:s:goal=='+str(goal))
        report('campaign_'+attr,dates+['ym:s:'+attr+'DirectClickOrder'],metrics,cond)
        break
    else:
        RESULT['errors'].append({'code':'DIRECT_NOT_OBSERVED'})
    RESULT['status']='COLLECTED' if not RESULT['errors'] else 'PARTIAL'


if __name__ == '__main__':
    def timeout(*_):
        raise Stop('TIME_BUDGET')
    signal.signal(signal.SIGALRM, timeout)
    signal.alarm(240)
    try:
        collect(make_reader(load_local_config()))
    except Stop as error:
        RESULT['errors'].append(error.info)
        RESULT['status'] = 'PARTIAL' if RESULT['scopes'] else 'READ_FAILED'
    except Exception:
        RESULT['errors'].append({'code': 'LOCAL_READER_FAILED'})
        RESULT['status'] = 'READ_FAILED'
    finally:
        signal.alarm(0)
        RESULT['finished_at_utc'] = datetime.now(timezone.utc).isoformat()
        print(json.dumps(RESULT, ensure_ascii=False, allow_nan=False))
