'use strict';

// One failed switch. Preserve its failure and require the separately reviewed,
// post-expiry observation of both journals. No permission to repeat a command.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const check=value=>R.requireValue(value,'manager3_write_unknown');
const base='dbbf09fc91408d1b6be046743677cd0621c0cbac';
const inspector='70cb436fd80bc257abbf15990bb5f7a962f2752d';
const branch='ops/inspect-pr2124-20261217';
const failed=50182456144;
const ref={
  run:50188095982,artifact:17177938815,
  digest:'sha256:e7e6a254236302a066028d2a4d8018b112181ea5ce9587db7c1cc522d05dc037'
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
    meta.name===name && meta.size_in_bytes===1693 && meta.created_at==='2026-12-17T23:59:47Z' &&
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
  check(run.display_title==='m3-ui:v2:publish:6930365076:2026-12-17T23:22:40Z' &&
    run.created_at==='2026-12-17T23:23:03Z' && run.updated_at==='2026-12-17T23:25:11Z' &&
    fingerprint(jobs)==='365655d20858f8441ebf6d0a3daa16bb47be39e0059097b043e613dd16aa8b4d');
  const get=path=>api('GET',R.API_ROOT+path);
  const list=async(path,key)=>R.boundedList(await get(path+'?per_page=100'),key,'manager3_write_unknown');
  check(!(await list('/actions/runs/'+failed+'/artifacts','artifacts')).length);
  const root='/actions/runs/'+ref.run;
  const reading=await get(root);
  native(reading,branch,inspector,ref.run,'push','success');
  check(reading.created_at==='2026-12-17T23:59:01Z' && reading.created_at>'2026-12-17T23:52:40Z' &&
    reading.updated_at==='2026-12-17T23:59:50Z' && reading.display_title==="m3-ui:v2:::" &&
    fingerprint(await list(root+'/attempts/1/jobs','jobs'))===
      'df3031b8e1e377bfd167630ee91913e53188746e49bb8df6296ff097573ed06a');
  const value=await archive(api,reading,await list(root+'/artifacts','artifacts'));
  // This digest was fixed in the reviewed inspection before any server read.
  // It includes both full intent lists, writer, current and retained assets.
  check(R.digest(value)==='0becc8859694687a70092cbb88b49ce1b02d8ba856ca4f3a215b3623fc0a0e69' &&
    value.schema==='anytour.manager3-inspect-2124.v1' && value.phase==='observed' &&
    value.installed===base && value.active==='bundled' && value.sequence===19 &&
    value.server_active==='bundled' && value.server_sequence===2 && value.php_assets===8 &&
    value.failed_run_in_journal===false && value.pending===false && value.perform_actions===false);
  check(R.same(reading,await get(root)));
}
module.exports={confirm};
