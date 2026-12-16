'use strict';
// Exact #2067 continuation. No dispatch or UI change. Only the serialized
// recovery job may sign off after independent confirmation of the original switch.
const {setTimeout:wait}=require('node:timers/promises');
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const C=require('./release_slot_close');
const E=require('./manager3_2067_evidence');
const check=R.requireValue;
const branch='ops/recover-pr2067-terminal-20261216';
const base='1ac8d1e730470dd1454a61ae138677706f82e75d';
const record='ec9c6b4bad1d22cc2bc5a629c9720896cfd741109c190fee373e2f4426842b80';
const expected='PR2066: установлено, выпуск свободен';
const readStep='Read the original locked journal and both retained interfaces';
const verifyStep='Check the exact journal after the successful publication';
const uploadStep='Preserve the read-only observation of the original publish';
const preStep='Prepare continuation of the original pre-write read refusal';
const archive='manager3-read.json';
const slot={comment_id:6930365076,owner_id:226193297,updated_at:'2026-12-16T01:49:52Z',
  active:'PR2067: выпуск занят',released:expected};
const path=p=>R.API_ROOT+p;
const get=(api,p)=>api('GET',path(p));
const observationDigest='b170f24ecfeb9f000d5401770dbaeed7c3d3d96c25ffea45d6bee717c14ab604';
const planDigest='c76a07c0b32b740b63eb82d2a4a6555a4dd7f09401eb86dba40b30826a2a58ff';
function validateReading(value) {
  check(R.digest(value)===observationDigest && value.phase==='observed' &&
    value.installed===base && value.sequence===10 && value.previous==='bundled' &&
    value.pending===false && value.php_assets===8 && value.perform_actions===false,'unconfirmed_journal');
  return value;
}
async function evidence(api,env) {
  const result=await E.prepare({api,env});
  check(R.digest(result)===planDigest && result.installation===record &&
    result.expected_sha256===observationDigest && result.failure.terminal==='skipped' &&
    result.https_resources===8 && result.perform_actions===false,'changed_plan');
  return result;
}
async function stillHeld(api,source) {
  const ref=await get(api,'/git/ref/heads/'+branch);
  check(ref.object?.sha===source&&(await get(api,'/git/ref/heads/main')).object?.sha===base,'source_changed');
  const current=await R.readRecord(api);
  check(current.record_digest===record&&current.record.repository_release.closure.expected_terminal===expected,
    'installation_changed');
  check(C.recordState(await get(api,'/issues/comments/'+slot.comment_id),slot)==='active','slot_changed');
}
async function authorize(args) {
  const origin=await require('./manager3_2067_origin').origin({...args,workflow:A.ROUTE,job:'inspect-2067'});
  await evidence(args.api,args.env);
  await stillHeld(args.api,origin.source);
}
function observerRun(r,source) {
  check(Number.isSafeInteger(r.id)&&r.id>0&&r.head_branch===branch&&r.head_sha===source&&
    r.event==='push'&&r.path===A.ROUTE&&r.workflow_id===454798596&&r.run_attempt===1&&
    r.actor?.id===A.OWNER&&r.triggering_actor?.id===A.OWNER&&A.repository(r.repository)&&
    A.repository(r.head_repository),'inspection_origin');
}
async function observation(api,source,prepare,sleep=wait) {
  const end=performance.now()+(prepare?205000:0);
  let seen;
  for(;;) {
    const rows=R.boundedList(await get(api,'/actions/workflows/manager3-ui-route.yml/runs?event=push&branch='+
      encodeURIComponent(branch)+'&per_page=100'),'workflow_runs','inspection_inventory');
    check(rows.length<=1,'duplicate_inspection');
    if(rows.length){
      const run=rows[0];
      observerRun(run,source);
      check(!seen||seen===run.id,'changed_inspection');
      seen=run.id;
      if(run.status==='completed'){
        R.runIdentity(run,{id:seen,attempt:1,head:source,branch,workflow:A.ROUTE,event:'push'});
        const prefix='/actions/runs/'+seen;
        const jobs=R.boundedList(await get(api,prefix+'/attempts/1/jobs?per_page=100'),'jobs','inspection_jobs');
        const own=jobs.find(j=>j.name==='inspect-2067');
        check(jobs.length===3&&own&&Number.isSafeInteger(own.id)&&own.id>0&&
          new Set(jobs.map(j=>j.name)).size===3&&jobs.every(j=>j.run_id===seen&&j.run_attempt===1&&
          j.head_sha===source&&j.status==='completed'&&(j===own?j.conclusion==='success':
          ['prepare','manager3-interface'].includes(j.name)&&j.conclusion==='skipped'&&j.steps.length===0)),
          'inspection_shape');
        const names=['Authenticate the published interface and the exact reviewed inspection',readStep,verifyStep,uploadStep];
        let number=0;
        for(const name of names){
          check(C.stepResult(own,name)==='success'&&own.steps.find(s=>s.name===name).number>number,'inspection_steps');
          number=own.steps.find(s=>s.name===name).number;
        }
        const name='manager3-observation-49696262569-'+seen;
        const meta=await R.findArtifact(api,run,name);
        const reading=validateReading(await R.artifactJson(api,meta,archive,run,name,{branch}));
        return {run:seen,job:own.id,artifact:meta.id,digest:meta.digest,reading};
      }
      check(['queued','in_progress','waiting','pending','requested'].includes(run.status)&&run.conclusion===null,
        'inspection_status');
    }else check(!seen,'lost_inspection');
    check(prepare&&performance.now()+5000<end,'inspection_unconfirmed');
    await sleep(5000);
  }
}
async function uploaded(api,origin,digest,sleep=wait) {
  const getJobs=()=>get(api,'/actions/runs/'+origin.run+'/attempts/1/jobs?per_page=100');
  for(const delay of [0,2000,4000,8000]){
    if(delay)await sleep(delay);
    const jobs=R.boundedList(await getJobs(),'jobs','continuation_jobs');
    const j=jobs.find(j=>j.id===origin.job);
    check(j&&j.name==='release-slot-recovery'&&j.run_id===origin.run&&j.run_attempt===1&&j.head_sha===origin.source&&
      j.status==='in_progress'&&j.conclusion===null,'continuation_job');
    const binding=j.steps.filter(s=>s.name.startsWith(R.TERMINAL_BINDING_STEP));
    const pre=j.steps.find(s=>s.name===preStep);
    const terminal=j.steps.find(s=>s.name===R.TERMINAL_STEP);
    check(pre&&binding.length===1&&terminal&&pre.number<binding[0].number&&binding[0].number<terminal.number&&
      [R.TERMINAL_BINDING_STEP+digest,R.TERMINAL_BINDING_STEP+'${{ steps.prepared.outputs.record_digest }}'].includes(binding[0].name)&&
      [pre,binding[0]].every(s=>s.conclusion==='success'||s.conclusion===null)&&terminal.conclusion===null,
      'continuation_steps');
    if(pre.status==='completed'&&pre.conclusion==='success'&&binding[0].status==='completed'&&
      binding[0].conclusion==='success'&&terminal.status==='in_progress')return;
  }
  check(false,'continuation_lag');
}
async function close({api,env,event,prepare=false,proofFile=null}) {
  const context=()=>require('./manager3_2067_origin').origin({api,env,event,workflow:R.CLOSER,job:'release-slot-recovery'});
  const origin=await context();
  const observationProof=await observation(api,origin.source,prepare);
  const plan=await evidence(api,env);
  const object={schema:'anytour.manager3-rotation-recovery-2067.v1',origin,observation:observationProof,
    plan,installation:record,expected_terminal:expected,publish_confirmed:true};
  const digest=R.digest(object),name='manager3-rotation-recovery-'+origin.run+'-'+digest;
  if(prepare) {
    await stillHeld(api,origin.source);
    R.saveJson(proofFile,object);
    return {record_digest:digest,publication_artifact:name};
  }
  check(env.PREPARED_RECORD_DIGEST===digest,'continuation_changed');
  await uploaded(api,origin,digest);
  const run=await get(api,'/actions/runs/'+origin.run);
  const artifact=await R.findArtifact(api,run,name);
  const stored=await R.artifactJson(api,artifact,R.PUBLICATION_FILE,run,name,{branch});
  check(R.same(stored,object),'continuation_proof');
  check(R.same(observationProof,await observation(api,origin.source,false)),'observation_changed');
  check(R.same(plan,await evidence(api,env)),'original_changed');
  check(R.same(origin,await context()),'continuation_origin_changed');
  await stillHeld(api,origin.source);
  return C.writeTerminal(api,slot,{strict:true});
}
module.exports={authorize,close,validateReading,observerRun,observation,uploaded,evidence,stillHeld};
if(require.main===module)(async()=>{
  const env=process.env;
  check(process.argv.length===3,'arguments');
  if(process.argv[2]==='verify') {
    validateReading(R.readJson(env.RUNNER_TEMP+'/'+archive));
    return;
  }
  check(process.argv[2]==='authorize','arguments');
  await authorize({api:R.makeReadApi(env.GITHUB_TOKEN),env,event:R.readJson(env.GITHUB_EVENT_PATH)});
})().catch(err=>{console.error('Manager3 observation refused',err instanceof R.Refusal?err.code:'unconfirmed');process.exitCode=1;});
