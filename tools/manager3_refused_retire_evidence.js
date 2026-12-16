'use strict';
// Read-only investigation. No release, slot change, dispatch or installation.
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const R=require('./deployment_release');
const C=require('./release_slot_close');
const P=require('./manager3_app_publish');
const check=R.requireValue;
const input={
  "action": "retire",
  "pr": 2075,
  "slot": {
    "comment_id": 6930365076,
    "owner_id": 226193297,
    "updated_at": "2026-12-16T16:08:00Z"
  },
  "base": "214c33cb2d7fb2c60cad252760feaadf672fb0e1",
  "source": "f03d95241ab426595400a837fa69d10c5c8e1544",
  "version": "23e40b58d88e387c820e71a4000f6a23af46b95ac06273300a18eff4e8b7f0a7-edb3dea69542d5f20be15a68968e417d3c77c555cc16183e14ad0fa371f94249",
  "previous": "fe839f3c5b5f4cb0bb2b9bb5d4a07f2b07a8e6f79ea50fdea1bb77aaf40620a1-49b07440edd8823953ab07a37f4186d4faeae9b7cdef51d708ce57cf8c010756"
};
const candidate={
  "phase": "source_observation_only",
  "schema": "anytour.manager3-reviewed-ui.v1",
  "reviewed": "f03d95241ab426595400a837fa69d10c5c8e1544",
  "base": "214c33cb2d7fb2c60cad252760feaadf672fb0e1",
  "source": "f03d95241ab426595400a837fa69d10c5c8e1544",
  "version": "23e40b58d88e387c820e71a4000f6a23af46b95ac06273300a18eff4e8b7f0a7-edb3dea69542d5f20be15a68968e417d3c77c555cc16183e14ad0fa371f94249",
  "assets": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "bundled": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "transfer_sha256": "b8d98b61dbd323320f30e413d3e7a1a49ac6de556f97febee87181f103d81370",
  "kind": "css+js",
  "changed": [
    "manager3/manager3-inbox.css",
    "manager3/manager3-inbox.mjs"
  ],
  "review_only": [],
  "review_sha256": "e71148f1e76c9a19ceb4451257d9a6013c98fb4e76695e62a6d1b0db54220ff2",
  "manager3_admitted": false,
  "perform_actions": false,
  "merge": "94e363f16ea6c63b9b514f8def095800aa7b2e6d"
};
const parent=49842103952, child=49842592194, job=153579290889;
const expected=[
  "2026-12-16T16:11:04.0522140Z   PREPARED_BINDING: de09e718296860b437c5b6407475b7e2082f7967881b493b41ac0f1b23e7d416",
  "2026-12-16T16:11:07.1693090Z Manager3 stopped. Retain #1122 and reconcile before any further operation. transport_failed",
  "2026-12-16T16:11:07.1792481Z ##[error]Process completed with exit code 1.",
  "2026-12-16T16:11:07.3315351Z ##[error]No files were found with the provided path: /home/runner/work/_temp/manager3-result.json. No artifacts will be uploaded."
];
const reviewed='de09e718296860b437c5b6407475b7e2082f7967881b493b41ac0f1b23e7d416';
function refusal(lines) {
  check(R.same(lines,expected),'unrecognized_failure');
}
function shape(r,jobs,tail) {
  const role=tail?child:parent;
  const title=tail?'m3-return:v1:49842103952:1':'m3-ui:v1:retire:6930365076:2026-12-16T16:08:00Z';
  R.runIdentity(r,{id:role,attempt:1,head:input.base,workflow:tail?R.CLOSER:A.ROUTE,
    event:tail?'workflow_run':'workflow_dispatch',conclusion:tail?'skipped':'failure'});
  check(A.repository(r.repository)&&A.repository(r.head_repository)&&r.display_title===title&&
    r.workflow_id===(tail?404979772:454798596)&&r.created_at===(tail?'2026-12-16T16:11:14Z':'2026-12-16T16:09:05Z')&&
    r.updated_at===(tail?'2026-12-16T16:11:16Z':'2026-12-16T16:11:10Z'),'changed_origin');
  const required=tail?{
    'release-slot-recovery':[153580075345,'skipped'],configure:[153579943596,'skipped'],'release-slot':[153579944784,'skipped']
  }:{prepare:[153578241812,'success'],'manager3-interface':[job,'failure']};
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
    const requests=await H.readRuns(get,'/actions/workflows/manager3-ui-route.yml/runs?event=workflow_dispatch&created='+
      encodeURIComponent('>=2026-12-16T01:49:52Z'),'changed_previous_requests');
    check(R.same(requests.map(r=>r.id).sort(),[49696262569,parent]),'changed_previous_requests');
    const tails=await list('/actions/workflows/modeled-conversion-value-export.yml/runs?head_sha='+input.base+
      '&event=workflow_run&per_page=100','workflow_runs');
    check(R.same(tails.filter(r=>r.display_title==='m3-return:v1:'+parent+':1').map(r=>r.id),[child]),'changed_tail');
  }
  await inventory();
  // The installed #2070 reader authenticates the original publication,
  // failed closer and the observation and recovery archives of #2067.
  const prior=await get('/actions/runs/49696262569');
  const {proof,ref}=await H.evidence(read,prior,'publish');
  const closure=await require('./manager3_2067_receipt').receipt(read,prior,
    await get('/actions/runs/49696595073'),
    'ec9c6b4bad1d22cc2bc5a629c9720896cfd741109c190fee373e2f4426842b80',ref);
  check(ref.artifact===16952872964 && ref.digest==='sha256:b37abb6fe3d8d549506bb4d87b9d30859d1c7c4e210a33ddf90a8d460c908848'
    && closure.artifact===16989565696 && proof.receipt.target===input.previous && proof.receipt.active==='bundled'
    && R.same(proof.receipt.served,candidate.assets) && R.same(proof.receipt.retained,candidate.bundled),
    'changed_versions');
  check(await P.readback(proof.receipt,proof.pin,web)===8,'resources');
  // Reconstruct the historical preparation digest without submitting a command.
  const decision=await A.review({api:read,env,input,fetchImpl,dispatch:async()=>H.origin(failed)});
  const binding=R.digest({decision,pin:candidate});
  check(binding===reviewed&&decision.publisher.record_sha256==='8db28ed5dc631c3fac5fa14523f0e98e28b7e7648f3505a3e0eb0503610d447e','changed_binding');
  await inventory();
  await original(parent,false);
  await original(child,true);
  return {failed:parent,job,skipped_child:child,base:input.base,slot:input.slot,pr:input.pr,source:input.source,binding,
    publication_archives:[ref,closure],https_resources:8,publish_confirmed:false,
    current_pointer:'unverified',perform_actions:false};
}
module.exports={evidence,shape,refusal};
