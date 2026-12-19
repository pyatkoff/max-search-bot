'use strict';
// Accept only the independently proved, original #2067 continuation.
// This module is a reader. The failed child must remain a failed child.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const C=require('./release_slot_close');
const check=R.requireValue;
const release='836805d3617391c47659e6acdb550624010a6050';
const branch='ops/recover-pr2067-terminal-20261216';
const base='1ac8d1e730470dd1454a61ae138677706f82e75d';
const owner=226193297;
const publication=49696262569, failed=49696595073;
const pin=Object.freeze({"run":49778694535,"job":153355950220,"observer":49778694550,"observerJob":153355950358,"hash":"8d99859101a4cefad20fe31f5946830f627abcd92b849eec6312eb745ffb49d8","artifact":16989565696,"digest":"sha256:53866daa0655f5bdb1aff8b32b39c94c8d9fad26b9692141ca7fbc64fb86e075","observerArtifact":16989162810,"observerDigest":"sha256:ad98b4dd1e4e19947b585937ee00c53470e762f49d9bcf17d3d9f7e36e28dc2f"});
const installation='ec9c6b4bad1d22cc2bc5a629c9720896cfd741109c190fee373e2f4426842b80';
const planHash='c76a07c0b32b740b63eb82d2a4a6555a4dd7f09401eb86dba40b30826a2a58ff';
const readingHash='b170f24ecfeb9f000d5401770dbaeed7c3d3d96c25ffea45d6bee717c14ab604';
const slot={comment_id:6930365076,owner_id:owner,updated_at:'2026-12-16T01:49:52Z'};
const terminal='PR2066: установлено, выпуск свободен';
function origin(run,id,workflow) {
  R.runIdentity(run,{id,attempt:1,head:release,workflow,branch,event:'push'});
  check(run.id===id && run.actor?.id===owner && run.triggering_actor?.id===owner &&
    A.repository(run.repository) && A.repository(run.head_repository) &&
    run.workflow_id===(workflow===R.CLOSER?404979772:454798596),'m3_recovery_origin');
}
function order(job,names) {
  let index=0;
  for(const name of names) {
    check(C.stepResult(job,name)==='success','m3_recovery_step');
    const n=job.steps.find(s=>s.name===name).number;
    check(Number.isSafeInteger(n)&&n>index,'m3_recovery_order');
    index=n;
  }
}
async function receipt(api,parent,child,recordDigest,transition) {
  const get=path=>api('GET',R.API_ROOT+path);
  check(recordDigest===installation && parent.id===publication && child.id===failed &&
    child.display_title==='m3-return:v1:49696262569:1','m3_recovery_target');
  H.ownerRun(parent,base,'publish',slot,true);
  R.runIdentity(child,{id:failed,attempt:1,head:base,workflow:R.CLOSER,event:'workflow_run',conclusion:'failure'});
  check(child.actor?.id===owner && child.triggering_actor?.id===owner && child.workflow_id===404979772 &&
    A.repository(child.repository) && A.repository(child.head_repository),'m3_failed_child');
  const list=async (id,kind)=>R.boundedList(await get('/actions/runs/'+id+
    (kind==='jobs'?'/attempts/1/jobs':'/artifacts')+'?per_page=100'),kind,'m3_incomplete');
  const original=await list(failed,'jobs');
  const failure=original.find(j=>j.id===153083282266);
  check(original.length===3 && failure?.name==='release-slot' && failure.conclusion==='failure' &&
    original.every(j=>j.run_id===failed&&j.head_sha===base&&j.run_attempt===1&&j.status==='completed'&&
      (j===failure||(j.conclusion==='skipped' && j.steps.length===0 &&
        (j.name==='configure'?j.id===153083362475:j.name==='release-slot-recovery'&&j.id===153083336459)))) &&
    new Set(original.map(j=>j.id)).size===3 &&
    C.stepResult(failure,'Prepare the exact release proof before terminal publication')==='failure' &&
    C.stepResult(failure,R.TERMINAL_BINDING_STEP)==='skipped' && C.stepResult(failure,R.TERMINAL_STEP)==='skipped' &&
    (await list(failed,'artifacts')).length===0,'m3_preparation_changed');
  const runs=R.boundedList(await get('/actions/runs?branch='+branch+'&event=push&per_page=100'),
    'workflow_runs','m3_recovery_inventory');
  for(const [id,workflow] of [[pin.run,R.CLOSER],[pin.observer,A.ROUTE]]) {
    const matches=runs.filter(r=>r.path===workflow);
    check(matches.length===1,'m3_recovery_count');
    origin(matches[0],id,workflow);
    origin(await get('/actions/runs/'+id),id,workflow);
  }
  async function checkJob(id,jobId,name,skipped,steps) {
    const jobs=await list(id,'jobs');
    const own=jobs.find(j=>j.id===jobId);
    check(jobs.length===3 && new Set(jobs.map(j=>j.name)).size===3 && own?.name===name &&
      jobs.every(j=>j.run_id===id&&j.run_attempt===1&&j.status==='completed'&&j.head_sha===release&&
        (j===own?j.conclusion==='success':skipped.includes(j.name)&&j.conclusion==='skipped'&&j.steps.length===0)),
      'm3_recovery_jobs');
    order(own,steps);
    return own;
  }
  await checkJob(pin.observer,pin.observerJob,'inspect-2067',['prepare','manager3-interface'],
    ['Authenticate the published interface and the exact reviewed inspection',
     'Read the original locked journal and both retained interfaces',
     'Check the exact journal after the successful publication','Preserve the read-only observation of the original publish']);
  const job=await checkJob(pin.run,pin.job,'release-slot-recovery',['configure','release-slot'],
    ['Prepare continuation of the original pre-write read refusal',R.TERMINAL_BINDING_STEP+pin.hash,R.TERMINAL_STEP]);
  check(job.steps.filter(s=>s.name.startsWith(R.TERMINAL_BINDING_STEP)).length===1,'m3_recovery_upload');
  const observations=await list(pin.observer,'artifacts');
  check(observations.length===1 && observations[0].id===pin.observerArtifact &&
    observations[0].digest===pin.observerDigest,'m3_observation_archive');
  const reading=await R.artifactJson(api,observations[0],'manager3-read.json',
    runs.find(r=>r.id===pin.observer),'manager3-observation-49696262569-'+pin.observer,{branch});
  check(R.digest(reading)===readingHash,'m3_observation_digest');
  const meta=await list(pin.run,'artifacts');
  check(meta.length===1&&meta[0].id===pin.artifact&&meta[0].digest===pin.digest,'m3_recovery_archive');
  const proof=await R.artifactJson(api,meta[0],R.PUBLICATION_FILE,
    runs.find(r=>r.id===pin.run),'manager3-rotation-recovery-'+pin.run+'-'+pin.hash,{branch});
  check(R.digest(proof)===pin.hash && proof.schema==='anytour.manager3-rotation-recovery-2067.v1' &&
    R.same(proof.origin,{source:release,run:pin.run,job:pin.job}) &&
    proof.expected_terminal===terminal && proof.installation===installation && proof.publish_confirmed===true &&
    R.digest(proof.plan)===planHash && R.digest(proof.observation.reading)===readingHash &&
    proof.observation.run===pin.observer && proof.observation.job===pin.observerJob &&
    proof.observation.artifact===pin.observerArtifact && proof.observation.digest===pin.observerDigest &&
    R.same(proof.plan.archives.at(-1),transition),'m3_recovery_proof');
  return {run:pin.run,job:pin.job,artifact:pin.artifact,digest:pin.digest};
}
// Across an APP transition count every operation. These two approved read-only
// jobs must each be present exactly once and both switch jobs must have skipped.
async function interval(api,runs) {
  const reads=[
    [49771861706,'dd6fd12f7c1fdbf6075382a80041e47972e57a16','prep/m3-reconcile-2067-1ac8d1e7','compare-originals',153332394836],
    [pin.observer,release,branch,'inspect-2067',pin.observerJob]
  ];
  for (const [id,head,ref,name,job] of reads) {
    const matches=runs.filter(r=>r.id===id);
    check(matches.length===1,'m3_read_count');
    const [run]=matches;
    R.runIdentity(run,{id,attempt:1,head,branch:ref,event:'push',workflow:A.ROUTE});
    check(run.actor?.id===owner && run.triggering_actor?.id===owner &&
      A.repository(run.repository) && A.repository(run.head_repository) &&
      run.workflow_id===454798596,'m3_read_origin');
    const rows=R.boundedList(await api('GET',R.API_ROOT+'/actions/runs/'+id+
      '/attempts/1/jobs?per_page=100'),'jobs','m3_read_inventory');
    check(rows.length===3 && new Set(rows.map(j=>j.name)).size===3 &&
      rows.every(j=>j.run_id===id && j.run_attempt===1 && j.head_sha===head && j.status==='completed' &&
        (j.name===name ? j.id===job && j.conclusion==='success' :
          ['prepare','manager3-interface'].includes(j.name) && j.conclusion==='skipped' && j.steps.length===0)),
    'm3_read_jobs');
  }
  return runs.filter(r=>!reads.some(row=>row[0]===r.id));
}
module.exports={receipt,interval};
