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
RESULT = {'schema_version': 1, 'probe_id': 'anytour-telegram-v36-ads-20261208',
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


SERVICES={
    'campaigns':'Campaigns','ads':'Ads','sitelinks':'SitelinksSets','adgroups':'AdGroups',
    'feeds':'Feeds',
}
RESULT.pop('wordstat',None)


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



PUBLIC_SOURCES = {
    "https://app.anytoour.ru/hotel-posts-telegram-main19.php": "telegram_direct",
    "https://app.anytoour.ru/feed/hotel-posts-telegram.xml": "telegram_canonical",
    "https://app.anytoour.ru/feed/hotel-posts-max.xml": "max_canonical",
    "https://app.anytoour.ru/feed/hotel-posts-all.xml": "combined_canonical",
}

TARGETS = ('1700', '1696', '1665', '1653', '1723', '1679', '1585', '1584', '1586', '1571', '1654', '1620', '1705', '1484', '1316', '1219', '1319', '1541', '1342', '1601', '931', '1451', '220', '805', '612', '1042', '1012', '277', '1760', '594', '716', '325', '237', '1016', '1058', '1256', '1265', '1272', '1280', '1288', '1317', '1350', '1002', '1583', '1734', '1033', '1588', '1590', '1612', '1634', '1651', '1677', '1701', '1702', '1710', '1712', '1783', '1727', '1750')

def pages(client, service, key, params):
    offset = 0
    for _ in range(20):
        payload, _headers = client._call(service, "get", {**params, "Page": {"Limit": 1000, "Offset": offset}}, v501=True)
        result = payload["result"]
        rows = result[key]
        if not isinstance(rows, list) or len(rows) > 1000:
            raise ValueError("invalid_data_page")
        yield from rows
        boundary = result.get("LimitedBy")
        if boundary is None:
            return
        if type(boundary) is not int or boundary <= offset:
            raise ValueError("invalid_page_offset")
        offset = boundary
    raise ValueError("inventory_limit")


def identity(value):
    if type(value) is not int or value <= 0:
        raise ValueError("invalid_direct_id")
    return value


def source_snapshot(client):
    source_id = 3978204
    rows = list(pages(client, 'feeds', 'Feeds', {
        'SelectionCriteria': {'Ids': [source_id]},
        'FieldNames': ['Id', 'CampaignIds', 'Status', 'NumberOfItems', 'UpdatedAt', 'SourceType'],
        'UrlFeedFieldNames': ['Url'],
    }))
    if len(rows) != 1 or rows[0]['Id'] != source_id:
        raise ValueError('source_inventory_unavailable')
    feed = rows[0]
    if 'CampaignIds' not in feed:
        raise ValueError('source_campaigns_unavailable')
    link = feed['CampaignIds']
    if link is not None and (not isinstance(link, dict) or not isinstance(link.get('Items'), list)):
        raise ValueError('source_campaigns_unavailable')
    declared = sorted({identity(value) for value in (link['Items'] if link else [])})
    if len(declared) > 40:
        raise ValueError('source_campaign_limit')
    active_campaigns = list(pages(client, 'campaigns', 'Campaigns', {
        'SelectionCriteria': {'States': ['ON']}, 'FieldNames': ['Id', 'State', 'StatusPayment'],
    }))
    active = {identity(c['Id']): c['StatusPayment'] for c in active_campaigns if c['State'] == 'ON'}
    if len(active) > 50:
        raise ValueError('active_campaign_limit')
    ordered = sorted(active)
    bound_groups = {}
    active_ads = {}
    group_fields = ('DynamicTextFeedAdGroup', 'SmartAdGroup', 'TextAdGroupFeedParams')
    ad_fields = ('ShoppingAd', 'ListingAd')
    explicit = set()
    for k in range(0, len(ordered), 10):
        batch = {'CampaignIds': ordered[k:k+10]}
        groups = pages(client, 'adgroups', 'AdGroups', {
            'SelectionCriteria': batch,
            'FieldNames': ['Id', 'CampaignId', 'Type', 'Status', 'ServingStatus'],
            'DynamicTextFeedAdGroupFieldNames': ['FeedId'], 'SmartAdGroupFieldNames': ['FeedId'],
            'TextAdGroupFeedParamsFieldNames': ['FeedId'],
        })
        for group in groups:
            if any((group.get(name) or {}).get('FeedId') == source_id for name in group_fields):
                gid = identity(group['Id'])
                bound_groups[gid] = {k: group.get(k) for k in ('CampaignId', 'Type', 'Status', 'ServingStatus')}
        ads = pages(client, 'ads', 'Ads', {
            'SelectionCriteria': {**batch, 'States': ['ON']},
            'FieldNames': ['Id', 'CampaignId', 'AdGroupId', 'Type', 'State', 'Status'],
            'ShoppingAdFieldNames': ['FeedId'], 'ListingAdFieldNames': ['FeedId'],
        })
        for ad in ads:
            if ad['State'] != 'ON':
                continue
            aid = identity(ad['Id'])
            active_ads[aid] = {k: ad[k] for k in ('CampaignId', 'AdGroupId', 'Type', 'State', 'Status')}
            if any((ad.get(name) or {}).get('FeedId') == source_id for name in ad_fields):
                explicit.add(aid)
    related = {gid: group for gid, group in bound_groups.items()}
    linked_ads = {aid: ad for aid, ad in active_ads.items() if aid in explicit or ad['AdGroupId'] in related}
    declared_active = sorted(set(declared) & set(active))
    identified_campaigns = {g['CampaignId'] for g in related.values()} | {a['CampaignId'] for a in linked_ads.values()}
    # Treat any ON ad or an unexplained association to an ON campaign as open.
    # A processing error on the feed does not answer what an existing ad can serve.
    unresolved = sorted(set(declared_active) - identified_campaigns)
    return {'source_id': source_id, 'source_type': feed['SourceType'], 'source_status': feed['Status'],
            'items': feed.get('NumberOfItems'), 'updated_at': feed.get('UpdatedAt'),
            'publisher': PUBLIC_SOURCES.get((feed.get('UrlFeed') or {}).get('Url')),
            'declared_campaigns': declared, 'declared_on_campaigns': declared_active,
            'related_groups': related, 'related_on_ads': linked_ads,
            'unresolved_on_campaigns': unresolved, 'inspected_on_campaigns': len(active),
            'serving_cache_read': False,
            'no_active_binding': not linked_ads and not unresolved}


def run_addressed_read():
    receipt = {'status': 'PARTIAL', 'source_id': 3978204, 'serving_cache_read': False,
               'no_active_binding': False}
    try:
        token, _, _ = load_local_config()
        get = api(token, time.monotonic() + TOTAL_SECONDS)

        class ExistingDirectRead:
            def _call(self, service, method, params, *, v501):
                if method != 'get' or not v501:
                    raise ValueError('read_only_required')
                rows, more = get(service, params)
                return {'result': {SERVICES[service]: rows, 'LimitedBy': more}}, {}

        client = ExistingDirectRead()
        first = source_snapshot(client)
        if first != source_snapshot(client):
            raise ValueError('source_inventory_changed')
        receipt.update(first, status='COLLECTED')
    except Stop as err:
        receipt['error'] = {key: err.info[key] for key in ('code', 'api_code', 'http', 'service') if key in err.info}
    except (ValueError, KeyError, TypeError) as err:
        code = str(err)
        receipt['error'] = code if re.fullmatch('[a-z_]{8,70}', code) else 'incomplete_source_inventory'
    print(json.dumps({key: RESULT[key] for key in ('probe_id','server_writes','advertising_writes',
                      'database_opened','token_exported')} | {'source': receipt,
          'posts': len(TARGETS), 'finished_at_utc': datetime.now(timezone.utc).isoformat()},
          ensure_ascii=False, allow_nan=False))


if __name__ == '__main__':
    run_addressed_read()
