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
const O=require('./manager3_operation_state');
const observation={
  "run": 50032495237,
  "digest": "sha256:60208b1c7c48a1f85fa6e1b23d7b58ea2b8a5b4ef4577092c55ba785dc42d00f",
  "artifact": 17104797736,
  "jobs": "3eb4361b7aac09a1cff39d027ddbc5341a9cb00f6633cdbaa70cb2d7e1816872",
  "created": "2026-12-17T10:33:01Z",
  "ended": "2026-12-17T10:33:30Z"
};
const tip='b97dc3375e7e82199d335fcc9949f2bab26e062c';
const original={run:id,artifact:17101298503,digest:'sha256:8607781c889a164c0dffd32271fa9fb83c9821d4b12c64fa91d77b4440ab7457'};
const branch='ops/trace-pr2100-20261217';
const head='b6ae50a044eb098c171b41eee5506e242f9a4f32';
function observe(run,jobs,files) {
  R.runIdentity(run,{id:observation.run,attempt:1,head,workflow:A.ROUTE,event:'push',branch});
  check(run.id===observation.run&&run.workflow_id===454798596&&run.actor?.id===A.OWNER&&
    run.triggering_actor?.id===A.OWNER&&A.repository(run.repository)&&A.repository(run.head_repository)&&
    run.created_at===observation.created&&run.updated_at===observation.ended&&
    R.digest(projectJobs(jobs))===observation.jobs&&files.length===1&&files[0].id===observation.artifact&&
    files[0].digest===observation.digest&&files[0].expired===false,'changed_observation');
}
async function inventory(api,own) {
  const page=await api('GET',R.API_ROOT+'/actions/workflows/manager3-ui-route.yml/runs?created='+
    encodeURIComponent('>=2026-12-16T21:30:59Z')+'&per_page=100');
  const all=R.boundedList(page,'workflow_runs','incomplete_inventory');
  const past=all.filter(r=>r.id!==own);
  check(all.length===(own?6:5)&&R.same(past.map(r=>r.id).sort(),[49909874713,49921350445,49925835284,id,observation.run].sort())&&
    past.every(r=>r.status==='completed'&&r.run_attempt===1&&
      r.conclusion===([49925835284,observation.run].includes(r.id)?'success':'failure')),'changed_inventory');
  return own?all.find(r=>r.id===own):null;
}
async function evidence(api,location,current,parent,web=fetch) {
  const get=path=>api('GET',R.API_ROOT+path);
  const own=current?Number(current.run_id):null;
  check(!current||R.positive(current.run_id),'invalid_identity');
  const first=await inventory(api,own);
  const list=async(path,key)=>R.boundedList(await get(path),key,'incomplete_list');
  const prefix='/actions/runs/'+id;
  const run=await get(prefix);
  const artifacts=await list(prefix+'/artifacts?per_page=100','artifacts');
  const jobs=await list(prefix+'/attempts/1/jobs?per_page=100','jobs');
  shape(run,jobs,artifacts);
  shape(parent,jobs,artifacts);
  const origin=H.origin(run,input.slot);
  check(Date.parse(origin.expires_at)<Date.now()&&location.record_digest===record&&
    R.digest(location.record)===record&&location.record.sha===input.base,'changed_installation');
  await R.requireOps(api,input.base);
  const prior=await get('/actions/runs/49909874713');
  const previous=await require('./manager3_reconciled_2087').evidence(api,prior);
  check(previous.proof.receipt.target===input.previous&&R.same(previous.proof.receipt.served,pin.assets)&&
    R.same(previous.proof.receipt.retained,pin.bundled),'changed_receipt');

  const path='/actions/runs/'+observation.run;
  const reader=await get(path),files=await list(path+'/artifacts?per_page=100','artifacts');
  observe(reader,await list(path+'/attempts/1/jobs?per_page=100','jobs'),files);
  const result=await R.artifactJson(api,files[0],'manager3-read.json',reader,
    'manager3-observation-'+id+'-'+reader.id,{branch});
  reading(result);
  const proof=await R.artifactJson(api,artifacts[0],'manager3-result.json',run,'manager3-confirmed-'+id);
  check(R.digest(proof)==='982ecfb38d40fa03806e43ae3b15737c129de87f91932bf12e6cb57af313e34b'&&
    R.same(proof.pin,pin)&&proof.https==='verified'&&proof.resources===8&&
    result.intents.at(-1)===proof.receipt.intent_sha256&&result.writer_sha256===proof.receipt.writer_sha256&&
    R.same(proof.publisher,{...input,...origin,ci,record_sha256:record,merge:pin.merge,
      branch:proof.publisher.branch,body_sha256:proof.publisher.body_sha256}),'changed_proof');
  H.confirm({proof},run,{record:location.record,publisher:proof.publisher},'publish');
  for(const [identity,member,value] of [[original,'manager3-result.json',proof],
    [observation,'manager3-read.json',result]]){
    const bytes=await O.readCopy(api,identity,tip);
    check(R.same(R.archiveJson(bytes,member),value),'changed_copy');
  }
  const pull=await A.current(get,current||input,location.record.repository_release.closure);
  check(pull.merge===pin.merge&&pull.branch===proof.publisher.branch&&
    (current||pull.body_sha256===proof.publisher.body_sha256),'changed_review');
  check(await require('./manager3_app_publish').readback(proof.receipt,pin,web)===8,'original_resources');
  const last=await inventory(api,own);
  check(!own||first.id===last.id&&first.head_sha===last.head_sha&&first.created_at===last.created_at,
    'changed_dispatch');
  return last;
}
module.exports={input,observation,evidence,inventory,observe,reading,shape,inputMerge:pin.merge,originalCI:ci};
