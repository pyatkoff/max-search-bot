"""Reconcile authorized analytics client metadata with the installed Direct account registry."""
import sys, hashlib, urllib.parse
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
    metrika=conf('YANDEX_OAUTH_TOKEN')
    if not isinstance(metrika,str) or not re.fullmatch(r'[!-~]{1,8192}',metrika) or metrika==token:
        raise Stop('SEPARATE_READ_PROFILE_REQUIRED')
    return config,token,metrika


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs):
        return None


def candidates(metrika,out):
    http=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect())
    def request(method,query):
        if method not in ('counters','clients'):
            raise Stop('INVALID_METADATA_METHOD')
        url='https://api-metrika.yandex.net/management/v1/'+method+'?'+urllib.parse.urlencode(query,safe=',')
        req=urllib.request.Request(url,method='GET',headers={'Authorization':'OAuth '+metrika,'Accept':'application/json'})
        try:
            with http.open(req,timeout=25) as resp:
                data=resp.read(16*1024*1024)
        except urllib.error.HTTPError as ex:
            raise Stop('METRIKA_'+method.upper()+'_'+str(ex.code)) from None
        except OSError:
            raise Stop('METRIKA_UNAVAILABLE') from None
        if metrika.encode() in data:
            raise Stop('BAD_RESPONSE')
        result=json.loads(data)
        if not isinstance(result.get(method),list):
            raise Stop('UNEXPECTED_METADATA')
        return result
    ids=set()
    for page in range(10):
        data=request('counters',{'per_page':1000,'offset':page*1000+1})
        for row in data['counters']:
            if str(row.get('id','')).isdecimal():
                ids.add(int(row['id']))
        if len(data['counters'])<1000 or len(ids)>=data.get('rows',10**6):
            break
    out['counters_checked']=len(ids)
    found={}
    counters=sorted(ids)
    for i in range(0,len(ids),20):
        data=request('clients',{'counters':','.join(map(str,counters[i:i+20]))})
        for row in data['clients']:
            login=row.get('chief_login','')
            if (isinstance(login,str) and re.fullmatch(r'[a-zA-Z0-9][a-zA-Z0-9_.-]{1,62}',login)
                    and str(row.get('id','')).isdecimal()):
                found[login.lower().replace('.','-')]=int(row['id'])
    out['distinct_candidates']=len(found)
    return found


def verify_files(root,cli,cfg):
    if (root.resolve()!=root or cli.resolve()!=cli or root.stat().st_uid!=os.geteuid()
        or root.stat().st_mode & 0o077 or cli.stat().st_uid!=os.geteuid() or cli.stat().st_mode & 0o077):
        raise Stop('CHECK_FILE_PERMISSIONS')
    info=json.loads((root/'installed.json').read_bytes())
    if (hashlib.sha256(cli.read_bytes()).hexdigest()!=info['launcher'] or
            info['sources']!={"bridge.mjs":"7d4cc81caeef3deb4cb30fb71eb44bc8cea3989947e88d8214b496f80f60cab2","server.mjs":"19b836d70e07ff04a1ca3337fdf157fa1d605d9743771579deed7371703b2ffd","direct.py":"639f7a3b6896312b776b8b200cc529b3ec79647f947010868564280d949baadb","inventory.py":"f3dc6c80dc9d41bcebbd72592dc41311e72cc7709d8be4134e127456c4a58b30","broker.py":"e28353590ec043cffa26a23f5c3beef81699aa294343ccec029bf67fc15e787b","plans.py":"a155c7ef1ea55300bbed992e2567779b636eee3cbd783f0f1832ca17af33481a","patch.py":"b2653c1c83eff0448ba800f086e6ab4fa5a4e36d61f720c1e612660da3b8ab80","operator.md":"7d58d39f393db3171bcbd730af1142890d4673f6e8131cdd1c9dfb5e479ebbc5","test_guard.py":"1437a1c357691e57ee3ac9561302168858fc93437772850b4845d8cb01695034","test_inventory.py":"ed96d142d4bcd17bbcb9e6f350588c7349cd824a5c9602fd108d3f7a4591dde3"}):
        raise Stop('VERIFY_LOCAL_ADAPTER')
    release=root/'release'
    if any(p.is_symlink() for p in release.rglob('*')):
        raise Stop('UNEXPECTED_LINK')
    tree={p.relative_to(release).as_posix():hashlib.sha256(p.read_bytes()).hexdigest()
          for p in release.rglob('*') if p.is_file()}
    if tree!=info['release']:
        raise Stop('RELEASE_CHANGED')
    current=json.loads((root/'state/profile.json').read_bytes())
    if any(cfg[k]!=current[k] for k in ('owner','owner_id','target','target_id','connection')):
        raise Stop('REGISTRY_CHANGED')
    if any(current['clients'].get(k)!=v for k,v in cfg['clients'].items()):
        raise Stop('CLIENT_ID_CHANGED')
    return current


def run(cfg,token,metrika,out):
    home=ROOT.parents[1]
    root=home/'.local/share/ohmy-seo-direct'
    cli=home/'.local/bin/ohmy-direct'
    cfg=verify_files(root,cli,cfg)
    out['verified_installation']=True
    env={'LANG':'C.UTF-8','PATH':'/usr/bin:/bin','HOME':str(home),'TZ':'Europe/Moscow'}
    def read(tool,args):
        if tool not in ('list_clients','list_campaigns'):
            raise Stop('READS_REQUIRED')
        p=subprocess.run([cli,tool],input=json.dumps(args).encode(),capture_output=True,timeout=170,cwd=home,env=env)
        if p.returncode!=0 or any(x.encode() in p.stdout for x in (token,metrika)):
            raise Stop('COMMAND_FAILED')
        return json.loads(p.stdout)
    out['stage']='candidate_metadata'
    metadata=out['metadata']={}
    try:
        logins=candidates(metrika,metadata)
    except Stop as ex:
        metadata['error']=str(ex)
        logins={}
    except Exception as ex:
        metadata['error']=type(ex).__name__
        logins={}
    out['stage']='validate'
    fresh=sorted(set(logins)-set(cfg['clients'])-{cfg['owner']})
    metadata['previously_unknown']=len(fresh)
    extras=[]
    if fresh:
        sys.path.insert(0,str(root/'release'))
        from direct import Direct
        direct=Direct(root/'state')
        if direct.token!=token:
            raise Stop('PROFILE_CHANGED')
        direct.verify(cfg['owner'])
        for label in fresh[:100]:
            r=direct.get('clients',{'FieldNames':['Login','ClientId']},label)
            rows=r.get('result',{}).get('Clients') or []
            if len(rows)==1 and rows[0]['Login']==label and int(rows[0]['ClientId'])==logins[label]:
                extras.append(label)
        metadata['checked']=min(len(fresh),100)
    metadata['matched']=len(extras)
    out['stage']='registry'
    for i in range(0,len(extras),50):
        read('list_clients',{'additional_logins':extras[i:i+50]})
    clients=read('list_clients',{})
    out['clients']=clients
    out['added']=[row['login'] for row in clients['accounts'] if row['login'] in extras]
    out['stage']='inventory'
    inventory=out['inventory']={}
    for row in sorted(clients['accounts'],key=lambda x:x['login']!=cfg['target']):
        login=row['login']
        try:
            result=read('list_campaigns',{'client_login':login})
            inventory[login]={k:result[k] for k in ('listed','distinct','report_only','report_rows','errors')}
            if login==cfg['target']:
                out['campaigns']=[{k:row[k] for k in ('id','name','type','status','state','source')}
                                  for row in result['rows']]
        except Exception as ex:
            inventory[login]={'failure':type(ex).__name__}
    out['stage']='verified'
    out['status']='complete'


def main():
    os.umask(0o077)
    logging.disable(logging.CRITICAL)
    out={'selector':AUTH_INPUT.get('selector'),'stage':'binding','status':'partial'}
    token=metrika=None
    try:
        cfg,token,metrika=load_local_config(out)
        run(cfg,token,metrika,out)
    except Stop as exc:
        out['error']=str(exc)
    except Exception as exc:
        out['error']=type(exc).__name__
    raw=json.dumps(out,ensure_ascii=True,allow_nan=False)
    if any(t and t in raw for t in (token,metrika)):
        raw=json.dumps({'selector':out['selector'],'status':'output_blocked'})
    print(raw)


if __name__=='__main__':
    main()
