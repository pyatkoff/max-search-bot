"""Fixed-account, read-only Direct and Metrika attribution summaries.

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
TASK_ID = 'direct-max2-attribution-20261221'
MAX_RESPONSE = 2 * 1024 * 1024
TOTAL_SECONDS = 180
ENV_NAMES = {'YANDEX_OAUTH_TOKEN', 'YANDEX_DIRECT_CLIENT_LOGIN', 'READ_ONLY', 'YANDEX_DIRECT_SANDBOX'}
CLIENT_PAYLOAD = {'method': 'get', 'params': {'FieldNames': ['Login', 'ClientId']}}
COHORT = (715826855,715826790,715778593)
def select(keys, **options):
    return {'method':'get','params':{'SelectionCriteria':{keys:list(COHORT)},'Page':{'Limit':1000,'Offset':0},**options}}
CAMP = select('Ids', FieldNames=['Id','State','Status','Type','TimeZone'],
              UnifiedCampaignFieldNames=['CounterIds','PriorityGoals','BiddingStrategy','AttributionModel'],
              TextCampaignFieldNames=['CounterIds','PriorityGoals','BiddingStrategy','AttributionModel'])
FIXED_CALLS=(('clients',CLIENT_PAYLOAD),('campaigns',CAMP))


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
    """Exactly the two fixed read calls, in order; no automatic retry."""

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
    client_body=api.post('clients',CLIENT_PAYLOAD)
    clients=client_body['result'].get('Clients')
    if (not isinstance(clients,list) or len(clients)!=1 or not isinstance(clients[0],dict)
            or clients[0].get('Login')!=LOGIN or type(clients[0].get('ClientId')) is not int
            or clients[0]['ClientId']<=0):
        fail('EXACT_CLIENT_NOT_RETURNED')
    report['client_login_verified']=True
    result=api.post('campaigns',CAMP)['result']
    rows=result.get('Campaigns')
    if not isinstance(rows,list) or result.get('LimitedBy') is not None or len(rows)!=len(COHORT):
        fail('COHORT_INCOMPLETE')
    stats=report['cohort']={'campaigns':{}}
    def goals(obj):
        if type(obj)==dict:
            for k,v in obj.items():
                if k=='GoalId' and str(v) in DR_GOALS:
                    yield int(v)
                else:
                    yield from goals(v)
        elif type(obj)==list:
            for v in obj:
                yield from goals(v)
    for row in rows:
        cid=row.get('Id')
        if type(cid)!=int or cid not in COHORT:
            fail('COHORT_MISMATCH')
        index=str(COHORT.index(cid)+1)
        if index in stats['campaigns']:
            fail('DUPLICATE_CAMPAIGN')
        x=row.get('UnifiedCampaign') or row.get('TextCampaign') or {}
        if (row.get('TimeZone')!='Europe/Moscow' or x.get('AttributionModel')!='AUTO'
                or 98615635 not in ((x.get('CounterIds') or {}).get('Items') or [])):
            fail('CAMPAIGN_SCOPE_CHANGED')
        stats['campaigns'][index]=dict(
            on=row.get('State')=='ON',accepted=row.get('Status')=='ACCEPTED',
            attribution='AUTO',timezone='Europe/Moscow',counter=True,
            selected_bidding_goals=sorted(set(goals(x.get('BiddingStrategy')))),
            selected_priority_goals=sorted(set(goals(x.get('PriorityGoals')))))
    report['campaigns_verified']=True

# Direct performance is a daily, campaign-level view, not a joined visit ledger.
DR_GOALS=('678187097','687931224','687941321')
DR_DAYS=('2026-12-20','2026-12-21')
DR_MODELS=('AUTO','LC','FCCD','LSCCD')
DR_FIELDS=('Date','CampaignId','Impressions','Clicks','Conversions')

def dr_parse(raw,model,ids,metric):
    import csv,io
    if model not in DR_MODELS:
        fail('DR_MODEL')
    reader=csv.reader(io.StringIO(raw.decode('utf-8-sig')),delimiter='\t',strict=True)
    head=next(reader,[])
    conv={g:metric+'_'+g+'_'+model for g in DR_GOALS}
    required=set(DR_FIELDS[:-1])|set(conv.values())
    if set(head)!=required or len(head)!=len(required):
        fail('DR_COLUMNS')
    data=[]
    seen=set()
    allowed={str(c):str(COHORT.index(c)+1) for c in ids}
    for values in reader:
        if len(values)!=len(head):
            fail('DR_WIDTH')
        row=dict(zip(head,values))
        day,cid=row['Date'],row['CampaignId']
        if day not in DR_DAYS or cid not in allowed or (day,cid) in seen:
            fail('DR_SCOPE_OR_DUPLICATE')
        seen.add((day,cid))
        if not all(re.fullmatch(r'[0-9]{1,14}',row[f]) for f in ('Impressions','Clicks')):
            fail('DR_COUNT')
        counts={}
        for g,key in conv.items():
            n=row[key]
            if n in ('','--','-'):
                counts[g]=None
            elif re.fullmatch(r'[0-9]{1,14}(?:[.][0-9]{1,12})?',n):
                counts[g]=n
            else:
                fail('DR_CONVERSION')
        data.append(dict(date=day,index=allowed[cid],impressions=int(row['Impressions']),
                         clicks=int(row['Clicks']),values=counts))
    return data

def dr_group(api,model,ids,deadline,out):
    import hashlib
    if model!='AUTO' or tuple(ids)!=COHORT or out['metric'] not in ('Conversions','Revenue'):
        fail('DR_SCOPE')
    params=dict(SelectionCriteria=dict(DateFrom=DR_DAYS[0],DateTo=DR_DAYS[1],
              Filter=[dict(Field='CampaignId',Operator='IN',Values=list(map(str,ids)))]),
              Goals=list(DR_GOALS),AttributionModels=[model],FieldNames=list(DR_FIELDS[:-1])+[out['metric']],
              ReportType='CAMPAIGN_PERFORMANCE_REPORT',DateRangeType='CUSTOM_DATE',
              Format='TSV',IncludeVAT='NO')
    params['ReportName']='AnyTour-MAX2-attribution-'+hashlib.sha256(encoded_payload(params)).hexdigest()[:20]
    body=encoded_payload({'params':params})
    url='https://api.direct.yandex.com/json/v501/reports'
    for attempt in range(4):
        left=deadline-time.monotonic()
        if left<1:fail('DR_BUDGET')
        req=Request(url,data=body,headers={'Authorization':'Bearer '+api._token,'Client-Login':LOGIN,
            'Accept-Language':'ru','Content-Type':'application/json; charset=utf-8','processingMode':'auto',
            'returnMoneyInMicros':'false','skipReportHeader':'true','skipColumnHeader':'false',
            'skipReportSummary':'true'},method='POST')
        try:
            with api.opener.open(req,timeout=min(15,left)) as res:
                code=res.status
                wait=res.headers.get('retryIn') or res.headers.get('Retry-After') or '5'
                raw=res.read(65537)
        except HTTPError as exc:
            code=exc.code
            try:raw=exc.read(65537)
            finally:exc.close()
            wait='5'
        out['http'].append(code)
        if len(raw)>65536 or api._token.encode() in raw:
            fail('DR_UNSAFE_RESPONSE')
        if code==200:
            out['rows']=dr_parse(raw,model,ids,out['metric'])
            out['response_sha256']=hashlib.sha256(raw).hexdigest()
            return
        if code not in (201,202):
            try:err=json.loads(raw)['error']['error_code']
            except (ValueError,TypeError,KeyError):err=None
            if type(err) is int and 0<=err<=999999:
                out['api_error_code']=err
            fail('DR_HTTP')
        if attempt==3 or not re.fullmatch(r'[0-9]{1,4}',str(wait)):
            fail('DR_PENDING')
        delay=max(1,int(wait))
        if time.monotonic()+delay+1>=deadline:fail('DR_PENDING')
        time.sleep(delay)

def collect_direct_reports(api,report):
    if (api.calls!=2 or not report.get('client_login_verified') or not report.get('campaigns_verified')
            or LOGIN!='anytour2024tp' or COHORT!=(715826855,715826790,715778593)
            or hasattr(api,'_direct_daily_started')):
        fail('DR_ADMISSION')
    api._direct_daily_started=True
    deadline=min(api.deadline-2,time.monotonic()+70)
    daily=report['direct_daily']=dict(status='PARTIAL',started_at_utc=stamp(),goals=list(DR_GOALS),
        dates=list(DR_DAYS),groups=[],excluded=[],campaign_day_only=True)
    batches={}
    for i,cid in enumerate(COHORT,1):
        row=report['cohort']['campaigns'].get(str(i),{})
        model=row.get('attribution')
        if model not in DR_MODELS or row.get('counter') is not True:
            daily['excluded'].append(str(i))
        else:
            batches.setdefault(model,[]).append(cid)
    for (model,ids),metric in [(pair,m) for pair in batches.items() for m in ['Conversions','Revenue']]:
        out=dict(model=model,metric=metric,indices=[str(COHORT.index(c)+1) for c in ids],http=[],status='PARTIAL')
        daily['groups'].append(out)
        try:
            dr_group(api,model,ids,deadline,out)
            missing=[(i,d) for i in out['indices'] for d in DR_DAYS
                if not any(r['index']==i and r['date']==d for r in out['rows'])]
            out['missing_days']=missing
            out['null_cells']=sum(n is None for r in out['rows'] for n in r['values'].values())
            if not missing and not out['null_cells']:out['status']='COLLECTED'
        except SafeError as ex:
            if ex.code in ('TOTAL_TIME_BUDGET_REACHED','API_REDIRECT_REFUSED'):raise
            if any(h in (401,403,429) for h in out['http']):fail('DIRECT_DENIED_OR_RATE_LIMITED')
            out['reason']=ex.code
        except (URLError,OSError,TimeoutError):
            out['reason']='DR_TRANSPORT'
        except Exception:
            out['reason']='DR_INVALID_RESPONSE'
    if not daily['excluded'] and all(g['status']=='COLLECTED' for g in daily['groups']):
        daily['status']='COLLECTED'
    daily['finished_at_utc']=stamp()

# Group on the reader. Never export raw times, URLs, customers or click identifiers.
def collect_counter(api,report):
    from urllib.parse import urlencode
    from decimal import Decimal
    if (api.calls!=2 or not report.get('client_login_verified') or not report.get('campaigns_verified')
            or LOGIN!='anytour2024tp' or COHORT!=(715826855,715826790,715778593)
            or 'visit_statistics' in report):
        fail('VISIT_REPORT_SCOPE')
    deadline=min(api.deadline-2,time.monotonic()+80)
    out=report['visit_statistics']={'as_of':stamp(),'reports':{}}
    metrics=['ym:s:visits']+['ym:s:goal'+g+suffix for g in DR_GOALS for suffix in ('reaches','visits')]
    metrics+=['ym:s:goal687941321convertedRUBRevenue']
    out['metrics']=metrics
    date='ym:s:date'
    clock='ym:s:dateTime'
    order='ym:s:lastDirectClickOrder'
    engine="ym:s:lastAdvEngine=='ya_direct'"
    landing="ym:s:startURL=@'tour-max.ru/new/max2/'"
    def vector(v):
        if type(v)!=list or len(v)!=len(metrics):
            raise ValueError()
        result=[]
        for i,value in enumerate(v):
            if type(value) not in (int,Decimal) or not 0<=value<10**11:
                raise ValueError()
            u=value*100 if i==len(metrics)-1 else value
            if abs(u-round(u))>Decimal('0.00001'):
                raise ValueError()
            result.append(round(u))
        return result
    out['last_column_unit']='kopeks'
    def get(label,dims,condition):
        if label in out['reports'] or len(out['reports'])>=11:
            fail('COUNTER_BUDGET')
        slot=out['reports'][label]=dict(status='INVALID',http=None)
        left=deadline-time.monotonic()
        if left<1:
            slot['status']='BUDGET'
            return
        p=dict(ids='98615635',date1=DR_DAYS[0],date2=DR_DAYS[1],accuracy='full',
               timezone='+03:00',limit='5000',include_undefined='true',currency='RUB',
               dimensions=','.join(dims),metrics=','.join(metrics),filters=condition)
        req=Request('https://api-metrika.yandex.net/stat/v1/data?'+urlencode(p),
            headers={'Authorization':'OAuth '+api._token,'Accept-Language':'ru'},method='GET')
        try:
            with api.opener.open(req,timeout=min(12,left)) as res:
                slot['http']=res.status
                data=res.read(MAX_RESPONSE+1)
            if len(data)>MAX_RESPONSE or res.status!=200 or api._token.encode() in data:
                return
            obj=json.loads(data,parse_float=Decimal)
            if obj.get('sampled') is not False or obj.get('sample_share',1)!=1:
                slot['status']='SAMPLE'
                return
            if obj.get('total_rows')!=len(obj['data']) or len(obj['data'])>5000:
                slot['status']='TRUNCATED'
                return
            if obj['query']['metrics']!=metrics or obj['query']['dimensions']!=dims:
                return
            group={}
            totals=vector(obj['totals'])
            sums=[0]*len(metrics)
            for row in obj['data']:
                vals=vector(row['metrics'])
                fields=row['dimensions']
                if len(fields)!=len(dims):
                    return
                if dims[0]==date:
                    k=fields[0].get('name')
                    if k not in DR_DAYS:
                        return
                else:
                    d=datetime.strptime(fields[0]['name'],'%Y-%m-%d %H:%M:%S')
                    if d.date().isoformat() not in DR_DAYS:
                        return
                    k='d20' if d.day==20 else 'pre308' if d<datetime(2026,12,21,14,13,48) else 'from308' if d<datetime(2026,12,21,17,10,16) else 'from309'
                if order in dims:
                    cid=str(fields[-1].get('id') or '')
                    index=str(COHORT.index(int(cid))+1) if cid in {str(n) for n in COHORT} else 'other'
                    k+='/'+index
                tally=group.setdefault(k,[0]*len(vals))
                for i,x in enumerate(vals):
                    sums[i]+=x
                    tally[i]+=x
            slot.update(totals=totals,sums=sums,row_count=len(obj['data']))
            if sums!=totals:
                slot['status']='NON_ADDITIVE'
                return
            slot.update(status='OK',counts=group)
        except HTTPError as ex:
            slot.update(status='HTTP',http=ex.code)
            ex.close()
            if ex.code in (401,403,429):
                fail('COUNTER_DENIED_OR_RATE_LIMITED')
        except (URLError,TimeoutError,OSError):
            slot['status']='TRANSPORT'
        except SafeError:
            raise
        except Exception:
            slot['status']='SHAPE'
    # Keep a no-URL daily control. Separate LAST-source from the campaign's AUTO model.
    get('order_day',[date,order],engine)
    get('order_max2_day',[date,order],engine+' AND '+landing)
    get('order_max2_period',[clock,order],engine+' AND '+landing)
    get('engine_max2_period',[clock],engine+' AND '+landing)
    get('engine_max2_day',[date],engine+' AND '+landing)
    for i,cid in enumerate(COHORT,1):
        segment=landing+" AND ym:s:startURL=@'campaign="+str(cid)+"'"
        get('tag_'+str(i),[clock],segment)
        get('tag_order_'+str(i),[clock],segment+" AND "+engine+" AND "+order+"=="+str(cid))
    out['finished_at']=stamp()

def main():
    report = {'schema': 1, 'task_id': TASK_ID, 'client_login': LOGIN,
              'started_at_utc': stamp(), 'status': 'READ_FAILED',
              'server_writes': False, 'advertising_writes': False,
              'database_opened': False, 'token_exported': False,
              'client_login_verified': False, 'campaigns_verified': False,
              'requests': [], 'responses': {}, 'errors': []}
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
        collect_direct_reports(api,report)
        collect_counter(api,report)
        complete=report['direct_daily']['status']=='COLLECTED' and all(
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
