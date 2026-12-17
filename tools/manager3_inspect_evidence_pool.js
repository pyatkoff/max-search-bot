'use strict';
// One temporary private worker. No public listener, durable install, session or APP lease change.
const R=require('./deployment_release'),A=require('./manager3_app_admission');
const H=require('./manager3_app_history'),O=require('./manager3_operation_state');
const check=R.requireValue;
const base='116957270e363507bd886cc73d6237c8302f07a7';
const ui='fe8983601b93fc20865e749147fd945e45bb1affb31d323c592f20a18d29794a-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461';
const server='2e1af37c352dff113dd83429f67da17ac002d5252aa769b194648ce44da675a7-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461';
const digest='80bcc8e9500f924b03e857c150b0d8bdb28c9a59e9d0df05323d6f7958de72c6';
const tip='580a7395d83fa70ba3e9963b1dd2728a9286e1da';
const keys=['private_pool','assets','page_denied','api_denied','stopped','cleaned'];
function report(text) {
  const value=R.parseJson(text);
  check(R.same(value,{schema:'anytour.manager3-inspect-pool.v1',phase:'stopped',app:base,ui,server,
    perform_actions:false,capabilities:value.capabilities})&&R.keys(value.capabilities,[...keys,'cli_sqlite','fpm_sqlite'])&&
    ['cli_sqlite','fpm_sqlite'].every(k=>typeof value.capabilities[k]==='boolean')&&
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
  check(R.same(runs.map(r=>r.id).sort(),[50154442754,50155177940]),'runtime_history');
  for(const [id,version,artifact,count] of [[50154442754,ui,17162442636,8],[50155177940,server,17164131013,2]]) {
    const run=runs.find(r=>r.id===id);
    const original=await H.evidence(api,run,'publish');
    const {proof,ref}=original;
    H.ownerRun(run,base,'publish',proof.publisher.slot,true);
    H.confirm(original,run,{record:location.record,publisher:proof.publisher},'publish');
    check(proof.receipt.target===version&&proof.publisher.record_sha256===digest&&ref.artifact===artifact&&
      R.same(R.archiveJson(await O.readCopy(api,ref,tip),'manager3-result.json'),proof)&&
      await require('./manager3_app_publish').readback(proof.receipt,proof.pin)===count,'runtime_receipt');
  }
  const decision=await require('./release_priority').runGuard({env,fetchImpl:fetch,
    admission:{repository:R.REPOSITORY,prNumber:pr,headSha:head,baseSha:base}});
  const row=await get('/issues/comments/6930365076');
  check(decision.allowed&&row.user?.id===A.OWNER&&row.updated_at==='2026-12-17T19:13:22Z'&&
    row.body==='PR2111: установлено, выпуск свободен'&&(await get('/git/ref/heads/main')).object.sha===base,
    'runtime_priority');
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
  await evidence(api,env,own.number,own.source);
  check(R.same(own,await origin(input)),'runtime_caller');
})().catch(err=>{console.error('Check stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
