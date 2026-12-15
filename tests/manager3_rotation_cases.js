'use strict';

// Each operation owns a fresh #1122 acquisition. Exercise the publisher and
// the closer's original artifact reader with synthetic GitHub and HTTP only.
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

module.exports=async function rotations({setup,result}) {
  const {slot,pr,base,source,merge,version}=result.publisher;
  const old=hash('previous')+version.slice(64);
  const title=action=>'m3-ui:v1:'+action+':'+slot.comment_id+':'+slot.updated_at;
  const binding={schema:'anytour.manager3-reviewed-ui.v1',reviewed:source,source,base,version,
    assets:digests(version),bundled:digests('bundled'),transfer_sha256:hash('packet')};
  const pin={...binding,merge,review_sha256:R.digest(binding)};
  const legacy=setup();
  legacy.event.inputs.previous='';
  assert.deepEqual(await legacy.authorize(),result);
  for(const [action,previous] of [['publish'],['restore',''],['restore',version],['publish',null],
    ['publish',old+' '],['restore','Bundled'],['restore',old.slice(1)],['activate',old],['rollback','bundled'],['retire','bundled'],['retire',old]]) {
    const state=setup();
    state.event.inputs.action=action;
    if(previous!==undefined) state.event.inputs.previous=previous;
    await assert.rejects(state.authorize(),{code:'manager3_inputs'});
  }

  const migrated=hash('migrated')+'-'+hash('former-app');
  for(const [action,previous] of [['publish','bundled'],['publish',old],['restore','bundled'],
    ['restore',old],['retire',migrated]]) {
    const state=setup();
    Object.assign(state.event.inputs,{action,previous});
    Object.assign(state.dispatch,{name:title(action),display_title:title(action)});
    const page=list('workflow_runs',[state.dispatch]);
    state.hook=path=>path.startsWith('/actions/workflows/manager3-ui-route.yml/')?page:undefined;
    const decision=await state.authorize(), p=decision.publisher;
    assert.deepEqual(p,{...result.publisher,action,previous});
    const route=state.hook;
    let snapshots=0;
    state.hook=path=>{
      if(route(path) && ++snapshots===2)
        return list('workflow_runs',[state.dispatch,{...state.dispatch,id:999}]);
      return route(path);
    };
    await assert.rejects(state.authorize(),{code:'manager3_route_count'});
    state.hook=route;
    state.dispatch.name=title('rollback');
    await assert.rejects(state.authorize(),{code:'manager3_route_origin'});
    state.dispatch.name=title(action);
    const [active,target]=action==='retire'?[previous,'bundled']:action==='publish'?[previous,version]:[version,previous];
    const intent={operation:'manager3_interface_rotation',action,run_id:p.run_id,active,target,installed:base,
      source,merge,publisher_sha256:R.digest({slot,pr,base,source,version,previous}),
      review_sha256:pin.review_sha256,record_sha256:p.record_sha256,revoked:false};
    const receipt={phase:'rotation_confirmed',active,target,installed:base,source,pr,run_id:p.run_id,version,
      command_sha256:R.digest(p),review_sha256:pin.review_sha256,writer_sha256:hash('writer'),
      intent_sha256:R.digest(intent),manager3_admitted:false,perform_actions:false,
      previous,served:digests(target),retained:action==='retire'?pin.assets:digests(active)};
    assert.equal(H.verifyReceipt(receipt,decision,pin),receipt);
    for(const delta of [{phase:'first_switch_confirmed'},{active:target},{target:active},
      {previous:version},{retained:{}},{served:{}},{run_id:'2222'},{intent_sha256:hash('another')},
      {command_sha256:hash('other')},{served:receipt.retained,retained:receipt.served},
      {perform_actions:true},{manager3_admitted:true},{extra:true}]) {
      assert.throws(()=>H.verifyReceipt({...receipt,...delta},decision,pin),{code:'manager3_unconfirmed'});
    }
    const seen=[];
    async function web(url,opts) {
      const release=url.searchParams.get('release'), asset=url.searchParams.get('asset');
      assert.equal(opts.redirect,'error');
      assert.equal(opts.credentials,'omit');
      assert.equal(url.searchParams.get('sha'),release==='bundled'?pin.bundled[asset]:null);
      seen.push(release+asset);
      return new Response((release===migrated?version:release)+asset,{headers:{'content-type':asset.endsWith('.css')?'text/css':'application/javascript'}});
    }
    assert.equal(await readback(receipt,pin,web),8);
    assert.deepEqual(seen,[...assets.map(k=>target+k),...assets.map(k=>active+k)]);
    await assert.rejects(readback(receipt,pin,async (url,opts)=>{
      const r=await web(url,opts);
      return url.searchParams.get('release')===active?new Response('stale',{headers:r.headers}):r;
    }),{code:'manager3_web_mismatch'});

    const inventory=async()=>page;
    await H.checkRequest(inventory,decision);
    for(const delta of [{id:999},{run_attempt:2},{actor:{id:99}},{name:title('activate')},
      {display_title:title('rollback')},{created_at:slot.updated_at}]) {
      await assert.rejects(H.checkRequest(async()=>list('workflow_runs',[{...state.dispatch,...delta}]),decision));
    }
    const earlier={...state.dispatch,id:111,status:'completed',conclusion:'success',
      created_at:R.iso(()=>Date.parse(slot.updated_at)-2000),updated_at:R.iso(()=>Date.parse(slot.updated_at)-1000)};
    await H.checkRequest(async()=>list('workflow_runs',[earlier,state.dispatch]),decision);
    for(const other of [{...earlier,status:'in_progress',conclusion:null},
      {...earlier,updated_at:state.dispatch.created_at},
      {...earlier,created_at:slot.updated_at},{...earlier,created_at:slot.updated_at,conclusion:'failure'}]) {
      await assert.rejects(H.checkRequest(async()=>list('workflow_runs',[other,state.dispatch]),decision),
        {code:'manager3_route_count'});
    }

    const run={...state.dispatch,status:'completed',conclusion:'success',updated_at:R.iso(Date.now)};
    const job=(name,id,steps)=>({name,id,run_id:run.id,run_attempt:1,head_sha:base,
      status:'completed',conclusion:'success',steps:steps.map(step)});
    const jobs=list('jobs',[job('prepare',12,['Check APP authority and rehearse both directions before the shared window']),
      job('manager3-interface',13,['Revalidate and switch the installed Manager3 interface','Preserve the Manager3 result'])]);
    const proof={receipt,pin,slot,binding:R.digest({decision,pin}),https:'verified',resources:8,verified_at:run.updated_at};
    const zip=storedZip('manager3-result.json',proof);
    const meta={id:88,name:'manager3-confirmed-'+run.id,expired:false,size_in_bytes:zip.length,
      digest:'sha256:'+hash(zip),workflow_run:{id:run.id,head_branch:'main',head_sha:base},created_at:run.updated_at};
    const api=async(method,path)=>{
      assert.equal(method,'GET');
      const prefix=R.API_ROOT+'/actions/runs/'+run.id;
      if(path===prefix+'/attempts/1/jobs?per_page=100')return jobs;
      assert.equal(path,prefix+'/artifacts?per_page=100');
      return list('artifacts',[meta]);
    };
    api.artifact=async()=>zip;
    const verified=await H.evidence(api,run,action);
    H.confirm(verified,run,decision,action);
    assert.throws(()=>H.confirm(verified,run,{...decision,publisher:{...p,run_id:'111'}},action));
    assert.throws(()=>H.confirm(verified,run,{...decision,publisher:{...p,action:'rollback'}},action));
    assert.throws(()=>H.confirm(verified,run,{...decision,publisher:{...p,previous:version}},action));
    await require('./manager3_rotation_close')({state,run,jobs,zip,meta,proof,web,decision});
    meta.workflow_run.id++;
    await assert.rejects(H.evidence(api,run,action),{code:'untrusted_artifact'});
    meta.workflow_run.id=run.id;
    meta.digest='sha256:'+hash('another');
    await assert.rejects(H.evidence(api,run,action),{code:'artifact_digest_mismatch'});
  }
  console.log('Manager3 independent publication and restoration checked against both sets of URLs and original receipts');
};
