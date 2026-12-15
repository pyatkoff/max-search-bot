'use strict';

// Drive the same installed APP fixture through prepare, artifact verification,
// terminal update and the next APP admission. All GitHub/HTTPS I/O is synthetic.
const assert=require('node:assert/strict');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const C=require('../tools/release_slot_close');
const H=require('../tools/manager3_app_history');
const {close}=require('../tools/manager3_app_close');
const {runGuard}=require('../tools/release_priority');
const {storedZip}=require('./run_deployment_release_regression');
const hash=bytes=>createHash('sha256').update(bytes).digest('hex');
const step=(name,status='completed')=>({name,status,conclusion:status==='completed'?'success':null});
const list=(key,items)=>({total_count:items.length,[key]:items});
const files=['manager3.css','reader.css','manager3.js','reader.js'];
const assets=prefix=>Object.fromEntries(files.map(x=>[x,hash(prefix+x)]));

module.exports=async function cases({setup,result}) {
  const {base,source,merge,version,slot,pr}=result.publisher;
  const native=result.record.repository_release.closure.expected_terminal;
  const binding={schema:'anytour.manager3-reviewed-ui.v1',reviewed:source,source,base,version,
    assets:assets('new'),bundled:assets('old'),transfer_sha256:hash('packet')};
  const pin={...binding,merge,review_sha256:R.digest(binding)};
  const state=setup(), repo=state.event.repository;
  const now=Date.now();
  const stamp=seconds=>R.iso(()=>now-seconds*1000);
  const runs=['activate','rollback'].map((action,i)=>({...state.dispatch,id:5401+i,
    display_title:'m3-ui:v1:'+action+':'+slot.comment_id+':'+slot.updated_at,
    name:'Manager3 interface request',created_at:stamp(120-i*60),updated_at:stamp(90-i*60),
    status:'completed',conclusion:'success'}));
  const tail={...runs[1],path:R.CLOSER,event:'workflow_run',id:7200,display_title:'m3-return:v1:5402:1',
    created_at:stamp(25),status:'in_progress',conclusion:null};
  const jobs={},archives=new Map(),artifacts={};
  const job=(run,name,id,steps)=>({name,id,run_id:run.id,run_attempt:1,head_sha:base,
    status:run.status,conclusion:run.conclusion,steps});
  function save(run,name,file,value) {
    const bytes=storedZip(file,value), id=run.id+9500;
    archives.set(id,bytes);
    artifacts[run.id]=list('artifacts',[{id,name,expired:false,size_in_bytes:bytes.length,
      digest:'sha256:'+hash(bytes),workflow_run:{id:run.id,head_sha:base,head_branch:'main'},created_at:stamp(12)}]);
  }
  function packageRun(run,action) {
    jobs[run.id]=list('jobs',[job(run,'prepare',run.id*2,[step('Check APP authority and rehearse both directions before the shared window')]),
      job(run,'manager3-interface',run.id*2+1,[step('Revalidate and switch the installed Manager3 interface'),
        step('Preserve the Manager3 result')])]);
    const publisher={...result.publisher,...H.origin(run),action};
    const decision={record:result.record,publisher};
    const [active,target]=action==='activate'?['bundled',version]:[version,'bundled'];
    const intent={operation:'first_manager3_interface',active,target,installed:base,source,merge,
      publisher_sha256:R.digest({slot,pr,base,source,version}),review_sha256:pin.review_sha256,
      record_sha256:publisher.record_sha256,revoked:false};
    const receipt={phase:'first_switch_confirmed',active,target,installed:base,source,pr,run_id:publisher.run_id,version,
      command_sha256:R.digest(publisher),review_sha256:pin.review_sha256,writer_sha256:hash('writer'),
      intent_sha256:R.digest(intent),manager3_admitted:false,perform_actions:false,
      served:target==='bundled'?pin.bundled:pin.assets};
    return {receipt,pin,slot,binding:R.digest({decision,pin}),https:'verified',resources:action==='activate'?4:8,
      verified_at:run.updated_at};
  }
  const proofs=runs.map((r,i)=>packageRun(r,i?'rollback':'activate'));
  const savePair=()=>runs.forEach((r,i)=>save(r,'manager3-confirmed-'+r.id,'manager3-result.json',proofs[i]));
  savePair();
  const checkout=step('Checkout exact installed release tools without persisted credentials');
  const own=job(tail,'release-slot',133,[checkout,step('Prepare the exact release proof before terminal publication','in_progress')]);
  jobs[tail.id]=list('jobs',[{...job(tail,'configure',132,[]),status:'completed',conclusion:'skipped'},own]);
  const env={...state.env,GITHUB_JOB:'release-slot',GITHUB_EVENT_NAME:'workflow_run',GITHUB_RUN_ID:String(tail.id),
    GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+R.CLOSER+'@refs/heads/main',CONFIGURE_RESULT:'skipped',
    PARENT_WORKFLOW:runs[1].name};
  const event={action:'completed',repository:repo,workflow_run:R.clone(runs[1])};
  const history=list('workflow_runs',runs),closers=list('workflow_runs',[tail]);
  state.hook=p=>{
    if(p.startsWith('/actions/runs?head_sha='+base+'&event=workflow_dispatch&'))return history;
    if(p.startsWith('/actions/workflows/manager3-ui-route.yml/'))return history;
    if(p.startsWith('/actions/workflows/modeled-conversion-value-export.yml/'))return closers;
    for(const run of [...runs,tail]) {
      const path='/actions/runs/'+run.id;
      if(p===path)return run;
      if(p===path+'/attempts/1/jobs?per_page=100')return jobs[run.id];
      if(p===path+'/artifacts?per_page=100')return artifacts[run.id];
    }
  };
  let patches=0, reads=0, fault=null;
  const api=C.makeApi('fixture',async(url,options)=>{
    if(options.method==='PATCH'){
      patches++;
      assert.equal(url,'https://api.github.com'+R.API_ROOT+'/issues/comments/'+slot.comment_id);
      assert.deepEqual(JSON.parse(options.body),{body:native});
      if(fault==='timeout')throw Error('dropped');
      Object.assign(state.comment,{body:native,updated_at:stamp(0)});
      return new Response(JSON.stringify(state.comment));
    }
    if(fault==='lost' && state.comment.body===native)throw Error('lost');
    return state.fetchImpl(url,options);
  });
  const readArtifact=api.artifact;
  api.artifact=async meta=>archives.get(meta.id) || readArtifact(meta);
  const web=async url=>{
    reads++;
    const asset=url.searchParams.get('asset');
    const prefix=url.searchParams.get('release')==='bundled'?'old':'new';
    return new Response(fault==='web'?'wrong':prefix+asset,{headers:{'content-type':asset.endsWith('.js')?'application/javascript':'text/css'}});
  };
  // The publish path must verify the original activation before the final
  // priority/slot read. Losing the lease during a ZIP read vetoes the command.
  const dispatchEnv={...state.env,GITHUB_RUN_ID:String(runs[1].id)};
  const dispatchEvent={...state.event,inputs:{...state.event.inputs,action:'rollback'}};
  const rollback=()=>require('../tools/manager3_app_admission').authorize({
    api,env:dispatchEnv,event:dispatchEvent,fetchImpl:state.fetchImpl,beforeGuard:H.checkRequest});
  const ready=R.clone(runs[1]);
  Object.assign(runs[1],{status:'in_progress',conclusion:null});
  const read=api.artifact;
  assert.equal((await rollback()).publisher.action,'rollback');
  for(const run of runs)run.name=run.display_title;
  const activation={...runs[0],status:'in_progress',conclusion:null};
  await H.checkRequest(async()=>list('workflow_runs',[activation]),result);
  await assert.rejects(H.checkRequest(async()=>list('workflow_runs',[{...activation,name:runs[1].name}]),result),
    {code:'manager3_route_origin'});
  assert.equal((await rollback()).publisher.action,'rollback');
  api.artifact=async meta=>{
    const bytes=await read(meta);
    if(meta.id===artifacts[runs[0].id].artifacts[0].id) state.comment.updated_at=stamp(15);
    return bytes;
  };
  await assert.rejects(rollback(),{code:'publisher_changed'});
  api.artifact=read;
  state.comment.updated_at=slot.updated_at;
  Object.assign(runs[1],ready);

  const exec=prepare=>close({api,env,event,prepare,fetchImpl:state.fetchImpl,web});
  // The event, REST detail and REST list may each use the workflow name or the exact run title.
  const names=[env.PARENT_WORKFLOW,runs[1].display_title];
  for(const fromEvent of names)for(const detail of names)for(const listed of names){
    event.workflow_run.name=fromEvent;
    runs[1].name=detail;
    history.workflow_runs=[runs[0],{...runs[1],name:listed}];
    assert.equal((await exec(true)).proof.expected_terminal,native);
  }
  history.workflow_runs=runs;
  const prepared=await exec(true);
  assert.equal(patches,0);
  assert.equal(prepared.proof.expected_terminal,native);
  assert.notEqual(native,'PR2047: установлено, выпуск свободен');
  env.PREPARED_RECORD_DIGEST=prepared.record_digest;
  save(tail,prepared.publication_artifact,'deployment-release-publication.json',prepared.proof);
  own.steps=[step(own.steps[1].name),step(R.TERMINAL_BINDING_STEP+prepared.record_digest),step(R.TERMINAL_STEP,'in_progress')];

  // The terminal command has started, but Jobs may still show the upload.
  const originalHook=state.hook;
  const jobPath='/actions/runs/'+tail.id+'/attempts/1/jobs?per_page=100';
  const [preparedStep,upload,terminal]=own.steps;
  const uploading=step(upload.name,'in_progress'), pending=step(terminal.name,'pending');
  const delays=[];
  let snapshots=[], jobReads=0;
  state.hook=path=>{
    if(path===jobPath) {
      jobReads++;
      if(snapshots.length) {
        const snapshot=R.clone(jobs[tail.id]);
        Object.assign(snapshot.jobs[1],snapshots.shift());
        return snapshot;
      }
    }
    return originalHook(path);
  };
  const lagged=(prepare=false)=>close({api,env,event,prepare,fetchImpl:state.fetchImpl,web,sleep:async ms=>{
    assert.equal(patches,0);
    assert.equal(reads,0);
    delays.push(ms);
  }});
  // The very first read can also precede Jobs switching from checkout
  // to the preparation step. Only a proven transition may be polled.
  const preparing=step(preparedStep.name,'in_progress');
  const waiting=step(preparedStep.name,'pending');
  const checkedOut={steps:[checkout,waiting,pending]};
  const checkingOut={steps:[step(checkout.name,'in_progress'),waiting,pending]};
  const setupStep=step('Set up job');
  const later=[step(R.TERMINAL_BINDING_STEP,'pending'),pending,step('Post '+checkout.name,'pending')];
  const started={steps:[setupStep,checkout,preparing,...later]};
  snapshots=[checkingOut,checkedOut,started];
  assert.deepEqual(await lagged(true),prepared);
  assert.deepEqual(delays,[2000,4000]);
  assert.equal(jobReads,3);
  assert.equal(patches,0);
  assert.equal(reads,0);
  for(const [sequence,code,expected] of [
    [[checkedOut,checkedOut,checkedOut,checkedOut],'manager3_closer_timeout',[2000,4000,8000]],
    [[checkedOut,checkingOut],'manager3_closer_changed',[2000]],
    [[checkedOut,{...started,id:own.id+1}],'manager3_closer_changed',[2000]],
    [[{steps:[step(terminal.name),checkout,preparing]}],'manager3_closer_step',[]],
    [[{steps:[upload,checkout,preparing]}],'manager3_closer_step',[]],
    [[{steps:[checkout]}],'manager3_closer_step',[]],
    [[{steps:[waiting]}],'manager3_closer_step',[]],
    [[checkedOut,{steps:[preparing]}],'manager3_closer_step',[2000]],
    [[{steps:[checkout,waiting,step(terminal.name)]}],'manager3_closer_step',[]],
    [[{steps:[waiting,checkout]}],'manager3_closer_step',[]],
    [[{steps:[checkout,waiting,preparing]}],'manager3_closer_step',[]],
    [[{steps:[checkout,waiting,terminal]}],'manager3_closer_step',[]],
    [[{steps:[{...checkout,conclusion:'failure'},waiting]}],'manager3_closer_step',[]],
    [[{steps:[checkout,{...waiting,conclusion:'failure'}]}],'manager3_closer_step',[]],
  ]) {
    snapshots=sequence.slice();
    delays.length=jobReads=0;
    await assert.rejects(lagged(true),{code});
    assert.deepEqual(delays,expected);
    assert.equal(jobReads,sequence.length);
    assert.equal(patches,0);
    assert.equal(reads,0);
  }
  const stale={steps:[preparedStep,uploading,pending]};
  const acquired=R.clone(state.comment);
  const queued={steps:[preparedStep,upload,step(terminal.name,'queued')]};
  for (const [sequence,code,expected] of [
    [[stale,stale,stale,stale],'manager3_closer_timeout',[2000,4000,8000]],
    [[stale,{id:own.id+1}],'manager3_closer_changed',[2000]],
    [[queued,stale],'manager3_closer_changed',[2000]],
    [[{steps:[preparedStep,terminal,upload]}],'manager3_closer_step',[]],
    [[{steps:[upload,preparedStep,terminal]}],'manager3_closer_step',[]],
    [[{steps:[preparedStep,uploading]}],'manager3_closer_step',[]],
    [[{steps:[preparedStep,uploading,pending,pending]}],'manager3_closer_step',[]],
    [[{steps:[preparedStep,uploading,terminal]}],'manager3_closer_step',[]],
    [[{steps:[preparedStep,uploading,{...pending,conclusion:'failure'}]}],'manager3_closer_step',[]],
    [[{steps:[preparedStep,{...uploading,name:upload.name+'x'},pending]}],'manager3_closer_upload',[]],
    [[{steps:[preparedStep,{...upload,conclusion:'skipped'},pending]}],'manager3_closer_upload',[]],
    [[stale,{steps:[preparedStep,{...upload,conclusion:'failure'},terminal]}],'manager3_closer_upload',[2000]],
  ]) {
    snapshots=sequence.slice();
    delays.length=jobReads=0;
    await assert.rejects(lagged(),{code});
    assert.deepEqual(delays,expected);
    assert.equal(jobReads,sequence.length);
    assert.equal(reads,0);
    assert.equal(patches,0);
  }
  snapshots=[stale];
  let clock=0;
  await assert.rejects(close({api,env,event,fetchImpl:state.fetchImpl,web,
    now:()=>clock,sleep:async()=>{clock=30000;}}),{code:'manager3_closer_timeout'});
  assert.equal(patches,0);
  // The shared deadline must also interrupt a GET already in flight.
  const stop=new AbortController();
  const interrupted=C.makeApi('fixture',async(url,{signal})=>{
    stop.abort();
    signal.throwIfAborted();
    return new Response('{}');
  });
  await assert.rejects(interrupted('GET',R.API_ROOT+jobPath,undefined,false,stop.signal),
    {code:'transport_failed'});
  // The initial ready snapshot is also inside the polling budget. An
  // exhausted first read must not start another request.
  for(const stopAt of ['/git/ref/heads/main',jobPath]) {
    clock=jobReads=0;
    const slow=async(method,path,...args)=>{
      assert.equal(clock,0);
      assert.ok(args[2] instanceof AbortSignal);
      const response=await api(method,path,...args);
      if(path===R.API_ROOT+stopAt)clock=30000;
      return response;
    };
    await assert.rejects(close({api:slow,env,event,fetchImpl:state.fetchImpl,web,now:()=>clock}),
      {code:'manager3_closer_timeout'});
    assert.equal(jobReads,stopAt===jobPath?1:0);
    assert.equal(patches,0);
    assert.equal(reads,0);
  }
  snapshots=[{},stale];
  delays.length=jobReads=0;
  await assert.rejects(lagged(),{code:'manager3_closer_changed'});
  assert.equal(patches,0);
  assert.equal(reads,8);
  assert.deepEqual(delays,[]);
  reads=jobReads=0;
  const pollingHook=state.hook;
  state.hook=path=>path==='/actions/runs/'+tail.id && reads===8
    ? {...tail,created_at:stamp(24)} : pollingHook(path);
  await assert.rejects(lagged(),{code:'manager3_closer_changed'});
  assert.equal(patches,0);
  assert.equal(jobReads,2);
  assert.equal(reads,8);
  state.hook=pollingHook;
  reads=jobReads=0;
  snapshots=[stale,queued];
  assert.equal(await lagged(),'released');
  assert.deepEqual(delays,[2000,4000]);
  assert.equal(jobReads,4); // Two pending snapshots, ready, final independent verification.
  assert.equal(reads,8);
  assert.equal(patches,1);
  Object.assign(state.comment,acquired);
  patches=reads=0;
  state.hook=originalHook;

  async function reject(obj,key,value,code) {
    const old=obj[key];
    obj[key]=value;
    savePair();
    await assert.rejects(exec(false),{code},key);
    assert.equal(patches,0);
    obj[key]=old;
    savePair();
  }
  await reject(env,'GITHUB_RUN_ATTEMPT','2','manager3_closer_context');
  await reject(env,'CONFIGURE_RESULT','success','manager3_closer_context');
  await reject(env,'PARENT_WORKFLOW',runs[1].display_title,'manager3_closer_context');
  for(const run of [event.workflow_run,runs[1]]) {
    await reject(run,'name',runs[0].display_title,'manager3_route_origin');
    await reject(run,'display_title',runs[0].display_title,'manager3_route_origin');
  }
  await reject(event,'workflow_run',{...runs[1],name:'other',display_title:'other'},'manager3_route_origin');
  await reject(history,'workflow_runs',[runs[0],{...runs[1],name:runs[1].name+' '}],'manager3_route_origin');
  await reject(runs[0],'name',runs[1].display_title,'manager3_route_origin');
  await reject(tail,'display_title','deploy-proof:v1:5402:1','manager3_closer_origin');
  await reject(history,'total_count',3,'manager3_route_inventory');
  await reject(runs[0],'conclusion','failure','producer_not_successful');
  await reject(runs[0],'run_attempt',2,'untrusted_workflow_run');
  await reject(jobs[5401].jobs[1],'conclusion','skipped','manager3_route_job');
  await reject(proofs[0],'resources',3,'manager3_web_unconfirmed');
  await reject(proofs[1],'https','unconfirmed','manager3_web_unconfirmed');
  await reject(proofs[0].receipt,'writer_sha256',hash('other'),'manager3_pair_changed');
  await reject(proofs[0].receipt,'served',pin.bundled,'manager3_unconfirmed');
  await reject(proofs[1],'binding',hash('changed'),'manager3_preparation_changed');
  await reject(state.pr,'draft',true,'manager3_pr');
  await reject(state.ci[2].job,'conclusion','skipped','manager3_ci_job');
  await reject(state.comment,'updated_at',stamp(100),'record_changed');
  await reject(artifacts[tail.id].artifacts[0],'digest','sha256:'+hash('other'),'artifact_digest_mismatch');
  fault='web';
  await assert.rejects(exec(false),{code:'manager3_web_mismatch'});
  assert.equal(patches,0);
  const next=()=>runGuard({env,fetchImpl:state.fetchImpl,admission:{repository:R.REPOSITORY,
    prNumber:pr,headSha:source,baseSha:base}});
  const active=R.clone(state.comment);
  for (const loss of ['timeout','lost',null]) {
    // Independent synthetic acquisitions, never a retry by the publisher.
    Object.assign(state.comment,active);
    fault=loss;
    patches=reads=0;
    if(loss)await assert.rejects(exec(false),{code:'write_unknown'});
    else assert.equal(await exec(false),'released');
    assert.equal(reads,8);
    assert.equal(patches,1);
    if(loss==='lost') {
      fault=null;
      assert.equal(state.comment.body,native);
      await assert.rejects(next(),{code:'interface_return_unconfirmed'});
    }
  }
  assert.equal(state.comment.body,native);
  await assert.rejects(exec(false),{code:'record_changed'});
  assert.equal(patches,1);
  tail.status=own.status='completed';
  tail.conclusion=own.conclusion='success';
  own.steps[2]=step(R.TERMINAL_STEP);
  assert.equal((await next()).allowed,true);
  // A later publish has its own acquisition and must close even if the
  // previous legacy return was already proven. Free text is insufficient.
  const second={...runs[1],id:5500,created_at:stamp(15),updated_at:stamp(12),
    display_title:'m3-ui:v1:publish:'+slot.comment_id+':'+stamp(16),name:'Manager3 interface request'};
  const third={...second,id:5501,created_at:stamp(6),updated_at:stamp(5),
    display_title:'m3-ui:v1:restore:'+slot.comment_id+':'+stamp(7)};
  const more=[];
  state.hook=p=>{
    if(p.startsWith('/actions/runs?head_sha='+base+'&event=workflow_dispatch&'))
      return list('workflow_runs',[...runs,...more]);
    return originalHook(p);
  };
  more.push(second);
  await assert.rejects(next(),{code:'interface_return_unconfirmed'});
  function complete(run,id,age) {
    const child={...tail,id,created_at:stamp(age),display_title:'m3-return:v1:'+run.id+':1'};
    closers.workflow_runs.push(child);
    closers.total_count++;
    jobs[id]=R.clone(jobs[tail.id]);
    for (const j of jobs[id].jobs) {j.run_id=id;j.id+=id;}
    return child;
  }
  const checkJob=state.hook;
  state.hook=p=>{
    const j=/^\/actions\/runs\/(72[12]0)\/attempts\/1\/jobs/.exec(p);
    if(j)return jobs[j[1]];
    return checkJob(p);
  };
  const publish=complete(second,7210,10);
  assert.equal((await next()).allowed,true);
  more.push(third);
  await assert.rejects(next(),{code:'interface_return_unconfirmed'});
  complete(third,7220,3);
  assert.equal((await next()).allowed,true);
  publish.conclusion='failure';
  await assert.rejects(next(),{code:'interface_return_unconfirmed'});
  publish.conclusion='success';
  jobs[7220].jobs[1].steps[2].conclusion='skipped';
  await assert.rejects(next(),{code:'interface_return_unconfirmed'});
  jobs[7220].jobs[1].steps[2].conclusion='success';
  more.push({...third,id:5502});
  await assert.rejects(next(),{code:'ambiguous_interface_return'});
  console.log('Manager3 original pair, single terminal update and next APP admission verified');
};
