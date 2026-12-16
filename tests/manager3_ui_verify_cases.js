'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const A=require('../tools/manager3_app_admission');
const C=require('../tools/release_slot_close');
const {verify}=require('../tools/manager3_ui_verify');
const {fixture,storedZip}=require('./run_deployment_release_regression');
const hash=data=>createHash('sha256').update(data).digest('hex');
const assets=['manager3.css','reader.css','manager3.js','reader.js'];
const digests=prefix=>Object.fromEntries(assets.map(k=>[k,hash(prefix+k)]));
const list=(key,rows)=>({total_count:rows.length,[key]:rows});
const repo={id:1342493152,full_name:R.REPOSITORY};


async function recovery2067() {
  const {interval,receipt}=require('../tools/manager3_2067_receipt');
  const actor={id:A.OWNER};
  const base='1ac8d1e730470dd1454a61ae138677706f82e75d';
  const common={repository:repo,head_repository:repo,actor,triggering_actor:actor,
    event:'push',path:A.ROUTE,workflow_id:454798596,run_attempt:1,
    created_at:'2026-12-16T10:47:37Z',status:'completed',conclusion:'success'};
  const inspections=[
    {...common,id:49771861706,head_sha:'dd6fd12f7c1fdbf6075382a80041e47972e57a16',
      head_branch:'prep/m3-reconcile-2067-1ac8d1e7'},
    {...common,id:49778694550,head_sha:'836805d3617391c47659e6acdb550624010a6050',
      head_branch:'ops/recover-pr2067-terminal-20261216'}
  ];
  const publication={...common,id:49696262569,head_branch:'main',head_sha:base,event:'workflow_dispatch',
    name:'Manager3 interface request',display_title:'m3-ui:v1:publish:6930365076:2026-12-16T01:49:52Z',
    updated_at:'2026-12-16T01:55:00Z'};
  const child={...publication,id:49696595073,path:R.CLOSER,event:'workflow_run',workflow_id:404979772,
    display_title:'m3-return:v1:49696262569:1',conclusion:'failure'};
  const rows=[publication,...inspections];
  function api(change=()=>{}) {
    return async(method,url)=>{
      assert.equal(method,'GET');
      const i=inspections.findIndex(r=>url===R.API_ROOT+'/actions/runs/'+r.id+'/attempts/1/jobs?per_page=100');
      assert.ok(i>=0);
      const run=inspections[i];
      const data=list('jobs',[i?'inspect-2067':'compare-originals','prepare','manager3-interface'].map((name,k)=>({
        id:k||(i?153355950358:153332394836),name,run_id:run.id,run_attempt:1,head_sha:run.head_sha,
        status:'completed',conclusion:k?'skipped':'success',steps:[]})));
      change(data);
      return data;
    };
  }
  assert.deepEqual(await interval(api(),rows),[publication]);
  const extra={...publication,id:2,conclusion:'failure'};
  assert.deepEqual(await interval(api(),[...rows,extra]),[publication,extra]);
  await assert.rejects(interval(api(),rows.slice(0,2)),{code:'m3_read_count'});
  await assert.rejects(interval(api(),[...rows,rows[2]]),{code:'m3_read_count'});
  await assert.rejects(interval(api(),[publication,rows[1],{...rows[2],actor:{id:1}}]),{code:'m3_read_origin'});
  for(const change of [
    d=>d.jobs[0].id++, d=>d.jobs[1].conclusion='success',
    d=>d.jobs[2].steps.push({name:'write'}),d=>d.jobs[0].run_attempt++
  ]) await assert.rejects(interval(api(change),rows),{code:'m3_read_jobs'});
  const digest='ec9c6b4bad1d22cc2bc5a629c9720896cfd741109c190fee373e2f4426842b80';
  await assert.rejects(receipt(api(),publication,child,'0'.repeat(64)),{code:'m3_recovery_target'});
  await assert.rejects(receipt(api(),publication,{...child,conclusion:'success'},digest),
    {code:'producer_not_successful'});
  await assert.rejects(receipt(async()=>list('jobs',[]),publication,child,digest),
    {code:'m3_preparation_changed'});
}

module.exports=async function cases({f,result}) {
  await recovery2067();
  const {slot,pr,base,source,merge,version:originalVersion}=result.publisher;
  const time=offset=>R.iso(()=>Date.parse(slot.updated_at)+offset*1000);
  const updated='e'.repeat(40);
  const next=fixture(updated,undefined,slot.owner_id);
  next.pr.number=56;
  next.pr.body=next.pr.body.replace(next.comment.updated_at,time(100));
  Object.assign(next.comment,{body:'PR56: выпуск занят',updated_at:time(100)});
  const prepared=await C.closeRelease({...next.options(),prepare:true});
  next.bindTerminal(prepared.record_digest);
  await C.closeRelease(next.options());
  next.complete();

  const old=hash('previous')+originalVersion.slice(64);
  const scenarios=[['publish','bundled',base,true],['restore','bundled',updated,true],['publish','bundled',base],['publish',old,updated],['restore',old,updated],
    ['retire',hash('retired')+'-'+hash('former core'),base]];
  // A verified terminal must survive replacement of APP's terminal by the
  // next installed release, without treating the old lease as still active.
  for(const [action,previous,installed,profile] of scenarios) {
    const manifest=JSON.stringify({schema:'anytour.manager3-ui.v4',base,core:{},assets:digests('bundled'),
      read:{schema:'anytour.manager3-read.v1',transcript:'full'}});
    const version=profile?hash(manifest)+'-'+hash(base):originalVersion;
    const current=installed===base?f:next;
    const comment={...current.comment,updated_at:time(150)};
    const request={id:5401,run_attempt:1,event:'workflow_dispatch',path:A.ROUTE,head_sha:base,head_branch:'main',
      repository:repo,head_repository:repo,actor:{id:A.OWNER},triggering_actor:{id:A.OWNER},
      name:'Manager3 interface request',display_title:'m3-ui:v1:'+action+':'+slot.comment_id+':'+slot.updated_at,
      created_at:time(1),updated_at:time(25),status:'completed',conclusion:'success'};
    const closer={...request,id:7310,event:'workflow_run',path:R.CLOSER,name:'Configure AnyTour modeled value goal',
      display_title:'m3-return:v1:'+request.id+':1',created_at:time(27),updated_at:time(50)};
    const pins={run:request.id,action,previous,slot,pr,base,source,version,installed};
    const pin={schema:'anytour.manager3-reviewed-ui.v1',reviewed:source,source,base,version,
      assets:digests(profile?'bundled':version),bundled:digests('bundled'),transfer_sha256:hash('packet')};
    pin.review_sha256=R.digest(pin);
    if(profile) Object.assign(pin,{read_manifest:manifest,changed:['manager3/read-profile.json']});
    const [active,target]=action==='retire'?[previous,'bundled']:action==='publish'?[previous,version]:[version,previous];
    const intent={operation:'manager3_interface_rotation',action,run_id:String(request.id),active,target,installed:base,
      source,merge,publisher_sha256:R.digest({slot,pr,base,source,version,previous}),
      review_sha256:pin.review_sha256,record_sha256:R.digest(f.record),revoked:false};
    const receipt={phase:'rotation_confirmed',active,target,installed:base,source,pr,run_id:String(request.id),version,
      command_sha256:hash('command'),review_sha256:pin.review_sha256,writer_sha256:hash('writer'),
      intent_sha256:R.digest(intent),manager3_admitted:false,perform_actions:false,
      previous,served:digests(target),retained:action==='retire'?pin.assets:digests(active)};
    if(profile) Object.assign(receipt,{previous_profile:'conditional',served:pin.assets,retained:pin.assets});
    const proof={receipt,pin:{...pin,merge},slot,binding:hash('decision'),https:'verified',resources:8,verified_at:time(15)};
    const bytes=new Map();
    function archive(run,id,name,file,data) {
      const zip=storedZip(file,data);
      bytes.set(id,zip);
      return {id,name,expired:false,size_in_bytes:zip.length,digest:'sha256:'+hash(zip),
        workflow_run:{id:run.id,head_branch:'main',head_sha:base},created_at:run.updated_at};
    }
    const first=archive(request,88,'manager3-confirmed-'+request.id,'manager3-result.json',proof);
    const transition={run:request.id,prepare:12,publish:13,artifact:first.id,digest:first.digest};
    const terminal={schema:'manager3-rotation-v1',base,source,pr,slot,version,closer:closer.id,job:15,
      installation:R.digest(f.record),action,previous,transition,expected_terminal:f.record.repository_release.closure.expected_terminal};
    const last=archive(closer,89,'manager3-rotation-'+closer.id+'-'+R.digest(terminal),R.PUBLICATION_FILE,terminal);
    const job=(run,name,id,steps)=>({name,id,run_id:run.id,run_attempt:1,head_sha:base,status:'completed',
      conclusion:steps.length?'success':'skipped',steps:steps.map((s,i)=>({name:s,number:i+1,status:'completed',conclusion:'success'}))});
    const routeJobs=[job(request,'prepare',12,['Check APP authority and rehearse both directions before the shared window']),
      job(request,'manager3-interface',13,['Revalidate and switch the installed Manager3 interface','Preserve the Manager3 result'])];
    const jobs=[job(closer,'configure',14,[]),job(closer,'release-slot',15,[
      'Prepare the exact release proof before terminal publication',R.TERMINAL_BINDING_STEP+R.digest(terminal),R.TERMINAL_STEP])];
    const prior='3'.repeat(40);
    const acrossApps='/actions/workflows/manager3-ui-route.yml/runs?created='+
      encodeURIComponent('>='+slot.updated_at)+'&per_page=100';
    let inventory=list('workflow_runs',[request]), snapshots=0;
    const api=async(method,url,...args)=>{
      assert.equal(method,'GET');
      const p=url.slice(R.API_ROOT.length);
      if(p==='/issues/comments/'+slot.comment_id)return comment;
      if(p==='/actions/runs/'+request.id)return request;
      if(p===acrossApps) {
        snapshots++;
        return inventory;
      }
      if(p==='/actions/workflows/manager3-ui-route.yml/runs?head_sha='+base+'&event=workflow_dispatch&per_page=40')
        return list('workflow_runs',[request]);
      if(p.startsWith('/actions/workflows/modeled-conversion-value-export.yml/'))
        return action==='retire'?require('./manager3_history_windows').closers(closer,p):list('workflow_runs',[closer]);
      if(p.startsWith('/commits?sha='+next.head+'&path=deploy_status.json&until='))return [{sha:prior}];
      if(p==='/compare/'+prior+'...'+next.head+'?per_page=1')return {status:'ahead',merge_base_commit:{sha:prior}};
      if(p==='/contents/deploy_status.json?ref='+prior)return f.api('GET',R.API_ROOT+'/contents/deploy_status.json?ref='+f.head);
      for(const [run,rows,meta] of [[request,routeJobs,first],[closer,jobs,last]]) {
        const prefix='/actions/runs/'+run.id;
        if(p===prefix+'/attempts/1/jobs?per_page=100')return list('jobs',rows);
        if(p===prefix+'/artifacts?per_page=100')return list('artifacts',[meta]);
      }
      return current.api(method,url,...args);
    };
    api.artifact=async meta=>bytes.get(meta.id);
    let reads=0;
    const web=async url=>{
      reads++;
      const release=url.searchParams.get('release'), asset=url.searchParams.get('asset');
      const prefix=profile?'bundled':action==='retire' && release===previous?version:release;
      return new Response(prefix+asset,{headers:{
        ...(profile?{'x-manager3-profile':release==='bundled'?'conditional':'full'}:{}),'content-type':asset.endsWith('.css')?'text/css':'application/javascript'}});
    };
    const options={api,pins,web,observe:()=>pin};
    const accepted=await verify(options);
    assert.equal(reads,8);
    assert.equal(accepted.current_pointer,'unverified');
    assert.equal(accepted.perform_actions,false);
    assert.equal(accepted.installed,installed);
    assert.equal(accepted.target_at_switch,target);
    assert.equal(snapshots,installed===base?0:2);
    const shifted=async(method,url,...args)=>url.endsWith('/actions/runs/'+(request.id+1))?request:api(method,url,...args);
    shifted.artifact=api.artifact;
    await assert.rejects(verify({...options,api:shifted,pins:{...pins,run:request.id+1}}),{code:'manager3_request_changed'});
    await assert.rejects(verify({...options,pins:{...pins,installed:source}}),{code:'main_changed'});
    await assert.rejects(verify({...options,observe:()=>({...pin,assets:digests('changed')})}),{code:'manager3_source_changed'});
    if(profile) {
      await assert.rejects(verify({...options,web:async url=>{
        const response=await web(url);
        response.headers.set('x-manager3-profile','full');
        return response;
      }}),{code:'manager3_web_profile'});
    }
    const previousStamp=comment.updated_at;
    await assert.rejects(verify({...options,web:url=>{
      comment.updated_at=time(160);
      return web(url);
    }}),{code:'manager3_verify_changed'});
    comment.updated_at=previousStamp;
    if(installed!==base) {
      // The old head still lists only the genuine request. Both sets of
      // immutable URLs work even when another APP has since switched the UI.
      const later={...request,id:5402,head_sha:installed,created_at:time(115),updated_at:time(135)};
      const intermediate={...later,head_sha:'6'.repeat(40),created_at:time(75),updated_at:time(85)};
      for(const row of [later,intermediate,{...later,conclusion:'failure'},
        {...intermediate,status:'queued',conclusion:null},
        {...later,display_title:'unknown',event:'push',head_sha:null}]) {
        inventory=list('workflow_runs',[request,row]);
        await assert.rejects(verify(options),{code:'manager3_intervening_request'});
      }
      inventory={...list('workflow_runs',[request]),total_count:2};
      await assert.rejects(verify(options),{code:'manager3_route_inventory'});
      inventory=list('workflow_runs',[]);
      await assert.rejects(verify(options),{code:'manager3_intervening_request'});
      inventory=list('workflow_runs',[request]);
      await assert.rejects(verify({...options,web:url=>{
        inventory=list('workflow_runs',[later,request]);
        return web(url);
      }}),{code:'manager3_intervening_request'});
      inventory=list('workflow_runs',[request]);
      const wrongHistory=async(method,url,...args)=>url.includes('/commits?sha=')?[]:api(method,url,...args);
      wrongHistory.artifact=api.artifact;
      await assert.rejects(verify({...options,api:wrongHistory}),{code:'manager3_original_installation'});
    }
    const originalBody=comment.body;
    comment.body=installed===base?'PR2047: выпуск занят':f.comment.body;
    await assert.rejects(verify(options));
    comment.body=originalBody;
    jobs[1].steps[2].conclusion='failure';
    await assert.rejects(verify(options),{code:'manager3_closer_step'});
    jobs[1].steps[2].conclusion='success';
    routeJobs[1].conclusion='failure';
    await assert.rejects(verify(options),{code:'manager3_route_job'});
    routeJobs[1].conclusion='success';
    const zipDir=fs.mkdtempSync(path.join(os.tmpdir(),'m3-verification-'));
    try {
      api.artifact=()=>assert.fail('download while using original local archives');
      for(const [id,zip] of bytes)fs.writeFileSync(path.join(zipDir,id+'.zip'),zip);
      assert.deepEqual(await verify({...options,zipDir}),accepted);
      for(const [id,zip] of bytes) {
        const file=path.join(zipDir,id+'.zip');
        const damaged=Buffer.from(zip);
        damaged[0]^=1;
        fs.writeFileSync(file,damaged);
        await assert.rejects(verify({...options,zipDir}),{code:'artifact_digest_mismatch'});
        fs.writeFileSync(file,zip);
      }
    } finally { fs.rmSync(zipDir,{recursive:true,force:true}); }
  }
  console.log('Manager3 original and later APP terminals verified with GitHub and local ZIP evidence');
};
