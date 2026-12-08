import datetime, hashlib, http.client, json
from pathlib import Path
from xml.etree import ElementTree

host = 'app.anytoour.ru'
def fetch(path, limit, content):
    c = http.client.HTTPSConnection(host, timeout=10)
    try:
        c.request('GET', path, headers={'Cache-Control':'no-cache, max-age=0','Pragma':'no-cache','Accept':content})
        response = c.getresponse()
        data = response.read(limit+1)
        if response.status != 200 or len(data)>limit:
            raise SystemExit('unexpected public resolver response')
        return data
    finally:
        c.close()

feed = fetch('/feed/hotel-posts-telegram.xml',16_000_000,'application/xml')
offers = ElementTree.fromstring(feed).findall('.//offer')
original = [row.findtext('url') for row in offers if row.get('id')=='tg_2457']
live = json.loads(fetch('/hotel-posts-telegram-main19.php?offer=tg_2457',4096,'application/json'))
expected = 'https://t.me/anytour/1265'
result = {'asof':datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'app':'7e8725f2cdadebcf90570cdda687563e6027df49','source_offer_count':len(offers),'source_offer_urls':original,
          'source_sha256':hashlib.sha256(feed).hexdigest(),
          'offer_id':live.get('offer_id'),'post_url':live.get('post_url'),
          'route_verified':live.get('offer_id')=='tg_2457' and live.get('post_url')==expected
                           and len(offers)==1055 and original==['https://t.me/any_toour/719']}
out = json.dumps(result, ensure_ascii=False)
print(out)
Path('tg-2457-live-route.json').write_text(out+'\n')
if not result['route_verified']:
    raise SystemExit('live_telegram_route_mismatch')
