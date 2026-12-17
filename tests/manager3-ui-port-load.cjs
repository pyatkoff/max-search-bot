'use strict';
// Reproduce the load order on #2108. No config, session start or data access.
const {spawnSync}=require('node:child_process');
const fs=require('node:fs'),path=require('node:path'),os=require('node:os');
const assert=require('node:assert/strict');
const root=path.resolve(__dirname,'..');
const dir=fs.mkdtempSync(path.join(os.tmpdir(),'m3-ui-port-'));
try{
  for(const name of ['Manager3ReadHttp.php','Manager3ReadPortV1.php','Manager3ReadV1.php'])
    fs.copyFileSync(path.join(root,'services',name),path.join(dir,name));
  const check=(host,http)=>spawnSync('php',['-d','allow_url_fopen=0','-d','display_errors=stderr','-r',
    'require_once $argv[1]; require_once $argv[2]; echo "loaded";',host,http],
    {cwd:root,env:{PATH:process.env.PATH},encoding:'utf8',timeout:8000});
  for(const host of ['services/Manager3ReadPortV1.php','services/Manager3ReadApp.php']){
    const local=check(host,'services/Manager3ReadHttp.php');
    assert.equal(local.status,0,local.stderr);
    assert.equal(local.stdout,'loaded');
    const copy=check(host,path.join(dir,'Manager3ReadHttp.php'));
    console.log(host,'bundled',local.status,'direct copy',copy.status,copy.stderr.split('\n')[0].replaceAll(dir,'<fixture>'));
    assert.notEqual(copy.status,0);
    assert.match(copy.stderr,/Cannot (?:re)?declare interface Manager3ReadPortV1/i);
  }
}finally{fs.rmSync(dir,{recursive:true,force:true});}
