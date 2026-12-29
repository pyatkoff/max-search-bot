"""Private sealed diagnostics upgrade. No database or schedule changes."""
from pathlib import Path
import base64, json, os, re, stat, subprocess, sys
ROLE='search'
MODE='diagnostics'
ROOT=Path('/var/www/anytoour/data/private/max2-minute-v1')
BASE=ROOT.parent

def need(ok):
    if not ok: raise RuntimeError('invalid state')
def php(code,data=b''):
    p=subprocess.run(['php','-d','display_errors=0','-d','log_errors=0','-d','zend.exception_ignore_args=1','-r',code],
                     input=data,capture_output=True,timeout=10)
    need(p.returncode==0 and not p.stderr)
    return p.stdout
def export(d):
    # The receipt is returned to the designated operator only.
    v=php("""$v=stream_get_contents(STDIN);echo base64_encode(sodium_crypto_box_seal($v,hex2bin('ed505280e77adf55fa9c670535364d8a1f78a088086880942a0238c7d1f9694f')));""",json.dumps(d).encode())
    need(re.fullmatch(rb'[A-Za-z0-9+/=]{64,4096}',v))
    print(v.decode('ascii'))
def prove_base():
    os.umask(0o077)
    need(ROLE in ('max','search') and ROOT.name=='max2-minute-v1')
    need(BASE.resolve()==BASE and BASE.is_dir() and BASE.stat().st_uid==os.geteuid() and not BASE.stat().st_mode & 0o022)
    need(sys.version_info>=(3,10) and Path('/usr/bin/python3').is_file())
    for p in BASE.parents:
        need(p.stat().st_uid in (0,os.geteuid()) and not p.stat().st_mode & 0o022)

import fcntl, hashlib, time, sqlite3
EXPECTED={'ShadowReadAdapter.php': '7ba4ba2d29d09dda199e2076c3099756551416c56f1eeebcdbe6677b593b6541', 'files.json': '774e37be5235a740492b4f91022626a59245b213628ee97cc5a289ab32ca6a3c', 'minute_timer.py': 'b0d9f8ef948751c277a5b72675c9922cb29240c8328be52dd12faf21676e595f', 'seal.php': 'a2bb79d017239133eb5e364ded58c9c51c4922fb795a2805c21d723d431f3dc8', 'search.php': 'ffe6a04b098dbb3adb0a1bf3403150dcaea232bfff71e90147abdf64c53f3990', 'search_reader.php': '418a2261c936edec88ab6deb8de8dbaeac288303cabc317c1050735457327545', 'sender.py': 'bcc82613471f4094639d899121d0a7c93200573ee80e3043b37a5c5b41f453db', 'tick.py': 'a0b9511388130f8f5ab640bb23571207fdf63d0b8ed20048a7f8c2e5e3061420'}
WEB=Path('/var/www/www-root/data/www/tour-max.ru/new/max2-minute-v1')
RESULT={'role':ROLE,'state':'failed','stage':'admission'}
def hashed(data):return hashlib.sha256(data).hexdigest()
def at(k):RESULT['stage']=k

def file_matches(p,digest,mode=0o600):
    return p.is_file() and not p.is_symlink() and p.stat().st_uid==os.geteuid() and p.stat().st_nlink==1 and stat.S_IMODE(p.stat().st_mode)==mode and hashed(p.read_bytes())==digest


def verify():
    at('verify_files')
    for k,d in EXPECTED.items():
        need(file_matches(WEB/k,d,0o644) if k=='index.php' else file_matches(ROOT/k,d))
    os.chdir(ROOT)
    sys.path.insert(0,str(ROOT))
    import minute_timer as timer
    return timer



import gzip, tempfile
NEXT={'ShadowReadAdapter.php': '9ae5f562d7912168b9a33113cff9e1dbb38bbe35557575c237678246e3ef7aaf', 'files.json': 'a5741aa85b603a3c827c290217f4411582a4e5915fbd6f091814c2f29c197f6d', 'minute_timer.py': 'b0d9f8ef948751c277a5b72675c9922cb29240c8328be52dd12faf21676e595f', 'seal.php': 'a2bb79d017239133eb5e364ded58c9c51c4922fb795a2805c21d723d431f3dc8', 'search.php': 'c2f0e4b9021380153074645ba1119acd93bd8509de9829b662f21ff11a7e46df', 'search_reader.php': '418a2261c936edec88ab6deb8de8dbaeac288303cabc317c1050735457327545', 'sender.py': 'b40afd5db605719eefd5d96c75b12e42fc933c6cecf3d0832d38c84f8586d333', 'tick.py': '8104091a738d30876f9ad581dcb45d2a454e25bb4b972fb84bc7ee0300cda8ad'}
BOX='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'
def sync_dir(folder):
    fd=os.open(folder,os.O_RDONLY|os.O_DIRECTORY|os.O_NOFOLLOW)
    try:os.fsync(fd)
    finally:os.close(fd)
def protect(path):
    info=path.lstat()
    need(stat.S_ISREG(info.st_mode) and info.st_uid==os.geteuid() and stat.S_IMODE(info.st_mode)==0o600 and info.st_nlink==1)
def put(path,blob):
    with path.open('xb') as f:
        os.fchmod(f.fileno(),0o600)
        f.write(blob)
        f.flush()
        os.fsync(f.fileno())
def match(index):
    return all(file_matches(WEB/k,d,0o644) if k=='index.php' else file_matches(ROOT/k,d) for k,d in index.items())
def safe_slot():
    deadline=time.monotonic()+70
    path=ROOT/'.minute-run.lock'
    protect(path)
    fd=os.open(path,os.O_NOFOLLOW|os.O_RDONLY)
    while time.monotonic()<deadline:
        # Never contend with the scheduled run near the minute boundary.
        if 2<=time.time()%60<56:
            try:fcntl.flock(fd,fcntl.LOCK_EX|fcntl.LOCK_NB)
            except BlockingIOError:pass
            else:
                if 2<=time.time()%60<56 and os.path.samestat(path.lstat(),os.fstat(fd)):
                    return fd
                fcntl.flock(fd,fcntl.LOCK_UN)
        time.sleep(0.13)
    os.close(fd)
    raise RuntimeError('busy')
def main():
    need(MODE=='diagnostics')
    prove_base()
    need(ROOT.is_dir() and ROOT.resolve()==ROOT and ROOT.stat().st_uid==os.geteuid() and stat.S_IMODE(ROOT.stat().st_mode)==0o700)
    protect(ROOT/'.operations-lock')
    op=os.open(ROOT/'.operations-lock',os.O_NOFOLLOW|os.O_RDONLY)
    fcntl.flock(op,fcntl.LOCK_EX|fcntl.LOCK_NB)
    timer=verify()
    at('preconditions')
    need(timer.change(ROLE,'status') and (ROOT/'enabled').is_file())
    protect(ROOT/'deploy.seed')
    need((ROOT/'deploy.seed').stat().st_size==32)
    need(set(EXPECTED)==set(NEXT))
    changed={'tick.py','files.json'}
    if ROLE=='search':changed|={'search.php','sender.py','ShadowReadAdapter.php'}
    need(changed=={k for k in EXPECTED if EXPECTED[k]!=NEXT[k]})
    at('private_patch')
    raw=php("""$s=fread(STDIN,32);$v=sodium_crypto_box_seal_open(stream_get_contents(STDIN),sodium_crypto_box_seed_keypair($s));if($v===false)exit(1); echo $v;""",
            (ROOT/'deploy.seed').read_bytes()+base64.b64decode(BOX,validate=True))
    data={n:base64.b64decode(v,validate=True) for n,v in json.loads(gzip.decompress(raw)).items()}
    need(set(data)==changed and all(hashed(data[k])==NEXT[k] for k in data))
    need(json.loads(data['files.json'])=={k:v for k,v in NEXT.items() if k not in ('files.json','index.php')})
    for k,v in data.items():
        if k.endswith('.py'):compile(v,k,'exec')
        if k.endswith('.php'):
            result=subprocess.run(['php','-l'],input=v,capture_output=True,timeout=7)
            need(result.returncode==0)
    at('backup')
    store=ROOT/'before-clock-1'
    need(not store.exists() and not store.is_symlink())
    order=sorted(changed-{'files.json'})+['files.json']
    with tempfile.TemporaryDirectory(dir=ROOT,prefix='.diagnostics-') as tmp:
        tmp=Path(tmp)
        for k in order:
            put(tmp/k,data[k])
            need(file_matches(tmp/k,NEXT[k]))
        sync_dir(tmp)
        at('wait_tick')
        guard=safe_slot()
        try:
            at('verify_current')
            need(match(EXPECTED) and timer.change(ROLE,'status') and (ROOT/'enabled').is_file())
            pulse=json.loads((ROOT/'heartbeat.json').read_bytes())
            need(0<=time.time()-pulse['last']['finished']<120 and 2<=time.time()%60<56)
            RESULT.update(previous_tick=pulse['last']['until'], enabled=True,cron=True)
            at('backup')
            store.mkdir(mode=0o700)
            for k in order:
                old=(ROOT/k).read_bytes()
                need(hashed(old)==EXPECTED[k])
                put(store/k,old)
                put(tmp/('undo-'+k),old)
                need(file_matches(store/k,EXPECTED[k]) and file_matches(tmp/('undo-'+k),EXPECTED[k]))
            sync_dir(store)
            sync_dir(ROOT)
            moved=[]
            try:
                at('activate')
                need(match(EXPECTED) and 2<=time.time()%60<57)
                for k in order:
                    os.replace(tmp/k,ROOT/k)
                    moved.append(k)
                sync_dir(ROOT)
                at('verify_new')
                need(match(NEXT))
                RESULT.update(installed=True,changed=len(changed),backup=True,activated=int(time.time()))
            except BaseException:
                for k in reversed(moved):
                    os.replace(tmp/('undo-'+k),ROOT/k)
                sync_dir(ROOT)
                RESULT['rolled_back']=match(EXPECTED)
                raise
        finally:os.close(guard)
    RESULT.update(state='ok',stage='complete',checked=int(time.time()))
try:main()
except Exception as exc:
    RESULT['cause']=type(exc).__name__
export(RESULT)
