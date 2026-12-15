'use strict';
// Read-only investigation. No release, slot change, dispatch or installation.
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const R=require('./deployment_release');
const C=require('./release_slot_close');
const P=require('./manager3_app_publish');
const check=R.requireValue;
const input={
  "action": "publish",
  "pr": 2059,
  "slot": {
    "comment_id": 6930365076,
    "owner_id": 226193297,
    "updated_at": "2026-12-15T14:58:09Z"
  },
  "base": "262a32293263964372d1e559d8c7cc9a3da0717f",
  "source": "a5ca846d972137ae7f34899612643e2e048733f4",
  "version": "323f72565c59b3b3f61f620f04c45faf96e7c5d7a8e46ad2373b5d82371af4b0-0a615c749a2f946e9b8b4cee481ffe6fdb06eb9559b21d8573cac15042cfc7d3",
  "previous": "12a4fae0b9571622688abf67da2eea467af92a78eff19600772fd31894755e73-7b45c396ed991a1224bd4608a7671efbe3d95307da9d0e3010c15e9a32345e21"
};
const candidate={
  "phase": "source_observation_only",
  "schema": "anytour.manager3-reviewed-ui.v1",
  "reviewed": "a5ca846d972137ae7f34899612643e2e048733f4",
  "base": "262a32293263964372d1e559d8c7cc9a3da0717f",
  "source": "a5ca846d972137ae7f34899612643e2e048733f4",
  "version": "323f72565c59b3b3f61f620f04c45faf96e7c5d7a8e46ad2373b5d82371af4b0-0a615c749a2f946e9b8b4cee481ffe6fdb06eb9559b21d8573cac15042cfc7d3",
  "assets": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "reader.css": "cad46f84dab4fbda5c7c2cf5092361483fb9ae5cdbcfed48ee5bd94b427bde11",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.js": "8f4cedbe1aadb0feafea348e530b141620298069a4564a9be0f347559707c0f5"
  },
  "bundled": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "reader.css": "fc2d17f1583354658adebac2a403ec0c1cf28fa8b1a08337f1e1ac7b845cc991",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.js": "7b6ad34ebe0585b5f0057f9ed606b63e6a8bda874a1412e60713771436b7ea8b"
  },
  "transfer_sha256": "91e3530b615c3e6aea6423e6b272c7922d26a216b1f228b44a67fb2453f2746e",
  "kind": "css+js",
  "changed": [
    "manager3/manager3-inbox.css",
    "manager3/manager3-inbox.mjs"
  ],
  "review_only": [],
  "review_sha256": "7ffe10aad1c994d90a9c1c307c9b36e4a797075a39349cf994038a61a120017e",
  "manager3_admitted": false,
  "perform_actions": false,
  "merge": "a50d42be77a8deabbd47bd599938a92f247def0c"
};
const firstBase='99302834933c9154587458ab3c2a6c2fb0d43657';
const a2='847b9e6b462a93088a607fe79baee89599f1d3a94b3eece2a6b5f5400e01a2c4-7b45c396ed991a1224bd4608a7671efbe3d95307da9d0e3010c15e9a32345e21';
const parent=49569657479, child=49570226206, job=152632355302;
const expected=[
  "2026-12-15T15:00:17.4506228Z   PREPARED_BINDING: 61bf6537ab9b5d36b2703d8164ff99c9b7638539cb6349c594ba8097c24e6c8a",
  "2026-12-15T15:00:57.1553976Z Manager3 delivery stopped: BlockingIOError",
  "2026-12-15T15:00:57.1748168Z Manager3 stopped. Retain #1122 and reconcile before any further operation. manager3_unknown",
  "2026-12-15T15:00:57.1847511Z ##[error]Process completed with exit code 1.",
  "2026-12-15T15:00:57.3177492Z ##[error]No files were found with the provided path: /home/runner/work/_temp/manager3-result.json. No artifacts will be uploaded."
];
const reviewed='61bf6537ab9b5d36b2703d8164ff99c9b7638539cb6349c594ba8097c24e6c8a';

function refusal(lines) {
  check(R.same(lines,expected),'unrecognized_failure');
}
function shape(r,jobs,tail) {
  const role=tail?child:parent;
  const title=tail?'m3-return:v1:49569657479:1':'m3-ui:v1:publish:6930365076:2026-12-15T14:58:09Z';
  R.runIdentity(r,{id:role,attempt:1,head:input.base,workflow:tail?R.CLOSER:A.ROUTE,
    event:tail?'workflow_run':'workflow_dispatch',conclusion:tail?'skipped':'failure'});
  check(A.repository(r.repository)&&A.repository(r.head_repository)&&r.display_title===title&&
    r.workflow_id===(tail?404979772:454798596)&&r.created_at===(tail?'2026-12-15T15:01:04Z':'2026-12-15T14:58:30Z')&&
    r.updated_at===(tail?'2026-12-15T15:01:06Z':'2026-12-15T15:00:59Z'),'changed_origin');
  const required=tail?{
    'release-slot-recovery':[152633437424,'skipped'],configure:[152633516014,'skipped'],'release-slot':[152633550881,'skipped']
  }:{prepare:[152631429237,'success'],'manager3-interface':[job,'failure']};
  check(jobs.length===Object.keys(required).length&&new Set(jobs.map(j=>j.name)).size===jobs.length&&
    jobs.every(j=>j.run_id===role&&j.head_sha===input.base&&j.run_attempt===1&&j.status==='completed'&&
      Object.hasOwn(required,j.name)&&R.same(required[j.name],[j.id,j.conclusion])&&Array.isArray(j.steps)&&
      (!tail||j.steps.length===0)),'changed_jobs');
  if(tail)return;
  const a=jobs.find(j=>j.name==='prepare'),b=jobs.find(j=>j.name==='manager3-interface');
  check(r.actor?.id===A.OWNER&&r.triggering_actor?.id===A.OWNER&&
    C.stepResult(a,'Check APP authority and rehearse both directions before the shared window')==='success'&&
    C.stepResult(b,'Revalidate and switch the installed Manager3 interface')==='failure'&&
    C.stepResult(b,'Preserve the Manager3 result')==='failure'&&
    R.same(b.steps.map(s=>s.conclusion),['success','success','success','failure','failure','success','success','success']),
    'changed_execution');
}

async function evidence({api,env,fetchImpl=fetch,web=fetch,selected}) {
  const read=(method,...args)=>{check(method==='GET','read_only');return api(method,...args);};
  read.artifact=api.artifact;
  const get=path=>read('GET',R.API_ROOT+path);
  const list=async(path,key)=>R.boundedList(await get(path),key,'incomplete_list');
  async function original(id,tail) {
    const path='/actions/runs/'+id;
    const run=await get(path);
    shape(run,await list(path+'/attempts/1/jobs?per_page=100','jobs'),tail);
    check((await list(path+'/artifacts?per_page=100','artifacts')).length===0,'unexpected_artifact');
    return run;
  }
  refusal(selected);
  const failed=await original(parent,false);
  await original(child,true);
  async function inventory() {
    const runs=await list('/actions/workflows/manager3-ui-route.yml/runs?head_sha='+input.base+
      '&event=workflow_dispatch&per_page=100','workflow_runs');
    check(R.same(runs.map(r=>r.id).sort(),[parent])&&runs.every(r=>r.run_attempt===1&&
      r.status==='completed'&&r.conclusion===(r.id===parent?'failure':'success')),'changed_inventory');
    const previous=await list('/actions/workflows/manager3-ui-route.yml/runs?head_sha='+firstBase+
      '&event=workflow_dispatch&per_page=100','workflow_runs');
    check(R.same(previous.map(r=>r.id).sort(),[49538479731,49539748819,49540655324])&&
      previous.every(r=>r.status==='completed'&&r.run_attempt===1&&r.conclusion===(r.id===49540655324?'failure':'success')),
      'changed_previous_requests');
    const intermediate=await list('/actions/workflows/manager3-ui-route.yml/runs?head_sha=67bbd0ccbc34f24c2c3a11bd4f2c0924bb8da640'+
      '&event=workflow_dispatch&per_page=100','workflow_runs');
    check(intermediate.length===0,'changed_intermediate_requests');
    const tails=await list('/actions/workflows/modeled-conversion-value-export.yml/runs?head_sha='+input.base+
      '&event=workflow_run&per_page=100','workflow_runs');
    check(R.same(tails.filter(r=>r.display_title==='m3-return:v1:'+parent+':1').map(r=>r.id),[child]),'changed_tail');
  }
  await inventory();
  const publications=[];
  for(const [id,digest] of [[49538479731,'sha256:b51bc2753396e866e6af555960ecb88ccfc2fdcff23a6d5504ac74525c554a83'],
    [49539748819,'sha256:c63b64f2dc97209ab46d19f2e1cc08bc0ebfa2b7fd6dbaca675ec0ad08aa1705']]) {
    const r=await get('/actions/runs/'+id);
    const item=await H.evidence(read,r,'publish');
    H.ownerRun(r,firstBase,'publish',item.proof.slot,true);
    check(item.ref.digest===digest,'changed_zip');
    publications.push(item);
  }
  const [a,b]=publications.map(x=>x.proof);
  check(a.receipt.target===a2&&a.receipt.active==='bundled'&&b.receipt.active===a2&&
    b.receipt.target===input.previous&&R.same(a.receipt.served,b.receipt.retained),'changed_versions');
  check(await P.readback(b.receipt,b.pin,web)===8,'resources');
  // Reconstruct the historical preparation digest without submitting a command.
  const decision=await A.review({api:read,env,input,fetchImpl,dispatch:async()=>H.origin(failed)});
  const binding=R.digest({decision,pin:candidate});
  check(binding===reviewed&&decision.publisher.record_sha256==='8bea4dc92bdbf1e3109af7aad9e166b4f780a3f4f037358a4dc0ce46e735d546','changed_binding');
  await inventory();
  await original(parent,false);
  await original(child,true);
  return {failed:parent,job,skipped_child:child,base:input.base,slot:input.slot,pr:input.pr,source:input.source,binding,
    publication_archives:publications.map(x=>x.ref),https_resources:8,publish_confirmed:false,
    current_pointer:'unverified',perform_actions:false};
}
module.exports={evidence,shape,refusal};
