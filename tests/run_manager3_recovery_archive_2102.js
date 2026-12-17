'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),A=require('../tools/manager3_app_admission');
const H=require('../tools/manager3_app_history');
const T=require('../tools/manager3_restore_2100'),V=require('../tools/manager3_proof_2100');
const {input,observation}=V;
const {branch,ref,base}=T;
const source='a'.repeat(40),repo={id:1342493152,full_name:R.REPOSITORY},actor={id:A.OWNER};
const list=(key,rows)=>({total_count:rows.length,[key]:rows});
const fs=require('node:fs'),path=require('node:path'),os=require('node:os');
const {createHash}=require('node:crypto');
const {storedZip}=require('./run_deployment_release_regression');
const {command:verify}=require('../tools/manager3_app_publish');

async function main(){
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

  env.GITHUB_JOB='manager3-interface';
  tables['/actions/runs/750/attempts/1/jobs?per_page=100']=list('jobs',
    [{...job,status:'completed',conclusion:'success'},{...job,id:999,name:env.GITHUB_JOB}]);
  assert.equal(approved.base,base);
  assert.notEqual(source,base);
  assert.notEqual(source,approved.source);
  const proof={binding:'d'.repeat(64),publisher:approved,https:'verified',resources:8};
  const zip=storedZip('manager3-result.json',proof);
  const digest=createHash('sha256').update(zip).digest('hex');
  const meta={id:35,name:'manager3-confirmed-750',expired:false,size_in_bytes:zip.length,
    workflow_run:{id:run.id,head_sha:source,head_branch:branch},digest:'sha256:'+digest,created_at:stamp(-1000)};
  const root=fs.mkdtempSync(path.join(os.tmpdir(),'m3-2102-'));
  const time=Date.now,fetch=globalThis.fetch;
  try {
    Date.now=()=>now;
    Object.assign(env,{GITHUB_TOKEN:'offline',GITHUB_EVENT_PATH:path.join(root,'event.json'),RUNNER_TEMP:root,
      PREPARED_BINDING:proof.binding,MANAGER3_ARCHIVE_ID:'35',MANAGER3_ARCHIVE_SHA:digest});
    fs.writeFileSync(env.GITHUB_EVENT_PATH,R.wire(event));
    fs.writeFileSync(path.join(root,'manager3-result.json'),R.wire(proof));
    const prefix='https://api.github.com'+R.API_ROOT;
    const json=data=>new Response(JSON.stringify(data));
    async function test(change,expected,counters){
      let passes=0,pages=0,downloads=0;
      globalThis.fetch=async (url,options)=>{
        assert.equal(options.method,'GET');
        assert(url.startsWith(prefix+'/'));
        const key=url.slice(prefix.length);
        if(key==='/actions/runs/750')passes++;
        if(key==='/actions/runs/750/artifacts?per_page=100'){
          pages++;
          if((change==='lag'&&pages===1)||(change==='vanished'&&pages===2))return json(list('artifacts',[]));
          const row=R.clone(meta);
          if(change==='main')row.workflow_run.head_branch='main';
          if(change==='installed')row.workflow_run.head_sha=base;
          if(change==='package')row.workflow_run.head_sha=input.source;
          return json(list('artifacts',[row]));
        }
        if(key==='/actions/artifacts/35/zip'){
          downloads++;
          return downloads===1?new Response(null,{status:404}):new Response(zip);
        }
        assert(Object.hasOwn(tables,key),key);
        const row=R.clone(tables[key]);
        if(passes===2){
          if(change==='review'&&key==='/git/ref/heads/'+branch)row.object.sha=base;
          if(change==='app'&&key==='/git/ref/heads/main')row.object.sha=source;
          if(change==='closed'&&key==='/pulls/33')row.state='closed';
          if(change==='ci'&&key==='/actions/runs/762/attempts/1/jobs?per_page=100')row.jobs[0].conclusion='failure';
        }
        return json(row);
      };
      const read=()=>verify('verify-archive',env);
      if(expected)await assert.rejects(read,{code:expected},change);
      else await read();
      assert.deepEqual([passes,pages,downloads],counters,change);
      console.log('PASS '+change+' '+(expected||'verified')+' '+counters.join('/'));
    }
    await test('lag',null,[3,3,2]);
    for(const c of ['main','installed','package'])await test(c,'untrusted_artifact',[1,1,0]);
    for(const c of ['review','app','closed','ci'])await test(c,'manager3_2100_restore',[2,1,1]);
    await test('vanished','publication_artifact_missing',[2,2,1]);
  } finally {
    Date.now=time;
    globalThis.fetch=fetch;
    fs.rmSync(root,{recursive:true,force:true});
  }
}
main().catch(error=>{console.error(error);process.exitCode=1;});
