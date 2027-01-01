"""Read-only status. No raw application data or timer changes."""
from pathlib import Path
import base64, json, os, re, stat, subprocess, sys
ROLE='search'
MODE='status'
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
    v=php("""$v=stream_get_contents(STDIN);echo base64_encode(sodium_crypto_box_seal($v,hex2bin('ed505280e77adf55fa9c670535364d8a1f78a088086880942a0238c7d1f9694f')));""",json.dumps(d,separators=(',',':'),allow_nan=False).encode())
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
EXPECTED={'ShadowReadAdapter.php': '9ae5f562d7912168b9a33113cff9e1dbb38bbe35557575c237678246e3ef7aaf', 'files.json': 'a5741aa85b603a3c827c290217f4411582a4e5915fbd6f091814c2f29c197f6d', 'minute_timer.py': 'b0d9f8ef948751c277a5b72675c9922cb29240c8328be52dd12faf21676e595f', 'seal.php': 'a2bb79d017239133eb5e364ded58c9c51c4922fb795a2805c21d723d431f3dc8', 'search.php': 'c2f0e4b9021380153074645ba1119acd93bd8509de9829b662f21ff11a7e46df', 'search_reader.php': '418a2261c936edec88ab6deb8de8dbaeac288303cabc317c1050735457327545', 'sender.py': 'b40afd5db605719eefd5d96c75b12e42fc933c6cecf3d0832d38c84f8586d333', 'tick.py': '8104091a738d30876f9ad581dcb45d2a454e25bb4b972fb84bc7ee0300cda8ad'}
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



def main():
    need(MODE=='status')
    prove_base()
    need(ROOT.is_dir() and ROOT.resolve()==ROOT and ROOT.stat().st_uid==os.geteuid()
         and stat.S_IMODE(ROOT.stat().st_mode)==0o700)
    fd=os.open(ROOT/'.operations-lock',os.O_NOFOLLOW|os.O_RDONLY)
    fcntl.flock(fd,fcntl.LOCK_SH|fcntl.LOCK_NB)
    timer=verify()
    at('status')
    RESULT['cron']=timer.change(ROLE,'status')
    RESULT['enabled']=(ROOT/'enabled').is_file()
    RESULT['trial']=(ROOT/'checked.json').is_file()
    p=ROOT/'heartbeat.json'
    if p.is_file():
        need(not p.is_symlink() and p.stat().st_size<16384)
        pulse=json.loads(p.read_bytes())
        RESULT.update(counters=pulse.get('counters',{}),last=pulse['last'],success=pulse.get('success'),failure=pulse.get('failure'))
        failure_counts=pulse.get('read_failures',{}).get('counts',{})
        fixed=('read_sql_timeout', 'read_sql_lock', 'read_sql_other', 'read_capacity', 'read_incomplete', 'read_prices', 'read_binding', 'read_outcome', 'read_clock', 'read_rollback', 'read_validation', 'read_projection', 'read_cli')
        RESULT['read_counts']=[failure_counts.get(k,0) for k in fixed]
        need(all(type(n) is int and 0<=n<2**62 for n in RESULT['read_counts']))
        RESULT['other_read_count']=sum(v for k,v in failure_counts.items() if k not in fixed)
    if ROLE=='max':
        at('db')
        read_db()
    RESULT.update(state='ok',stage='complete',checked=int(time.time()))
try:
    main()
except Exception as exc:
    if type(exc).__name__=='TimerError' and re.fullmatch('timer_[a-z_]+',str(exc)):RESULT['code']=str(exc)
    RESULT['cause']=type(exc).__name__
export(RESULT)
