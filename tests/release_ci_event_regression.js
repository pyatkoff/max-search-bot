'use strict';
const {isDeepStrictEqual}=require('node:util');
const {observeReleaseEvent}=require('../tools/release_ci_event');
const REPOSITORY="pyatkoff/max-search-bot", REPOSITORY_ID=1342493152;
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
module.exports=async function fixtureTests(check){
  const head="a".repeat(40),base="b".repeat(40),pr=1900,branch="review/fixture";
  const repo={id:REPOSITORY_ID,full_name:REPOSITORY};
  const reference={number:pr,head:{sha:head,ref:branch,repo:{id:REPOSITORY_ID}},base:{sha:base,ref:"main",repo:{id:REPOSITORY_ID}}};
  const paths=[REQUIRED.regression,REQUIRED.guard,REQUIRED.screenshots];
  const runs=paths.map((path,i)=>({id:11+i,workflow_id:20+i,run_attempt:1,event:"pull_request",status:"completed",conclusion:"success",path,name:WORKFLOWS[path],head_repository:repo,repository:repo,head_sha:head,head_branch:branch,pull_requests:[reference],updated_at:"2026-12-10T12:00:00Z"}));
  const names=["regression","guard","screenshots"];
  const checks=names.map((name,i)=>({id:101+i,name,head_sha:head,app:{slug:"github-actions"},status:"completed",conclusion:"success",details_url:"https://github.com/"+REPOSITORY+"/actions/runs/"+runs[i].id+"/job/"+(101+i),completed_at:"2026-12-10T12:00:00Z"}));
  const job=(i)=>({id:101+i,name:names[i],head_sha:head,run_id:runs[i].id,run_attempt:1,status:"completed",conclusion:"success"});
  const pull={number:pr,state:"open",draft:false,author_association:"OWNER",head:{repo,ref:branch,sha:head},base:{repo,ref:"main",sha:base},mergeable:true,mergeable_state:"clean"};
  const event={action:"completed",repository:repo,workflow_run:runs[2]};
  const clone=x=>JSON.parse(JSON.stringify(x));
  async function run(patch={}) {
    let calls=0,admitted=0,reads=0;
    const read=async path=>{
      if(path==="git/ref/heads/main"){reads++;return {object:{sha:patch.moveAfter&&reads>1?"c".repeat(40):patch.main||base}}}
      if(path==="pulls/"+pr)return {...pull,...patch.pull};
      if(path==="compare/"+base+"..."+head)return {status:"ahead",merge_base_commit:{sha:base},behind_by:0,...patch.compare};
      if(path.startsWith("commits/"+head+"/check-runs?")){
        calls++;const rows=clone(patch.checks||checks);
        if(patch.changeChecks&&calls>1)rows[0].completed_at="changed";
        return {total_count:patch.total??rows.length,check_runs:rows};
      }
      const m=/^actions\/runs\/(1[123])(?:\/jobs\?.*)?$/.exec(path);
      if(m){
        const i=Number(m[1])-11;
        if(path.includes("/jobs?"))return {total_count:1,jobs:[{...job(i),...(patch.badJob&&i===0?{run_attempt:9}:{})}]};
        return {...runs[i],...(patch.runId===runs[i].id?patch.run:{})};
      }
      throw Error("unplanned fixture path");
    };
    let admissionRequest;
    const result=await observeReleaseEvent({event:patch.event||event,policySha:patch.policySha||base,read,admit:async a=>{
      admitted++;
      admissionRequest=a;
      return {allowed:patch.deny!==true};
    }});
    if(admitted)check(isDeepStrictEqual(admissionRequest,{repository:REPOSITORY,prNumber:pr,headSha:head,baseSha:base}),
      true,"canonical exact admission");
    check(result.release_authority,false,"observer never authorizes release");
    return {result,admitted};
  }
  let x=await run();check(x.result.status,"candidate_for_existing_publisher","all native inputs pass");check(x.admitted,1,"one canonical admit");
  x=await run({checks:checks.slice(0,2)});check(x.result.status,"candidate_for_existing_publisher","doc path without visual check is not invented");
  const cases=[
    ["draft",{pull:{draft:true}}],
    ["closed",{pull:{state:"closed"}}],
    ["untrusted owner",{pull:{author_association:"NONE"}}],
    ["blocked mergeability",{pull:{mergeable_state:"blocked"}}],
    ["moved base",{main:"c".repeat(40)}],
    ["wrong policy",{policySha:"c".repeat(40)}],
    ["different PR head",{pull:{head:{...pull.head,sha:"c".repeat(40)}}}],
    ["stale attempt",{runId:13,run:{run_attempt:2}}],
    ["foreign workflow",{event:{...event,workflow_run:{...runs[2],path:"unknown.yml"}}}],
    ["manual source",{event:{...event,workflow_run:{...runs[2],event:"workflow_dispatch"}}}],
    ["failed source",{event:{...event,workflow_run:{...runs[2],conclusion:"failure"}}}],
    ["ambiguous PRs",{event:{...event,workflow_run:{...runs[2],pull_requests:[reference,reference]}}}],
    ["fork source",{event:{...event,workflow_run:{...runs[2],head_repository:{...repo,id:999}}}}],
    ["behind",{compare:{behind_by:1}}],
    ["failed check",{checks:[{...checks[0],conclusion:"failure"},...checks.slice(1)]}],
    ["cancelled check",{checks:[{...checks[0],conclusion:"cancelled"},...checks.slice(1)]}],
    ["required skip",{checks:[{...checks[0],conclusion:"skipped"},...checks.slice(1)]}],
    ["pending check",{checks:[{...checks[0],status:"in_progress",conclusion:null},...checks.slice(1)]}],
    ["missing required",{checks:checks.slice(1)}],
    ["duplicate check",{checks:[...checks,{...checks[0],id:777}]}],
    ["partial page",{total:4}],
    ["untrusted check",{checks:[{...checks[0],app:{slug:"external"}},...checks.slice(1)]}],
    ["wrong check origin",{checks:[{...checks[0],details_url:"https://example.invalid/"},...checks.slice(1)]}],
    ["old native job",{badJob:true}],
    ["required run base changed",{runId:11,run:{pull_requests:[{...reference,base:{...reference.base,sha:"c".repeat(40)}}]}}],
    ["canonical refusal",{deny:true}],
    ["base changes after admit",{moveAfter:true}],
    ["check set changes after admit",{changeChecks:true}]
  ];
  for(const [label,patch] of cases){
    x=await run(patch);check(x.result.status,"hold",label);
    if(!patch.deny&&!patch.moveAfter&&!patch.changeChecks)check(x.admitted,0,label+" stops before admit");
  }
};
