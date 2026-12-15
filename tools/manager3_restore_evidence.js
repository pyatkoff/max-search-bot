'use strict';
// Read-only investigation. No release, slot change, dispatch or installation.
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const R=require('./deployment_release');
const C=require('./release_slot_close');
const P=require('./manager3_app_publish');
const check=R.requireValue;
const input={
  "action": "restore",
  "pr": 2053,
  "slot": {
    "comment_id": 6930365076,
    "owner_id": 226193297,
    "updated_at": "2026-12-15T12:31:38Z"
  },
  "base": "99302834933c9154587458ab3c2a6c2fb0d43657",
  "source": "7ba5fc12fe24e147228c3d5bc55f03f5a666be22",
  "version": "12a4fae0b9571622688abf67da2eea467af92a78eff19600772fd31894755e73-7b45c396ed991a1224bd4608a7671efbe3d95307da9d0e3010c15e9a32345e21",
  "previous": "847b9e6b462a93088a607fe79baee89599f1d3a94b3eece2a6b5f5400e01a2c4-7b45c396ed991a1224bd4608a7671efbe3d95307da9d0e3010c15e9a32345e21"
};
const parent=49540655324, child=49541171375, job=152529464113;
const expected=[
  "2026-12-15T12:34:02.2287153Z   PREPARED_BINDING: 5326c9b3aaa73efc5139eec0ada3b2958eb6cea9a2746695fc318d1a7bd3a7a5",
  "2026-12-15T12:34:43.7284430Z Manager3 stopped. Retain #1122 and reconcile before any further operation. unconfirmed",
  "2026-12-15T12:34:43.9168970Z Manager3 delivery stopped: JSONDecodeError",
  "2026-12-15T12:34:43.9335971Z ##[error]Process completed with exit code 1.",
  "2026-12-15T12:34:44.0686083Z ##[error]No files were found with the provided path: /home/runner/work/_temp/manager3-result.json. No artifacts will be uploaded."
];
const reviewed='5326c9b3aaa73efc5139eec0ada3b2958eb6cea9a2746695fc318d1a7bd3a7a5';

function refusal(lines) {
  check(R.same(lines,expected),'unrecognized_failure');
}
function shape(r,jobs,tail) {
  const role=tail?child:parent;
  const title=tail?'m3-return:v1:49540655324:1':'m3-ui:v1:restore:6930365076:2026-12-15T12:31:38Z';
  R.runIdentity(r,{id:role,attempt:1,head:input.base,workflow:tail?R.CLOSER:A.ROUTE,
    event:tail?'workflow_run':'workflow_dispatch',conclusion:tail?'skipped':'failure'});
  check(A.repository(r.repository)&&A.repository(r.head_repository)&&r.display_title===title&&
    r.workflow_id===(tail?404979772:454798596)&&r.created_at===(tail?'2026-12-15T12:34:51Z':'2026-12-15T12:32:00Z')&&
    r.updated_at===(tail?'2026-12-15T12:34:53Z':'2026-12-15T12:34:48Z'),'changed_origin');
  const required=tail?{
    'release-slot-recovery':[152530456878,'skipped'],configure:[152530458042,'skipped'],'release-slot':[152530520906,'skipped']
  }:{prepare:[152528644491,'success'],'manager3-interface':[job,'failure']};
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
    check(R.same(runs.map(r=>r.id).sort(),[49538479731,49539748819,parent])&&runs.every(r=>r.run_attempt===1&&
      r.status==='completed'&&r.conclusion===(r.id===parent?'failure':'success')),'changed_inventory');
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
    H.ownerRun(r,input.base,'publish',item.proof.slot,true);
    check(item.ref.digest===digest,'changed_zip');
    publications.push(item);
  }
  const [a,b]=publications.map(x=>x.proof);
  check(a.receipt.target===input.previous&&a.receipt.active==='bundled'&&b.receipt.active===input.previous&&
    b.receipt.target===input.version&&R.same(a.receipt.served,b.receipt.retained),'changed_versions');
  check(await P.readback(b.receipt,b.pin,web)===8,'resources');
  // Reconstruct the historical preparation digest without submitting a command.
  const decision=await A.review({api:read,env,input,fetchImpl,dispatch:async()=>H.origin(failed)});
  const binding=R.digest({decision,pin:b.pin});
  check(binding===reviewed&&decision.publisher.record_sha256==='1e211ed6af85b423e09edfb6ff9ff67126ddb736751fbe882b1c5e284aa40189','changed_binding');
  await inventory();
  await original(parent,false);
  await original(child,true);
  return {failed:parent,job,skipped_child:child,base:input.base,slot:input.slot,pr:input.pr,source:input.source,binding,
    publication_archives:publications.map(x=>x.ref),https_resources:8,restore_confirmed:false,
    current_pointer:'unverified',perform_actions:false};
}
module.exports={evidence,shape,refusal};
