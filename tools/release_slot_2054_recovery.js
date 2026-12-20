'use strict';
// The original diagnostics write is already present. The only possible
// mutation here is one strict terminal PATCH to the existing #1122 publisher.
// This review branch is never merged or used as an installation source.
const R=require('./deployment_release');
const C=require('./release_slot_close');
const A=require('./manager3_app_admission');
const P=R.unpublishedTerminalProfileForPr(2054);
const ok=R.requireValue;
const PREPARE='Prepare continuation of the original pre-write read refusal';
const TERMINAL='PR2054: установлено, выпуск свободен';
const REVIEW='prep/m3-close-2054-20261215';
const NEXT='prep/m3-verify-interval-2054-20261215';
const HEAD='3d69ed4b8a56277769f99676714fb2b4833237cf';
const TREE='84389b7ea5d830b9caba682958fd99377eb61003';
const REF='refs/heads/'+P.branch;
const get=(api,p)=>api('GET',R.API_ROOT+p);
const jobs=run=>'/actions/runs/'+run+'/attempts/1/jobs?per_page=100';
const list=(x,k)=>R.boundedList(x,k,'incomplete_2054_evidence');
const sameRepo=x=>A.repository(x.repository)&&A.repository(x.head_repository);
const id=n=>Number.isSafeInteger(n)&&n>0;
const goodJob=(j,r)=>id(j.id)&&j.run_id===r.id&&j.run_attempt===1&&j.head_sha===r.head_sha;
const required=[
  ['regression-tests.yml','Regression tests','regression'],
  ['retired-domain-guard.yml','Retired domain guard','guard'],
  ['workspace-v2-visual-qa.yml','Workspace V2 visual QA','screenshots']
];

function eventProof(env,e) {
  ok(env.GITHUB_REPOSITORY===R.REPOSITORY&&env.GITHUB_REPOSITORY_ID==='1342493152'&&
    env.GITHUB_EVENT_NAME==='push'&&env.GITHUB_REF===REF&&env.GITHUB_RUN_ATTEMPT==='1'&&
    env.GITHUB_WORKFLOW_REF===R.REPOSITORY+'/'+R.CLOSER+'@'+REF&&env.GITHUB_JOB==='release-slot-recovery'&&
    env.GITHUB_ACTOR_ID===String(P.owner_id)&&env.GITHUB_TRIGGERING_ACTOR==='pyatkoff'&&
    R.sha(env.GITHUB_SHA)&&env.GITHUB_SHA!==P.sha&&env.GITHUB_WORKFLOW_SHA===env.GITHUB_SHA&&
    R.positive(env.GITHUB_RUN_ID)&&A.repository(e?.repository)&&e.sender?.id===P.owner_id&&
    e.ref===REF&&e.before==='0'.repeat(40)&&e.after===env.GITHUB_SHA&&e.created===true&&
    e.forced===false&&e.deleted===false,'untrusted_2054_event');
}
async function ref(api,branch,sha) {
  const r=await get(api,'/git/ref/heads/'+branch);
  ok(r.ref==='refs/heads/'+branch&&r.object?.type==='commit'&&r.object.sha===sha,'changed_2054_ref');
}
async function reviewed(api,sha,branch,until,number) {
  await ref(api,branch,sha);
  const runs=list(await get(api,'/actions/runs?head_sha='+sha+'&event=pull_request&per_page=100'),'workflow_runs');
  const scope=branch===REVIEW?required:required.slice(0,2);
  ok(runs.length===scope.length,'changed_2054_ci');
  for(const [file,name,aggregate] of scope){
    const matches=runs.filter(r=>r.path===R.PREFIX+file);
    ok(matches.length===1,'changed_2054_check');
    const [r]=matches;
    R.runIdentity(r,{id:r.id,attempt:1,head:sha,workflow:R.PREFIX+file,event:'pull_request',branch});
    ok(sameRepo(r)&&id(r.id)&&r.name===name&&r.pull_requests?.length===1&&
      R.stamp(r.updated_at)&&r.updated_at>=r.created_at&&(!until||r.updated_at<=until),'unconfirmed_2054_ci');
    const [link]=r.pull_requests;
    number??=link.number;
    ok(id(number)&&link.number===number&&link.head?.sha===sha&&link.head.ref===branch&&
      link.base?.sha===P.sha&&link.base.ref==='main'&&link.head.repo.id===1342493152&&link.base.repo.id===1342493152,
    'foreign_2054_pr');
    const checks=list(await get(api,jobs(r.id)),'jobs');
    ok(checks.every(j=>goodJob(j,r)&&j.status==='completed'&&['success','skipped'].includes(j.conclusion))&&
      checks.filter(j=>j.name===aggregate&&j.conclusion==='success').length===1,'failed_2054_ci');
  }
  const pr=await get(api,'/pulls/'+number);
  ok(pr.number===number&&pr.state==='open'&&pr.merged===false&&pr.draft===false&&pr.mergeable===true&&
    pr.head?.ref===branch&&pr.head.sha===sha&&A.repository(pr.head.repo)&&pr.base?.ref==='main'&&
    pr.base.sha===P.sha&&A.repository(pr.base.repo)&&R.sha(pr.merge_commit_sha),'changed_2054_review');
  return pr;
}
async function original(api) {
  await ref(api,'main',P.sha);
  const original=await R.failedUnpublishedTerminal(api,P);
  const current=await R.readRecord(api);
  ok(current.blob===P.blob&&current.record_digest===P.record_digest&&R.same(current.record,original.record),
    'changed_2054_record');
  await R.requireAncestry(api,P.commit,current.commit);
  await R.requireOps(api,P.sha);
  const b=C.binding(await get(api,'/pulls/2054'),P.sha);
  ok(b&&R.same(C.bindingSnapshot(b),original.record.repository_release.closure.binding)&&
    b.released===TERMINAL&&original.record.repository_release.closure.expected_terminal===TERMINAL,'changed_2054_binding');
  const runs=list(await get(api,'/actions/workflows/manager3-ui-route.yml/runs?head_sha='+P.sha+'&per_page=100'),'workflow_runs');
  ok(runs.length===0,'changed_2054_ui');
  return {b,gates:original.record.repository_release.closure.gates};
}
async function native(api,env) {
  const rows=list(await get(api,'/actions/workflows/modeled-conversion-value-export.yml/runs?branch='+
    encodeURIComponent(P.branch)+'&event=push&per_page=100'),'workflow_runs');
  ok(rows.length===1&&id(rows[0].id),'replayed_2054');
  const run=await get(api,'/actions/runs/'+rows[0].id);
  for(const row of [rows[0],run]){
    R.runIdentity(row,{id:run.id,attempt:1,head:run.head_sha,workflow:R.CLOSER,event:'push',branch:P.branch,completed:!env});
    ok(row.workflow_id===404979772&&sameRepo(row)&&row.actor?.id===P.owner_id&&row.triggering_actor?.id===P.owner_id&&
      row.created_at===run.created_at&&(!env||(['queued','in_progress'].includes(row.status)&&
        env.GITHUB_RUN_ID===String(row.id)&&env.GITHUB_SHA===row.head_sha)),'foreign_2054_run');
  }
  await ref(api,P.branch,run.head_sha);
  const pr=await reviewed(api,run.head_sha,REVIEW,run.created_at);
  const all=list(await get(api,'/actions/runs?head_sha='+run.head_sha+'&per_page=100'),'workflow_runs');
  ok(all.some(r=>r.id===run.id)&&all.every(r=>r.id===run.id||
    (r.status==='completed'&&['skipped','success'].includes(r.conclusion))),'other_2054_runs');
  const group=list(await get(api,jobs(run.id)),'jobs');
  const job=group.find(j=>j.name==='release-slot-recovery');
  ok(group.length===3&&group.every(j=>goodJob(j,run))&&job&&id(job.runner_id)&&
    (env?job.status==='in_progress'&&job.conclusion===null:job.status==='completed'&&job.conclusion==='success')&&
    ['configure','release-slot'].every(n=>group.some(j=>j.name===n&&j.status==='completed'&&
      j.conclusion==='skipped'&&j.steps.length===0)),'unexpected_2054_jobs');
  return {run,job,pr:pr.number};
}
function receipt({run,job,pr},{b,gates}){
  return {protocol:'anytour-2054-unpublished-terminal-v1',source:run.head_sha,review:pr,run:run.id,job:job.id,
    original:P,original_result:'diagnostics_write_unknown',binding:C.bindingSnapshot(b),gates,terminal:TERMINAL};
}
async function uploaded(api,{run,job},proof,closed){
  const step=(name,result)=>{
    const rows=job.steps.filter(s=>s.name===name);
    ok(rows.length===1&&(result?C.stepResult(job,name)==='success':rows[0].status==='in_progress'&&
      rows[0].conclusion===null),'unconfirmed_2054_steps');
    return rows[0].number;
  };
  const n=step(R.TERMINAL_BINDING_STEP+R.digest(proof),true);
  ok(step(PREPARE,true)<n&&n<step(R.TERMINAL_STEP,closed),'unordered_2054_steps');
  const name=R.publicationName('pending_terminal',run.id,1);
  const items=list(await get(api,'/actions/runs/'+run.id+'/artifacts?per_page=100'),'artifacts');
  ok(items.length===1&&items[0].name===name,'ambiguous_2054_proof');
  const saved=await R.artifactJson(api,items[0],R.PUBLICATION_FILE,run,name,{branch:P.branch});
  ok(R.same(saved,proof),'changed_2054_proof');
}
async function active(api,b) {
  await ref(api,'main',P.sha);
  const current=await R.readRecord(api);
  ok(current.blob===P.blob&&current.record_digest===P.record_digest&&
    C.recordState(await get(api,'/issues/comments/'+P.comment_id),b)==='active','changed_2054_owner');
}
async function resume({api,env,event,prepare=false,proofFile}){
  eventProof(env,event);
  const data=await original(api),source=await native(api,env),proof=receipt(source,data);
  if(prepare){
    await active(api,data.b);
    R.saveJson(proofFile,proof);
    return {publication_artifact:R.publicationName('pending_terminal',source.run.id,1),record_digest:R.digest(proof)};
  }
  ok(env.PREPARED_RECORD_DIGEST===R.digest(proof),'changed_2054_digest');
  await uploaded(api,source,proof,false);
  const final=await original(api);
  ok(R.same(proof,receipt(await native(api,env),final)),'changed_2054_origin');
  await active(api,final.b);
  return C.writeTerminal(api,final.b,{strict:true});
}
async function verifyClosed(api,context) {
  ok(context.baseSha===P.sha&&context.headSha===HEAD,'untrusted_2054_successor');
  const pr=await reviewed(api,HEAD,NEXT,null,context.prNumber);
  const merge=await get(api,'/git/commits/'+pr.merge_commit_sha);
  ok(pr.mergeable_state==='clean'&&merge.sha===pr.merge_commit_sha&&merge.tree.sha===TREE&&
    R.same(merge.parents.map(p=>p.sha),[P.sha,HEAD]),'untrusted_2054_tree');
  const data=await original(api),source=await native(api,null);
  await uploaded(api,source,receipt(source,data),true);
  return data.b;
}
module.exports={P,TERMINAL,HEAD,NEXT,eventProof,original,receipt,uploaded,native,resume,verifyClosed};
