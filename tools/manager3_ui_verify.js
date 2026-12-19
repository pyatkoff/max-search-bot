#!/usr/bin/env node
'use strict';

// node tools/manager3_ui_verify.js pins.json [--zip-dir DIRECTORY]
// Pins are the original {run,action,pr,slot,base,source,version,previous} and
// the current installed SHA ("installed"). Use numeric IDs and the original
// slot {comment_id,owner_id,updated_at}. GITHUB_TOKEN needs only read access.
// Optional <artifact_id>.zip files replace downloads, never live metadata.
// Run from a trusted checkout containing all three commits, with Git/PHP/Python.
const fs=require('node:fs');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const C=require('./release_slot_close');
const {readback}=require('./manager3_app_publish');
const check=R.requireValue;
const id=x=>Number.isSafeInteger(x) && x>0;
const digest=x=>typeof x==='string' && /^[a-f0-9]{64}$/.test(x);

function localZip(directory,meta) {
  check(id(meta.id),'manager3_zip_id');
  const fd=fs.openSync(path.join(directory,meta.id+'.zip'),fs.constants.O_RDONLY|fs.constants.O_NOFOLLOW|fs.constants.O_NONBLOCK);
  try {
    const stat=fs.fstatSync(fd);
    check(stat.isFile() && stat.size===meta.size_in_bytes && stat.size<=R.MAX_ARCHIVE,'manager3_zip_size');
    const data=Buffer.alloc(stat.size+1);
    check(fs.readSync(fd,data,0,data.length,0)===stat.size,'manager3_zip_size');
    return data.subarray(0,stat.size);
  } finally { fs.closeSync(fd); }
}

// Reuse the installed publisher's exact contract inventory and the original
// source projection. Ignore the user's working tree and prohibit lazy fetches.
function inspect({base,source,installed},server=false) {
  const script=`
import sys,json
from pathlib import Path
sys.path.insert(0,sys.argv[1])
from manager3_ui_journal import require_compatible
from manager3_build_source import observe_source
from manager3_ui_pair import _lineage
repo=Path(sys.argv[1]).parent
base,source,installed,server=sys.argv[2:]
require_compatible(repo,base,installed)
if server=='true':
    from manager3_server import project
    pin=project(repo,base,source)[0]
else:
    pin=observe_source(repo,base,source,source)
    _lineage(repo,base,source,pin['changed'])
print(json.dumps(pin))
`;
  try {
    return R.parseJson(execFileSync('python3',['-I','-B','-S','-c',script,__dirname,base,source,installed,String(server)],{
      env:{PATH:process.env.PATH,GIT_ALLOW_PROTOCOL:'',GIT_NO_LAZY_FETCH:'1',GIT_NO_REPLACE_OBJECTS:'1',
        GIT_OPTIONAL_LOCKS:'0',GIT_CONFIG_NOSYSTEM:'1',GIT_CONFIG_GLOBAL:'/dev/null'},
      timeout:90000,maxBuffer:R.MAX_RECORD,stdio:['ignore','pipe','pipe']}));
  } catch { throw new R.Refusal('manager3_local_source_or_core'); }
}

function installedClosure(location,sha,slot) {
  const {release:r}=R.validateRelease(location.record);
  check(r.kind==='installed' && r.phase==='pending_terminal' && r.release.event==='push' &&
    r.repository_sha===sha && r.application_sha===sha && r.closure.binding.owner_id===slot.owner_id &&
    r.closure.binding.comment_id===slot.comment_id,'manager3_installation');
  return r.closure;
}

async function terminal(api,get,parent,input,transition,original) {
  const {base,source,pr,slot,action,previous,version}=input;
  const title='m3-return:v1:'+parent.id+':1';
  const matches=(await H.readRuns(get,'/actions/workflows/modeled-conversion-value-export.yml/runs?head_sha='+
    base+'&event=workflow_run','manager3_closer_inventory'))
    .filter(r=>r.display_title===title);
  const [run]=matches;
  check(matches.length===1 && id(run.id) && A.repository(run.repository) && A.repository(run.head_repository) &&
    run.created_at>=parent.updated_at && R.stamp(run.updated_at) && run.updated_at>=run.created_at &&
    (run.name===title || run.name==='Configure AnyTour modeled value goal'),'manager3_closer_origin');
  if(parent.id===49696262569 && run.id===49696595073) {
    check(pr===2067 && action==='publish' && previous==='bundled' &&
      installedClosure(original,base,slot).expected_terminal==='PR2066: установлено, выпуск свободен',
    'manager3_recovery_installation');
    return require('./manager3_2067_receipt').receipt(api,parent,run,original.record_digest,transition);
  }
  R.runIdentity(run,{id:run.id,attempt:1,head:base,workflow:R.CLOSER,event:'workflow_run'});
  const data=await get('/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100');
  const jobs=R.boundedList(data,'jobs','manager3_closer_jobs');
  C.verifyConfigure(data,{run:run.id,sha:base,configure:'skipped'});
  const job=jobs.find(j=>j.name==='release-slot');
  check(job && new Set(jobs.map(j=>j.name)).size===jobs.length &&
    jobs.every(j=>id(j.id) && j.run_id===run.id && j.run_attempt===1 && j.head_sha===base &&
      j.status==='completed' && (j===job?j.conclusion==='success':
        ['configure','release-slot-recovery'].includes(j.name) && j.conclusion==='skipped')),'manager3_closer_job');
  const closure=installedClosure(original,base,slot);
  check(closure.binding.updated_at<slot.updated_at && closure.binding.pr!==pr,'manager3_previous_slot');
  const expected={schema:'manager3-rotation-v1',base,source,pr,slot,version,closer:run.id,job:job.id,
    installation:original.record_digest,action,previous,transition,expected_terminal:closure.expected_terminal};
  const hash=R.digest(expected), name='manager3-rotation-'+run.id+'-'+hash;
  const steps=['Prepare the exact release proof before terminal publication',R.TERMINAL_BINDING_STEP+hash,R.TERMINAL_STEP];
  const numbers=steps.map(s=>{
    check(C.stepResult(job,s)==='success','manager3_closer_step');
    return job.steps.find(row=>row.name===s).number;
  });
  check(numbers.every(id) && numbers[0]<numbers[1] && numbers[1]<numbers[2] &&
    job.steps.filter(s=>s.name.startsWith(R.TERMINAL_BINDING_STEP)).length===1,'manager3_closer_step');
  const meta=await R.findArtifact(api,run,name);
  const proof=await R.artifactJson(api,meta,R.PUBLICATION_FILE,run,name);
  check(R.same(proof,expected),'manager3_terminal_artifact');
  return {run:run.id,job:job.id,artifact:meta.id,digest:meta.digest};
}

async function verify({api,pins,web=fetch,zipDir,observe=inspect}) {
  check(R.keys(pins,['run','action','pr','slot','base','source','version','previous','installed']) &&
    id(pins.run) && A.rotation(pins.action) && R.sha(pins.installed) && R.object(pins.slot),'manager3_verify_inputs');
  const {run,installed,action,pr,slot,base,source,version,previous}=pins;
  const input=A.inputs({action,pr_number:String(pr),source_sha:source,core_sha:base,version,previous,
    slot_id:String(slot.comment_id),slot_updated_at:slot.updated_at},base,base);
  if (Object.hasOwn(slot,'grant_at')) {
    check(R.stamp(slot.grant_at) && slot.grant_at > slot.updated_at,'manager3_verify_slot');
    input.slot.grant_at = slot.grant_at;
  }
  check(R.same(pins,{run,installed,...input}),'manager3_verify_inputs');
  const read=(method,...args)=>{
    check(method==='GET','manager3_read_only');
    return api(method,...args);
  };
  read.artifact=meta=>zipDir===undefined?api.artifact(meta):localZip(zipDir,meta);
  const get=p=>read('GET',R.API_ROOT+p);
  const main=async()=>check((await get('/git/ref/heads/main')).object?.sha===installed,'main_changed');
  await main();
  const current=await R.readRecord(read);
  const closure=installedClosure(current,installed,slot);
  const resolution=await R.resolveCurrent(read,{sha:installed},current);
  check(resolution.ready && resolution.kind==='installed' && resolution.repository_sha===installed &&
    resolution.application_sha===installed,'manager3_core');
  const released=async()=>{
    const row=await get('/issues/comments/'+slot.comment_id);
    check(C.recordState(row,{...slot,released:closure.expected_terminal})==='released' &&
      (slot.grant_at && installed===base ? row.updated_at===slot.updated_at : row.updated_at>slot.updated_at)
      && row.updated_at>closure.binding.updated_at,'manager3_verify_slot');
    return row.updated_at;
  };
  const stamp=await released();
  const parent=await get('/actions/runs/'+run);
  const reconciled=run===49909874713 ? require('./manager3_reconciled_2087') : null;
  if (!reconciled) H.ownerRun(parent,base,action,slot,true);
  check(parent.id===run,'manager3_request_changed');
  let observed;
  const checkObservation=async()=>{
    observed=await reconciled.inventory(read,parent,installed,observed,true);
  };
  const checkInventory=async()=>{
    if (reconciled) return checkObservation();
    const [listed]=await H.inventory(read,input,true);
    check(listed.id===run && listed.created_at===parent.created_at && listed.updated_at===parent.updated_at,
      'manager3_request_changed');
  };
  await checkInventory();
  // Immutable asset URLs keep working after a different release. Across
  // APP installs inspect the entire interval, including intermediate heads
  // and failed or unrecognized requests. Require the original as an anchor.
  const checkInterval=async()=>{
    if(base===installed)return;
    if(reconciled)return checkObservation();
    let runs=R.boundedList(await get('/actions/workflows/manager3-ui-route.yml/runs?created='+
      encodeURIComponent('>='+(slot.grant_at||slot.updated_at))+'&per_page=100'),'workflow_runs','manager3_route_inventory');
    runs=await require('./manager3_operation_state').withoutCleanRefusals(read,runs,slot.comment_id);
    if(run===49696262569) runs=await require('./manager3_2067_receipt').interval(read,runs);
    check(runs.length===1 && runs[0].id===run && runs[0].created_at===parent.created_at &&
      runs[0].updated_at===parent.updated_at,'manager3_intervening_request');
    H.ownerRun(runs[0],base,action,slot,true);
  };
  await checkInterval();
  const result=reconciled ? await reconciled.evidence(read,parent) : await H.evidence(read,parent,action);
  const {proof,ref}=result;
  // A subsequent APP has its own terminal. Recover the historical installation
  // from the diagnostics history, and bind its digest to the original closer.
  let original=current;
  if (base!==installed) {
    check(closure.binding.updated_at>slot.updated_at,'manager3_verify_slot');
    const history=await get('/commits?sha='+current.commit+'&path='+R.RECORD_PATH+
      '&until='+encodeURIComponent(parent.created_at)+'&per_page=1');
    check(Array.isArray(history) && history.length===1 && R.sha(history[0]?.sha),'manager3_original_installation');
    original=await R.readRecord(read,history[0].sha);
    await R.requireAncestry(read,original.commit,current.commit);
  }
  let closer;
  if (reconciled) {
    check(installedClosure(original,base,slot).expected_terminal==='PR2086: установлено, выпуск свободен',
      'manager3_recovery_installation');
    closer=reconciled.confirm(result,parent,input,original);
    const returned=await require('./manager3_returned_2100').evidence(read,proof,current);
    check(await readback(returned.receipt,returned.pin,web)===8,'manager3_returned_web');
  } else if (slot.grant_at) {
    const [state]=await require('./manager3_operation_state').inspect(read,[parent],
      {baseSha:base},installedClosure(original,base,slot).binding,original);
    check(state.state==='confirmed' && R.same(state.ref,ref),'manager3_operation_changed');
    closer={run,artifact:ref.artifact,digest:ref.digest};
  } else closer=await terminal(read,get,parent,input,ref,original);
  // The original terminal or checked observation authenticated the exact publisher and
  // decision. Its transition pins the ZIP digest, even after PR metadata edits.
  const {receipt:r,pin}=proof;
  const server=proof.publisher?.server===true;
  check(R.same(proof.slot,slot) && digest(proof.binding) && R.sha(pin.merge) &&
    R.same(pin,{...observe(pins,server),merge:pin.merge}) && pin.version===version,'manager3_source_changed');
  const [active,target]=action==='retire'?[previous,'bundled']:
    action==='publish'?[previous,version]:[version,previous];
  const intent={operation:server?'manager3_server_rotation':'manager3_interface_rotation',action,run_id:String(run),active,target,installed:base,
    source,merge:pin.merge,publisher_sha256:R.digest({slot,pr,base,source,version,previous}),
    review_sha256:pin.review_sha256,record_sha256:original.record_digest,revoked:false};
  const prior=action==='retire'?pin.bundled:action==='publish'?r.retained:r.served;
  check(R.object(prior) && Object.keys(prior).length===(server?2:4) && Object.keys(pin.assets).every(k=>digest(prior[k])) &&
    (previous!=='bundled' || R.same(prior,pin.bundled)) && digest(r.writer_sha256) && digest(r.command_sha256) &&
    R.same(r,{phase:'rotation_confirmed',active,target,installed:base,source,pr,run_id:String(run),version,
      command_sha256:r.command_sha256,review_sha256:pin.review_sha256,writer_sha256:r.writer_sha256,
      intent_sha256:R.digest(intent),manager3_admitted:false,perform_actions:false,previous,
      ...H.receiptProfile(pin,r,previous,action==='retire',prior),
      served:action==='publish'?pin.assets:prior,retained:action==='publish'?prior:pin.assets}),'manager3_unconfirmed');
  const request=reconciled ? reconciled.conditionalResponses(web) : web;
  const resources=server?2:8;
  check(await readback(r,pin,request)===resources,'manager3_terminal_web');
  await R.requireOps(read,installed);
  await checkInterval();
  const latest=await R.readRecord(read);
  check(latest.blob===current.blob && latest.record_digest===current.record_digest &&
    await released()===stamp,'manager3_verify_changed');
  await main();
  // A v2 rotation does not update the APP terminal. Recheck its native
  // inventory after the web reads even when there was no intervening APP.
  if (slot.grant_at && base===installed) await checkInventory();
  return {operation:ref,closer,action,pr,base,source,version,previous,active_before:active,target_at_switch:target,installed,
    deploy:current.record.run_id,...(server?{server:true}:{}),...(slot.grant_at?{app_slot_untouched:true}:{slot_restored:true}),terminal_updated_at:stamp,compatible:true,https_resources:resources,
    current_pointer:'unverified',deploy_guard_log:'unverified',perform_actions:false};
}

module.exports={verify,inspect};
if(require.main===module) (async()=>{
  const [file,flag,zipDir,...extra]=process.argv.slice(2);
  check(file && !extra.length && (flag===undefined || (flag==='--zip-dir' && zipDir)),'invalid_arguments');
  const api=R.makeReadApi(process.env.GITHUB_TOKEN);
  api.transientReads=false;
  process.stdout.write(R.wire(await verify({api,pins:R.readJson(file),zipDir})));
})().catch(error=>{
  console.error('manager3_verification=unconfirmed',error instanceof R.Refusal?error.code:'unknown');
  process.exitCode=1;
});
