'use strict';
// Separate process. No network, server channel, real event or credentials.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const R=require('../tools/deployment_release');
const A=require('../tools/manager3_app_admission');
const proc=require('node:child_process');
const dir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'m3-step-'));
const decision={publisher:{run_id:'101',base:'b'.repeat(40)}};
const pin={schema:'synthetic'};
const env={RUNNER_TEMP:dir,GITHUB_EVENT_PATH:dir+'/event',GITHUB_OUTPUT:dir+'/output',
  GITHUB_JOB:'manager3-interface',GITHUB_SHA:decision.publisher.base,GITHUB_RUN_ID:'101',
  PREPARED_BINDING:R.digest({decision,pin}),GITHUB_TOKEN:'fixture'};
const path=dir+'/manager3-admission.json';
let opens=0, builds=0, reads=0;
A.authorize=async()=>{
  if(++reads===1) throw new R.Refusal('transport_failed');
  return decision;
};
proc.execFileSync=(cmd,args,options)=>{
  builds++;
  assert.equal(args.at(-1),'build');
  assert.deepEqual(JSON.parse(options.input),decision);
  return Buffer.from(JSON.stringify({pin})+'\nfixture');
};
proc.spawn=()=>{opens++;throw new Error('transport stub reached');};
const {command}=require('../tools/manager3_app_publish');
(async()=>{
  fs.writeFileSync(env.GITHUB_EVENT_PATH,'{"inputs":{"action":"retire"}}');
  await assert.rejects(command('admit',env),{code:'transport_failed'});
  assert(!fs.existsSync(path)&&!fs.existsSync(env.GITHUB_OUTPUT));
  await assert.rejects(command('publish',env));
  await command('admit',env);
  assert.equal(fs.statSync(path).mode&0o777,0o600);
  assert.equal(fs.readFileSync(env.GITHUB_OUTPUT,'utf8'),'decision_sha256='+R.digest(decision)+'\n');
  env.ADMISSION_SHA256=R.digest(decision);
  await assert.rejects(command('admit',env),{code:'EEXIST'});
  for(const key of ['ADMISSION_SHA256','GITHUB_RUN_ID','GITHUB_SHA']){
    await assert.rejects(command('publish',{...env,[key]:'changed'}),{code:'manager3_admission_changed'});
  }
  fs.writeFileSync(path,R.wire({...decision,foreign:true}));
  await assert.rejects(command('publish',env),{code:'manager3_admission_changed'});
  fs.writeFileSync(path,R.wire(decision));
  assert.equal(builds,0);
  await assert.rejects(command('publish',{...env,PREPARED_BINDING:'a'.repeat(64)}),
    {code:'manager3_preparation_changed'});
  assert.equal(opens,0);
  await assert.rejects(command('publish',env),/transport stub reached/);
  assert.deepEqual([reads,builds,opens],[3,2,1]);
  console.log('PASS authorization failure, stale or altered local decision, binding and offline transport stub');
})().finally(()=>fs.rmSync(dir,{recursive:true,force:true})).catch(e=>{console.error(e);process.exitCode=1;});
