"""First activation step. Create only fresh host-local secrets in a new private directory."""
from pathlib import Path
import base64, json, os, re, stat, subprocess, sys
ROLE='search'
MODE='trial'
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
def keyinfo():
    prove_base()
    if MODE=='setup':
        # No overwrites. An interrupted or pre-existing installation requires inspection.
        ROOT.mkdir(mode=0o700,parents=False,exist_ok=False)
        for label in ('transport.seed','deploy.seed')+(('scope.seed',) if ROLE=='search' else ()):
            with (ROOT/label).open('xb') as f:
                f.write(os.urandom(32))
                f.flush()
                os.fsync(f.fileno())
    need(ROOT.is_dir() and ROOT.resolve()==ROOT and ROOT.stat().st_uid==os.geteuid() and stat.S_IMODE(ROOT.stat().st_mode)==0o700)
    for name in ('transport.seed','deploy.seed')+(('scope.seed',) if ROLE=='search' else ()):
        p=ROOT/name
        need(p.is_file() and not p.is_symlink() and p.stat().st_nlink==1 and p.stat().st_uid==os.geteuid()
             and stat.S_IMODE(p.stat().st_mode)==0o600 and p.stat().st_size==32)
    result={'role':ROLE}
    for use in ('deploy','transport'):
        fn='sign' if ROLE=='search' and use=='transport' else 'box'
        out=php('$s=stream_get_contents(STDIN);echo bin2hex(sodium_crypto_'+fn+'_publickey(sodium_crypto_'+fn+'_seed_keypair($s)));',
               (ROOT/(use+'.seed')).read_bytes())
        need(re.fullmatch(rb'[a-f0-9]{64}',out))
        result[use]=out.decode('ascii')
    return result


# Called with host custody functions above. Only a fixed set of service files.
import fcntl, hashlib, time, gzip, tempfile
EXPECTED={'ShadowReadAdapter.php': '7ba4ba2d29d09dda199e2076c3099756551416c56f1eeebcdbe6677b593b6541', 'files.json': '774e37be5235a740492b4f91022626a59245b213628ee97cc5a289ab32ca6a3c', 'minute_timer.py': 'b0d9f8ef948751c277a5b72675c9922cb29240c8328be52dd12faf21676e595f', 'seal.php': 'a2bb79d017239133eb5e364ded58c9c51c4922fb795a2805c21d723d431f3dc8', 'search.php': 'ffe6a04b098dbb3adb0a1bf3403150dcaea232bfff71e90147abdf64c53f3990', 'search_reader.php': '418a2261c936edec88ab6deb8de8dbaeac288303cabc317c1050735457327545', 'sender.py': 'bcc82613471f4094639d899121d0a7c93200573ee80e3043b37a5c5b41f453db', 'tick.py': 'a0b9511388130f8f5ab640bb23571207fdf63d0b8ed20048a7f8c2e5e3061420'}
BOX=''
SLOT=1798234200
WEB=Path('/var/www/www-root/data/www/tour-max.ru/new/max2-minute-v1')
RESULT={'role':ROLE,'state':'failed','stage':'admission'}
def hashed(data):return hashlib.sha256(data).hexdigest()
def at(k):RESULT['stage']=k
def atomic_add(path,data,mode=0o600):
    need(not path.is_symlink() and not path.exists())
    with tempfile.NamedTemporaryFile(dir=path.parent,delete=False) as fp:
        fp.write(data)
        fp.flush()
        os.fsync(fp.fileno())
        os.fchmod(fp.fileno(),mode)
    try:os.link(fp.name,path,follow_symlinks=False)
    finally:os.unlink(fp.name)
def file_matches(p,digest,mode=0o600):
    return p.is_file() and not p.is_symlink() and p.stat().st_uid==os.geteuid() and p.stat().st_nlink==1 and stat.S_IMODE(p.stat().st_mode)==mode and hashed(p.read_bytes())==digest

def install():
    at('package')
    payload=php("""$s=fread(STDIN,32);$v=sodium_crypto_box_seal_open(stream_get_contents(STDIN),sodium_crypto_box_seed_keypair($s));if($v===false)exit(1); echo $v;""",
            (ROOT/'deploy.seed').read_bytes()+base64.b64decode(BOX,validate=True))
    data={n:base64.b64decode(v,validate=True) for n,v in json.loads(gzip.decompress(payload)).items()}
    need({k:hashed(v) for k,v in data.items()}==EXPECTED)
    allowed={'ShadowReadAdapter.php','tick.py','minute_timer.py','files.json',ROLE+'.php',ROLE+'_reader.php'}
    if ROLE=='max':allowed|={'open.php','index.php','rt_worker.py','rt_join.py','rt_score.py','rt_inputs.py'}
    else:allowed|={'seal.php','sender.py'}
    need(set(data)==allowed)
    at('new_only')
    need(not any((ROOT/x).exists() or (ROOT/x).is_symlink() for x in data if x!='index.php'))
    if ROLE=='max':
        need(not WEB.exists() and not WEB.is_symlink() and WEB.parent.resolve()==WEB.parent and os.access(WEB.parent,os.W_OK|os.X_OK))
    for k,v in data.items():
        if k.endswith('.py'):compile(v,k,'exec')
        if k.endswith('.php'):
            p=subprocess.run(['php','-l'],input=v,capture_output=True,timeout=7)
            need(p.returncode==0)
    at('write_private')
    for k,v in data.items():
        if k!='index.php':atomic_add(ROOT/k,v)
    if ROLE=='max':
        at('separate_relay')
        WEB.mkdir(mode=0o700,parents=False,exist_ok=False)
        atomic_add(WEB/'index.php',data['index.php'],0o644)
        WEB.chmod(0o755)
def verify():
    at('verify_files')
    for k,d in EXPECTED.items():
        need(file_matches(WEB/k,d,0o644) if k=='index.php' else file_matches(ROOT/k,d))
    os.chdir(ROOT)
    sys.path.insert(0,str(ROOT))
    import minute_timer as timer
    return timer

def worker_status():
    import rt_worker as w
    db=w.connect(ROOT)
    try:
        db.execute('PRAGMA query_only=ON')
        db.execute('BEGIN')
        s=w.status(db)
        RESULT.update(people=s['people'],methods=s['methods'],end=s['end'],since=s['since'],
                      text_firsts=[s['windows']['1800'][x]['people'] for x in ('text_base','text_late')])
    finally:db.close()

def main():
    keyinfo()
    fd=os.open(ROOT/'.operations-lock',os.O_CREAT|os.O_NOFOLLOW|os.O_RDWR,0o600)
    fcntl.flock(fd,fcntl.LOCK_EX|fcntl.LOCK_NB)
    if MODE=='install':install()
    timer=verify()
    at('status')
    enabled=ROOT/'enabled'
    trial=ROOT/'checked.json'
    RESULT['cron']=timer.change(ROLE,'status')
    RESULT['enabled']=enabled.is_file()
    if MODE in ('install','inspect'):
        at('probe_source')
        cut=int(time.time())//60*60
        args=['php','-d','display_errors=0','-d','log_errors=0','-d','zend.exception_ignore_args=1','-d','memory_limit=384M',str(ROOT/(ROLE+'.php')),str(cut)]
        if ROLE=='search':
            p=subprocess.run(args+['wake'],input=b'',capture_output=True,timeout=12)
            RESULT['wake']=p.returncode==0 and p.stdout in (b'1',b'0')
        beg=time.monotonic()
        p=subprocess.run(args,input=os.urandom(32),capture_output=True,timeout=42)
        RESULT.update(projection=p.returncode==0 and not p.stderr,read_ms=int((time.monotonic()-beg)*1000))
        if RESULT['projection']:
            v=json.loads(p.stdout)
            need(v['diagnostics']['read_only_transaction_rolled_back'] is True and v['diagnostics']['window_until']==cut)
            RESULT.update(rows=len(v['rows']),bytes=len(p.stdout))
            if ROLE=='search':RESULT.update(compressed=len(gzip.compress(p.stdout)),links=v['diagnostics']['pricing']['links'])
    if MODE=='trial':
        at('trial_before_timer')
        need(not enabled.exists() and not RESULT['cron'] and not trial.exists())
        import tick
        need(0<=SLOT-time.time()<=88 and SLOT%60==0)
        time.sleep(max(0,SLOT-time.time()+0.12))
        check=tick.one(SLOT,True,True)
        RESULT.update(test=check)
        if check['state']!=('saved' if ROLE=='max' else 'delivered'):return
        atomic_add(trial,json.dumps({'ok':True,'cut':SLOT,'code':EXPECTED}).encode())
    if MODE=='enable':
        at('authorization')
        need(not enabled.exists() and not RESULT['cron'] and trial.is_file())
        audit=json.loads(trial.read_bytes())
        need(audit['ok'] and audit['code']==EXPECTED and 0<=time.time()-audit['cut']<3600)
        if ROLE=='max':
            at('initialize_ledger')
            import rt_worker as w
            need(not (ROOT/'runtime.sqlite').exists())
            w.connect(ROOT,True).close()
            worker_status()
        at('timer')
        RESULT['cron']=timer.change(ROLE,'enable')
        need(RESULT['cron'])
        at('activate')
        atomic_add(enabled,b'1\n')
        RESULT['enabled']=True
    if MODE=='disable':
        if enabled.is_file() and not enabled.is_symlink():enabled.unlink()
        RESULT['enabled']=False
        RESULT['cron']=timer.change(ROLE,'disable')
        need(not RESULT['cron'])
    if MODE in ('status','inspect'):
        if ROLE=='max' and (ROOT/'runtime.sqlite').is_file():worker_status()
        if (ROOT/'heartbeat.json').is_file():
            pulse=json.loads((ROOT/'heartbeat.json').read_bytes())
            RESULT.update(counters=pulse.get('counters',{}),last=pulse['last'],success=pulse.get('success'),failure=pulse.get('failure'))
        RESULT['trial']=trial.exists()
    RESULT.update(state='ok',stage='complete')
try:
    main()
except Exception as exc:
    if type(exc).__name__=='TimerError' and re.fullmatch('timer_[a-z_]+',str(exc)):RESULT['code']=str(exc)
    RESULT['cause']=type(exc).__name__
export(RESULT)
