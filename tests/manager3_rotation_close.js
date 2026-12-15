'use strict';

const assert=require('node:assert/strict');
const R=require('../tools/deployment_release');
const C=require('../tools/release_slot_close');
const {close}=require('../tools/manager3_app_close');
const {storedZip}=require('./run_deployment_release_regression');
const {createHash}=require('node:crypto');

module.exports=async function checkClose({state,run,jobs,zip,meta,proof,web,decision}) {
  const {slot,action,previous,version}=decision.publisher;
  const native=decision.record.repository_release.closure.expected_terminal;
  const title='m3-return:v1:'+run.id+':1';
  const tail={...run,id:8303,path:R.CLOSER,event:'workflow_run',name:title,display_title:title,
    created_at:R.iso(Date.now),status:'in_progress',conclusion:null};
  const env={...state.env,GITHUB_JOB:'release-slot',GITHUB_EVENT_NAME:'workflow_run',
    GITHUB_RUN_ID:String(tail.id),GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+R.CLOSER+'@refs/heads/main',
    CONFIGURE_RESULT:'skipped',PARENT_WORKFLOW:'Manager3 interface request'};
  const event={action:'completed',repository:run.repository,workflow_run:R.clone(run)};
  const list=item=>({total_count:1,workflow_runs:[item]});
  const step=(name,status='completed')=>({name,status,conclusion:status==='completed'?'success':null});
  const prepare='Prepare the exact release proof before terminal publication';
  const job={id:8456,run_id:tail.id,run_attempt:1,head_sha:run.head_sha,name:'release-slot',
    status:'in_progress',conclusion:null,steps:[
      step('Checkout exact installed release tools without persisted credentials'),step(prepare,'in_progress')]};
  const childJobs={total_count:2,jobs:[job,{...job,id:8457,name:'configure',status:'completed',conclusion:'skipped',steps:[]}]};
  const base='/actions/runs/'+run.id, child='/actions/runs/'+tail.id;
  const response={ [base]:run,[child]:tail,[base+'/attempts/1/jobs?per_page=100']:jobs,
    [child+'/attempts/1/jobs?per_page=100']:childJobs,
    [base+'/artifacts?per_page=100']:{total_count:1,artifacts:[meta]} };
  const longHistory=action==='publish'&&previous==='bundled';
  let duplicate=false;
  state.hook=p=>{
    if(p.startsWith('/actions/runs?head_sha=')||p.startsWith('/actions/workflows/manager3-ui-route.yml/'))return list(run);
    if(p.startsWith('/actions/workflows/modeled-conversion-value-export.yml/'))
      return longHistory?require('./manager3_history_windows').closers(tail,p,duplicate):list(tail);
    return response[p];
  };
  let patches=0, manifest;
  const api=C.makeApi('fixture',async(url,options)=>{
    if(options.method!=='PATCH')return state.fetchImpl(url,options);
    assert.equal(url,'https://api.github.com'+R.API_ROOT+'/issues/comments/'+slot.comment_id);
    assert.deepEqual(JSON.parse(options.body),{body:native});
    assert.equal(++patches,1);
    Object.assign(state.comment,{body:native,updated_at:R.iso(Date.now)});
    return new Response(JSON.stringify(state.comment));
  });
  const original=api.artifact;
  api.artifact=async item=>item.id===meta.id?zip:item.id===89?manifest:original(item);
  const exec=(prepare,read=web)=>close({api,env,event,prepare,fetchImpl:state.fetchImpl,web:read});
  if(longHistory){
    duplicate=true;
    await assert.rejects(exec(true),{code:'manager3_closer_origin'});
    assert.equal(patches,0);
    duplicate=false;
  }
  const prepared=await exec(true);
  assert.equal(prepared.proof.schema,'manager3-rotation-v1');
  assert.equal(prepared.proof.action,action);
  assert.equal(prepared.proof.previous,previous);
  assert.equal(prepared.proof.version,version);
  assert.equal(prepared.proof.transition.artifact,meta.id);
  assert.equal(prepared.proof.expected_terminal,native);
  assert.equal(prepared.publication_artifact,'manager3-rotation-'+tail.id+'-'+R.digest(prepared.proof));
  assert.equal(patches,0);
  env.PREPARED_RECORD_DIGEST=prepared.record_digest;
  manifest=storedZip('deployment-release-publication.json',prepared.proof);
  const artifact={...meta,id:89,name:prepared.publication_artifact,size_in_bytes:manifest.length,
    digest:'sha256:'+createHash('sha256').update(manifest).digest('hex'),
    created_at:tail.created_at,workflow_run:{...meta.workflow_run,id:tail.id}};
  response[child+'/artifacts?per_page=100']={total_count:1,artifacts:[artifact]};
  job.steps=[step(prepare),step(R.TERMINAL_BINDING_STEP+prepared.record_digest),step(R.TERMINAL_STEP,'in_progress')];
  const saved=event.workflow_run.display_title;
  event.workflow_run.display_title=saved.replace(action,action==='publish'?'restore':'publish');
  await assert.rejects(exec(false),{code:'manager3_route_origin'});
  event.workflow_run.display_title=saved;
  await assert.rejects(exec(false,async (url,opts)=>{
    const r=await web(url,opts);
    return url.searchParams.get('release')===proof.receipt.active?new Response('changed',{headers:r.headers}):r;
  }),{code:'manager3_web_mismatch'});
  const digest=artifact.digest;
  artifact.digest=meta.digest;
  await assert.rejects(exec(false),{code:'artifact_digest_mismatch'});
  artifact.digest=digest;
  assert.equal(patches,0);
  assert.equal(await exec(false),'released');
  assert.equal(patches,1);
  assert.equal(state.comment.body,native);
  await assert.rejects(exec(false),{code:'record_changed'});
  assert.equal(patches,1);
};
