'use strict';
// Disposable checkout. Real Git lineage and v3 bytes, two synthetic v2 ZIPs.
// The APP terminal, CI, transport and both grants exist only in memory.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const R=require('../tools/deployment_release');
const A=require('../tools/manager3_app_admission');
const C=require('../tools/release_slot_close');
const H=require('../tools/manager3_app_history');
const O=require('../tools/manager3_operation_state');
const {verifyPreviousRelease}=require('../tools/release_priority');
const {verify,inspect}=require('../tools/manager3_ui_verify');
const {fixture,storedZip}=require('./run_deployment_release_regression');
const {original}=require('./snapshot2087');
const hash=data=>require('node:crypto').createHash('sha256').update(data).digest('hex');
const [base,source,installed,assetDir]=process.argv.slice(2);
const prev=R.archiveJson(original,'manager3-result.json');
const previous=prev.receipt.target,pr=6000,merge='c'.repeat(40);
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:A.OWNER};
const list=(key,rows)=>({total_count:rows.length,[key]:rows});
const time=s=>R.iso(()=>Date.parse('2026-12-17T09:00:00Z')+s*1000);
const route='/actions/workflows/manager3-ui-route.yml/runs?';
const pin={...inspect({base,source,installed}),merge};
const version=pin.version;
assert.equal(prev.publisher.pr,2087);
assert.equal(JSON.parse(pin.read_manifest).read.transcript,'full');
assert.notEqual(version,previous);
assert.deepEqual(pin.assets,prev.pin.assets);

async function app(sha,offset,number){
  const f=fixture(sha,undefined,A.OWNER);
  f.pr.number=number;
  f.pr.body=f.pr.body.replace(f.comment.updated_at,time(offset));
  Object.assign(f.comment,{updated_at:time(offset),body:'PR'+number+': выпуск занят'});
  const prepared=await C.closeRelease({...f.options(),prepare:true});
  f.bindTerminal(prepared.record_digest);
  await C.closeRelease(f.options());
  f.complete();
  f.comment.updated_at=time(offset+5);
  return f;
}

function rotate(f,action,id,offset){
  const slot={comment_id:f.comment.id,owner_id:A.OWNER,updated_at:f.comment.updated_at,grant_at:time(offset)};
  const run={id,run_attempt:1,event:'workflow_dispatch',path:A.ROUTE,head_sha:base,head_branch:'main',
    repository:repo,head_repository:repo,actor,triggering_actor:actor,name:'Manager3 independent interface v2',
    display_title:'m3-ui:v2:'+action+':'+slot.comment_id+':'+slot.grant_at,
    created_at:time(offset+1),updated_at:time(offset+20),status:'completed',conclusion:'success'};
  const owner={slot,pr,base,source,version,previous};
  const p={...owner,action,...H.origin(run,slot),merge,record_sha256:R.digest(f.record),
    branch:'synthetic/profile',body_sha256:hash(action),ci:['regression','guard','screenshots'].map((name,i)=>({name,run:6000+i,attempt:1,job:800+i}))};
  const decision={publisher:p,record:f.record};
  const [active,target]=action==='publish'?[previous,version]:[version,previous];
  const intent={operation:'manager3_interface_rotation',action,run_id:p.run_id,active,target,installed:base,
    source,merge,publisher_sha256:R.digest(owner),review_sha256:pin.review_sha256,record_sha256:p.record_sha256,revoked:false};
  const receipt={phase:'rotation_confirmed',active,target,installed:base,source,pr,run_id:p.run_id,version,
    command_sha256:R.digest(p),review_sha256:pin.review_sha256,writer_sha256:hash('writer'+id),
    intent_sha256:R.digest(intent),manager3_admitted:false,perform_actions:false,previous,
    served:pin.assets,retained:pin.assets,previous_profile:'conditional'};
  H.verifyReceipt(receipt,decision,pin);
  const proof={publisher:p,receipt,pin,slot,binding:R.digest({decision,pin}),https:'verified',resources:8,verified_at:time(offset+15)};
  const bytes=storedZip('manager3-result.json',proof);
  const meta={id:id+100,name:'manager3-confirmed-'+id,expired:false,size_in_bytes:bytes.length,
    digest:'sha256:'+hash(bytes),workflow_run:{id,head_branch:'main',head_sha:base},created_at:run.updated_at};
  const job=(name,n,steps)=>({name,id:n,run_id:id,run_attempt:1,head_sha:base,status:'completed',conclusion:'success',
    steps:steps.map((name,i)=>({name,number:i+1,status:'completed',conclusion:'success'}))});
  const jobs=[job('prepare',id*2,['Check APP authority and rehearse both directions before the shared window']),
    job('manager3-interface',id*2+1,[O.gate,'Revalidate and switch the installed Manager3 interface',
      'Preserve the Manager3 result',O.terminal+' — '+meta.id+' — '+hash(bytes)])];
  return {run,jobs,bytes,meta,pins:{...owner,action,run:id}};
}

async function main(){
  const f=await app(base,0,55),next=await app(installed,120,56);
  const old=R.clone(f.comment),fresh=R.clone(next.comment);
  const pub=rotate(f,'publish',5401,10),back=rotate(f,'restore',5402,45);
  const prior='3'.repeat(40);
  let rows=[pub.run,back.run],active=f;
  const seen=new Set(),downloads=new Set();
  const api=async(method,url,...args)=>{
    assert.equal(method,'GET');
    const p=url.slice(R.API_ROOT.length);
    if(p==='/actions/runs?head_sha='+base+'&event=workflow_dispatch&per_page=40' ||
       p===route+'head_sha='+base+'&event=workflow_dispatch&per_page=40')return list('workflow_runs',rows);
    if(p===route+'created='+encodeURIComponent('>='+back.pins.slot.grant_at)+'&per_page=100')
      return list('workflow_runs',[back.run]);
    for(const entry of [pub,back]){
      const head='/actions/runs/'+entry.run.id;
      if(p===head)return entry.run;
      if(p===head+'/attempts/1/jobs?per_page=100')return list('jobs',entry.jobs);
      if(p===head+'/artifacts?per_page=100')return list('artifacts',[entry.meta]);
    }
    if(p==='/commits?sha='+next.head+'&path=deploy_status.json&until='+encodeURIComponent(back.run.created_at)+'&per_page=1')
      return [{sha:prior}];
    if(p==='/compare/'+prior+'...'+next.head+'?per_page=1')return {status:'ahead',merge_base_commit:{sha:prior}};
    if(p==='/contents/deploy_status.json?ref='+prior)return f.api('GET',R.API_ROOT+'/contents/deploy_status.json?ref='+f.head);
    return active.api(method,url,...args);
  };
  api.artifact=async meta=>{
    const item=[pub,back].find(e=>e.meta.id===meta.id);
    if(!item)return active.api.artifact(meta);
    downloads.add(meta.id);
    return item.bytes;
  };
  const fetchImpl=async(url,options)=>{
    assert.equal(options.method||'GET','GET');
    assert.ok(url.startsWith('https://api.github.com'+R.API_ROOT+'/'));
    const path=url.slice('https://api.github.com'.length);
    const zip=path.match(/\/actions\/artifacts\/(\d+)\/zip$/);
    if(zip)return new Response(await api.artifact({id:Number(zip[1])}));
    return new Response(JSON.stringify(await api('GET',path,undefined,options.headers.Accept==='application/vnd.github.raw+json')));
  };
  const admit=()=>verifyPreviousRelease({repository:R.REPOSITORY,baseSha:base,headSha:installed,prNumber:56},'synthetic',fetchImpl);
  for(const order of [[pub.run,back.run],[back.run,pub.run]]){
    rows=order;
    downloads.clear();
    await admit();
    assert.deepEqual([...downloads].sort(),[5501,5502]);
    assert.deepEqual(f.comment,old);
  }
  console.log('PASS next APP previous-release gate, two v2 originals in both inventory orders');
  const bound={...f.record.repository_release.closure.binding,updated_at:back.run.updated_at};
  const guard=()=>O.inspect(api,rows,{baseSha:base,publisher:bound},f.record.repository_release.closure.binding,
      {record:f.record,record_digest:R.digest(f.record)});
  await assert.rejects(guard(),{code:'manager3_operation_overlap'});
  bound.updated_at=time(66);
  assert.deepEqual((await guard()).map(r=>r.state),['confirmed','confirmed']);
  console.log('PASS overlap at exact completion refused, following second accepted');
  const web=async (url,options)=>{
    assert.equal(options.cache,'no-store');
    assert.equal(options.credentials,'omit');
    const v=url.searchParams.get('release'),name=url.searchParams.get('asset');
    assert.ok([previous,version].includes(v)&&Object.hasOwn(pin.assets,name));
    seen.add(v+'/'+name);
    return new Response(fs.readFileSync(assetDir+'/active/'+name),{headers:{
      'content-type':name.endsWith('.css')?'text/css':'application/javascript',
      'x-manager3-profile':v===previous?'conditional':'full'}});
  };
  const check=async (state,sha)=>{
    active=state;
    seen.clear();
    const pins={...back.pins,installed:sha};
    const result=await verify({api,pins,web});
    assert.equal(result.https_resources,8);
    assert.equal(seen.size,8);
    assert.equal(result.operation.artifact,back.meta.id);
    assert.equal(result.closer.run,back.run.id);
    assert.equal(result.target_at_switch,previous);
    assert.equal(result.active_before,version);
    assert.equal(result.app_slot_untouched,true);
    assert.equal(result.current_pointer,'unverified');
    assert.equal(result.installed,sha);
    console.log('PASS restore receipt, same bytes and distinct profiles 8/8 on',sha);
  };
  await check(f,base);
  await check(next,installed);
  const pins={...back.pins,installed};
  await assert.rejects(verify({api,pins:{...pub.pins,installed},web}),{code:'manager3_route_count'});
  for(const wrong of [version,previous]){
    await assert.rejects(verify({api,pins,web:async(url,options)=>{
      const response=await web(url,options);
      if(url.searchParams.get('release')===wrong)
        response.headers.set('x-manager3-profile',wrong===version?'conditional':'full');
      return response;
    }}),{code:'manager3_web_profile'});
  }
  assert.deepEqual(next.comment,fresh);
  assert.deepEqual(f.comment,old);
  console.log('PASS superseded publication and incorrect profile on either side refused, both APP terminals stable');
}
main().catch(e=>{console.error(e.code||e.name,e.stack.slice(0,1200));process.exitCode=1;});
