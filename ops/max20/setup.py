import os,json,ast,hashlib,subprocess
from pathlib import Path
home=Path.home()
root=home/'.local/share/ohmy-seo-direct'
assert Path.cwd()==home/'www/d.anytoour.ru' and os.geteuid()!=0
info=json.loads((root/'installed.json').read_bytes())
out=[]
for name in ['direct.py','broker.py','inventory.py']:
 path=root/'release'/name
 assert hashlib.sha256(path.read_bytes()).hexdigest()==info['release'][name]
 for f in ast.walk(ast.parse(path.read_text())):
  if isinstance(f,ast.FunctionDef):
   out.append(name+':'+f.name+':'+','.join(a.arg for a in f.args.args))
out.append('release:'+hashlib.sha256((root/'installed.json').read_bytes()).hexdigest())
out.append(subprocess.check_output(['php','-r','echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION.":".(int)function_exists("sodium_crypto_sign_verify_detached").":".(int)function_exists("proc_open");']).decode())
print(json.dumps(out))
