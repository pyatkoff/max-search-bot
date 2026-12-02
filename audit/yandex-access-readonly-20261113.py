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
RESULT = {'schema_version': 1, 'probe_id': 'anytour-telegram-117-redirect-audit-20261203',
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



import base64
import hashlib
import xml.etree.ElementTree as ET
from urllib.parse import unquote, urlsplit

POSTS = {
    "1725": ("4ce74t6fa6", "d7d50re97y", "n04mo9e8g3", "w6h19rm98o", "v54f5m0u0y", "8z1n1p4rk1"),
    "1706": ("k60i3nt32q",),
    "1056": (),
    "1077": (),
}
PUBLIC_SOURCES = {
    "https://app.anytoour.ru/hotel-posts-telegram-main19.php": "telegram_direct",
    "https://app.anytoour.ru/feed/hotel-posts-telegram.xml": "telegram_canonical",
    "https://app.anytoour.ru/feed/hotel-posts-max.xml": "max_canonical",
    "https://app.anytoour.ru/feed/hotel-posts-all.xml": "combined_canonical",
}
POST_LINK = re.compile(r"https?://(?:www\.)?(?:t\.me|telegram\.me)/(?:s/)?anytour/(\d+)(?=$|[/?#\s&<>\"'])", re.I)
PRICE_LINK = re.compile(r"https?://(?:www\.)?(?:anytour\.online|anytoour\.ru|app\.anytoour\.ru)/poisk-turov-tg/([a-z0-9]{10})(?=$|[/?#\s&<>\"'])", re.I)
XML_LIMIT = 16 * 1024 * 1024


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


def inventory(client):
    campaigns = pages(client, "campaigns", "Campaigns", {"SelectionCriteria": {"States": ["ON"]}, "FieldNames": ["Id", "State"]})
    active = {identity(c["Id"]) for c in campaigns if c["State"] == "ON"}
    if len(active) > 100:
        raise ValueError("active_campaign_limit")
    ordered_campaigns = sorted(active)
    ids = set()
    for k in range(0, len(active), 10):
        batch = {"CampaignIds": ordered_campaigns[k:k + 10]}
        ads = pages(client, "ads", "Ads", {
            "SelectionCriteria": {**batch, "States": ["ON"]}, "FieldNames": ["Id", "State", "Type"],
            "ShoppingAdFieldNames": ["FeedId"], "ListingAdFieldNames": ["FeedId"],
        })
        groups = pages(client, "adgroups", "AdGroups", {
            "SelectionCriteria": batch, "FieldNames": ["Id", "Type"],
            "DynamicTextFeedAdGroupFieldNames": ["FeedId"], "SmartAdGroupFieldNames": ["FeedId"],
        })
        for rows, fields in ((ads, ("ShoppingAd", "ListingAd")), (groups, ("DynamicTextFeedAdGroup", "SmartAdGroup"))):
            for row in rows:
                for field in fields:
                    block = row.get(field)
                    if block is not None and block.get("FeedId") is not None:
                        ids.add(identity(block["FeedId"]))
    if len(ids) > 25:
        raise ValueError("active_feed_limit")
    metadata = {}
    for k in range(0, len(ids), 25):
        feeds = pages(client, "feeds", "Feeds", {
            "SelectionCriteria": {"Ids": sorted(ids)[k:k + 25]},
            "FieldNames": ["Id", "SourceType", "Status", "UpdatedAt", "NumberOfItems"],
            "UrlFeedFieldNames": ["Url"], "FileFeedFieldNames": ["Filename"],
        })
        for feed in feeds:
            fid = identity(feed["Id"])
            if fid in metadata or fid not in ids:
                raise ValueError("inconsistent_feed_metadata")
            metadata[fid] = feed
    if set(metadata) != ids:
        raise ValueError("incomplete_feed_metadata")
    return active, metadata


# User-supplied values are comparison keys. Only PUBLIC_SOURCES may be fetched.
BATCH_PRICE_LINK = re.compile(r"https?://[a-z0-9.-]+/poisk-turov(?:-tg)?/[a-z0-9]{10}(?=$|[/?#\s&<>\"'])", re.I)


def read_targets(path):
    with open(path, "rb") as stream:
        raw = stream.read(256 * 1024 + 1)
    if len(raw) > 256 * 1024:
        raise ValueError("target_file_too_large")
    rows = json.loads(raw)
    if not isinstance(rows, list) or not 1 <= len(rows) <= 100:
        raise ValueError("expected_1_to_100_target_posts")
    result = {}
    for row in rows:
        if not isinstance(row, dict) or set(row) != {"post_id", "price_urls"}:
            raise ValueError("invalid_target")
        mid, urls = row["post_id"], row["price_urls"]
        if not isinstance(mid, str) or not re.fullmatch(r"[1-9][0-9]{0,9}", mid) or mid in result:
            raise ValueError("invalid_or_duplicate_post")
        if not isinstance(urls, list) or len(urls) > 50:
            raise ValueError("invalid_price_urls")
        keys = set()
        for url in urls:
            if not isinstance(url, str) or len(url) > 512 or not BATCH_PRICE_LINK.fullmatch(url.rstrip("/")):
                raise ValueError("invalid_price_url")
            keys.add(price_key(url))
        result[mid] = keys
    return result


def price_key(url):
    address = urlsplit(url)
    return (address.netloc.lower(), address.path.rstrip("/"))


def price_index(targets):
    tables = POSTS if targets is None else targets
    lookup = {}
    for mid, keys in tables.items():
        for key in keys:
            lookup.setdefault(key, set()).add(mid)
    return lookup


def link_matches(value, targets, lookup):
    decoded = unquote(unquote(value))
    posts = POSTS if targets is None else targets
    matches = {mid for mid in POST_LINK.findall(decoded) if mid in posts}
    if targets is None:
        keys = (slug.lower() for slug in PRICE_LINK.findall(decoded))
    else:
        keys = (price_key(link) for link in BATCH_PRICE_LINK.findall(decoded))
    for key in keys:
        matches.update(lookup.get(key, ()))
    return matches


def scan(xml, targets=None):
    if len(xml) > XML_LIMIT or b"\x00" in xml or b"<!ENTITY" in xml.upper():
        raise ValueError("unsupported_xml")
    root = ET.fromstring(xml)
    if root.tag != "yml_catalog" or root.find("shop/offers") is None:
        raise ValueError("unrecognized_catalog")
    offers = root.findall("shop/offers/offer")
    if not offers:
        raise ValueError("empty_catalog")
    lookup = price_index(targets)
    matches = set()
    for node in root.iter():
        for value in (node.text, node.tail, *node.attrib.values()):
            if value:
                matches.update(link_matches(value, targets, lookup))
    return len(offers), sorted(matches)


# These field sets are shared with the successful read-only account audit 46259202795.
STATIC_AD_FIELDS = {
    "TextAdFieldNames": ["Href", "SitelinkSetId", "TurboPageId"],
    "ResponsiveAdFieldNames": ["Href", "SitelinkSetId"],
    "DynamicTextAdFieldNames": ["SitelinkSetId"],
    "TextImageAdFieldNames": ["Href", "TurboPageId"],
    "TextAdBuilderAdFieldNames": ["Href", "TurboPageId"],
    "CpcVideoAdBuilderAdFieldNames": ["Href", "TurboPageId"],
    "CpmBannerAdBuilderAdFieldNames": ["Href"],
    "CpmVideoAdBuilderAdFieldNames": ["Href"],
    "MobileAppAdFieldNames": ["TrackingUrl"],
    "MobileAppImageAdFieldNames": ["TrackingUrl"],
    "MobileAppAdBuilderAdFieldNames": ["TrackingUrl"],
    "ShoppingAdFieldNames": ["SitelinkSetId", "FeedId"],
    "ListingAdFieldNames": ["SitelinkSetId", "FeedId"],
}


def field_values(value, names):
    if isinstance(value, dict):
        for key, child in value.items():
            if key in names and child is not None:
                yield child
            elif isinstance(child, (dict, list)):
                yield from field_values(child, names)
    elif isinstance(value, list):
        for child in value:
            yield from field_values(child, names)


def read_static_links(client, active, targets, *, capture):
    counts = {"ads": 0, "groups": 0, "sitelinks": 0}
    seen_ids = {name: set() for name in counts}
    site_ids = set()
    hits = {mid: set() for mid in targets}
    lookup = price_index(targets)

    def record(row, kind):
        row_id = identity(row["Id"])
        if row_id in seen_ids[kind]:
            raise ValueError("duplicate_static_record")
        seen_ids[kind].add(row_id)
        counts[kind] += 1
        for value in field_values(row, {"Href", "TrackingUrl", "DomainUrl", "Url"}):
            if not isinstance(value, str):
                raise ValueError("invalid_route_field")
            capture.append((kind, row_id, value))
            for mid in link_matches(value, targets, lookup):
                hits[mid].add(kind)

    ordered = sorted(active)
    for start in range(0, len(ordered), 10):
        selection = {"CampaignIds": ordered[start:start + 10]}
        ads = pages(client, "ads", "Ads", {
            "SelectionCriteria": {**selection, "States": ["ON"]},
            "FieldNames": ["Id", "State", "Type"], **STATIC_AD_FIELDS,
        })
        for ad in ads:
            record(ad, "ads")
            site_ids.update(identity(sid) for sid in field_values(ad, {"SitelinkSetId"}))
        groups = pages(client, "adgroups", "AdGroups", {
            "SelectionCriteria": selection, "FieldNames": ["Id", "Type"],
            "DynamicTextAdGroupFieldNames": ["DomainUrl"],
        })
        for group in groups:
            record(group, "groups")
    ordered_sites = sorted(site_ids)
    for start in range(0, len(ordered_sites), 50):
        sets = pages(client, "sitelinks", "SitelinksSets", {
            "SelectionCriteria": {"Ids": ordered_sites[start:start + 50]},
            "FieldNames": ["Id"], "SitelinkFieldNames": ["Href"],
        })
        for item in sets:
            record(item, "sitelinks")
    if seen_ids["sitelinks"] != site_ids:
        raise ValueError("incomplete_sitelink_sets")
    return {"inspected": counts, "literal_matches": {mid: sorted(kinds) for mid, kinds in hits.items()}}



ROUTE_SOURCE_SHA = 'c6bb28a031dce0a460d69b2fe01c7b7cf9a2e795'
PINNED_ROUTES = {'tg_174': ['https://t.me/any_toour/67', 'https://t.me/anytour/1792'], 'tg_12107': ['https://t.me/any_toour/556', 'https://t.me/anytour/809'], 'tg_132': ['https://t.me/any_toour/78', 'https://t.me/anytour/17'], 'tg_469': ['https://t.me/any_toour/12', 'https://t.me/anytour/19'], 'tg_12111': ['https://t.me/any_toour/24', 'https://t.me/anytour/23'], 'tg_70048': ['https://t.me/any_toour/523', 'https://t.me/anytour/37'], 'tg_82606': ['https://t.me/any_toour/248', 'https://t.me/anytour/48'], 'tg_1344': ['https://t.me/any_toour/411', 'https://t.me/anytour/82'], 'tg_260': ['https://t.me/any_toour/118', 'https://t.me/anytour/192'], 'tg_415': ['https://t.me/any_toour/472', 'https://t.me/anytour/1754'], 'tg_2493': ['https://t.me/any_toour/661', 'https://t.me/anytour/196'], 'tg_3452': ['https://t.me/any_toour/220', 'https://t.me/anytour/1148'], 'tg_4181': ['https://t.me/any_toour/555', 'https://t.me/anytour/204'], 'tg_37668': ['https://t.me/any_toour/66', 'https://t.me/anytour/402'], 'tg_43676': ['https://t.me/any_toour/642', 'https://t.me/anytour/414'], 'tg_64895': ['https://t.me/any_toour/49', 'https://t.me/anytour/993'], 'tg_73974': ['https://t.me/any_toour/207', 'https://t.me/anytour/455'], 'tg_74503': ['https://t.me/any_toour/146', 'https://t.me/anytour/474'], 'tg_99713': ['https://t.me/any_toour/641', 'https://t.me/anytour/483'], 'tg_17595': ['https://t.me/any_toour/455', 'https://t.me/anytour/862'], 'tg_358': ['https://t.me/any_toour/65', 'https://t.me/anytour/328'], 'tg_393': ['https://t.me/any_toour/85', 'https://t.me/anytour/1083'], 'tg_1260': ['https://t.me/any_toour/548', 'https://t.me/anytour/288'], 'tg_408': ['https://t.me/any_toour/120', 'https://t.me/anytour/997'], 'tg_15693': ['https://t.me/any_toour/532', 'https://t.me/anytour/224'], 'tg_293': ['https://t.me/any_toour/83', 'https://t.me/anytour/249'], 'tg_1972': ['https://t.me/any_toour/391', 'https://t.me/anytour/316'], 'tg_2588': ['https://t.me/any_toour/689', 'https://t.me/anytour/346'], 'tg_24909': ['https://t.me/any_toour/188', 'https://t.me/anytour/372'], 'tg_57028': ['https://t.me/any_toour/76', 'https://t.me/anytour/626'], 'tg_65877': ['https://t.me/any_toour/227', 'https://t.me/anytour/646'], 'tg_43689': ['https://t.me/any_toour/878', 'https://t.me/anytour/884'], 'tg_47025': ['https://t.me/any_toour/271', 'https://t.me/anytour/901'], 'tg_139': ['https://t.me/any_toour/140', 'https://t.me/anytour/905'], 'tg_435': ['https://t.me/any_toour/96', 'https://t.me/anytour/906'], 'tg_513': ['https://t.me/any_toour/217', 'https://t.me/anytour/908'], 'tg_2470': ['https://t.me/any_toour/658', 'https://t.me/anytour/914'], 'tg_56092': ['https://t.me/any_toour/99', 'https://t.me/anytour/915'], 'tg_59114': ['https://t.me/any_toour/619', 'https://t.me/anytour/917'], 'tg_63191': ['https://t.me/any_toour/674', 'https://t.me/anytour/918'], 'tg_77914': ['https://t.me/any_toour/45', 'https://t.me/anytour/924'], 'tg_106': ['https://t.me/any_toour/468', 'https://t.me/anytour/928'], 'tg_466': ['https://t.me/any_toour/473', 'https://t.me/anytour/925'], 'tg_114': ['https://t.me/any_toour/469', 'https://t.me/anytour/948'], 'tg_140': ['https://t.me/any_toour/209', 'https://t.me/anytour/949'], 'tg_195': ['https://t.me/any_toour/617', 'https://t.me/anytour/952'], 'tg_206': ['https://t.me/any_toour/622', 'https://t.me/anytour/963'], 'tg_231': ['https://t.me/any_toour/598', 'https://t.me/anytour/969'], 'tg_246': ['https://t.me/any_toour/106', 'https://t.me/anytour/970'], 'tg_263': ['https://t.me/any_toour/90', 'https://t.me/anytour/999'], 'tg_266': ['https://t.me/any_toour/757', 'https://t.me/anytour/1003'], 'tg_371': ['https://t.me/any_toour/80', 'https://t.me/anytour/1037'], 'tg_416': ['https://t.me/any_toour/42', 'https://t.me/anytour/1051'], 'tg_465': ['https://t.me/any_toour/116', 'https://t.me/anytour/1052'], 'tg_497': ['https://t.me/any_toour/597', 'https://t.me/anytour/1057'], 'tg_932': ['https://t.me/any_toour/574', 'https://t.me/anytour/1059'], 'tg_948': ['https://t.me/any_toour/582', 'https://t.me/anytour/1087'], 'tg_964': ['https://t.me/any_toour/259', 'https://t.me/anytour/1110'], 'tg_975': ['https://t.me/any_toour/254', 'https://t.me/anytour/1131'], 'tg_1013': ['https://t.me/any_toour/591', 'https://t.me/anytour/920'], 'tg_64918': ['https://t.me/any_toour/1046', 'https://t.me/anytour/1020'], 'tg_996': ['https://t.me/any_toour/325', 'https://t.me/anytour/1063'], 'tg_4091': ['https://t.me/any_toour/264', 'https://t.me/anytour/1092'], 'tg_75100': ['https://t.me/any_toour/726', 'https://t.me/anytour/1380'], 'tg_150': ['https://t.me/any_toour/71', 'https://t.me/anytour/1034'], 'tg_288': ['https://t.me/any_toour/471', 'https://t.me/anytour/1128'], 'tg_483': ['https://t.me/any_toour/575', 'https://t.me/anytour/603'], 'tg_713': ['https://t.me/any_toour/297', 'https://t.me/anytour/731'], 'tg_768': ['https://t.me/any_toour/855', 'https://t.me/anytour/516'], 'tg_11791': ['https://t.me/any_toour/1047', 'https://t.me/anytour/560'], 'tg_26844': ['https://t.me/any_toour/1048', 'https://t.me/anytour/799'], 'tg_28460': ['https://t.me/any_toour/743', 'https://t.me/anytour/1570'], 'tg_54605': ['https://t.me/any_toour/431', 'https://t.me/anytour/892'], 'tg_64914': ['https://t.me/any_toour/426', 'https://t.me/anytour/938'], 'tg_82106': ['https://t.me/any_toour/754', 'https://t.me/anytour/983'], 'tg_107938': ['https://t.me/any_toour/224', 'https://t.me/anytour/783'], 'tg_236': ['https://t.me/any_toour/1110', 'https://t.me/anytour/1074'], 'tg_454': ['https://t.me/any_toour/62', 'https://t.me/anytour/956'], 'tg_1035': ['https://t.me/any_toour/185', 'https://t.me/anytour/610'], 'tg_1105': ['https://t.me/any_toour/349', 'https://t.me/anytour/1018'], 'tg_1451': ['https://t.me/any_toour/151', 'https://t.me/anytour/702'], 'tg_1960': ['https://t.me/any_toour/203', 'https://t.me/anytour/578'], 'tg_3415': ['https://t.me/any_toour/258', 'https://t.me/anytour/755'], 'tg_4270': ['https://t.me/any_toour/857', 'https://t.me/anytour/911'], 'tg_51238': ['https://t.me/any_toour/514', 'https://t.me/anytour/431'], 'tg_79071': ['https://t.me/any_toour/234', 'https://t.me/anytour/846'], 'tg_85417': ['https://t.me/any_toour/638', 'https://t.me/anytour/737'], 'tg_109': ['https://t.me/any_toour/82', 'https://t.me/anytour/819'], 'tg_125': ['https://t.me/any_toour/77', 'https://t.me/anytour/852'], 'tg_133': ['https://t.me/any_toour/735', 'https://t.me/anytour/867'], 'tg_247': ['https://t.me/any_toour/206', 'https://t.me/anytour/889'], 'tg_272': ['https://t.me/any_toour/117', 'https://t.me/anytour/894'], 'tg_287': ['https://t.me/any_toour/95', 'https://t.me/anytour/964'], 'tg_302': ['https://t.me/any_toour/222', 'https://t.me/anytour/972'], 'tg_441': ['https://t.me/any_toour/121', 'https://t.me/anytour/1001'], 'tg_599': ['https://t.me/any_toour/839', 'https://t.me/anytour/995'], 'tg_632': ['https://t.me/any_toour/928', 'https://t.me/anytour/955'], 'tg_706': ['https://t.me/any_toour/853', 'https://t.me/anytour/355'], 'tg_954': ['https://t.me/any_toour/393', 'https://t.me/anytour/1055'], 'tg_955': ['https://t.me/any_toour/392', 'https://t.me/anytour/1095'], 'tg_1032': ['https://t.me/any_toour/387', 'https://t.me/anytour/1069'], 'tg_1055': ['https://t.me/any_toour/419', 'https://t.me/anytour/1090'], 'tg_1067': ['https://t.me/any_toour/273', 'https://t.me/anytour/1066'], 'tg_1100': ['https://t.me/any_toour/173', 'https://t.me/anytour/1072'], 'tg_1142': ['https://t.me/any_toour/343', 'https://t.me/anytour/1081'], 'tg_1151': ['https://t.me/any_toour/152', 'https://t.me/anytour/1102'], 'tg_1221': ['https://t.me/any_toour/238', 'https://t.me/anytour/1078'], 'tg_1334': ['https://t.me/any_toour/169', 'https://t.me/anytour/664'], 'tg_1336': ['https://t.me/any_toour/453', 'https://t.me/anytour/1032'], 'tg_1421': ['https://t.me/any_toour/552', 'https://t.me/anytour/1076'], 'tg_1429': ['https://t.me/any_toour/285', 'https://t.me/anytour/1125'], 'tg_2522': ['https://t.me/any_toour/1049', 'https://t.me/anytour/1120'], 'tg_2794': ['https://t.me/any_toour/1056', 'https://t.me/anytour/768'], 'tg_4060': ['https://t.me/any_toour/289', 'https://t.me/anytour/916'], 'tg_8020': ['https://t.me/any_toour/899', 'https://t.me/anytour/839'], 'tg_32322': ['https://t.me/any_toour/682', 'https://t.me/anytour/1603'], 'tg_1014': ['https://t.me/any_toour/345', 'https://t.me/anytour/1604'], 'tg_14140': ['https://t.me/any_toour/593', 'https://t.me/anytour/909'], 'tg_1402': ['https://t.me/any_toour/312', 'https://t.me/anytour/1085'], 'tg_1959': ['https://t.me/any_toour/470', 'https://t.me/anytour/526'], 'tg_13872': ['https://t.me/any_toour/57', 'https://t.me/anytour/842'], 'tg_13873': ['https://t.me/any_toour/58', 'https://t.me/anytour/774'], 'tg_280': ['https://t.me/any_toour/59', 'https://t.me/anytour/292'], 'tg_1569': ['https://t.me/any_toour/571', 'https://t.me/anytour/674'], 'tg_1096': ['https://t.me/any_toour/302', 'https://t.me/anytour/743'], 'tg_1257': ['https://t.me/any_toour/251', 'https://t.me/anytour/865'], 'tg_1149': ['https://t.me/any_toour/741', 'https://t.me/anytour/890'], 'tg_1033': ['https://t.me/any_toour/212', 'https://t.me/anytour/698'], 'tg_1143': ['https://t.me/any_toour/235', 'https://t.me/anytour/738'], 'tg_1420': ['https://t.me/any_toour/540', 'https://t.me/anytour/769'], 'tg_1196': ['https://t.me/any_toour/440', 'https://t.me/anytour/860'], 'tg_1246': ['https://t.me/any_toour/351', 'https://t.me/anytour/885'], 'tg_1258': ['https://t.me/any_toour/280', 'https://t.me/anytour/418'], 'tg_1354': ['https://t.me/any_toour/197', 'https://t.me/anytour/453'], 'tg_1456': ['https://t.me/any_toour/362', 'https://t.me/anytour/919'], 'tg_28326': ['https://t.me/any_toour/347', 'https://t.me/anytour/967'], 'tg_961': ['https://t.me/any_toour/348', 'https://t.me/anytour/971'], 'tg_1433': ['https://t.me/any_toour/350', 'https://t.me/anytour/1314'], 'tg_78905': ['https://t.me/any_toour/354', 'https://t.me/anytour/1510'], 'tg_21475': ['https://t.me/any_toour/63', 'https://t.me/anytour/445'], 'tg_1963': ['https://t.me/any_toour/64', 'https://t.me/anytour/587'], 'tg_32575': ['https://t.me/any_toour/47', 'https://t.me/anytour/596'], 'tg_112914': ['https://t.me/any_toour/48', 'https://t.me/anytour/876'], 'tg_262': ['https://t.me/any_toour/50', 'https://t.me/anytour/1080'], 'tg_12119': ['https://t.me/any_toour/52', 'https://t.me/anytour/1039'], 'tg_26044': ['https://t.me/any_toour/53', 'https://t.me/anytour/1528'], 'tg_66150': ['https://t.me/any_toour/54', 'https://t.me/anytour/1736'], 'tg_108146': ['https://t.me/any_toour/190', 'https://t.me/anytour/937'], 'tg_1362': ['https://t.me/any_toour/191', 'https://t.me/anytour/950'], 'tg_1702': ['https://t.me/any_toour/515', 'https://t.me/anytour/953'], 'tg_237': ['https://t.me/any_toour/46', 'https://t.me/anytour/1021'], 'tg_28448': ['https://t.me/any_toour/370', 'https://t.me/anytour/1434'], 'tg_88750': ['https://t.me/any_toour/356', 'https://t.me/anytour/926'], 'tg_1649': ['https://t.me/any_toour/369', 'https://t.me/anytour/882'], 'tg_1015': ['https://t.me/any_toour/368', 'https://t.me/anytour/1526'], 'tg_1716': ['https://t.me/any_toour/371', 'https://t.me/anytour/1250'], 'tg_1026': ['https://t.me/any_toour/263', 'https://t.me/anytour/676'], 'tg_55828': ['https://t.me/any_toour/268', 'https://t.me/anytour/1121'], 'tg_63833': ['https://t.me/any_toour/422', 'https://t.me/anytour/1093'], 'tg_2651': ['https://t.me/any_toour/424', 'https://t.me/anytour/605'], 'tg_2673': ['https://t.me/any_toour/425', 'https://t.me/anytour/1534'], 'tg_28512': ['https://t.me/any_toour/353', 'https://t.me/anytour/1461'], 'tg_2490': ['https://t.me/any_toour/685', 'https://t.me/anytour/912'], 'tg_42647': ['https://t.me/any_toour/718', 'https://t.me/anytour/957'], 'tg_8094': ['https://t.me/any_toour/905', 'https://t.me/anytour/567'], 'tg_73082': ['https://t.me/any_toour/1025', 'https://t.me/anytour/588'], 'tg_232': ['https://t.me/any_toour/55', 'https://t.me/anytour/831'], 'tg_456': ['https://t.me/any_toour/60', 'https://t.me/anytour/476'], 'tg_240': ['https://t.me/any_toour/22', 'https://t.me/anytour/501'], 'tg_1074': ['https://t.me/any_toour/189', 'https://t.me/anytour/232'], 'tg_1439': ['https://t.me/any_toour/300', 'https://t.me/anytour/954'], 'tg_28581': ['https://t.me/any_toour/326', 'https://t.me/anytour/270'], 'tg_218': ['https://t.me/any_toour/673', 'https://t.me/anytour/579'], 'tg_325': ['https://t.me/any_toour/599', 'https://t.me/anytour/208'], 'tg_418': ['https://t.me/any_toour/566', 'https://t.me/anytour/300'], 'tg_352': ['https://t.me/any_toour/346', 'https://t.me/anytour/540'], 'tg_12112': ['https://t.me/any_toour/43', 'https://t.me/anytour/1046'], 'tg_70030': ['https://t.me/any_toour/517', 'https://t.me/anytour/982'], 'tg_1273': ['https://t.me/any_toour/355', 'https://t.me/anytour/1098'], 'tg_73055': ['https://t.me/any_toour/510', 'https://t.me/anytour/927'], 'tg_91404': ['https://t.me/any_toour/476', 'https://t.me/anytour/913'], 'tg_21695': ['https://t.me/any_toour/166', 'https://t.me/anytour/727'], 'tg_118475': ['https://t.me/any_toour/194', 'https://t.me/anytour/1780'], 'tg_3405': ['https://t.me/any_toour/158', 'https://t.me/anytour/1760']}
TARGETS = {'727': set(), '1725': {('anytour.online', '/poisk-turov-tg/d7d50re97y'), ('anytour.online', '/poisk-turov-tg/8z1n1p4rk1'), ('anytour.online', '/poisk-turov-tg/n04mo9e8g3'), ('anytour.online', '/poisk-turov-tg/4ce74t6fa6'), ('anytour.online', '/poisk-turov-tg/v54f5m0u0y'), ('anytour.online', '/poisk-turov-tg/w6h19rm98o')}, '1706': {('anytour.online', '/poisk-turov-tg/k60i3nt32q')}, '1056': set(), '1077': set(), '1784': {('anytour.online', '/poisk-turov-tg/0s7s5m6e4h')}, '1763': {('anytour.online', '/poisk-turov-tg/c7j14ar28c')}, '1788': {('anytour.online', '/poisk-turov-tg/i3s6q1i6e8')}, '1787': {('anytour.online', '/poisk-turov-tg/x0m28zx0u0'), ('anytour.online', '/poisk-turov-tg/y02ti23u7j')}, '1790': {('anytour.online', '/poisk-turov-tg/6pg5e74ur5'), ('anytour.online', '/poisk-turov-tg/4pf2f4m13r')}, '1700': {('anytour.online', '/poisk-turov-tg/3i0sg91m4a')}, '1696': {('anytour.online', '/poisk-turov-tg/8h9t1fo3d4')}, '1665': {('anytour.online', '/poisk-turov-tg/4so23xx60l')}, '1653': {('anytour.online', '/poisk-turov-tg/z6q82ud11o'), ('anytour.online', '/poisk-turov-tg/1o5j6sw68o')}, '1723': {('anytour.online', '/poisk-turov-tg/u3c8z61o2j')}, '1679': {('anytour.online', '/poisk-turov-tg/w91z0j6pb4')}, '1585': {('anytour.online', '/poisk-turov-tg/8p8nz85i0e')}, '1596': {('anytour.online', '/poisk-turov-tg/b79bz8u8r1'), ('anytour.online', '/poisk-turov-tg/q54tz5j33h'), ('anytour.online', '/poisk-turov-tg/a16pe97ec3'), ('anytour.online', '/poisk-turov-tg/j40a1a5a1l')}, '1642': {('anytour.online', '/poisk-turov-tg/6q1n0y4u3o'), ('anytour.online', '/poisk-turov-tg/8j7mn9k74b')}, '1584': {('anytour.com', '/poisk-turov-tg/2e1f9lj1t9')}, '1641': {('anytour.online', '/poisk-turov-tg/1a2k7f6a8s'), ('anytour.online', '/poisk-turov-tg/7vw4p8x01a')}, '1586': {('anytour.online', '/poisk-turov-tg/8o0n1um06b')}, '1691': {('anytour.online', '/poisk-turov-tg/w0s9y5k04m')}, '1548': {('anytour.online', '/poisk-turov-tg/o48me9s56n')}, '1571': {('anytour.online', '/poisk-turov-tg/1sl65f3hf7'), ('anytour.online', '/poisk-turov-tg/3s0pp80a2x'), ('anytour.online', '/poisk-turov-tg/3t7sa0n02p')}, '1709': {('anytour.online', '/poisk-turov-tg/8t6m4gq9c2')}, '1654': {('anytour.online', '/poisk-turov-tg/5z6lv0t3d3')}, '1620': {('anytour.online', '/poisk-turov-tg/l36nt4g84f'), ('anytour.online', '/poisk-turov-tg/b75qi0q3e6'), ('anytour.online', '/poisk-turov-tg/l8q75mc56u'), ('anytour.online', '/poisk-turov-tg/2m2ct2l82c')}, '1695': {('anytour.online', '/poisk-turov-tg/3o0qe4u4c8'), ('anytour.online', '/poisk-turov-tg/i83a8g7vc7'), ('anytour.online', '/poisk-turov-tg/7y5o5is7n9'), ('anytour.online', '/poisk-turov-tg/c92a0me00m')}, '1705': {('anytour.com', '/poisk-turov-tg/6g5ra49c8o'), ('anytour.com', '/poisk-turov-tg/f54o3n4nt7'), ('anytour.com', '/poisk-turov-tg/y15i1d9su8'), ('anytour.com', '/poisk-turov-tg/6x6l3kx03n')}, '1713': {('anytour.online', '/poisk-turov-tg/5z2jm5i60m'), ('anytour.online', '/poisk-turov-tg/0vk58g3vg7'), ('anytour.online', '/poisk-turov-tg/c0m38z3u9h'), ('anytour.online', '/poisk-turov-tg/r14d2d2y3f')}, '1484': {('anytour.online', '/poisk-turov-tg/k61a0p3kw2')}, '1316': {('anytour.online', '/poisk-turov-tg/x47ic19j4x'), ('anytour.online', '/poisk-turov-tg/6u4bz1l88s')}, '1219': {('anytour.online', '/poisk-turov/k2u2b9l51q'), ('anytour.online', '/poisk-turov/3ak21lr5s3')}, '1319': {('anytour.online', '/poisk-turov-tg/9q7u4x4mh8'), ('anytour.online', '/poisk-turov-tg/8f0t1e4on7')}, '1541': {('anytour.online', '/poisk-turov-tg/s32i1i9az0')}, '1165': {('anytour.online', '/poisk-turov/j22s7r3b3v'), ('anytour.online', '/poisk-turov/8b1ni26fg6')}, '1187': {('anytour.online', '/poisk-turov/2v8ws2t8t0'), ('anytour.online', '/poisk-turov/f4g70a2vt1')}, '1342': {('anytour.online', '/poisk-turov-tg/z8r1v8v9n6'), ('anytour.online', '/poisk-turov-tg/o9k16o5kz1')}, '1635': {('anytour.online', '/poisk-turov-tg/6t8ny53y5s')}, '1638': {('anytour.online', '/poisk-turov-tg/5l9xf6s7r0'), ('anytour.online', '/poisk-turov-tg/4g4vn89gw6')}, '1179': {('anytour.online', '/poisk-turov/9h6nz22z7a')}, '1714': {('anytour.online', '/poisk-turov-tg/r3c98rb3f2')}, '1260': set(), '1508': {('anytour.online', '/poisk-turov-tg/8bg26r7wo2'), ('anytour.online', '/poisk-turov-tg/c6w66sb48x')}, '1156': {('anytour.online', '/poisk-turov/1x0gs2q0o4')}, '1408': {('anytour.online', '/poisk-turov-tg/5st3w3r7s1'), ('anytour.online', '/poisk-turov-tg/1lk54v4i5e')}, '1158': {('anytour.online', '/poisk-turov/5i8ok4a4l2')}, '1321': {('anytour.online', '/poisk-turov-tg/o5n97y7nt8'), ('anytour.online', '/poisk-turov-tg/a56nb9n6g5'), ('anytour.online', '/poisk-turov-tg/2u1ak1e8f6')}, '1601': {('anytour.online', '/poisk-turov-tg/q35w3l4m8u')}, '1551': {('anytour.online', '/poisk-turov-tg/d79p1no2r9'), ('anytour.online', '/poisk-turov-tg/3mg0d1n5q9')}, '931': set(), '1067': set(), '1254': {('anytour.online', '/poisk-turov-tg/f44nr9r24q')}, '1451': {('anytour.online', '/poisk-turov-tg/1gy7b5g71f')}, '220': set(), '805': set(), '612': set(), '1042': set(), '1012': set(), '277': set(), '1105': set(), '1664': {('anytour.online', '/poisk-turov-tg/v33gq45dq1')}, '1279': set(), '1760': set(), '594': set(), '1678': {('anytour.online', '/poisk-turov-tg/o75qx5i91k')}, '716': set(), '325': set(), '237': set(), '230': set(), '1016': set(), '1780': set(), '1711': {('anytour.online', '/poisk-turov-tg/o02ye32mm3'), ('anytour.online', '/poisk-turov-tg/e0n35ik68p'), ('anytour.online', '/poisk-turov-tg/5ze78i2u1g')}, '1138': set(), '1521': {('anytour.online', '/poisk-turov-tg/a2v05z0p3t')}, '930': set(), '923': set(), '1058': set(), '266': set(), '1737': {('anytour.online', '/poisk-turov-tg/s6e6y54ua5')}, '1103': set(), '647': set(), '1256': set(), '1265': set(), '1272': set(), '1280': set(), '1288': set(), '1295': set(), '1307': set(), '1317': set(), '1350': set(), '1002': set(), '1253': set(), '1405': set(), '1416': set(), '1426': set(), '1438': set(), '1494': set(), '1503': set(), '1572': {('anytour.online', '/poisk-turov-tg/i67wn3q6x3')}, '1583': {('anytour.online', '/poisk-turov-tg/u74qo0k8j0')}, '1640': {('anytour.online', '/poisk-turov-tg/0r8fc0n3x0')}, '1734': {('anytour.online', '/poisk-turov-tg/1d8q7xo31c'), ('anytour.online', '/poisk-turov-tg/o0j1g20g0t')}, '1735': {('anytour.online', '/poisk-turov-tg/1s8cg7l46h')}, '1033': set(), '1109': set(), '1588': {('anytour.online', '/poisk-turov-tg/7an44qq07m'), ('anytour.online', '/poisk-turov-tg/y6s47g7y6o'), ('anytour.online', '/poisk-turov-tg/i75n7r9a7g'), ('anytour.online', '/poisk-turov-tg/v84ye49lx6'), ('anytour.online', '/poisk-turov-tg/s54l8o0qq0')}, '1590': {('anytour.online', '/poisk-turov-tg/7ll5s0o2s8'), ('anytour.online', '/poisk-turov-tg/0zf20es82i'), ('anytour.online', '/poisk-turov-tg/z2w19h4ah6'), ('anytour.online', '/poisk-turov-tg/m4f3s2y85l')}, '1612': {('anytour.online', '/poisk-turov-tg/i45ql9j88q'), ('anytour.online', '/poisk-turov-tg/x18d9o7a4i'), ('anytour.online', '/poisk-turov-tg/5g7r7gs33t')}, '1634': {('anytour.online', '/poisk-turov-tg/c6j93um6x6'), ('anytour.online', '/poisk-turov-tg/2tp7c3a82k'), ('anytour.online', '/poisk-turov-tg/e2e28o2sz8'), ('anytour.online', '/poisk-turov-tg/w86m3ws4t0'), ('anytour.online', '/poisk-turov-tg/s60ql54jf8'), ('anytour.online', '/poisk-turov-tg/6w5x2cw55f')}, '1651': {('anytour.online', '/poisk-turov-tg/2dq4l0z71k'), ('anytour.online', '/poisk-turov-tg/t5v2q54hg8'), ('anytour.online', '/poisk-turov-tg/1o0g4c0x2o'), ('anytour.online', '/poisk-turov-tg/k2w5h8h28r')}, '1677': {('anytour.online', '/poisk-turov-tg/n41eu4w94l'), ('anytour.online', '/poisk-turov-tg/5f4eq6v53a'), ('anytour.online', '/poisk-turov-tg/k64ak57p3c'), ('anytour.online', '/poisk-turov-tg/w69g9f3qb0'), ('anytour.online', '/poisk-turov-tg/6iy1o8o3f1')}, '1701': {('anytour.online', '/poisk-turov-tg/6wa27zj5b8'), ('anytour.online', '/poisk-turov-tg/2r6tm24ni7'), ('anytour.online', '/poisk-turov-tg/t9c8e37n7v')}, '1702': {('anytour.online', '/poisk-turov-tg/4j6zb2c2u7'), ('anytour.online', '/poisk-turov-tg/d98b1pk82t'), ('anytour.online', '/poisk-turov-tg/m6b9b0v3o2'), ('anytour.online', '/poisk-turov-tg/g7s9j75u3e')}, '1710': {('anytour.online', '/poisk-turov-tg/0is05j2zn2'), ('anytour.online', '/poisk-turov-tg/w6h39c3l4x'), ('anytour.online', '/poisk-turov-tg/4ur2o79hq1'), ('anytour.online', '/poisk-turov-tg/z65w2je03s')}, '1712': {('anytour.online', '/poisk-turov-tg/3d1gs4w5c0'), ('anytour.online', '/poisk-turov-tg/m4v02r8x4m'), ('anytour.online', '/poisk-turov-tg/s8i76w4fw6'), ('anytour.online', '/poisk-turov-tg/3qk3p5m0i3')}}

"""Resolve public landing routes without opening a Direct click or a bot start."""
from collections import Counter, defaultdict
from html.parser import HTMLParser
from urllib.parse import parse_qsl, urlencode, urljoin, urlsplit, urlunsplit


DERIVED = "https://app.anytoour.ru/hotel-posts-telegram-main19.php"
CANONICAL = "https://app.anytoour.ru/feed/hotel-posts-telegram.xml"
TELEGRAM = {"t.me", "telegram.me"}
SHARED = {"tg_118475", "tg_3405"}
OWNED_PAGES = {"anytour.online", "www.anytour.online", "app.anytoour.ru", "anytoour.ru", "www.anytoour.ru", "tour-max.ru", "www.tour-max.ru", "tg.rhat.ru"}
PUBLIC_PATH = re.compile(r"/(?:[a-zA-Z0-9_-]{1,80}/){0,8}(?:[a-zA-Z0-9_-]{1,80}(?:\.[a-zA-Z0-9]{1,5})?)?")
NONPUBLIC_SEGMENTS = {"admin", "auth", "authentication", "api", "bitrix", "cgi-bin", "login", "logout", "manager", "manager2", "webhook"}
FEED_READ_PATH = re.compile(r"/(?:[\w-]{1,70}/){0,6}[\w-]{1,90}\.(?:xml|csv|yml|json|txt|php)", re.I)
POST_PATH = re.compile(r"/(?:s/)?(anytour|any_toour)/([1-9][0-9]{0,9})/?", re.I)
OFFER = re.compile(r"tg_[1-9][0-9]{0,11}")
HTTP_REDIRECT = {301, 302, 303, 307, 308}
ROUTE_PARAMETERS = {"id", "offer", "url", "to", "target", "redirect", "redirect_url", "startapp", "region"}
PROVIDER_NOTE = "configured URLs and controlled landing reads; no advertising clicks or private sessions"
REPORT_TIME = time.monotonic() + 205
OPEN = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())


def address(value):
    if len(value) > 4096 or any(ord(c) < 32 for c in value):
        raise ValueError("invalid_url")
    parsed = urlsplit(value)
    if parsed.scheme not in ("https", "http") or not parsed.hostname or parsed.username is not None or parsed.port is not None:
        raise ValueError("invalid_url")
    return parsed


def route_label(value):
    try:
        parsed = address(value)
        path = re.sub(r"(?<=/)[A-Za-z0-9_-]{25,}(?=/|$)", "[opaque]", parsed.path).split("/+", 1)[0]
        return {"host": parsed.hostname, "scheme": parsed.scheme, "path": path[:220],
                "query_keys": sorted({key for key, _ in parse_qsl(parsed.query, max_num_fields=40)})}
    except ValueError:
        return {"scheme": "unknown"}


def telegram_post(parsed):
    match = POST_PATH.fullmatch(parsed.path)
    if parsed.hostname in TELEGRAM and match:
        return match[1].lower(), match[2]
    return None


def telegram_offer(parsed):
    if parsed.hostname == "app.anytoour.ru" and parsed.path == "/hotel-posts-telegram-main19.php":
        match = re.fullmatch(r"offer=(tg_[1-9][0-9]{0,11})", parsed.query)
        return match[1] if match else None
    if parsed.hostname not in TELEGRAM or parsed.path.lower().rstrip("/") != "/any_tour_bot":
        return None
    values = [val for key, val in parse_qsl(parsed.query, max_num_fields=40) if key == "startapp"]
    if len(values) != 1:
        return None
    match = re.fullmatch(r"(?:(?:\{yclid\}|\{logid\}|[0-9]{1,30})_)?(tg_[1-9][0-9]{0,11})", values[0])
    return match[1] if match else None


def public_get(url, limit, timeout=7):
    if time.monotonic() >= REPORT_TIME:
        raise TimeoutError("audit_budget")
    request = urllib.request.Request(url, headers={"User-Agent": "AnyTour read-only route audit", "Accept": "*/*"})
    try:
        response = OPEN.open(request, timeout=min(timeout, max(1, REPORT_TIME - time.monotonic())))
    except urllib.error.HTTPError as exc:
        response = exc
    with response:
        body = response.read(limit + 1) if response.status == 200 else b""
        return response.status, response.headers, body


def exact_public_get(url, limit):
    status, _, body = public_get(url, limit)
    if status != 200 or len(body) > limit:
        raise ValueError("public_read_failed")
    return body


class Refresh(HTMLParser):
    def __init__(self, content):
        super().__init__()
        self.locations = []
        self.anchors = []
        self.has_scripts = False
        self.feed(content)

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag == "script":
            self.has_scripts = True
        if tag == "a" and attributes.get("href"):
            self.anchors.append(attributes["href"])
        if tag == "meta" and (attributes.get("http-equiv") or "").lower() == "refresh":
            match = re.fullmatch(r"\s*[0-9.]+\s*;\s*url\s*=\s*(.+)", attributes.get("content") or "", re.I)
            if match:
                self.locations.append(match[1].strip().strip("\"'"))


class AuditRoutes:
    def __init__(self, prices):
        self.prices = prices
        self.price_lookup = price_index(prices)
        self.offer_cache = {}
        self.probe_cache = {}
        self.landing_evidence = {}
        self.network_reads = 0

    def offer(self, offer):
        if offer not in self.offer_cache:
            try:
                document = json.loads(exact_public_get(DERIVED + "?offer=" + offer, 4096))
                if document.get("offer_id") != offer or not telegram_post(address(document["post_url"])):
                    raise ValueError("invalid_resolver_receipt")
                self.offer_cache[offer] = document["post_url"]
            except (ValueError, OSError, KeyError, TypeError):
                self.offer_cache[offer] = None
        return self.offer_cache[offer]

    def inspect(self, raw):
        if raw not in self.probe_cache:
            self.probe_cache[raw] = self.trace(raw)
        return self.probe_cache[raw]

    def trace(self, raw):
        visited = set()
        steps = []
        url = raw
        for _ in range(8):
            if url.startswith("tg://resolve?"):
                try:
                    params = parse_qsl(urlsplit(url).query, max_num_fields=20)
                    domain = [val for key, val in params if key == "domain"]
                    message = [val for key, val in params if key == "post"]
                    if len(domain) == len(message) == 1 and domain[0].lower() in ("anytour", "any_toour") and re.fullmatch(r"[1-9]\d{0,9}", message[0]):
                        url = "https://t.me/" + domain[0] + "/" + message[0]
                except ValueError:
                    pass
            try:
                parsed = address(url)
                query = parse_qsl(parsed.query, max_num_fields=40)
                post = telegram_post(parsed)
                offer = telegram_offer(parsed)
            except ValueError:
                return "unknown_invalid_or_dynamic_url", [], steps
            if post:
                channel, mid = post
                matches = [mid] if channel == "anytour" and mid in self.prices else []
                return "telegram_post", matches, steps + [f"{channel}/{mid}"]
            price = self.price_lookup.get(price_key(url))
            if price:
                return "legacy_price_url", sorted(price), steps
            if offer:
                steps.append("miniapp:" + offer)
                next_url = self.offer(offer)
                if not next_url:
                    return "unknown_resolver", [], steps
                url = next_url
                continue
            if parsed.hostname in TELEGRAM and re.fullmatch(r"/(?:s/)?(?:anytour|any_toour)/?", parsed.path, re.I):
                return "telegram_channel_no_post", [], steps
            if parsed.hostname in TELEGRAM and re.match(r"/(?:joinchat/|\+)", parsed.path, re.I):
                return "telegram_invite_no_post", [], steps
            if parsed.hostname == "max.ru" and parsed.path == "/id9704048781_2_bot":
                for key, value in query:
                    encoded = value.rpartition("_ctx1_")[2] if key == "startapp" and "_ctx1_" in value else ""
                    if re.fullmatch(r"[a-zA-Z0-9_-]{1,300}", encoded):
                        try:
                            payload = json.loads(base64.urlsafe_b64decode(encoded + "=" * (-len(encoded) % 4)))
                            if re.fullmatch(r"max_[1-9][0-9]{0,11}", payload.get("offer_id", "")):
                                return "max_miniapp", [], steps
                        except (AttributeError, TypeError, ValueError):
                            pass
            if parsed.hostname == "max.ru" and re.match(r"/(?:join/|channel_)", parsed.path, re.I):
                return "max_native", [], steps
            if parsed.scheme != "https":
                return "unknown_http_downgrade", [], steps
            approved_shortlink = parsed.hostname == "anyour.ru" and parsed.path in ("/tg/", "/max/") and not parsed.query
            if not approved_shortlink and (parsed.hostname not in OWNED_PAGES or not PUBLIC_PATH.fullmatch(parsed.path or "/") or NONPUBLIC_SEGMENTS.intersection(parsed.path.lower().split("/"))):
                return "unknown_unverified_route", [], steps
            selected = [(key, value) for key, value in query if key in ROUTE_PARAMETERS]
            sanitized = urlunsplit(("https", parsed.hostname, parsed.path or "/", urlencode(selected), ""))
            if sanitized in visited:
                return "unknown_loop", [], steps
            visited.add(sanitized)
            if self.network_reads >= 100:
                return "unknown_probe_limit", [], steps
            self.network_reads += 1
            try:
                status, headers, body = public_get(sanitized, 65536, 4)
            except OSError:
                return "unknown_transport", [], steps
            if status in HTTP_REDIRECT:
                location = headers.get("Location")
                if not location:
                    return "unknown_missing_location", [], steps
                steps.append(f"{parsed.hostname} → HTTP {status}")
                url = urljoin(sanitized, location)
                continue
            if status == 200 and "html" in headers.get("Content-Type", "").lower():
                refresh = Refresh(body.decode("utf-8", errors="replace"))
                if len(refresh.locations) == 1:
                    steps.append(parsed.hostname + " → HTML refresh")
                    url = urljoin(sanitized, refresh.locations[0])
                    continue
                cta_matches = set()
                messenger_anchors = []
                for link in refresh.anchors:
                    try:
                        absolute = urljoin(sanitized, link)
                        parsed_anchor = address(absolute)
                        post = telegram_post(parsed_anchor)
                    except ValueError:
                        continue
                    if post and post[0] == "anytour" and post[1] in self.prices:
                        cta_matches.add(post[1])
                    if approved_shortlink and parsed_anchor.hostname in TELEGRAM | {"max.ru"}:
                        messenger_anchors.append(route_label(absolute))
                self.landing_evidence[raw] = {"terminal": route_label(sanitized), "html_bounded": len(body) > 65536,
                                              "has_scripts": refresh.has_scripts, "exact_post_anchors": sorted(cta_matches),
                                              "messenger_anchors": messenger_anchors[:10]}
            return f"unknown_landing_http_{status}", [], steps
        return "unknown_hop_limit", [], steps


def publisher_check(audit):
    sources = {}
    for url, label in PUBLIC_SOURCES.items():
        try:
            data = exact_public_get(url, XML_LIMIT)
            count, literal = scan(data, audit.prices)
            offers = ET.fromstring(data).findall("shop/offers/offer")
            links = {row.attrib.get("id"): row.findtext("url") for row in offers}
            if len(links) != count or None in links or not all(links.values()):
                raise ValueError("invalid_offer_identity")
            sources[label] = links
            RESULT["publisher"][label] = {"offers": count, "literal": literal, "sha256": hashlib.sha256(data).hexdigest()}
        except (ValueError, ET.ParseError, OSError):
            RESULT["publisher"][label] = {"state": "unavailable"}

    mini = sources.get(PUBLIC_SOURCES[DERIVED], {})
    base = sources.get(PUBLIC_SOURCES[CANONICAL], {})
    if not mini or mini.keys() != base.keys() or any(not OFFER.fullmatch(key) or telegram_offer(address(value)) != key for key, value in mini.items()):
        RESULT["telegram_projection"] = {"state": "publisher_join_unverified"}
        return

    candidates = {}
    mismatches = []
    for offer, raw in base.items():
        bound = PINNED_ROUTES.get(offer)
        recorded = telegram_post(address(raw))
        if not recorded or (bound and raw not in bound):
            mismatches.append(offer)
            continue
        projected = telegram_post(address(bound[1])) if bound else recorded
        if (projected[0] == "anytour" and projected[1] in audit.prices) or offer in SHARED:
            candidates[offer] = {"from": raw, "proposed": "https://t.me/" + "/".join(projected), "live": audit.offer(offer)}

    control = next(offer for offer in mini if offer not in PINNED_ROUTES)
    sampled = {"offer": control, "expected": base[control], "live": audit.offer(control)}
    RESULT["telegram_projection"] = {
        "state": "identified" if not mismatches and sampled["live"] == sampled["expected"] else "partial",
        "joined_offers": len(mini), "pin": ROUTE_SOURCE_SHA, "candidates": candidates, "control": sampled,
        "preimage_mismatches": mismatches,
    }


def account_check(client, audit):
    active, feeds = inventory(client)
    addresses = []
    literal = read_static_links(client, active, audit.prices, capture=addresses)
    unchanged = []
    if inventory(client) != (active, feeds) or read_static_links(client, active, audit.prices, capture=unchanged) != literal or sorted(unchanged) != sorted(addresses):
        raise ValueError("account_inventory_changed")
    resolved = defaultdict(Counter)
    evidence = defaultdict(list)
    location_evidence = []
    for surface, record, href in addresses:
        state, mids, chain = audit.inspect(href)
        resolved[surface][state] += 1
        location_evidence.append({"surface": surface, "record": record, "address": route_label(href),
                                  "state": state, "chain": chain, "page": audit.landing_evidence.get(href)})
        for mid in mids:
            evidence[mid].append({"surface": surface, "record": record, "state": state,
                                  "via_redirect": bool(chain and chain[0] not in {"anytour/" + mid}), "chain": chain})
    RESULT["direct"] = {
        "active_campaigns": len(active), "inspected": literal["inspected"], "literal_matches": literal["literal_matches"],
        "route_states": resolved, "matches": evidence,
        "locations": location_evidence,
        "feeds": {feed_id: read_feed(item, audit) for feed_id, item in feeds.items()},
        "serving_cache_read": False,
    }
    try:
        known_tg = list(pages(client, "feeds", "Feeds", {"SelectionCriteria": {"Ids": [4086314]},
            "FieldNames": ["Id", "SourceType", "Status", "NumberOfItems", "UpdatedAt"], "UrlFeedFieldNames": ["Url"]}))
        RESULT["direct"]["separate_telegram_feed"] = {
            "id": 4086314, "listed_by_eligible_ads_and_groups": 4086314 in feeds,
            "metadata": read_feed(known_tg[0], audit) if known_tg else None,
        }
    except Stop as error:
        RESULT["direct"]["separate_telegram_feed"] = {"read_error": error.info}


def read_feed(item, audit):
    url = (item.get("UrlFeed") or {}).get("Url")
    row = {"type": item.get("SourceType"), "status": item.get("Status"), "publisher": PUBLIC_SOURCES.get(url),
           "items": item.get("NumberOfItems"), "updated_at": item.get("UpdatedAt")}
    if not url or row["publisher"]:
        return row
    row["origin"] = route_label(url)
    row["source_read"] = "unverified_origin"
    seen = set()
    try:
        for _ in range(6):
            final = PUBLIC_SOURCES.get(url)
            if final:
                row.update(publisher=final, source_read="redirect_to_known_publisher")
                return row
            parsed = address(url)
            if parsed.scheme != "https" or parsed.hostname not in OWNED_PAGES or not FEED_READ_PATH.fullmatch(parsed.path) or parsed.query:
                return row
            if url in seen:
                row["source_read"] = "redirect_loop"
                return row
            seen.add(url)
            status, headers, body = public_get(url, XML_LIMIT, 6)
            if status in HTTP_REDIRECT and headers.get("Location"):
                url = urljoin(url, headers["Location"])
                continue
            row["source_read"] = "public_http_" + str(status)
            if status == 200:
                row["content_type"] = headers.get("Content-Type", "").split(";", 1)[0]
                try:
                    count, literal = scan(body, audit.prices)
                except (ValueError, ET.ParseError):
                    return row
                offer_urls = [offer.findtext("url", "") for offer in ET.fromstring(body).findall("shop/offers/offer")]
                mids = set()
                for landing in set(offer_urls):
                    if len(offer_urls) > 50:
                        row["route_coverage"] = "unclassified_large_additional_feed"
                        break
                    _, matches, _ = audit.inspect(landing)
                    mids.update(matches)
                row.update(offers=count, literal=literal, resolved_posts=sorted(mids), source_read="public_xml",
                           sha256=hashlib.sha256(body).hexdigest())
            return row
    except (OSError, ValueError):
        row["source_read"] = "public_read_failed"
    return row


def run_redirect_read():
    RESULT.update({"publisher": {}, "posts": len(TARGETS), "price_urls": len(price_index(TARGETS)),
                   "redirects": "owned_public_routes_without_paid_clicks"})
    audit = AuditRoutes(TARGETS)
    try:
        publisher_check(audit)
    except (ValueError, OSError, KeyError, TypeError):
        RESULT["publisher_warning"] = "public_projection_unverified"
    try:
        token, _, _ = load_local_config()
        get = api(token, min(REPORT_TIME, time.monotonic() + TOTAL_SECONDS))

        class ExistingDirectRead:
            def _call(self, service, method, params, *, v501):
                if method != "get" or not v501:
                    raise ValueError("read_only_required")
                rows, more = get(service, params)
                return {"result": {SERVICES[service]: rows, "LimitedBy": more}}, {}

        account_check(ExistingDirectRead(), audit)
        RESULT["status"] = "COLLECTED"
    except Stop as err:
        RESULT["status"] = "PARTIAL"
        RESULT["errors"].append(err.info)
    except ValueError as err:
        RESULT["status"] = "PARTIAL"
        RESULT["errors"].append({"code": "account_inventory_changed" if str(err) == "account_inventory_changed" else "failed_account_parse"})
    except Exception:
        RESULT["status"] = "PARTIAL"
        RESULT["errors"].append({"code": "account_read_failed"})
    RESULT["finished_at_utc"] = datetime.now(timezone.utc).isoformat()
    print(json.dumps(RESULT, ensure_ascii=False, allow_nan=False))

"""Check the exact feed bindings and resolve the legacy sitelink scope."""

VERIFIED_FEED_IDS = [2920337, 3403978, 3480624, 3978204, 4086314]
SITELINK_SETS = [1474890189, 1489041683, 1489041878, 1498315158, 1508991556, 1509265487, 1509265523, 1509266926]
KNOWN_AD_MACRO = re.compile(r"\{(?:yclid|logid|region_id|campaign_id|ad_id|device_type|source|source_type)\}")


def campaign_bindings(value):
    if value is None:
        return None
    if isinstance(value, dict):
        value = value.get("Items")
    if not isinstance(value, list) or any(type(item) is not int or item <= 0 for item in value):
        raise ValueError("unexpected_campaign_ids")
    return set(value)


def launch_details(href):
    params = []
    parsed = address(href)
    for key, val in parse_qsl(parsed.query, max_num_fields=30):
        if key not in {"start", "startapp"}:
            continue
        labels = sorted(set(KNOWN_AD_MACRO.findall(val)))
        residual = KNOWN_AD_MACRO.sub("", val)
        known_prefix = residual in {"", "ya", "ya_", "_", "yclid=", "_region__campaign_", "ya_region__campaign_"}
        offer = re.search(r"(?:^|_)(tg_[1-9][0-9]{0,11})(?:_|$)", val)
        entry = {"parameter": key, "macros": labels, "class": "tracking_template" if labels and known_prefix else "opaque_or_other", "offer": offer[1] if offer else None}
        params.append(entry)
    return params


def collections(url, audit):
    body = exact_public_get(url, XML_LIMIT)
    if b"<!ENTITY" in body.upper() or b"\x00" in body:
        raise ValueError("unsupported_catalog")
    root = ET.fromstring(body)
    offers = root.findall("shop/offers/offer")
    items = root.findall("shop/collections/collection")
    if root.tag != "yml_catalog" or offers or not items:
        raise ValueError("unexpected_collection_catalog")
    urls = [item.findtext("url") for item in items]
    if not all(urls):
        raise ValueError("missing_collection_url")
    states, hits = Counter(), set()
    for href in urls:
        parsed = address(href)
        if parsed.hostname == "max.ru" and parsed.path == "/id9704048781_2_bot" and all(x["class"] == "tracking_template" for x in launch_details(href)):
            states["general_max_launch"] += 1
            continue
        state, matches, _ = audit.inspect(href)
        states[state] += 1
        hits.update(matches)
    return {"offers": len(offers), "collections": len(items), "unique_urls": len(set(urls)),
            "states": states, "matched_posts": sorted(hits), "sha256": hashlib.sha256(body).hexdigest()}


def follow_up():
    RESULT.update({"posts": len(TARGETS), "price_urls": len(price_index(TARGETS)), "scope": "feed_campaign_bindings_collection_urls_and_legacy_sitelinks"})
    audit = AuditRoutes(TARGETS)
    try:
        token, _, _ = load_local_config()
        get = api(token, REPORT_TIME)
        active, more = get("campaigns", {"SelectionCriteria": {"States": ["ON"]}, "FieldNames": ["Id", "State"], "Page": {"Limit": 1000}})
        if more is not None:
            raise Stop("campaign_pagination")
        active_ids = {row["Id"] for row in active if row["State"] == "ON"}
        RESULT["enabled_campaigns"] = len(active_ids)
        rows, more = get("feeds", {"SelectionCriteria": {"Ids": VERIFIED_FEED_IDS}, "FieldNames": ["Id", "SourceType", "Status", "NumberOfItems", "CampaignIds"], "UrlFeedFieldNames": ["Url"], "Page": {"Limit": 50}})
        if more is not None or {row["Id"] for row in rows} != set(VERIFIED_FEED_IDS):
            raise Stop("feed_binding_incomplete")
        RESULT["bindings"] = {}
        for row in rows:
            fid = row["Id"]
            ids = campaign_bindings(row.get("CampaignIds"))
            url = (row.get("UrlFeed") or {}).get("Url")
            summary = {"number_of_items": row.get("NumberOfItems"), "status": row.get("Status"),
                       "campaign_count": len(ids) if ids is not None else None,
                       "enabled_campaign_count": len(active_ids.intersection(ids)) if ids is not None else None,
                       "publisher": PUBLIC_SOURCES.get(url)}
            RESULT["bindings"][fid] = summary
            if fid in {2920337, 3403978, 3480624}:
                try:
                    if not url or address(url).hostname != "anytour.online" or not FEED_READ_PATH.fullmatch(address(url).path) or address(url).query:
                        raise ValueError("source_changed")
                    summary["public_collections"] = collections(url, audit)
                except (ValueError, OSError, ET.ParseError):
                    summary["public_collections"] = {"state": "unverified"}

        sets, more = get("sitelinks", {"SelectionCriteria": {"Ids": SITELINK_SETS}, "FieldNames": ["Id"], "SitelinkFieldNames": ["Href"], "Page": {"Limit": 100}})
        if more is not None or {row["Id"] for row in sets} != set(SITELINK_SETS):
            raise Stop("sitelink_sets_changed")
        RESULT["remaining_sitelinks"] = []
        for row in sets:
            for href in field_values(row, {"Href"}):
                try:
                    host = address(href).hostname
                except ValueError:
                    continue
                if host not in {"t.me", "anyour.ru"}:
                    continue
                state, mids, chain = audit.inspect(href)
                RESULT["remaining_sitelinks"].append({"origin": route_label(href), "state": state, "matches": mids,
                    "chain": chain, "page": audit.landing_evidence.get(href), "launch": launch_details(href)})
        RESULT["status"] = "COLLECTED"
    except Stop as err:
        RESULT["status"] = "PARTIAL"
        RESULT["errors"].append(err.info)
    except Exception as error:
        RESULT["status"] = "PARTIAL"
        RESULT["errors"].append({"code": "followup_read_failed", "error_type": type(error).__name__})
    RESULT["finished_at_utc"] = datetime.now(timezone.utc).isoformat()
    print(json.dumps(RESULT, ensure_ascii=False, allow_nan=False))


if __name__ == '__main__':
    follow_up()
