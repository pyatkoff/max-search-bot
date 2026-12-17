'use strict';
// This tool never grants an operation or changes an APP record. A failed
// writer can only be resolved by a separate locked observation.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const check=R.requireValue;
const input={
  "action": "publish",
  "base": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
  "pr": 2100,
  "previous": "5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-17T09:55:52Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-17T09:46:25Z"
  },
  "source": "b65eb1532320ac212a3611e62e5ece55100023c4",
  "version": "faa780e75da6df096fea64ae2cdaf1d19f69726b9a4e479dfc5cedc2e58b170e-bc49cb19be136ad2b49f8d5bd7f1062ad8e342563997196de292082a6ab68d1f"
};
const pin={
  "assets": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "base": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
  "bundled": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "changed": [
    "manager3/manager3-inbox.css",
    "manager3/manager3-inbox.mjs",
    "manager3/read-profile.json"
  ],
  "kind": "css+js+read",
  "manager3_admitted": false,
  "merge": "7824a50aaad8657802888006c475367c35d24962",
  "perform_actions": false,
  "phase": "source_observation_only",
  "read_manifest": "{\"schema\":\"anytour.manager3-ui.v4\",\"base\":\"e2abef8d9692bd67f67c1ed0ac14a97c239db931\",\"core\":{\"manager3/workspace.php\":\"2eff47c41f710e126cf53bfee6c13c2cb9551ece7c1f232369269ad4229e6ff0\",\"manager3/assets/manager3.js\":\"2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19\",\"manager3/manager3-reader.mjs\":\"8ec5fea27f65bb191975934212c8a78bbffa5a6c216d34a7898ed54bc6ef2dff\",\"manager3/manager3-session.mjs\":\"6f6751ad24814cad422a7164fb09daa3cb7f8aa34e99bb37990b9b346b713765\",\"manager3/manager3-transport.mjs\":\"c8c9bed6d317fdd4f8ba8661f3f2a64a18600155a2cde9b142bfb79698746ca7\",\"manager3/manager3-inbox.mjs\":\"325a66725e95fb5efde1bf3ee5b1146694744385a602f07a52c40df89de94e0c\",\"manager3/manager3-start.mjs\":\"177fd8fdad36351cfc2edf9c2091c96dfc70e2227dd6d72a7207cd05dd3506da\",\"services/Manager3WorkspaceAssets.php\":\"b0205c473a54576421b7d24eafbc563a43d8d0a1d9fb8c281e3f734467314383\",\"services/Manager3PreviewAccess.php\":\"c2f1706c62584415d43e896cb1dbbcf59f7c54cd363b04702e8f86a609436d2a\",\"manager3/assets/release.php\":\"5be5006dd821752189fcb61df0ac26987bdcbfc707d1b77e329511a72cddb481\",\"manager3/assets/manager3.css\":\"d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997\",\"manager3/manager3-inbox.css\":\"b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222\"},\"assets\":{\"manager3.css\":\"d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997\",\"reader.css\":\"0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f\",\"manager3.js\":\"2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19\",\"reader.js\":\"fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729\"},\"read\":{\"schema\":\"anytour.manager3-read.v1\",\"transcript\":\"full\"}}",
  "review_only": [],
  "review_sha256": "9d818cf9acfd04e390e018f50af8b58ba907d65ee38aa4c813b9dc4f2016530a",
  "reviewed": "b65eb1532320ac212a3611e62e5ece55100023c4",
  "schema": "anytour.manager3-reviewed-ui.v1",
  "source": "b65eb1532320ac212a3611e62e5ece55100023c4",
  "transfer_sha256": "f146775cf6604b18f3baa7e2900c3409c44003f6065e2fcf34759248843a8be1",
  "version": "faa780e75da6df096fea64ae2cdaf1d19f69726b9a4e479dfc5cedc2e58b170e-bc49cb19be136ad2b49f8d5bd7f1062ad8e342563997196de292082a6ab68d1f"
};
const record='37dea97ad3cf350573e0bf8da235570e09434211011585cf48fe25db52b6b374';
const id=50025828278;
const ci=[
  {
    "attempt": 1,
    "job": 154200493100,
    "name": "regression",
    "run": 50021702731
  },
  {
    "attempt": 1,
    "job": 154196546432,
    "name": "guard",
    "run": 50021702763
  },
  {
    "attempt": 1,
    "job": 154209596168,
    "name": "screenshots",
    "run": 50021702986
  }
];
function projectJobs(jobs) {
  const native=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  return native;
}
function shape(run,jobs,artifacts) {
  R.runIdentity(run,{id,attempt:1,head:input.base,workflow:A.ROUTE,event:'workflow_dispatch',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.workflow_id===454798596&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER&&
    run.display_title==='m3-ui:v2:publish:6930365076:2026-12-17T09:55:52Z'&&
    run.created_at==='2026-12-17T09:56:19Z'&&run.updated_at==='2026-12-17T09:58:57Z'&&
    artifacts.length===1&&artifacts[0].id===17101298503&&artifacts[0].expired===false&&
    artifacts[0].digest==='sha256:8607781c889a164c0dffd32271fa9fb83c9821d4b12c64fa91d77b4440ab7457','changed_execution');
  const native=projectJobs(jobs);
  // Pin both original jobs including every step number, name, timestamp and conclusion.
  check(R.digest(native)==='f9ebb75ccfee948f85bf3922aed315a9fe59440442cf4ac53bcc2e9db7451922','changed_jobs');
}
function reading(value) {
  check(R.digest(value)==='bf5899d88502d554dcdd7b4fe3621c4f46a2a339dac5eb7320d0c6bdcc8fa825'&&
    value.active===pin.version&&value.sequence===13&&value.previous===input.previous&&value.confirmed_run===String(id)&&
    value.pending===false&&value.perform_actions===false&&value.php_assets===8&&
    R.same(value.served,pin.assets)&&R.same(value.retained,pin.assets)&&
    value.profile==='full'&&value.previous_profile==='conditional','unconfirmed_journal');
}
async function evidence(api,own,web=fetch) {
  const get=path=>api('GET',R.API_ROOT+path);
  const list=async(path,key)=>R.boundedList(await get(path),key,'incomplete_list');
  const prefix='/actions/runs/'+id;
  const run=await get(prefix);
  const artifacts=await list(prefix+'/artifacts?per_page=100','artifacts');
  shape(run,await list(prefix+'/attempts/1/jobs?per_page=100','jobs'),artifacts);
  const origin=H.origin(run,input.slot);
  check(Date.parse(origin.expires_at)<Date.now(),'grant_live');
  const current=await R.readRecord(api);
  check(current.record_digest===record,'changed_installation');
  await R.requireOps(api,input.base);
  const prior=await get('/actions/runs/49909874713');
  const {proof}=await require('./manager3_reconciled_2087').evidence(api,prior);
  check(proof.receipt.target===input.previous&&R.same(proof.receipt.served,pin.assets)&&
    R.same(proof.receipt.retained,pin.bundled),'changed_receipt');
  for(const entry of ci){
    const j=await get('/actions/jobs/'+entry.job);
    check(j.id===entry.job&&j.name===entry.name&&j.run_id===entry.run&&j.head_sha===input.source&&
      j.run_attempt===entry.attempt&&j.status==='completed'&&j.conclusion==='success','changed_ci');
  }
  const pull=await A.current(get,input,current.record.repository_release.closure);
  const decision={record:current.record,publisher:{...input,...pull,...origin,ci,record_sha256:record}};
  const original=await R.artifactJson(api,artifacts[0],'manager3-result.json',run,'manager3-confirmed-'+id);
  check(R.digest(original)==='982ecfb38d40fa03806e43ae3b15737c129de87f91932bf12e6cb57af313e34b'&&
    R.same(original.publisher,decision.publisher)&&R.same(original.pin,pin)&&original.https==='verified'&&
    original.resources===8&&original.binding==='d07399f13a06599858e23165b5e90b74391cddd8af0105fc37d7ccc25f09e2ac','changed_binding');
  H.confirm({proof:original},run,decision,'publish');
  check(await require('./manager3_app_publish').readback(original.receipt,pin,web)===8,'original_resources');
  const inventory=await list('/actions/workflows/manager3-ui-route.yml/runs?created='+
    encodeURIComponent('>=2026-12-16T21:30:59Z')+'&per_page=100','workflow_runs');
  const past=inventory.filter(r=>r.id!==own);
  check(inventory.length===5&&R.same(past.map(r=>r.id).sort(),[49909874713,49921350445,49925835284,id])&&
    past.every(r=>r.status==='completed'&&r.run_attempt===1&&r.conclusion===(r.id===49925835284?'success':'failure')),
    'changed_inventory');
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
  const own=await require('./manager3_inspect_origin_2100').origin({api,env,event:R.readJson(env.GITHUB_EVENT_PATH),
    workflow:A.ROUTE,job:'inspect-2100'});
  await evidence(api,own.run);
})().catch(err=>{console.error('Observation stopped',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
