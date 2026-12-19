'use strict';
// This is evidence for one historical failure. Never infer a clean state
// from a timeout, a lock error, or absence of an archive on its own.
const R=require('./deployment_release');
const check=ok=>R.requireValue(ok,'manager3_write_unknown');
const base='e61003f122740cf748f3de064f15a00a763c8f7d';
const inspector='7d7f9273194a129f3f94df7e051b3ef2b1653f10';
const branch='ops/inspect-pr2079-20261216';
const observation=49893133267;
const artifact=17042892588;
const digest='sha256:906acaef802e2e3d4e39f32276ba037bfbb1ee638dc14c97b15cb4e672cb37d6';

function native(run,branch,sha,id,event,conclusion) {
  const A=require('./manager3_app_admission');
  check(run.id===id&&run.head_sha===sha&&run.head_branch===branch&&run.workflow_id===454798596&&
    run.path===A.ROUTE&&run.run_attempt===1&&run.status==='completed'&&run.conclusion===conclusion&&
    run.event===event&&A.repository(run.repository)&&A.repository(run.head_repository)&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER);
}

function fingerprint(jobs) {
  // Include all original step numbers, timestamps, outcomes, and skipped jobs.
  const nativeJobs=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps}));
  return R.digest(nativeJobs.sort((a,b)=>a.id-b.id));
}

async function confirm(api,run,jobs) {
  native(run,'main',base,49875425629,'workflow_dispatch','failure');
  check(run.display_title==='m3-ui:v2:publish:6930365076:2026-12-16T18:43:27Z'&&
    run.created_at==='2026-12-16T18:43:56Z'&&run.updated_at==='2026-12-16T18:46:14Z'&&
    fingerprint(jobs)==='cba1e74e5f8c25d5728aac3647e0d242770062c51316b31876b83c238efad1ca');
  const get=path=>api('GET',R.API_ROOT+path);
  const list=async(path,key)=>R.boundedList(await get(path+'?per_page=100'),key,'manager3_write_unknown');
  check(!(await list('/actions/runs/'+run.id+'/artifacts','artifacts')).length);
  const root='/actions/runs/'+observation;
  const reading=await get(root);
  native(reading,branch,inspector,observation,'push','success');
  check(reading.created_at==='2026-12-16T20:08:32Z'&&reading.created_at>'2026-12-16T19:13:27Z'&&
    reading.updated_at==='2026-12-16T20:09:19Z'&&fingerprint(await list(root+'/attempts/1/jobs','jobs'))===
    'c278718b17219207cf2bc25e863211f28a2bd62421a5fb301e58916569d8da42');
  const files=await list(root+'/artifacts','artifacts');
  const name='manager3-observation-49875425629-'+observation;
  check(files.length===1&&files[0].id===artifact&&files[0].digest===digest);
  const value=await R.artifactJson(api,files[0],'manager3-read.json',reading,name,{branch});
  check(R.digest(value)==='2aef1cfb4a2a59950f133877497d79a535f54c9bef55e2ca972b179aeaa398b2'&&
    value.installed===base&&value.active==='bundled'&&value.sequence===11&&value.phase==='observed'&&
    value.failed_run_in_journal===false&&value.pending===false&&value.perform_actions===false);
  check(R.same(reading,await get(root)));
}
module.exports={confirm};
