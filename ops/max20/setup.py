import os,json,hashlib,subprocess,tempfile
from pathlib import Path
home=Path.home()
dest=home/'.local/share/max20-report-v1'
web=Path.cwd()/'max20-read-v1.php'
read=dest/'reader.py'
assert os.geteuid()!=0 and dest.resolve()==dest and dest.stat().st_uid==os.getuid() and dest.stat().st_mode&0o077==0
before=['7f28a4badeaca3bf9d377a13157b2ef58bcbeac786b2cfda12f9dce4ba9c9233','b4634f09a7d649e477762a3d52340ffe0d0e283441f88a7de954d1ae561b2925']
def transform(src,gate):
 dims={'queries':['AdGroupId','Query','CriterionType','TargetingCategory'],'sites':['AdNetworkType','Placement'],'devices':['AdNetworkType','Device','MobilePlatform'],'geo':['LocationOfPresenceId','TargetingLocationId'],'ads':['AdGroupId','AdId','AdNetworkType'],'terms':['CriterionType','CriterionId','Criterion','AdNetworkType'],'audience':['Age','Gender','AdNetworkType'],'search':['Query'],'network':['AdNetworkType'],'categories':['TargetingCategory','CriterionType','AdNetworkType']}
 src=src.replace('def run():','dims='+repr(dims)+'\ndef run():').replace("op in ('goals','inventory')","op in ('goals','inventory') or op in dims")
 gate=gate.replace("['inventory','goals']",repr(['inventory','goals',*dims])).replace('2000000','24000000')
 src=src.replace(' result=api.poll',""" if op in dims:
  params['ReportType']='SEARCH_QUERY_PERFORMANCE_REPORT' if op in ('queries','search') else 'CUSTOM_REPORT'
  params['FieldNames'][1:1]=dims[op]
  params['ReportName']='Daily breakdown '+op+' '+date
  if op in ('queries','search','sites','terms','geo'):
   params['SelectionCriteria']['Filter']=[dict(Field='Clicks',Operator='GREATER_THAN',Values=['0'])]
 result=api.poll""")
 src=src.replace(' if not table.fieldnames',r""" if op in dims:
  fields=table.fieldnames or []
  metrics=['Conversions_'+g+'_AUTO' for g in params['Goals']]
  expected=params['FieldNames'][:-1]+metrics
  if len(fields)!=len(expected) or set(fields)!=set(expected):return {'error':'columns'}
  items=[]
  for row in table:
   if None in row or not all(isinstance(v,str) and len(v)<=2048 and not re.search(r'[\x00-\x1f]',v) for v in row.values()):return {'error':'format'}
   if not all(re.fullmatch(r'[0-9.,-]{1,30}',row[k]) for k in ['CampaignId','Clicks','Impressions','Cost']+metrics):return {'error':'number'}
   items.append([row[k] for k in expected])
   if len(items)>60000:return {'error':'limit'}
  return {'day':date,'fields':expected,'rows':items}
 if not table.fieldnames""").replace('run(),allow_nan','run(),ensure_ascii=False,allow_nan')
 return [src.encode(),gate.encode()]
def publish(p,b,old):
 assert p.read_bytes()==old and not p.is_symlink()
 with tempfile.NamedTemporaryFile(dir=p.parent,delete=False) as t:t.write(b)
 try:os.replace(t.name,p)
 finally:Path(t.name).unlink(missing_ok=True)
def main():
 paths=[read,web]
 old=[p.read_bytes() for p in paths]
 assert [hashlib.sha256(b).hexdigest() for b in old]==before
 new=transform(*(b.decode() for b in old))
 compile(new[0],'reader.py','exec')
 assert subprocess.run(['php','-l'],input=new[1],capture_output=True).returncode==0
 publish(read,new[0],old[0])
 try:publish(web,new[1],old[1])
 except Exception:
  publish(read,old[0],new[0]);raise
 print(json.dumps(['installed']))
if __name__=='__main__':main()
