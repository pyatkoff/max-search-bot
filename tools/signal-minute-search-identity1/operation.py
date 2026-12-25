"""First activation step. Create only fresh host-local secrets in a new private directory."""
from pathlib import Path
import base64, json, os, re, stat, subprocess, sys
ROLE='search'
MODE='setup'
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


try:export(keyinfo())
except Exception:sys.exit(21)
