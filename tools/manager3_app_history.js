'use strict';

// Original APP-run receipts only. Both halves must describe the same acquisition,
// reviewed source, installed APP, prepared bytes and CI, including job attempts.
const R = require('./deployment_release');
const {stepResult} = require('./release_slot_close');
const {OWNER,ROUTE,repository,COMMAND_TTL_MS,rotation,version:isVersion} = require('./manager3_app_admission');
const check = R.requireValue;
const assets = ['manager3.css','reader.css','manager3.js','reader.js'];
const hashes = v => R.object(v) && Object.keys(v).length===assets.length
  && assets.every(k=>Object.hasOwn(v,k) && typeof v[k]==='string' && /^[0-9a-f]{64}$/.test(v[k]));

function validatePin(pin,p) {
  const {schema,base,source,version,reviewed,assets,bundled,transfer_sha256} = pin;
  check(schema === 'anytour.manager3-reviewed-ui.v1' && base===p.base && source===p.source
    && reviewed===source && pin.merge===p.merge && version===p.version && hashes(assets) && hashes(bundled)
    && !R.same(assets,bundled) && /^[0-9a-f]{64}$/.test(transfer_sha256)
    && pin.review_sha256===R.digest({schema,base,source,version,reviewed,assets,bundled,transfer_sha256}),
  'manager3_receipt_source');
}

function title(action,slot) {
  return 'm3-ui:v1:'+action+':'+slot.comment_id+':'+slot.updated_at;
}

function origin(run) {
  return {run_id:String(run.id),expires_at:R.iso(()=>Date.parse(run.created_at)+COMMAND_TTL_MS)};
}

function ownerRun(run,base,action,slot,completed) {
  R.runIdentity(run,{id:run.id,attempt:1,head:base,workflow:ROUTE,event:'workflow_dispatch',completed});
  check(Number.isSafeInteger(run.id) && run.id>0 && repository(run.repository) && repository(run.head_repository)
    && run.display_title===title(action,slot) && (run.name==='Manager3 interface request' || run.name===run.display_title)
    && run.actor?.id===OWNER && run.triggering_actor?.id===OWNER && run.created_at>=slot.updated_at
    && (completed ? R.stamp(run.updated_at) : run.status==='in_progress'),'manager3_route_origin');
}

async function inventory(api,input,completed) {
  const {base,action,slot} = input;
  const data = await api('GET',R.API_ROOT+'/actions/workflows/manager3-ui-route.yml/runs?head_sha='
    +base+'&event=workflow_dispatch&per_page=100');
  const runs=R.boundedList(data,'workflow_runs','manager3_route_inventory');
  // Never infer that a failed or still pending request left the server unchanged.
  check(runs.every(r=>R.stamp(r.created_at)),'manager3_route_inventory');
  const current=runs.filter(r=>r.created_at>=slot.updated_at || r.status!=='completed' ||
    (rotation(action) && (!R.stamp(r.updated_at) || r.updated_at>slot.updated_at)));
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
  const name='manager3-confirmed-'+run.id;
  const meta=await R.findArtifact(api,run,name);
  const proof=await R.artifactJson(api,meta,'manager3-result.json',run,name);
  check(R.keys(proof,['pin','receipt','slot','binding','https','resources','verified_at']) && proof.https==='verified'
    && proof.resources===(action==='activate'?4:8) && R.stamp(proof.verified_at)
    && run.created_at<=proof.verified_at && proof.verified_at<=run.updated_at
    && proof.verified_at<origin(run).expires_at,'manager3_web_unconfirmed');
  return {proof,ref:{run:run.id,prepare:prepare.id,publish:publish.id,artifact:meta.id,digest:meta.digest}};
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
  const operation = independent ? {operation:'manager3_interface_rotation',action,run_id}
    : {operation:'first_manager3_interface'};
  validatePin(pin,p);
  check(R.object(receipt) && typeof receipt.writer_sha256==='string' && /^[a-f0-9]{64}$/.test(receipt.writer_sha256) &&
    (independent || ['activate','rollback'].includes(action)),'manager3_unconfirmed');
  // The installed receiver checks a retained v3 manifest under the lock.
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
      check(previous!==version && isVersion(previous) && hashes(prior),'manager3_unconfirmed');
    }
  }
  const intent = {...operation,active,target,installed:base,source,merge:p.merge,
    publisher_sha256:R.digest(owner),review_sha256:pin.review_sha256,record_sha256:p.record_sha256,revoked:false};
  check(R.same(receipt,{phase:independent?'rotation_confirmed':'first_switch_confirmed',
    active,target,installed:base,source,pr,run_id,version,command_sha256:R.digest(p),review_sha256:pin.review_sha256,
    writer_sha256:receipt.writer_sha256,intent_sha256:R.digest(intent),
    manager3_admitted:false,perform_actions:false,served:forward?pin.assets:prior,
    ...(independent?{previous,retained:forward?prior:pin.assets}:{})}),'manager3_unconfirmed');
  return receipt;
}

function confirm({proof},run,decision,action) {
  const publisher={...decision.publisher,action,...origin(run)};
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
  check(String(runs.at(-1).id)===p.run_id && (!rotation(p.action) || origin(runs[0]).expires_at===p.expires_at),
    'manager3_request_changed');
  if (p.action==='rollback') confirm(await evidence(api,runs[0],'activate'),runs[0],decision,'activate');
}

module.exports={inventory,origin,ownerRun,evidence,verifyReceipt,confirm,checkRequest};
