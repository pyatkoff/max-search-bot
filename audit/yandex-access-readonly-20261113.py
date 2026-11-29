"""Fixed read-only access and Wordstat probes using existing server-local tokens.

Stream to the established server transport; never install this as a worker.
The existing runner must encrypt stdout; tokens never leave the server.
"""
import sys
sys.dont_write_bytecode = True
import json
import math
import os
import re
import signal
import subprocess
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path('/var/www/anytoour/data/www/d.anytoour.ru')
COUNTER = 98615635
CLIENT_LOGIN = 'anytour2024tp'
MAX_BYTES, TOTAL_SECONDS = 4 * 1024 * 1024, 180
WORDSTAT_KEYS = ('WORDSTAT_OAUTH_TOKEN', 'YANDEX_WORDSTAT_OAUTH_TOKEN', 'YANDEX_WORDSTAT_TOKEN')
DIRECT_BODY = {'method': 'get', 'params': {'SelectionCriteria': {},
               'FieldNames': ['Id'], 'Page': {'Limit': 1}}}
ENDPOINTS = {
    'metrika_counter': ('GET', 'https://api-metrika.yandex.net/management/v1/counter/98615635', None),
    'direct_campaign_access': ('POST', 'https://api.direct.yandex.com/json/v501/campaigns', DIRECT_BODY),
    'wordstat_regions': ('POST', 'https://api.wordstat.yandex.net/v1/getRegionsTree', {}),
    'wordstat_top': ('POST', 'https://api.wordstat.yandex.net/v1/topRequests', {
        'phrase': '"замена аккумулятора iphone 13"', 'regions': [22], 'devices': ['all']}),
    'wordstat_dynamics': ('POST', 'https://api.wordstat.yandex.net/v1/dynamics', {
        'phrase': 'замена аккумулятора iphone', 'period': 'monthly',
        'fromDate': '2024-11-01', 'toDate': '2026-10-31', 'regions': [22], 'devices': ['all']}),
}
RESULT = {'schema_version': 1, 'probe_id': 'anytour-legacy-tg-direct-20261129',
          'started_at_utc': datetime.now(timezone.utc).isoformat(),
          'server_writes': False, 'advertising_writes': False, 'database_opened': False,
          'token_exported': False, 'requests': [], 'errors': [],
          'wordstat': {'status': 'not_requested', 'requested': False, 'responses': {},
                       'demand_measurement': 'requires_response_review'}}


class Stop(Exception):
    def __init__(self, code, http=None, api_code=None):
        self.info = {'code': code}
        if http is not None: self.info['http'] = http
        if type(api_code) is int: self.info['api_code'] = api_code


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def load_local_config():
    """Retain the checked 122e556 loader's directory, origin and dotenv guards."""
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
    return token, None, None


from collections import Counter, defaultdict
from urllib.parse import urlsplit, unquote

CASE = {
    '1725': ('4ce74t6fa6','d7d50re97y','n04mo9e8g3','w6h19rm98o','v54f5m0u0y','8z1n1p4rk1'),
    '1706': ('k60i3nt32q',),
    '1056': (),
    '1077': (),
}
SLUG = {code: mid for mid,codes in CASE.items() for code in codes}
ADS_FIELDS = {
    'TextAdFieldNames':['Href','SitelinkSetId','TurboPageId'],
    'ResponsiveAdFieldNames':['Href','SitelinkSetId'],
    'DynamicTextAdFieldNames':['SitelinkSetId'],
    'TextImageAdFieldNames':['Href','TurboPageId'],
    'TextAdBuilderAdFieldNames':['Href','TurboPageId'],
    'CpcVideoAdBuilderAdFieldNames':['Href','TurboPageId'],
    'CpmBannerAdBuilderAdFieldNames':['Href'],
    'CpmVideoAdBuilderAdFieldNames':['Href'],
    'MobileAppAdFieldNames':['TrackingUrl'],
    'MobileAppImageAdFieldNames':['TrackingUrl'],
    'MobileAppAdBuilderAdFieldNames':['TrackingUrl'],
    'ShoppingAdFieldNames':['SitelinkSetId','FeedId'],
    'ListingAdFieldNames':['SitelinkSetId','FeedId'],
}
ROUTE_FIELDS={'Href','TrackingUrl','DomainUrl','Url'}
SERVICES={
    'campaigns':'Campaigns','ads':'Ads','sitelinks':'SitelinksSets','adgroups':'AdGroups',
    'feeds':'Feeds',
}
RESULT.pop('wordstat',None)


def batches(rows, size):
    for start in range(0,len(rows),size):
        yield rows[start:start+size]


def urls(raw):
    for val in walk(raw, ROUTE_FIELDS):
        if isinstance(val,str):
            yield val


def walk(val, keys):
    if isinstance(val,list):
        for item in val:
            yield from walk(item,keys)
    elif isinstance(val,dict):
        for key, item in val.items():
            if key in keys:
                yield item
            yield from walk(item,keys)


def hits(value):
    text=value
    for _ in range(2):
        text=unquote(text)
    matches=set()
    for start in re.finditer(r'(?=https?://)',text,re.I):
        address=re.match(r'https?://[^\s<>"\']+',text[start.start():],re.I).group(0)
        try:
            url=urlsplit(address)
            host=(url.hostname or '').casefold().removeprefix('www.')
        except ValueError:
            continue
        path=url.path.casefold().rstrip('/')
        telegram=re.fullmatch(r'/(?:s/)?anytour/([0-9]+)',path)
        if host in {'t.me','telegram.me'} and telegram and telegram[1] in CASE:
            matches.add((telegram[1],'telegram_post'))
        landing=re.fullmatch(r'/poisk-turov-tg/([a-z0-9]{10})',path)
        if host in {'anytour.online','anytoour.ru','app.anytoour.ru'} and landing and landing[1] in SLUG:
            matches.add((SLUG[landing[1]],'retired_price_url'))
    return matches


def api(token, deadline):
    opener=urllib.request.build_opener(NoRedirect())
    def get(service, params):
        if service not in SERVICES or len(RESULT['requests'])>=42 or time.monotonic()>=deadline:
            raise Stop('READ_BUDGET')
        request=urllib.request.Request('https://api.direct.yandex.com/json/v501/'+service,
            method='POST',data=json.dumps({'method':'get','params':params}).encode(),
            headers={'Authorization':'Bearer '+token,'Client-Login':CLIENT_LOGIN,
                     'Content-Type':'application/json; charset=utf-8','Accept-Language':'ru'})
        receipt={'service':service,'http':None}
        RESULT['requests'].append(receipt)
        try:
            with opener.open(request, timeout=min(15, max(1, deadline-time.monotonic()))) as response:
                receipt['http']=response.status
                raw=response.read(MAX_BYTES+1)
        except urllib.error.HTTPError as err:
            receipt['http']=err.code
            err.close()
            raise Stop('DIRECT_HTTP_REJECTED',receipt['http']) from None
        except Exception:
            raise Stop('DIRECT_TRANSPORT_FAILED') from None
        if len(raw)>MAX_BYTES:
            raise Stop('DIRECT_PAGE_TOO_LARGE',receipt['http'])
        data=json.loads(raw)
        error=data.get('error')
        if error:
            rejection=Stop('DIRECT_API_REJECTED',receipt['http'],error.get('error_code'))
            rejection.info['service']=service
            for field in ('error_string','error_detail'):
                value=error.get(field)
                if isinstance(value,str):
                    rejection.info[field]=value.replace(token,'[redacted]')[:240]
            raise rejection
        doc=data.get('result')
        key=SERVICES[service]
        if not isinstance(doc,dict) or not isinstance(doc.get(key),list):
            raise Stop('DIRECT_RESULT_INVALID',receipt['http'])
        receipt['rows']=len(doc[key])
        return doc[key],doc.get('LimitedBy')
    return get


def pages(get, service, params, limit, max_pages=20):
    offset=0
    for _ in range(max_pages):
        rows, more=get(service,{**params,'Page':{'Limit':limit,'Offset':offset}})
        yield from rows
        if more is None:
            return
        if type(more) is not int or more<=offset:
            raise Stop('DIRECT_PAGINATION_INVALID')
        offset=more
    raise Stop('DIRECT_PAGINATION_BOUND')


def collect(get):
    campaigns=list(pages(get,'campaigns',{'SelectionCriteria':{},
                                   'FieldNames':['Id','State','Type']},1000))
    current=[c['Id'] for c in campaigns if c['State']=='ON']
    RESULT['campaigns_seen']=len(campaigns)
    RESULT['campaign_states']=dict(Counter(c['State'] for c in campaigns))
    RESULT['campaigns_on']=len(current)
    RESULT['ads_on']=0
    RESULT['ad_type_counts']={}
    RESULT['static_ads_complete']=False
    RESULT['sitelinks_complete']=False
    RESULT['adgroups_complete']=False
    RESULT['link_hits']={mid:[] for mid in CASE}
    feed_ids=set()
    site_ids=defaultdict(set)
    ad_types=Counter()
    for ids in batches(current,10):
        params={'SelectionCriteria':{'CampaignIds':ids,'States':['ON']},
                'FieldNames':['Id','CampaignId','AdGroupId','State','Type','Subtype'],**ADS_FIELDS}
        for ad in pages(get,'ads',params,300):
            RESULT['ads_on']+=1
            ad_types[ad.get('Type','UNKNOWN')]+=1
            RESULT['ad_type_counts']=dict(ad_types)
            identifiers={'campaign_id':ad['CampaignId'],'ad_id':ad['Id']}
            found=set().union(*(hits(u) for u in urls(ad)))
            for mid,kind in sorted(found):
                RESULT['link_hits'][mid].append({**identifiers,'location':'ad','kind':kind})
            for sid in walk(ad,{'SitelinkSetId'}):
                if type(sid) is int: site_ids[sid].add(ad['Id'])
            for fid in walk(ad,{'FeedId'}):
                if type(fid) is int: feed_ids.add(fid)
    RESULT['static_ads_complete']=True
    RESULT['static_link_types']=dict(ad_types)
    RESULTS={'requested':len(site_ids),'seen':0}
    RESULT['sitelink_sets']=RESULTS
    for ids in batches(sorted(site_ids),50):
        params={'SelectionCriteria':{'Ids':ids},'FieldNames':['Id'],'SitelinkFieldNames':['Href']}
        for links in pages(get,'sitelinks',params,100):
            RESULTS['seen']+=1
            for mid,kind in sorted(set().union(*(hits(u) for u in urls(links)))):
                RESULT['link_hits'][mid].append({'location':'sitelink','kind':kind,
                                               'active_ads_using_set':len(site_ids[links['Id']])})
    RESULT['sitelinks_complete']=RESULTS['seen']==RESULTS['requested']
    RESULT['adgroup_count']=0
    for ids in batches(current,10):
        params={'SelectionCriteria':{'CampaignIds':ids},'FieldNames':['Id','CampaignId','Type'],
          'DynamicTextAdGroupFieldNames':['DomainUrl'],'DynamicTextFeedAdGroupFieldNames':['FeedId'],
          'SmartAdGroupFieldNames':['FeedId']}
        for group in pages(get,'adgroups',params,300):
            RESULT['adgroup_count']+=1
            for mid,kind in sorted(set().union(*(hits(u) for u in urls(group)))):
                RESULT['link_hits'][mid].append({'location':'adgroup','kind':kind,'campaign_id':group['CampaignId']})
            for fid in walk(group,{'FeedId'}):
                if type(fid) is int: feed_ids.add(fid)
    RESULT['adgroups_complete']=True
    RESULT['feed_ids_observed']=len(feed_ids)
    RESULT['feed_contents_checked']=False
    RESULT['feed_metadata_seen']=0
    for ids in batches(sorted(feed_ids),25):
        params={'SelectionCriteria':{'Ids':ids},'FieldNames':['Id','SourceType','Status'],
          'UrlFeedFieldNames':['Url']}
        for feed in pages(get,'feeds',params,100):
            RESULT['feed_metadata_seen']+=1
            for mid,kind in sorted(set().union(*(hits(u) for u in urls(feed)))):
                RESULT['link_hits'][mid].append({'location':'feed_source','kind':kind})


def main():
    try:
        token,_,_=load_local_config()
        RESULT.pop('wordstat',None)
        collect(api(token,time.monotonic()+TOTAL_SECONDS))
        RESULT['status']='COLLECTED'
    except Stop as err:
        RESULT['status']='PARTIAL' if RESULT.get('ads_on') or RESULT.get('static_ads_complete') else 'READ_FAILED'
        RESULT['errors'].append(err.info)
    except Exception:
        RESULT['status']='PARTIAL' if RESULT.get('ads_on') or RESULT.get('static_ads_complete') else 'READ_FAILED'
        RESULT['errors'].append({'code':'RESULT_CLASSIFICATION_FAILED'})
    RESULT['finished_at_utc']=datetime.now(timezone.utc).isoformat()
    print(json.dumps(RESULT,ensure_ascii=False,allow_nan=False))


if __name__=='__main__':
    main()
