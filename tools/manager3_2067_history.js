'use strict';

// Immutable evidence for #2067 only. A failed preparation is never a successful
// terminal. This reader cannot authorize an operation or change the publisher.
const R = require('./deployment_release');
const C = require('./release_slot_close');
const A = require('./manager3_app_admission');
const H = require('./manager3_app_history');
const check = R.requireValue;
const base = '1ac8d1e730470dd1454a61ae138677706f82e75d';
const slot = {comment_id:6930365076, owner_id:226193297, updated_at:'2026-12-16T01:49:52Z'};
const parent = 49696262569, closer = 49696595073, job = 153083282266;
const archive = {artifact:16952872964,
  digest:'sha256:b37abb6fe3d8d549506bb4d87b9d30859d1c7c4e210a33ddf90a8d460c908848'};
const title = 'm3-return:v1:'+parent+':1';
const checkout = 'Checkout exact installed release tools without persisted credentials';
const steps = [
  [1,'Set up job','success'],
  [2,checkout,'success'],
  [3,'Prepare the exact release proof before terminal publication','failure'],
  [4,R.TERMINAL_BINDING_STEP,'skipped'],
  [5,R.TERMINAL_STEP,'skipped'],
  [10,'Post '+checkout,'success'],
  [11,'Complete job','success']
];

function failureJobs(data) {
  const jobs = R.boundedList(data,'jobs','manager3_2067_jobs');
  C.verifyConfigure(data,{run:closer,sha:base,configure:'skipped'});
  const expected = new Map([['release-slot',job],['configure',153083362475],
    ['release-slot-recovery',153083336459]]);
  check(jobs.length===expected.size && jobs.every(j=>j.id===expected.get(j.name)
    && j.run_id===closer && j.head_sha===base && j.run_attempt===1 && j.status==='completed'
    && Array.isArray(j.steps) && (j.id===job ? j.conclusion==='failure' && j.runner_id===1000381975
      : j.conclusion==='skipped' && j.steps.length===0)), 'manager3_2067_jobs');
  const failed = jobs.find(j=>j.id===job);
  check(failed.steps.length===steps.length && steps.every(([number,name,result],i)=>
    failed.steps[i].number===number && failed.steps[i].name===name && C.stepResult(failed,name)===result),
  'manager3_2067_steps');
}

function failureLog(log) {
  // The generic "unknown" line alone says nothing about whether a write ran.
  check(typeof log==='string' || Buffer.isBuffer(log),'manager3_2067_log');
  const relevant = log.toString('utf8').split(/\r?\n/).filter(line=>
    line.includes('manager3_return=') || line.includes('##[error]'));
  check(R.same(relevant,[
    '2026-12-16T01:53:00.7634288Z manager3_return=unconfirmed reconcile original attempt; do not retry unknown',
    '2026-12-16T01:53:00.7712433Z ##[error]Process completed with exit code 1.'
  ]),'manager3_2067_log');
}

async function originalFailure(api) {
  const get = path=>api('GET',R.API_ROOT+path);
  const runs = event=>H.readRuns(get,'/actions/runs?head_sha='+base+'&event='+event,'manager3_2067_runs');
  const dispatches = await runs('workflow_dispatch');
  check(dispatches.every(r=>typeof r.path==='string' && r.event==='workflow_dispatch' && r.head_sha===base),
    'manager3_2067_dispatches');
  const requests = dispatches.filter(r=>r.path===A.ROUTE);
  const children = await runs('workflow_run');
  check(children.every(r=>typeof r.path==='string' && typeof r.display_title==='string' &&
    r.event==='workflow_run' && r.head_sha===base),'manager3_2067_children');
  const returns = children.filter(r=>r.id===closer || (r.path===R.CLOSER &&
    r.display_title.startsWith('m3-return:')));
  check(requests.length===1 && requests[0].id===parent && returns.length===1 && returns[0].id===closer,
    'manager3_2067_inventory');
  const request = await get('/actions/runs/'+parent);
  const failure = await get('/actions/runs/'+closer);
  for (const r of [requests[0],request]) {
    H.ownerRun(r,base,'publish',slot,true);
    check(r.id===parent && r.workflow_id===454798596 && r.created_at==='2026-12-16T01:50:32Z'
      && r.updated_at==='2026-12-16T01:52:50Z','manager3_2067_parent');
  }
  for (const r of [returns[0],failure]) {
    R.runIdentity(r,{id:closer,attempt:1,head:base,workflow:R.CLOSER,event:'workflow_run',conclusion:'failure'});
    check(r.id===closer && r.workflow_id===404979772 && A.repository(r.repository) && A.repository(r.head_repository)
      && r.display_title===title && r.actor?.id===slot.owner_id && r.triggering_actor?.id===slot.owner_id
      && r.created_at==='2026-12-16T01:52:52Z' && r.updated_at==='2026-12-16T01:53:03Z','manager3_2067_closer');
  }
  const path = '/actions/runs/'+closer;
  failureJobs(await get(path+'/attempts/1/jobs?per_page=100'));
  const archives = async id=>R.boundedList(await get('/actions/runs/'+id+'/artifacts?per_page=100'),
    'artifacts','manager3_2067_archives');
  check((await archives(closer)).length===0,'manager3_2067_unexpected_proof');
  const published = R.boundedList(await get('/actions/runs/'+parent+'/attempts/1/jobs?per_page=100'),
    'jobs','manager3_2067_publication');
  check(published.length===2 && published.every(j=>j.run_id===parent && j.head_sha===base &&
    j.run_attempt===1 && j.status==='completed' && j.conclusion==='success' &&
    ((j.id===153082177148 && j.name==='prepare') || (j.id===153082680955 && j.name==='manager3-interface'))),
  'manager3_2067_publication');
  const uploaded = await archives(parent);
  const [zip] = uploaded;
  check(uploaded.length===1 && zip.id===archive.artifact && zip.digest===archive.digest
    && zip.name==='manager3-confirmed-'+parent && zip.expired===false
    && zip.workflow_run?.id===parent && zip.workflow_run.head_sha===base
    && zip.workflow_run.head_branch==='main','manager3_2067_archive');
  check(typeof api.jobLog==='function','manager3_2067_log');
  failureLog(await api.jobLog(job));
  return {phase:'preparation_failed',closer,job,terminal:'skipped',parent,...archive};
}

module.exports = {originalFailure};

if (require.main===module) (async()=>{
  check(process.argv.length===2,'invalid_arguments');
  const read = R.makeReadApi(process.env.GITHUB_TOKEN);
  read.transientReads = false;
  const evidence = await originalFailure(read);
  process.stdout.write(R.wire({...evidence,perform_actions:false,current_slot:'unverified'}));
})().catch(()=>{
  console.error('Manager3 #2067 historical failure unconfirmed. Stop and retain the publisher.');
  process.exitCode = 1;
});
