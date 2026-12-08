'use strict';

// One continuation for the installed PR #1921. The original deployment and
// failed workflow attempts are permanent evidence. No installation is started.
const R = require('./deployment_release');
const branch = 'ops/recover-pr1921-terminal-20261208';
const kind = 'pr1921_unstarted_gates_v1';
const installed = '597ba988608322f5cb73ea878af5f1cc96f87019';
const reviewedBase = 'af537c57449cd0f60eed38b0bccbf770f1ed69de';
const original = {
  commit: 'f2678cb82337bc04f0c8fa77caed4126f11922bc',
  blob: '977cdceb4cc38935e1543b58bf1df1057818ee1f',
  record_digest: '767c1e8a63f1d885bce51f860a29848c98d2ced0adc7b83517f2ba13b5805de0',
  run_id: '48101784001',
  job_id: 147602753262,
};
const slot = {
  pr: 1921, head_sha: 'c9c18b2c3f0bcb9f2f2f0c2c1010f86a4de7635d',
  comment_id: 6930365076, owner_id: 226193297, updated_at: '2026-12-08T15:56:04Z',
};
const deploy = 48100029586;
const monitor = 48101784129;
const activation = 48101995486;
const repos = R.API_ROOT;
const file = name => R.PREFIX + name + '.yml';
const prepareStep = 'Prepare the exact release proof before terminal publication';
const sshStep = 'Prepare SSH private key';
const releaseJob = 'release-slot-recovery';
const recoveryPr = 1923;
const gates = {
  [file('max-tls-preflight')]: {
    run:48101784069, job:147602751874, name:'strict-tls-preflight',
    success:['Wait for exact active-server SHA and verify strict TLS'],
  },
  [file('max-production-health')]: {
    run:48101784007, job:147602752842, name:'inspect',
    success:['Wait for exact active-server SHA and collect MAX health','MAX webhook healthy'],
  },
  [file('telegram-production-health')]: {
    run:48101783860, job:147602750054, name:'inspect',
    success:['Wait for exact active-server SHA','Inspect Telegram webhook and exercise real controller smoke',
      'Inspect dedicated archive status and protected entry points without writes'],
  },
  [file('modeled-conversion-monitor')]: {
    run:monitor, job:147602752420, name:'monitor', refusal:'deployment_metadata_deadline',
    success:['Verify installed monitor health without notification'],
  },
};
const protectedMonitor = [
  'Read the installed source before opening notification state', 'Defer only an identified active installation',
  'Prepare existing pinned encrypted evidence runtime', 'Locate latest retained encrypted monitor state',
  'Download retained ciphertext only', 'Read fixed installed technical health and bootstrap route when required',
  'Prepare one immutable notification intent', 'Persist encrypted intent before any Telegram send',
  'Send only this original retained intent', 'Retain final encrypted state', 'Record sanitized external monitoring receipt',
  'Verify technical monitoring result',
];
const requiredIds = {
  [R.DEPLOY]:deploy, [file('retired-domain-guard')]:48100028613,
  [file('publish-conversation-diagnostics')]:48101783890,
  [file('live-session-diagnostics')]:48101783898, [file('tour-selection-host')]:48101783893,
  [file('modeled-pipeline-monitor-activation')]:activation,
};
const check = R.requireValue;
const read = api => path => api('GET', repos + path);
const attemptJobs = id => '/actions/runs/' + id + '/attempts/1/jobs?per_page=100';
const runPath = id => '/actions/runs/' + id;
const originalTitle = 'deploy-proof:v1:' + deploy + ':1';
const allowedLog = id => id === original.job_id || Object.values(gates).some(g => g.job === id);

function validateLineage(r) {
  const x = r.closure?.recovery;
  check(R.keys(x,['kind','source_sha','original_commit','original_blob','original_record_digest','original_run_id','original_job_id'])
    && x.kind===kind && R.sha(x.source_sha) && x.source_sha!==installed
    && x.original_commit===original.commit && x.original_blob===original.blob
    && x.original_record_digest===original.record_digest && x.original_run_id===original.run_id
    && x.original_job_id===original.job_id && r.repository_sha===installed && r.application_sha===installed
    && r.kind==='installed' && r.release.run_id===String(deploy) && r.release.run_attempt===1
    && r.closure.run_id!==original.run_id && R.same(r.closure.binding,slot),'invalid_pr1921_recovery');
  return x;
}

function provesGate(ref, recovery) {
  return Object.hasOwn(gates,ref.path) && ref.head_sha===recovery.source_sha
    && ref.run_attempt===1 && ref.conclusion==='success';
}

function attestJob(job, run, name, conclusion) {
  check(R.positive(job?.id) && job.name===name && job.run_id===run.id && job.run_attempt===1
    && job.head_sha===run.head_sha && job.status==='completed' && job.conclusion===conclusion
    && Array.isArray(job.steps),'pr1921_gate_job_changed');
}

function requireSteps(C,job,names,conclusion) {
  for(const name of names)check(C.stepResult(job,name)===conclusion,'pr1921_gate_step_changed');
}

function exactRefusal(log,line) {
  const results=log.toString('utf8').split(/\r?\n/).filter(s=>/Z (?:deployment_release=refused reason=|release_slot=held reason=)/.test(s));
  check(results.length===1 && results[0].endsWith('Z '+line),'pr1921_refusal_changed');
}

async function authenticateUpload(api,run,location,job,attempt) {
  const r=location.record.repository_release;
  const first=r.phase==='pending_closure' && r.repository_sha===installed && String(run.id)===String(deploy)
    && location.blob===original.blob && location.record_digest===original.record_digest;
  const terminal=r.phase==='pending_terminal' && r.closure?.recovery?.kind===kind;
  if(!first&&!terminal)return null;
  let prefix, alias, expectedJob, branchName;
  if(first) {
    prefix=R.PENDING_BINDING_STEP;
    alias=prefix+'${{ steps.status.outputs.record_digest || steps.unchanged.outputs.record_digest || steps.resumed_publication.outputs.record_digest }}';
    expectedJob=147601696176;
    branchName='main';
  } else {
    validateLineage(r);
    prefix=R.TERMINAL_BINDING_STEP;
    alias=prefix+'${{ steps.prepared.outputs.record_digest }}';
    expectedJob=job.id;
    branchName=branch;
  }
  const steps=job.steps.filter(s=>s.name.startsWith(prefix));
  check(attempt===1 && job.run_attempt===1 && job.id===expectedJob && steps.length===1 && steps[0].name===alias
    && steps[0].number===(first?10:4) && steps[0].status==='completed' && steps[0].conclusion==='success',
    'pr1921_publication_step_unconfirmed');
  const name=R.publicationName(r.phase,String(run.id),1);
  const artifact=await R.findArtifact(api,run,name,first?16185417475:null);
  if(first)check(artifact.digest==='sha256:bd934b04042b76bf8faf08cbb8cd5ab29358241ca41c9e297a4ca160b5befe15',
    'pr1921_original_artifact_changed');
  const proof=R.validatePublication(await R.artifactJson(api,artifact,R.PUBLICATION_FILE,run,name,{branch:branchName}),location.record);
  check(proof.blob===location.blob && proof.record_digest===location.record_digest
    && (!first||proof.commit===original.commit),'pr1921_publication_binding_changed');
  if(proof.commit!==location.commit){
    const published=await R.readRecord(api,proof.commit);
    check(published.blob===proof.blob && published.record_digest===proof.record_digest,
      'pr1921_publication_binding_changed');
    await R.requireAncestry(api,proof.commit,location.commit);
  }
  return steps[0];
}

async function originalEvidence(api) {
  const C=require('./release_slot_close'),get=read(api);
  const c={sha:installed,deploy,run:Number(original.run_id),configure:'skipped',activation:false};
  const location=await R.readRecord(api,original.commit);
  check(location.blob===original.blob && location.record_digest===original.record_digest
    && location.record.repository_release.phase==='pending_closure','pr1921_record_changed');
  await R.authenticatePublication(api,location);
  const {runs,waiting}=await C.selectReleaseRuns(await get('/actions/runs?head_sha='+installed+'&per_page=100'),c,get);
  check(!waiting,'pr1921_original_wave_waiting');
  const required=new Set(C.REQUIRED.map(([name])=>R.PREFIX+name).concat(R.CLOSER));
  check(runs.workflow_runs.every(r=>r.event!=='workflow_run'||required.has(r.path)),'pr1921_foreign_gate');
  const refs=C.gateReferences(runs);
  for(const [name,event] of C.REQUIRED) {
    const path=R.PREFIX+name;
    const run=runs.workflow_runs.find(r=>r.path===path&&r.event===event);
    const g=gates[path];
    R.runIdentity(run,{id:g?.run??requiredIds[path],attempt:1,head:installed,workflow:path,event,
      conclusion:g?'failure':run?.id===activation?'skipped':'success'});
    if(event==='workflow_run')check(run.display_title===(run.id===activation?'monitor-proof:v1:'+monitor+':1':originalTitle),
      'pr1921_gate_origin_changed');
    if(g) {
      const jobs=R.boundedList(await get(attemptJobs(g.run)),'jobs','pr1921_gate_jobs_incomplete');
      check(jobs.length===1 && jobs[0].id===g.job,'pr1921_gate_job_changed');
      attestJob(jobs[0],run,g.name,'failure');
      requireSteps(C,jobs[0],[R.RESOLVER_STEP],'failure');
      requireSteps(C,jobs[0],[sshStep,...g.success,...(g.run===monitor?protectedMonitor:[])],'skipped');
      exactRefusal(await api.jobLog(g.job),'deployment_release=refused reason='+(g.refusal||'incomplete_job_steps'));
    }
    if(run.id===activation) {
      const jobs=await get(attemptJobs(activation));
      C.verifyActivation(jobs,run,c,monitor);
      check(jobs.jobs[0].run_attempt===1 && jobs.jobs[0].steps.length===0,'pr1921_activation_executed');
    }
  }
  const closers=runs.workflow_runs.filter(r=>r.path===R.CLOSER&&r.event==='workflow_run');
  check(closers.length===1 && closers[0].display_title===originalTitle,'pr1921_closer_origin_changed');
  R.runIdentity(closers[0],{id:original.run_id,attempt:1,head:installed,workflow:R.CLOSER,event:'workflow_run',conclusion:'failure'});
  const [closerJobs,artifacts,log]=await Promise.all([
    get(attemptJobs(original.run_id)),get(runPath(original.run_id)+'/artifacts'),api.jobLog(original.job_id),
  ]);
  const jobs=R.boundedList(closerJobs,'jobs','pr1921_closer_jobs_incomplete');
  const closer=jobs.find(j=>j.id===original.job_id);
  check(jobs.length===3 && artifacts.total_count===0 && artifacts.artifacts?.length===0,'pr1921_terminal_started');
  attestJob(closer,closers[0],'release-slot','failure');
  requireSteps(C,closer,[prepareStep],'failure');
  requireSteps(C,closer,[R.TERMINAL_BINDING_STEP,R.TERMINAL_STEP],'skipped');
  for(const name of ['configure',releaseJob]) {
    const job=jobs.find(j=>j.name===name);
    attestJob(job,closers[0],name,'skipped');
    check(job.steps.length===0,'pr1921_terminal_started');
  }
  exactRefusal(log,'release_slot=held reason=untrusted_run');
  return {location,refs};
}

async function sourceEvidence(get,source) {
  const [pr,relation,all]=await Promise.all([
    get('/pulls/'+recoveryPr),get('/compare/'+reviewedBase+'...'+source+'?per_page=1'),
    get('/actions/runs?head_sha='+source+'&per_page=100'),
  ]);
  check(pr.head?.sha===source && pr.head.repo?.full_name===R.REPOSITORY && pr.base?.repo?.full_name===R.REPOSITORY
    && pr.base.ref==='main' && (pr.state==='open'||pr.merged===true) && pr.draft===false,
    'pr1921_recovery_pr_changed');
  check(relation.status==='ahead' && relation.behind_by===0 && relation.merge_base_commit?.sha===reviewedBase,
    'pr1921_recovery_ancestry_changed');
  const runs=R.boundedList(all,'workflow_runs','pr1921_recovery_runs_incomplete');
  for(const [name,path] of [['Regression tests',file('regression-tests')],['Retired domain guard',file('retired-domain-guard')]]) {
    const checks=runs.filter(r=>r.name===name && r.event==='pull_request');
    check(checks.length===1,'pr1921_recovery_ci_unconfirmed');
    R.runIdentity(checks[0],{id:checks[0].id,attempt:1,head:source,workflow:path,event:'pull_request',branch:pr.head.ref});
  }
  return runs;
}

function ownerRun(run) {
  check(run.actor?.id===slot.owner_id && run.triggering_actor?.id===slot.owner_id,'pr1921_recovery_foreign_run');
}

async function liveAuthority(get,C) {
  const [main,pr,comment]=await Promise.all([
    get('/git/ref/heads/main'),get('/pulls/'+slot.pr),get('/issues/comments/'+slot.comment_id),
  ]);
  const b=C.binding(pr,installed);
  check(main.object?.sha===installed && b && R.same(C.bindingSnapshot(b),slot)
    && C.recordState(comment,b)==='active','pr1921_recovery_authority_changed');
  return b;
}

async function activeContext({env,event,api}) {
  const C=require('./release_slot_close'),get=read(api),source=env.GITHUB_SHA;
  const ref='refs/heads/'+branch,head=R.REPOSITORY+'/',end='@'+ref;
  const workflow=env.GITHUB_WORKFLOW_REF?.startsWith(head) && env.GITHUB_WORKFLOW_REF.endsWith(end)
    ?env.GITHUB_WORKFLOW_REF.slice(head.length,-end.length):null;
  const expectedJob=gates[workflow]?.name || (workflow===R.CLOSER?releaseJob:null);
  check(expectedJob && env.GITHUB_JOB===expectedJob && env.GITHUB_REPOSITORY===R.REPOSITORY
    && env.GITHUB_REF===ref && env.GITHUB_EVENT_NAME==='push' && env.GITHUB_RUN_ATTEMPT==='1'
    && R.positive(env.GITHUB_RUN_ID) && R.sha(source) && event?.repository?.full_name===R.REPOSITORY
    && event.sender?.id===slot.owner_id && event.ref===ref && event.before===installed && event.after===source
    && event.created===false && event.deleted===false && event.forced===false,'pr1921_recovery_context_refused');
  const runId=String(env.GITHUB_RUN_ID);
  const runs=await sourceEvidence(get,source);
  const same=runs.filter(r=>r.path===workflow && r.event==='push' && r.head_branch===branch);
  check(same.length===1,'pr1921_duplicate_recovery_run');
  const own=R.runIdentity(same[0],{id:runId,attempt:1,head:source,workflow,event:'push',branch,completed:false});
  ownerRun(own);
  check(own.status==='in_progress','pr1921_recovery_run_not_active');
  const jobs=R.boundedList(await get(attemptJobs(runId)),'jobs','pr1921_recovery_jobs_incomplete');
  check(jobs.filter(j=>j.name===expectedJob && j.run_id===own.id && j.run_attempt===1
    && j.head_sha===source && j.status==='in_progress' && j.conclusion===null && R.positive(j.runner_id)).length===1,
    'pr1921_recovery_job_not_active');
  const b=await liveAuthority(get,C);
  return {source,runId,workflow,b};
}

async function resolveGate(args) {
  const C=require('./release_slot_close'),get=read(args.api);
  const ctx=await activeContext(args);
  check(Object.hasOwn(gates,ctx.workflow),'pr1921_wrong_gate_workflow');
  const {location}=await originalEvidence(args.api);
  const latest=await R.readRecord(args.api);
  check(latest.blob===location.blob && latest.record_digest===location.record_digest,'pr1921_record_changed');
  C.verifyTelemetry(location.record,await R.requireOps(args.api,installed),{sha:installed,deploy});
  await liveAuthority(get,C);
  return {repository_sha:ctx.source,application_sha:installed,kind:'installed',perform_actions:true,ready:true};
}

async function gateProofs(api,source,{wait=false,sleep,now=Date.now}={}) {
  const C=require('./release_slot_close'),get=read(api),deadline=now()+5*60*1000;
  let runs=await sourceEvidence(get,source);
  while(true) {
    const candidates=Object.entries(gates).map(([path,g])=>{
      const matches=runs.filter(r=>r.path===path&&r.event==='push'&&r.head_branch===branch);
      check(matches.length<=1,'pr1921_duplicate_recovery_run');
      const run=matches[0];
      if(run){
        R.runIdentity(run,{id:run.id,attempt:1,head:source,workflow:path,event:'push',branch,completed:false});
        ownerRun(run);
      }
      return {path,g,run};
    });
    if(candidates.every(({run})=>run?.status==='completed')){
      try {
        return await Promise.all(candidates.map(async({path,g,run})=>{
          const jobs=R.boundedList(await get(attemptJobs(run.id)),'jobs','pr1921_recovery_jobs_incomplete');
          check(jobs.length===1,'pr1921_recovery_jobs_incomplete');
          const job=jobs[0];
          if(job.run_id===run.id && job.run_attempt===1 && job.name===g.name && job.head_sha===source
            && job.status==='in_progress' && job.conclusion===null)
            throw new R.Refusal('pr1921_recovery_jobs_incomplete');
          attestJob(job,run,g.name,'success');
          requireSteps(C,jobs[0],[R.RESOLVER_STEP,sshStep,...g.success],'success');
          if(g.run===monitor)requireSteps(C,jobs[0],protectedMonitor,'skipped');
          return {path,run_id:String(run.id),run_attempt:1,head_sha:source,conclusion:'success'};
        }));
      } catch(error) {
        // A completed run can briefly lead its job/step snapshots. Only an
        // incomplete read of its existing proof may settle before preparation.
        if(!wait||!['pr1921_recovery_jobs_incomplete','incomplete_job_steps'].includes(error?.code))throw error;
      }
    }
    check(wait && now()<deadline,'pr1921_gate_proof_unavailable');
    await sleep(Math.min(5000,deadline-now()));
    runs=R.boundedList(await get('/actions/runs?head_sha='+source+'&per_page=100'),'workflow_runs','pr1921_recovery_runs_incomplete');
  }
}

function joinGates(refs,proofs) {
  check(refs.filter(ref=>Object.hasOwn(gates,ref.path)).length===Object.keys(gates).length,'pr1921_original_gate_set_changed');
  return refs.map(ref=>{
    if(!Object.hasOwn(gates,ref.path))return ref;
    const proof=proofs.find(p=>p.path===ref.path);
    check(proof,'pr1921_gate_proof_unavailable');
    return proof;
  });
}

async function authenticate(api,record,{closed=false}={}) {
  const r=record.repository_release,x=validateLineage(r),get=read(api);
  const proof=await originalEvidence(api);
  const restored=R.clone(record);
  restored.repository_release.phase='pending_closure';
  restored.repository_release.closure=null;
  check(R.same(restored,proof.location.record),'pr1921_record_changed');
  const continuation=await get(runPath(r.closure.run_id));
  R.runIdentity(continuation,{id:r.closure.run_id,attempt:1,head:x.source_sha,workflow:R.CLOSER,event:'push',branch,completed:closed});
  ownerRun(continuation);
  const recovered=await gateProofs(api,x.source_sha);
  check(R.same(joinGates(proof.refs,recovered),r.closure.gates),'pr1921_terminal_gate_set_changed');
  return proof;
}

async function close({env,event,api,prepare,proofFile,sleep=ms=>new Promise(r=>setTimeout(r,ms))}) {
  const C=require('./release_slot_close'),get=read(api);
  const ctx=await activeContext({env,event,api});
  check(ctx.workflow===R.CLOSER,'pr1921_wrong_terminal_workflow');
  const proof=await originalEvidence(api);
  const recovered=await gateProofs(api,ctx.source,{wait:prepare,sleep});
  const record=R.clone(proof.location.record),r=record.repository_release;
  r.phase='pending_terminal';
  r.closure={run_id:ctx.runId,run_attempt:1,job:releaseJob,terminal_step:R.TERMINAL_STEP,
    binding:slot,expected_terminal:ctx.b.released,gates:joinGates(proof.refs,recovered),
    recovery:{kind,source_sha:ctx.source,original_commit:original.commit,original_blob:original.blob,
      original_record_digest:original.record_digest,original_run_id:original.run_id,original_job_id:original.job_id}};
  R.validateRelease(record);
  C.verifyTelemetry(record,await R.requireOps(api,installed),{sha:installed,deploy});
  const location=await R.readRecord(api);
  const digest=R.digest(record);
  if(prepare) {
    check(location.blob===original.blob && location.record_digest===original.record_digest,'pr1921_record_changed');
    await R.requireAncestry(api,original.commit,location.commit);
    await liveAuthority(get,C);
    const saved=await C.publishDiagnostics(api,record,location);
    R.saveJson(proofFile,R.publicationProof(record,saved,ctx.runId,1));
    return {publication_artifact:R.publicationName('pending_terminal',ctx.runId,1),publication_file:proofFile,record_digest:digest};
  }
  check(env.PREPARED_RECORD_DIGEST===digest && R.same(location.record,record),'pr1921_record_changed');
  await R.authenticatePublication(api,location);
  const last=await R.readRecord(api);
  check(last.blob===location.blob && last.record_digest===location.record_digest,'pr1921_record_changed');
  await liveAuthority(get,C);
  const endpoint='/issues/comments/'+slot.comment_id;
  let written,back;
  try {
    written=await api('PATCH',repos+endpoint,{body:ctx.b.released});
    check(written?.id===slot.comment_id&&written.body===ctx.b.released,'write_unknown');
    back=await get(endpoint);
  } catch {throw new R.Refusal('write_unknown');}
  check(back?.id===slot.comment_id&&back.body===ctx.b.released,'write_unknown');
  return 'released';
}

module.exports={branch,kind,allowedLog,validateLineage,provesGate,exactRefusal,attestJob,joinGates,authenticateUpload,originalEvidence,resolveGate,authenticate,close};
