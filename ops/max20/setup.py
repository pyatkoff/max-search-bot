import os,sys,hashlib,json,csv,io,re,datetime
from pathlib import Path
home=Path('/var/www/anytoour/data')
root=home/'.local/share/ohmy-seo-direct'
login='porg-vfpuwjo3'
ids=[716239028, 716239231, 718170691, 718175124, 718175856, 718175897, 718175907, 718175917, 718175929, 718175935, 718216333, 718216474, 718216747, 718216814, 718216927, 718217032, 718217085, 718217162, 718217200, 718217220, 718217238, 718217282, 718217367, 718217390, 718217422, 718217438, 718217456, 718217477, 718217501, 718217531, 718217563, 718217606, 718217633, 718217662, 718217686, 718217702, 718217722, 718217743, 718217755, 718217775, 718234114]
out=[]
def job():
 assert os.getuid()==home.stat().st_uid!=0
 release=root/'release'
 manifest=(root/'installed.json').read_bytes()
 assert hashlib.sha256(manifest).hexdigest()=='358e0a296d3e8f9c596b9b8cc717a1b5a04f874f5b92819cfe169ead9d70cb03'
 for p in release.glob('*.py'):
  assert not p.is_symlink() and hashlib.sha256(p.read_bytes()).hexdigest()==json.loads(manifest)['release'][p.name]
 sys.path.insert(0,str(release))
 from direct import Direct
 api=Direct(root/'state')
 assert login in api.cfg['clients'] and api.cfg['owner'].lower().replace('.','-')=='rhat-context'
 def get(service,params):
  x=api.get(service,params,login)
  if 'error' in x:raise ValueError('api')
  x=x.get('result',x)
  assert 'LimitedBy' not in x
  return x
 def read():
  cs=get('campaigns',dict(SelectionCriteria={'Ids':ids},FieldNames=['Id','State','Type']))['Campaigns']
  assert sorted(c['Id'] for c in cs if c['Type']=='UNIFIED_CAMPAIGN' and c['State']=='ON')==ids
  rows=[]
  for j in range(0,len(ids),10):
   q=dict(SelectionCriteria=dict(CampaignIds=ids[j:j+10],Levels=['CAMPAIGN','AD_GROUP'],Types=['MOBILE_ADJUSTMENT','TABLET_ADJUSTMENT','DESKTOP_ADJUSTMENT']),FieldNames=['Id','CampaignId','AdGroupId','Level','Type'],MobileAdjustmentFieldNames=['BidModifier','OperatingSystemType'],TabletAdjustmentFieldNames=['BidModifier','OperatingSystemType'],DesktopAdjustmentFieldNames=['BidModifier'])
   rows.extend(get('bidmodifiers',q)['BidModifiers'])
  return rows
 import inspect,ast,textwrap
 for name in ['request','verify','get','dispatch']:
  f=getattr(Direct,name)
  for n,a in inspect.signature(f).parameters.items():
   if a.default in [True,False,None]:out.append(name+':'+n+':'+str(a.default))
  code=textwrap.dedent(inspect.getsource(f))
  for node in ast.walk(ast.parse(code)):
   if isinstance(node,ast.Call) and isinstance(node.func,ast.Attribute) and node.func.attr in ('request','verify'):
    out.append(name+':'+node.func.attr+':'+','.join(a.id if isinstance(a,ast.Name) else ('write' if isinstance(a,ast.Constant) and a.value==True else 'expr') for a in node.args)+':'+','.join(k.arg or 'kw' for k in node.keywords))
   if isinstance(node,ast.Return) and name in ('get','request','verify'):out.append(name+':ret:'+type(node.value).__name__+':'+str(getattr(node.value,'id','')))
  out.append(name+':flags:'+','.join(x for x in ('bidmodifiers','BidModifiers','READ_ONLY','read_only','edit','write','v501','v5','result','POST','api.direct.yandex.ru') if x in code))
try:job()
except Exception as e:
 import traceback
 out.append('failed:'+type(e).__name__+':'+','.join(str(x.lineno) for x in traceback.extract_tb(e.__traceback__)))
print(json.dumps(out))
