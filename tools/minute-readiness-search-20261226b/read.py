"""One read-only readiness check. No row, key, file contents or destination is returned."""
import base64,hashlib,json,os,re,subprocess,sys,tempfile,time
from pathlib import Path
SOURCE='search'
REPO='pyatkoff/max-search-bot'
BRANCH='ops/minute-readiness-search-20261226b'
PARENT='4f59c89be8f903c91064554020555b6c9f91d80b'
PIN='SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0'
ROOT=Path('tools/minute-readiness-search-20261226b')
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
    need(re.fullmatch('[a-f0-9]{40}',h) and i.isdigit() and a=='1','Invalid provenance')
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
        need(bool(deploys) and deploys[0]['head_sha']==runtime and deploys[0]['conclusion']=='success' and all(r['status']=='completed' for r in deploys),'No accepted release')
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
    cmd=REMOTE.split('timeout 70s php')[0]+'timeout 70s python3 -ISB -'
    if SOURCE=='search':
        cmd=cmd.replace('APP_SHA_PIN',runtime)
    program='"""Read capability flags and optional permitted aggregate. No filesystem changes."""\nimport os,sys,stat,subprocess,json,shutil\nfrom pathlib import Path\nimport base64\n\ndef check():\n    root=Path(\'/var/www/anytoour/data/private\')\n    secure=(root.is_dir() and root.resolve()==root and os.access(root,os.W_OK|os.R_OK|os.X_OK))\n    slot=root/\'max2-minute-v1\'\n    own=secure and root.stat().st_uid==os.geteuid() and not root.stat().st_mode & 0o022\n    d=dict(own_dir=bool(own),private_ready=bool(secure and not root.stat().st_mode & 0o077),\n        new_slot=not (slot.exists() or slot.is_symlink()),php=False,php_crypto=False,\n        run=False,python=False,cron=False,minute_absent=False,\n        space=bool(secure and shutil.disk_usage(root).free>256*1024*1024))\n    try:\n        import sqlite3\n        d[\'python\']=sys.version_info>=(3,10)\n    except ImportError:pass\n    if shutil.which(\'crontab\'):\n        proc=subprocess.run([\'crontab\',\'-l\'],capture_output=True,timeout=8,env={\'LC_ALL\':\'C\',\'PATH\':\'/usr/bin:/bin\'})\n        d[\'cron\']=proc.returncode==0 or (proc.returncode==1 and proc.stderr.startswith(b\'no crontab for \'))\n        d[\'minute_absent\']=d[\'cron\'] and b\'max2-minute-v1\' not in proc.stdout\n        del proc\n    php=[\'php\',\'-d\',\'display_errors=0\',\'-d\',\'log_errors=0\',\'-d\',\'memory_limit=384M\']\n    caps=subprocess.run(php+[\'-r\',"""echo json_encode([PHP_VERSION_ID>=80200 && PHP_INT_SIZE===8 && extension_loaded(\'pdo_mysql\') && extension_loaded(\'mbstring\'),function_exists(\'sodium_crypto_box_seal\'),function_exists(\'proc_open\')]);"""],capture_output=True,timeout=7)\n    if caps.returncode==0:\n        d[\'php\'],d[\'php_crypto\'],d[\'run\']=json.loads(caps.stdout)\n    if \'search\'==\'max\':\n        data=base64.b64decode(\'__PROGRAM_BYTES__\')\n        proc=subprocess.run(php,input=data,capture_output=True,timeout=36)\n        d[\'php_exit\']=min(255,abs(proc.returncode))\n        d[\'verified\']=False\n        if proc.returncode==0 and proc.stdout:\n            r=json.loads(proc.stdout)\n            for k in (\'verified\',\'hotel\',\'confirmed\',\'issued_only\',\'not_issued\',\'outside\',\'ambiguous\'):\n                if k in r and type(r[k]) in (int,bool):d[k]=r[k]\n    else:d[\'classes\']=all(Path(p).is_file() for p in [\'config.php\',\'services/ManagerSentSelectionSnapshot.php\',\'services/ArchiveResearchSemanticExtractor.php\'])\n    return d\n\ntry:\n    print(json.dumps(check()))\nexcept Exception:\n    sys.exit(15)\n'.replace("__PROGRAM_BYTES__",base64.b64encode(program.encode()).decode())
    p=subprocess.run(['ssh',*args,user+'@'+host,cmd],input=program.encode(),capture_output=True,timeout=75)
    if p.returncode!=0 or not p.stdout:
        code='REMOTE_CHECK_FAILED'
        for part,reason in [(b'Permission denied','SSH_DENIED'),(b'not found','MISSING_EXECUTABLE'),(b'No such file','ABSENT_DIRECTORY'),(b'Connection timed out','REMOTE_TIMEOUT')]:
            if part in p.stderr:code=reason
        raise SystemExit(code+' exit '+str(p.returncode))
    obj=json.loads(p.stdout)
    flags=['own_dir','private_ready','new_slot','php','php_crypto','run','python','cron','minute_absent','space']
    allowed=set(flags+(['php_exit','verified','hotel','confirmed','issued_only','not_issued','outside','ambiguous'] if SOURCE=='max' else ['classes']))
    need(set(flags)<=set(obj)<=allowed and all(type(obj[k]) is bool for k in flags),'bad aggregate')
    need(all(type(v) in (bool,int) and 0<=v<=24000 for v in obj.values()),'aggregate bounds')
    if SOURCE=='search':
        need(all(obj.get(k) is True for k in ('own_dir','new_slot','php','php_crypto','run','python','cron','minute_absent','space','classes')), 'Prerequisite unavailable')
        print('ready for processing')
    else:
        print('READINESS '+json.dumps(obj,sort_keys=True))
if __name__=='__main__':
    os.umask(0o077)
    try:
        if sys.argv[1:] == ['admit']: admit()
        elif sys.argv[1:]==['read']:
            with tempfile.TemporaryDirectory(dir=e['RUNNER_TEMP']) as tmp:
                execute(Path(tmp))
        else: raise SystemExit('Unknown phase')
    except Exception:raise SystemExit('Observation failed') from None
