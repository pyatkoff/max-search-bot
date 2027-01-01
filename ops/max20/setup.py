import os,json,ast,hashlib,subprocess
from pathlib import Path
home=Path.home()
root=home/'.local/share/ohmy-seo-direct'
assert Path.cwd()==home/'www/d.anytoour.ru' and os.geteuid()!=0
info=json.loads((root/'installed.json').read_bytes())
import tempfile
assert hashlib.sha256((root/'installed.json').read_bytes()).hexdigest()=='358e0a296d3e8f9c596b9b8cc717a1b5a04f874f5b92819cfe169ead9d70cb03'
assert 'porg-vfpuwjo3' in json.loads((root/'state/profile.json').read_text())['clients']
assert home.resolve()==home and Path.cwd().resolve()==Path.cwd()
os.umask(0o077)
dest=home/'.local/share/max20-report-v1'
web=Path.cwd()/'max20-read-v1.php'
dest.mkdir(exist_ok=True,mode=0o700)
assert dest.resolve()==dest and dest.stat().st_uid==os.getuid() and dest.stat().st_mode&0o077==0
def publish(path,data,prior):
 if path.is_symlink():raise RuntimeError('link')
 if path.exists():
  if path.read_bytes()==data:return
  assert prior and hashlib.sha256(path.read_bytes()).hexdigest()==prior
 with tempfile.NamedTemporaryFile(dir=path.parent,delete=False) as t:
  t.write(data)
 try:
  if prior:os.replace(t.name,path)
  else:os.link(t.name,path)
 finally:Path(t.name).unlink(missing_ok=True)
 assert path.read_bytes()==data
reader=b"import os,sys,hashlib,json,csv,io,re,datetime\nfrom pathlib import Path\nhome=Path('/var/www/anytoour/data')\nroot=home/'.local/share/ohmy-seo-direct'\nlogin='porg-vfpuwjo3'\ndef run():\n op,date=sys.argv[1:]\n day=datetime.date.fromisoformat(date)\n assert str(day)==date and datetime.date(2026,12,30)<=day<=datetime.date.today()+datetime.timedelta(days=1)\n assert op in ('goals','inventory')\n assert os.getuid()==home.stat().st_uid!=0\n release=root/'release'\n manifest=(root/'installed.json').read_bytes()\n assert hashlib.sha256(manifest).hexdigest()=='358e0a296d3e8f9c596b9b8cc717a1b5a04f874f5b92819cfe169ead9d70cb03'\n for p in release.glob('*.py'):\n  assert not p.is_symlink() and hashlib.sha256(p.read_bytes()).hexdigest()==json.loads(manifest)['release'][p.name]\n sys.path.insert(0,str(release))\n from direct import Direct\n api=Direct(root/'state')\n assert login in api.cfg['clients'] and api.cfg['owner'].lower().replace('.','-')=='rhat-context'\n if op=='inventory':\n  data=api.get('campaigns',{'SelectionCriteria':{},'FieldNames':['Id','State','Status','Type'],'Page':{'Limit':1000}},login)\n  if 'result' in data:data=data['result']\n  if 'Campaigns' not in data:return {'error':'inventory_format'}\n  return {'items':[{k:r.get(k) for k in ['Id','State','Status','Type']} for r in data['Campaigns']]}\n params={'SelectionCriteria':{'DateFrom':date,'DateTo':date},'FieldNames':['CampaignId','Impressions','Clicks','Cost','Conversions'],'Goals':['585545355','682605204','682602711','682602712','337795097','680820237'],'AttributionModels':['AUTO'],'ReportName':'MAX20 day both subscription goals '+date,'ReportType':'CAMPAIGN_PERFORMANCE_REPORT','DateRangeType':'CUSTOM_DATE','Format':'TSV','IncludeVAT':'NO','IncludeDiscount':'NO'}\n result=api.poll(params,login)\n if not result.get('ok'):\n  code=str(result.get('error_code'))\n  return {'error':'pending' if result.get('pending') else 'report','code':code if code.isdigit() else 'unknown'}\n data=result['tsv']\n table=csv.DictReader(io.StringIO(data.strip('\\ufeff')),delimiter='\\t',quoting=csv.QUOTE_NONE)\n if not table.fieldnames or not all(re.fullmatch(r'CampaignId|Impressions|Clicks|Cost|Conversions[_A-Za-z0-9]*',k) for k in table.fieldnames):\n  return {'error':'schema'}\n items=list(table)\n assert len(items)<=5000 and all(all(re.fullmatch(r'[0-9.,-]{1,30}',v) for v in row.values()) for row in items)\n return {'day':date,'items':items}\ntry:\n print(json.dumps(run(),allow_nan=False))\nexcept Exception as e:\n import traceback\n lines=[i.lineno for i in traceback.extract_tb(e.__traceback__) if i.filename==__file__]\n print(json.dumps({'error':type(e).__name__,'line':lines[-1]}))\n"
gate=b'<?php\ndeclare(strict_types=1);\nini_set(\'display_errors\',\'0\');\nheader(\'Content-Type: application/json\');\nheader(\'Cache-Control: no-store, private\');\nheader(\'X-Robots-Tag: noindex\');\nfunction deny(){http_response_code(403);exit(\'{"error":"denied"}\');}\nif(($_SERVER[\'REQUEST_METHOD\']??\'\')!==\'POST\'||!empty($_SERVER[\'QUERY_STRING\'])||($_SERVER[\'HTTP_HOST\']??\'\')!==\'d.anytoour.ru\'||($_SERVER[\'CONTENT_TYPE\']??\'\')!==\'application/octet-stream\')deny();\n$raw=file_get_contents(\'php://input\',false,null,0,320);\nif(!preg_match(\'/\\A([a-f0-9]{128})\\n([^\\n]{1,150})\\z/D\',$raw,$m))deny();\nif(!sodium_crypto_sign_verify_detached(hex2bin($m[1]),"MAX20-v1\\n".$m[2],hex2bin(\'1d13fc289d156f29e2c500548c7d62209bca48ef20a8d81a4181a7fcfc62dd9f\')))deny();\n$a=json_decode($m[2],true);\nif(!is_array($a)||count($a)!==4||!is_int($a[2])||abs(time()-$a[2])>90||!in_array($a[0],[\'inventory\',\'goals\'],true)||!preg_match(\'/^\\d{4}-\\d{2}-\\d{2}$/D\',$a[1])||!preg_match(\'/^[a-f0-9]{32}$/D\',$a[3]))deny();\n$home=\'/var/www/anytoour/data\';\n$dir=$home.\'/.local/share/max20-report-v1\';\n$lock=fopen($dir.\'/guard\',\'c+\');\nif(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){http_response_code(429);exit(\'{"error":"busy"}\');}\n$seen=json_decode(stream_get_contents($lock),true)?:[];\nforeach($seen as $n=>$t)if($t<time()-90)unset($seen[$n]);\nif(isset($seen[$a[3]])||count($seen)>40)deny();\n$seen[$a[3]]=$a[2];rewind($lock);ftruncate($lock,0);fwrite($lock,json_encode($seen));fflush($lock);\n$p=proc_open([\'/usr/bin/timeout\',\'50\',\'/usr/bin/python3\',\'-I\',\'-B\',$dir.\'/reader.py\',$a[0],$a[1]],[0=>[\'file\',\'/dev/null\',\'r\'],1=>[\'pipe\',\'w\'],2=>[\'file\',\'/dev/null\',\'a\']],$pipes,$home,[\'HOME\'=>$home,\'PATH\'=>\'/usr/bin:/bin\',\'LANG\'=>\'C.UTF-8\',\'TZ\'=>\'Europe/Moscow\']);\nif(!$p){http_response_code(503);exit(\'{"error":"runtime"}\');}\n$data=stream_get_contents($pipes[1],2000000);fclose($pipes[1]);\nif(proc_close($p)!==0||!is_array(json_decode($data,true))){http_response_code(503);exit(\'{"error":"reader"}\');}\necho $data;\n'
compile(reader,'reader.py','exec')
assert subprocess.run(['php','-l'],input=gate,capture_output=True).returncode==0
publish(dest/'reader.py',reader,'519229d625e5c45217e35187bad3d7821e425f6ce0b7cad5a780b8ecd151b5af')
publish(web,gate,'b4634f09a7d649e477762a3d52340ffe0d0e283441f88a7de954d1ae561b2925')
print(json.dumps(['installed']))
