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
TASK_ID = 'direct-max2-offer-summary-20261221'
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
    params['ReportName']='AnyTour-MAX2-offers-'+hashlib.sha256(encoded_payload(params)).hexdigest()[:20]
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

# Only verified public offer/pair IDs leave the reader, as aggregate cells.
# Canonical and alternative numeric posts from reviewed MAX2 catalogue #310.
PUBLIC_OFFERS = {
    106: (1042, 3841),
    108: (1625,),
    109: (254, 3988),
    110: (237, 4147),
    111: (355, 3842),
    113: (1624,),
    114: (1043, 3843),
    124: (1058, 4478),
    125: (239, 4012),
    129: (348, 445),
    132: (240, 3605),
    133: (1626, 3989),
    134: (1061, 4480),
    139: (367,),
    140: (525, 4340),
    143: (2421,),
    150: (233, 3938),
    159: (1669,),
    163: (159, 356),
    164: (2451,),
    165: (353, 417),
    172: (234, 4144),
    173: (236, 4146),
    174: (217, 3574),
    178: (241, 3948),
    195: (1361, 3990),
    206: (1378, 3960),
    212: (1283,),
    213: (1298,),
    218: (1495, 3660),
    228: (),
    231: (1322, 3961),
    232: (201, 4132),
    233: (202, 4133),
    234: (2424,),
    235: (340, 1164),
    236: (2382, 3976),
    237: (182, 4125),
    240: (116, 3664),
    241: (115, 3739),
    245: (299, 1386),
    246: (298, 3959),
    247: (516, 3939),
    249: (315, 3637),
    250: (342, 4091),
    253: (375, 3659),
    254: (1333,),
    260: (319, 3611),
    262: (186, 4127),
    263: (262, 3991),
    264: (295, 4174),
    265: (207, 4138),
    266: (1668, 3962),
    267: (301, 3881),
    268: (117, 3992),
    269: (285, 4180),
    272: (318, 3993),
    273: (320, 1716),
    275: (235, 4145),
    278: (297, 4162),
    280: (205, 4136),
    281: (307, 3707),
    282: (339, 1171),
    287: (279, 3994),
    288: (1045, 3963),
    293: (255, 3741),
    302: (549, 3995),
    306: (1622,),
    307: (2427,),
    310: (68, 4092),
    315: (316, 2658),
    325: (1325, 3665),
    328: (334, 1365),
    330: (2277,),
    331: (2274,),
    340: (700, 4378),
    341: (699, 3669),
    342: (83, 368),
    343: (1355,),
    344: (1680,),
    352: (794, 3670),
    356: (2501,),
    357: (2439,),
    358: (215, 3846),
    359: (2447,),
    365: (828, 4428),
    371: (242, 3964),
    372: (2521,),
    380: (604,),
    381: (71,),
    382: (341, 1160),
    383: (221, 4142),
    384: (306, 3748),
    386: (529, 3952),
    389: (253, 3996),
    393: (257, 3997),
    408: (324, 3742),
    415: (23, 1046),
    416: (168, 4123),
    418: (1265, 3666),
    432: (1356,),
    435: (280, 4072),
    438: (2408,),
    441: (326, 3998),
    443: (1358, 4102),
    454: (208, 3978),
    456: (206, 4137),
    462: (494,),
    464: (345, 1140),
    465: (317, 3979),
    466: (1057, 3928),
    468: (1314,),
    469: (69, 3606),
    473: (1376,),
    475: (1375,),
    476: (146, 4121),
    478: (170, 4124),
    482: (145, 4252),
    483: (1282, 3965),
    488: (85, 362),
    497: (1321, 3999),
    498: (140, 4118),
    501: (566, 4351),
    502: (567, 4352),
    512: (550, 4348),
    513: (539, 4000),
    516: (),
    526: (1832,),
    537: (2674,),
    538: (1806,),
    541: (2089,),
    542: (1864,),
    547: (1400, 3662),
    548: (1443,),
    557: (2679,),
    574: (2002,),
    581: (2913,),
    595: (2003,),
    596: (1865,),
    598: (1812,),
    599: (1833, 4001),
    613: (477, 4332),
    630: (1983,),
    632: (2004, 4002),
    649: (1866,),
    650: (2911,),
    660: (1962,),
    669: (1813,),
    677: (2920,),
    681: (1114, 4502),
    682: (2786,),
    685: (1844,),
    689: (1845,),
    697: (1846,),
    703: (492,),
    706: (1867, 4003),
    712: (2770,),
    713: (698, 3936),
    728: (2921,),
    748: (515, 4339),
    761: (1847,),
    765: (1868,),
    766: (1984,),
    768: (1869, 3966),
    772: (2690,),
    773: (2675,),
    791: (1848,),
    792: (1807,),
    796: (2019,),
    797: (1958,),
    800: (541,),
    817: (1126, 4504),
    818: (1301,),
    825: (1870,),
    839: (1959,),
    843: (2677,),
    877: (),
    932: (1281, 4004),
    948: (1297, 4005),
    949: (986,),
    954: (889, 3863),
    955: (888, 4006),
    956: (923,),
    961: (806, 4419),
    964: (620, 4362),
    967: (1334,),
    968: (1337,),
    969: (502,),
    970: (941,),
    973: (1256,),
    975: (615, 4007),
    981: (673,),
    983: (1320,),
    990: (831,),
    996: (755, 3940),
    1000: (2502,),
    1004: (1011, 4466),
    1013: (1311,),
    1014: (793, 4417),
    1015: (846, 4433),
    1026: (633, 4363),
    1028: (1640,),
    1029: (863,),
    1031: (1187,),
    1032: (883, 4008),
    1033: (528, 4009),
    1035: (475, 3980),
    1042: (937, 1717),
    1051: (989, 4457),
    1055: (942, 4013),
    1064: (2526,),
    1065: (512,),
    1067: (655, 4010),
    1070: (810, 4422),
    1071: (1641,),
    1074: (488, 3663),
    1077: (134, 4115),
    1078: (2460,),
    1083: (2481,),
    1095: (458, 4324),
    1096: (712, 3967),
    1100: (436, 4022),
    1101: (753,),
    1105: (807, 3981),
    1108: (2483,),
    1111: (2527,),
    1112: (1304,),
    1124: (944, 3941),
    1126: (885, 4441),
    1133: (4, 399),
    1134: (751,),
    1137: (1184,),
    1139: (788,),
    1140: (636,),
    1141: (790,),
    1142: (791, 4023),
    1143: (580, 4024),
    1145: (729,),
    1146: (135, 4116),
    1148: (1607,),
    1149: (1642, 4025),
    1150: (1611,),
    1151: (391, 4026),
    1154: (940, 4237),
    1165: (919,),
    1173: (903,),
    1183: (736, 4407),
    1186: (899, 4442),
    1189: (993, 4459),
    1196: (988, 4456),
    1198: (917, 4443),
    1199: (409, 4311),
    1201: (918, 4444),
    1203: (637,),
    1212: (1267,),
    1216: (457, 4323),
    1217: (1192,),
    1218: (1025, 4470),
    1221: (583, 4027),
    1228: (750,),
    1236: (854,),
    1246: (809, 4421),
    1253: (2420,),
    1255: (1285,),
    1257: (605, 3968),
    1258: (662, 4367),
    1260: (1230, 3744),
    1273: (813, 4425),
    1287: (757, 4411),
    1291: (76, 373),
    1292: (834,),
    1293: (770,),
    1294: (614,),
    1313: (769, 4014),
    1321: (2318,),
    1330: (1319,),
    1331: (864,),
    1334: (429, 4028),
    1335: (1266,),
    1336: (1010, 4015),
    1337: (603, 4360),
    1338: (1213,),
    1339: (1004, 4461),
    1344: (925, 3610),
    1346: (733,),
    1348: (406, 4310),
    1350: (635,),
    1352: (473, 4329),
    1353: (654,),
    1354: (496, 4335),
    1362: (490, 4334),
    1368: (1249,),
    1369: (1272,),
    1370: (1250,),
    1379: (10, 398),
    1380: (985, 4454),
    1402: (732, 4029),
    1410: (994, 4460),
    1416: (1235,),
    1417: (405, 4309),
    1420: (1212, 4030),
    1421: (1234, 4031),
    1422: (438, 1366),
    1428: (2426,),
    1429: (676, 4032),
    1433: (808, 4420),
    1436: (1008, 4464),
    1439: (710, 4033),
    1440: (901,),
    1449: (36, 387),
    1451: (390, 3982),
    1452: (921,),
    1453: (28, 388),
    1456: (830, 4430),
    1459: (902,),
    1464: (410, 4312),
    1465: (845, 4432),
    1469: (890,),
    1474: (833,),
    1483: (987, 4455),
    1486: (713,),
    1489: (2518,),
    1491: (1236,),
    1493: (939,),
    1494: (829, 4429),
    1501: (787,),
    1507: (692, 4372),
    1512: (660,),
    1517: (2407,),
    1518: (2387,),
    1521: (776,),
    1530: (1300,),
    1531: (1338,),
    1543: (432, 4320),
    1551: (1248,),
    1554: (),
    1555: (1150,),
    1559: (401, 4308),
    1563: (1643,),
    1569: (1270, 3955),
    1579: (1024, 4469),
    1582: (39, 380),
    1583: (16, 392),
    1585: (870,),
    1586: (1005, 4462),
    1588: (618, 4034),
    1589: (2378, 4035),
    1591: (866, 4438),
    1614: (749, 4410),
    1615: (2401,),
    1618: (2522,),
    1647: (1030, 4036),
    1649: (847, 4434),
    1653: (565, 4350),
    1654: (),
    1659: (425, 4315),
    1672: (414, 4314),
    1679: (2462,),
    1683: (2423,),
    1684: (738, 4409),
    1690: (1151,),
    1699: (1153,),
    1702: (1133,),
    1703: (2259,),
    1712: (1029,),
    1715: (430, 4319),
    1716: (849, 4436),
    1959: (1044, 4016),
    1960: (513, 3983),
    1962: (1059, 4479),
    1963: (210, 4185),
    1971: (73, 3937),
    1972: (887, 3824),
    1980: (1667,),
    1981: (122, 4037),
    1983: (269, 4154),
    2006: (2090,),
    2015: (631,),
    2026: (2691,),
    2050: (495,),
    2061: (2692,),
    2074: (1963,),
    2075: (1964,),
    2077: (),
    2139: (2479,),
    2144: (1185,),
    2161: (2381,),
    2175: (1211,),
    2219: (691, 4096),
    2222: (936,),
    2335: (2202,),
    2357: (2336,),
    2404: (2219,),
    2417: (1405,),
    2418: (1406,),
    2424: (2631,),
    2429: (2632,),
    2433: (2651,),
    2435: (1582, 4038),
    2436: (1490, 4039),
    2437: (2570,),
    2444: (1491,),
    2445: (1492,),
    2451: (1465,),
    2457: (1591, 4040),
    2458: (1530, 4041),
    2460: (1426, 4105),
    2462: (2571,),
    2466: (1425,),
    2468: (1407,),
    2469: (466, 4328),
    2470: (1468, 3835),
    2477: (2594,),
    2478: (1791, 4017),
    2479: (1470,),
    2480: (1404,),
    2481: (1583,),
    2483: (2589,),
    2489: (1423,),
    2490: (1529,),
    2491: (1467,),
    2493: (1471, 3612),
    2495: (2338,),
    2497: (2339,),
    2511: (2335,),
    2514: (962,),
    2519: (1705, 4107),
    2522: (2258, 4042),
    2536: (1130, 4506),
    2549: (1689,),
    2553: (1700,),
    2554: (1685,),
    2559: (1127, 3929),
    2569: (1302,),
    2572: (2237,),
    2575: (1342, 3883),
    2583: (2552,),
    2584: (2519,),
    2588: (1533, 3825),
    2590: (2466,),
    2591: (1706,),
    2592: (1734,),
    2593: (2238,),
    2600: (2340,),
    2601: (2239,),
    2602: (2220,),
    2603: (2215,),
    2610: (1536,),
    2611: (1534,),
    2612: (1535,),
    2635: (2298,),
    2643: (2486,),
    2651: (957, 4447),
    2673: (958, 4448),
    2680: (2314,),
    2681: (1735,),
    2685: (2200,),
    2686: (2386,),
    2688: (960, 4449),
    2721: (2261,),
    2791: (973, 4452),
    2794: (2275, 4043),
    2803: (2634,),
    2810: (869,),
    2820: (2716,),
    2822: (2749,),
    2826: (2635,),
    2835: (2717,),
    2921: (2569,),
    2922: (1588,),
    2931: (1537,),
    2936: (1707,),
    2947: (1444,),
    2948: (1550,),
    2968: (2006,),
    2980: (2699,),
    2984: (1808,),
    2986: (2114,),
    2990: (2922,),
    3006: (2092,),
    3018: (2007,),
    3021: (1849,),
    3022: (1824,),
    3405: (402,),
    3415: (619, 3984),
    3418: (2482,),
    3434: (832, 4431),
    3452: (542, 3613),
    3469: (1186,),
    3726: (),
    3737: (),
    4032: (1445,),
    4040: (2794,),
    4053: (2834,),
    4054: (1095, 4018),
    4060: (680, 4044),
    4071: (588, 4359),
    4074: (1097, 4045),
    4076: (2079,),
    4077: (2080,),
    4078: (1093, 4494),
    4079: (1098, 3667),
    4081: (2771,),
    4088: (2912,),
    4090: (2064,),
    4091: (634, 3956),
    4095: (586, 4357),
    4181: (1237, 3614),
    4184: (1326,),
    4185: (1312,),
    4191: (158, 4122),
    4202: (1809,),
    4203: (2115,),
    4235: (2134,),
    4262: (1965,),
    4270: (1871, 3985),
    4283: (1564,),
    4294: (1825,),
    4309: (1826,),
    4339: (2736,),
    4343: (1827,),
    4355: (2695,),
    4403: (2116,),
    4432: (601,),
    4446: (1966,),
    4499: (972, 4451),
    4518: (2442,),
    4522: (1748,),
    4533: (2347,),
    4919: (1930,),
    4920: (2936,),
    4957: (2908,),
    4966: (1907,),
    5389: (1134,),
    5399: (2606,),
    5545: (2294,),
    7443: (1911,),
    7449: (1932,),
    7455: (2810,),
    7458: (1516, 3957),
    7831: (1549,),
    7856: (1828,),
    7897: (1960,),
    7898: (1810,),
    7899: (2710,),
    7935: (1967,),
    7938: (1299,),
    7985: (850,),
    8008: (1115, 4503),
    8019: (2148,),
    8020: (2095, 4046),
    8033: (2739,),
    8053: (526, 4341),
    8094: (1961, 4019),
    8096: (2672,),
    8105: (2127,),
    8114: (2907,),
    8117: (1978,),
    8127: (1985,),
    8164: (2737,),
    8169: (2128,),
    8170: (2135,),
    8171: (1829,),
    8212: (2738,),
    8859: (2201,),
    8916: (1749,),
    8917: (1701,),
    8918: (1715,),
    8923: (2299,),
    8945: (1708,),
    8964: (956, 4446),
    8987: (2199,),
    8988: (2406,),
    8999: (1702,),
    9230: (1890,),
    9260: (1041, 4477),
    9287: (1310,),
    9303: (773, 4413),
    9321: (1189, 4047),
    9322: (413, 4313),
    9354: (900,),
    9373: (156, 4048),
    9374: (139, 4117),
    9385: (2091,),
    9395: (1830,),
    9404: (1872,),
    9419: (827,),
    9432: (22, 389),
    9434: (1287, 4101),
    11742: (2653,),
    11743: (2588,),
    11744: (2590,),
    11746: (2196,),
    11749: (2572,),
    11751: (2221,),
    11753: (2260,),
    11770: (2652,),
    11772: (2671,),
    11773: (2646,),
    11775: (2222,),
    11786: (2574,),
    11788: (2591,),
    11791: (2256, 3969),
    11792: (2300,),
    11794: (2592,),
    11802: (2575,),
    11832: (2607,),
    11836: (2195,),
    11842: (2197,),
    11847: (2278,),
    11851: (2279,),
    11873: (2647,),
    11882: (2198,),
    12104: (2385,),
    12107: (1238, 3604),
    12111: (121, 3607),
    12112: (169, 4089),
    12114: (302, 4049),
    12116: (331, 354),
    12117: (187, 4128),
    12119: (188, 4129),
    12120: (1507,),
    12124: (1484,),
    12125: (1402, 3661),
    12126: (2223,),
    12127: (1408,),
    12140: (2719,),
    12170: (1831,),
    12201: (1979,),
    13110: (2018,),
    13124: (2829,),
    13837: (1709,),
    13840: (1750,),
    13844: (1268,),
    13845: (1772,),
    13853: (2383,),
    13869: (300, 4157),
    13870: (268, 4050),
    13872: (203, 4134),
    13873: (204, 4135),
    13875: (2402,),
    13890: (2241,),
    13935: (2149,),
    13941: (587, 4358),
    13996: (1770,),
    14130: (1926,),
    14132: (2767,),
    14133: (1096, 4496),
    14135: (656, 4051),
    14140: (1313, 3970),
    15693: (1191, 3740),
    15774: (1401,),
    15799: (2609,),
    15852: (2113,),
    15857: (2129,),
    15862: (2086,),
    15869: (65, 374),
    15871: (552,),
    15872: (789,),
    15873: (991, 4052),
    15879: (778, 4020),
    15889: (716,),
    15904: (906,),
    15905: (677, 4371),
    15910: (2263,),
    15913: (1190,),
    15917: (938,),
    16750: (697, 4377),
    16776: (2555,),
    16794: (758,),
    16943: (2404,),
    17423: (1554,),
    17424: (1553,),
    17480: (435, 4321),
    17489: (2461,),
    17513: (2316,),
    17595: (1012, 4467),
    17603: (1647,),
    17608: (2280,),
    17669: (731,),
    17682: (1648,),
    17683: (1729,),
    20288: (1362, 4103),
    20971: (564, 4349),
    21475: (209, 4139),
    21476: (1269,),
    21477: (329, 1429),
    21673: (884, 4440),
    21695: (426, 4316),
    21817: (632, 4094),
    21847: (548, 4347),
    22617: (2772,),
    22660: (1229,),
    22663: (2773,),
    22676: (2440,),
    22718: (2088,),
    22740: (1804,),
    22777: (2136,),
    22785: (2065,),
    22789: (2066,),
    22791: (1109, 4021),
    22836: (1850,),
    22845: (2147,),
    22940: (1556,),
    23264: (2130,),
    23283: (1789, 3953),
    23285: (2503,),
    23287: (2504,),
    23289: (1420,),
    23290: (1775,),
    23718: (1555,),
    23721: (2067,),
    23723: (2047, 4053),
    23738: (2131,),
    23755: (2132,),
    23756: (2155,),
    23766: (1092, 4493),
    24462: (463, 4325),
    24492: (974, 4453),
    24743: (1449,),
    24744: (1584,),
    24778: (1094, 4495),
    24898: (867, 4098),
    24909: (478, 3745),
    24940: (2499,),
    26043: (1587,),
    26044: (189,),
    26530: (616, 4361),
    26844: (2257, 3971),
    27316: (400, 4307),
    27349: (905,),
    27426: (456, 4054),
    27478: (2409,),
    27481: (1419,),
    27642: (717,),
    27646: (1610,),
    27647: (659,),
    27652: (735, 4055),
    28159: (792, 4416),
    28272: (1515, 4056),
    28325: (711, 4379),
    28326: (805, 4418),
    28327: (853, 4057),
    28400: (2242,),
    28448: (848, 4435),
    28460: (1644, 3972),
    28470: (2446,),
    28505: (2505,),
    28509: (1075, 4058),
    28512: (811, 4423),
    28581: (756, 3668),
    28662: (1730,),
    28666: (123, 4110),
    28668: (427, 4317),
    28704: (1152, 4100),
    28754: (992, 4059),
    28779: (825, 4427),
    30095: (852, 4437),
    30158: (1288, 4060),
    32226: (1755,),
    32232: (1343,),
    32322: (1514, 4061),
    32333: (2546,),
    32339: (1344,),
    32341: (1891,),
    32342: (584, 3826),
    32356: (1360,),
    32412: (1892,),
    32575: (183, 4126),
    32577: (157, 3954),
    33310: (1851,),
    33313: (530, 4343),
    33531: (2276,),
    35036: (1873,),
    35174: (2566,),
    35313: (1196,),
    36449: (2815,),
    36451: (1066, 4485),
    36453: (1073, 4486),
    37165: (1663,),
    37168: (771,),
    37172: (1728,),
    37209: (2367,),
    37225: (2853,),
    37360: (474, 4330),
    37364: (730,),
    37376: (1606,),
    37396: (826,),
    37470: (1660,),
    37527: (714, 4380),
    37668: (216, 3615),
    38640: (1776,),
    39260: (2538,),
    40222: (1621, 4062),
    40880: (2506,),
    40895: (2156,),
    40897: (2849,),
    40913: (2909,),
    41149: (598, 4063),
    41494: (2087,),
    41495: (581, 4064),
    41498: (1893,),
    42509: (2020,),
    42534: (2850,),
    42647: (1590,),
    42662: (963, 4450),
    42928: (1028, 4473),
    43060: (1129, 4505),
    43204: (267, 4153),
    43236: (464, 4326),
    43238: (2648,),
    43494: (2167,),
    43569: (1463,),
    43649: (2463,),
    43675: (1446,),
    43676: (1428, 3616),
    43689: (1912, 3833),
    43701: (2649,),
    43743: (2281,),
    43827: (1986,),
    44442: (2851,),
    44491: (2507,),
    44661: (1987,),
    44669: (2523,),
    44984: (1774,),
    45199: (476, 4331),
    45232: (2022,),
    45287: (1773,),
    45496: (926, 4065),
    45516: (675, 4370),
    45544: (2650,),
    45733: (1980,),
    46068: (2608,),
    46323: (2369,),
    46569: (2041,),
    46670: (922, 4066),
    46672: (127, 4111),
    46724: (1769,),
    46727: (2422,),
    46747: (1927,),
    46770: (1254,),
    47023: (2450,),
    47025: (644, 3869),
    47027: (752,),
    47185: (2150,),
    47213: (2023,),
    47460: (1936,),
    47468: (2826,),
    47470: (658, 4366),
    48184: (1513,),
    48263: (1447,),
    48795: (2384,),
    48863: (715, 4406),
    49083: (1027, 4472),
    49084: (1603, 4067),
    49176: (2151,),
    49287: (2152,),
    49342: (1216,),
    49345: (1214,),
    49365: (1215,),
    49750: (1511,),
    49850: (1736,),
    50261: (1585,),
    50262: (1421,),
    50533: (2866,),
    50546: (2870,),
    50624: (678, 4095),
    50645: (2774,),
    50659: (569, 4354),
    50834: (2343,),
    50869: (1131, 1165),
    51002: (2792,),
    51238: (1132, 4011),
    51240: (2593,),
    51931: (2096,),
    52090: (2168,),
    52256: (2084,),
    52337: (1565,),
    52409: (2234,),
    52925: (1026, 4471),
    53514: (990, 4458),
    53578: (1009, 4465),
    53617: (1483,),
    53706: (2154,),
    54193: (518, 4068),
    54592: (599,),
    54605: (964, 3973),
    54621: (1023, 4468),
    54709: (2868,),
    54735: (2923,),
    54914: (1913,),
    55205: (428, 4318),
    55511: (1286, 4069),
    55570: (2153,),
    55574: (218, 4141),
    55647: (503, 4336),
    55721: (696, 4376),
    55828: (638, 4364),
    55925: (1006, 4463),
    56078: (2586,),
    56091: (97, 360),
    56092: (283, 3836),
    56236: (1703, 4106),
    56478: (1998,),
    57025: (1904,),
    57028: (238, 3827),
    57039: (1111, 4499),
    57064: (1110, 4498),
    57066: (630,),
    57082: (1076, 4488),
    57217: (600,),
    57335: (1403,),
    57466: (1852,),
    57476: (2428,),
    57536: (1551,),
    57650: (1091, 4070),
    57652: (1090, 4492),
    57672: (1924,),
    57682: (2389,),
    57720: (1981,),
    57802: (2595,),
    57867: (1999,),
    58088: (2000, 4071),
    58473: (38, 679),
    58743: (2627,),
    58744: (2203,),
    58808: (2487,),
    58987: (527, 4342),
    59084: (2441,),
    59114: (1374, 3837),
    59116: (1040, 4476),
    59539: (2480,),
    59548: (2301,),
    59563: (774, 4414),
    59604: (2678,),
    59912: (2811,),
    60163: (2835,),
    60231: (2633,),
    60232: (1451,),
    60233: (2628,),
    60433: (1885,),
    60589: (330, 1385),
    60787: (1733,),
    60788: (1568,),
    61159: (961, 3942),
    61241: (1552,),
    61579: (2910,),
    61583: (1925,),
    61591: (886, 4109),
    61611: (1886,),
    61615: (1908,),
    61623: (1905,),
    61760: (851, 4097),
    62504: (1284,),
    62505: (1252,),
    62515: (1329,),
    63191: (1496, 3838),
    63208: (1466,),
    63673: (1255,),
    63674: (643, 3844),
    63688: (2812,),
    63689: (2766,),
    63833: (955, 4445),
    63901: (1771,),
    64061: (2567,),
    64079: (2730,),
    64110: (2296,),
    64124: (2612,),
    64130: (1589,),
    64330: (2388,),
    64360: (2587,),
    64371: (924,),
    64396: (2846,),
    64528: (2934,),
    64624: (2750,),
    64648: (1566,),
    64670: (585, 4356),
    64672: (1077, 4489),
    64775: (1937,),
    64895: (185, 3617),
    64914: (959, 3974),
    64918: (2255, 3845),
    64954: (1469,),
    64955: (2629,),
    64957: (1508,),
    64998: (2366,),
    65020: (693, 4373),
    65031: (1737,),
    65108: (1486, 4073),
    65154: (2831,),
    65164: (1909, 4074),
    65170: (1686,),
    65253: (2085,),
    65254: (1357,),
    65266: (1112, 4500),
    65341: (1602,),
    65342: (2443,),
    65712: (904, 4075),
    65779: (1271,),
    65782: (1209,),
    65877: (563, 3828),
    65895: (1210,),
    65938: (1488,),
    66150: (190, 4131),
    66198: (1510,),
    66299: (2315,),
    66371: (2871,),
    66375: (2183,),
    66450: (1649,),
    66496: (672, 4368),
    66547: (1450, 4076),
    66555: (537, 4344),
    66564: (1197, 4077),
    66611: (2872,),
    66648: (2795,),
    66666: (2169,),
    66681: (2058,),
    66860: (1811,),
    66861: (2021,),
    67048: (2541,),
    67099: (2540,),
    67299: (2670,),
    67897: (1231,),
    67901: (2827,),
    67903: (2867,),
    67910: (70,),
    68194: (2042,),
    68323: (72, 4260),
    68661: (1303,),
    68663: (2044,),
    68810: (1330,),
    68907: (1198, 3946),
    68939: (1786,),
    68970: (2787,),
    68971: (2170,),
    68984: (491,),
    69116: (617, 4078),
    69130: (2045,),
    69155: (260, 4151),
    69179: (1756,),
    69184: (772, 4412),
    69260: (1933, 4108),
    69261: (582, 4355),
    69409: (261, 4152),
    69774: (1788,),
    70030: (1149, 3945),
    70032: (1074, 4487),
    70033: (1089, 4491),
    70048: (1155, 3608),
    70050: (2133,),
    70051: (1853,),
    70233: (754,),
    70289: (881,),
    70778: (2082,),
    71147: (1062, 4481),
    71238: (2775,),
    71241: (1928,),
    71259: (1063, 4482),
    72910: (1664,),
    72939: (1422,),
    73055: (1128, 3864),
    73082: (2214, 4079),
    73257: (1906,),
    73342: (296, 4170),
    73343: (1253, 3832),
    73477: (1532, 4080),
    73509: (2403,),
    73893: (2400,),
    73896: (2467,),
    73974: (517, 3618),
    73995: (2302,),
    74019: (2464,),
    74032: (775, 4415),
    74110: (2107,),
    74114: (2171,),
    74258: (1188,),
    74447: (2832,),
    74503: (379, 3619),
    74509: (1558,),
    74644: (2317,),
    74940: (1982,),
    75040: (943,),
    75041: (661,),
    75042: (2539,),
    75100: (1608, 3958),
    75377: (53, 376),
    75538: (1604,),
    75658: (1732,),
    75725: (308, 3697),
    75800: (2553,),
    76011: (1485,),
    76029: (1509,),
    76032: (1790,),
    76109: (2444,),
    76112: (2500,),
    76121: (1629,),
    76125: (1628,),
    76208: (1683,),
    76226: (2365,),
    76288: (2282,),
    76318: (1472, 4081),
    76458: (2235,),
    76515: (737, 4408),
    76588: (718, 3839),
    76940: (2425,),
    77358: (1884,),
    77515: (1787,),
    77595: (2322,),
    77625: (868,),
    77685: (2262,),
    77810: (2283,),
    77818: (2024,),
    77914: (181, 3840),
    77942: (1768,),
    78002: (1464,),
    78006: (1586,),
    78033: (1452,),
    78200: (1805,),
    78210: (2303,),
    78251: (440, 4322),
    78317: (2788,),
    78385: (2854,),
    78456: (1538,),
    78669: (1567,),
    78834: (2216,),
    78845: (1714,),
    78898: (258, 4149),
    78905: (812, 4424),
    78929: (2520,),
    78938: (2568,),
    78964: (2368,),
    79059: (282, 4140),
    79071: (570, 3986),
    79323: (2172,),
    79460: (2217,),
    79690: (2614,),
    79954: (2173,),
    79974: (2547,),
    79992: (2828,),
    80008: (1489,),
    80048: (2847,),
    80057: (2001,),
    80224: (2813,),
    80225: (2059,),
    80233: (2174,),
    80397: (1687,),
    80431: (1713,),
    80478: (1609,),
    80605: (1078, 4490),
    80620: (2789,),
    80656: (2852,),
    80713: (970, 4082),
    80748: (2349,),
    80856: (2697,),
    80866: (2895,),
    80915: (1108, 4497),
    80955: (2060,),
    80964: (286,),
    81140: (2094,),
    81154: (1065, 4484),
    81173: (147, 3951),
    81358: (1354,),
    81420: (2806,),
    81449: (2915,),
    81503: (2696,),
    81577: (2768,),
    81578: (865,),
    82023: (1688,),
    82067: (2078,),
    82106: (1665, 3975),
    82135: (2748,),
    82212: (1931,),
    82422: (2093,),
    82504: (2254, 4083),
    82538: (2236,),
    82545: (1154,),
    82567: (606,),
    82606: (602, 3609),
    82631: (2025,),
    82649: (1605,),
    82676: (2610,),
    82716: (971, 3950),
    82751: (2046,),
    82790: (1448,),
    83059: (1731,),
    83105: (259, 4150),
    83106: (1623,),
    83189: (694, 4374),
    83563: (1233,),
    85417: (1424, 3987),
    88169: (1399,),
    88750: (814, 4426),
    90236: (657,),
    91404: (1060, 4084),
    95159: (695, 4375),
    95165: (568, 4353),
    97001: (1557,),
    98713: (2061,),
    98723: (366, 4085),
    99319: (1751,),
    99608: (1661,),
    99713: (1427, 3620),
    100893: (2753,),
    101694: (465, 4327),
    102031: (1217,),
    102191: (2026,),
    102321: (1662,),
    102527: (1753,),
    102774: (1218,),
    103021: (346, 449),
    103063: (2040,),
    103124: (91, 361),
    103272: (1754,),
    103273: (1666,),
    103280: (2807,),
    103731: (540, 4346),
    103733: (2484,),
    103745: (2873,),
    104035: (1888,),
    104048: (2544,),
    104626: (1684,),
    104973: (2062,),
    107938: (551, 3862),
    107940: (1359,),
    107941: (2855,),
    107965: (256, 4148),
    108090: (222, 4143),
    108146: (489, 4333),
    108167: (642, 4365),
    108234: (1929,),
    108317: (2194,),
    108372: (2808,),
    108942: (1032, 4475),
    109149: (281, 4120),
    109335: (2630,),
    109586: (2218,),
    109655: (1031, 4474),
    109786: (920,),
    109889: (2732,),
    109900: (128, 4112),
    110289: (538, 4345),
    110597: (1704,),
    110848: (2175,),
    110940: (1752,),
    111045: (133, 4114),
    111129: (129, 4113),
    111404: (2769,),
    111406: (2790,),
    111414: (2063,),
    111488: (2874,),
    111489: (2176,),
    111801: (270, 4090),
    112109: (2875,),
    112266: (2809,),
    112391: (1645,),
    112603: (1757,),
    112772: (2027,),
    112914: (184, 3947),
    113052: (2869,),
    113096: (2887,),
    113292: (1007, 4099),
    113387: (2888,),
    113544: (1531,),
    113553: (2108,),
    113978: (2348,),
    115677: (2380,),
    115812: (2109,),
    115905: (2889,),
    115918: (284, 3943),
    116451: (2038,),
    116757: (2793,),
    116932: (514, 4338),
    116934: (1113, 4501),
    117935: (1064, 4483),
    118475: (493,),
    118713: (2180,),
    118906: (2405,),
    118996: (2754,),
    119046: (1116, 3930),
    119052: (2181,),
    120117: (504, 4337),
    120209: (734, 3949),
    121699: (2110,),
    121821: (2364,),
    122841: (2545,),
    123247: (1512,),
    123308: (1487,),
    123365: (1627,),
    123374: (777,),
    123757: (882, 4439),
    125550: (1681,),
    126013: (2755,),
    126101: (2043,),
    126119: (1887,),
    126132: (2615,),
    126417: (2083, 4086),
    126428: (2005,),
    126601: (1889,),
    127001: (2698,),
    127009: (1646,),
    127349: (2379, 4305),
    127988: (2182, 4087),
    128087: (501, 3944),
    128282: (2892,),
    128487: (1777,),
    128495: (2791,),
    128508: (674, 4369),
    128830: (2039,),
    129041: (2833,),
    129161: (562, 4093),
    129406: (1251, 4236),
    129941: (2694,),
    130774: (2814,),
    131002: (2893,),
    131884: (2081, 4088),
    132002: (1183,),
    132016: (1232, 3671),
    132068: (1792,),
    132294: (1910,),
    134103: (2733,),
    135441: (2337,),
    135442: (2445,),
    140013: (2111,),
    143372: (2112,),
    143790: (1682,),
    150898: (2906,),
    157359: (141, 4119),
    158417: (1793,),
    159358: (2713,),
    159960: (2714,),
}
def collect_counter(api,report):
    from urllib.parse import urlencode
    from decimal import Decimal
    if (api.calls!=2 or not report.get('client_login_verified') or not report.get('campaigns_verified')
            or LOGIN!='anytour2024tp' or COHORT!=(715826855,715826790,715778593)
            or 'visit_statistics' in report or len(PUBLIC_OFFERS)!=1330):
        fail('VISIT_REPORT_SCOPE')
    deadline=min(api.deadline-2,time.monotonic()+80)
    out=report['visit_statistics']={'as_of':stamp(),'reports':{}}
    metrics=['ym:s:visits']+['ym:s:goal'+g+suffix for g in DR_GOALS[1:] for suffix in ('reaches','visits')]
    metrics+=['ym:s:goal687941321convertedRUBRevenue']
    out['metrics']=metrics
    date='ym:s:date'
    clock='ym:s:dateTime'
    param='ym:s:paramsLevel3'
    landing="ym:s:startURL=@'tour-max.ru/new/max2/'"
    until="ym:s:dateTime<'2026-12-21 19:15:00'"
    all_campaigns='('+' OR '.join("ym:s:startURL=@'campaign="+str(c)+"'" for c in COHORT)+')'
    pair="ym:s:paramsLevel1=='max2_public_pair_v1' AND ym:s:paramsLevel2=='key'"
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
    def merge(d,k,vals):
        target=d.setdefault(k,[0]*len(vals))
        for i,x in enumerate(vals):
            target[i]+=x
    def get(label,dims,condition,kind):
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
            totals=vector(obj['totals'])
            sums=[0]*len(metrics)
            group,seconds,unique,collisions={},{},{},{}
            rejected,duplicates={},set()
            for row in obj['data']:
                vals=vector(row['metrics'])
                fields=row['dimensions']
                if len(fields)!=len(dims):
                    return
                raw=fields[0].get('name')
                if dims[0]==date:
                    if raw not in DR_DAYS:
                        return
                    day='d20' if raw==DR_DAYS[0] else 'd21'
                else:
                    d=datetime.strptime(raw,'%Y-%m-%d %H:%M:%S')
                    if d.date().isoformat() not in DR_DAYS or d>=datetime(2026,12,21,19,15):
                        return
                    day='d20' if d.day==20 else 'pre310' if d<datetime(2026,12,21,18,29,45) else 'post310'
                k=day
                if param in dims:
                    v=fields[1].get('name') or ''
                    match=re.fullmatch(r'p([1-9][0-9]{0,18})__max_([1-9][0-9]{0,8})' if kind=='pair' else r'max_([1-9][0-9]{0,8})',v)
                    hotel=int(match.groups()[-1]) if match else -1
                    ok=(hotel in PUBLIC_OFFERS and
                        ((kind=='pair' and int(match.group(1)) in PUBLIC_OFFERS[hotel]) or
                         (kind=='offer' and PUBLIC_OFFERS[hotel]) or
                         (kind=='catalog' and not PUBLIC_OFFERS[hotel])))
                    if ok:
                        k+='/max_'+str(hotel)
                    else:
                        merge(rejected,day,vals)
                        k+='/unverified'
                    if (raw,v) in duplicates:
                        slot['status']='DUPLICATE'
                        return
                    duplicates.add((raw,v))
                for i,x in enumerate(vals):
                    sums[i]+=x
                merge(group,k,vals)
                if dims[0]==clock:
                    # Exclude every overlapping second, even for distinct visits.
                    # Never match a person or link across reports by time.
                    seconds.setdefault(raw,[]).append((k,vals))
            slot.update(totals=totals,sums=sums,row_count=len(obj['data']))
            if any(s<t for s,t in zip(sums,totals)):
                slot['status']='MISSING_ROWS'
                return
            for rows in seconds.values():
                for k,vals in rows:
                    if len(rows)==1 and vals[0]==1 and not k.endswith('unverified'):
                        merge(unique,k,vals)
                    else:
                        merge(collisions,k.split('/')[0],vals)
            slot.update(status='OK' if sums==totals else 'OVERLAP',counts=group,rejected=rejected)
            if dims[0]==clock:
                slot.update(isolated=unique,overlap_rows=collisions)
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
    root=landing+' AND '+until+' AND '
    scope=root+all_campaigns
    get('baseline',[date],scope,'none')
    get('with_pair',[date],scope+' AND '+pair,'none')
    get('pair_day',[date,param],scope+' AND '+pair,'pair')
    get('pair_period',[clock,param],scope+' AND '+pair,'pair')
    for i,cid in enumerate(COHORT,1):
        segment=root+"ym:s:startURL=@'campaign="+str(cid)+"' AND "+pair
        get('campaign_'+str(i),[date,param],segment,'pair')
    for name,prefix,kind in [('context','max2_public_context_v1','offer'),('value','max2_value_v1','offer'),('catalog','max2_catalog_value_v2','catalog')]:
        get(name,[date,param],scope+" AND ym:s:paramsLevel1=='"+prefix+"' AND ym:s:paramsLevel2=='offer_id'",kind)
    get('post310',[date,param],scope+" AND ym:s:dateTime>='2026-12-21 18:29:45' AND "+pair,'pair')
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
