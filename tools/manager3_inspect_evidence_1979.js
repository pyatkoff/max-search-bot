'use strict';
// Read-only admission of exactly one post-failure observation. Never resumes Deploy.
const fs=require('node:fs'),R=require('./deployment_release'),A=require('./manager3_app_admission');
const {origin}=require('./manager3_inspect_origin_1979');
const check=R.requireValue;
const candidate='31f34c0aaa5ae2af721e3f2be20b6566c818b716',installed='062dd3d69ff41eb5542fe20ab0e7abae90cfe376';
const failed=50434122377;
const required={
  installed,candidate,tracked_clean:true,writer_preserved:true,exact_inputs:true,
  journal_stable:true,pending:false,transfer_file_absent:true,database_queried:false,
  guard_contract_rejected:true,perform_actions:false,
  contract_sha256:'9e6a41774fec172a4080919fb87f0be2108f436936d78da7ca54a2783ae6b2c7',
  changes_sha256:'e5ddc5438725ba7cd260d4369a6b527777dda06e0f8653be8cd8bfb2aef9a96c',
  migrations_sha256:'01f4bfb135f256302879080fca16ce82720ff3fb344f47e9145ae37e43a4ff0e'
};
const hashes=['writer_sha256',...['ui','server'].flatMap(k=>['version','journal','packages'].map(x=>k+'_'+x+'_sha256'))];
function verify(bytes){
  check(bytes.length<4096,'invalid_size');
  const obj=R.parseJson(bytes);
  check(bytes.toString('utf8')===R.wire(obj)&&R.keys(obj,[...Object.keys(required),...hashes,
    'ui_active','server_active','guard_active_conflict']),'invalid_format');
  for(const [k,v] of Object.entries(required))check(obj[k]===v,'unexpected_state');
  for(const key of hashes)check(typeof obj[key]==='string'&&/^[a-f0-9]{64}$/.test(obj[key]),'invalid_digest');
  for(const field of ['ui_active','server_active'])check(typeof obj[field]==='boolean','invalid_state');
  check(obj.guard_active_conflict===(obj.ui_active||obj.server_active),'inconsistent_conflict');
  return obj;
}
async function evidence(api){
  const get=path=>api('GET',R.API_ROOT+path);
  const lease=await get('/issues/comments/6930365076');
  check(lease.user?.id===A.OWNER&&lease.body==='PR1979: выпуск занят'&&lease.updated_at==='2026-12-19T02:51:12Z','changed_lease');
  const pr=await get('/pulls/1979');
  check(pr.merged===true&&pr.merge_commit_sha===candidate&&pr.base.ref==='main'&&
        pr.head.sha==='359d7b7d5119e21f3bdb4e918429646f90375cf4','invalid_merge');
  const run=await get('/actions/runs/'+failed);
  R.runIdentity(run,{id:failed,attempt:1,head:candidate,workflow:R.PREFIX+'deploy.yml',event:'push',
    branch:'main',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.actor.id===A.OWNER&&
    run.triggering_actor.id===A.OWNER,'invalid_owner');
  const jobs=R.boundedList(await get('/actions/runs/'+failed+'/attempts/1/jobs?per_page=100'),'jobs','invalid_inventory');
  const projection=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  check(R.digest(projection)==='343e19fabefae0fb64ccacbac83f72274610cbc139dffdaa87d4d1b88f71938d','changed_failure');
  check(R.boundedList(await get('/actions/runs/'+failed+'/artifacts?per_page=100'),'artifacts','invalid_inventory').length===0,
    'changed_artifacts');
  const deployments=R.boundedList(await get('/actions/runs?head_sha='+candidate+'&per_page=100'),
    'workflow_runs','invalid_inventory').filter(r=>r.path===run.path);
  check(deployments.length===1 && deployments[0].id===failed&&deployments[0].run_attempt===1,'changed_deployment');
  check((await get('/git/ref/heads/main')).object.sha===candidate,'changed_main');
}
if(require.main===module)(async()=>{
  check(process.argv.length===3,'arguments');
  if(process.argv[2]==='verify'){
    const value=verify(fs.readFileSync(process.env.RUNNER_TEMP+'/manager3-read.json'));
    console.log(R.wire(value).trim());return;
  }
  check(process.argv[2]==='authorize','arguments');
  const env=process.env,api=R.makeReadApi(env.GITHUB_TOKEN);
  const req={env,api,event:R.readJson(env.GITHUB_EVENT_PATH),workflow:A.ROUTE,job:'inspect-1979'};
  const initial=await origin(req);
  await evidence(api);
  check(R.same(initial,await origin(req)),'changed_caller');
})().catch(err=>{console.error('Observation stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
module.exports={verify,evidence,required,hashes};
