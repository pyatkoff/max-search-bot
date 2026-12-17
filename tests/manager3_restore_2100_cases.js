'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),A=require('../tools/manager3_app_admission');
const O=require('../tools/manager3_operation_state'),H=require('../tools/manager3_app_history');
const T=require('../tools/manager3_restore_2100'),V=require('../tools/manager3_proof_2100');
const {input,observation}=V;
const {branch,ref,base}=T;
const source='a'.repeat(40),repo={id:1342493152,full_name:R.REPOSITORY},actor={id:A.OWNER};
const list=(key,rows)=>({total_count:rows.length,[key]:rows});
const url=R.API_ROOT;

module.exports=async()=>{
  const now=Date.parse(observation.ended)+60000;
  const stamp=offset=>R.iso(()=>now+offset);
  const grant=stamp(-30000);
  const env={GITHUB_SHA:source,GITHUB_REF:ref,GITHUB_EVENT_NAME:'workflow_dispatch',
    GITHUB_REPOSITORY:R.REPOSITORY,GITHUB_REPOSITORY_ID:String(repo.id),GITHUB_ACTOR_ID:String(actor.id),
    GITHUB_RUN_ID:'750',GITHUB_RUN_ATTEMPT:'1',GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+A.ROUTE+'@'+ref,
    GITHUB_WORKFLOW_SHA:source,GITHUB_JOB:'prepare'};
  const event={repository:repo,sender:actor,ref,inputs:{action:'restore',previous:input.previous,
    version:input.version,grant_at:grant,source_sha:input.source,core_sha:base,pr_number:'2100',
    slot_id:String(input.slot.comment_id),slot_updated_at:input.slot.updated_at}};
  const command=T.request(env,event);
  const run={id:750,event:env.GITHUB_EVENT_NAME,path:A.ROUTE,workflow_id:454798596,
    head_sha:source,head_branch:branch,run_attempt:1,actor,triggering_actor:actor,
    name:'Manager3 independent interface v2',display_title:'m3-ui:v2:restore:6930365076:'+grant,
    status:'in_progress',conclusion:null,created_at:stamp(-10000),repository:repo,head_repository:repo};
  const origin=H.origin(run,command.slot);
  const approved={...command,...origin};
  const pr={number:33,state:'open',merged:false,draft:false,mergeable:true,mergeable_state:'unstable',
    merge_commit_sha:'f'.repeat(40),head:{sha:source,ref:branch,repo},base:{ref:'main',sha:base,repo}};
  const job={id:998,name:'prepare',head_sha:source,run_id:run.id,run_attempt:1,runner_id:1234,
    status:'in_progress',conclusion:null};
  const old=[49909874713,49921350445,49925835284,50025828278,observation.run].map(id=>({
    id,status:'completed',run_attempt:1,conclusion:[49925835284,observation.run].includes(id)?'success':'failure'}));
  const ci=[['regression-tests','Regression tests','regression'],['retired-domain-guard','Retired domain guard','guard'],
    ['workspace-v2-visual-qa','Workspace V2 visual QA','screenshots']].map(([file,name,aggregate],i)=>({
    run:{...run,id:760+i,path:R.PREFIX+file+'.yml',name,workflow_id:900+i,event:'pull_request',status:'completed',
      conclusion:'success',created_at:stamp(-50000),updated_at:stamp(-40000),pull_requests:[R.clone(pr)]},
    job:{...job,id:920+i,name:aggregate,run_id:760+i,status:'completed',conclusion:'success'}}));
  const tables={
    ['/actions/runs/'+run.id]:run,
    ['/compare/'+base+'...'+source+'?per_page=1']:{status:'ahead',behind_by:0,merge_base_commit:{sha:base}},
    ['/actions/runs?head_sha='+source+'&event=pull_request&per_page=100']:list('workflow_runs',ci.map(i=>i.run)),
    ['/actions/runs?head_sha='+source+'&per_page=100']:list('workflow_runs',[...ci.map(i=>i.run),run]),
    ['/pulls/33']:pr,
    ['/git/commits/'+pr.merge_commit_sha]:{sha:pr.merge_commit_sha,tree:{sha:source},parents:[{sha:base},{sha:source}]},
    ['/git/commits/'+source]:{sha:source,tree:{sha:source}},
    ['/git/ref/heads/'+branch]:{ref,object:{type:'commit',sha:source}},
    ['/git/ref/heads/main']:{ref:'refs/heads/main',object:{type:'commit',sha:base}},
    ['/actions/runs/750/attempts/1/jobs?per_page=100']:list('jobs',[job])};
  for(const item of ci)tables['/actions/runs/'+item.run.id+'/attempts/1/jobs?per_page=100']=list('jobs',[item.job]);
  const history='/actions/workflows/manager3-ui-route.yml/runs?created='+
    encodeURIComponent('>=2026-12-16T21:30:59Z')+'&per_page=100';
  tables[history]=list('workflow_runs',[run,...old]);
  const api=async(method,path)=>{
    assert.equal(method,'GET');
    assert(path.startsWith(url+'/'));
    const key=path.slice(url.length);
    assert(Object.hasOwn(tables,key),key);
    return R.clone(tables[key]);
  };
  const time=Date.now;
  try {
    Date.now=()=>now;
    const valid=()=>T.caller(api,env,event,command);
    assert.deepEqual(await valid(),{run,origin});
    for(const key of Object.keys(env))assert.throws(()=>T.request({...env,[key]:null},event),R.Refusal,key);
    for(const key of Object.keys(event.inputs))
      assert.throws(()=>T.request(env,{...event,inputs:{...event.inputs,[key]:'bad'}}),R.Refusal,key);
    for(const change of [{action:'publish'},{action:'retire'},{grant_at:observation.ended},{extra:'1'}])
      assert.throws(()=>T.request(env,{...event,inputs:{...event.inputs,...change}}),R.Refusal);
    for(const key of Object.keys(run))assert.throws(()=>T.active({...run,[key]:key==='conclusion'?'success':null},approved,source),R.Refusal,key);
    for(const key of Object.keys(approved))assert.throws(()=>T.active(run,{...approved,[key]:null},source),Error,key);
    for(const [object,key,value] of [[pr,'draft',true],[job,'runner_id',0],[pr,'state','closed'],
      [ci[0].job,'conclusion','failure'],[ci[1].run,'run_attempt',2],[ci[2].run,'updated_at',stamp(-1)],
      [tables['/git/ref/heads/main'].object,'sha',source],[old[3],'conclusion','success'],[old[4],'run_attempt',2]]){
      const previous=object[key];
      object[key]=value;
      await assert.rejects(valid,R.Refusal);
      object[key]=previous;
    }
    tables[history]=list('workflow_runs',[run,...old,{...run,id:777}]);
    await assert.rejects(valid,R.Refusal);
    tables[history]=list('workflow_runs',old);
    await assert.rejects(valid,R.Refusal);
    assert.equal(await V.inventory(api,null),null);
    tables[history]=list('workflow_runs',[run,...old]);
    env.GITHUB_JOB='manager3-interface';
    await assert.rejects(valid,R.Refusal);
    tables['/actions/runs/750/attempts/1/jobs?per_page=100']=list('jobs',
      [{...job,status:'completed',conclusion:'success'},{...job,id:999,name:env.GITHUB_JOB}]);
    assert.deepEqual(await valid(),{run,origin});
    Date.now=()=>Date.parse(origin.expires_at);
    await assert.rejects(valid,R.Refusal);
    // A generic APP admission, wrong head, foreign publisher, missing or
    // extra installed-base dispatch never acquire this route.
    const options={repository:R.REPOSITORY,baseSha:base,headSha:input.source,prNumber:input.pr,manager3:approved};
    for(const changes of [{publisher:{}},{manager3:null},{prNumber:33},{headSha:source},{baseSha:source}])
      await assert.rejects(()=>T.reconcile(api,[{id:50025828278}],{...options,...changes},input.slot,{}),R.Refusal);
    for(const rows of [[],[{id:123}],[{id:50025828278},{id:123}]])
      await assert.rejects(()=>T.reconcile(api,rows,options,input.slot,{}),R.Refusal);
    await assert.rejects(()=>O.inspect(api,[],options,input.slot,{}),R.Refusal);
    console.log('PASS #2100 branch-bound restore, reviewed caller, chronology, failed publication and grant isolation');
  } finally {Date.now=time;}
};
