'use strict';
// This tool never grants an operation or changes an APP record. A failed
// writer can only be resolved by a separate locked observation.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const check=R.requireValue;
const O=require('./manager3_operation_state');
const input={
  "action": "publish",
  "base": "d725f69297d0118576ddbe7d9e905d7283288ce0",
  "pr": 2131,
  "previous": "bundled",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-18T00:44:54Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-18T00:27:46Z"
  },
  "source": "c4a71e8cdc417cd26687e3a0d46f762871b1e3e5",
  "version": "b72ee681c44b6fe238c389839dc30d815b05e81832a5532c6e5c18801c27ac11-cf083113231c345219c35966775e31d7d960929008425f99e491b38cf4863081"
};
const pin={
  "assets": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "base": "d725f69297d0118576ddbe7d9e905d7283288ce0",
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
  "merge": "16ab0f0ebd044c2a24abc5427e498ecc33f9ad3f",
  "perform_actions": false,
  "phase": "source_observation_only",
  "review_only": [],
  "review_sha256": "5abb57e4195cdf4bcea7602af0deb1dd86ffa87d809a10162f63d10059973b8b",
  "reviewed": "c4a71e8cdc417cd26687e3a0d46f762871b1e3e5",
  "schema": "anytour.manager3-reviewed-ui.v1",
  "source": "c4a71e8cdc417cd26687e3a0d46f762871b1e3e5",
  "transfer_sha256": "68d6647c5031357794abc3945947b7e78d87f34f14b96d86d1a46bf65b1408d4",
  "version": "b72ee681c44b6fe238c389839dc30d815b05e81832a5532c6e5c18801c27ac11-cf083113231c345219c35966775e31d7d960929008425f99e491b38cf4863081"
};
const record='0961c42250f21c359820b050983b0b9b6c43c50e726ea1412a020aed3739ecce';
const id=50195204461;
const ci=[
  {
    "attempt": 1,
    "job": 154787992987,
    "name": "regression",
    "run": 50190000669
  },
  {
    "attempt": 1,
    "job": 154784576864,
    "name": "guard",
    "run": 50190000636
  },
  {
    "attempt": 1,
    "job": 154794546650,
    "name": "screenshots",
    "run": 50190000659
  }
];
const tip='2a765bab98b6a5597fc214fb3a6daa5d385fd6d7';
const previous='116957270e363507bd886cc73d6237c8302f07a7';
const returns=[
  [50169319220,17169573690,'sha256:4b865b4826783920aa7e22ed50db676b620b5da0f849f690905398224d37f055',2],
  [50170113264,17171465112,'sha256:c62ae2815abda78384c794e8c2f727135e673e03837d69f9a3cc78029b5df4eb',8]
];
function shape(run,jobs,artifacts) {
  R.runIdentity(run,{id,attempt:1,head:input.base,workflow:A.ROUTE,event:'workflow_dispatch',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.head_branch==='main'&&run.workflow_id===454798596&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER&&
    run.display_title==='m3-ui:v2:publish:6930365076:2026-12-18T00:44:54Z'&&
    run.created_at==='2026-12-18T00:45:24Z'&&run.updated_at==='2026-12-18T00:48:05Z'&&
    artifacts.length===0,'changed_execution');
  const native=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  // Pin both original jobs including every step number, name, timestamp and conclusion.
  check(R.digest(native)==='d6a2c1d5fd73e646266ad004862c6fcf53ded2567794fd3bc3b5b8517334f266','changed_jobs');
}
function reading(value) {
  check(R.digest(value)==='3b4426b7cd72cb7576b69e2c2ad23927191fa1ebbae3a4668e82c78426d615f5'&&
    value.active==='bundled'&&value.sequence===19&&value.server_active==='bundled'&&value.server_sequence===2&&value.failed_run_in_journal===false&&
    value.pending===false&&value.perform_actions===false&&value.php_assets===8&&
    R.same(value.served,pin.bundled)&&R.same(value.retained,pin.assets),'unconfirmed_journal');
}
async function evidence(api,own,web=fetch) {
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
  check((await R.resolveCurrent(api,{sha:input.base},current)).ready,'changed_installation');
  for(const [prior,artifact,digest,count] of returns) {
    const parent=await get('/actions/runs/'+prior);
    const {proof,ref}=await H.evidence(api,parent,'restore');
    H.ownerRun(parent,previous,'restore',proof.publisher.slot,true);
    check(ref.artifact===artifact&&ref.digest===digest&&proof.receipt.target==='bundled'&&
      R.same(R.archiveJson(await O.readCopy(api,ref,tip),'manager3-result.json'),proof)&&
      (count===2 ? proof.publisher.server===true : R.same(proof.receipt.served,pin.bundled)&&
        R.same(proof.receipt.retained,pin.assets)),'changed_receipt');
    check(await require('./manager3_app_publish').readback(proof.receipt,proof.pin,web)===count,'resources');
  }
  for(const entry of ci){
    const j=await get('/actions/jobs/'+entry.job);
    check(j.id===entry.job&&j.name===entry.name&&j.run_id===entry.run&&j.head_sha===input.source&&
      j.run_attempt===1&&j.status==='completed'&&j.conclusion==='success','changed_ci');
  }
  const pull=await A.current(get,input,current.record.repository_release.closure);
  const decision={record:current.record,publisher:{...input,...pull,...origin,ci,record_sha256:record}};
  check(R.digest(decision)==='dfaf183528784201596d34e768f22cf33aa41c139b07bedc55390d349303b1ac'&&
    R.digest({decision,pin})==='e4d9c1fdcb7a4ebf7cf196a056dffa0b234db896dbb45375b8cb545d1c9c5e76','changed_binding');
  const old=await get('/actions/runs/50182456144');
  await require('./manager3_observed_2124').confirm(api,old,
    await list('/actions/runs/50182456144/attempts/1/jobs?per_page=100','jobs'));
  const inventory=await list('/actions/workflows/manager3-ui-route.yml/runs?created='+
    encodeURIComponent('>=2026-12-17T22:06:57Z')+'&per_page=100','workflow_runs');
  const past=inventory.filter(r=>r.id!==own);
  check(inventory.length===6&&R.same(past.map(r=>r.id).sort(),[50169319220,50170113264,50182456144,50188095982,id])&&
    past.every(r=>r.status==='completed'&&r.run_attempt===1&&r.conclusion===((r.id===id||r.id===50182456144)?'failure':'success')),
    'changed_inventory');
  check((await R.readRecord(api)).record_digest===record&&(await get('/git/ref/heads/main')).object?.sha===input.base&&
    R.same(pull,await A.current(get,input,current.record.repository_release.closure)),'changed_app');
}
module.exports={shape,reading,evidence};
if(require.main===module)(async()=>{
  const env=process.env;
  check(process.argv.length===3,'arguments');
  if(process.argv[2]==='verify')return reading(R.readJson(env.RUNNER_TEMP+'/manager3-read.json'));
  check(process.argv[2]==='authorize','arguments');
  const api=R.makeReadApi(env.GITHUB_TOKEN);
  const {origin}=require('./manager3_inspect_origin_2131');
  const request={api,env,event:R.readJson(env.GITHUB_EVENT_PATH),
    workflow:A.ROUTE,job:'inspect-2131'};
  const own=await origin(request);
  await evidence(api,own.run);
  check(R.same(own,await origin(request)),'changed_caller');
})().catch(err=>{console.error('Observation stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
