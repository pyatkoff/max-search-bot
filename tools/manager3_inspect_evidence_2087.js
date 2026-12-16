'use strict';
// This tool never grants an operation or changes an APP record. A failed
// writer can only be resolved by a separate locked observation.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const check=R.requireValue;
const input={
  "action": "publish",
  "base": "5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4",
  "pr": 2087,
  "previous": "bundled",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-16T21:30:59Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-16T20:46:11Z"
  },
  "source": "6a66a4c2cb1b54d37cb259e719966fbc2c296d63",
  "version": "5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b"
};
const pin={
  "assets": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "base": "5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4",
  "bundled": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "changed": [
    "manager3/manager3-inbox.css",
    "manager3/manager3-inbox.mjs"
  ],
  "kind": "css+js",
  "manager3_admitted": false,
  "merge": "e75b1c8d9ce68dcb8812eac5f57697fc0c73ff6f",
  "perform_actions": false,
  "phase": "source_observation_only",
  "review_only": [],
  "review_sha256": "e0ee58e618cf7d5ec80012319c82d0e119ea0c8502549d8c8558d83900847867",
  "reviewed": "6a66a4c2cb1b54d37cb259e719966fbc2c296d63",
  "schema": "anytour.manager3-reviewed-ui.v1",
  "source": "6a66a4c2cb1b54d37cb259e719966fbc2c296d63",
  "transfer_sha256": "66735d85cb78f6ce2927c85afce236059b4388a0b37226d83a4e7a2af127866f",
  "version": "5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b"
};
const record='abc98af98862e4b0e3537d634cb6e9eb1555c61f0e620ffb21fc328ff9713842';
const id=49909874713;
const ci=[
  {
    "attempt": 6,
    "job": 153816239593,
    "name": "regression",
    "run": 49901008783
  },
  {
    "attempt": 1,
    "job": 153787680294,
    "name": "guard",
    "run": 49901008616
  },
  {
    "attempt": 1,
    "job": 153801627511,
    "name": "screenshots",
    "run": 49901008573
  }
];
function projectJobs(jobs) {
  const native=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  return native;
}
// The previous observation returned no evidence. Both publishing jobs
// must remain skipped and there cannot be a result from that attempt.
function priorRead(run,jobs,files) {
  R.runIdentity(run,{id:49921350445,attempt:1,head:'a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa',
    workflow:A.ROUTE,branch:'ops/inspect-pr2087-20261216',event:'push',conclusion:'failure'});
  check(run.id===49921350445&&run.workflow_id===454798596&&run.actor?.id===A.OWNER&&
    run.triggering_actor?.id===A.OWNER&&A.repository(run.repository)&&A.repository(run.head_repository)&&
    run.created_at==='2026-12-16T22:30:14Z'&&run.updated_at==='2026-12-16T22:31:04Z'&&files.length===0&&
    R.digest(projectJobs(jobs))==='95205777f2947a3a9067926efe4bb0ca385c61d08c0ed64c155325ed505eede5',
    'prior_read_changed');
}
function shape(run,jobs,artifacts) {
  R.runIdentity(run,{id,attempt:1,head:input.base,workflow:A.ROUTE,event:'workflow_dispatch',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.workflow_id===454798596&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER&&
    run.display_title==='m3-ui:v2:publish:6930365076:2026-12-16T21:30:59Z'&&
    run.created_at==='2026-12-16T21:31:26Z'&&run.updated_at==='2026-12-16T21:34:41Z'&&
    artifacts.length===1&&artifacts[0].id===17048254715&&artifacts[0].expired===false&&
    artifacts[0].digest==='sha256:b12402226b87a4105e32494bc8774b6c97afee6a0b350e6f744cc042080ee4fe','changed_execution');
  const native=projectJobs(jobs);
  // Pin both original jobs including every step number, name, timestamp and conclusion.
  check(R.digest(native)==='fa573adfb03662aac582c0af99581555f0906c4af7a879beef74df2f1fff36e0','changed_jobs');
}
function reading(value) {
  check(R.digest(value)==='8026a981d6345e06646062a755b6a9470c02fae6329718b932a85b8f683ca380'&&
    value.active===pin.version&&value.sequence===12&&value.confirmed_run===String(id)&&
    value.pending===false&&value.perform_actions===false&&value.php_assets===8&&
    R.same(value.served,pin.assets)&&R.same(value.retained,pin.bundled),'unconfirmed_journal');
}
async function evidence(api,web=fetch) {
  const get=path=>api('GET',R.API_ROOT+path);
  const list=async(path,key)=>R.boundedList(await get(path),key,'incomplete_list');
  const previous='/actions/runs/49921350445';
  priorRead(await get(previous),await list(previous+'/attempts/1/jobs?per_page=100','jobs'),
    await list(previous+'/artifacts?per_page=100','artifacts'));
  const prefix='/actions/runs/'+id;
  const run=await get(prefix);
  const artifacts=await list(prefix+'/artifacts?per_page=100','artifacts');
  shape(run,await list(prefix+'/attempts/1/jobs?per_page=100','jobs'),artifacts);
  const origin=H.origin(run,input.slot);
  check(Date.parse(origin.expires_at)<Date.now(),'grant_live');
  const current=await R.readRecord(api);
  check(current.record_digest===record,'changed_installation');
  await R.requireOps(api,input.base);
  const prior=await get('/actions/runs/49850575632');
  R.runIdentity(prior,{id:49850575632,attempt:1,head:'214c33cb2d7fb2c60cad252760feaadf672fb0e1',
    workflow:A.ROUTE,event:'workflow_dispatch'});
  const {proof,ref}=await H.evidence(api,prior,'retire');
  check(ref.artifact===17025161728&&ref.digest==='sha256:9236069adf82e425952223094dcb541a65194a2172d8cfb0960b0b7a61e28f16'
    &&proof.receipt.target==='bundled'&&R.same(proof.receipt.served,pin.bundled)&&
    R.same(proof.receipt.retained,pin.assets),'changed_receipt');
  check(await require('./manager3_app_publish').readback(proof.receipt,proof.pin,web)===8,'resources');
  for(const entry of ci){
    const j=await get('/actions/jobs/'+entry.job);
    check(j.id===entry.job&&j.name===entry.name&&j.run_id===entry.run&&j.head_sha===input.source&&
      j.run_attempt===entry.attempt&&j.status==='completed'&&j.conclusion==='success','changed_ci');
  }
  const pull=await A.current(get,input,current.record.repository_release.closure);
  const decision={record:current.record,publisher:{...input,...pull,...origin,ci,record_sha256:record}};
  const original=await R.artifactJson(api,artifacts[0],'manager3-result.json',run,'manager3-confirmed-'+id);
  check(R.digest(original)==='1b3f5e0c4140c565acaa6abc9a2f4b885f55c9a4d22582ee5b8088004abaef4a'&&
    R.same(original.publisher,decision.publisher)&&R.same(original.pin,pin)&&original.https==='verified'&&
    original.resources===8&&original.binding==='a0c0bae71ec92907ba2ce8ddb8342ec7adcf7bcb9cbd961ca37c77a4b523f079','changed_binding');
  H.confirm({proof:original},run,decision,'publish');
  check(await require('./manager3_app_publish').readback(original.receipt,pin,web)===8,'original_resources');
  const inventory=await list('/actions/workflows/manager3-ui-route.yml/runs?event=workflow_dispatch&created='+
    encodeURIComponent('>=2026-12-16T16:46:44Z')+'&per_page=100','workflow_runs');
  check(R.same(inventory.map(r=>r.id).sort(),[49850575632,49875425629,id])&&inventory.every(r=>r.status==='completed'&&
    r.run_attempt===1&&r.conclusion===(r.id===49850575632?'success':'failure')),'changed_inventory');
  check((await R.readRecord(api)).record_digest===record&&(await get('/git/ref/heads/main')).object?.sha===input.base,
    'changed_app');
}
module.exports={priorRead,shape,reading,evidence};
if(require.main===module)(async()=>{
  const env=process.env;
  check(process.argv.length===3,'arguments');
  if(process.argv[2]==='verify')return reading(R.readJson(env.RUNNER_TEMP+'/manager3-read.json'));
  check(process.argv[2]==='authorize','arguments');
  const api=R.makeReadApi(env.GITHUB_TOKEN);
  await require('./manager3_inspect_origin_2087').origin({api,env,event:R.readJson(env.GITHUB_EVENT_PATH),
    workflow:A.ROUTE,job:'inspect-2087'});
  await evidence(api);
})().catch(err=>{console.error('Observation stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
