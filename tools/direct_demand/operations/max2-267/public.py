"""Public GETs only, no clicks, redirects or use of campaign parameters."""
import base64, json, re, hashlib, urllib.request, xml.etree.ElementTree as ET
from pathlib import Path
P=Path(__file__).resolve().parent
HOLD=['max_'+str(n) for n in (228,516,877,1554,1654,2077,3726,3737)]
def check(ok):
    if not ok: raise RuntimeError('readback_mismatch')
def sha(b):return hashlib.sha256(b).hexdigest()
class Strict(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args):raise ValueError('redirect')
def read(k):
    u='https://app.anytoour.ru/feed/hotel-posts-'+k+'.xml'
    with urllib.request.build_opener(Strict()).open(urllib.request.Request(u,headers={'Cache-Control':'no-cache'}),timeout=15) as r:
        check(r.status==200 and r.geturl()==u)
        return r.read(4000001)
def verify(receipt,scope,grab):
    p=receipt['plan']
    check(receipt['ok'] is True and p['scope']==sha(scope) and receipt['telegram_writes']==receipt['posts_sent']==receipt['supplier_searches']==0)
    check(p['stage']=='posts267_hold8' and p['hold_ids']==HOLD and p['target_count']==267)
    check(receipt['state'] in ('verified','ready') and type(p['rollback'])==bool)
    changed=receipt['state']=='verified'
    check(receipt['xml_files_written']==(2 if changed else 0))
    check(receipt['mode']==(('rollback' if changed else 'inspect_rollback') if p['rollback'] else ('apply' if changed else 'inspect')))
    plan=p['files_sha256' if changed else 'preimage_sha256']
    check(p['files_sha256']['telegram']==p['preimage_sha256']['telegram'])
    deployed=changed!=p['rollback']
    expected=lambda final:dict(telegram=1589,max=1322 if final else 1330,all=2911 if final else 2919)
    check(p['after_counts']==expected(not p['rollback']))
    data={}
    for k,n in expected(deployed).items():
        raw=grab(k)
        check(1000<len(raw)<4000000 and sha(raw)==plan[k] and not re.search(b'<!DOCTYPE|<!ENTITY',raw,re.I))
        doc=ET.fromstring(raw)
        offers=doc.findall('./shop/offers/offer')
        data[k]={x.attrib['id']:x.findtext('url') for x in offers}
        check(doc.tag=='yml_catalog' and len(data[k])==len(offers)==n and all(len(x.findall('url'))==1 for x in offers))
    check(data['telegram']|data['max']==data['all'])
    d=json.loads(scope);rows=d['rows']
    check(d['schema']==2 and set(HOLD)==set(d['hold_before'])=={k for k,v in rows.items() if not v[1]} and len(rows)==275)
    legacy={k:v for k,v in data['max'].items() if k not in rows}
    check(len(legacy)==1055 and sha(json.dumps(legacy,separators=(',',':'),sort_keys=True).encode()+b'\n')==d['baseline_sha256'])
    for o,(old,u,pid,pic) in rows.items():
        dest=old
        if deployed:
            if not u:
                check(o not in data['max'] and o not in data['all'] and 'tg_'+o[4:] in data['telegram'])
                continue
            alias='h1_'+sha(('anytour|'+o+'|'+u).encode())[:32]
            ctx=json.dumps({'post_id':alias,'offer_id':o},separators=(',',':')).encode()
            dest='https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_'+base64.urlsafe_b64encode(ctx).decode().rstrip('=')
        check(dest==data['max'][o] and dest==data['all'][o])
    launched=sum('_ctx1_' in u for u in data['max'].values())
    check(launched==(1322 if deployed else 1055))
    print('MAX2_XML_VERIFIED',json.dumps({'miniapp':launched,'direct':len(data['max'])-launched,'held':8 if deployed else 0,'max':len(data['max']),'all':len(data['all']),'tg':1589,'writes':receipt['xml_files_written']}))
if __name__=='__main__':verify(json.loads((P/'native.json').read_bytes()),(P/'manifest.json').read_bytes(),read)
