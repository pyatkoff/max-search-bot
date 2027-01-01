'use strict';

const assert=require('node:assert/strict');
const {origin}=require('../tools/manager3_inspect_origin_2131');
const R=require('../tools/deployment_release');
const branch='ops/inspect-pr2131-20261218',review='prep/inspect-pr2131-20261218';
const source='a'.repeat(40),main='d725f69297d0118576ddbe7d9e905d7283288ce0';
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:226193297,login:'pyatkoff'};
const list=(field,rows)=>({total_count:rows.length,[field]:rows});

function fixture(closer=false) {
  const workflow=closer?R.CLOSER:R.PREFIX+'manager3-ui-route.yml';
  const job=closer?'release-slot-recovery':'inspect-2131',ref='refs/heads/'+branch;
  const env={GITHUB_SHA:source,GITHUB_REF:ref,GITHUB_EVENT_NAME:'push',GITHUB_REPOSITORY:R.REPOSITORY,
    GITHUB_REPOSITORY_ID:String(repo.id),GITHUB_ACTOR_ID:String(actor.id),GITHUB_RUN_ID:'750',GITHUB_RUN_ATTEMPT:'1',
    GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+workflow+'@'+ref,GITHUB_WORKFLOW_SHA:source,GITHUB_JOB:job};
  const event={repository:repo,sender:actor,ref,before:'0'.repeat(40),after:source,created:true,deleted:false,forced:false};
  const run={id:750,event:'push',path:workflow,workflow_id:closer?404979772:454798596,run_attempt:1,
    head_sha:source,head_branch:branch,actor,triggering_actor:actor,repository:repo,head_repository:repo,
    status:'queued',conclusion:null,created_at:'2026-12-18T13:00:00Z'};
  const jobs=[job,...(closer?['configure','release-slot']:['prepare','manager3-interface'])].map((name,i)=>({
    id:910+i,run_id:750,run_attempt:1,head_sha:source,name,status:i?'completed':'in_progress',
    conclusion:i?'skipped':null,runner_id:i?0:105,steps:[]}));
  const pr={number:2400,state:'open',merged:false,draft:false,mergeable:true,mergeable_state:'clean',
    head:{ref:review,sha:source,repo},base:{ref:'main',sha:main,repo}};
  const ci=[['regression-tests','Regression tests','regression'],['retired-domain-guard','Retired domain guard','guard'],
    ['workspace-v2-visual-qa','Workspace V2 visual QA','screenshots']].map(([file,name,aggregate],i)=>({
    run:{...run,id:760+i,path:R.PREFIX+file+'.yml',name,workflow_id:900+i,event:'pull_request',head_branch:review,
      status:'completed',conclusion:'success',created_at:'2026-12-18T12:55:00Z',updated_at:'2026-12-18T12:59:55Z',
      pull_requests:[R.clone(pr)]},
    jobs:[{id:920+i,name:aggregate,run_id:760+i,run_attempt:1,head_sha:source,status:'completed',conclusion:'success'}]
  }));
  const refs={main,[review]:source,[branch]:source};
  const state={env,event,workflow,job,run,jobs,refs,pr,ci,reviews:[R.clone(pr)],inventory:[R.clone(run)],waits:[],elapsed:0};
  state.now=()=>state.elapsed;
  state.sleep=async ms=>{state.waits.push(ms);state.elapsed+=ms;state.next?.();};
  state.api=async(method,url)=>{
    assert.equal(method,'GET');
    assert.ok(url.startsWith(R.API_ROOT+'/'));
    const p=url.slice(R.API_ROOT.length);
    if(p==='/pulls?state=open&base=main&head=pyatkoff%3Aprep%2Finspect-pr2131-20261218&per_page=100')return state.reviews;
    if(p==='/pulls/2400'||p==='/pulls/2402')return pr;
    if(p==='/actions/runs?head_sha='+source+'&per_page=100')
      return list('workflow_runs',[...ci.map(c=>c.run),run,...(state.more||[])]);
    if(p==='/actions/runs/750')return run;
    if(p==='/actions/runs/750/attempts/1/jobs?per_page=100')return list('jobs',jobs);
    if(p==='/actions/workflows/'+workflow.slice(R.PREFIX.length)+'/runs?branch='+branch+'&event=push&per_page=100')
      return list('workflow_runs',state.inventory);
    if(p==='/actions/runs?head_sha='+source+'&event=pull_request&per_page=100')return list('workflow_runs',ci.map(c=>c.run));
    if(p==='/compare/'+main+'...'+source+'?per_page=1')
      return {status:'ahead',behind_by:0,merge_base_commit:{sha:main}};
    for(const c of ci)if(p==='/actions/runs/'+c.run.id+'/attempts/1/jobs?per_page=100')return list('jobs',c.jobs);
    for(const [name,sha] of Object.entries(refs))if(p==='/git/ref/heads/'+name)
      return {ref:'refs/heads/'+name,object:{type:'commit',sha}};
    assert.fail(p);
  };
  return state;
}

module.exports=async function cases() {
  const expected={source,run:750,number:2400,job:910};
  assert.deepEqual(await origin(fixture()),expected);
  await assert.rejects(origin(fixture(true)),R.Refusal);
  const pending=fixture();pending.pr.mergeable_state='unstable';
  assert.deepEqual(await origin(pending),expected);
  const otherNumber=fixture();
  otherNumber.pr.number=otherNumber.reviews[0].number=2402;
  for(const entry of otherNumber.ci)entry.run.pull_requests[0].number=2402;
  assert.deepEqual(await origin(otherNumber),{...expected,number:2402});
  for(const change of [
    s=>s.more=[{...s.run,id:888,conclusion:'failure',status:'completed'}],
    s=>s.more=[{...s.run,id:888,path:'foreign'}],
    s=>s.more=[{...s.run,id:888}],
    s=>s.env.GITHUB_EVENT_NAME='create',s=>s.event.before=main,s=>s.event.created=false,s=>s.event.forced=true,
    s=>s.event.deleted=true,s=>s.event.sender={id:3},s=>s.env.GITHUB_ACTOR_ID='42',s=>s.env.GITHUB_RUN_ATTEMPT='2',
    s=>s.event.repository={...repo,id:9},s=>s.env.GITHUB_SHA=main,s=>s.env.GITHUB_WORKFLOW_SHA=main,
    s=>s.job='release-slot-recovery',s=>s.env.GITHUB_WORKFLOW_REF+='-other',s=>s.env.GITHUB_REF+='-other',
    s=>s.run.triggering_actor={id:7},s=>s.run.workflow_id++,s=>s.run.run_attempt++,s=>s.run.head_sha=main,
    s=>s.inventory.push({...s.run,id:751,head_sha:main}),s=>s.inventory[0].event='create',
    s=>s.refs[branch]=main,s=>s.refs.main=source,s=>s.refs[review]=main,s=>s.pr.draft=true,
    s=>s.reviews.pop(),s=>s.reviews.push({...s.pr,number:2402}),s=>s.reviews[0].head.sha=main,
    s=>s.reviews[0].number++,s=>s.reviews[0].head.repo.id++,s=>s.reviews[0].base.ref='other',
    s=>s.pr.head.ref='other',s=>s.pr.base.sha=source,s=>s.pr.number++,s=>s.pr.mergeable_state='blocked',
    s=>s.ci[1].run.pull_requests[0].number++,s=>s.ci.pop(),s=>s.ci[0].run.run_attempt++,s=>s.ci[1].run.pull_requests[0].base.sha=source,
    s=>s.ci[0].run.pull_requests.push(R.clone(s.pr)),s=>s.ci[1].run.head_branch=branch,
    s=>s.ci[0].jobs[0].run_attempt++,s=>s.ci[1].jobs[0].conclusion='skipped',
    s=>s.ci[0].jobs[0].head_sha=main,s=>s.ci[1].run.updated_at='2026-12-18T13:00:01Z',
    s=>s.ci.push({...s.ci[0],run:{...s.ci[0].run,id:775}}),
    s=>s.jobs[0].run_attempt++,s=>s.jobs[0].run_id++,s=>s.jobs[0].id=0,s=>s.jobs[0].status='completed',
    s=>s.jobs[1].conclusion='success',s=>s.jobs[2].name=s.job,s=>s.jobs[1].steps.push({name:'unexpected'})
  ]) {
    const s=fixture();
    change(s);
    await assert.rejects(origin(s),R.Refusal,String(change));
    assert.deepEqual(s.waits,[]);
  }
  for(const change of [
    s=>s.more=[{...s.run,id:888,conclusion:'failure',status:'completed'}],
    s=>s.more=[{...s.run,id:888,path:'foreign'}],
    s=>s.more=[{...s.run,id:888}],s=>s.jobs[0].id++,s=>s.run.created_at='2026-12-18T13:00:01Z',
    s=>s.refs[branch]=main,s=>s.inventory.push({...s.run,id:751})]) {
    const s=fixture();
    Object.assign(s.jobs[0],{status:'queued',runner_id:0});
    s.next=()=>{Object.assign(s.jobs[0],{status:'in_progress',runner_id:105});change(s);};
    await assert.rejects(origin(s),R.Refusal);
    assert.deepEqual(s.waits,[2000]);
  }
  const delayed=fixture();
  delayed.jobs[0].runner_id=0;
  delayed.next=()=>{if(delayed.waits.length===2)delayed.jobs[0].runner_id=123;};
  assert.deepEqual(await origin(delayed),expected);
  assert.deepEqual(delayed.waits,[2000,4000]);
  const slow=fixture(),read=slow.api;
  slow.api=async(...args)=>{
    slow.elapsed+=3000;
    return read(...args);
  };
  assert.deepEqual(await origin(slow),expected);
  assert.ok(slow.elapsed>30000);
  const stuck=fixture();
  stuck.jobs[0].runner_id=0;
  await assert.rejects(origin(stuck),R.Refusal);
  assert.deepEqual(stuck.waits,[2000,4000,8000]);
  const expired=fixture();
  expired.jobs[0].runner_id=0;
  expired.next=()=>{expired.elapsed=30000;expired.jobs[0].runner_id=123;};
  await assert.rejects(origin(expired),R.Refusal);
  assert.deepEqual(expired.waits,[2000]);
};
