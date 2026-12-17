'use strict';

// Original APP-run receipts only. Both halves must describe the same acquisition,
// reviewed source, installed APP, prepared bytes and CI, including job attempts.
const R = require('./deployment_release');
const {stepResult} = require('./release_slot_close');
const {OWNER,ROUTE,repository,COMMAND_TTL_MS,rotation,version:isVersion} = require('./manager3_app_admission');
const check = R.requireValue;
const assets = ['manager3.css','reader.css','manager3.js','reader.js'];
const serverFiles = ['Manager3ReadHttp.php','Manager3ReadV1.php'];
const hashes = (v,server=false) => R.object(v) && Object.keys(v).length===(server?serverFiles:assets).length
  && (server?serverFiles:assets).every(k=>Object.hasOwn(v,k) && typeof v[k]==='string' && /^[0-9a-f]{64}$/.test(v[k]));

function validatePin(pin,p) {
  const {schema,base,source,version,reviewed,assets,bundled,transfer_sha256} = pin;
  const server = p.server===true;
  check(server === Object.hasOwn(pin,'server_manifest') && (!server || !Object.hasOwn(pin,'read_manifest')),
    'manager3_server_binding');
  if (server) {
    const hash = text => require('node:crypto').createHash('sha256').update(text).digest('hex');
    const wire = pin.server_manifest;
    check(p.slot.grant_at && rotation(p.action) && p.branch.startsWith('server/m3-') &&
      typeof wire==='string' && wire.length<=8192 && version===hash(wire)+'-'+hash(base),'manager3_server_version');
    const manifest = JSON.parse(wire);
    const changed = serverFiles.filter(name=>assets[name]!==bundled[name]).map(name=>'services/'+name);
    check(R.keys(manifest,['schema','base','core','assets']) && JSON.stringify(manifest)===wire &&
      manifest.schema==='anytour.manager3-server.v1' && manifest.base===base && R.same(manifest.assets,assets) &&
      R.same(pin.changed,changed) && serverFiles.every(name=>manifest.core['services/'+name]===bundled[name]),
      'manager3_server_manifest');
  }
  const profile = Object.hasOwn(pin,'read_manifest');
  if (profile) {
    const hash = text => require('node:crypto').createHash('sha256').update(text).digest('hex');
    const wire = pin.read_manifest;
    check(rotation(p.action) && typeof wire==='string' && wire.length<=8192
      && version===hash(wire)+'-'+hash(base),'manager3_read_version');
    const manifest = JSON.parse(wire);
    check(R.keys(manifest,['schema','base','core','assets','read']) && JSON.stringify(manifest)===wire
      && manifest.schema==='anytour.manager3-ui.v4' && manifest.base===base && R.same(manifest.assets,assets)
      && R.same(manifest.read,{schema:'anytour.manager3-read.v1',transcript:'full'})
      && Array.isArray(pin.changed) && pin.changed.includes('manager3/read-profile.json'),
      'manager3_read_manifest');
  }
  check(schema === (server?'anytour.manager3-reviewed-server.v1':'anytour.manager3-reviewed-ui.v1') && base===p.base && source===p.source
    && reviewed===source && pin.merge===p.merge && version===p.version && hashes(assets,server) && hashes(bundled,server)
    && (profile || !R.same(assets,bundled)) && /^[0-9a-f]{64}$/.test(transfer_sha256)
    && pin.review_sha256===R.digest({schema,base,source,version,reviewed,assets,bundled,transfer_sha256}),
  'manager3_receipt_source');
}

function title(action,slot) {
  if (slot.grant_at) return 'm3-ui:v2:'+action+':'+slot.comment_id+':'+slot.grant_at;
  return 'm3-ui:v1:'+action+':'+slot.comment_id+':'+slot.updated_at;
}

// A v2 write is authorized from the grant, never extended by queue time.
// The dispatch clock alone still bounds the subsequent HTTPS observation.
function origin(run,slot) {
  const grant=slot?.grant_at;
  if (grant!==undefined) check(R.stamp(grant) && grant<=run.created_at,'manager3_grant_expired');
  const expires_at=R.iso(()=>Date.parse(grant ?? run.created_at)+COMMAND_TTL_MS);
  check(run.created_at<expires_at,'manager3_grant_expired');
  return {run_id:String(run.id),expires_at};
}

function ownerRun(run,base,action,slot,completed) {
  const workflowName = slot.grant_at ? 'Manager3 independent interface v2' : 'Manager3 interface request';
  R.runIdentity(run,{id:run.id,attempt:1,head:base,workflow:ROUTE,event:'workflow_dispatch',completed});
  check(Number.isSafeInteger(run.id) && run.id>0 && repository(run.repository) && repository(run.head_repository)
    && run.display_title===title(action,slot) && (run.name===workflowName || run.name===run.display_title)
    && run.actor?.id===OWNER && run.triggering_actor?.id===OWNER && run.created_at>=(slot.grant_at || slot.updated_at)
    && (completed ? R.stamp(run.updated_at) : run.status==='in_progress'),'manager3_route_origin');
}

// A new UI command produces a separate workflow_run. Count that entire
// history, including other commands and their children, even when a single
// response would exceed the JSON budget. Never treat a page as a proof.
// Every accepted time range has its own complete bounded GitHub inventory.
async function readRuns(get,query,code) {
  const size=40, path=query+'&per_page='+size;
  const first=await get(path);
  const bounded=data=>R.boundedList(data,'workflow_runs',code);
  if(!(first?.total_count>size))return bounded(first);
  const runs=[],seen=new Map();
  const range=filter=>get(path+'&created='+encodeURIComponent(filter));
  let upper=null, data=first;
  // GitHub caps a filtered workflow search at 1000. Do not accept a
  // saturated search, or use a timestamp to drop a tied record.
  for(let pass=0;;pass++){
    const count=data?.total_count, rows=data?.workflow_runs;
    check(pass<32 && Number.isSafeInteger(count) && count>0 && count<1000 &&
      runs.length+count===first.total_count && Array.isArray(rows) &&
      rows.length===Math.min(count,size) && new Set(rows.map(r=>r?.id)).size===rows.length,code);
    for(const row of rows) {
      check(Number.isSafeInteger(row?.id) && row.id>0 && R.stamp(row.created_at) &&
        (!upper || row.created_at<upper) && (!seen.has(row.id)||R.same(seen.get(row.id),row)),code);
      seen.set(row.id,row);
    }
    if(count<=size){
      runs.push(...bounded(data));
      break;
    }
    // Keep every record in the oldest second on the older side. That
    // second may be split between this API page and the following page.
    const times=rows.map(r=>r.created_at).sort();
    const start=times.find(t=>t>times[0]);
    check(start,code);
    const window=upper ? start+'..'+R.iso(()=>Date.parse(upper)-1000) : '>='+start;
    const batch=bounded(await range(window));
    check(batch.length===rows.filter(r=>r.created_at>=start).length &&
      batch.every(r=>r.created_at>=start && (!upper||r.created_at<upper) &&
        seen.has(r.id) && R.same(seen.get(r.id),r)),code);
    runs.push(...batch);
    upper=start;
    data=await range('<'+upper);
  }
  check(runs.length===first.total_count && seen.size===runs.length &&
    new Set(runs.map(r=>r.id)).size===runs.length && R.same(first,await get(path)),code);
  return runs;
}

// V2 observes the same free APP terminal across rotations. A grant needs
// a strictly later second than the preceding native run's completion.
function endedBeforeGrant(run, grant) {
  return run.status==='completed' && R.stamp(run.created_at) && R.stamp(run.updated_at) &&
    run.created_at<=run.updated_at && R.stamp(grant) && run.updated_at<grant;
}

async function inventory(api,input,completed) {
  const {base,action,slot} = input;
  const runs=await readRuns(path=>api('GET',R.API_ROOT+path),
    '/actions/workflows/manager3-ui-route.yml/runs?head_sha='+base+'&event=workflow_dispatch',
    'manager3_route_inventory');
  // Never infer that a failed or still pending request left the server unchanged.
  check(runs.every(r=>R.stamp(r.created_at)),'manager3_route_inventory');
  const since=slot.grant_at || slot.updated_at;
  const retained = completed ? await require('./manager3_operation_state').withoutCleanRefusals(api,runs,slot.comment_id) : runs;
  const current=retained.filter(r=>slot.grant_at ? !endedBeforeGrant(r,since) :
    r.created_at>=since || r.status!=='completed' ||
    (rotation(action) && (!R.stamp(r.updated_at) || r.updated_at>since)));
  check(rotation(action) || ['activate','rollback'].includes(action),'manager3_route_origin');
  const actions=action==='rollback'?['activate','rollback']:[action];
  check(current.length===actions.length,'manager3_route_count');
  const pair=actions.map(a=>{
    const row=current.find(r=>r.display_title===title(a,slot));
    check(row,'manager3_route_missing');
    ownerRun(row,base,a,slot,completed || a!==action);
    return row;
  });
  if(pair.length===2)check(pair[0].id!==pair[1].id && pair[0].updated_at<=pair[1].created_at,'manager3_route_order');
  return pair;
}

async function evidence(api,run,action) {
  const path=R.API_ROOT+'/actions/runs/'+run.id;
  const jobs=R.boundedList(await api('GET',path+'/attempts/1/jobs?per_page=100'),'jobs','manager3_route_jobs');
  check(jobs.length===2 && jobs.every(j=>j.run_id===run.id && j.run_attempt===1 && j.head_sha===run.head_sha
    && j.status==='completed' && j.conclusion==='success'),'manager3_route_job');
  const prepare=jobs.find(j=>j.name==='prepare'), publish=jobs.find(j=>j.name==='manager3-interface');
  check(prepare && publish && R.positive(prepare.id) && R.positive(publish.id) && prepare.id!==publish.id
    && stepResult(prepare,'Check APP authority and rehearse both directions before the shared window')==='success'
    && stepResult(publish,'Revalidate and switch the installed Manager3 interface')==='success'
    && stepResult(publish,'Preserve the Manager3 result')==='success','manager3_route_steps');
  const independent = run.display_title?.startsWith('m3-ui:v2:');
  const name='manager3-confirmed-'+run.id;
  let meta,proof;
  if (independent) {
    const ops=require('./manager3_operation_state');
    check(stepResult(publish,ops.gate)==='success','manager3_route_steps');
    ({meta,proof}=await ops.original(api,run,publish,name));
  } else {
    meta=await R.findArtifact(api,run,name);
    proof=await R.artifactJson(api,meta,'manager3-result.json',run,name);
  }
  check(R.keys(proof,['pin','receipt','slot','binding','https','resources','verified_at',...(independent?['publisher']:[])]) && proof.https==='verified'
    && proof.resources===(proof.publisher?.server===true?2:action==='activate'?4:8) && R.stamp(proof.verified_at)
    && run.created_at<=proof.verified_at && proof.verified_at<=run.updated_at
    && proof.verified_at<origin(run).expires_at,'manager3_web_unconfirmed');
  return {proof,ref:{run:run.id,prepare:prepare.id,publish:publish.id,artifact:meta.id,digest:meta.digest}};
}

function receiptProfile(pin,receipt,previous,retiring,prior) {
  const profile = {};
  if (Object.hasOwn(pin,'read_manifest')) {
    const value = receipt.previous_profile;
    check(previous==='bundled' ? value==='conditional' : retiring ? value==='full'
      : value==='full' || (value==='conditional' && R.same(prior,pin.assets)), 'manager3_previous_profile');
    profile.previous_profile=value;
  }
  return profile;
}

function verifyReceipt(receipt, decision, pin) {
  const p = decision.publisher;
  const {action,run_id,slot,pr,base,source,version} = p;
  const independent = rotation(action);
  const previous = independent ? p.previous : 'bundled';
  const forward = action==='publish' || action==='activate';
  const retiring = action==='retire';
  const [active,target] = retiring ? [previous,'bundled'] : forward ? [previous,version] : [version,previous];
  const owner = {slot,pr,base,source,version};
  const operation = independent ? {operation:p.server===true?'manager3_server_rotation':'manager3_interface_rotation',action,run_id}
    : {operation:'first_manager3_interface'};
  validatePin(pin,p);
  check(R.object(receipt) && typeof receipt.writer_sha256==='string' && /^[a-f0-9]{64}$/.test(receipt.writer_sha256) &&
    (independent || ['activate','rollback'].includes(action)),'manager3_unconfirmed');
  // The installed receiver checks the retained manifest under the lock.
  // Its archived hashes are checked again against the four immutable URLs.
  let prior=pin.bundled;
  if (independent) {
    owner.previous=previous;
    if (retiring) {
      // After an APP change the same reviewed UI bytes have a new version.
      // Compare all four retained hashes against that fresh rebuild.
      check(isVersion(previous) && previous.slice(65)!==version.slice(65),'manager3_unconfirmed');
    } else if (previous!=='bundled') {
      prior=forward?receipt.retained:receipt.served;
      check(previous!==version && isVersion(previous) && hashes(prior,p.server===true),'manager3_unconfirmed');
    }
  }
  const profile=receiptProfile(pin,receipt,previous,retiring,prior);
  const intent = {...operation,active,target,installed:base,source,merge:p.merge,
    publisher_sha256:R.digest(owner),review_sha256:pin.review_sha256,record_sha256:p.record_sha256,revoked:false};
  check(R.same(receipt,{phase:independent?'rotation_confirmed':'first_switch_confirmed',
    active,target,installed:base,source,pr,run_id,version,command_sha256:R.digest(p),review_sha256:pin.review_sha256,
    writer_sha256:receipt.writer_sha256,intent_sha256:R.digest(intent),
    manager3_admitted:false,perform_actions:false,served:forward?pin.assets:prior,
    ...profile,...(independent?{previous,retained:forward?prior:pin.assets}:{})}),'manager3_unconfirmed');
  return receipt;
}

function confirm({proof},run,decision,action) {
  const publisher={...decision.publisher,action,...origin(run,decision.publisher.slot)};
  // Only a legacy rollback may reconstruct another command's publisher.
  if (rotation(action) || rotation(decision.publisher.action))
    check(R.same(publisher,decision.publisher),'manager3_request_changed');
  const bound={record:decision.record,publisher};
  check(R.same(proof.slot,publisher.slot) && proof.binding===R.digest({decision:bound,pin:proof.pin}),
    'manager3_preparation_changed');
  verifyReceipt(proof.receipt,bound,proof.pin);
}

async function checkRequest(api,decision) {
  const p=decision.publisher;
  const runs=await inventory(api,p,false);
  check(String(runs.at(-1).id)===p.run_id && (!rotation(p.action) || origin(runs[0],p.slot).expires_at===p.expires_at),
    'manager3_request_changed');
  if (p.action==='rollback') confirm(await evidence(api,runs[0],'activate'),runs[0],decision,'activate');
}

module.exports={readRuns,endedBeforeGrant,inventory,origin,ownerRun,evidence,receiptProfile,verifyReceipt,confirm,checkRequest};
