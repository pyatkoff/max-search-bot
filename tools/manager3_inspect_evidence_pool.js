'use strict';
// One temporary private worker. No public listener, durable install, production session or APP lease change.
const R=require('./deployment_release'),A=require('./manager3_app_admission');
const H=require('./manager3_app_history'),O=require('./manager3_operation_state');
const check=R.requireValue;
const base='dbbf09fc91408d1b6be046743677cd0621c0cbac';
const ui='91ce691f646262362f00b22f0950b758796240aff65360a5bee4f1719458b33c-280c5ebe7ebba01d466f3241904d3846e708e69f295cb7abfb5c02827019c429';
const server='a4ffb599860ba8c4a4db08af6aa9a2e518a9f9107216730737d4678ee871033f-280c5ebe7ebba01d466f3241904d3846e708e69f295cb7abfb5c02827019c429';
const digest='8a411fa7cc43df504d3eecdeb670d8a77cf457c110572d4518c5c0d6ae671235';
const keys=['private_pool','assets','page_denied','api_denied','stopped','cleaned','signed_login','signed_view','revoked'];
function report(text) {
  const value=R.parseJson(text);
  check(R.same(value,{schema:'anytour.manager3-inspect-pool.v1',phase:'stopped',app:base,ui,server,
    perform_actions:false,capabilities:value.capabilities})&&R.keys(value.capabilities,keys)&&
    keys.every(k=>value.capabilities[k]===true)&&R.wire(value)===text,'invalid_runtime_report');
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
      [2125,'74fa78fd9c36f36277ed3b40679e8f6285a6c1b5','2ddd1a43f5bff36a66ce89f4268a818cb50ba251']:
      [2124,'599680ed16d8ec41ad982c5b86d38a15ff9ef70a','bda3dfd570ac9689472a7f8a56fe8e178fb01261'];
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
  check(decision.allowed&&row.user?.id===A.OWNER&&row.updated_at==='2026-12-17T22:31:50Z'&&
    row.body==='PR2122: установлено, выпуск свободен'&&(await get('/git/ref/heads/main')).object.sha===base,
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
  const input={api,env,event:R.readJson(env.GITHUB_EVENT_PATH),workflow:A.ROUTE,job:'inspect-pool'};
  const {origin}=require('./manager3_inspect_origin_pool');
  const own=await origin(input);
  const ids=await evidence(api,env,own.number,own.source);
  check(R.same(own,await origin(input)),'runtime_caller');
  require('node:fs').writeFileSync(env.RUNNER_TEMP+'/pool-runs',ids.join(' ')+'\n',{flag:'wx',mode:0o600});
})().catch(err=>{console.error('Check stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
