'use strict';
// Temporary branch only. The installed APP, the original UI PR and the
// reviewed recovery caller are three separate identities.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const check=value=>R.requireValue(value,'manager3_2110_restore');
const branch='prep/m3-return-2110-20261217';
const ref='refs/heads/'+branch;
const {input,observation,evidence,inventory,inputMerge,originalCI}=require('./manager3_proof_2110');
const base=input.base,review=branch;
const id=n=>Number.isSafeInteger(n)&&n>0;
const repositories=r=>A.repository(r.repository)&&A.repository(r.head_repository);
const jobPath=run=>'/actions/runs/'+run+'/attempts/1/jobs?per_page=100';
const bound=(j,run)=>id(j.id)&&j.run_id===run.id&&j.run_attempt===1&&j.head_sha===run.head_sha;
const ci=[
  ['regression-tests.yml','Regression tests','regression'],
  ['retired-domain-guard.yml','Retired domain guard','guard'],
  ['workspace-v2-visual-qa.yml','Workspace V2 visual QA','screenshots']
];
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

function request(env,event) {
  check(env.GITHUB_REF===ref&&env.GITHUB_EVENT_NAME==='workflow_dispatch'&&env.GITHUB_RUN_ATTEMPT==='1'&&
    env.GITHUB_REPOSITORY===R.REPOSITORY&&A.repository(event?.repository)&&event.sender?.id===A.OWNER&&
    env.GITHUB_REPOSITORY_ID===String(event.repository.id)&&env.GITHUB_ACTOR_ID===String(A.OWNER)&&
    env.GITHUB_WORKFLOW_REF===R.REPOSITORY+'/'+A.ROUTE+'@'+ref&&R.sha(env.GITHUB_SHA)&&env.GITHUB_SHA!==base&&
    env.GITHUB_WORKFLOW_SHA===env.GITHUB_SHA&&R.positive(env.GITHUB_RUN_ID)&&
    [branch,ref].includes(event.ref)&&['prepare','manager3-interface'].includes(env.GITHUB_JOB)&&R.object(event.inputs));
  const {grant_at,...fields}=event.inputs;
  const expected={...input,action:'restore',slot:{...input.slot,grant_at}};
  check(R.stamp(grant_at)&&grant_at>observation.ended&&R.same(fields,{
    action:'restore',previous:input.previous,pr_number:String(input.pr),core_sha:base,source_sha:input.source,
    version:input.version,slot_id:String(input.slot.comment_id),slot_updated_at:input.slot.updated_at}));
  return expected;
}

function active(run,command,source) {
  R.runIdentity(run,{id:command.run_id,attempt:1,head:source,workflow:A.ROUTE,event:'workflow_dispatch',
    branch,completed:false});
  const now=Date.now();
  check(id(run.id)&&run.workflow_id===454798596&&repositories(run)&&run.actor?.id===A.OWNER&&
    run.triggering_actor?.id===A.OWNER&&run.status==='in_progress'&&run.conclusion===null&&
    run.display_title==='m3-ui:v2:restore:6930365076:'+command.slot.grant_at&&
    (run.name==='Manager3 independent interface v2'||run.name===run.display_title)&&
    R.same(command,{...input,action:'restore',slot:{...input.slot,grant_at:command.slot.grant_at},
      ...H.origin(run,command.slot)})&&command.slot.grant_at>observation.ended&&
    Date.parse(run.created_at)<=now&&now<Date.parse(command.expires_at));
}

async function caller(api,env,event,command) {
  const get=path=>api('GET',R.API_ROOT+path);
  const source=env.GITHUB_SHA;
  const run=await get('/actions/runs/'+env.GITHUB_RUN_ID);
  const origin=H.origin(run,command.slot);
  active(run,{...command,...origin},source);
  check(String(run.id)===env.GITHUB_RUN_ID&&R.same(command,request(env,event)));
  const number=await sourceProof(get,source,command.slot.grant_at);
  const pr=await get('/pulls/'+number);
  check(number!==input.pr&&pr.number===number&&pr.state==='open'&&pr.merged===false&&pr.draft===false&&
    pr.mergeable===true&&['clean','unstable'].includes(pr.mergeable_state)&&
    pr.head?.ref===branch&&pr.head.sha===source&&A.repository(pr.head.repo)&&
    pr.base?.ref==='main'&&pr.base.sha===base&&A.repository(pr.base.repo)&&R.sha(pr.merge_commit_sha));
  const merge=await get('/git/commits/'+pr.merge_commit_sha),head=await get('/git/commits/'+source);
  check(merge.sha===pr.merge_commit_sha&&head.sha===source&&R.sha(head.tree.sha)&&merge.tree.sha===head.tree.sha&&
    R.same(merge.parents.map(p=>p.sha),[base,source]));
  const all=R.boundedList(await get('/actions/runs?head_sha='+source+'&per_page=100'),'workflow_runs','incomplete');
  check(all.filter(r=>r.id===run.id).length===1&&
    all.every(r=>r.id===run.id||(r.status==='completed'&&['success','skipped'].includes(r.conclusion))));
  const jobs=R.boundedList(await get(jobPath(run.id)),'jobs','incomplete');
  check(jobs.length===(env.GITHUB_JOB==='prepare'?1:2)&&new Set(jobs.map(j=>j.name)).size===jobs.length&&
    jobs.some(j=>j.name===env.GITHUB_JOB)&&jobs.every(j=>bound(j,run)&&(j.name===env.GITHUB_JOB?
      j.status==='in_progress'&&j.conclusion===null&&id(j.runner_id):
      j.name==='prepare'&&j.status==='completed'&&j.conclusion==='success')));
  for(const [name,sha] of [[branch,source],['main',base]]) {
    const row=await get('/git/ref/heads/'+name);
    check(row.ref==='refs/heads/'+name&&row.object?.type==='commit'&&row.object.sha===sha);
  }
  active(await inventory(api,run.id),{...command,...origin},source);
  return {run,origin};
}

async function authorize(api,env,event) {
  const command=request(env,event);
  const decision=await A.review({api,env,fetchImpl:fetch,input:command,
    dispatch:async()=>(await caller(api,env,event,command)).origin});
  check(decision.publisher.merge===inputMerge&&R.same(decision.publisher.ci,originalCI));
  return decision;
}

// Only the failed restore with its authenticated no-write observation.
// No APP lease, generic CLI admission or other UI can use this.
async function reconcile(api,runs,context,binding,location) {
  const current=context.manager3;
  check(!context.publisher&&context.repository===R.REPOSITORY&&context.prNumber===input.pr&&
    context.headSha===input.source&&context.baseSha===base&&binding.owner_id===input.slot.owner_id&&
    binding.comment_id===input.slot.comment_id&&runs.length===2&&
    R.same(runs.map(r=>r.id).sort(),[50074856522,50087932846])&&
    (current? !context.review2110 : context.review2110===true));
  const row=await evidence(api,location,current,runs);
  if(current){
    const source=await api('GET',R.API_ROOT+'/git/ref/heads/'+branch);
    check(source.ref===ref&&source.object?.type==='commit'&&R.sha(source.object.sha)&&source.object.sha!==base);
    active(row,current,source.object.sha);
  } else check(row===null);
  return [{run:50074856522,state:'confirmed'},{run:50087932846,state:'observed_no_write'}];
}
module.exports={request,active,caller,authorize,reconcile,base,ref,branch};
