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
 import inspect
 for line in inspect.getsource(Direct.request).splitlines():
  if any(k in line for k in ('self.can_edit','method','write','READ_ONLY','INVALID_','bidmodifiers')) and not any(k in line.lower() for k in ('token','authorization','secret')):
   out.append('guard:'+re.sub('[^a-zA-Z0-9._:,-]','',line)[:115])
 def scan(rows):
  tabs={};ios={}
  for x in rows:
   cid=x['CampaignId']
   assert cid in ids and x['Level']=='CAMPAIGN'
   if x['Type']=='TABLET_ADJUSTMENT':
    assert x['TabletAdjustment']['BidModifier']==0 and not x['TabletAdjustment'].get('OperatingSystemType') and cid not in tabs
    tabs[cid]=x['Id']
   else:
    assert x['Type']=='MOBILE_ADJUSTMENT' and x['MobileAdjustment']['OperatingSystemType']=='IOS' and x['MobileAdjustment']['BidModifier']==0 and cid not in ios
    ios[cid]=x['Id']
  assert sorted(tabs)==ids
  return tabs,ios
 tabs,old=scan(read())
 out.append('existing:'+str(len(old)))
 todo=[c for c in ids if c not in old]
 if todo:
  api.verify(login,True)
  params={'BidModifiers':[{'CampaignId':c,'MobileAdjustment':{'OperatingSystemType':'IOS','BidModifier':0}} for c in todo]}
  out.append('add-attempt:'+str(len(todo)))
  try:
   response=api.request('v501/bidmodifiers',{'method':'add','params':params},login,write=True)
   if isinstance(response,tuple):response=response[1]
   if isinstance(response,dict):
    resp=response.get('result',response)
    out.append('results:'+str(len(resp.get('AddResults',[]))))
    for item in resp.get('AddResults',[])[:1]:
     for err in item.get('Errors',[]):out.append('error:'+str(int(err['Code'])))
  except Exception as e:out.append('request:'+type(e).__name__)
 newtabs,done=scan(read())
 assert tabs==newtabs
 out.append('verified-unchanged-tablets')
 out.append('verified-phones:'+str(len(done)))
 assert sorted(done)==ids
 out.append('all-41-confirmed')
try:job()
except Exception as e:
 import traceback
 out.append('failed:'+type(e).__name__+':'+','.join(str(x.lineno) for x in traceback.extract_tb(e.__traceback__)))
print(json.dumps(out))
