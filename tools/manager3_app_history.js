'use strict';

// Original APP-run receipts only. Both halves must describe the same acquisition,
// reviewed source, installed APP, prepared bytes and CI, including job attempts.
const R = require('./deployment_release');
const {stepResult} = require('./release_slot_close');
const {OWNER,ROUTE,repository,COMMAND_TTL_MS} = require('./manager3_app_admission');
const check = R.requireValue;
const hashes = v => R.keys(v,['manager3.css','reader.css','manager3.js','reader.js'])
  && Object.values(v).every(d=>typeof d==='string' && /^[0-9a-f]{64}$/.test(d));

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
  const current=runs.filter(r=>r.created_at>=slot.updated_at || r.status!=='completed');
  const actions=action==='activate'?['activate']:['activate','rollback'];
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
  const [active,target] = p.action === 'activate' ? ['bundled',p.version] : [p.version,'bundled'];
  const intent = {operation:'first_manager3_interface',active,target,installed:p.base,source:p.source,
    merge:p.merge,publisher_sha256:R.digest({slot:p.slot,pr:p.pr,base:p.base,source:p.source,version:p.version}),review_sha256:pin.review_sha256,
    record_sha256:p.record_sha256,revoked:false};
  check(R.object(receipt) && /^[a-f0-9]{64}$/.test(receipt.writer_sha256) &&
    R.same(receipt,{phase:'first_switch_confirmed',active,target,installed:p.base,source:p.source,
      pr:p.pr,run_id:p.run_id,version:p.version,command_sha256:R.digest(p),review_sha256:pin.review_sha256,
      writer_sha256:receipt.writer_sha256,intent_sha256:R.digest(intent),
      manager3_admitted:false,perform_actions:false,served:target === 'bundled' ? pin.bundled : pin.assets}),
    'manager3_unconfirmed');
  return receipt;
}

function confirm({proof},run,decision,action) {
  const publisher={...decision.publisher,action,...origin(run)};
  const bound={record:decision.record,publisher};
  validatePin(proof.pin,publisher);
  check(R.same(proof.slot,publisher.slot) && proof.binding===R.digest({decision:bound,pin:proof.pin}),
    'manager3_preparation_changed');
  verifyReceipt(proof.receipt,bound,proof.pin);
}

async function checkRequest(api,decision) {
  const p=decision.publisher;
  const runs=await inventory(api,p,false);
  check(String(runs.at(-1).id)===p.run_id,'manager3_request_changed');
  if (p.action==='rollback') confirm(await evidence(api,runs[0],'activate'),runs[0],decision,'activate');
}

module.exports={inventory,origin,ownerRun,evidence,verifyReceipt,confirm,checkRequest};
