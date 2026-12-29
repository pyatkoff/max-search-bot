'use strict';
// Read-only supervisor availability. No public listener, durable install, production session or APP lease change.
const R=require('./deployment_release'),A=require('./manager3_app_admission');
const H=require('./manager3_app_history'),O=require('./manager3_operation_state');
const check=R.requireValue;
const base='1a4b40cb3fc9ac1eb4b281afd5fedabb21345968';
const ui='dade204fc3be1c9586c5451d00eb93f5f6c2c6ef72c4d32bee7aceadb34ff516-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd';
const server='9304e34ccee2731dd1e4ff035297d3e783fe6d11e9a4900cc7b3e80fe34a603e-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd';
const digest='0e30e8a7dab245eccf7b07b9d22928cc4214aceab32c1e00ece5ba08153a5249';
const keys=['runtime_owned', 'user_manager', 'linger_known', 'linger', 'persistent_candidate'];
function report(text) {
  const value=R.parseJson(text);
  const c=value.capabilities;
  check(R.same(value,{schema:'anytour.manager3-inspect-supervisor.v1',phase:'observed',app:base,ui,server,
    perform_actions:false,capabilities:value.capabilities})&&R.keys(value.capabilities,keys)&&
    keys.every(k=>typeof c[k]==='boolean')&&(!c.user_manager||c.runtime_owned)&&(!c.linger||c.linger_known)&&
    c.persistent_candidate===(c.user_manager&&c.linger)&&R.wire(value)===text,'invalid_runtime_report');
  return value;
}
async function evidence(api,env,pr,head) {
  const get=path=>api('GET',R.API_ROOT+path);
  const location=await R.readRecord(api);
  check(location.record_digest===digest&&location.record.sha===base&&
    (await R.resolveCurrent(api,{sha:base},location)).ready,'runtime_base');
  const current=await H.readRuns(get,'/actions/runs?head_sha='+base+'&event=workflow_dispatch','runtime_list');
  const runs=current.filter(r=>r.path===A.ROUTE);
  const archive=async()=>(await get('/git/ref/heads/manager3-receipts')).object.sha;
  const tip=await archive();
  check(R.sha(tip)&&runs.length===2&&new Set(runs.map(r=>r.id)).size===2,'runtime_history');
  const pair={};
  for(const run of runs) {
    const original=await H.evidence(api,run,'publish');
    const {proof,ref}=original;
    const php=proof.publisher.server===true;
    const role=php?'php':'ui',version=php?server:ui,count=php?2:8;
    const [number,source,merge]=php?
      [2137,'9eb7473b0c942556fc2f7bb102f359d3415ec10d','7b20e344606873fa03190316afcc3fd8dae51880']:
      [2136,'92485990563f64ef553024035de2ee51ae2098cc','3dabe992bb5d8ec9cccd85ca791f002a704bed48'];
    check(!pair[role]&&R.positive(run.id)&&proof.publisher.pr===number
      &&proof.publisher.base===base&&proof.publisher.source===source&&proof.publisher.merge===merge
      &&proof.publisher.previous==='bundled'&&proof.publisher.action==='publish','runtime_source');
    pair[role]=run.id;
    H.ownerRun(run,base,'publish',proof.publisher.slot,true);
    H.confirm(original,run,{record:location.record,publisher:proof.publisher},'publish');
    check(proof.receipt.target===version&&proof.publisher.record_sha256===digest&&R.positive(ref.artifact)&&
      R.same(R.archiveJson(await O.readCopy(api,ref,tip),'manager3-result.json'),proof)&&
      await require('./manager3_app_publish').readback(proof.receipt,proof.pin)===count,'runtime_receipt');
  }
  const decision=await require('./release_priority').runGuard({env,fetchImpl:fetch,
    admission:{repository:R.REPOSITORY,prNumber:pr,headSha:head,baseSha:base}});
  const row=await get('/issues/comments/6930365076');
  check(decision.allowed&&row.user?.id===A.OWNER&&row.updated_at==='2026-12-18T01:47:41Z'&&
    row.body==='PR2135: установлено, выпуск свободен'&&(await get('/git/ref/heads/main')).object.sha===base,
    'runtime_priority');
  check(await archive()===tip&&pair.ui&&pair.php,'runtime_pair');
  return [pair.ui,pair.php];
}
module.exports={report,evidence};
if(require.main===module)(async()=>{
  const env=process.env;
  if(process.argv[2]==='verify')return report(require('node:fs').readFileSync(env.RUNNER_TEMP+'/manager3-read.json','utf8'));
  if(process.argv[2]==='sanitize')return process.stdout.write(R.wire(report(require('node:fs').readFileSync(0,'utf8'))));
  check(process.argv[2]==='authorize','arguments');
  const api=R.makeReadApi(env.GITHUB_TOKEN);
  const input={api,env,event:R.readJson(env.GITHUB_EVENT_PATH),workflow:A.ROUTE,job:'inspect-supervisor'};
  const {origin}=require('./manager3_inspect_origin_supervisor');
  const own=await origin(input);
  const ids=await evidence(api,env,own.number,own.source);
  check(R.same(own,await origin(input)),'runtime_caller');
  require('node:fs').writeFileSync(env.RUNNER_TEMP+'/pool-runs',ids.join(' ')+'\n',{flag:'wx',mode:0o600});
})().catch(err=>{console.error('Check stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
