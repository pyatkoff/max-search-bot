"""One fixed read, no deployment, sealed on the source host. Re-observe with a new run attempt."""
import base64,hashlib,json,os,re,subprocess,sys,tempfile,time
from pathlib import Path
SOURCE='search'
REPO='pyatkoff/max-search-bot'
BRANCH='audit/anytour-paired-search-20261223-prices2-counter'
PARENT='221d09072f478619403eee45263400a5ac0aab07'
PIN='SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0'
ROOT=Path('audit/anytour-shadow-'+SOURCE)
REMOTE='cd /var/www/anytoour/data/www/app.anytoour.ru && test "$(git rev-parse HEAD)" = APP_SHA_PIN && timeout 70s php -d display_errors=0 -d log_errors=0 -d memory_limit=384M'
e=os.environ

def need(ok,reason):
    if not ok: raise SystemExit(reason)
def api(path):
    out=subprocess.check_output(['gh','api','--method','GET','repos/'+REPO+'/'+path],timeout=20,stderr=subprocess.DEVNULL)
    return json.loads(out)
def git(rev):
    return subprocess.check_output(['git','rev-parse',rev],timeout=5).decode().strip()
def proof():
    h=e['GITHUB_SHA']; i=e['GITHUB_RUN_ID']; a=e['GITHUB_RUN_ATTEMPT']
    need(re.fullmatch('[a-f0-9]{40}',h) and i.isdigit() and a.isdigit(),'Invalid provenance')
    need(e['GITHUB_REPOSITORY']==REPO and e['GITHUB_ACTOR']=='pyatkoff' and e['GITHUB_TRIGGERING_ACTOR']=='pyatkoff'
         and e['GITHUB_EVENT_NAME']=='push' and e['GITHUB_REF']=='refs/heads/'+BRANCH,'Invalid scope')
    need(git('HEAD')==h and git('HEAD^')==PARENT,'Source mismatch')
    ev=json.loads(Path(e['GITHUB_EVENT_PATH']).read_bytes())
    need(ev['after']==h and ev['before']=='0'*40 and ev['created'] and not ev['forced'] and not ev['deleted'],'Invalid origin')
    need(hashlib.sha256((ROOT/'program.php').read_bytes()).hexdigest()==e['EXACT_PROGRAM'],'Program mismatch')
    return h,i,a
def admit():
    h,i,a=proof()
    need(api('git/ref/heads/'+BRANCH)['object']['sha']==h,'Collector changed')
    record=api('actions/runs/'+i)
    need(record['head_sha']==h and record['head_branch']==BRANCH and str(record['run_attempt'])==a,'Run mismatch')
    runtime=api('git/ref/heads/main')['object']['sha']
    need(re.fullmatch('[a-f0-9]{40}',runtime),'Invalid runtime')
    if SOURCE=='search':
        deploys=api('actions/workflows/deploy.yml/runs?branch=main&per_page=5')['workflow_runs']
        need(any(r['head_sha']==runtime and r['conclusion']=='success' for r in deploys),'No accepted release')
    subprocess.run(['php','-l',str(ROOT/'program.php')],check=True,timeout=10)
    if (ROOT/'tests.php').is_file():subprocess.run(['php',str(ROOT/'tests.php')],check=True,timeout=30)
    path=Path(e['RUNNER_TEMP'])/'read-admission'
    path.write_text(json.dumps([h,i,a,runtime,int(time.time())]))
    print('Read-only checks passed')
def execute(work):
    h,i,a=proof()
    admission=json.loads((Path(e['RUNNER_TEMP'])/'read-admission').read_text())
    need(admission[:3]==[h,i,a] and 0<=time.time()-admission[4]<120,'Read admission invalid')
    runtime=admission[3]
    need(re.fullmatch('[a-f0-9]{40}',runtime),'Runtime invalid')
    need(all(os.environ.get(k) for k in ('SSH_KEY', 'SSH_HOST', 'SSH_USER')), 'ESTABLISHED_SSH_SETTINGS_UNAVAILABLE')
    raw = os.environ['SSH_KEY'].replace('\r', '')
    raw = raw.replace('\\n', '\n') if 'PRIVATE KEY' in raw else base64.b64decode(raw, validate=True).decode()
    keyfile = work / 'ssh-key'; keyfile.write_text(raw.rstrip() + '\n'); keyfile.chmod(0o600)
    host, user = os.environ['SSH_HOST'], os.environ['SSH_USER']
    need(re.fullmatch('[A-Za-z0-9_.:-]+', host) is not None and not host.startswith('-')
         and re.fullmatch('[A-Za-z0-9_-]+', user) is not None, 'SSH_DESTINATION_INVALID')
    scan = subprocess.run(['ssh-keyscan', '-T', '10', '-t', 'ed25519,ecdsa,rsa', host], capture_output=True, text=True, timeout=35)
    matches = []
    for line in scan.stdout.splitlines():
        fields = line.split()
        if len(fields) < 3 or fields[0].startswith('#'):
            continue
        try:
            fingerprint = 'SHA256:' + base64.b64encode(hashlib.sha256(base64.b64decode(fields[2], validate=True)).digest()).decode().rstrip('=')
        except Exception:
            continue
        if fingerprint == PIN:
            matches.append(line)
    need(bool(matches), 'HOST_CONTINUITY_PIN_MISMATCH')
    known = work / 'known_hosts'; known.write_text('\n'.join(matches) + '\n')
    args = ['-i', str(keyfile), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
        '-o', 'UserKnownHostsFile=' + str(known), '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'ConnectTimeout=10',
        '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=2']

    context='|'.join(['v1',REPO,SOURCE,h,i,a,runtime])
    program=(ROOT/'program.php').read_text().replace('__LINKED_CONTEXT__',context)
    cmd=REMOTE
    if SOURCE=='search':
        cmd=cmd.replace('APP_SHA_PIN',runtime)
    p=subprocess.run(['ssh',*args,user+'@'+host,cmd],input=program.encode(),capture_output=True,timeout=75)
    need(p.returncode==0 and 0<len(p.stdout)<48000000,'Source read unavailable')
    obj=json.loads(p.stdout)
    need(set(obj)=={'context','key','iv','data'} and obj['context']==context,'Incorrect envelope')
    for k,n in [('iv',12),('key',384),('data',None)]:
        size=len(base64.b64decode(obj[k],validate=True))
        need(size==n if n else 16<size<=33554448,'Invalid sealed block')
    Path('sealed').mkdir(mode=0o700)
    (Path('sealed')/(SOURCE+'.enc.json')).write_text(json.dumps(obj))
    print('Sealed observation ready')
if __name__=='__main__':
    os.umask(0o077)
    try:
        if sys.argv[1:] == ['admit']: admit()
        elif sys.argv[1:]==['read']:
            with tempfile.TemporaryDirectory(dir=e['RUNNER_TEMP']) as tmp:
                execute(Path(tmp))
        else: raise SystemExit('Unknown phase')
    except Exception:raise SystemExit('Observation failed') from None
