'use strict';

// This continuation is a push creating one ref, not a workflow_dispatch,
// a create event, a fast-forward or a rerun. All observations are reads.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const check=R.requireValue;
const base='46319c70a6d9560eed855f815a1da5fad2c5a034';
const review='prep/inspect-pr2144-20261218',branch='ops/inspect-pr2144-20261218';
const ref='refs/heads/'+branch;
const routes={
  [A.ROUTE]:{id:454798596,job:'inspect-2144',skipped:['prepare','manager3-interface']}
};
const ci=[
  ['regression-tests.yml','Regression tests','regression'],
  ['retired-domain-guard.yml','Retired domain guard','guard'],
  ['workspace-v2-visual-qa.yml','Workspace V2 visual QA','screenshots']
];
const id=n=>Number.isSafeInteger(n)&&n>0;
const jobPath=run=>'/actions/runs/'+run+'/attempts/1/jobs?per_page=100';
const bound=(j,run)=>id(j.id)&&j.run_id===run.id&&j.run_attempt===1&&j.head_sha===run.head_sha;
const repositories=r=>A.repository(r.repository)&&A.repository(r.head_repository);

function context(env,event,workflow,job) {
  const source=env.GITHUB_SHA;
  check(Object.hasOwn(routes,workflow)&&routes[workflow].job===job&&env.GITHUB_JOB===job
    &&env.GITHUB_REPOSITORY===R.REPOSITORY&&A.repository(event?.repository)
    &&env.GITHUB_REPOSITORY_ID===String(event.repository.id)&&env.GITHUB_ACTOR_ID===String(A.OWNER)
    &&event.sender?.id===A.OWNER&&env.GITHUB_EVENT_NAME==='push'&&env.GITHUB_RUN_ATTEMPT==='1'
    &&R.positive(env.GITHUB_RUN_ID)&&R.sha(source)&&source!==base&&source!=='0'.repeat(40)
    &&env.GITHUB_REF===ref&&env.GITHUB_WORKFLOW_REF===R.REPOSITORY+'/'+workflow+'@'+ref
    &&env.GITHUB_WORKFLOW_SHA===source&&event.ref===ref&&event.after===source
    &&event.before==='0'.repeat(40)&&event.created===true&&event.deleted===false&&event.forced===false,
  'publish_origin_context');
}

async function sourceProof(get,source,created) {
  const relation=await get('/compare/'+base+'...'+source+'?per_page=1');
  check(relation.status==='ahead'&&relation.behind_by===0&&relation.merge_base_commit?.sha===base,
    'publish_origin_ancestry');
  const page=await get('/actions/runs?head_sha='+source+'&event=pull_request&per_page=100');
  const runs=R.boundedList(page,'workflow_runs','publish_origin_ci_inventory');
  let number;
  for(const [file,name,aggregate] of ci) {
    const path=R.PREFIX+file;
    const matches=runs.filter(r=>r.path===path||r.name===name);
    check(matches.length===1,'publish_origin_ci_count');
    const [run]=matches;
    R.runIdentity(run,{id:run.id,attempt:1,head:source,workflow:path,event:'pull_request',branch:review});
    const links=run.pull_requests;
    check(id(run.id)&&id(run.workflow_id)&&run.name===name&&repositories(run)
      &&R.stamp(run.updated_at)&&run.created_at<=run.updated_at&&run.updated_at<=created
      &&Array.isArray(links)&&links.length===1&&id(links[0].number)&&(!number||links[0].number===number)
      &&links[0].head?.ref===review&&links[0].head.sha===source&&links[0].head.repo?.id===1342493152
      &&links[0].base?.ref==='main'&&links[0].base.sha===base&&links[0].base.repo?.id===1342493152,
    'publish_origin_ci_binding');
    number=links[0].number;
    const jobs=R.boundedList(await get(jobPath(run.id)),'jobs','publish_origin_ci_jobs');
    const own=jobs.filter(j=>j.name===aggregate);
    check(own.length===1&&own[0].conclusion==='success'&&jobs.every(j=>bound(j,run)
      &&j.status==='completed'&&['success','skipped'].includes(j.conclusion)),'publish_origin_ci_result');
  }
  return number;
}

// The native observation job itself can be pending on the reviewed
// commit. Require the exact green PR runs above and reject any unrelated
// pending or failed Actions producer, including on an otherwise clean PR.
async function current(get,source,runId,number) {
  // The PR number is first bound by all three native CI runs. Require
  // exactly that open review from the pinned head and repository as well.
  const reviews=await get('/pulls?state=open&base=main&head='+encodeURIComponent('pyatkoff:'+review)+'&per_page=100');
  const matches=pr=>pr?.number===number&&pr.state==='open'&&pr.draft===false
    &&pr.head?.ref===review&&pr.head.sha===source&&A.repository(pr.head.repo)
    &&pr.base?.ref==='main'&&pr.base.sha===base&&A.repository(pr.base.repo);
  check(Array.isArray(reviews)&&reviews.length===1&&matches(reviews[0]),'publish_origin_review');
  const pr=await get('/pulls/'+number);
  check(matches(pr)&&pr.merged===false&&pr.mergeable===true&&
    ['clean','unstable'].includes(pr.mergeable_state),'publish_origin_pr');
  const runs=R.boundedList(await get('/actions/runs?head_sha='+source+'&per_page=100'),
    'workflow_runs','publish_origin_all_runs');
  const native=runs.filter(r=>r.status!=='completed');
  check(native.some(r=>r.id===runId)&&new Set(native.map(r=>r.path)).size===native.length&&
    native.every(r=>Object.hasOwn(routes,r.path)&&r.workflow_id===routes[r.path].id&&r.run_attempt===1&&
      r.head_sha===source&&r.head_branch===branch&&r.event==='push'&&repositories(r)&&
      ['queued','in_progress','waiting','requested','pending'].includes(r.status)&&r.conclusion===null&&
      r.actor?.id===A.OWNER&&r.triggering_actor?.id===A.OWNER)&&
    runs.every(r=>r.status!=='completed'||['success','skipped'].includes(r.conclusion)), 'publish_origin_foreign_run');
  for(const [name,sha] of [[review,source],[branch,source],['main',base]]) {
    const head=await get('/git/ref/heads/'+name);
    check(head.ref==='refs/heads/'+name&&head.object?.type==='commit'&&head.object.sha===sha,
      'publish_origin_ref');
  }
}

async function snapshot(get,workflow,source,run,seen) {
  const route=routes[workflow];
  const page=await get('/actions/workflows/'+workflow.slice(R.PREFIX.length)+'/runs?branch='+branch+'&event=push&per_page=100');
  const runs=R.boundedList(page,'workflow_runs','publish_origin_inventory');
  check(runs.length===1,'publish_origin_replay');
  const native=await get('/actions/runs/'+run);
  for(const row of [native,runs[0]]) {
    R.runIdentity(row,{id:run,attempt:1,head:source,workflow,event:'push',branch,completed:false});
    check(row.id===run&&row.workflow_id===route.id&&repositories(row)&&row.actor?.id===A.OWNER
      &&row.triggering_actor?.id===A.OWNER&&['queued','in_progress'].includes(row.status)
      &&row.created_at===native.created_at,'publish_origin_run');
  }
  check(!seen.created||seen.created===native.created_at,'publish_origin_changed');
  seen.created=native.created_at;

  // A queued summary can lag the runner. Only the exact assigned job and
  // both zero-step skipped siblings prove this original attempt is active.
  const jobs=R.boundedList(await get(jobPath(run)),'jobs','publish_origin_jobs');
  const names=new Set(jobs.map(j=>j.name));
  check(names.size===jobs.length&&[...seen.jobs.keys()].every(name=>names.has(name)),'publish_origin_changed');
  let ready=jobs.length===3;
  for(const j of jobs) {
    const own=j.name===route.job,prior=seen.jobs.get(j.name);
    check((own||route.skipped.includes(j.name))&&bound(j,native)&&(!prior||prior.id===j.id),
      'publish_origin_job');
    const queued=j.status==='queued'&&j.conclusion===null;
    if(own) {
      check((queued||(j.status==='in_progress'&&j.conclusion===null))
        &&(!prior||prior.status==='queued'||!queued)
        &&(j.runner_id===0||j.runner_id===null||id(j.runner_id))
        &&(!prior?.runner_id||prior.runner_id===j.runner_id),'publish_origin_runner');
      if(queued||!id(j.runner_id))ready=false;
    } else {
      check(Array.isArray(j.steps)&&j.steps.length===0
        &&((queued&&prior?.status!=='completed')||(j.status==='completed'&&j.conclusion==='skipped')),
      'publish_origin_sibling');
      if(queued)ready=false;
    }
    seen.jobs.set(j.name,{id:j.id,status:j.status,runner_id:j.runner_id});
  }
  return ready;
}

async function origin({api,env,event,workflow,job,sleep=require('node:timers/promises').setTimeout,now=()=>performance.now()}) {
  context(env,event,workflow,job);
  const source=env.GITHUB_SHA,run=Number(env.GITHUB_RUN_ID);
  const seen={jobs:new Map()};
  const get=path=>api('GET',R.API_ROOT+path);
  // Only delayed Jobs snapshots share this deadline. The subsequent PR,
  // CI and branch reads retain the ordinary per-request transport budget.
  const deadline=now()+30000,signal=AbortSignal.timeout(30000);
  const poll=async path=>{
    check(now()<deadline&&!signal.aborted,'publish_origin_timeout');
    const result=await api('GET',R.API_ROOT+path,undefined,false,signal);
    check(now()<deadline&&!signal.aborted,'publish_origin_timeout');
    return result;
  };
  for(const delay of [0,2000,4000,8000]) {
    check(now()+delay<deadline,'publish_origin_timeout');
    if(delay)await sleep(delay);
    if(await snapshot(poll,workflow,source,run,seen)) {
      const number=await sourceProof(get,source,seen.created);
      await current(get,source,run,number);
      return {source,run,number,job:seen.jobs.get(job).id};
    }
  }
  throw new R.Refusal('publish_origin_timeout');
}
module.exports={origin};
