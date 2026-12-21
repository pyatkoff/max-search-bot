"""Read only three public XMLs. No request follows a hotel, manager or tracking link."""
import concurrent.futures as cf,urllib.request,hashlib,sys,json
from pathlib import Path as P
names=('telegram','max','all')
def need(x,m):
    if not x:raise ValueError(m)
def sha(b):return hashlib.sha256(b).hexdigest()
class Strict(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args):raise ValueError('redirect')
def read(name):
    need(name in names,'feed')
    url='https://app.anytoour.ru/feed/hotel-posts-'+name+'.xml'
    q=urllib.request.Request(url,method='GET',headers={'Cache-Control':'no-cache','Pragma':'no-cache','Accept-Encoding':'identity'})
    with urllib.request.build_opener(Strict()).open(q,timeout=22)as r:
        need(r.status==200 and r.geturl()==url and r.headers.get('Content-Encoding','identity')=='identity','response')
        b=r.read(4000001)
        need(0<len(b)<=4000000 and b'<!'not in b.replace(b'<![CDATA[',b''),'envelope')
        return b
def fetch():
    with cf.ThreadPoolExecutor(3) as t:return dict(zip(names,t.map(read,names)))
if __name__=='__main__':
    root=P(__file__).parent
    gate=json.loads((root/'manifest.json').read_bytes())
    mode=sys.argv[1]
    need(mode in ('before','inspect','apply'),'mode')
    expected=gate['before']
    if mode!='before':
        r=json.loads((root/'native.json').read_bytes())
        p=r['plan']
        need(r['ok']is True and r['mode']==mode and r['xml_files_written']==(2 if mode=='apply'else 0)
             and r['telegram_writes']==r['supplier_searches']==r['posts_sent']==0,'scope')
        need(p['preimage_sha256']==expected and p['operation']==gate['operation']and p['scope']==gate['scope']
            and p['after_counts']==dict(telegram=1589,max=1330,all=2919)and p['stage']=='expire_max_price'
            and p['target_count']+len(p['held'])==gate['candidates']and p['files_sha256']['telegram']==expected['telegram'],'receipt')
        if mode=='apply':expected=p['files_sha256']
    b=fetch()
    for name,count in zip(names,(1589,1330,2919)):
        need(sha(b[name])==expected[name]and b[name].count(b'<offer id="')==count,'wrong xml '+name)
    print('XML_PUBLIC_OK',mode,len(b),b['max'].count(b'<price>'),expected['max'])
