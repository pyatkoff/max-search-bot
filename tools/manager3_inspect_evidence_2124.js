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
  "base": "dbbf09fc91408d1b6be046743677cd0621c0cbac",
  "pr": 2124,
  "previous": "bundled",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-17T23:22:40Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-17T22:31:50Z"
  },
  "source": "599680ed16d8ec41ad982c5b86d38a15ff9ef70a",
  "version": "91ce691f646262362f00b22f0950b758796240aff65360a5bee4f1719458b33c-280c5ebe7ebba01d466f3241904d3846e708e69f295cb7abfb5c02827019c429"
};
const pin={
  "assets": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "base": "dbbf09fc91408d1b6be046743677cd0621c0cbac",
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
  "merge": "bda3dfd570ac9689472a7f8a56fe8e178fb01261",
  "perform_actions": false,
  "phase": "source_observation_only",
  "review_only": [],
  "review_sha256": "db0b5418998e4b04da00f8158d1893162f49ef933d4371aa9017054298b5557e",
  "reviewed": "599680ed16d8ec41ad982c5b86d38a15ff9ef70a",
  "schema": "anytour.manager3-reviewed-ui.v1",
  "source": "599680ed16d8ec41ad982c5b86d38a15ff9ef70a",
  "transfer_sha256": "d8287b9c88d20e1d78b0f9a53cb4855ef531475a1603eddcc3e00a845049a44f",
  "version": "91ce691f646262362f00b22f0950b758796240aff65360a5bee4f1719458b33c-280c5ebe7ebba01d466f3241904d3846e708e69f295cb7abfb5c02827019c429"
};
const record='8a411fa7cc43df504d3eecdeb670d8a77cf457c110572d4518c5c0d6ae671235';
const id=50182456144;
const ci=[
  {
    "attempt": 1,
    "job": 154733180554,
    "name": "regression",
    "run": 50173838821
  },
  {
    "attempt": 1,
    "job": 154728633115,
    "name": "guard",
    "run": 50173838507
  },
  {
    "attempt": 1,
    "job": 154743700699,
    "name": "screenshots",
    "run": 50173838470
  }
];
const tip='87c450dfafc013095c31cd92ed533eee3b403397';
const previous='116957270e363507bd886cc73d6237c8302f07a7';
const returns=[
  [50169319220,17169573690,'sha256:4b865b4826783920aa7e22ed50db676b620b5da0f849f690905398224d37f055',2],
  [50170113264,17171465112,'sha256:c62ae2815abda78384c794e8c2f727135e673e03837d69f9a3cc78029b5df4eb',8]
];
function shape(run,jobs,artifacts) {
  R.runIdentity(run,{id,attempt:1,head:input.base,workflow:A.ROUTE,event:'workflow_dispatch',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.head_branch==='main'&&run.workflow_id===454798596&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER&&
    run.display_title==='m3-ui:v2:publish:6930365076:2026-12-17T23:22:40Z'&&
    run.created_at==='2026-12-17T23:23:03Z'&&run.updated_at==='2026-12-17T23:25:11Z'&&
    artifacts.length===0,'changed_execution');
  const native=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  // Pin both original jobs including every step number, name, timestamp and conclusion.
  check(R.digest(native)==='365655d20858f8441ebf6d0a3daa16bb47be39e0059097b043e613dd16aa8b4d','changed_jobs');
}
function reading(value) {
  check(R.digest(value)==='0becc8859694687a70092cbb88b49ce1b02d8ba856ca4f3a215b3623fc0a0e69'&&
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
  check(R.digest(decision)==='eaf9940e9bd818fe5b363350dd480f56f6e1eaa8ec60d64f72ef35b2c676c3e9'&&
    R.digest({decision,pin})==='3d27d9b7b70372f4aad47d669c49ccb2fb1a6384df49a4357240540adc79e9c9','changed_binding');
  const inventory=await list('/actions/workflows/manager3-ui-route.yml/runs?created='+
    encodeURIComponent('>=2026-12-17T22:06:57Z')+'&per_page=100','workflow_runs');
  const past=inventory.filter(r=>r.id!==own);
  check(inventory.length===4&&R.same(past.map(r=>r.id).sort(),[50169319220,50170113264,id])&&
    past.every(r=>r.status==='completed'&&r.run_attempt===1&&r.conclusion===(r.id===id?'failure':'success')),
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
  const {origin}=require('./manager3_inspect_origin_2124');
  const request={api,env,event:R.readJson(env.GITHUB_EVENT_PATH),
    workflow:A.ROUTE,job:'inspect-2124'};
  const own=await origin(request);
  await evidence(api,own.run);
  check(R.same(own,await origin(request)),'changed_caller');
})().catch(err=>{console.error('Observation stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
