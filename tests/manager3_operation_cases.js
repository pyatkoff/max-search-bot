'use strict';

// No shared comment writes. Every run proves its own unique grant and receipt.
const assert=require('node:assert/strict');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const H=require('../tools/manager3_app_history');
const {readback}=require('../tools/manager3_app_publish');
const {storedZip}=require('./run_deployment_release_regression');
const hash=data=>createHash('sha256').update(data).digest('hex');
const assets=['manager3.css','reader.css','manager3.js','reader.js'];
const digests=prefix=>Object.fromEntries(assets.map(k=>[k,hash(prefix+k)]));
const list=(key,rows)=>({total_count:rows.length,[key]:rows});
const step=name=>({name,status:'completed',conclusion:'success'});

const ops = require('../tools/manager3_operation_state');

module.exports=async function cases({setup,result,f,onlyApp=false}) {
  const {pr,base,source,merge,version}=result.publisher;
  const app=result.record.repository_release.closure;
  const candidate={schema:'anytour.manager3-reviewed-ui.v1',reviewed:source,source,base,version,
    assets:digests(version),bundled:digests('bundled'),transfer_sha256:hash('packet')};
  const pin={...candidate,merge,review_sha256:R.digest(candidate)};
  for (const [action,previous] of [['publish','bundled'],['restore','bundled'],['retire',hash('old')+'-'+hash('other')]]) {
    const state=setup();
    const grant_at=R.iso(()=>Date.parse(state.dispatch.created_at)-1000);
    const slot={...result.publisher.slot,grant_at};
    const title='m3-ui:v2:'+action+':'+slot.comment_id+':'+grant_at;
    state.comment.body=app.expected_terminal;
    const unchanged=R.clone(state.comment);
    Object.assign(state.dispatch,{name:title,display_title:title});
    Object.assign(state.event.inputs,{action,previous,grant_at});
    const grant={action,pr,base,source,version,previous,slot};
    state.pr.body='<!-- manager3-operation:v2 '+R.wire(grant).trim()+' -->';
    state.hook=path=>path.startsWith('/actions/workflows/manager3-ui-route.yml/') ||
      path.startsWith('/actions/runs?head_sha='+base+'&event=workflow_dispatch&') ?
      list('workflow_runs',[state.dispatch]):undefined;
    const decision=await state.authorize(),p=decision.publisher;
    const [active,target]=action==='retire'?[previous,'bundled']:action==='publish'?[previous,version]:[version,previous];
    const intent={operation:'manager3_interface_rotation',action,run_id:p.run_id,active,target,installed:base,
      source,merge,publisher_sha256:R.digest({slot,pr,base,source,version,previous}),
      review_sha256:pin.review_sha256,record_sha256:p.record_sha256,revoked:false};
    const receipt={phase:'rotation_confirmed',active,target,installed:base,source,pr,run_id:p.run_id,version,
      command_sha256:R.digest(p),review_sha256:pin.review_sha256,writer_sha256:hash('writer'),
      intent_sha256:R.digest(intent),manager3_admitted:false,perform_actions:false,
      previous,served:digests(target),retained:action==='retire'?pin.assets:digests(active)};
    assert.equal(H.verifyReceipt(receipt,decision,pin),receipt);
    const run={...state.dispatch,status:'completed',conclusion:'success',updated_at:R.iso(Date.now)};
    const job=(name,id,steps)=>({name,id,run_id:run.id,run_attempt:1,head_sha:base,
      status:'completed',conclusion:'success',steps:steps.map(step)});
    const jobs=list('jobs',[job('prepare',12,['Check APP authority and rehearse both directions before the shared window']),
      job('manager3-interface',13,['Recheck Manager3 admission before server access','Revalidate and switch the installed Manager3 interface','Preserve the Manager3 result',ops.terminal])]);
    const proof={publisher:p,receipt,pin,slot,binding:R.digest({decision,pin}),https:'verified',resources:8,verified_at:run.updated_at};
    const zip=storedZip('manager3-result.json',proof);
    const meta={id:88,name:'manager3-confirmed-'+run.id,expired:false,size_in_bytes:zip.length,
      digest:'sha256:'+hash(zip),workflow_run:{id:run.id,head_branch:'main',head_sha:base},created_at:run.updated_at};
    jobs.jobs[1].steps.at(-1).name=ops.terminal+' — '+meta.id+' — '+meta.digest.slice(7);
    if(action==='publish'){
      await require('./manager3_app_after_ui')({setup,run,jobs,meta,zip,terminal:app.expected_terminal});
      if(onlyApp)return;
    }
    assert.deepEqual(p.slot,slot);
    const grantEnd=R.iso(()=>Date.parse(grant_at)+30*60*1000);
    assert.equal(p.expires_at,grantEnd,'dispatch extended the UI grant');
    assert.equal(H.origin(state.dispatch).expires_at,R.iso(()=>Date.parse(grantEnd)+1000));
    if (action==='publish') {
      const clock=Date.now;
      try {
        Date.now=()=>Date.parse(grantEnd);
        await assert.rejects(state.authorize(),{code:'manager3_grant_expired'});
      } finally { Date.now=clock; }
    }
    assert.deepEqual(state.comment,unchanged);
    state.comment.body='PR999: выпуск занят';
    await assert.rejects(state.authorize());
    Object.assign(state.comment,unchanged);
    state.pr.body+='\n'+state.pr.body;
    await assert.rejects(state.authorize(),{code:'manager3_operation_binding'});
    const api=async(method,path)=>{
      assert.equal(method,'GET');
      const prefix=R.API_ROOT+'/actions/runs/'+run.id;
      if(path===prefix+'/attempts/1/jobs?per_page=100')return jobs;
      assert.equal(path,prefix+'/artifacts?per_page=100');
      return list('artifacts',[meta]);
    };
    api.artifact=async()=>zip;

    const read=rows=>ops.inspect(api,rows,{baseSha:base},app.binding,{record:result.record,record_digest:p.record_sha256});
    assert.throws(()=>H.confirm({proof},run,{...decision,publisher:{
      ...p,expires_at:H.origin(run).expires_at}},action),{code:'manager3_request_changed'});
    const report={path:R.PREFIX+'modeled-conversion-value-export.yml',status:'completed',conclusion:'failure'};
    assert.equal((await read([run,report]))[0].state,'confirmed');
    if (action==='publish') {
      // GitHub reports whole seconds. Equal timestamps cannot establish which came first.
      const stamp=seconds=>R.iso(()=>Date.parse(run.updated_at)+seconds*1000);
      for (const delta of [0,-1,1]) {
        const nextSlot={...slot,grant_at:stamp(delta)};
        const next={...state.dispatch,id:run.id+1,created_at:stamp(2),
          name:'Manager3 independent interface v2',
          display_title:'m3-ui:v2:restore:'+slot.comment_id+':'+nextSlot.grant_at};
        const publisher={...grant,slot:nextSlot,action:'restore',...H.origin(next,nextSlot)};
        const context={baseSha:base,headSha:source,prNumber:pr,manager3:publisher};
        for (const history of [[run,next],[next,run]]) {
          const inventory=async(method,url)=>{
            assert.equal(method,'GET');
            assert.equal(url,R.API_ROOT+'/actions/workflows/manager3-ui-route.yml/runs?head_sha='+base+
              '&event=workflow_dispatch&per_page=40');
            return list('workflow_runs',history);
          };
          const prepare=()=>H.checkRequest(inventory,{publisher});
          const guard=()=>ops.inspect(api,history,context,app.binding,
            {record:result.record,record_digest:p.record_sha256});
          if (delta<=0) {
            await assert.rejects(prepare(),{code:'manager3_route_count'},'ambiguous grant at UI completion');
            await assert.rejects(guard(),{code:'manager3_operation_overlap'});
          } else {
            await prepare();
            assert.deepEqual((await guard()).map(row=>row.state),['confirmed']);
          }
        }
      }
      assert.deepEqual(state.comment,unchanged);
      console.log('PASS v2 grant before and at completion refused, later accepted, both orders');
    }
    const named={...run,name:'Manager3 independent interface v2'};
    assert.equal((await read([named]))[0].state,'confirmed');
    await assert.rejects(read([{...named,name:'Manager3 interface request'}]),{code:'manager3_route_origin'});
    // Unknown legacy reports still stop the next APP. V2 must never trigger one.
    const orphan={...report,id:901,event:'workflow_run',head_sha:source,
      display_title:'m3-return:v1:'+run.id+':1',conclusion:'skipped'};
    await assert.rejects(require('../tools/release_slot_close').selectReleaseRuns(
      list('workflow_runs',[orphan]),{sha:source,run:902},async()=>assert.fail('unexpected read')),
      {code:'manager3_tail_parent'});
    for (const diff of [{run_attempt:2},{head_sha:source},{actor:{id:99}},{conclusion:'cancelled'},
      {status:'in_progress',conclusion:null},{display_title:'m3-ui:v3:'+action}]) {
      await assert.rejects(read([{...run,...diff}]));
    }
    await assert.rejects(read([run,{...run,id:5501}]));
    const archive='manager3-receipts/'+run.id+'/'+meta.id+'.zip';
    const commit='c'.repeat(40);
    const copy={type:'file',sha:R.gitBlob(zip),path:archive,encoding:'base64',content:zip.toString('base64'),size:zip.length};
    const expired=async(method,path)=>{
      assert.equal(method,'GET');
      if (path.endsWith('/artifacts?per_page=100')) return list('artifacts',[]);
      if (path===R.API_ROOT+'/git/ref/heads/manager3-receipts') {
        return {ref:'refs/heads/manager3-receipts',object:{type:'commit',sha:commit}};
      }
      assert.equal(path,R.API_ROOT+'/contents/'+archive+'?ref='+commit);
      return copy;
    };
    const old=Date.parse(run.updated_at)+8*86400000;
    const loadOriginal=clock=>ops.original(expired,run,jobs.jobs[1],meta.name,clock);
    await assert.rejects(loadOriginal(Date.now()),{code:'manager3_archive_missing'});
    assert.equal(R.wire((await loadOriginal(old)).proof),R.wire(proof));
    const {retain}=require('../tools/manager3_receipt_archive');
    const fs=require('node:fs'),path=require('node:path');
    const dir=fs.mkdtempSync(path.join(require('node:os').tmpdir(),'m3-receipt-'));
    const staging=path.join(dir,'new');
    const pins={...grant,run:run.id,installed:base};
    // Keep the real verifier between the publisher's ZIP reader and storage.
    // Only the repository, the package projection and the web replies are fixtures.
    const rows=[run];
    const live=async(method,url,...args)=>{
      assert.equal(method,'GET');
      const endpoint=url.slice(R.API_ROOT.length);
      if(endpoint==='/actions/runs/'+run.id)return run;
      if(endpoint==='/actions/workflows/manager3-ui-route.yml/runs?head_sha='+base+
        '&event=workflow_dispatch&per_page=40')return list('workflow_runs',rows);
      if(endpoint==='/issues/comments/'+slot.comment_id)return state.comment;
      if(endpoint.startsWith('/actions/runs/'+run.id+'/'))return api(method,url);
      if(endpoint==='/git/ref/heads/manager3-receipts'||endpoint.startsWith('/contents/'+archive))
        return expired(method,url);
      return f.api(method,url,...args);
    };
    live.artifact=api.artifact;
    let reads=0,intervene;
    const web=async url=>{
      if(++reads===8 && intervene)intervene();
      const asset=url.searchParams.get('asset'), release=url.searchParams.get('release');
      const prefix=action==='retire' && release===previous ? version : release;
      return new Response(prefix+asset,{headers:{
        'content-type':asset.endsWith('.css')?'text/css':'application/javascript'}});
    };
    const verify=options=>require('../tools/manager3_ui_verify').verify({...options,web,observe:()=>pin});
    const accepted=await verify({api:live,pins});
    assert.equal(accepted.app_slot_untouched,true);
    assert.equal(accepted.current_pointer,'unverified');
    assert.equal(accepted.target_at_switch,target);
    assert.equal(reads,8);
    if(action==='publish'){
      // A skipped writer proves no change, but cannot make a duplicate grant unique.
      const later=R.iso(()=>Date.parse(run.updated_at)+1000);
      const refused={...run,id:run.id+1,created_at:later,updated_at:later,conclusion:'failure',
        name:'Manager3 independent interface v2',display_title:'m3-ui:v2:restore:'+slot.comment_id+':'+later};
      const skipped=list('jobs',[
        {...job('prepare',14,[]),run_id:refused.id,conclusion:'failure'},
        {...job('manager3-interface',15,[]),run_id:refused.id,conclusion:'skipped'}
      ]);
      const mixed=async(method,url,...args)=>{
        assert.equal(method,'GET');
        if(url===R.API_ROOT+'/actions/runs/'+refused.id+'/attempts/1/jobs?per_page=100')return skipped;
        return live(method,url,...args);
      };
      mixed.artifact=live.artifact;
      const admission=()=>ops.inspect(mixed,rows,{baseSha:base},app.binding,
        {record:result.record,record_digest:p.record_sha256});
      for(const reverse of [false,true]){
        rows.splice(0,rows.length,...(reverse?[refused,run]:[run,refused]));
        assert.deepEqual((await admission()).map(r=>r.state).sort(),['confirmed','no_write']);
        assert.equal((await verify({api:mixed,pins})).app_slot_untouched,true);
        const original=refused.display_title;
        refused.display_title='m3-ui:v2:restore:'+slot.comment_id+':'+grant_at;
        await assert.rejects(admission(),{code:'manager3_operation_origin'});
        reads=0;
        await assert.rejects(verify({api:mixed,pins}),{code:'manager3_operation_origin'},
          'duplicate grant hidden by skipped writer');
        assert.equal(reads,0);
        refused.display_title='m3-ui:v2:restore:'+(slot.comment_id+1)+':'+later;
        await assert.rejects(admission(),{code:'manager3_operation_origin'});
        await assert.rejects(verify({api:mixed,pins}),{code:'manager3_operation_origin'},
          'foreign slot hidden by skipped writer');
        assert.equal(reads,0);
        refused.display_title=original;
      }
      rows.splice(0,rows.length,run);
      assert.deepEqual(state.comment,unchanged);
      console.log('PASS distinct skipped writer allowed, duplicate grant and foreign slot refused in both orders');
    }
    if(action==='retire'){
      // A second UI command on this APP leaves the APP issue and old URLs intact.
      const later=R.iso(()=>Date.parse(run.updated_at)+1000);
      const extra={...run,id:run.id+1,created_at:later,updated_at:later,
        name:'Manager3 independent interface v2',display_title:'m3-ui:v2:publish:'+slot.comment_id+':'+later};
      reads=0;
      intervene=()=>rows.push(extra);
      await assert.rejects(verify({api:live,pins}),{code:'manager3_route_count'});
      assert.equal(reads,8);
      assert.deepEqual(state.comment,unchanged);
      rows.pop();
      reads=0;
      intervene=()=>{rows[0]={...run,updated_at:later}};
      await assert.rejects(verify({api:live,pins}),{code:'manager3_request_changed'});
      assert.equal(reads,8);
      rows[0]=run;
      intervene=undefined;
    }
    try {
      const exported=await retain(live,pins,'export',staging,verify);
      assert.equal(exported.state,'local_only');
      assert.equal(exported.file,archive);
      assert.deepEqual(fs.readFileSync(path.join(staging,archive)),zip);
      await assert.rejects(retain(live,pins,'export',staging,verify),{code:'EEXIST'});
      await assert.rejects(retain(live,pins,'confirm','d'.repeat(40),verify),{code:'manager3_archive_changed'});
      const confirmed=await retain(live,pins,'confirm',commit,verify);
      assert.equal(confirmed.state,'copy_confirmed');
      assert.equal(confirmed.blob,R.gitBlob(zip));
      assert.equal(confirmed.digest,meta.digest);
      copy.sha='0'.repeat(40);
      await assert.rejects(retain(live,pins,'confirm',commit,verify),{code:'manager3_archive_changed'});
      copy.sha=confirmed.blob;
      let reads=0;
      const moving=async(method,url)=>{
        const response=await expired(method,url);
        if (response.ref && ++reads===2) response.object.sha='e'.repeat(40);
        return response;
      };
      await assert.rejects(ops.readCopy(moving,confirmed,commit),{code:'manager3_archive_changed'});
      const alteredPins={...pins,run:pins.run+1};
      await assert.rejects(retain(live,alteredPins,'export',path.join(dir,'bad'),
        options=>verify({...options,pins})),{code:'manager3_original_required'});
      assert.equal(fs.existsSync(path.join(dir,'bad')),false);
    } finally {
      fs.rmSync(dir,{recursive:true,force:true});
    }
    const altered=Buffer.from(zip);
    altered[10]^=1;
    copy.content=altered.toString('base64');
    await assert.rejects(loadOriginal(old),{code:'artifact_digest_mismatch'});
    const last=jobs.jobs[1].steps.pop();
    await assert.rejects(read([run]));
    jobs.jobs[1].steps.push(last);
    meta.digest='sha256:'+hash('different');
    await assert.rejects(read([run]),{code:'manager3_operation_terminal'});
    jobs.jobs[1].steps.at(-1).name=ops.terminal+' — '+meta.id+' — '+meta.digest.slice(7);
    await assert.rejects(read([run]),{code:'artifact_digest_mismatch'});
    const failed={...run,conclusion:'failure'};
    await assert.rejects(read([failed]));
    jobs.jobs[0].conclusion='failure';
    jobs.jobs[1].conclusion='skipped';
    await assert.rejects(read([failed]));
    jobs.jobs[1].steps=[];
    assert.equal((await read([failed]))[0].state,'no_write');
    const concurrent={baseSha:base,publisher:{...slot,updated_at:slot.updated_at}};
    assert.equal((await ops.inspect(api,[failed],concurrent,app.binding,{}))[0].state,'no_write');
    await assert.rejects(ops.withoutCleanRefusals(api,[failed]),{code:'manager3_operation_origin'});
    assert.deepEqual(await ops.withoutCleanRefusals(api,[failed],slot.comment_id),[]);
    jobs.jobs[1].conclusion='failure';
    await assert.rejects(ops.withoutCleanRefusals(api,[failed],slot.comment_id));
    await assert.rejects(ops.inspect(api,[failed],concurrent,app.binding,{}));
    // #2075 failed its first authorization inside the writer job. The old
    // combined step, lost replies and every attempted switch stay unknown.
    // Only the new read-only gate and an explicitly skipped switch qualify.
    const rejected=async()=>{
      await assert.rejects(ops.inspect(probe,[failed],concurrent,app.binding,{}));
      await assert.rejects(ops.withoutCleanRefusals(probe,[failed],slot.comment_id));
    };
    let archives=[];
    const probe=async(method,path)=>{
      assert.equal(method,'GET');
      if(path===R.API_ROOT+'/actions/runs/'+run.id+'/artifacts?per_page=100')return list('artifacts',archives);
      return api(method,path);
    };
    const [prep,writer]=jobs.jobs;
    prep.conclusion='success';
    const checkout='Run actions/checkout@v4';
    // Native skipped-step layout from the offline job 153601184215.
    const snapshot=['Set up job',checkout,checkout,'Recheck Manager3 admission before server access',
      'Revalidate and switch the installed Manager3 interface','Preserve the Manager3 result',
      ops.terminal+' —  — ','Post '+checkout,'Post '+checkout,'Complete job']
      .map((name,i)=>({...step(name),number:i<7?i+1:i+6,conclusion:i===3?'failure':i>=4&&i<=6?'skipped':'success'}));
    writer.steps=snapshot;
    assert.equal((await ops.inspect(probe,[failed],concurrent,app.binding,{}))[0].state,'no_write');
    assert.deepEqual(await ops.withoutCleanRefusals(probe,[failed],slot.comment_id),[]);
    for (const mutate of [
      a=>a.splice(3,1), a=>a.splice(4,1), a=>a.push({...a[4],number:12}),
      a=>a[3].conclusion='success', a=>a[3].name='other', a=>a[4].status='in_progress',
      a=>a[4].conclusion='failure', a=>a[4].conclusion='success',
      a=>a[4].number=3, a=>a[5].conclusion='success', a=>a[6].conclusion='failure',
      a=>a[6].name=ops.terminal+' — 1 — '+hash('foreign'),
      a=>a[2].name='extra operation', a=>a[9].conclusion='cancelled'
    ]) {
      writer.steps=structuredClone(snapshot);
      mutate(writer.steps);
      await rejected();
    }
    writer.steps=snapshot;
    archives=[meta];
    await rejected();
    archives=[];
    prep.conclusion='failure';
    await rejected();
    prep.conclusion='success';
    writer.id=prep.id;
    await rejected();
    console.log('PASS isolated pre-channel refusal and 17 ambiguous histories, both readers',action);
    assert.deepEqual(state.comment,unchanged);
  }
  console.log('PASS independent Manager3 grants, APP terminal unchanged, report failure, no-write and uncertain operations');
};
