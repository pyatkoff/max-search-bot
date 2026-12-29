"""Install an isolated release with pinned source and read-only production verification."""
import sys, tarfile, tempfile, shutil, hashlib, platform
import io
import secrets
import stat
import time
import json
import logging
import os
from pathlib import Path
import re
import signal
import subprocess
import urllib.error
import urllib.request

ROOT = Path('/var/www/anytoour/data/www/d.anytoour.ru')
class Stop(Exception):
    """Only fixed local error codes may cross this boundary."""


def load_local_config(output):
    from dotenv import dotenv_values
    if Path.cwd() != ROOT or ROOT.resolve() != ROOT:
        raise Stop('EXACT_DIRECTORY_REQUIRED')
    envfile = ROOT / '.env'
    if envfile.is_symlink() or not envfile.is_file() or envfile.stat().st_size > 65536:
        raise Stop('LOCAL_ENV_NOT_CONFIRMED')
    safe_env = {'PATH': '/usr/local/bin:/usr/bin:/bin', 'HOME': os.environ.get('HOME', '/'),
                'GIT_OPTIONAL_LOCKS': '0', 'GIT_TERMINAL_PROMPT': '0',
                'GIT_CONFIG_NOSYSTEM': '1', 'GIT_CONFIG_GLOBAL': '/dev/null'}

    def git(*args):
        process = subprocess.run(['git', '--no-optional-locks', '-c', 'core.fsmonitor=false',
            '-c', 'core.hooksPath=/dev/null', '-C', str(ROOT), *args],
            capture_output=True, text=True, timeout=10, env=safe_env)
        if process.returncode or len(process.stdout) > 4096:
            raise Stop('PROJECT_IDENTITY_CHECK_FAILED')
        return process.stdout.strip()

    if git('rev-parse', '--show-toplevel') != str(ROOT):
        raise Stop('PROJECT_IDENTITY_MISMATCH')
    if git('config', '--get', 'remote.origin.url') not in (
        'git@github.com:pyatkoff/yandex-direct-autopilot.git',
        'https://github.com/pyatkoff/yandex-direct-autopilot.git',
        'https://github.com/pyatkoff/yandex-direct-autopilot'):
        raise Stop('PROJECT_IDENTITY_MISMATCH')
    sha = git('rev-parse', 'HEAD')
    if not re.fullmatch('[0-9a-f]{40}', sha):
        raise Stop('INVALID_INSTALLED_REVISION')
    output['installed_sha'] = sha
    cfg = dotenv_values(envfile, interpolate=False)

    def conf(key, default=''):
        return os.environ.get(key, cfg.get(key, default))

    if str(conf('READ_ONLY')).lower() != 'true':
        raise Stop('READ_ONLY_NOT_TRUE')
    if str(conf('YANDEX_DIRECT_SANDBOX', 'false')).lower() not in ('false', '0'):
        raise Stop('SANDBOX_ENABLED')
    base = ROOT.parents[1] / '.anytour-direct-profiles'
    def private(path, directory=False):
        st = path.lstat()
        if path.resolve() != path or st.st_uid != os.geteuid() or stat.S_IMODE(st.st_mode) != (0o700 if directory else 0o600):
            raise Stop('PROFILE_PERMISSIONS')
        if directory and stat.S_ISDIR(st.st_mode):
            return
        if directory or not stat.S_ISREG(st.st_mode) or st.st_nlink != 1 or st.st_size > 65536:
            raise Stop('PROFILE_FORMAT')
        return json.loads(path.read_bytes())
    private(base, True)
    private(base / 'connect', True)
    ticket = private(base / 'connect' / 'ticket.json')
    login = AUTH_INPUT['login']
    if (not re.fullmatch('[a-zA-Z0-9.-]{3,48}', login) or ticket['login'] != login
            or ticket['client_id'] != conf('YANDEX_CLIENT_ID') or ticket['invite_hash'] != AUTH_INPUT['invite_hash']):
        raise Stop('PROFILE_BINDING_CHANGED')
    label = login.lower().replace('.', '-')
    profile = private(base / (label + '.json'))
    if (profile['connection_id'] != ticket['id'] or profile['YANDEX_CLIENT_ID'] != ticket['client_id']
            or profile['YANDEX_DIRECT_CLIENT_LOGIN'].lower().replace('.', '-') != label
            or profile['expires_at'] <= time.time()):
        raise Stop('UNEXPECTED_PROFILE')
    output['privileges'] = {k:profile.get(k) for k in ('READ_ONLY','user_role','advertiser_edit_grant','ClientId')}
    token = profile['YANDEX_OAUTH_TOKEN']
    if not isinstance(token, str) or not re.fullmatch(r'[!-~]+', token):
        raise Stop('LOCAL_TOKEN_MISSING_OR_INVALID')
    if hashlib.sha256(ticket['client_id'].encode()).hexdigest()!=AUTH_INPUT['app_hash']:
        raise Stop('UNEXPECTED_OAUTH_APPLICATION')
    config=dict(owner=label,owner_id=int(AUTH_INPUT['owner_id']),connection=ticket['id'],
                clients=json.loads(AUTH_INPUT['clients']),target=AUTH_INPUT['expected'],
                target_id=int(AUTH_INPUT['client_id']))
    if (config['owner_id']!=profile['ClientId'] or config['clients'].get(config['target'])!=config['target_id']
            or config['target']==label or config['owner_id']==config['target_id'] or profile['READ_ONLY'] is not False):
        raise Stop('UNEXPECTED_BINDING')
    return config,token


PINS={"app":"0477e91b025fdd8243e2134e61b99514f02c595048f85598b25236f6bf22304b","skills":"303ac561ac52fd16621bdb0a466dd2d9b16bda588e6271ab43e3c29eeaf719d5","runtime":"e227ca6ef484694144133aedb03d9e63b2e4dcc0a5a1a6c979c4b737ee52285d"}

def check(path):
    h=hashlib.sha256()
    for x in sorted(path.rglob('*')):
        if x.is_symlink() or not (x.is_file() or x.is_dir()):
            raise Stop('UNSAFE_FILE')
        if x.is_file():
            h.update(x.relative_to(path).as_posix().encode()+b'\0'+hashlib.sha256(x.read_bytes()).digest())
    if h.hexdigest()!=PINS[path.name]:
        raise Stop('BAD_STOCK_'+path.name.upper()+'_'+h.hexdigest())

MODULES={"bridge.mjs":"7d4cc81caeef3deb4cb30fb71eb44bc8cea3989947e88d8214b496f80f60cab2","server.mjs":"19b836d70e07ff04a1ca3337fdf157fa1d605d9743771579deed7371703b2ffd","direct.py":"639f7a3b6896312b776b8b200cc529b3ec79647f947010868564280d949baadb","inventory.py":"f3dc6c80dc9d41bcebbd72592dc41311e72cc7709d8be4134e127456c4a58b30","broker.py":"e28353590ec043cffa26a23f5c3beef81699aa294343ccec029bf67fc15e787b","plans.py":"a155c7ef1ea55300bbed992e2567779b636eee3cbd783f0f1832ca17af33481a","patch.py":"b2653c1c83eff0448ba800f086e6ab4fa5a4e36d61f720c1e612660da3b8ab80","operator.md":"7d58d39f393db3171bcbd730af1142890d4673f6e8131cdd1c9dfb5e479ebbc5","test_guard.py":"1437a1c357691e57ee3ac9561302168858fc93437772850b4845d8cb01695034","test_inventory.py":"ed96d142d4bcd17bbcb9e6f350588c7349cd824a5c9602fd108d3f7a4591dde3"}
SKILLS=('ohmy-seo-mcp','yandex-direct','direct-operator')


def directory(path):
    if not os.path.lexists(path):
        path.mkdir(mode=0o700)
    st=path.lstat()
    if (path.resolve()!=path or not stat.S_ISDIR(st.st_mode) or st.st_uid!=os.geteuid()
        or st.st_mode & 0o022):
        raise Stop('UNTRUSTED_DESTINATION')
    return path


def private_write(path,data,mode=0o600):
    with path.open('xb') as f:
        f.write(data)
        os.fchmod(f.fileno(),mode)


def unpack(release,raw):
    size=0
    with tarfile.open(fileobj=io.BytesIO(raw), mode='r:gz') as archive:
        for i,m in enumerate(archive):
            size+=m.size
            path=Path(m.name)
            if (i>=7000 or not m.isfile() or path.is_absolute() or path.as_posix()!=m.name
                    or '..' in path.parts or path.parts[0] not in PINS or size>250*1024*1024):
                raise Stop('INVALID_BUNDLE')
            dst=release/path
            dst.parent.mkdir(mode=0o700,parents=True,exist_ok=True)
            with archive.extractfile(m) as src,dst.open('xb') as target:
                shutil.copyfileobj(src,target)
            dst.chmod(0o700 if m.name=='runtime/node' else 0o600)
    for group in PINS:
        check(release/group)
    modules=json.loads(AUTH_INPUT['integration'])
    if set(modules)!=set(MODULES):
        raise Stop('MODULE_SET_CHANGED')
    for name,pin in MODULES.items():
        body=modules[name].encode()
        if hashlib.sha256(body).hexdigest()!=pin:
            raise Stop('MODULE_PIN_FAILED')
        private_write(release/name,body)


def verify_live(release,cfg,raw_token,out):
    sys.path.insert(0,str(release))
    from broker import Operator,run,Closed
    from direct import create,load
    class TestOperator(Operator):
        def request(self,route,body,login=None,**kw):
            if kw.get('write') or (not kw.get('report') and body.get('method')!='get'):
                raise Stop('READS_REQUIRED')
            result=super().request(route,body,login,**kw)
            if isinstance(result[1],dict) and 'error' in result[1]:
                err=result[1]['error']
                out.setdefault('api_errors',[]).append([route,err.get('error_code'),err.get('error_string'),err.get('error_detail')])
            return result
    login=cfg['target']
    account={'client_login':login}
    with tempfile.TemporaryDirectory(dir=release.parent) as temp:
        state=Path(temp)
        create(state/'profile.json',cfg)
        op=TestOperator(state)
        if op.token!=raw_token:
            raise Stop('PROFILE_CHANGED')
        out['stage']='mcp_init'
        tools=run(op,'tools')
        required={'yandex_direct_'+n for n in ('plan_update_campaign','plan_create_campaign','list_campaigns',
                                            'list_clients','get_campaign_details','get_stats')}
        if not required<=set(tools) or any(t.endswith(('_apply','_api','_delete','_resume')) for t in tools):
            raise Stop('UNEXPECTED_TOOLSET')
        out['tools']=tools
        out['stage']='clients'
        clients=run(op,'list_clients',{})
        out['clients']=clients
        if not {cfg['owner'],*cfg['clients']}.issubset({r['login'] for r in clients['accounts']}):
            raise Stop('UNCONFIRMED_CLIENT')
        out['stage']='privilege'
        op.verify(login,True)
        out['grant']=True
        out['stage']='campaigns'
        summary=run(op,'list_campaigns',account)
        out['campaigns']=summary
        if summary['errors'] or not summary['listed'] or summary['distinct']<int(AUTH_INPUT['minimum']):
            raise Stop('INCOMPLETE_INVENTORY')
        ids=[r['id'] for r in summary['rows'] if r['type']=='UNIFIED_CAMPAIGN' and
             r['source']!='reports' and r['state'] not in ('ARCHIVED','CONVERTED')]
        if not ids:
            raise Stop('NO_ELIGIBLE_CAMPAIGNS')
        out['stage']='details'
        details=run(op,'get_campaign_details',dict(account,api_version='v501',ids=ids))
        if not details.get('ok') or set(ids)!={r['Id'] for r in details['data']['result']['Campaigns']}:
            raise Stop('MISSING_SETTINGS')
        out['details']=ids
        out['stage']='stats'
        stats=run(op,'get_stats',dict(account,report_type='CAMPAIGN_PERFORMANCE_REPORT',
                 field_names=['CampaignId','Impressions','Clicks'],date_range_type='LAST_7_DAYS'))
        if not stats.get('ok'):
            raise Stop('STATS_UNCONFIRMED')
        out['stats_rows']=len(stats['rows'])
        out['stage']='previews'
        out['previews']=[]
        for cid in [None]+ids[:10]:
            extra={} if cid is None else dict(campaign_id=cid)
            method='add' if cid is None else 'update'
            tool='plan_create_campaign' if cid is None else 'plan_update_campaign'
            plan=run(op,tool,dict(account,name='Local check '+secrets.token_hex(6),**extra))
            if (plan.get('preview') is not True or plan.get('sent') is not False or plan['client_login']!=login
                    or plan['body']['method']!=method or plan['body']['params']['Campaigns'][0].get('Id')!=cid
                    or not (state/(plan['plan_sha256']+'.plan')).is_file()):
                raise Stop('PLAN_NOT_CONFIRMED')
            out['previews'].append([method,cid])
        out['stage']='boundaries'
        try:
            run(op,'plan_create_campaign',dict(client_login=cfg['owner'],name='Denied test'))
        except Closed as ex:
            if str(ex)!='WRITE_OUTSIDE_TARGET':
                raise Stop('WRONG_REJECTION')
            out['other_login_rejected']=True
        else:
            raise Stop('BOUNDARY_FAILED')
        out['calls']=op.counts
        if op.counts.get('write') or list(state.glob('*.sent')):
            raise Stop('NOT_PREVIEW')
        create(release.parent/'state/profile.json',load(state/'profile.json'))


def install(cfg,token,raw,out):
    home=ROOT.parents[1]
    if (Path.home()!=home or home.resolve()!=home or home.stat().st_uid!=os.geteuid() or home.stat().st_mode & 0o022
            or os.geteuid()==0 or platform.machine()!='x86_64' or shutil.disk_usage(home).free<700*1024*1024):
        raise Stop('HOST_MISMATCH')
    local=directory(home/'.local')
    store=directory(local/'share')
    dest=store/'ohmy-seo-direct'
    cli=directory(local/'bin')/'ohmy-direct'
    links=directory(directory(home/'.agents')/'skills')
    if any(os.path.lexists(p) for p in (dest,cli,*(links/n for n in SKILLS))):
        raise Stop('CHECK_PRIOR_INSTALLATION')
    safe={'PATH':'/usr/bin:/bin','HOME':str(home),'LANG':'C.UTF-8','TZ':'Europe/Moscow'}
    def run(argv,cwd,data=None):
        p=subprocess.run(argv,cwd=cwd,env=safe,capture_output=True,timeout=60,input=data)
        if p.returncode:
            out['exit']=p.returncode
            raise Stop('LOCAL_COMMAND_FAILED')
        return p.stdout
    with tempfile.TemporaryDirectory(dir=store) as tmp:
        stage=directory(Path(tmp)/'staged')
        release=directory(stage/'release')
        directory(stage/'state')
        out['stage']='package'
        unpack(release,raw)
        out['stage']='configure'
        run(['/usr/bin/python3','-I','-B',release/'patch.py',release/'app'],release)
        out['node']=run([release/'runtime/node','-v'],release).decode().strip()
        private=directory(release/'skills/direct-operator')
        guide=(release/'operator.md').read_text().replace('_OWNER_',cfg['owner']).replace('_TARGET_ID_',str(cfg['target_id'])).replace('_TARGET_',cfg['target'])
        private_write(private/'SKILL.md',guide.encode())
        out['articles']=len(list((release/'skills/yandex-direct/docs').rglob('*.md')))
        if out['articles']!=509:
            raise Stop('REFERENCE_INCOMPLETE')
        out['stage']='tests'
        run(['/usr/bin/python3','-I','-B','-c','import sys,unittest;sys.path.insert(0,sys.argv[1]);unittest.main(module=None,argv=["suite","test_guard","test_inventory"])',str(release)],release)
        out['tests_passed']=True
        verify_live(release,cfg,token,out)
        out['stage']='activate'
        entry=f'#!/bin/sh\nexec /usr/bin/python3 -I -B "{dest}/release/broker.py" "$@"\n'
        starter=Path(tmp)/'launcher'
        private_write(starter,entry.encode(),0o700)
        files={str(f.relative_to(release)):hashlib.sha256(f.read_bytes()).hexdigest()
               for f in release.rglob('*') if f.is_file()}
        private_write(stage/'installed.json',json.dumps({'upstream':PINS,'sources':MODULES,'release':files,
                      'launcher':hashlib.sha256(entry.encode()).hexdigest()},sort_keys=True).encode())
        created=[]
        if os.path.lexists(dest):
            raise Stop('DESTINATION_CHANGED')
        stage.rename(dest)
        try:
            for n in SKILLS:
                (links/n).symlink_to(dest/'release/skills'/n,target_is_directory=True)
                created.append(links/n)
                if not (links/n/'SKILL.md').is_file():
                    raise Stop('INVALID_LINK')
            os.link(starter,cli)
            created.append(cli)
            if json.loads(run([cli,'tools'],home))!=out['tools']:
                raise Stop('CLI_TOOLS_CHANGED')
            out['stage']='installed_readback'
            current=json.loads(run([cli,'get_campaign_details'],home,json.dumps(dict(client_login=cfg['target'],
                               ids=out['details'],api_version='v501')).encode()))
            if not current.get('ok') or set(out['details'])!={r['Id'] for r in current['data']['result']['Campaigns']}:
                raise Stop('FINAL_READ_FAILED')
            if list((dest/'state').glob('*.plan')) or list((dest/'state').glob('*.sent')):
                raise Stop('UNEXPECTED_STATE')
            out['skills']=list(SKILLS)
            out['status']='installed'
            out['stage']='verified'
        except BaseException:
            for p in reversed(created):
                p.unlink()
            dest.rename(stage)
            raise


def main():
    os.umask(0o077)
    logging.disable(logging.CRITICAL)
    out={'selector':AUTH_INPUT.get('selector'),'stage':'binding','status':'not_installed'}
    token=None
    try:
        raw=sys.stdin.buffer.read(100*1024*1024)
        cfg,token=load_local_config(out)
        install(cfg,token,raw,out)
    except Stop as exc:
        out['error']=str(exc)
    except Exception as exc:
        msg=str(exc)
        out['error']=msg if type(exc).__name__=='Closed' and re.fullmatch('[A-Z0-9_]{1,70}',msg) else type(exc).__name__
        import traceback
        out['where']=[(Path(t.filename).name,t.lineno) for t in traceback.extract_tb(exc.__traceback__)[-4:]]
    encoded=json.dumps(out,ensure_ascii=True,allow_nan=False)
    if token and token in encoded:
        encoded=json.dumps({'selector':out['selector'],'status':'output_blocked'})
    print(encoded)


if __name__=='__main__':
    main()
