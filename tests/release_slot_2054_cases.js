'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const C=require('../tools/release_slot_close');
const M=require('../tools/release_slot_2054_recovery');
const {storedZip}=require('./run_deployment_release_regression');

module.exports=async()=>{
  const {P}=M,ref='refs/heads/'+P.branch,sha='a'.repeat(40);
  const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:P.owner_id};
  const env={GITHUB_REPOSITORY:R.REPOSITORY,GITHUB_REPOSITORY_ID:String(repo.id),GITHUB_ACTOR_ID:String(P.owner_id),
    GITHUB_EVENT_NAME:'push',GITHUB_RUN_ID:'21',GITHUB_RUN_ATTEMPT:'1',GITHUB_REF:ref,GITHUB_SHA:sha,
    GITHUB_JOB:'release-slot-recovery',GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+R.CLOSER+'@'+ref,
    GITHUB_WORKFLOW_SHA:sha,GITHUB_TRIGGERING_ACTOR:'pyatkoff'};
  const event={repository:repo,ref,after:sha,before:'0'.repeat(40),created:true,forced:false,deleted:false,sender:actor};
  M.eventProof(env,event);
  for(const change of [{created:false},{before:P.sha},{after:P.sha},{forced:true},{sender:{id:5}},{deleted:true}])
    assert.throws(()=>M.eventProof(env,{...event,...change}),{code:'untrusted_2054_event'});
  for(const change of [{GITHUB_RUN_ATTEMPT:'2'},{GITHUB_WORKFLOW_SHA:P.sha},{GITHUB_TRIGGERING_ACTOR:'other'}])
    assert.throws(()=>M.eventProof({...env,...change},event),{code:'untrusted_2054_event'});
  assert.equal(R.unpublishedTerminalProfileForRef(ref),null);
  const b={comment_id:P.comment_id,owner_id:P.owner_id,head_sha:P.head_sha,updated_at:P.updated_at,pr:P.pr};
  const old={record:{repository_release:{closure:{binding:b,expected_terminal:M.TERMINAL,gates:[{run_id:P.deploy}]}}},
    blob:P.blob,record_digest:P.record_digest,commit:P.commit};
  const holder={id:P.comment_id,user:actor,author_association:'OWNER',issue_url:'https://api.github.com'+R.API_ROOT+
    '/issues/1122',body:'PR2054: выпуск занят',updated_at:P.updated_at};
  const t='2026-12-15T14:00:00Z',created_at='2026-12-15T13:50:00Z';
  const review='prep/m3-close-2054-20261215';
  const head={ref:review,sha,repo},base={ref:'main',sha:P.sha,repo};
  const pr={number:2110,state:'open',head,base,mergeable:true,merged:false,draft:false,merge_commit_sha:'f'.repeat(40)};
  const original={number:P.pr,state:'closed',merged:true,merge_commit_sha:P.sha,head:{repo,sha:P.head_sha},base,
    body:'<!-- release-slot-close:v1 '+JSON.stringify({...b,pr:undefined})+' -->'};
  const common={repository:repo,head_repository:repo,run_attempt:1,head_sha:sha,actor,triggering_actor:actor};
  const run={...common,id:21,head_branch:P.branch,created_at:t,path:R.CLOSER,event:'push',workflow_id:404979772,
    status:'in_progress',conclusion:null};
  const ci=[['regression-tests','Regression tests','regression'],['retired-domain-guard','Retired domain guard','guard'],
    ['workspace-v2-visual-qa','Workspace V2 visual QA','screenshots']].map(([file,name,job],i)=>({...common,job,
    head_branch:review,id:i+100,name,path:R.PREFIX+file+'.yml',created_at,updated_at:t,event:'pull_request',
    status:'completed',conclusion:'success',pull_requests:[pr]}));
  const jobs=['release-slot-recovery','configure','release-slot'].map((name,i)=>({name,id:30+i,run_id:21,
    run_attempt:1,head_sha:sha,status:i?'completed':'in_progress',conclusion:i?'skipped':null,steps:[],runner_id:i?null:11}));
  const archive={id:89,expired:false,created_at:t,workflow_run:{id:21,head_sha:sha,head_branch:P.branch}};
  const list=(key,rows)=>({total_count:rows.length,[key]:rows});
  let live=holder,bytes,writes=0,lose=false,changed=false;
  const api=async(method,path,body)=>{
    const p=path.slice(R.API_ROOT.length);
    assert(path.startsWith(R.API_ROOT));
    if(method==='PATCH'){
      assert.equal(p,'/issues/comments/'+P.comment_id);
      assert.deepEqual(body,{body:M.TERMINAL});
      writes++;
      live={...holder,body:body.body,updated_at:t};
      if(lose)throw new Error('response lost');
      return live;
    }
    assert.equal(method,'GET');
    if(p.startsWith('/git/ref/heads/'))return {ref:p.slice(5).replace('ref/','refs/'),object:{type:'commit',sha:p.endsWith('/main')?P.sha:sha}};
    if(p==='/pulls/2054')return original;
    if(p==='/pulls/2110')return pr;
    if(p==='/issues/comments/'+P.comment_id)return live;
    if(p.startsWith('/actions/workflows/manager3-ui-route.yml/'))return list('workflow_runs',[]);
    if(p.startsWith('/actions/workflows/modeled-conversion-value-export.yml/'))return list('workflow_runs',[run]);
    if(p==='/actions/runs/21')return run;
    if(p.startsWith('/actions/runs?head_sha='))return list('workflow_runs',p.includes('event=pull_request')?ci:[...ci,run]);
    if(p.includes('/artifacts?'))return list('artifacts',[archive]);
    if(p.includes('/attempts/1/jobs?')){
      const r=ci.find(r=>p.includes('/runs/'+r.id+'/'));
      return list('jobs',r?[{id:400+r.id,run_attempt:1,run_id:r.id,name:r.job,status:'completed',conclusion:'success',
        head_sha:sha}]:jobs);
    }
    assert.fail(p);
  };
  api.artifact=()=>bytes;
  const originals={failedUnpublishedTerminal:R.failedUnpublishedTerminal,readRecord:R.readRecord,requireOps:R.requireOps};
  const dir=fs.mkdtempSync(os.tmpdir()+'/terminal2054-');
  const args={api,event,env,proofFile:dir+'/proof.json'};
  try{
    // Pinned historical evidence is independently tested on the actual records.
    R.failedUnpublishedTerminal=async(a,p)=>{assert.equal(p,P);return old;};
    R.readRecord=async()=>changed?{...old,blob:sha}:old;
    R.requireOps=async(a,s)=>assert.equal(s,P.sha);
    const prepared=await C.resumeTerminal({...args,prepare:true});
    assert.equal(writes,0);
    const proof=R.readJson(args.proofFile);
    env.PREPARED_RECORD_DIGEST=R.digest(proof);
    assert.equal(prepared.record_digest,env.PREPARED_RECORD_DIGEST);
    const steps=['Prepare continuation of the original pre-write read refusal',
      R.TERMINAL_BINDING_STEP+prepared.record_digest,R.TERMINAL_STEP];
    jobs[0].steps=steps.map((name,i)=>({name,number:i+1,status:i===2?'in_progress':'completed',conclusion:i===2?null:'success'}));
    bytes=storedZip(R.PUBLICATION_FILE,proof);
    Object.assign(archive,{name:prepared.publication_artifact,size_in_bytes:bytes.length,
      digest:'sha256:'+createHash('sha256').update(bytes).digest('hex')});
    changed=true;
    await assert.rejects(C.resumeTerminal(args),{code:'changed_2054_record'});
    changed=false;
    ci[1].conclusion='failure';
    await assert.rejects(C.resumeTerminal(args),{code:'producer_not_successful'});
    ci[1].conclusion='success';
    archive.workflow_run.head_branch='main';
    await assert.rejects(C.resumeTerminal(args),{code:'untrusted_artifact'});
    archive.workflow_run.head_branch=P.branch;
    live={...holder,updated_at:t};
    await assert.rejects(C.resumeTerminal(args),{code:'record_changed'});
    assert.equal(writes,0);
    live=holder;
    assert.equal(await C.resumeTerminal(args),'released');
    assert.equal(writes,1);
    await assert.rejects(C.resumeTerminal(args),{code:'changed_2054_owner'});
    assert.equal(writes,1);
    live=holder;lose=true;
    await assert.rejects(C.resumeTerminal(args),{code:'write_unknown'});
    assert.equal(writes,2);
    await assert.rejects(M.verifyClosed(api,{baseSha:P.sha,headSha:sha}),{code:'untrusted_2054_successor'});
    // A real subsequent terminal is required before the one reviewed APP.
    const next={...pr,number:2111,head:{ref:M.NEXT,sha:M.HEAD,repo},mergeable_state:'clean',merge_commit_sha:'c'.repeat(40)};
    const target={prNumber:next.number,headSha:M.HEAD,baseSha:P.sha};
    const tree='84389b7ea5d830b9caba682958fd99377eb61003';
    const candidate={sha:next.merge_commit_sha,tree:{sha:tree},parents:[{sha:P.sha},{sha:M.HEAD}]};
    const nextRuns=ci.slice(0,2).map(r=>({...r,id:r.id+20,head_branch:M.NEXT,head_sha:M.HEAD,pull_requests:[next]}));
    const read=async(method,path)=>{
      assert.equal(method,'GET');
      const p=path.slice(R.API_ROOT.length);
      if(p==='/pulls/2111')return next;
      if(p==='/git/ref/heads/'+M.NEXT)return {ref:'refs/heads/'+M.NEXT,object:{type:'commit',sha:M.HEAD}};
      if(p==='/git/commits/'+candidate.sha)return candidate;
      if(p.startsWith('/actions/runs?head_sha='+M.HEAD))return list('workflow_runs',nextRuns);
      const r=nextRuns.find(r=>p.includes('/runs/'+r.id+'/attempts/1/jobs?'));
      if(r)return list('jobs',[{id:r.id+400,run_id:r.id,head_sha:M.HEAD,run_attempt:1,status:'completed',conclusion:'success',name:r.job}]);
      return api(method,path);
    };
    read.artifact=api.artifact;
    await assert.rejects(M.verifyClosed(read,target),{code:'producer_not_successful'});
    run.status='completed';run.conclusion='success';
    jobs[0].status='completed';jobs[0].conclusion='success';
    jobs[0].steps[2].status='completed';jobs[0].steps[2].conclusion='success';
    assert.deepEqual(C.bindingSnapshot(await M.verifyClosed(read,target)),b);
    jobs[0].steps[2].conclusion='skipped';
    await assert.rejects(M.verifyClosed(read,target),{code:'unconfirmed_2054_steps'});
    jobs[0].steps[2].conclusion='success';
    candidate.tree.sha=sha;
    await assert.rejects(M.verifyClosed(read,target),{code:'untrusted_2054_tree'});
    candidate.tree.sha=tree;
    bytes[0]^=1;
    await assert.rejects(M.verifyClosed(read,target),{code:'artifact_digest_mismatch'});
    assert.equal(writes,2);

  }finally{Object.assign(R,originals);fs.rmSync(dir,{recursive:true,force:true});}
};
