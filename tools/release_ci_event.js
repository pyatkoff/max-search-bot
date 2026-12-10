#!/usr/bin/env node
'use strict';

// Read-only first stage of event-driven admission. It never writes metadata,
// acquires issue1122, merges, deploys or starts another workflow.
const REPOSITORY="pyatkoff/max-search-bot", REPOSITORY_ID=1342493152, SHA=/^[a-f0-9]{40}$/;
const WORKFLOWS={
  ".github/workflows/regression-tests.yml": "Regression tests",
  ".github/workflows/retired-domain-guard.yml": "Retired domain guard",
  ".github/workflows/workspace-v2-visual-qa.yml": "Workspace V2 visual QA",
  ".github/workflows/workspace-sound.yml": "Workspace incoming sound",
  ".github/workflows/channel-post-context.yml": "Channel post context",
  ".github/workflows/workspace-photo-viewer.yml": "Workspace photo opening",
  ".github/workflows/manager-personal-workspace.yml": "Manager personal workspace",
  ".github/workflows/manager-personal-capacity.yml": "Manager personal workspace capacity",
  ".github/workflows/manager-inbox-decoration.yml": "Manager inbox decoration",
  ".github/workflows/manager-inbox-query-page.yml": "Manager inbox native query page",
  ".github/workflows/manager-internal-notes.yml": "Manager internal notes",
  ".github/workflows/manager-read-profile.yml": "Manager read profile",
  ".github/workflows/tour-selection-editor-module.yml": "Tour selection editor module",
  ".github/workflows/tour-selection-module.yml": "Tour selection public module"
};
const REQUIRED={
  "regression": ".github/workflows/regression-tests.yml",
  "guard": ".github/workflows/retired-domain-guard.yml",
  "screenshots": ".github/workflows/workspace-v2-visual-qa.yml"
};
const TRUSTED=new Set(['OWNER','MEMBER','COLLABORATOR']);
function requireValue(value,code){if(!value)throw Object.assign(new Error(code),{observerCode:code});}

function numberId(n){return Number.isSafeInteger(n)&&n>0;}

function repositoryRef(r){return r?.id===REPOSITORY_ID&&r?.full_name===REPOSITORY;}

function validRun(r){
  requireValue(r && numberId(r.id)&&numberId(r.workflow_id)&&numberId(r.run_attempt)&&
    r.status==="completed"&&r.conclusion==="success"&&r.event==="pull_request"&&
    Object.hasOwn(WORKFLOWS,r.path)&&r.name===WORKFLOWS[r.path]&&
    repositoryRef(r.head_repository)&&repositoryRef(r.repository)&&SHA.test(r.head_sha||""),"untrusted_or_unsuccessful_run");
  requireValue(Array.isArray(r.pull_requests)&&r.pull_requests.length===1,"ambiguous_run_pr");
  const p=r.pull_requests[0];
  requireValue(numberId(p?.number)&&p.head?.repo?.id===REPOSITORY_ID&&p.base?.repo?.id===REPOSITORY_ID&&
    p.head?.sha===r.head_sha&&p.head?.ref===r.head_branch&&typeof p.head.ref==="string"&&p.head.ref.length>0&&
    p.base?.ref==="main"&&SHA.test(p.base?.sha||""),"run_pr_binding_mismatch");
  return {pr:p.number,head:p.head.sha,base:p.base.sha,branch:p.head.ref};
}

function sameBinding(a,b){return a.pr===b.pr&&a.head===b.head&&a.base===b.base&&a.branch===b.branch;}

function validatePr(pr,binding){
  requireValue(pr?.number===binding.pr&&pr.state==="open"&&pr.draft===false&&TRUSTED.has(pr.author_association)&&
    repositoryRef(pr.head?.repo)&&repositoryRef(pr.base?.repo)&&pr.head.sha===binding.head&&pr.head.ref===binding.branch&&
    pr.base.ref==="main"&&pr.base.sha===binding.base,"current_pr_mismatch_or_not_ready");
  requireValue(pr.mergeable===true&&pr.mergeable_state==="clean","github_mergeability_not_clean");
}

async function completeList(read,path,key){
  const all=[];let total=null;
  for(let page=1;page<=3;page++){
    const body=await read(path+(path.includes("?")?"&":"?")+"per_page=100&page="+page);
    requireValue(body&&Number.isSafeInteger(body.total_count)&&body.total_count>=0&&body.total_count<=300&&Array.isArray(body[key])&&body[key].length<=100,"incomplete_native_list");
    if(total===null)total=body.total_count;
    requireValue(total===body.total_count,"native_list_changed");
    all.push(...body[key]);
    requireValue(all.length<=total,"native_list_changed");
    if(all.length===total){
      requireValue(all.every(x=>numberId(x?.id))&&new Set(all.map(x=>x.id)).size===all.length,"duplicate_native_item");
      return all;
    }
    requireValue(body[key].length===100,"truncated_native_list");
  }
  requireValue(false,"incomplete_native_list");
}

function checkSnapshot(rows,binding){
  requireValue(Array.isArray(rows)&&rows.length>0&&rows.every(c=>c.head_sha===binding.head&&
    c.status==="completed"&&["success","skipped"].includes(c.conclusion)),"checks_not_all_terminal_green");
  const required=[];
  for(const name of ["regression","guard","screenshots"]){
    const hits=rows.filter(c=>c.name===name);
    if(name==="screenshots"&&hits.length===0)continue;
    requireValue(hits.length===1&&hits[0].conclusion==="success"&&hits[0].app?.slug==="github-actions","required_check_missing_or_ambiguous");
    const c=hits[0], prefix="https://github.com/"+REPOSITORY+"/actions/runs/";
    requireValue(typeof c.details_url==="string"&&c.details_url.startsWith(prefix),"required_check_origin_unknown");
    const match=/^([1-9]\d*)\/job\/([1-9]\d*)$/.exec(c.details_url.slice(prefix.length));
    requireValue(match&&numberId(Number(match[1]))&&numberId(Number(match[2]))&&Number(match[2])===c.id,"required_check_origin_unknown");
    required.push({name,run:Number(match[1]),job:Number(match[2]),path:REQUIRED[name]});
  }
  // The snapshot includes every observed job, even optional jobs. It is not a
  // substitute for authoritative branch-protection data or a publisher lease.
  const signature=JSON.stringify(rows.map(c=>[c.id,c.name,c.status,c.conclusion,c.head_sha,c.details_url,c.completed_at]).sort((a,b)=>a[0]-b[0]));
  return {required,signature};
}

async function observeReleaseEvent({event,policySha,read,admit}){
  let binding=null, trigger=null;
  const output=(status,reason,extra={})=>({status,reason,release_authority:false,...(binding||{}),...(trigger?{trigger_run:trigger.id,trigger_attempt:trigger.run_attempt}:{}),...extra});
  try {
    requireValue(event?.action==="completed"&&repositoryRef(event.repository)&&SHA.test(policySha||""),"invalid_event_or_policy_source");
    trigger=event.workflow_run;
    binding=validRun(trigger);
    const fresh=await read("actions/runs/"+trigger.id);
    requireValue(fresh.id===trigger.id&&fresh.workflow_id===trigger.workflow_id&&fresh.run_attempt===trigger.run_attempt&&
      fresh.path===trigger.path&&sameBinding(validRun(fresh),binding),"stale_or_replayed_event");
    const main=await read("git/ref/heads/main");
    requireValue(main?.object?.sha===binding.base&&policySha===binding.base,"base_or_trusted_policy_changed");
    const pr=await read("pulls/"+binding.pr);
    validatePr(pr,binding);
    const compare=await read("compare/"+binding.base+"..."+binding.head);
    requireValue(compare?.status==="ahead"&&compare.merge_base_commit?.sha===binding.base&&compare.behind_by===0,"head_does_not_contain_current_base");
    const path="commits/"+binding.head+"/check-runs?filter=latest";
    const snapshot=checkSnapshot(await completeList(read,path,"check_runs"),binding);
    for(const c of snapshot.required){
      const run=await read("actions/runs/"+c.run);
      requireValue(run.id===c.run&&run.path===c.path&&sameBinding(validRun(run),binding),"required_run_not_current");
      const jobs=await completeList(read,"actions/runs/"+c.run+"/jobs?filter=latest","jobs");
      const matches=jobs.filter(j=>j.id===c.job&&j.name===c.name&&j.run_id===c.run&&j.head_sha===binding.head&&
        j.run_attempt===run.run_attempt&&j.status==="completed"&&j.conclusion==="success");
      requireValue(matches.length===1,"required_job_not_current");
    }
    const decision=await admit({repository:REPOSITORY,prNumber:binding.pr,headSha:binding.head,baseSha:binding.base});
    requireValue(decision?.allowed===true,"canonical_admission_refused");
    validatePr(await read("pulls/"+binding.pr),binding);
    requireValue((await read("git/ref/heads/main"))?.object?.sha===binding.base,"base_changed_after_admission");
    const final=checkSnapshot(await completeList(read,path,"check_runs"),binding);
    requireValue(final.signature===snapshot.signature,"checks_changed_after_admission");
    return output("candidate_for_existing_publisher","read_only_snapshot_not_a_lease",{
      observed_checks:snapshot.required.map(c=>({name:c.name,run:c.run,job:c.job})),
      trigger_updated_at:fresh.updated_at??null,
      policy_sha:policySha
    });
  } catch(error) {
    // Do not leak provider response data, request headers, event bodies or
    // credentials. A failure is an observation, never release authorization.
    const reason=error?.observerCode||((error?.isReleasePriorityRefusal===true&&/^[a-z0-9_]+$/.test(error.code||""))?"admission_"+error.code:"observation_unavailable");
    return output("hold",reason);
  }
}

module.exports={observeReleaseEvent};
if(require.main===module){
  const {readFileSync}=require('node:fs');
  const {execFileSync}=require('node:child_process');
  const {runGuard}=require('./release_priority');
  async function main(){
    const env=process.env;
    if(env.GITHUB_REPOSITORY!==REPOSITORY||env.GITHUB_EVENT_NAME!=='workflow_run'||!env.GITHUB_TOKEN)throw Error('invalid_runtime');
    const policySha=execFileSync('git',['rev-parse','HEAD'],{encoding:'utf8'}).trim();
    const event=JSON.parse(readFileSync(env.GITHUB_EVENT_PATH,'utf8'));
    const read=async resource=>{
      const response=await fetch('https://api.github.com/repos/'+REPOSITORY+'/'+resource,{headers:{Authorization:'Bearer '+env.GITHUB_TOKEN,Accept:'application/vnd.github+json','X-GitHub-Api-Version':'2022-11-28'},signal:AbortSignal.timeout(10000),redirect:'error'});
      if(!response.ok)throw Error('api_read_unavailable');
      return response.json();
    };
    const result=await observeReleaseEvent({event,policySha,read,admit:admission=>runGuard({env,admission,fetchImpl:globalThis.fetch})});
    process.stdout.write(JSON.stringify(result)+'\n');
  }
  main().catch(()=>{process.stderr.write('release observer unavailable; no release authority\n');process.exitCode=1;});
}
