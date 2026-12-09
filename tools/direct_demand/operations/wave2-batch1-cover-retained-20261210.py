import importlib.util
import json
from pathlib import Path
import re
import xml.etree.ElementTree as ET
from hashlib import sha256

lib_spec = importlib.util.spec_from_file_location('hotel_source', 'tools/direct_demand/operations/wave2-batch1-media-read-20261210.py')
lib = importlib.util.module_from_spec(lib_spec)
lib_spec.loader.exec_module(lib)

out = Path('pub')
source = json.loads((out / 'media-read.json').read_bytes())
cover_input = json.loads((out / 'cover-retained.json').read_bytes())
evidence = {row['hotel_id']: row for row in source['rows']}
candidates = {row['hotel_id']: row for row in cover_input['rows']}
assert len(candidates) == 10 and 2632 in candidates and evidence[114913]['canonical_id'] == 14969
raw = lib.get_bytes(lib.TV, {'action':'hotel_details','hotelId':114913}, 4000000)
hotel = lib.extract_hotel(json.loads(raw), 114913)
assert lib.country_code(hotel) == 4 and lib.related_names(hotel['name'], 'THE NIRVANAS')
photos = lib.image_urls(hotel, 4)
observed = hotel.get('images')
image_diagnostic = {
    'provider_sha256': sha256(raw).hexdigest(),
    'image_fields': {k: (len(v) if isinstance(v, (list, dict)) else type(v).__name__)
        for k,v in hotel.items() if re.search(r'image|photo|gallery|picture',k,re.I)},
    'verybig_count_up_to_four': len(photos),
}
if isinstance(observed, list):
    image_diagnostic['static_paths'] = [v.split('?',1)[0] for v in observed if isinstance(v,str) and v.startswith(('//static.tourvisor.ru/', 'https://static.tourvisor.ru/'))][:4]
if len(photos)>=3:
    candidates[114913] = {'hotel_id':114913,'hotel':hotel['name'],'anytour_canonical_id':14969,
        'photo_urls':photos,'commercial_send_allowed':False}
source['nirvanas_image_diagnostic']=image_diagnostic

feed = ET.fromstring(lib.get_bytes(lib.FEED_ROOT+'telegram.xml', {}, 20000000))
similar = re.compile(r'magawish|royal savoy|royal mirage|club priv[eé]|voyage t[üu]rkb[üu]k[üu]',re.I)
source['related_tg_offers'] = [{"offer_id":e.attrib['id'],"name":e.findtext('name')}
    for e in feed.findall('./shop/offers/offer') if similar.search(e.findtext('name') or '')]
source['confirmed_operational_holds'] = {
    '2632':'Palace closed for renovation; operator redirects customers to other One&Only properties',
    '77684':'Minor Hotels confirmed ceased operations',
    '13835':'legacy Anantara identity; current operator Hilton LXR',
}
assert 2632 in candidates
del candidates[2632]
cover_input['rows'] = []
for ident in lib.IDS:
    if ident in candidates:
        row = candidates[ident]
        row['work_id'] = evidence[ident]['work_id']
        cover_input['rows'].append(row)
source['cover_scope'] = [row['hotel_id'] for row in cover_input['rows']]
(out/'media-read.json').write_text(json.dumps(source, ensure_ascii=False, indent=2)+'\n')
(out/'cover-input.json').write_text(json.dumps(cover_input, ensure_ascii=False, indent=2)+'\n')
print(json.dumps({'cover_scope':source['cover_scope'],'nirvanas':image_diagnostic,'related_tg_offers':source['related_tg_offers']},ensure_ascii=False))
