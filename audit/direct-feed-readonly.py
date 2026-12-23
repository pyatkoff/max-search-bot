"""Bounded account reads and daily Direct reports. No changes to the service."""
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
TASK_ID = 'direct-daily-coverage-20261223'
MAX_RESPONSE = 2 * 1024 * 1024
TOTAL_SECONDS = 180
ENV_NAMES = {'YANDEX_OAUTH_TOKEN', 'YANDEX_DIRECT_CLIENT_LOGIN', 'READ_ONLY', 'YANDEX_DIRECT_SANDBOX'}
CLIENT_PAYLOAD = {'method': 'get', 'params': {'FieldNames': ['Login', 'ClientId']}}
FEED_PAYLOAD = {'method': 'get', 'params': {
    'FieldNames': ['Id', 'UpdatedAt', 'SourceType', 'Status',
                   'NumberOfItems', 'CampaignIds'],
    'Page': {'Limit': 50, 'Offset': 0}}}
COHORT = (715826855,715826790,715778593,715826656)
def select(keys, **options):
    return {'method':'get','params':{'SelectionCriteria':{keys:list(COHORT)},'Page':{'Limit':1000,'Offset':0},**options}}
CAMP = {'method':'get','params':dict(SelectionCriteria={},Page={'Limit':1000,'Offset':0},
              FieldNames=['Id','State','Status','Type','TimeZone','EndDate','DailyBudget','StatusPayment','StatusClarification','TimeTargeting','StartDate'],
              UnifiedCampaignFieldNames=['CounterIds','BiddingStrategy'],
              TextCampaignFieldNames=['CounterIds','BiddingStrategy'])}
ADS = select('CampaignIds',FieldNames=['Id','CampaignId','AdGroupId','Type','State','Status'],
             ShoppingAdFieldNames=['FeedId','FeedProcessingStatus'],
             ListingAdFieldNames=['FeedId','FeedProcessingStatus'])
GROUPS = select('CampaignIds',FieldNames=['Id','CampaignId','Type','Status','ServingStatus'],
                TextAdGroupFeedParamsFieldNames=['FeedId'])
FIXED_CALLS = (('clients', CLIENT_PAYLOAD), ('campaigns',CAMP), ('feeds', FEED_PAYLOAD), ('ads',ADS), ('adgroups',GROUPS))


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
    """Bounded report and inventory reads on the verified account."""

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
        if not isinstance(payload,dict) or not (payload.get('method')=='get' or
                (service=='changes' and payload.get('method')=='checkCampaigns')):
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
        record = {'service': allowed_service, 'api_method': payload['method'],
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


def daily(api,ids,report):
    import hashlib
    if not report.get('client_login_verified') or not ids or len(ids)>400:
        fail('CAMPAIGN_SCOPE')
    fields=['Date','CampaignId','Impressions','Clicks','Cost']
    params=dict(SelectionCriteria=dict(DateFrom='2026-12-14',DateTo='2026-12-23',
              Filter=[dict(Field='CampaignId',Operator='IN',Values=list(map(str,ids)))]),
              FieldNames=fields,ReportType='CAMPAIGN_PERFORMANCE_REPORT',DateRangeType='CUSTOM_DATE',
              Format='TSV',IncludeVAT='NO')
    params['ReportName']='Daily-'+hashlib.sha256(encoded_payload(params)).hexdigest()[:20]
    body=encoded_payload({'params':params})
    out=report['daily']={'status':'PARTIAL','http':[]}
    deadline=min(api.deadline-3,time.monotonic()+80)
    for attempt in range(5):
        left=deadline-time.monotonic()
        if left<1:fail('DR_BUDGET')
        req=Request(BASE+'reports',data=body,headers={'Authorization':'Bearer '+api._token,'Client-Login':LOGIN,
            'Accept-Language':'ru','Content-Type':'application/json; charset=utf-8','processingMode':'auto',
            'returnMoneyInMicros':'true','skipReportHeader':'true','skipColumnHeader':'false',
            'skipReportSummary':'true'},method='POST')
        try:
            with api.opener.open(req,timeout=min(30,left)) as res:
                code=res.status
                wait=res.headers.get('retryIn') or res.headers.get('Retry-After') or '5'
                raw=res.read(MAX_RESPONSE+1)
        except HTTPError as exc:
            code=exc.code
            try:raw=exc.read(MAX_RESPONSE+1)
            finally:exc.close()
            wait='5'
        out['http'].append(code)
        if len(raw)>MAX_RESPONSE or api._token.encode() in raw:fail('DR_UNSAFE_RESPONSE')
        if code==200 and not raw.lstrip().startswith(b'{'):
            out['rows']=parse_daily(raw,ids,fields)
            out['response_sha256']=hashlib.sha256(raw).hexdigest()
            out['status']='OK'
            return
        if code not in (201,202):
            try:err=json.loads(raw)['error']['error_code']
            except (ValueError,TypeError,KeyError):err=None
            if type(err) is int and 0<=err<=999999:out['api_error_code']=err
            fail('DR_HTTP')
        if attempt==4 or not re.fullmatch(r'[0-9]{1,4}',str(wait)):fail('DR_PENDING')
        delay=max(1,int(wait))
        if time.monotonic()+delay+1>=deadline:fail('DR_PENDING')
        time.sleep(delay)


def parse_daily(raw,ids,fields):
    lines=raw.decode('utf-8-sig').splitlines()
    if not lines or lines[0].split('\t')!=fields or len(lines)>1+len(ids)*10:fail('DR_HEADER')
    rows={}
    for line in lines[1:]:
        if not line:continue
        row=line.split('\t')
        if len(row)!=5 or not re.fullmatch('2026-12-(1[4-9]|2[0-3])',row[0]):fail('DR_DAY')
        if not all(re.fullmatch('[0-9]{1,16}',n) for n in row[1:]):fail('DR_VALUE')
        cid=int(row[1])
        part=rows.setdefault(row[0],{})
        if cid not in ids or cid in part:fail('DR_DUPLICATE_OR_FOREIGN')
        part[cid]=list(map(int,row[2:]))
    return rows

def tag(s):
    return s if isinstance(s,str) and re.fullmatch('[A-Z_]{1,60}',s) else 'UNKNOWN'


def details(api,report,ids):
    global FIXED_CALLS
    for after in ('2026-12-20T21:00:00Z','2026-12-21T21:00:00Z','2026-12-22T21:00:00Z'):
        event={'method':'checkCampaigns','params':{'Timestamp':after}}
        FIXED_CALLS+= (('changes',event),)
        try:
            resp=api.post('changes',event)['result']
            changes={}
            for item in resp['Campaigns']:
                if item.get('CampaignId') in ids:
                    changes[item['CampaignId']]=[tag(x) for x in item['ChangesIn']]
            report.setdefault('since',{})[after]=changes
        except SafeError as exc:
            report['errors'].append({'code':exc.code})
        except Exception:
            report['errors'].append({'code':'BAD_CHANGESET'})
    missing=[i for i in ids if not report['scope'][i]['counter'] and i not in COHORT]
    if not missing or len(missing)>200:return
    q={'method':'get','params':{'SelectionCriteria':{'CampaignIds':missing},'Page':{'Limit':2500,'Offset':0},
          'FieldNames':['CampaignId','Type','State','Status'],'TextAdFieldNames':['Href'],
          'ListingAdFieldNames':['FeedId'],'ShoppingAdFieldNames':['FeedId']}}
    FIXED_CALLS+=(('ads',q),)
    result=api.post('ads',q)['result']
    labels=report['destinations']={}
    report['destinations_complete']=not bool(result.get('LimitedBy'))
    for ad in result.get('Ads',[]):
        cid=ad.get('CampaignId')
        if cid not in missing:fail('WRONG_COVERAGE_SCOPE')
        if ad.get('State')!='ON':continue
        info=ad.get('ShoppingAd') or ad.get('ListingAd') or {}
        link=(ad.get('TextAd') or {}).get('Href') or ''
        u=urlsplit(link)
        kind='other'
        if u.hostname in ('max.ru','web.max.ru','www.max.ru'):
            kind='mini_app' if 'startapp=' in u.query else 'max'
        elif u.hostname in ('t.me','telegram.me'):kind='telegram'
        elif u.hostname in ('anytour.online','anytoour.ru','tour-max.ru','anytour.ru'):kind='site'
        if type(info.get('FeedId')) is int:kind='feed_'+str(info['FeedId'])
        part=labels.setdefault(cid,{})
        part[kind]=part.get(kind,0)+1


def read_delivery(api,report):
    if api.calls!=1 or not report.get('client_login_verified'):fail('CLIENT_NOT_VERIFIED')
    inventory=api.post('campaigns',CAMP)['result']
    if inventory.get('LimitedBy') or len(inventory.get('Campaigns',[]))>1000:fail('INVENTORY_TRUNCATED')
    campaigns=report['scope']={}
    for c in inventory['Campaigns']:
        cid=c['Id']
        settings=c.get('UnifiedCampaign') or c.get('TextCampaign') or {}
        if c.get('Status')=='DRAFT' and cid not in COHORT:continue
        if type(cid) is not int or cid<=0 or cid in campaigns:fail('SCOPE_MISMATCH')
        if (c.get('EndDate') or '9999')<'2026-12-14' and cid not in COHORT:continue
        cfg=campaigns[cid]={'state':tag(c.get('State')),'status':tag(c.get('Status')),'type':tag(c.get('Type')),
            'payment':tag(c.get('StatusPayment')),'moscow':c.get('TimeZone')=='Europe/Moscow',
            'counter':98615635 in (settings.get('CounterIds') or {}).get('Items',[])}
        text=c.get('StatusClarification') or ''
        cfg['clarification']=text if re.fullmatch(r'[а-яА-ЯёЁ .!,()—–-]{1,140}',text) else None
        cfg['schedule_entries']=len(((c.get('TimeTargeting') or {}).get('Schedule') or {}).get('Items',[]))
        start=c.get('StartDate') or ''
        if re.fullmatch('[0-9]{4}-[0-9]{2}-[0-9]{2}',start):cfg['start']=start
        amount=(c.get('DailyBudget') or {}).get('Amount')
        if type(amount) is int and amount>=0:cfg['daily']=amount
        for channel in ('Search','Network'):
            strategy=(settings.get('BiddingStrategy') or {}).get(channel) or {}
            cfg[channel]=tag(strategy.get('BiddingStrategyType'))
            for v in strategy.values():
                if isinstance(v,dict) and type(v.get('WeeklySpendLimit')) is int:
                    cfg[channel+'_weekly']=v['WeeklySpendLimit']
    ids=sorted(campaigns)
    extra=[i for i in ids if not campaigns[i]['counter'] and i not in COHORT]
    if extra:daily(api,extra,report)
    else:report['daily']={'status':'OK','rows':{}}

    try:
        index=api.post('feeds',FEED_PAYLOAD)['result']
        report['feeds_complete']=not bool(index.get('LimitedBy'))
        feeds=report['feeds']={}
        for feed in index.get('Feeds',[]):
            matches=sorted(set((feed.get('CampaignIds') or {}).get('Items',[]))&set(ids))
            if type(feed.get('Id')) is not int or (not matches and feed['Id']!=3978204):continue
            updated=feed.get('UpdatedAt')
            feeds[feed['Id']]={'linked':matches,'status':tag(feed.get('Status')),
                'updated':updated if type(updated) is str and re.fullmatch('[0-9T: +Z.-]{10,40}',updated) else None,
                'items':feed.get('NumberOfItems') if type(feed.get('NumberOfItems')) is int else None}
        result=api.post('ads',ADS)['result']
        report['ads_complete']=not bool(result.get('LimitedBy'))
        ads=report['ads']={}
        for ad in result.get('Ads',[]):
            if ad.get('CampaignId') not in COHORT:fail('AD_OUT_OF_SCOPE')
            info=ad.get('ShoppingAd') or ad.get('ListingAd') or {}
            if type(info.get('FeedId')) is int:report.setdefault('ad_feed',{})[ad['CampaignId']]=info['FeedId']
            field=':'.join(map(tag,[ad.get('State'),ad.get('Status'),ad.get('Type'),info.get('FeedProcessingStatus')]))
            bucket=ads.setdefault(ad['CampaignId'],{})
            bucket[field]=bucket.get(field,0)+1
        groups=api.post('adgroups',GROUPS)['result']
        report['groups_complete']=not bool(groups.get('LimitedBy'))
        totals=report['groups']={}
        for group in groups.get('AdGroups',[]):
            if group.get('CampaignId') not in COHORT:fail('GROUP_SCOPE')
            t=totals.setdefault(group['CampaignId'],{})
            key=tag(group.get('ServingStatus'))
            t[key]=t.get(key,0)+1
        details(api,report,ids)
    except SafeError as e:
        report['errors'].append({'code':e.code})
    except Exception:
        report['errors'].append({'code':'DETAILS_FAILED'})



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
        read_delivery(api,report)
        complete=report['daily']['status']=='OK' and not report['errors']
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
