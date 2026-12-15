'use strict';

// This is the existing #1122 metadata job. Its only write restores the exact
// installed APP terminal. An open interface PR is never marked as installed.
const R = require('./deployment_release');
const C = require('./release_slot_close');
const A = require('./manager3_app_admission');
const H = require('./manager3_app_history');
const {readback} = require('./manager3_app_publish');
const {setTimeout:wait} = require('node:timers/promises');
const check = R.requireValue;
const member='deployment-release-publication.json';

const prepareStep='Prepare the exact release proof before terminal publication';

const checkoutStep='Checkout exact installed release tools without persisted credentials';
const active=s=>s.status==='in_progress' && s.conclusion===null;
const pending=s=>['pending','queued'].includes(s.status) && s.conclusion===null;

// A delayed Jobs snapshot can still show checkout. Wait only when the
// exact preparation step is present and the preceding checkout is known.
function preparationState({steps}) {
  const preparations=steps.filter(s=>s.name===prepareStep);
  const checkouts=steps.filter(s=>s.name===checkoutStep);
  const [prepare]=preparations, [checkout]=checkouts;
  const index=steps.indexOf(checkout);
  check(preparations.length===1 && checkouts.length===1 && steps[index+1]===prepare &&
    steps.slice(0,index).every(s=>s.name!==R.TERMINAL_STEP && !s.name.startsWith(R.TERMINAL_BINDING_STEP) &&
      s.status==='completed' && ['success','skipped'].includes(s.conclusion)) &&
    steps.slice(index+2).every(pending),'manager3_closer_step');
  const done=checkout.status==='completed' && checkout.conclusion==='success';
  if(done && active(prepare)) return 'ready';
  check(pending(prepare) && (done || active(checkout)),'manager3_closer_step');
  return done?'pending':'checkout';
}

// Only a named transition from this exact upload to the waiting terminal can
// lag. Never treat a missing step or a contradictory snapshot as pending.
function terminalState(job,digest) {
  const bindings=job.steps.filter(s=>s.name.startsWith(R.TERMINAL_BINDING_STEP));
  const terminals=job.steps.filter(s=>s.name===R.TERMINAL_STEP);
  const [upload]=bindings, [terminal]=terminals;
  check(/^[0-9a-f]{64}$/.test(digest) && bindings.length===1 &&
    upload.name===R.TERMINAL_BINDING_STEP+digest,'manager3_closer_upload');
  const position=job.steps.indexOf(upload);
  check(terminals.length===1 && C.stepResult(job,prepareStep)==='success' &&
    job.steps[position-1]?.name===prepareStep && job.steps[position+1]===terminal,'manager3_closer_step');
  check(job.steps.every(s=>s===upload || s===terminal || pending(s) ||
    (s.status==='completed' && ['success','skipped'].includes(s.conclusion))),'manager3_closer_step');
  if (active(upload)) {
    check(pending(terminal),'manager3_closer_step');
    return 'uploading';
  }
  check(C.stepResult(job,upload.name)==='success','manager3_closer_upload');
  if (pending(terminal)) return 'pending';
  check(active(terminal),'manager3_closer_step');
  return 'ready';
}

async function context(api,env,event,prepare) {
  const parent=event.workflow_run;
  check(event.action==='completed' && A.repository(event.repository) && env.GITHUB_EVENT_NAME==='workflow_run'
    && env.GITHUB_REPOSITORY_ID===String(event.repository.id) && env.GITHUB_JOB==='release-slot'
    && env.GITHUB_RUN_ATTEMPT==='1' && env.GITHUB_WORKFLOW_SHA===env.GITHUB_SHA
    && env.CONFIGURE_RESULT==='skipped' && env.PARENT_WORKFLOW==='Manager3 interface request'
    && R.positive(parent?.id),'manager3_closer_context');
  const {run,sha}=await R.sourceContext(env,event,api,R.CLOSER);
  const title='m3-return:v1:'+parent.id+':1';
  const get=path=>api('GET',R.API_ROOT+path);
  const closers=R.boundedList(await get('/actions/workflows/modeled-conversion-value-export.yml/runs?head_sha='
    +sha+'&event=workflow_run&per_page=100'),'workflow_runs','manager3_closer_inventory')
    .filter(r=>r.display_title===title);
  check(A.repository(run.repository) && A.repository(run.head_repository) && run.display_title===title
    && closers.length===1 && closers[0].id===run.id && closers[0].run_attempt===1,'manager3_closer_origin');
  const jobs=await get('/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100');
  C.verifyConfigure(jobs,{run:run.id,sha,configure:'skipped'});
  const own=jobs.jobs.filter(j=>j.name==='release-slot');
  const [job]=own;
  check(own.length===1 && R.positive(job.id) && job.run_attempt===1 && job.run_id===run.id
    && job.head_sha===sha && job.status==='in_progress' && job.conclusion===null
    && jobs.jobs.every(j=>j===job || (['configure','release-slot-recovery'].includes(j.name)
      && j.status==='completed' && j.conclusion==='skipped')),'manager3_closer_job');
  check(Array.isArray(job.steps) && job.steps.every(s=>typeof s?.name==='string'),'manager3_closer_step');
  return {run,job:job.id,state:prepare?preparationState(job):terminalState(job,env.PREPARED_RECORD_DIGEST)};
}

async function close({api,env,event,prepare=false,fetchImpl=fetch,web=fetch,sleep=wait,now=()=>performance.now()}) {
  const budget=30000, deadline=now()+budget;
  // A snapshot spans several GETs. Bound them together from the first
  // request, including an already-ready Jobs response. Never time the write
  // with the polling signal.
  const signal=AbortSignal.timeout(budget);
  const poll=async (method,path)=>{
    check(method==='GET' && now()<deadline,'manager3_closer_timeout');
    const value=await api(method,path,undefined,false,signal);
    check(!signal.aborted && now()<deadline,'manager3_closer_timeout');
    return value;
  };
  let snapshot=await context(poll,env,event,prepare);
  const {run,job}=snapshot;
  const sameCloser=s=>s.run.id===run.id && s.run.created_at===run.created_at && s.job===job;
  // Match the transfer probe's backoff. Only repeat read-only context checks
  // here, never the final check, the release decision, or the terminal write.
  for (const delay of [2000,4000,8000]) {
    if (snapshot.state==='ready') break;
    check(now()+delay<deadline,'manager3_closer_timeout');
    await sleep(delay);
    const next=await context(poll,env,event,prepare);
    check(sameCloser(next) &&
      !(snapshot.state==='pending' && ['checkout','uploading'].includes(next.state)),'manager3_closer_changed');
    snapshot=next;
  }
  check(snapshot.state==='ready','manager3_closer_timeout');
  const parent=event.workflow_run;
  const base=env.GITHUB_SHA;
  const get=path=>api('GET',R.API_ROOT+path);
  const back=await get('/actions/runs/'+parent.id);
  R.runIdentity(back,{id:parent.id,attempt:1,head:base,workflow:A.ROUTE,event:'workflow_dispatch'});
  // The trusted original route supplies the direction. An activation alone
  // has no terminal. It remains occupied until the original legacy rollback.
  const action=/^m3-ui:v1:(rollback|publish|restore|retire):/.exec(back.display_title)?.[1];
  check(action,'manager3_route_origin');
  const rotation=A.rotation(action);
  const returned=await H.evidence(api,back,action);
  const {receipt,slot,pin}=returned.proof;
  const input=A.inputs({action,source_sha:receipt.source,pr_number:String(receipt.pr),core_sha:base,
    version:receipt.version,slot_id:String(slot.comment_id),slot_updated_at:slot.updated_at,
    ...(rotation?{previous:receipt.previous}:{})},base,base);
  H.ownerRun(parent,base,action,input.slot,true);
  H.ownerRun(back,base,action,input.slot,true);
  check(back.created_at===parent.created_at && back.updated_at<=run.created_at,'manager3_parent_changed');
  const originals=await H.inventory(api,input,true);
  const matches=runs=>runs.length===originals.length && runs.every((item,i)=>
    item.id===originals[i].id && item.created_at===originals[i].created_at);
  check(originals.at(-1).id===back.id && originals.at(-1).created_at===back.created_at,'manager3_return_changed');
  let first;
  if (!rotation) {
    first=await H.evidence(api,originals[0],'activate');
    check(R.same(first.proof.pin,pin) && first.proof.receipt.writer_sha256===receipt.writer_sha256,
      'manager3_pair_changed');
  }

  // Every rotation is one new acquisition. Re-read its exact origin, APP,
  // PR, admission and command lifetime again before the only slot write.
  const dispatch=async()=>{
    check(matches(await H.inventory(api,input,true)) &&
      Date.now()<Date.parse(H.origin(back).expires_at),'manager3_command_expired');
    return H.origin(back);
  };
  const decision=await A.review({api,env,fetchImpl,input,dispatch});
  if (!rotation) H.confirm(first,originals[0],decision,'activate');
  H.confirm(returned,back,decision,action);
  const closure=decision.record.repository_release.closure;
  const proof={schema:rotation?'manager3-rotation-v1':'manager3-return-v1',
    base,source:input.source,pr:input.pr,slot:input.slot,
    version:input.version,closer:run.id,job,installation:R.digest(decision.record),
    ...(rotation?{action,previous:input.previous,transition:returned.ref}:{activate:first.ref,rollback:returned.ref}),
    expected_terminal:closure.expected_terminal};
  const digest=R.digest(proof), name=(rotation?'manager3-rotation-':'manager3-return-')+run.id+'-'+digest;
  if (prepare) return {proof,record_digest:digest,publication_artifact:name};

  check(digest===env.PREPARED_RECORD_DIGEST,'manager3_terminal_changed');
  const stored=await R.artifactJson(api,await R.findArtifact(api,run,name),member,run,name);
  check(R.same(stored,proof),'manager3_terminal_artifact');
  check(await readback(receipt,pin,web)===8,'manager3_terminal_web');
  const fresh=await context(api,env,event,false);
  check(fresh.state==='ready' && sameCloser(fresh),'manager3_closer_changed');
  // Slow artifact and web reads are over. Re-admit both the independent
  // request and the original APP, then read the exact active record last.
  const current=await A.review({api,env,fetchImpl,input,dispatch});
  check(R.same(decision,current),'manager3_admission_changed');
  const b={...input.slot,active:'PR'+input.pr+': выпуск занят',released:closure.expected_terminal};
  check((await get('/git/ref/heads/main')).object?.sha===base,'main_changed');
  check(C.recordState(await get('/issues/comments/'+b.comment_id),b)==='active'
    && Date.now()<Date.parse(current.publisher.expires_at),'manager3_no_longer_active');
  return C.writeTerminal(api,b,{strict:true});
}

module.exports={close};
if (require.main===module) (async()=>{
  const env=process.env, args=process.argv.slice(2);
  check(args.length===0 || (args.length===1 && args[0]==='--prepare'),'invalid_arguments');
  const prepare=args.length===1;
  const result=await close({api:C.makeApi(env.GITHUB_TOKEN),env,event:R.readJson(env.GITHUB_EVENT_PATH),prepare});
  if(prepare) {
    R.saveJson(env.RUNNER_TEMP+'/'+member,result.proof);
    R.outputs({record_digest:result.record_digest,publication_artifact:result.publication_artifact});
  } else console.log('manager3_return='+result);
})().catch(error=>{
  console.error('manager3_return=unconfirmed reconcile original attempt; do not retry',
    error instanceof R.Refusal ? error.code : 'unknown');
  process.exitCode=1;
});
