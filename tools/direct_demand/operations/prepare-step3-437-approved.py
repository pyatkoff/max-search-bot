"""Build the approved Step 3 candidate and freeze the original Telegram covers."""
from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
from html.parser import HTMLParser
from io import BytesIO
from pathlib import Path
from urllib.parse import urlencode, urlsplit
from xml.etree import ElementTree as ET
import json
import re
import sys

from PIL import Image, ImageOps
import requests

ROOT = Path(__file__).parent
INPUT = ROOT / 'AnyTour-Step3-437-TG-218-MAX2-ready-inputs.json'
EXPECTED = 'f9f37d96d282e662c3d9f19f39ccc2502be5c7252236a5c418bd6d3d306dc453'
PUBLIC = 'https://app.anytoour.ru/feed/hotel-posts-'
CATALOG = 'https://anytoour.ru/_preview/search3-local-candidate/data/hotel-details-read-v1.php'
COVER_DIR = Path('.github/traffic-publish/step3-437-20261210')
COVER_ORIGIN = 'https://raw.githubusercontent.com/pyatkoff/max-search-bot/'

def need(ok, reason):
    if not ok:
        raise ValueError(reason)

def read(url, limit, tries=3):
    for attempt in range(tries):
        try:
            with requests.get(url, timeout=(10, 25), stream=True, allow_redirects=False,
                              headers={'User-Agent':'Mozilla/5.0 AnyTour approved feed cover preparation'}) as r:
                need(r.status_code == 200, f'HTTP_{r.status_code}')
                data = bytearray()
                for part in r.iter_content(65536):
                    data.extend(part)
                    need(len(data) <= limit, 'HTTP_OVER_LIMIT')
                need(bool(data), 'HTTP_EMPTY')
                return bytes(data)
        except (requests.RequestException, ValueError):
            if attempt == tries - 1:
                raise
    raise AssertionError

def approved():
    raw = INPUT.read_bytes()
    need(sha256(raw).hexdigest()==EXPECTED,'APPROVED_SHA_CHANGED')
    x = json.loads(raw)
    known = x['telegram_existing_offers']
    pending = x['telegram_new_offer_inputs']
    max2 = x['max2']
    hold = x['telegram_catalog_hold']
    need(tuple(map(len,(known,pending,max2,hold)))==(210,227,218,63),'APPROVED_COUNTS_CHANGED')
    need(len({r['tvid'] for r in known+pending+hold})==500,'DUPLICATE_TVID')
    need(len({r['mid'] for r in known+pending+hold})==500,'DUPLICATE_MID')
    for r in known+pending:
        need(r['offer_id']==f"tg_{r['tvid']}" and (r.get('target_url') or r['post_url'])==
             f"https://t.me/anytour/{r['mid']}",'APPROVED_TG_DESTINATION_CHANGED')
    need(len({r['offer_id'] for r in max2})==218 and all(r['registered_target']['source_id']==1538 for r in max2),'MAX_TARGET_CONTRACT_CHANGED')
    return x

class Photo(HTMLParser):
    def __init__(self, mid):
        super().__init__(convert_charrefs=True)
        self.mid = str(mid)
        self.posts = []
        self.urls = []
    def handle_starttag(self, tag, attrib):
        a = dict(attrib)
        if 'data-post' in a:
            self.posts.append(a['data-post'])
        if 'tgme_widget_message_photo_wrap' in (a.get('class') or '').split():
            m = re.search(r'background-image\s*:\s*url\(\s*([\'"])(https://[^\'"]+)\1\s*\)', a.get('style') or '')
            if m:
                self.urls.append(m[2])
    def source(self):
        need(self.posts==['anytour/'+self.mid] and len(self.urls)==1,'PUBLIC_PHOTO_IDENTITY_UNCONFIRMED')
        u = urlsplit(self.urls[0])
        h = u.hostname or ''
        need(u.scheme=='https' and u.username is None and u.port is None and
             any(h.endswith('.'+s) for s in ('telesco.pe','telegram-cdn.org','cdn-telegram.org','telegram.org')),
             'PUBLIC_PHOTO_HOST_UNEXPECTED')
        return self.urls[0]

def cover(row):
    mid, tv = row['mid'], row['tvid']
    try:
        page = Photo(mid)
        page.feed(read(f'https://t.me/anytour/{mid}?embed=1&mode=tme',1_000_000).decode())
        source = page.source()
        raw = read(source, 8_000_000)
        with Image.open(BytesIO(raw)) as im:
            need(im.format in ('JPEG','PNG','WEBP') and 200<=im.width<=5000 and 150<=im.height<=5000,'PHOTO_DIMENSIONS_OUT_OF_RANGE')
            img = ImageOps.exif_transpose(im).convert('RGB')
            img.thumbnail((1200,1200), Image.Resampling.LANCZOS)
            path=COVER_DIR / f'tg_{tv}.png'
            need(not path.exists(),'COVER_ALREADY_EXISTS')
            img.save(path, format='PNG', optimize=True)
        b=path.read_bytes()
        need(len(b)<=3_000_000,'PNG_SIZE_OVER_LIMIT')
        return {'offer_id':row['offer_id'],'tvid':tv,'mid':mid,'path':str(path),'sha256':sha256(b).hexdigest(),
                'source_photo_sha256':sha256(raw).hexdigest()}
    except Exception as e:
        raise RuntimeError(f'tg_{tv}/MID_{mid}:{type(e).__name__}:{str(e)[:100]}') from e

def labels(batch):
    qs=urlencode([('catalog','anytour')]+[('legacyHotelIds[]',r['tvid']) for r in batch])
    j=json.loads(read(CATALOG+'?'+qs,4_000_000))
    need(j.get('ok') is True and j.get('source')=='anytour-canonical-catalog' and j.get('catalog')=='anytour',
         'CATALOG_IDENTITY_CHANGED')
    profiles={int(r['id']):r for r in j['items']}
    links={}
    for x in j['links']:
        links.setdefault(int(x['legacyHotelId']),set()).add(int(x['anytourHotelId']))
    out={}
    for r in batch:
        tv, i=r['tvid'],r['catalog_anytour_id']
        need(links.get(tv)=={i} and i in profiles,f'CATALOG_BINDING_CHANGED_{tv}')
        item=profiles[i]
        country=item.get('countryName') or item.get('country') or item.get('regionName') or ''
        if isinstance(country,dict):
            country=country.get('name','')
        name=' '.join(item.get('name','').split())[:46].strip()
        need(name and not any(ord(c)<32 for c in name),'CATALOG_NAME_EMPTY')
        out[tv]={'name':name,'destination':' '.join(str(country).split())[:25].strip()}
    return out

def index(raw):
    need(not re.search(br'<!DOCTYPE|<!ENTITY',raw,re.I),'INVALID_XML')
    items=ET.fromstring(raw).findall('./shop/offers/offer')
    out={o.attrib['id']:o for o in items}
    need(len(out)==len(items) and all(re.fullmatch(r'(?:tg|max)_[1-9][0-9]*',k) for k in out),'DUPLICATE_XML_OFFER')
    return out

def main():
    x=approved()
    pending=x['telegram_new_offer_inputs']
    feeds={k:read(PUBLIC+k+'.xml',4_000_000) for k in ('telegram','max','all')}
    for k,data in feeds.items():
        need(sha256(data).hexdigest()==x['current_feeds'][k]['sha256'],f'LIVE_PREIMAGE_CHANGED_{k}')
    sets={k:index(v) for k,v in feeds.items()}
    t,m,a=map(sets.get,('telegram','max','all'))
    need((len(t),len(m),len(a))==(1055,1055,2110) and not (t.keys()&m.keys()) and t.keys()|m.keys()==a.keys(),
         'LIVE_FEED_UNION_CHANGED')
    need(all(r['offer_id'] in t for r in x['telegram_existing_offers']) and
         all(r['offer_id'] not in a for r in pending) and all(r['offer_id'] in m for r in x['max2']),
         'LIVE_OFFER_SET_CHANGED')
    supply={k:v for start in range(0,len(pending),20) for k,v in labels(pending[start:start+20]).items()}
    COVER_DIR.mkdir(parents=True,exist_ok=False)
    results=[]
    errors=[]
    with ThreadPoolExecutor(max_workers=8) as pool:
        future=[pool.submit(cover,r) for r in pending]
        for f in future:
            try:results.append(f.result())
            except RuntimeError as err: errors.append(str(err))
    for err in errors: print(err)
    need(len(results)==227 and not errors,'ONE_OR_MORE_COVERS_UNCONFIRMED')
    for r in results:
        r.update(supply[r['tvid']])
    manifest={'approved_sha256':EXPECTED,'mode':'no_price','covers':results,
              'preimage':x['current_feeds'],'expected':{'telegram':1282,'max':1055,'all':2337}}
    (COVER_DIR/'receipt.json').write_text(json.dumps(manifest,ensure_ascii=False,indent=2)+'\n')
    print(json.dumps({'prepared':len(results),'catalog_labels':len(supply),'production_writes':0}))
if __name__=='__main__':
    main()
