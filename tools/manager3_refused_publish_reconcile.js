'use strict';
// A single pre-write refusal. Never call the interface command, create an APP
// receipt, edit a PR, or report a publication. The existing terminal job alone
// may return the same slot to the exact already installed APP.
const {setTimeout:wait}=require('node:timers/promises');
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const C=require('./release_slot_close');
const E=require('./manager3_refused_publish_evidence');
const check=R.requireValue;
const branch='ops/recover-pr2059-terminal-20261215';
const base='262a32293263964372d1e559d8c7cc9a3da0717f';
const record='8bea4dc92bdbf1e3109af7aad9e166b4f780a3f4f037358a4dc0ce46e735d546';
const expected='PR2058: установлено, выпуск свободен';
const readStep='Read the original locked journal and both retained interfaces';
const verifyStep='Check that the refused publish never entered the journal';
const uploadStep='Preserve the read-only observation of the original publish';
const preStep='Prepare continuation of the original pre-write read refusal';
const archive='manager3-read.json';
const slot={comment_id:6930365076,owner_id:226193297,updated_at:'2026-12-15T14:58:09Z',
  active:'PR2059: выпуск занят',released:expected};
const prior=[
  [49538973805,152522749535,16879311475,'1bd00897fe285ae5d362005749ee9aa7d38690f64aa8191f5883943afcfd40d1'],
  [49540254364,152527277888,16880316830,'3105293cafd8fa143183907e351d134300b972ac87eafaa2d03a41697f1c54ad']
];
const path=p=>R.API_ROOT+p;
const get=(api,p)=>api('GET',path(p));
function validateReading(value) {
  check(R.digest(value)==='cd2d4e874bb9fb93e92583c845e0d33328098ea39ff38267078d70725dd4f5c9' &&
    value.phase==='confirmed_before_failed_publish'&&value.failed_run_in_journal===false&&
    value.pending===false&&value.php_assets===8&&value.perform_actions===false,'unconfirmed_journal');
  return value;
}
function selected(bytes) {
  const lines=bytes.toString('utf8').split(/\r?\n/).filter(s=>/Z Manager3 |PREPARED_BINDING:|##\[error\]/.test(s));
  E.refusal(lines);
  return lines;
}
async function evidence(api,env,fetchImpl=fetch,web=fetch) {
  const lines=selected(await api.jobLog(152632355302));
  const result=await E.evidence({api,env,fetchImpl,web,selected:lines});
  // Confirm both original release proofs from their own runs. No change to
  // the diagnostics branch, and no reconstruction of a successful publish.
  for(const [i,[id,job,artifact,digest]] of prior.entries()){
    const run=await get(api,'/actions/runs/'+id);
    R.runIdentity(run,{id,attempt:1,head:'99302834933c9154587458ab3c2a6c2fb0d43657',workflow:R.CLOSER,event:'workflow_run'});
    const transition=result.publication_archives[i];
    check(run.display_title==='m3-return:v1:'+transition.run+':1','publication_origin');
    const meta=await get(api,'/actions/artifacts/'+artifact);
    check(meta.id===artifact&&meta.digest==='sha256:'+digest,'publication_archive');
    const proof=await R.artifactJson(api,meta,R.PUBLICATION_FILE,run,meta.name);
    check(proof.closer===id&&proof.job===job&&proof.installation==='1e211ed6af85b423e09edfb6ff9ff67126ddb736751fbe882b1c5e284aa40189'&&proof.action==='publish'&&
      proof.expected_terminal==='PR2051: установлено, выпуск свободен'&&R.same(proof.transition,transition)&&
      meta.name==='manager3-rotation-'+id+'-'+R.digest(proof),'original_terminal');
  }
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
  const origin=await require('./manager3_refused_publish_origin').origin({...args,workflow:A.ROUTE,job:'inspect-2059'});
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
        const own=jobs.find(j=>j.name==='inspect-2059');
        check(jobs.length===3&&own&&Number.isSafeInteger(own.id)&&own.id>0&&
          new Set(jobs.map(j=>j.name)).size===3&&jobs.every(j=>j.run_id===seen&&j.run_attempt===1&&
          j.head_sha===source&&j.status==='completed'&&(j===own?j.conclusion==='success':
          ['prepare','manager3-interface'].includes(j.name)&&j.conclusion==='skipped'&&j.steps.length===0)),
          'inspection_shape');
        const names=['Authenticate the original refusal and the exact reviewed inspection',readStep,verifyStep,uploadStep];
        let number=0;
        for(const name of names){
          check(C.stepResult(own,name)==='success'&&own.steps.find(s=>s.name===name).number>number,'inspection_steps');
          number=own.steps.find(s=>s.name===name).number;
        }
        const name='manager3-observation-49569657479-'+seen;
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
  const context=()=>require('./manager3_refused_publish_origin').origin({api,env,event,workflow:R.CLOSER,job:'release-slot-recovery'});
  const origin=await context();
  const observationProof=await observation(api,origin.source,prepare);
  const object={schema:'anytour.manager3-prewrite-refusal.v1',origin,observation:observationProof,
    refusal:await evidence(api,env),installation:record,expected_terminal:expected,publish_confirmed:false};
  const digest=R.digest(object),name='manager3-refusal-'+origin.run+'-'+digest;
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
  check(R.same(origin,await context()),'continuation_origin_changed');
  check(R.same(object.refusal,await evidence(api,env)),'original_changed');
  await stillHeld(api,origin.source);
  return C.writeTerminal(api,slot,{strict:true});
}
module.exports={authorize,close,selected,validateReading,observerRun,observation,uploaded,evidence,stillHeld};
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
