"""Read the public XML and accepted Telegram posts for the MAX parity handoff."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from hashlib import sha256
from html.parser import HTMLParser
import json
from pathlib import Path
import re
from urllib.request import build_opener, HTTPRedirectHandler, Request
from urllib.error import URLError
from xml.etree import ElementTree as ET
from zoneinfo import ZoneInfo

ROOT = 'https://raw.githubusercontent.com/pyatkoff/max-search-bot/'
INPUT_COMMIT = 'a5616661c1521272d70d10528f8eebba7148f981'
INPUT_PATH = 'tools/direct_demand/operations/AnyTour-Step3-437-TG-218-MAX2-ready-inputs.json'
INPUT_SHA = 'f9f37d96d282e662c3d9f19f39ccc2502be5c7252236a5c418bd6d3d306dc453'
COVER_COMMIT = '6206d6ef28307495ede5393d7a07978404a907eb'
COVER_DIR = '.github/traffic-publish/step3-437-20261210/'
FEEDS = 'https://app.anytoour.ru/feed/hotel-posts-'
MAX_PREFIX = 'https://max.ru/channel_anytoour'
MAX_CHAT = '-72182945320979'
BATCH_SIZE = 10

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

def require(test, reason):
    if not test:
        raise ValueError(reason)

def read(url, limit):
    for attempt in range(2):
        try:
            request = Request(url, headers={'User-Agent':'Mozilla/5.0 AnyTour public feed verification'})
            with build_opener(NoRedirect).open(request, timeout=16) as response:
                require(response.status == 200 and response.geturl() == url, 'UNEXPECTED_RESPONSE')
                data = response.read(limit + 1)
            require(0 < len(data) <= limit, 'UNEXPECTED_RESPONSE_SIZE')
            return data
        except (URLError, TimeoutError):
            if attempt == 1:
                raise
    raise AssertionError('unreachable')

def offer_index(raw, platform):
    require(not re.search(br'<!\s*(?:doctype|entity)\b',raw,re.I), 'XML_DECLARATIONS_FORBIDDEN')
    items = ET.fromstring(raw).findall('./shop/offers/offer')
    index = {x.attrib['id']: (x.findtext('url'), x.findtext('picture')) for x in items}
    require(bool(index) and len(index) == len(items), 'DUPLICATE_OR_EMPTY_FEED')
    prefixes = {'telegram':'tg', 'max':'max', 'all':'(?:tg|max)'}
    require(all(re.fullmatch(prefixes[platform]+r'_[1-9][0-9]*',k) for k in index), 'UNEXPECTED_OFFER_ID')
    return index

class TelegramCaption(HTMLParser):
    void = {'area','base','br','col','embed','hr','img','input','link','meta','param','source','track','wbr'}

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.posts = []
        self.stack = []
        self.caption_level = None
        self.captions = []
        self.buffer = []

    def handle_starttag(self, tag, attrib):
        attrs = dict(attrib)
        if 'data-post' in attrs:
            self.posts.append(attrs['data-post'])
        if tag in self.void:
            if tag == 'br' and self.caption_level is not None:
                self.buffer.append('\n')
            return
        self.stack.append(tag)
        if 'tgme_widget_message_text' in (attrs.get('class') or '').split():
            require(self.caption_level is None, 'NESTED_TELEGRAM_CAPTION')
            self.caption_level = len(self.stack)
            self.buffer = []

    def handle_startendtag(self, tag, attrib):
        self.handle_starttag(tag, attrib)
        if tag not in self.void:
            self.handle_endtag(tag)

    def handle_endtag(self, tag):
        if tag not in self.stack:
            return
        depth = len(self.stack) - self.stack[::-1].index(tag)
        if self.caption_level is not None and depth <= self.caption_level:
            self.captions.append(''.join(self.buffer).strip())
            self.caption_level = None
        del self.stack[depth-1:]

    def handle_data(self, data):
        if self.caption_level is not None:
            self.buffer.append(data)

def captured_caption(row):
    post = row['telegram_url']
    tv, mid = row['tvid'], row['telegram_mid']
    try:
        page = TelegramCaption()
        page.feed(read(post+'?embed=1&mode=tme',1_000_000).decode())
        require(page.posts == [f'anytour/{mid}'], 'PUBLIC_TG_MID_CHANGED')
        require(len(page.captions) == 1 and 5 <= len(page.captions[0]) <= 4096, 'PUBLIC_TG_CAPTION_UNCONFIRMED')
        return row | {'source_caption':page.captions[0],
                      'source_caption_sha256':sha256(page.captions[0].encode()).hexdigest(),
                      'state':'source_material_verified'}
    except (ValueError, URLError, TimeoutError) as error:
        return row | {'state':'caption_read_hold','evidence':str(error)[:160],
                      'tvid':tv,'telegram_mid':mid}

def main():
    raw = read(ROOT+INPUT_COMMIT+'/'+INPUT_PATH,550_000)
    require(sha256(raw).hexdigest()==INPUT_SHA, 'APPROVED_INPUT_SHA_CHANGED')
    source = json.loads(raw)['telegram_new_offer_inputs']
    cover_raw = read(ROOT+COVER_COMMIT+'/'+COVER_DIR+'receipt.json',200_000)
    covers = json.loads(cover_raw)
    require(covers.get('approved_sha256')==INPUT_SHA and len(covers.get('covers',[]))==227,
            'COVER_RECEIPT_SCOPE_CHANGED')
    by_id = {r['tvid']:r for r in covers['covers']}
    require(len(source)==len({r['tvid'] for r in source})==len({r['mid'] for r in source})==len(by_id)==227,
            'SOURCE_IDENTITY_CHANGED')

    feed_bytes = {k:read(FEEDS+k+'.xml',4_000_000) for k in ('telegram','max','all')}
    feeds = {k:offer_index(v,k) for k,v in feed_bytes.items()}
    telegram, max_feed, union = (feeds[k] for k in ('telegram','max','all'))
    require(not (telegram.keys() & max_feed.keys()) and telegram | max_feed == union, 'FEED_UNION_CHANGED')

    candidates, already, conflicts = [], [], []
    for row in source:
        tv, mid = row['tvid'], row['mid']
        cover = by_id[tv]
        tg_offer, max_offer = f'tg_{tv}', f'max_{tv}'
        tg_url, path = f'https://t.me/anytour/{mid}', COVER_DIR+f'tg_{tv}.png'
        require(row['offer_id']==tg_offer and row['post_url']==tg_url and cover['offer_id']==tg_offer
                and cover['mid']==mid and cover['path']==path
                and re.fullmatch('[a-f0-9]{64}',cover['sha256']), 'SOURCE_COVER_PAIR_CHANGED')
        proof = {'tvid':tv,'offer_id':max_offer,'catalog_anytour_id':row['catalog_anytour_id'],
                 'telegram_mid':mid,'telegram_url':tg_url,'cover_url':ROOT+COVER_COMMIT+'/'+path,
                 'cover_sha256':cover['sha256'],'hotel_name':cover['name']}
        if max_offer in max_feed:
            already.append(proof)
        elif telegram.get(tg_offer)!=(tg_url,proof['cover_url']):
            conflicts.append(proof | {'state':'live_tg_offer_or_cover_changed'})
        else:
            candidates.append(proof)
    with ThreadPoolExecutor(max_workers=8) as pool:
        readback = list(pool.map(captured_caption,candidates))
    ready = [r for r in readback if r['state']=='source_material_verified']
    holds = conflicts + [r for r in readback if r['state']!='source_material_verified']
    batches = [ready[i:i+BATCH_SIZE] for i in range(0,len(ready),BATCH_SIZE)]
    report = {
        'state':'read_only_materials', 'observed_at':datetime.now(ZoneInfo('Europe/Moscow')).isoformat(),
        'approved_sha256':INPUT_SHA, 'cover_receipt_sha256':sha256(cover_raw).hexdigest(),
        'max_destination':{'channel_url':MAX_PREFIX,'chat_id':MAX_CHAT,'bitrix_source_id':1538,'regions':[1,213],
                           'cta_label':'Рассчитать на мои даты','bot_requested':'@anyru_bot'},
        'needs_native_publisher_admission':True, 'target_native_posts_read':False, 'production_writes':0,
        'feeds':{k:{'offers':len(v),'sha256':sha256(feed_bytes[k]).hexdigest()} for k,v in feeds.items()},
        'already_in_max_xml':already,'holds':holds,'source_material_batches':batches,
    }
    out = Path('max-parity-readback.json')
    out.write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
    print(json.dumps({'feeds':{k:len(v) for k,v in feeds.items()},'already_in_max_xml':len(already),
                      'source_material_verified':len(ready),'hold':len(holds),
                      'batches':[len(x) for x in batches],'sha256':sha256(out.read_bytes()).hexdigest(),
                      'production_writes':0}))

if __name__ == '__main__':
    main()
