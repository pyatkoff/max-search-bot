import os,json,ast,hashlib,subprocess
from pathlib import Path
home=Path.home()
root=home/'.local/share/ohmy-seo-direct'
assert Path.cwd()==home/'www/d.anytoour.ru' and os.geteuid()!=0
info=json.loads((root/'installed.json').read_bytes())
import re
assert hashlib.sha256((root/'installed.json').read_bytes()).hexdigest()=='358e0a296d3e8f9c596b9b8cc717a1b5a04f874f5b92819cfe169ead9d70cb03'
s=(root/'release/direct.py').read_text()
tree=ast.parse(s)
out=[]
for cls in tree.body:
 if not isinstance(cls,ast.ClassDef):continue
 out.append('type:'+cls.name)
 for f in cls.body:
  if not isinstance(f,ast.FunctionDef) or f.name not in ['report','poll','load_profile','__init__']:continue
  for x in ast.walk(f):
   if isinstance(x,ast.Return):
    val=re.sub('[^A-Za-z0-9._:,]+','_',ast.unparse(x.value))
    out.append(f.name+':return:'+val[:95])
   if isinstance(x,ast.Call) and isinstance(x.func,ast.Attribute) and x.func.attr in ('report','poll','request','load_profile','verify'):
    out.append(f.name+':calls:'+x.func.attr)
   if isinstance(x,ast.Assign) and isinstance(x.targets[0],ast.Attribute):out.append('attribute:'+x.targets[0].attr)
out.append('client:'+str('porg-vfpuwjo3' in json.loads((root/'state/profile.json').read_text())['clients']))
out.append('php:'+str((Path.cwd()/'direct-connect.php').is_file()))
print(json.dumps(out))
