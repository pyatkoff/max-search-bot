"""Public static GETs only. No application, tracking, manager or ad endpoints."""
import base64,hashlib,urllib.request,re,json,concurrent.futures,xml.etree.ElementTree as ET
from pathlib import Path
KEYS=('telegram','max','all')
PREFIX='https://tour-max.ru/new/max2/assets/'
PATH=Path(__file__).parent.resolve()
def need(c,why):
    if not c:raise RuntimeError(why)
def digest(b):return hashlib.sha256(b).hexdigest()
def pack(obj):return json.dumps(obj,sort_keys=True,ensure_ascii=False,separators=(',',':')).encode()
class Strict(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args):raise ValueError('redirect')
def read(url,limit):
    req=urllib.request.Request(url,method='GET',headers={'Cache-Control':'no-cache','Pragma':'no-cache','Accept-Encoding':'identity'})
    with urllib.request.build_opener(Strict()).open(req,timeout=15) as response:
        need(response.status==200 and response.geturl()==url and response.headers.get('Content-Encoding','identity')=='identity','HTTP response')
        b=response.read(limit+1)
        need(0<len(b)<=limit,'size')
        return b
def xml(name):
    need(name in KEYS,'feed name')
    return read('https://app.anytoour.ru/feed/hotel-posts-'+name+'.xml',4000000)
def static(name,pin):
    need(re.fullmatch('assets/(?:app[.]js|bundle[.]js|hotel8-client-[0-9a-f]{12}[.]js|hotel8-[0-9a-f]{12}[.]json|hotel8/[1-9][0-9]{0,3}-[123]-[0-9a-f]{12}[.]jpg)',name),'asset target')
    need(0<pin['bytes']<800000 and re.fullmatch('[a-f0-9]{64}',pin['sha256']),'size scope')
    b=read(PREFIX+name.removeprefix('assets/'),pin['bytes'])
    need(len(b)==pin['bytes'] and digest(b)==pin['sha256'],'different web asset '+name)
    return b
def parallel(entries,limit=5):
    with concurrent.futures.ThreadPoolExecutor(max_workers=limit) as pool:
        return {k:x.result() for k,x in {k:pool.submit(f) for k,f in entries.items()}.items()}
def fetch_xml():return parallel({k:lambda k=k:xml(k) for k in KEYS})
def fetch_assets(manifest):
    pins=manifest['assets']
    need(len(pins)==28 and sum(p['bytes'] for p in pins.values())==4299898,'asset pins')
    return parallel({n:lambda n=n,p=p:static(n,p) for n,p in pins.items()})
def verify(receipt,scope,snapshot):
    p=receipt['plan']
    need(receipt['ok'] is True and p['scope']==digest(scope) and p['stage']=='catalog8_only','wrong scope')
    manifest=json.loads(scope)
    write=receipt['mode'] in ('apply','rollback')
    undo=receipt['mode'] in ('inspect_rollback','rollback')
    need(p['rollback'] is undo and receipt['mode'] in ('apply','rollback','inspect','inspect_rollback')
         and receipt['xml_files_written']==(2 if write else 0) and receipt['state']==('verified' if write else 'ready')
         and receipt['telegram_writes']==receipt['posts_sent']==receipt['supplier_searches']==0,'side effects')
    expected=p['files_sha256' if write else 'preimage_sha256']
    need(p['preimage_sha256']['telegram']==p['files_sha256']['telegram'] and expected=={k:digest(snapshot[k]) for k in KEYS},'public SHA mismatch')
    active=write!=undo
    routes=manifest['after_routes' if active else 'before_routes']
    all_nodes={}
    for name in KEYS:
        raw=snapshot[name]
        need(not re.search(rb'<!\s*(DOCTYPE|ENTITY)\b',raw,re.I),'unsafe envelope')
        root=ET.fromstring(raw);offers=root.findall('shop/offers/offer')
        data={node.attrib['id']:node for node in offers}
        need(root.tag=='yml_catalog' and len(data)==len(offers) and all(len(node.findall('url'))==1 for node in offers),'format')
        need(digest(pack([[oid,node.findtext('url')] for oid,node in data.items()]))==routes[name],'changed route or order')
        all_nodes[name]=data
    observed={k:len(v) for k,v in all_nodes.items()}
    need(observed==dict(telegram=1589,max=1330 if active else 1322,all=2919 if active else 2911),'roster')
    for tv,row in manifest['rows'].items():
        block=base64.b64decode(manifest['blocks'][tv],validate=True)
        for k in ('max','all'):
            need((tv in all_nodes[k])==active and snapshot[k].count(block)==int(active),'identity')
            if active:
                entry=all_nodes[k][tv]
                need(entry.findtext('name')=='Туры в '+row['title'] and entry.findtext('url')==row['url'] and
                    entry.findtext('picture')==row['picture'] and len(entry)==7 and entry.find('price') is None,'unexpected offer')
    return dict(observed,old_routes=1322,hotel1=8 if active else 0,xml_writes=receipt['xml_files_written'])
if __name__=='__main__':
    scope=(PATH/'manifest.json').read_bytes()
    receipt=json.loads((PATH/'native.json').read_bytes())
    summary=verify(receipt,scope,fetch_xml())
    data=fetch_assets(json.loads(scope))
    print('MAX2_EIGHT_XML_VERIFIED',json.dumps(dict(summary,web_assets=len(data),live_clicks=0)))
