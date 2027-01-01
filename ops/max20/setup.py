import os,json,hashlib,subprocess,tempfile
from pathlib import Path
home=Path.home()
dest=home/'.local/share/max20-report-v1'
web=Path.cwd()/'max20-read-v1.php'
read=dest/'reader.py'
assert os.geteuid()!=0 and dest.resolve()==dest and dest.stat().st_uid==os.getuid() and dest.stat().st_mode&0o077==0
before=['73f1e274f9f16389013b73a8249cbd95f0268a5a89da5079d48592a552e0ba33', '70f0309394f6f3eb604c85143c6de5a5a7150527486489f6775775e582f17c9f']
def transform(src,gate):
 src=src.replace('datetime.date(2026,12,30)<=','').replace(' op,date=sys.argv[1:]',""" op,date=sys.argv[1:]
 historical=op in ('history','coverage','paidsearch')
 if historical:
  date,end,ids,page=date.split(':')
  finish=datetime.date.fromisoformat(end)
  assert str(finish)==end and finish<=datetime.date.today()+datetime.timedelta(days=1)
  assert re.fullmatch(r'[0-9]{1,12}(?:,[0-9]{1,12}){0,7}|all',ids)
  assert page.isdigit() and 0<=int(page)<=5000000
  dims[op]=['Date','AdNetworkType','CampaignName'] if op=='coverage' else ['Query']
""").replace(' result=api.poll',""" if historical:
  assert 0<=(finish-day).days<=365
  params['SelectionCriteria']['DateTo']=end
  params['Page']={'Limit':25000,'Offset':int(page)}
  params['ReportName']='Historical '+op+' '+date+' '+end+' '+hashlib.sha256((ids+':'+page).encode()).hexdigest()[:12]
  params['Goals']=['337795097','585545355']
  filters=[]
  if ids!='all':filters.append(dict(Field='CampaignId',Operator='IN',Values=ids.split(',')))
  if op!='coverage':
   params['ReportType']='SEARCH_QUERY_PERFORMANCE_REPORT'
   if op=='paidsearch':filters.append(dict(Field='Clicks',Operator='GREATER_THAN',Values=['0']))
  if filters:params['SelectionCriteria']['Filter']=filters
 result=api.poll""")
 gate=gate.replace("'network', 'categories'","'network', 'categories','history','coverage','paidsearch'").replace("!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D',$a[1])",r"""!preg_match(in_array($a[0],['history','coverage','paidsearch'],true)?'/^\d{4}-\d{2}-\d{2}:\d{4}-\d{2}-\d{2}:(?:all|\d{1,12}(?:,\d{1,12}){0,7}):\d{1,7}$/D':'/^\d{4}-\d{2}-\d{2}$/D',$a[1])""").replace('0,320','0,400').replace('{1,150}','{1,220}')
 assert gate.count('paidsearch')==2 and src.count('historical')==3
 return src.encode(),gate.encode()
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
