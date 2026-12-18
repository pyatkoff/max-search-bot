'use strict';

// One failed switch. Preserve its failure and require the separately reviewed,
// post-expiry observation of both journals. No permission to repeat a command.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const check=value=>R.requireValue(value,'manager3_write_unknown');
const base='d725f69297d0118576ddbe7d9e905d7283288ce0';
const inspector='f8c0478809d60e21c85f3bab323b11c49382384a';
const branch='ops/inspect-pr2131-20261218';
const failed=50195204461;
const ref={
  run:50199932392,artifact:17183582613,
  digest:'sha256:0d982788aa8738cbe2aea9f296f1944749f262024b14897e432ee524d0c899af'
};
const name='manager3-observation-'+failed+'-'+ref.run;
const member='manager3-read.json';

function native(run,branch,sha,id,event,conclusion) {
  R.runIdentity(run,{id,attempt:1,head:sha,workflow:A.ROUTE,event,branch,conclusion});
  check(run.id===id && run.workflow_id===454798596 && A.repository(run.repository) &&
    A.repository(run.head_repository) && run.actor?.id===A.OWNER && run.triggering_actor?.id===A.OWNER);
}

// Includes the precise names, step results and timestamps, including both
// zero-step skipped writer jobs on the observation.
function fingerprint(jobs) {
  const projection=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps}));
  return R.digest(projection.sort((a,b)=>a.id-b.id));
}

async function archive(api,run,rows) {
  const [meta]=rows;
  check(rows.length<=1 && (!meta || (meta.id===ref.artifact && meta.digest===ref.digest &&
    meta.name===name && meta.size_in_bytes===1693 && meta.created_at==='2026-12-18T01:19:09Z' &&
    meta.workflow_run?.id===run.id && meta.workflow_run.head_sha===inspector &&
    meta.workflow_run.head_branch===branch && typeof meta.expired==='boolean')));
  // A failed download or early disappearance can never select a copy.
  if(meta && !meta.expired) return R.artifactJson(api,meta,member,run,name,{branch});
  check(Date.now()>=Date.parse(run.updated_at)+7*86400000);
  const bytes=await require('./manager3_operation_state').readCopy(api,ref);
  return R.archiveJson(bytes,member);
}

async function confirm(api,run,jobs) {
  native(run,'main',base,failed,'workflow_dispatch','failure');
  check(run.display_title==='m3-ui:v2:publish:6930365076:2026-12-18T00:44:54Z' &&
    run.created_at==='2026-12-18T00:45:24Z' && run.updated_at==='2026-12-18T00:48:05Z' &&
    fingerprint(jobs)==='d6a2c1d5fd73e646266ad004862c6fcf53ded2567794fd3bc3b5b8517334f266');
  const get=path=>api('GET',R.API_ROOT+path);
  const list=async(path,key)=>R.boundedList(await get(path+'?per_page=100'),key,'manager3_write_unknown');
  check(!(await list('/actions/runs/'+failed+'/artifacts','artifacts')).length);
  const root='/actions/runs/'+ref.run;
  const reading=await get(root);
  native(reading,branch,inspector,ref.run,'push','success');
  check(reading.created_at==='2026-12-18T01:18:00Z' && reading.created_at>'2026-12-18T01:14:54Z' &&
    reading.updated_at==='2026-12-18T01:19:12Z' && reading.display_title==="m3-ui:v2:::" &&
    fingerprint(await list(root+'/attempts/1/jobs','jobs'))===
      'bec5ceb07c5d0937b3b94a6501a33829303b5891c37c6871ac20808820694a2f');
  const value=await archive(api,reading,await list(root+'/artifacts','artifacts'));
  // This digest was fixed in the reviewed inspection before any server read.
  // It includes both full intent lists, writer, current and retained assets.
  check(R.digest(value)==='3b4426b7cd72cb7576b69e2c2ad23927191fa1ebbae3a4668e82c78426d615f5' &&
    value.schema==='anytour.manager3-inspect-2131.v1' && value.phase==='observed' &&
    value.installed===base && value.active==='bundled' && value.sequence===19 &&
    value.server_active==='bundled' && value.server_sequence===2 && value.php_assets===8 &&
    value.failed_run_in_journal===false && value.pending===false && value.perform_actions===false);
  check(R.same(reading,await get(root)));
}
module.exports={confirm};
