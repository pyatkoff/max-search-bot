'use strict';
// This tool never grants an operation or changes an APP record. A failed
// writer can only be resolved by a separate locked observation.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const check=R.requireValue;
const input={
  "action": "restore",
  "base": "d22a1902fcf3f9e7b86b7f43afa9a3b82307e878",
  "pr": 2110,
  "previous": "bundled",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-17T15:24:25Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-17T13:54:37Z"
  },
  "source": "4a777ddeeda6189f8b630838a70cc80b2995a7d1",
  "version": "899d6c6333553be136f6a9e646b985181abd289a40fe3708994176ad7168e634-badadcbddae325d0bab857bc496dc174e8ca6a619d696f95c0e80686d55e6e46"
};
const published={
  "action": "publish",
  "base": "d22a1902fcf3f9e7b86b7f43afa9a3b82307e878",
  "body_sha256": "f77fa3e65e7f684b0ca7422954afe91ec301827a11837cfeec8f934a4844967e",
  "branch": "ui/m3-independent-after-2108",
  "ci": [
    {
      "attempt": 1,
      "job": 154365201913,
      "name": "regression",
      "run": 50069246241
    },
    {
      "attempt": 1,
      "job": 154360073479,
      "name": "guard",
      "run": 50069246219
    },
    {
      "attempt": 1,
      "job": 154377207314,
      "name": "screenshots",
      "run": 50069246175
    }
  ],
  "expires_at": "2026-12-17T14:52:46Z",
  "merge": "dd892033f4d0e5b840cbe7de96b933e0b04090d7",
  "pr": 2110,
  "previous": "bundled",
  "record_sha256": "0c613097182e102ac70588478e431a831818832894c26cdb04c31c61662efc08",
  "run_id": "50074856522",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-17T14:22:46Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-17T13:54:37Z"
  },
  "source": "4a777ddeeda6189f8b630838a70cc80b2995a7d1",
  "version": "899d6c6333553be136f6a9e646b985181abd289a40fe3708994176ad7168e634-badadcbddae325d0bab857bc496dc174e8ca6a619d696f95c0e80686d55e6e46"
};
const id=50087932846, prior=50074856522;
const record=published.record_sha256;
function projectJobs(jobs) {
  const native=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  return native;
}
function shape(run,jobs,artifacts) {
  R.runIdentity(run,{id,attempt:1,head:input.base,workflow:A.ROUTE,event:'workflow_dispatch',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.workflow_id===454798596&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER&&
    run.display_title==='m3-ui:v2:restore:6930365076:2026-12-17T15:24:25Z'&&
    run.created_at==='2026-12-17T15:24:50Z'&&run.updated_at==='2026-12-17T15:27:40Z'&&
    artifacts.length===0,'changed_execution');
  check(R.digest(projectJobs(jobs))==='9fe76cc3ae7953e2c139680b163020ce2f8366defd2f6c22fbd41550bebb422d','changed_jobs');
}
function reading(value) {
  check(R.digest(value)==='8f3d6dffc303f03b7a2e0e0d3099dd6f51c764f518e2869933fed56b567511e8'&&
    value.active===input.version&&value.sequence===16&&value.previous===input.previous&&
    value.confirmed_run===String(prior)&&value.failed_run_in_journal===false&&
    value.pending===false&&value.perform_actions===false&&value.php_assets===8,'unconfirmed_journal');
}
const refused=50104764190;
function deniedRead(run,jobs,files) {
  R.runIdentity(run,{id:refused,attempt:1,head:'2e60e11988bae016b6a78b51fa1d8726b8835996',workflow:A.ROUTE,
    event:'push',branch:'ops/trace-pr2110-20261217',conclusion:'failure'});
  check(A.repository(run.repository)&&A.repository(run.head_repository)&&run.workflow_id===454798596&&
    run.actor?.id===A.OWNER&&run.triggering_actor?.id===A.OWNER&&run.display_title==='m3-ui:v2:::'&&
    run.created_at==='2026-12-17T16:44:32Z'&&run.updated_at==='2026-12-17T16:45:31Z'&&files.length===0&&
    R.digest(projectJobs(jobs))==='b66e81bbe850680e3781aa327008673e2fbcb53c8327571c578e6f9c46211e26','changed_inspection_refusal');
}
async function checkDenied(get,list) {
  const request='/actions/runs/'+refused;
  deniedRead(await get(request),await list(request+'/attempts/1/jobs?per_page=100','jobs'),
    await list(request+'/artifacts?per_page=100','artifacts'));
}
const O=require('./manager3_operation_state');
const observation={
  "artifact": 17145072409,
  "created": "2026-12-17T17:37:19Z",
  "digest": "sha256:3189149279032a153b415066a60be2b0b68414263864023a83168b14f3f2cba7",
  "ended": "2026-12-17T17:37:58Z",
  "jobs": "1d9ce46a05089bd693c1429647c245cd43473ad5343cea348ad396d0901ad3b5",
  "run": 50115980528
};
const tip='69c41332e46556d6ace1baac950f132e8b30d1a6';
const branch='ops/read-pr2110-20261217';
const head='7bf8611ef87cfb0987f7aacdcb7de43983fcc899';
function observe(run,jobs,files) {
  R.runIdentity(run,{id:observation.run,attempt:1,head,workflow:A.ROUTE,event:'push',branch});
  check(run.id===observation.run&&run.workflow_id===454798596&&run.actor?.id===A.OWNER&&
    run.triggering_actor?.id===A.OWNER&&A.repository(run.repository)&&A.repository(run.head_repository)&&
    run.created_at===observation.created&&run.updated_at===observation.ended&&
    R.digest(projectJobs(jobs))===observation.jobs&&files.length===1&&files[0].id===observation.artifact&&
    files[0].digest===observation.digest&&files[0].expired===false,'changed_observation');
}
async function inventory(api,own) {
  const page=await api('GET',R.API_ROOT+'/actions/workflows/manager3-ui-route.yml/runs?created='+
    encodeURIComponent('>=2026-12-17T14:22:46Z')+'&per_page=100');
  const all=R.boundedList(page,'workflow_runs','incomplete_inventory');
  const past=all.filter(r=>r.id!==own);
  check(all.length===(own?5:4)&&R.same(past.map(r=>r.id).sort(),[prior,id,refused,observation.run].sort())&&
    past.every(r=>r.status==='completed'&&r.run_attempt===1&&
      r.conclusion===([prior,observation.run].includes(r.id)?'success':'failure')),'changed_inventory');
  return own?all.find(r=>r.id===own):null;
}
const returned={
  "artifact": 17150563142,
  "created": "2026-12-17T18:43:52Z",
  "digest": "sha256:f13be47580b0753db402a0f327459aa104276d98407ad516da658e5b698d72f4",
  "ended": "2026-12-17T18:47:13Z",
  "jobs": "482829b8f643730c412f0f41ebe84e1ceccd5f896bc81af43d31e405ee246654",
  "run": 50129521645
};
const grant={
  "action": "restore",
  "base": "d22a1902fcf3f9e7b86b7f43afa9a3b82307e878",
  "pr": 2110,
  "previous": "bundled",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-17T18:43:30Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-17T13:54:37Z"
  },
  "source": "4a777ddeeda6189f8b630838a70cc80b2995a7d1",
  "version": "899d6c6333553be136f6a9e646b985181abd289a40fe3708994176ad7168e634-badadcbddae325d0bab857bc496dc174e8ca6a619d696f95c0e80686d55e6e46"
};
const recovery='prep/m3-return-2110-20261217';
const caller='9a30b48da3c715a4a0e496d403ea7df8b8fc9d93';
const target='823f3eae6e8f6da4bd26ff3015a6d19819d5ce8a';

function targetRequest(context,binding) {
  check(!context.manager3&&context.repository===R.REPOSITORY&&context.baseSha===input.base&&
    context.prNumber===2111&&context.headSha===target&&binding.comment_id===input.slot.comment_id&&
    binding.owner_id===A.OWNER&&(!context.publisher||(context.publisher.comment_id===binding.comment_id&&
      context.publisher.owner_id===A.OWNER&&R.stamp(context.publisher.updated_at)&&
      context.publisher.updated_at>returned.ended)),'manager3_2111_target');
}
function bound(context,binding,location) {
  targetRequest(context,binding);
  check(location.record.sha===input.base&&location.record_digest===record&&
    R.digest(location.record)===record,'manager3_2111_record');
}
function restored(run,jobs,files) {
  R.runIdentity(run,{id:returned.run,attempt:1,head:caller,workflow:A.ROUTE,event:'workflow_dispatch',branch:recovery});
  check(run.id===returned.run&&run.workflow_id===454798596&&run.actor?.id===A.OWNER&&
    run.triggering_actor?.id===A.OWNER&&A.repository(run.repository)&&A.repository(run.head_repository)&&
    run.created_at===returned.created&&run.updated_at===returned.ended&&
    run.display_title==='m3-ui:v2:restore:6930365076:'+grant.slot.grant_at&&grant.slot.grant_at>observation.ended&&
    R.digest(projectJobs(jobs))===returned.jobs&&jobs.length===2&&jobs.every(j=>j.conclusion==='success')&&
    files.length===1&&files[0].id===returned.artifact&&files[0].digest===returned.digest&&
    files[0].expired===false,'manager3_return_changed');
  const end=jobs.find(j=>j.name==='manager3-interface').steps.filter(s=>s.name.startsWith(O.terminal));
  check(end.length===1&&end[0].conclusion==='success'&&
    end[0].name===O.terminal+' — '+returned.artifact+' — '+returned.digest.slice(7),'manager3_missing_terminal');
}
async function prove(api,context,binding,location,runs,web=fetch) {
  bound(context,binding,location);
  check(runs.length===2&&R.same(runs.map(r=>r.id).sort(),[prior,id]),'manager3_2111_inventory');
  const get=path=>api('GET',R.API_ROOT+path);
  const own=returned.run;
  const first=await inventory(api,own);
  const list=async(path,key)=>R.boundedList(await get(path),key,'incomplete_list');
  await checkDenied(get,list);
  const prefix='/actions/runs/'+id;
  const run=await get(prefix);
  const artifacts=await list(prefix+'/artifacts?per_page=100','artifacts');
  const jobs=await list(prefix+'/attempts/1/jobs?per_page=100','jobs');
  shape(run,jobs,artifacts);
  shape(runs.find(r=>r.id===id),jobs,artifacts);
  await R.requireOps(api,input.base);
  const path='/actions/runs/'+observation.run;
  const reader=await get(path),files=await list(path+'/artifacts?per_page=100','artifacts');
  observe(reader,await list(path+'/attempts/1/jobs?per_page=100','jobs'),files);
  const result=await R.artifactJson(api,files[0],'manager3-read.json',reader,
    'manager3-observation-'+id+'-'+reader.id,{branch});
  reading(result);
  const parent=await get('/actions/runs/'+prior);
  H.ownerRun(parent,input.base,'publish',published.slot,true);
  H.ownerRun(runs.find(r=>r.id===prior),input.base,'publish',published.slot,true);
  const original=await H.evidence(api,parent,'publish');
  check(original.ref.artifact===17126526810&&
    original.ref.digest==='sha256:6bd2ddd69c4470c88b94bc92d97c06205aba89768d13456bea39dc0ab9d25acd'&&
    R.digest(original.proof)==='e55d17781f5ffbb5393689d8b303c325c52d6a3bf5db6337d30e6f0bd48b4b13'&&
    R.same(original.proof.publisher,published),'changed_receipt');
  H.confirm(original,parent,{record:location.record,publisher:published},'publish');
  const {pin,receipt}=original.proof;
  check(result.intents.at(-1)===receipt.intent_sha256&&result.writer_sha256===receipt.writer_sha256&&
    R.same(result.served,receipt.served)&&R.same(result.retained,receipt.retained),'changed_journal');
  const root='/actions/runs/'+own;
  const back=await get(root),items=await list(root+'/artifacts?per_page=100','artifacts');
  const native=await list(root+'/attempts/1/jobs?per_page=100','jobs');
  restored(back,native,items);
  restored(first,native,items);
  const proof=await R.artifactJson(api,items[0],'manager3-result.json',back,'manager3-confirmed-'+own,{branch:recovery});
  const p=proof.publisher;
  check(R.same(p,{...grant,...H.origin(back,grant.slot),ci:published.ci,record_sha256:record,merge:published.merge,
    branch:published.branch,body_sha256:'f7db394c692405a1730611b882814bb808e9fddcf28ba75e98cd2f6ac69618fa'})&&R.same(pin,proof.pin)&&proof.https==='verified'&&
    proof.resources===8&&proof.verified_at>=back.created_at&&proof.verified_at<=back.updated_at&&
    proof.receipt.target==='bundled'&&proof.receipt.active===input.version&&
    proof.receipt.writer_sha256===result.writer_sha256,'changed_return');
  H.confirm({proof},back,{record:location.record,publisher:p},'restore');
  for(const [identity,member,value] of [[original.ref,'manager3-result.json',original.proof],
    [observation,'manager3-read.json',result],[returned,'manager3-result.json',proof]]){
    const bytes=await O.readCopy(api,identity,tip);
    check(R.same(R.archiveJson(bytes,member),value),'changed_copy');
  }
  check(await require('./manager3_app_publish').readback(proof.receipt,pin,web)===8,'original_resources');
  restored(await inventory(api,own),native,items);
  return [{run:prior,state:'confirmed'},{run:id,state:'observed_no_write',restore:own}];
}
module.exports={prove,targetRequest,restored};
