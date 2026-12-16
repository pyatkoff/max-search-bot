'use strict';
// This tool never grants an operation or changes an APP record. A failed
// writer can only be resolved by a separate locked observation.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const check=R.requireValue;
const input={
  "action": "publish",
  "base": "e61003f122740cf748f3de064f15a00a763c8f7d",
  "pr": 2079,
  "previous": "bundled",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-16T18:43:27Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-16T17:49:09Z"
  },
  "source": "c20d1c39756d64669c0d612401a57467b3e3cebc",
  "version": "7fb0ae074d80b9479fef0079564f075122a7e537173a1f22da5ec6c08356bd95-412b3bf353ad5e2f0a79578e5dfae32ca9b5360b43404564fe129120a65e3bfa"
};
const pin={
  "assets": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "base": "e61003f122740cf748f3de064f15a00a763c8f7d",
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
  "merge": "da52a0283fb94f50cdeb72513cdeae0b1ae1ff60",
  "perform_actions": false,
  "phase": "source_observation_only",
  "review_only": [],
  "review_sha256": "7e2d93fc60be578da95a4ce9e50a8271e4be6c2a40f1b4cac41f6e580c267f2a",
  "reviewed": "c20d1c39756d64669c0d612401a57467b3e3cebc",
  "schema": "anytour.manager3-reviewed-ui.v1",
  "source": "c20d1c39756d64669c0d612401a57467b3e3cebc",
  "transfer_sha256": "ffd8780fd2a6d491842d1de8a31e1667a124df931a0b818f7ca15d109f4c8bf4",
  "version": "7fb0ae074d80b9479fef0079564f075122a7e537173a1f22da5ec6c08356bd95-412b3bf353ad5e2f0a79578e5dfae32ca9b5360b43404564fe129120a65e3bfa"
};
const record='2d6e4f1c294e04b47047317e1edb7dd98b40e35cc90080db5b545af211624e56';
const id=49875425629;
const ci=[
  {name:'regression',run:49864046944,attempt:1,job:153661217240},
  {name:'guard',run:49864046883,attempt:1,job:153656301232},
  {name:'screenshots',run:49864046956,attempt:1,job:153675357258}
];
function shape(run,jobs,artifacts) {
  R.runIdentity(run,{id,attempt:1,head:input.base,workflow:A.ROUTE,event:'workflow_dispatch',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.workflow_id===454798596&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER&&
    run.display_title==='m3-ui:v2:publish:6930365076:2026-12-16T18:43:27Z'&&
    run.created_at==='2026-12-16T18:43:56Z'&&run.updated_at==='2026-12-16T18:46:14Z'&&
    artifacts.length===0,'changed_execution');
  const native=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  // Pin both original jobs including every step number, name, timestamp and conclusion.
  check(R.digest(native)==='cba1e74e5f8c25d5728aac3647e0d242770062c51316b31876b83c238efad1ca','changed_jobs');
}
function reading(value) {
  check(R.digest(value)==='2aef1cfb4a2a59950f133877497d79a535f54c9bef55e2ca972b179aeaa398b2'&&
    value.active==='bundled'&&value.sequence===11&&value.failed_run_in_journal===false&&
    value.pending===false&&value.perform_actions===false&&value.php_assets===8&&
    R.same(value.served,pin.bundled)&&R.same(value.retained,pin.assets),'unconfirmed_journal');
}
async function evidence(api,web=fetch) {
  const get=path=>api('GET',R.API_ROOT+path);
  const list=async(path,key)=>R.boundedList(await get(path),key,'incomplete_list');
  const prefix='/actions/runs/'+id;
  const run=await get(prefix);
  shape(run,await list(prefix+'/attempts/1/jobs?per_page=100','jobs'),
    await list(prefix+'/artifacts?per_page=100','artifacts'));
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
      j.run_attempt===1&&j.status==='completed'&&j.conclusion==='success','changed_ci');
  }
  const pull=await A.current(get,input,current.record.repository_release.closure);
  const decision={record:current.record,publisher:{...input,...pull,...origin,ci,record_sha256:record}};
  check(R.digest(decision)==='e600a97983c9ff4a7f9e1c2cdcc4f21a619d2cbe8da91f4faa0875a9dc91cf0d'&&
    R.digest({decision,pin})==='6d4972b736ee93a4943cb3098439c68464d304d3730ade1f3ee7af501e7918de','changed_binding');
  const inventory=await list('/actions/workflows/manager3-ui-route.yml/runs?event=workflow_dispatch&created='+
    encodeURIComponent('>=2026-12-16T16:46:44Z')+'&per_page=100','workflow_runs');
  check(R.same(inventory.map(r=>r.id).sort(),[49850575632,id])&&inventory.every(r=>r.status==='completed'&&
    r.run_attempt===1&&r.conclusion===(r.id===id?'failure':'success')),'changed_inventory');
  check((await R.readRecord(api)).record_digest===record&&(await get('/git/ref/heads/main')).object?.sha===input.base,
    'changed_app');
}
module.exports={shape,reading,evidence};
if(require.main===module)(async()=>{
  const env=process.env;
  check(process.argv.length===3,'arguments');
  if(process.argv[2]==='verify')return reading(R.readJson(env.RUNNER_TEMP+'/manager3-read.json'));
  check(process.argv[2]==='authorize','arguments');
  const api=R.makeReadApi(env.GITHUB_TOKEN);
  await require('./manager3_inspect_origin_2079').origin({api,env,event:R.readJson(env.GITHUB_EVENT_PATH),
    workflow:A.ROUTE,job:'inspect-2079'});
  await evidence(api);
})().catch(err=>{console.error('Observation stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
