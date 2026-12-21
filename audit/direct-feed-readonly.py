"""Fixed-account, GET-method-only Direct import / Metrika target verification.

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
TASK_ID = 'direct-max2-hotel-observation-20261221'
MAX_RESPONSE = 2 * 1024 * 1024
TOTAL_SECONDS = 180
ENV_NAMES = {'YANDEX_OAUTH_TOKEN', 'YANDEX_DIRECT_CLIENT_LOGIN', 'READ_ONLY', 'YANDEX_DIRECT_SANDBOX'}
CLIENT_PAYLOAD = {'method': 'get', 'params': {'FieldNames': ['Login', 'ClientId']}}
FEED_PAYLOAD = {'method': 'get', 'params': {
    'FieldNames': ['Id', 'UpdatedAt', 'SourceType', 'Status',
                   'NumberOfItems', 'CampaignIds'],
    'UrlFeedFieldNames': ['Url', 'RemoveUtmTags'],
    'Page': {'Limit': 50, 'Offset': 0}}}
COHORT = (715826855,715826790,715778593,715826656)
def select(keys, **options):
    return {'method':'get','params':{'SelectionCriteria':{keys:list(COHORT)},'Page':{'Limit':1000,'Offset':0},**options}}
CAMP = select('Ids', FieldNames=['Id','State','Status','Type','TimeZone'],
              UnifiedCampaignFieldNames=['CounterIds','PriorityGoals','BiddingStrategy','AttributionModel'],
              TextCampaignFieldNames=['CounterIds','PriorityGoals','BiddingStrategy','AttributionModel'])
ADS = select('CampaignIds',FieldNames=['Id','CampaignId','AdGroupId','Type','State','Status'],
             ShoppingAdFieldNames=['FeedId','FeedProcessingStatus','FeedFilterConditions'],
             ListingAdFieldNames=['FeedId','FeedProcessingStatus','FeedFilterConditions'])
GROUPS = select('CampaignIds',FieldNames=['Id','CampaignId','Type','Status','ServingStatus'],
                TextAdGroupFeedParamsFieldNames=['FeedId'])
FIXED_CALLS = (('clients', CLIENT_PAYLOAD), ('feeds', FEED_PAYLOAD), ('campaigns',CAMP), ('ads',ADS), ('adgroups',GROUPS))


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
    feed_body = api.post('feeds', FEED_PAYLOAD)
    feeds = feed_body['result'].get('Feeds')
    if not isinstance(feeds, list) or len(feeds) > 50:
        fail('FEED_CATALOG_SHAPE_OR_BOUND')
    seen = set()
    matches = []
    # Preserve only the relevant import results and aggregate visibility of source types.
    expected = COHORT
    mapping = {}
    histogram = {}
    report['responses'] = {'matches':matches, 'sources':histogram}
    for feed in feeds:
        if not isinstance(feed,dict) or type(feed.get('Id')) is not int or feed['Id'] <= 0 or feed['Id'] in seen:
            fail('BAD_FEED_ID')
        seen.add(feed['Id'])
        def enum(value):
            if type(value) is str and re.fullmatch('[A-Z_]{1,28}',value):
                return value
            return 'OTHER'
        source_type=enum(feed.get('SourceType'))
        histogram[source_type]=histogram.get(source_type,0)+1
        data=feed.get('UrlFeed')
        raw=data.get('Url') if type(data) is dict else None
        kind='none'
        if type(raw) is str:
            url=urlsplit(raw)
            if url.hostname == 'app.anytoour.ru' and not url.username and not url.password and url.scheme in ('http','https'):
                match=re.fullmatch(r'/feed/hotel-posts-(max|all|telegram)[.]xml',url.path)
                if match:
                    kind=match.group(1)
        campaigns=feed.get('CampaignIds')
        items=campaigns.get('Items') if type(campaigns) is dict else ([] if campaigns is None else None)
        valid=type(items) is list and all(type(n) is int and n>0 for n in items)
        overlap=[k+1 for k,n in enumerate(expected) if valid and n in items]
        mapping[feed['Id']]=kind if kind!='none' and raw=='https://app.anytoour.ru/feed/hotel-posts-'+kind+'.xml' else 'other'
        if kind=='none' and not overlap:
            continue
        stamp=feed.get('UpdatedAt')
        number=feed.get('NumberOfItems')
        matches.append({'kind':kind, 'source':source_type, 'exact':kind!='none' and raw=='https://app.anytoour.ru/feed/hotel-posts-'+kind+'.xml',
                        'status':enum(feed.get('Status')), 'count':number if type(number) is int and number>=0 else None,
                        'updated':stamp if type(stamp) is str and re.fullmatch(r'[0-9 TZ+:.-]{10,40}',stamp) else None,
                        'campaigns':len(set(items)) if valid else None,'matched':overlap,
                        'remove_utm':enum(data.get('RemoveUtmTags')) if type(data) is dict else None})
    report['feed_count'] = len(feeds)
    if feed_body['result'].get('LimitedBy') is not None:
        fail('FEED_CATALOG_TRUNCATED')
    report['feed_catalog_complete'] = True
    stats = {'campaigns':{},'ads':{},'groups':{}}
    report['cohort']=stats
    def goal_ids(v):
        if isinstance(v,dict):
            for k,sub in v.items():
                if k in ('GoalId','GoalIds') and type(sub) in (str,int) and str(sub).isdigit():
                    yield int(sub)
                else:
                    yield from goal_ids(sub)
        elif isinstance(v,list):
            for sub in v:
                yield from goal_ids(sub)
    def feed_id(source):
        if source is None:return 'none'
        return mapping.get(source,'unmapped')
    def aggregate(service,rows,label):
        data=rows['result']
        if data.get('LimitedBy') is not None or not isinstance(data.get(label),list) or len(data[label])>1000:
            fail('COHORT_INCOMPLETE')
        known=set()
        for row in data[label]:
            oid=row.get('Id')
            cid=oid if service=='campaigns' else row.get('CampaignId')
            if cid not in COHORT or type(oid) is not int or oid in known:
                fail('COHORT_MISMATCH')
            known.add(oid)
            index=str(COHORT.index(cid)+1)
            typ=enum(row.get('Type'))
            if service=='campaigns':
                x=row.get('UnifiedCampaign') or row.get('TextCampaign') or {}
                goals=set(goal_ids(x))
                stats[service][index]=dict(state=enum(row.get('State')),status=enum(row.get('Status')),type=typ,
                    attribution=enum(x.get('AttributionModel')),
                    timezone=row.get('TimeZone') if isinstance(row.get('TimeZone'),str) and re.fullmatch(r'[A-Za-z0-9/_+.-]{1,48}',row.get('TimeZone')) else None,
                    counter=98615635 in ((x.get('CounterIds') or {}).get('Items') or []),
                    bidding_goals=sorted(set(goal_ids(x.get('BiddingStrategy')))),
                    priority_goals=sorted(set(goal_ids(x.get('PriorityGoals')))),
                    max2_goals=sorted({687931224,687941321}&goals),other_goals=len(goals-{687931224,687941321}))
            else:
                if service=='ads':
                    link=row.get('ShoppingAd') or row.get('ListingAd') or {}
                    filters=bool((link.get('FeedFilterConditions') or {}).get('Items'))
                    state=enum(row.get('State'))+'/'+enum(link.get('FeedProcessingStatus'))+('/filtered' if filters else '')
                else:
                    link=row.get('TextAdGroupFeedParams') or {}
                    state=enum(row.get('ServingStatus'))
                sig='/'.join([index,typ,enum(row.get('Status')),state,feed_id(link.get('FeedId'))])
                stats[service][sig]=stats[service].get(sig,0)+1
        if service=='campaigns' and known!=set(COHORT):stats['missing']=len(set(COHORT)-known)
    aggregate('campaigns',api.post('campaigns',CAMP),'Campaigns')
    aggregate('ads',api.post('ads',ADS),'Ads')
    aggregate('groups',api.post('adgroups',GROUPS),'AdGroups')
    wanted={g for x in stats['campaigns'].values() if x['counter'] for k in ('bidding_goals','priority_goals') for g in x[k] if g>0}
    wanted.update(map(int,DR_GOALS))
    if not wanted or len(wanted)>20 or api.calls!=5:
        return
    target='https://api-metrika.yandex.net/management/v1/counter/98615635/goals'
    req=Request(target,headers={'Authorization':'OAuth '+api._token,'Accept-Language':'ru'},method='GET')
    diag={'http':None,'matched':{}}
    report['metrika']=diag
    try:
        with api.opener.open(req,timeout=15) as response:
            diag['http']=response.status
            data=response.read(MAX_RESPONSE+1)
        if diag['http']!=200 or len(data)>MAX_RESPONSE or api._token.encode() in data:
            return
        rows=json.loads(data)['goals']
        if not isinstance(rows,list) or len(rows)>200 or len({v['id'] for v in rows})!=len(rows):
            return
        for row in rows:
            if type(row.get('id')) is int and row['id'] in wanted and isinstance(row.get('name'),str):
                label=row['name']
                if len(label)<=110 and label.isprintable():
                    diag['matched'][str(row['id'])]=label
    except HTTPError as e:
        diag['http']=e.code
        e.close()
    except Exception:
        diag['http']=None
        diag['matched']={}


# Direct performance is a daily, campaign-level view, not a joined visit ledger.
DR_GOALS=('678187097','687931224','687941321')
DR_DAYS=('2026-12-20','2026-12-21')
DR_MODELS=('AUTO','LC','FCCD','LSCCD')
DR_FIELDS=('Date','CampaignId','Impressions','Clicks','Conversions')

def dr_parse(raw,model,ids):
    import csv,io
    if model not in DR_MODELS:
        fail('DR_MODEL')
    reader=csv.reader(io.StringIO(raw.decode('utf-8-sig')),delimiter='\t',strict=True)
    head=next(reader,[])
    conv={g:'Conversions_'+g+'_'+model for g in DR_GOALS}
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
                         clicks=int(row['Clicks']),conversions=counts))
    return data

def dr_group(api,model,ids,deadline,out):
    import hashlib
    if model not in DR_MODELS or not ids or tuple(ids)!=tuple(c for c in COHORT if c in ids):
        fail('DR_SCOPE')
    params=dict(SelectionCriteria=dict(DateFrom=DR_DAYS[0],DateTo=DR_DAYS[1],
              Filter=[dict(Field='CampaignId',Operator='IN',Values=list(map(str,ids)))]),
              Goals=list(DR_GOALS),AttributionModels=[model],FieldNames=list(DR_FIELDS),
              ReportType='CAMPAIGN_PERFORMANCE_REPORT',DateRangeType='CUSTOM_DATE',
              Format='TSV',IncludeVAT='NO')
    params['ReportName']='AnyTour-daily-'+hashlib.sha256(encoded_payload(params)).hexdigest()[:20]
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
            out['rows']=dr_parse(raw,model,ids)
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
    if (api.calls!=5 or not report.get('client_login_verified') or not report.get('feed_catalog_complete')
            or LOGIN!='anytour2024tp' or COHORT!=(715826855,715826790,715778593,715826656)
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
    for model,ids in batches.items():
        out=dict(model=model,indices=[str(COHORT.index(c)+1) for c in ids],http=[],status='PARTIAL')
        daily['groups'].append(out)
        try:
            dr_group(api,model,ids,deadline,out)
            missing=[(i,d) for i in out['indices'] for d in DR_DAYS
                if not any(r['index']==i and r['date']==d for r in out['rows'])]
            out['missing_days']=missing
            out['null_cells']=sum(n is None for r in out['rows'] for n in r['conversions'].values())
            if not missing and not out['null_cells']:out['status']='COLLECTED'
        except SafeError as ex:
            if ex.code in ('TOTAL_TIME_BUDGET_REACHED','API_REDIRECT_REFUSED'):raise
            out['reason']=ex.code
        except (URLError,OSError,TimeoutError):
            out['reason']='DR_TRANSPORT'
        except Exception:
            out['reason']='DR_INVALID_RESPONSE'
    if not daily['excluded'] and all(g['status']=='COLLECTED' for g in daily['groups']):
        daily['status']='COLLECTED'
    daily['finished_at_utc']=stamp()


# Aggregate only. Never return URLs, timestamps of individual visits, campaign
# names, user parameters, or API response text in the encrypted output.
def collect_counter(api,report):
    import math
    from urllib.parse import urlencode
    if (api.calls!=5 or not report.get('client_login_verified') or not report.get('feed_catalog_complete')
            or LOGIN!='anytour2024tp' or tuple(COHORT)!=(715826855,715826790,715778593,715826656)
            or 'visit_statistics' in report):
        fail('VISIT_REPORT_SCOPE')
    deadline=min(api.deadline-76,time.monotonic()+70)
    out=report['visit_statistics']={'as_of':stamp(),'reports':{}}
    date='ym:s:date'
    clock='ym:s:dateTime'
    visits='ym:s:visits'
    param='ym:s:paramsLevel3'
    numbers=[visits]+['ym:s:goal'+g+suffix for g in DR_GOALS for suffix in ('reaches','visits')]
    landing="ym:s:startURL=@'tour-max.ru/new/max2/'"
    mark="ym:s:paramsLevel1=='max2_timing_v1' AND ym:s:paramsLevel2=='ready'"
    def get(label,dims,metrics,filters):
        slot=out['reports'][label]=dict(status='INVALID',http=None)
        if len(out['reports'])>13:fail('COUNTER_BUDGET')
        left=deadline-time.monotonic()
        if left<1:slot['status']='BUDGET';return
        p=dict(ids='98615635',date1='2026-12-20',date2='2026-12-21',accuracy='full',
               limit='10000',currency='RUB',include_undefined='true',dimensions=','.join(dims),metrics=','.join(metrics))
        if filters:p['filters']=filters
        req=Request('https://api-metrika.yandex.net/stat/v1/data?'+urlencode(p),
            headers={'Authorization':'OAuth '+api._token,'Accept-Language':'ru'},method='GET')
        try:
            with api.opener.open(req,timeout=min(14,left)) as res:
                slot['http']=res.status
                data=res.read(MAX_RESPONSE+1)
            if len(data)>MAX_RESPONSE or res.status!=200 or api._token.encode() in data:return
            obj=json.loads(data)
            if obj.get('sampled') is not False or obj.get('sample_share',1)!=1:slot['status']='SAMPLE';return
            if obj.get('total_rows')!=len(obj['data']) or len(obj['data'])>10000:slot['status']='TRUNCATED';return
            if obj['query']['metrics']!=metrics or len(obj['totals'])!=len(metrics):return
            group={}
            for row in obj['data']:
                vals=row['metrics'];fields=row['dimensions']
                if len(fields)!=len(dims) or len(vals)!=len(metrics):return
                if any(type(x) not in (int,float) or not math.isfinite(x) or x<0 or int(x)!=x for x in vals):return
                keys=[]
                for name,item in zip(dims,fields):
                    if name==date:
                        d=item.get('name')
                        if d not in DR_DAYS:return
                        keys.append(d)
                    elif name==clock:
                        dt=datetime.strptime(item['name'],'%Y-%m-%d %H:%M:%S')
                        if dt.date().isoformat() not in DR_DAYS:return
                        keys.append('d20' if dt.day==20 else 'pre305' if dt<datetime(2026,12,21,9,8,6) else 'post305')
                    elif name.endswith('DirectClickOrder'):
                        cid=str(item.get('id') or '')
                        keys.append(str(COHORT.index(int(cid))+1) if cid in {str(c) for c in COHORT} else 'unassigned_or_other')
                    elif name==param:
                        v=item.get('name')
                        keys.append(v if v in ('le700','701_900','901_1200','1201_2000','gt2000','timeout') else 'other')
                    else:return
                a=group.setdefault('/'.join(keys),[0]*len(vals))
                for i,x in enumerate(vals):a[i]+=int(x)
            # Visit parameters can contain several measured buckets per visit.
            if param not in dims and any(sum(v[i] for v in group.values())!=total for i,total in enumerate(obj['totals'])):
                slot['status']='NON_ADDITIVE';return
            if any(type(x) not in (int,float) or x!=int(x) or x<0 for x in obj['totals']):return
            slot.update(status='OK',totals=obj['totals'],counts=group,metrics=metrics)
        except HTTPError as ex:
            slot.update(status='HTTP',http=ex.code);ex.close()
        except (URLError,TimeoutError,OSError):slot['status']='TRANSPORT'
        except SafeError:raise
        except Exception:slot['status']='SHAPE'
    get('max2',[clock],numbers,landing)
    get('max2_pair',[clock],numbers,landing+" AND ym:s:goal==687931224 AND ym:s:goal==687941321")
    get('timings',[clock,param],[visits],mark)
    if out['reports']['timings']['status']!='OK':get('timings_day',[date,param],[visits],mark)
    for attr in ('last','cross_device_last_significant','lastsign'):
        dim='ym:s:'+attr+'DirectClickOrder'
        engine='ym:s:'+attr+"AdvEngine=='ya_direct'"
        get('ads_'+attr,[date,dim],numbers,engine)
        if out['reports']['ads_'+attr]['status']!='OK':continue
        get('entry_'+attr,[clock,dim],numbers,engine+' AND '+landing)
        if attr=='last':
            get('both_last',[clock,dim],numbers,engine+' AND '+landing+" AND ym:s:goal==687931224 AND ym:s:goal==687941321")
        if attr=='cross_device_last_significant':break
    out['finished_at']=stamp()

def main():
    report = {'schema': 1, 'task_id': TASK_ID, 'client_login': LOGIN,
              'started_at_utc': stamp(), 'status': 'READ_FAILED',
              'server_writes': False, 'advertising_writes': False,
              'database_opened': False, 'token_exported': False,
              'client_login_verified': False, 'feed_catalog_complete': False,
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
        collect_counter(api,report)
        collect_direct_reports(api, report)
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
