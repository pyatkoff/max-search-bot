"""Update the verified local inventory adapter. Only reads are sent to Direct."""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tempfile

ORIGINAL = {"bridge.mjs":"7d4cc81caeef3deb4cb30fb71eb44bc8cea3989947e88d8214b496f80f60cab2","server.mjs":"19b836d70e07ff04a1ca3337fdf157fa1d605d9743771579deed7371703b2ffd","direct.py":"639f7a3b6896312b776b8b200cc529b3ec79647f947010868564280d949baadb","inventory.py":"f3dc6c80dc9d41bcebbd72592dc41311e72cc7709d8be4134e127456c4a58b30","broker.py":"e28353590ec043cffa26a23f5c3beef81699aa294343ccec029bf67fc15e787b","plans.py":"a155c7ef1ea55300bbed992e2567779b636eee3cbd783f0f1832ca17af33481a","patch.py":"b2653c1c83eff0448ba800f086e6ab4fa5a4e36d61f720c1e612660da3b8ab80","operator.md":"7d58d39f393db3171bcbd730af1142890d4673f6e8131cdd1c9dfb5e479ebbc5","test_guard.py":"1437a1c357691e57ee3ac9561302168858fc93437772850b4845d8cb01695034","test_inventory.py":"ed96d142d4bcd17bbcb9e6f350588c7349cd824a5c9602fd108d3f7a4591dde3"}
REVISIONS = {"inventory.py":"8598ade97333337bc72e025e4309594bf73061ac354cc3feb32a67235512b37d","test_inventory.py":"2c454f04b05f6101a4a6f82f4ce8fd636f815e8d4483fd7d5417f2ea6a359539","server.mjs":"db79950ff3472a7f3fa2d727da3479a8d297d4f1b566a76ff59ff02e653f47a7","operator.md":"f9d174fe4f96e72b07e07b25af038551e5383d85e3bbeda7d1174bb708d8b3dd","format-notes.json":"db9d548ce1d21b03520b9eed8b54afaeaec0459bf26918bacf8bcf3e3ca36742"}
ROOT = Path('/var/www/anytoour/data/www/d.anytoour.ru')

class Stop(Exception):
    pass


def require(condition,reason):
    if not condition:
        raise Stop(reason)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def trusted(path,isdir=False):
    st=path.lstat()
    require(path.resolve()==path and st.st_uid==os.geteuid() and st.st_mode & 0o077==0
        and (stat.S_ISDIR(st.st_mode) if isdir else stat.S_ISREG(st.st_mode)), 'UNSAFE_PATH')
    return path


def verify(home,root,entry):
    require(home==ROOT.parents[1] and home.resolve()==home and Path.cwd()==ROOT and
            os.geteuid()!=0 and home.stat().st_uid==os.geteuid(),'WRONG_ENDPOINT')
    trusted(root,True)
    release=trusted(root/'release',True)
    state=trusted(root/'state',True)
    manifest=trusted(root/'installed.json').read_bytes()
    info=json.loads(manifest)
    require(digest(trusted(entry).read_bytes())==info['launcher'] and info['sources']==ORIGINAL,'WRONG_RELEASE')
    tree={}
    for path in release.rglob('*'):
        require(not path.is_symlink(),'UNEXPECTED_LINK')
        if path.is_file():
            tree[path.relative_to(release).as_posix()]=digest(path.read_bytes())
    require(tree==info['release'],'CHECK_LOCAL_MODIFICATIONS')
    cfg=json.loads(trusted(state/'profile.json').read_bytes())
    require(all(str(cfg[k])==AUTH_INPUT[k] for k in ('owner','owner_id','target','target_id')) and
            cfg['clients'][cfg['target']]==cfg['target_id'],'DIFFERENT_PROFILE')
    return cfg,manifest


def replace(path,source):
    with tempfile.NamedTemporaryFile(dir=path.parent,delete=False) as f:
        f.write(source)
        f.flush()
        os.fsync(f.fileno())
    os.replace(f.name,path)


def install(out):
    home=Path.home()
    root=home/'.local/share/ohmy-seo-direct'
    cli=home/'.local/bin/ohmy-direct'
    cfg,original_manifest=verify(home,root,cli)
    old=root/'release'
    env={'LANG':'C.UTF-8','PATH':'/usr/bin:/bin','HOME':str(home),'TZ':'Europe/Moscow'}
    def run(argv,request=None):
        data=json.dumps(request).encode() if request is not None else b''
        p=subprocess.run(argv,cwd=home,capture_output=True,env=env,input=data,timeout=185)
        require(not p.returncode,'COMMAND_FAILED')
        if request is not None:
            return json.loads(p.stdout)

    files={k:v.encode() for k,v in json.loads(AUTH_INPUT['release']).items()}
    require({k:digest(v) for k,v in files.items()}==REVISIONS,'BAD_INPUT')
    note=json.loads(files['format-notes.json'])
    require(note['client_id']==cfg['target_id'] and note['login']==cfg['target'],'LABEL_SCOPE')
    expected=set(note['owner_confirmed_wizard_ids'])
    require(expected and all(type(cid) is int and cid>0 for cid in expected),'INVALID_LABELS')
    files['app/server.mjs']=files['server.mjs']
    guide=files['operator.md'].decode().replace('_OWNER_',cfg['owner'])
    guide=guide.replace('_TARGET_ID_',str(cfg['target_id'])).replace('_TARGET_',cfg['target'])
    files['skills/direct-operator/SKILL.md']=guide.encode()
    out['stage']='staging'
    with tempfile.TemporaryDirectory(dir=root) as folder:
        stage=Path(folder)
        release=stage/'release'
        shutil.copytree(old,release)
        (stage/'state').mkdir(mode=0o700)
        replace(stage/'state/profile.json',json.dumps(cfg).encode())
        info=json.loads(original_manifest)
        info['sources'].update(REVISIONS)
        previous={}
        for name,value in files.items():
            dest=old/name
            if name=='format-notes.json':
                require(not os.path.lexists(dest),'LABELS_ALREADY_EXIST')
                previous[name]=None
            else:
                previous[name]=trusted(dest).read_bytes()
                require(digest(previous[name])==info['release'][name],'REVISION_MISMATCH')
            replace(release/name,value)
            info['release'][name]=digest(value)
        manifest=json.dumps(info,sort_keys=True).encode()
        out['stage']='tests'
        py=['/usr/bin/python3','-I','-B']
        run(py+['-c','import sys,unittest;sys.path.insert(0,sys.argv[1]);unittest.main(module=None,argv=["suite","test_guard","test_inventory"])',release])
        out['unit_tests']=True
        out['stage']='managed_accounts'
        clients=run(py+[release/'broker.py','list_clients'],{})
        require(clients.get('agency_query')=='not_applicable' and clients['agency_error'] is None and
                clients['owner']['type']=='CLIENT' and not clients['errors'],'CLIENT_CHECK_FAILED')
        known={x['login']:x['id'] for x in clients['accounts']}
        require(known.get(cfg['owner'])==cfg['owner_id'] and
                all(known.get(k)==v for k,v in cfg['clients'].items()),'MISSING_CLIENTS')
        out['accounts']=[{k:x[k] for k in ('login','name','type','id')} for x in clients['accounts']]
        out['agency_query']=clients['agency_query']
        out['stage']='preflight'
        args={'client_login':cfg['target']}
        def check_inventory(cmd):
            data=run(cmd+['list_campaigns'],args)
            require(not data['errors'],'INCOMPLETE_INVENTORY')
            labels={x['id'] for x in data['rows'] if x['format']=='CAMPAIGN_WIZARD' and x['format_source']=='owner_confirmed'}
            require(expected==labels,'LABELS_NOT_VERIFIED')
            return [{k:x[k] for k in ('id','name','type','format','format_source','source','status','state')}
                    for x in data['rows']]
        preview=check_inventory(py+[release/'broker.py'])
        out['stage']='promotion'
        require((root/'installed.json').read_bytes()==original_manifest,'VERSION_DRIFT')
        done=[]
        try:
            for name,value in files.items():
                dest=old/name
                require((not os.path.lexists(dest)) if previous[name] is None else
                        trusted(dest).read_bytes()==previous[name],'CONCURRENT_CHANGE')
                replace(dest,value)
                done.append(name)
            replace(root/'installed.json',manifest)
            out['stage']='postcheck'
            rows=check_inventory([cli])
            require({r['id'] for r in preview}=={r['id'] for r in rows},'INVENTORY_DRIFT')
            live=run([cli,'list_clients'],{})
            require(live.get('agency_query')=='not_applicable' and live['accounts']==clients['accounts']
                    and not live['errors'],'POSTCHECK_CLIENTS')
            require(all(digest(trusted(old/k).read_bytes())==info['release'][k] for k in files),'INSTALL_HASH')
            require((home/'.agents/skills/direct-operator/SKILL.md').read_bytes()==guide.encode(),'SKILL_NOT_ACTIVE')
            out['rows']=rows
        except BaseException:
            for name in reversed(done):
                dest=old/name
                if dest.read_bytes()==files[name]:
                    if previous[name] is None:
                        dest.unlink()
                    else:
                        replace(dest,previous[name])
            if (root/'installed.json').read_bytes()==manifest:
                replace(root/'installed.json',original_manifest)
            out['rolled_back']=True
            raise
        out['stage']='verified'
        out['status']='installed'


def main():
    os.umask(0o077)
    out={'selector':AUTH_INPUT['selector'],'stage':'verification','status':'not_installed'}
    try:
        # A separate lock on the private installation directory, no lock file.
        root=trusted(Path.home()/'.local/share/ohmy-seo-direct',True)
        fd=os.open(root,os.O_DIRECTORY|os.O_RDONLY)
        try:
            fcntl.flock(fd,fcntl.LOCK_EX|fcntl.LOCK_NB)
            install(out)
        finally:
            os.close(fd)
    except Stop as exc:
        out['error']=str(exc)
    except Exception as exc:
        out['error']=type(exc).__name__
        import traceback
        out['where']=[(Path(t.filename).name,t.lineno) for t in traceback.extract_tb(exc.__traceback__)[-3:]]
    print(json.dumps(out,ensure_ascii=True,allow_nan=False))


if __name__=='__main__':
    main()
