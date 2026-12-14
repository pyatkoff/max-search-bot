#!/usr/bin/env node
'use strict';

// Metadata-only terminal step of the existing post-deploy workflow.
// Never deploys, dispatches checks, creates release slots, or retries a write.
// Its only content write extends the existing diagnostics installation receipt.
const release = require('./deployment_release');
const REPOSITORY = 'pyatkoff/max-search-bot';
const PREFIX = '.github/workflows/';
const CLOSER = PREFIX + 'modeled-conversion-value-export.yml';
const RELEASE_1973_OBSERVER = {
  sha: release.OBSERVER_TERMINAL_RECOVERY.sha,
  path: PREFIX + 'release-ci-observer.yml',
  name: 'Release CI completion observer',
  runId: Number(release.OBSERVER_TERMINAL_RECOVERY.observer_run_id),
  workflowId: 448821500,
  repositoryId: 1342493152,
  jobId: release.OBSERVER_TERMINAL_RECOVERY.observer_job_id,
  closerCompletedAt: '2026-12-10T19:07:01Z',
};
const ACTIVATION = {
  file: 'modeled-pipeline-monitor-activation.yml',
  name: 'Activate the AnyTour pipeline monitor once',
  marker: '[modeled-pipeline-monitor-activation-v1]',
};
const REQUIRED = [
  ['deploy.yml', 'push', 'Deploy production'],
  ['retired-domain-guard.yml', 'push', 'Retired domain guard'],
  ['max-tls-preflight.yml', 'workflow_run', 'Verify production MAX TLS'],
  ['max-production-health.yml', 'workflow_run', 'Inspect production MAX webhook'],
  ['telegram-production-health.yml', 'workflow_run', 'Inspect production Telegram webhook'],
  ['publish-conversation-diagnostics.yml', 'workflow_run', 'Publish production diagnostics'],
  ['live-session-diagnostics.yml', 'workflow_run', 'Publish live session diagnostics'],
  ['tour-selection-host.yml', 'workflow_run', 'Deploy dedicated selection host'],
  ['modeled-conversion-monitor.yml', 'workflow_run', 'Monitor modeled conversion delivery'],
  [ACTIVATION.file, 'workflow_run', ACTIVATION.name],
];
const sha = value => typeof value === 'string' && /^[0-9a-f]{40}$/.test(value);
const id = value => Number.isSafeInteger(value) && value > 0;
const stamp = value => typeof value === 'string' && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(value) && Number.isFinite(Date.parse(value));
class Refusal extends Error {
  constructor(code, pending) { super(code); this.code = code; if (pending) this.pending = pending; }
}
function requireValue(ok, code) { if (!ok) throw new Refusal(code); }
function context(env, event) {
  const run = event && event.workflow_run;
  requireValue(env.GITHUB_REPOSITORY === REPOSITORY && env.GITHUB_EVENT_NAME === 'workflow_run'
    && env.GITHUB_REF === 'refs/heads/main' && env.GITHUB_RUN_ATTEMPT === '1'
    && /^[1-9][0-9]*$/.test(env.GITHUB_RUN_ID || '') && id(Number(env.GITHUB_RUN_ID))
    && event.action === 'completed' && event.repository?.full_name === REPOSITORY
    && run?.name === 'Deploy production' && run.path === PREFIX + 'deploy.yml'
    && run.event === 'push' && run.head_branch === 'main'
    && run.head_repository?.full_name === REPOSITORY && run.status === 'completed'
    && run.conclusion === 'success' && [1,2].includes(run.run_attempt) && id(run.id)
    && sha(run.head_sha) && env.GITHUB_SHA === run.head_sha
    && run.head_commit?.id === run.head_sha && typeof run.head_commit.message === 'string'
    && run.head_commit.message.length <= 65536
    && ['success', 'skipped'].includes(env.CONFIGURE_RESULT), 'untrusted_context');
  return { sha: run.head_sha, deploy: run.id, run: Number(env.GITHUB_RUN_ID),
    ...(run.run_attempt===2?{deployAttempt:2}:{}), configure: env.CONFIGURE_RESULT, activation: run.head_commit.message.includes(ACTIVATION.marker) };
}
function binding(pr, source) {
  requireValue(pr?.merged === true && pr.state === 'closed' && id(pr.number)
    && pr.merge_commit_sha === source && pr.base?.ref === 'main'
    && pr.base.repo?.full_name === REPOSITORY && pr.head?.repo?.full_name === REPOSITORY
    && sha(pr.head.sha), 'untrusted_pull');
  const body = pr.body || '';
  requireValue(typeof body === 'string' && body.length <= 65536, 'invalid_binding');
  const occurrences = body.match(/<!-- release-slot-close:v1\b/g) || [];
  if (!occurrences.length) return null;
  const matches = [...body.matchAll(/<!-- release-slot-close:v1 (\{[^\r\n]*\}) -->/g)];
  requireValue(occurrences.length === 1 && matches.length === 1 && matches[0][1].length < 400, 'invalid_binding');
  let value;
  try { value = JSON.parse(matches[0][1]); } catch { throw new Refusal('invalid_binding'); }
  requireValue(Object.keys(value).sort().join(',') === 'comment_id,head_sha,owner_id,updated_at'
    && id(value.comment_id) && id(value.owner_id) && value.head_sha === pr.head.sha
    && stamp(value.updated_at), 'invalid_binding');
  return { ...value, pr: pr.number,
    active: 'PR' + pr.number + ': выпуск занят',
    released: 'PR' + pr.number + ': установлено, выпуск свободен' };
}
function validRun(run, c, path, event, name, origin = null) {
  requireValue(id(run?.id) && run.path === path && run.event === event
    && (run.name === name || (origin !== null && run.name === origin))
    && (origin === null || (run.display_title === undefined && run.name === name) || run.display_title === origin)
    && run.head_sha === c.sha && run.head_branch === 'main'
    && run.head_repository?.full_name === REPOSITORY
    && run.run_attempt === (path===PREFIX+'deploy.yml'&&c.recovery?2:1) && stamp(run.created_at), 'untrusted_run');
}
function gateState(snapshot, c, pending = []) {
  requireValue(typeof c.activation === 'boolean', 'activation_context_missing');
  const runs = snapshot?.workflow_runs;
  requireValue(Array.isArray(runs) && Number.isSafeInteger(snapshot.total_count)
    && snapshot.total_count === runs.length && runs.length < 100
    && new Set(runs.map(r => r.id)).size === runs.length, 'incomplete_runs');
  const known = new Set(REQUIRED.map(([file]) => PREFIX + file).concat(CLOSER));
  requireValue(runs.every(r => r.event !== 'workflow_run' || known.has(r.path)), 'unclassified_gate');
  let waiting = false;
  let deployment;
  const monitor = runs.find(r => r.path === PREFIX + 'modeled-conversion-monitor.yml' && r.event === 'workflow_run');
  const origin = file => file === ACTIVATION.file
    ? (id(monitor?.id) ? 'monitor-proof:v1:' + monitor.id + ':1' : null)
    : 'deploy-proof:v1:' + c.deploy + ':' + (c.deployAttempt || 1);
  for (const [file, event, name] of REQUIRED) {
    const path = PREFIX + file;
    // A rerun/manual deployment of this source makes provenance ambiguous.
    const candidates = runs.filter(r => r.path === path
      && (file === 'deploy.yml' || r.event === event));
    requireValue(candidates.length <= 1, 'ambiguous_run');
    if (!candidates.length) {
      pending.push({workflow:file,status:'missing'});
      waiting = true; continue;
    }
    const run = candidates[0];
    validRun(run, c, path, event, name, event === 'workflow_run' ? origin(file) : null);
    if (file === 'modeled-conversion-monitor.yml' && c.pr1751Heartbeat) {
      requireValue(require('./release_slot_1751_terminal').isOriginalMonitor({
        path:run.path,run_id:String(run.id),run_attempt:run.run_attempt,head_sha:run.head_sha,conclusion:run.conclusion}),
      'original_monitor_changed');
      requireValue(run.status === 'completed', 'original_monitor_changed');
      continue;
    }
    if(file==='max-tls-preflight.yml'&&c.gateRecovery){
      requireValue(String(run.id)===release.GATE_RECOVERY.tls_run_id&&run.status==='completed'
        &&run.conclusion==='failure','original_tls_gate_changed');continue;
    }
    if (file === 'deploy.yml') {
      requireValue(run.id === c.deploy, 'deployment_changed');
      deployment = run;
    }
    if (run.status !== 'completed') {
      requireValue(['queued', 'in_progress', 'waiting', 'pending', 'requested'].includes(run.status)
        && run.conclusion === null, 'invalid_run_state');
      pending.push({workflow:file,status:run.status,run_id:String(run.id)});
      waiting = true;
    } else if (file === ACTIVATION.file && !c.activation) {
      // The workflow is present on every deployment. Its job must also prove
      // the declared no-marker skip below; a successful run alone is insufficient.
      requireValue(['success', 'skipped'].includes(run.conclusion), 'required_gate_failed');
    } else requireValue(run.conclusion === 'success', 'required_gate_failed');
  }
  requireValue(deployment, 'deployment_missing');
  for (const [file, event] of REQUIRED.filter(x => x[1] === 'workflow_run')) {
    const run = runs.find(r => r.path === PREFIX + file && r.event === event);
    if (run) requireValue(Date.parse(run.created_at) >= Date.parse(deployment.created_at), 'stale_gate');
  }
  const own = runs.filter(r => r.path === CLOSER && r.event === 'workflow_run');
  requireValue(own.length === 1 && own[0].id === c.run, 'ambiguous_closer');
  validRun(own[0], c, CLOSER, 'workflow_run', 'Configure AnyTour modeled value goal', origin('modeled-conversion-value-export.yml'));
  if(c.terminalRecovery)requireValue(String(own[0].id)===(c.pr1751Heartbeat?'45918089456':c.publisherTimestampRecovery?release.PUBLISHER_TIMESTAMP_RECOVERY.run_id:c.publisherBodyRecovery?release.PUBLISHER_BODY_RECOVERY.run_id:c.priorWaveRecovery?release.PRIOR_WAVE_RECOVERY.run_id:c.unpublishedRecovery?release.unpublishedTerminalProfileForPr(c.unpublishedRecoveryPr).run_id:
    c.observerRecovery?release.OBSERVER_TERMINAL_RECOVERY.run_id:c.gateRecovery?release.GATE_RECOVERY.run_id:release.TERMINAL_RECOVERY.run_id)
    &&own[0].status==='completed'&&own[0].conclusion==='failure','original_terminal_not_failed');
  else if (c.closedInterface) requireValue(own[0].status === 'completed' && own[0].conclusion === 'success', 'interface_not_closed');
  else if (c.skippedTerminal) requireValue(own[0].status === 'completed' && own[0].conclusion === 'success', 'original_terminal_not_skipped');
  else requireValue(own[0].status === 'in_progress' && own[0].conclusion === null, 'closer_not_active');
  return waiting ? 'waiting' : 'ready';
}
async function verifyObserverSource(c,get) {
  for(const [path,blob] of [
    [RELEASE_1973_OBSERVER.path,'ecedfa3cbea56005ba4505cc1cd28eacc1ee7e39'],
    ['tools/release_ci_event.js','292c552413b8ddecf99730fd9cbbb9be1dc2e217'],
  ]){
    const file=await get('/contents/'+path+'?ref='+c.sha);
    requireValue(file?.path===path&&file.type==='file'&&file.sha===blob,'unclassified_gate');
  }
}
async function verifyObserver(run,c,get) {
  // Later PR-completion deliveries attach to the same main SHA. Authenticate
  // their read-only code and exact native job before excluding them as advisory.
  const observer=RELEASE_1973_OBSERVER;
  validRun(run,c,observer.path,'workflow_run',observer.name);
  const historical=c.sha===observer.sha;
  const original=historical&&run.id===observer.runId;
  requireValue((!historical||original||Date.parse(run.created_at)>Date.parse(observer.closerCompletedAt))
    &&run.workflow_id===observer.workflowId
    &&run.repository?.id===observer.repositoryId&&run.repository.full_name===REPOSITORY
    &&run.head_repository.id===observer.repositoryId&&run.display_title===observer.name,'unclassified_gate');
  if(!historical&&['queued','in_progress','waiting','pending','requested'].includes(run.status)
    &&run.conclusion===null)return false;
  requireValue(run.status==='completed'&&(run.conclusion==='skipped'||(!original&&run.conclusion==='success')),
    'unclassified_gate');
  const jobs=await get('/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100');
  const [job]=release.boundedList(jobs,'jobs','unclassified_gate');
  requireValue(jobs.total_count===1&&id(job.id)&&(!original||job.id===observer.jobId)&&job.name==='observe'
    &&job.run_id===run.id&&job.run_attempt===1&&job.head_sha===c.sha
    &&job.status==='completed'&&job.conclusion===run.conclusion&&Array.isArray(job.steps),'unclassified_gate');
  if(run.conclusion==='skipped')requireValue(job.steps.length===0,'unclassified_gate');
  else requireValue(release.same(job.steps.map(step=>step.name),[
    'Set up job','Run actions/checkout@v4','Observe current native CI and canonical read-only admission',
    'Post Run actions/checkout@v4','Complete job',
  ])&&job.steps.every(step=>step.status==='completed'&&step.conclusion==='success'),'unclassified_gate');
  return true;
}
// A scheduled monitor can create a separate, deliberately skipped activation.
// GitHub attaches the child to current main, including across a main update.
async function selectReleaseRuns(snapshot,c,get) {
  const runs=snapshot?.workflow_runs;
  requireValue(Array.isArray(runs)&&Number.isSafeInteger(snapshot.total_count)
    &&snapshot.total_count===runs.length&&runs.length<100
    &&new Set(runs.map(r=>r.id)).size===runs.length,'incomplete_runs');
  const selected=[],origins=new Set(),pending=[];
  const observers=runs.filter(run=>run.path===RELEASE_1973_OBSERVER.path&&run.event==='workflow_run');
  if(c.observerRecovery)requireValue(c.sha===RELEASE_1973_OBSERVER.sha
    &&observers.some(run=>run.id===RELEASE_1973_OBSERVER.runId),'unclassified_gate');
  if(observers.length)await verifyObserverSource(c,get);
  let waiting=false;
  for(const run of runs) {
    if(observers.includes(run)){
      if(!await verifyObserver(run,c,get)){
        pending.push({workflow:run.path.slice(PREFIX.length),status:run.status,run_id:String(run.id)});
        waiting=true;
      }
      continue;
    }
    const match=run.path===PREFIX+ACTIVATION.file&&run.event==='workflow_run'
      &&typeof run.display_title==='string'
      &&/^monitor-proof:v1:([1-9][0-9]*):1$/.exec(run.display_title);
    if(!match){selected.push(run);continue;}
    const parentId=Number(match[1]);
    requireValue(id(parentId)&&!origins.has(parentId),'ambiguous_activation_origin');
    origins.add(parentId);
    const present=runs.find(r=>r.id===parentId);
    const parent=present||await get('/actions/runs/'+parentId);
    if(parent?.event!=='schedule'){selected.push(run);continue;}
    requireValue(sha(parent.head_sha),'untrusted_run');
    validRun(parent,{...c,sha:parent.head_sha},PREFIX+'modeled-conversion-monitor.yml','schedule','Monitor modeled conversion delivery');
    // A failed scheduled consumer can be waiting on this release's terminal.
    // Its outcome is retained; only its proved zero-step child is excluded.
    // The original deployment monitor and activation remain mandatory below.
    requireValue(parent.id===parentId&&parent.status==='completed'&&['success','failure'].includes(parent.conclusion)
      &&parent.head_commit?.id===parent.head_sha,'independent_monitor_unconfirmed');
    validRun(run,c,PREFIX+ACTIVATION.file,'workflow_run',ACTIVATION.name,match[0]);
    requireValue(Date.parse(run.created_at)>=Date.parse(parent.created_at),'stale_gate');
    if(parent.head_sha!==c.sha){
      const deployments=runs.filter(r=>r.path===PREFIX+'deploy.yml'&&r.event==='push');
      requireValue(deployments.length===1,'untrusted_previous_scheduled_monitor');
      const deployment=deployments[0];
      validRun(deployment,c,PREFIX+'deploy.yml','push','Deploy production');
      requireValue(deployment.id===c.deploy&&deployment.status==='completed'&&deployment.conclusion==='success'
        &&Date.parse(parent.created_at)<Date.parse(deployment.created_at)
        &&Date.parse(deployment.created_at)<=Date.parse(run.created_at),'untrusted_previous_scheduled_monitor');
      const commit=await get('/git/commits/'+c.sha);
      requireValue(commit?.sha===c.sha&&commit.parents?.[0]?.sha===parent.head_sha,
        'untrusted_previous_scheduled_monitor');
    }
    if(run.status!=='completed'){
      requireValue(['queued','in_progress','waiting','pending','requested'].includes(run.status)
        &&run.conclusion===null,'invalid_run_state');
      pending.push({workflow:ACTIVATION.file,status:run.status,run_id:String(run.id),
        origin:'scheduled_monitor',parent_run_id:String(parentId)});
      waiting=true;continue;
    }
    requireValue(['success','skipped'].includes(run.conclusion),'independent_activation_unconfirmed');
    const jobs=await get('/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100');
    requireValue(Array.isArray(jobs?.jobs)&&jobs.total_count===1&&jobs.jobs.length===1,
      'incomplete_independent_activation_jobs');
    const j=jobs.jobs[0];
    requireValue(id(j.id)&&j.name==='activate'&&j.run_id===run.id&&j.run_attempt===1
      &&j.head_sha===c.sha&&j.status==='completed'&&j.conclusion==='skipped'
      &&Array.isArray(j.steps)&&j.steps.length===0,'independent_activation_executed');
  }
  const scoped=await selectPreviousFailedWave({...snapshot,total_count:selected.length,workflow_runs:selected},c,get);
  return {runs:await selectRecoveryRuns(scoped,c,get),waiting,pending};
}

// Filter a previous failed deployment's nine strictly authenticated zero-step children.
// GitHub attributes workflow_run children to the current main SHA, even when
// their triggering Deploy came from an older main SHA. A title mismatch alone
// never authorizes exclusion: authenticate the older parent, source ancestry,
// original failed verification and every skipped/zero-step child.
async function selectPreviousFailedWave(snapshot,c,get) {
  if(c.recovery)return snapshot; // Existing same-deploy attempt2 owns its wave rules.
  const runs=snapshot?.workflow_runs;
  requireValue(Array.isArray(runs)&&snapshot.total_count===runs.length&&runs.length<100
    &&new Set(runs.map(r=>r.id)).size===runs.length,'incomplete_runs');
  const gates=REQUIRED.filter(([file,event])=>event==='workflow_run'&&file!==ACTIVATION.file);
  const permitted=new Map(gates.map(([file,event,name])=>[PREFIX+file,name]));
  const currentTitle='deploy-proof:v1:'+c.deploy+':1';
  const foreign=runs.filter(r=>r.event==='workflow_run'&&permitted.has(r.path)
    &&typeof r.display_title==='string'&&r.display_title!==currentTitle);
  if(!foreign.length)return snapshot;
  const titles=new Set(foreign.map(r=>r.display_title));
  requireValue(titles.size===1,'ambiguous_previous_wave');
  const matched=/^deploy-proof:v1:([1-9][0-9]*):1$/.exec([...titles][0]);
  const oldId=matched?Number(matched[1]):NaN;
  requireValue(id(oldId)&&oldId!==c.deploy,'untrusted_previous_wave');
  requireValue(foreign.length===gates.length
    &&new Set(foreign.map(r=>r.path)).size===gates.length,'incomplete_previous_wave');
  // An old failed deploy has two more zero-step children: the skipped closer
  // and an activation bound to its skipped monitor. Require both exact origins.
  const oldTitle=[...titles][0];
  const oldMonitor=foreign.find(r=>r.path===PREFIX+'modeled-conversion-monitor.yml');
  requireValue(id(oldMonitor?.id),'incomplete_previous_wave');
  const oldCloser=runs.filter(r=>r.path===CLOSER&&r.event==='workflow_run'
    &&r.display_title===oldTitle);
  const oldActivationTitle='monitor-proof:v1:'+oldMonitor.id+':1';
  const oldActivation=runs.filter(r=>r.path===PREFIX+ACTIVATION.file&&r.event==='workflow_run'
    &&r.display_title===oldActivationTitle);
  requireValue(oldCloser.length===1,'incomplete_previous_closer');
  requireValue(oldActivation.length===1,'incomplete_previous_activation');
  const currentDeploy=runs.filter(r=>r.path===PREFIX+'deploy.yml'&&r.event==='push');
  requireValue(currentDeploy.length===1,'ambiguous_run');
  validRun(currentDeploy[0],c,PREFIX+'deploy.yml','push','Deploy production');
  requireValue(currentDeploy[0].id===c.deploy&&currentDeploy[0].status==='completed'
    &&currentDeploy[0].conclusion==='success','current_deploy_changed');
  const old=await get('/actions/runs/'+oldId);
  requireValue(old?.id===oldId&&old.path===PREFIX+'deploy.yml'&&old.name==='Deploy production'
    &&old.event==='push'&&old.head_branch==='main'
    &&old.head_repository?.full_name===REPOSITORY&&old.run_attempt===1
    &&sha(old.head_sha)&&old.head_sha!==c.sha&&old.head_commit?.id===old.head_sha
    &&old.status==='completed'&&old.conclusion==='failure'
    &&stamp(old.created_at)&&stamp(old.updated_at)
    &&Date.parse(old.created_at)<Date.parse(currentDeploy[0].created_at)
    &&Date.parse(old.updated_at)>=Date.parse(old.created_at),'untrusted_previous_deploy');
  const relation=await get('/compare/'+old.head_sha+'...'+c.sha);
  requireValue(relation?.status==='ahead'&&relation.merge_base_commit?.sha===old.head_sha
    &&Number.isSafeInteger(relation.ahead_by)&&relation.ahead_by>0
    &&relation.behind_by===0,'previous_deploy_not_ancestor');
  const parentJobs=await get('/actions/runs/'+oldId+'/attempts/1/jobs?per_page=100');
  const jobNames=['verify-syntax','verify-inventory','verify / application',
    'verify / diagnostics','deploy','verify'];
  requireValue(Array.isArray(parentJobs?.jobs)&&parentJobs.total_count===jobNames.length
    &&parentJobs.jobs.length===jobNames.length
    &&new Set(parentJobs.jobs.map(j=>j.name)).size===jobNames.length
    &&jobNames.every(name=>parentJobs.jobs.some(j=>j.name===name)),'previous_deploy_jobs_incomplete');
  for(const job of parentJobs.jobs) {
    requireValue(id(job.id)&&job.run_id===oldId&&job.run_attempt===1
      &&job.head_sha===old.head_sha&&job.status==='completed'
      &&job.conclusion===(job.name==='verify'?'failure':'success'),'previous_deploy_jobs_untrusted');
  }
  const verification=parentJobs.jobs.find(j=>j.name==='verify');
  const steps=verification.steps;
  const denied=['Prepare canonical SSH private key','Verify installed production checks',
    'Download exact installed diagnostic snapshot','Publish verification stage status',
    'Remove acknowledged diagnostic snapshot'];
  requireValue(Array.isArray(steps)
    &&steps.some(s=>s.name==='Admit only unfinished verification without installation'
      &&s.conclusion==='failure')
    &&denied.every(name=>steps.some(s=>s.name===name&&s.conclusion==='skipped'))
    &&steps.filter(s=>s.conclusion==='failure').every(s=>
      ['Admit only unfinished verification without installation',
        'Require complete installed verification'].includes(s.name)),
    'previous_verification_executed');
  const expectedJobs=new Map([
    ['max-tls-preflight.yml',['strict-tls-preflight']],
    ['max-production-health.yml',['inspect']],
    ['telegram-production-health.yml',['inspect']],
    ['publish-conversation-diagnostics.yml',['publish']],
    ['live-session-diagnostics.yml',['publish']],
    ['tour-selection-host.yml',['host','independent-editor']],
    ['modeled-conversion-monitor.yml',['monitor']]
  ]);
  const ignored=new Set();
  for(const child of foreign) {
    validRun(child,c,child.path,'workflow_run',permitted.get(child.path),titles.values().next().value);
    requireValue(child.status==='completed'&&child.conclusion==='skipped'
      &&child.head_commit?.id===c.sha&&stamp(child.created_at)
      &&Date.parse(child.created_at)>=Date.parse(old.updated_at),'previous_wave_executed');
    const file=child.path.slice(PREFIX.length),names=expectedJobs.get(file);
    requireValue(Array.isArray(names),'unclassified_gate');
    const receipt=await get('/actions/runs/'+child.id+'/attempts/1/jobs?per_page=100');
    requireValue(Array.isArray(receipt?.jobs)&&receipt.total_count===names.length
      &&receipt.jobs.length===names.length
      &&new Set(receipt.jobs.map(j=>j.name)).size===names.length
      &&names.every(name=>receipt.jobs.some(j=>j.name===name)),
      'previous_wave_jobs_incomplete');
    requireValue(receipt.jobs.every(j=>id(j.id)&&j.run_id===child.id&&j.run_attempt===1
      &&j.head_sha===c.sha&&j.status==='completed'&&j.conclusion==='skipped'
      &&Array.isArray(j.steps)&&j.steps.length===0),'previous_wave_executed');
    ignored.add(child.id);
  }
  // Never discard the older closer or activation without their own native
  // completed/skipped jobs proving no step ran and no protected mutation began.
  const additional=[
    {run:oldCloser[0],path:CLOSER,origin:oldTitle,name:'Configure AnyTour modeled value goal',
      names:['configure','release-slot','release-slot-recovery'],
      kind:'previous_closer',parentTime:Date.parse(old.updated_at)},
    {run:oldActivation[0],path:PREFIX+ACTIVATION.file,origin:oldActivationTitle,
      name:ACTIVATION.name,names:['activate'],
      kind:'previous_activation',parentTime:Date.parse(oldMonitor.updated_at)}
  ];
  for(const proof of additional){
    validRun(proof.run,c,proof.path,'workflow_run',proof.name,proof.origin);
    requireValue(proof.run.status==='completed'&&proof.run.conclusion==='skipped'
      &&proof.run.head_commit?.id===c.sha&&Number.isFinite(proof.parentTime)
      &&Date.parse(proof.run.created_at)>=proof.parentTime,proof.kind+'_executed');
    const receipt=await get('/actions/runs/'+proof.run.id+'/attempts/1/jobs?per_page=100');
    requireValue(Array.isArray(receipt?.jobs)&&receipt.total_count===proof.names.length
      &&receipt.jobs.length===proof.names.length
      &&new Set(receipt.jobs.map(j=>j.name)).size===proof.names.length
      &&proof.names.every(name=>receipt.jobs.some(j=>j.name===name)),
      proof.kind+'_jobs_incomplete');
    requireValue(receipt.jobs.every(j=>id(j.id)&&j.run_id===proof.run.id&&j.run_attempt===1
      &&j.head_sha===c.sha&&j.status==='completed'&&j.conclusion==='skipped'
      &&Array.isArray(j.steps)&&j.steps.length===0),proof.kind+'_executed');
    ignored.add(proof.run.id);
  }
  const selected=runs.filter(r=>!ignored.has(r.id));
  return {...snapshot,total_count:selected.length,workflow_runs:selected};
}

function recordState(record, b) {
  requireValue(record?.id === b.comment_id && record.user?.id === b.owner_id
    && record.issue_url === 'https://api.github.com/repos/' + REPOSITORY + '/issues/1122'
    && ['OWNER', 'MEMBER', 'COLLABORATOR'].includes(record.author_association)
    && stamp(record.updated_at), 'foreign_record');
  if (record.body === b.released) return 'released';
  requireValue(record.body === b.active && record.updated_at === b.updated_at, 'record_changed');
  return 'active';
}
function verifyTelemetry(deploy, ops, c) {
  const stages = ['provenance', 'key', 'bundle', 'sync', 'migration', 'max_webhook',
    'metrika_cron', 'smoke', 'diagnostics'];
  requireValue(deploy?.sha === c.sha && String(deploy.run_id) === String(c.deploy)
    && stages.every(key => deploy[key] === 'success'), 'installation_unconfirmed');
  if(c.recovery)requireValue(deploy.schema===2&&deploy.install_attempt===1&&deploy.install_checks==='success'&&
    deploy.smoke_attempt===c.recovery.smokeAttempt&&deploy.diagnostics_attempt===c.recovery.diagnosticsAttempt,'recovery_telemetry_unconfirmed');
  requireValue(ops?.sha === c.sha && ['migration', 'snapshot', 'live_sessions',
    'daily_sessions', 'yesterday_sessions', 'architecture_inventory', 'website_smoke', 'health']
    .every(key => ops[key] === 'success'), 'diagnostics_unconfirmed');
}
function verifyConfigure(jobs, c) {
  requireValue(Array.isArray(jobs?.jobs) && jobs.total_count === jobs.jobs.length
    && jobs.jobs.length < 100, 'incomplete_jobs');
  const matches = jobs.jobs.filter(j => j.name === 'configure');
  requireValue(matches.length === 1 && matches[0].run_id === c.run
    && matches[0].head_sha === c.sha && matches[0].status === 'completed'
    && matches[0].conclusion === c.configure, 'configuration_unconfirmed');
}
function verifyActivation(jobs, run, c, monitorId = null) {
  validRun(run, c, PREFIX + ACTIVATION.file, 'workflow_run', ACTIVATION.name,
    id(monitorId) ? 'monitor-proof:v1:' + monitorId + ':1' : null);
  requireValue(typeof c.activation === 'boolean' && run.status === 'completed'
    && (c.activation ? run.conclusion === 'success' : ['success', 'skipped'].includes(run.conclusion)),
    'activation_unconfirmed');
  requireValue(Array.isArray(jobs?.jobs) && jobs.total_count === jobs.jobs.length
    && jobs.jobs.length === 1, 'incomplete_activation_jobs');
  const job = jobs.jobs[0];
  requireValue(job.name === 'activate' && job.run_id === run.id && job.head_sha === c.sha
    && job.status === 'completed' && job.conclusion === (c.activation ? 'success' : 'skipped'),
    'activation_unconfirmed');
}
// Rehearsal only. Keep Deploy's real source lanes and dependencies. A new
// receipt would have to be bound *after* the switch in deploy, before verify
// collects the proof. Neither binding is present in today's installed workflow.
const SWITCH_BINDING='Bind the Manager3 switch receipt — ';
const UI_BINDING='Bind the Manager3 interface proof — ';
const UI_COLLECT='Collect the Manager3 interface proof';
const RESTORE_REQUEST='Bind Manager3 restore request - ';
const RESTORE_SIGNATURE='Bind Manager3 restore signature - ';
function interfaceJobSteps(job,required,skipped,post,pendingBindings=null) {
  const steps=job.steps;
  requireValue(Array.isArray(steps)&&steps.length>0&&steps.length<100
    &&steps.every(s=>typeof s.name==='string'&&id(s.number))
    &&new Set(steps.map(s=>s.name)).size===steps.length
    &&new Set(steps.map(s=>s.number)).size===steps.length,'interface_steps_ambiguous');
  const ordered=[...steps].sort((a,b)=>a.number-b.number);
  const current=ordered.findIndex(s=>s.name===UI_COLLECT);
  if(pendingBindings){
    const active=ordered[current],future=ordered.slice(current+1);
    requireValue(active?.status==='in_progress'&&active.conclusion===null
      &&release.stamp(active.started_at)&&active.completed_at===null
      &&pendingBindings.every((name,i)=>future[i]?.name===name&&future[i].number===future[0].number+i)
      &&future[pendingBindings.length]?.name==='Require complete installed verification'
      &&future.every(s=>['pending','queued'].includes(s.status)&&s.conclusion===null
        &&s.started_at===null&&s.completed_at===null
        &&[...pendingBindings,'Require complete installed verification',post,'Complete job'].includes(s.name)),
      'interface_producer_inactive');
  }
  const done=pendingBindings?ordered.slice(0,current):ordered;
  const expected=['Set up job',...required];
  if(!pendingBindings)expected.push(post,'Complete job');
  onlyMetadataSteps({steps:done},new Set(expected),expected);
  for(const name of skipped)requireValue(stepResult({steps:done},name)==='skipped','interface_skip_missing');
  const successful=done.filter(s=>s.conclusion==='success');
  requireValue(release.same(successful.map(s=>s.name),expected)&&done[0].name==='Set up job'
    &&(pendingBindings||(done.at(-2).name===post&&done.at(-1).name==='Complete job')),'interface_step_order');
  let previous=job.started_at;
  for(const s of done){
    // A skipped step can carry equal timestamps. It never proves execution.
    if(s.conclusion==='skipped'&&s.started_at===null&&s.completed_at===null)continue;
    requireValue(release.stamp(s.started_at)&&release.stamp(s.completed_at)
      &&previous<=s.started_at&&s.started_at<=s.completed_at
      &&s.completed_at<=(pendingBindings?ordered[current].started_at:job.completed_at),'interface_step_order');
    previous=s.completed_at;
  }
}

async function verifyInterfaceJobs(get,c,parent,{proof,producing=false,readVerification},children=[]) {
  const {receiptBinding,activationStep,upload,confirm}=require('./manager3_ui_proof');
  const jobs=release.boundedList(await get('/actions/runs/'+c.deploy+'/attempts/1/jobs?per_page=100'),
    'jobs','incomplete_interface_jobs');
  const names=[...INSTALL_JOBS,'verify'];
  const byName=new Map(jobs.map(j=>[j.name,j]));
  requireValue(release.stamp(parent.created_at)&&release.stamp(parent.run_started_at)
    &&parent.created_at<=parent.run_started_at
    &&jobs.length===names.length&&names.every(name=>byName.has(name))
    &&jobs.every(j=>id(j.id)&&j.run_id===c.deploy&&j.run_attempt===1&&j.head_sha===c.sha
      &&release.stamp(j.started_at)&&parent.run_started_at<=j.started_at
      &&(producing&&j.name==='verify'?j.status==='in_progress'&&j.conclusion===null&&j.completed_at===null:
        j.status==='completed'&&j.conclusion==='success'&&release.stamp(j.completed_at)
        &&j.started_at<=j.completed_at)),'interface_job_unconfirmed');
  const syntax=byName.get('verify-syntax'),deploy=byName.get('deploy'),verify=byName.get('verify');
  const lanes=['verify-inventory','verify / diagnostics','verify / application'];
  requireValue(lanes.every(name=>syntax.completed_at<=byName.get(name).started_at
      &&byName.get(name).completed_at<=deploy.started_at)
    &&deploy.completed_at<=verify.started_at
    &&(producing||(release.stamp(parent.updated_at)&&verify.completed_at<=parent.updated_at))
    &&children.every(r=>release.stamp(r.created_at)&&verify.completed_at<=r.created_at),'interface_job_order');
  const setup=['Checkout exact verification SHA','Setup PHP'];
  for(const name of ['verify-syntax',...lanes]){
    const checks=name==='verify-syntax'?['PHP syntax check','Select bounded production verification profile']:
      [name==='verify-inventory'?'Run assigned architecture checks':'Run every required group in this lane'];
    interfaceJobSteps(byName.get(name),[...setup,...checks],[],'Post '+setup[0]);
  }
  const bound=(job,prefix,digest)=>{
    const rows=job.steps?.filter(s=>typeof s.name==='string'&&s.name.startsWith(prefix));
    requireValue(rows?.length===1&&rows[0].name===prefix+digest&&rows[0].conclusion==='success',
      'interface_publication_mismatch');
    return rows[0].name;
  };
  interfaceJobSteps(deploy,['Require the complete deployment verification','Checkout exact deployment SHA',
    'Verify deployment SHA is current main','Resolve original accepted installation and complete release intent',
    'Prepare canonical SSH private key','Select installation or prove the unchanged application without mutation',
    activationStep,upload,confirm,bound(deploy,SWITCH_BINDING,receiptBinding(proof,deploy)),
    'Fail failed installation'],
    ['Build exact deployment bundle','Sync canonical production checkout',
      'Apply database migrations and fence the old hotel contour','Reconcile canonical MAX webhook ownership',
      'Ensure Metrika offline uploader cron','Apply profile and retain exact diagnostic snapshot'],
    'Post Checkout exact deployment SHA');
  const required=['Checkout exact installed verification SHA'];
  const restoring=proof.kind==='manager3_restore';
  const bindings=restoring?[RESTORE_REQUEST,RESTORE_SIGNATURE]:[UI_BINDING];
  if(!producing){
    required.push(UI_COLLECT);
    if(restoring){
      const [request,signature]=bindings.map(prefix=>verify.steps?.find(s=>
        typeof s.name==='string'&&s.name.startsWith(prefix)));
      requireValue(typeof readVerification==='function'&&request&&signature
        &&signature.number===request.number+1,'interface_publication_mismatch');
      const values=readVerification(verify.id,request.name.slice(RESTORE_REQUEST.length),
        signature.name.slice(RESTORE_SIGNATURE.length));
      required.push(bound(verify,RESTORE_REQUEST,values.request),bound(verify,RESTORE_SIGNATURE,values.signature));
    }else required.push(bound(verify,UI_BINDING,release.digest(proof)));
    required.push('Require complete installed verification');
  }
  interfaceJobSteps(verify,required,['Admit only unfinished verification without installation',
    'Publish the proven unchanged result without installed stages','Prepare canonical SSH private key',
    VERIFY_STEPS.check,VERIFY_STEPS.download,VERIFY_STEPS.status,
    'Reuse the exact status when only its publication proof failed',release.PENDING_BINDING_STEP,VERIFY_STEPS.cleanup],
    'Post Checkout exact installed verification SHA',producing?bindings:null);
  return names.map(name=>{
    const {id,started_at,completed_at,steps}=byName.get(name);
    return {id,name,started_at,completed_at,steps};
  });
}

function directInterfaceChild(r){
  if(r.event!=='workflow_run')return false;
  requireValue(typeof r.path==='string'&&r.path.startsWith(PREFIX),'interface_origin');
  return r.path===CLOSER||NOOP_JOBS.has(r.path.slice(PREFIX.length));
}

function completedInterfaceJobs(get,c,parent,proof,runs,readVerification){
  requireValue(release.object(proof),'interface_proof_missing');
  const children=runs.filter(directInterfaceChild);
  return verifyInterfaceJobs(get,c,parent,{proof,readVerification},children);
}

// Called only by the synthetic verify step. It cannot wait for itself, a
// workflow_run consumer, a terminal, or the publication it is about to bind.
async function verifyInterfaceProducer(api,env,event,pin,proof){
  const c=await release.sourceContext(env,event,api,release.DEPLOY);
  requireValue(c.event==='push'&&c.attempt===1&&c.job==='verify'&&event.forced===false
    &&event.ref==='refs/heads/main'&&event.before===pin.base&&event.after===pin.merge&&c.sha===pin.merge
    &&c.id===pin.run_id,'interface_producer_context');
  const get=path=>api('GET',release.API_ROOT+path);
  const rows=release.boundedList(await get('/actions/runs?head_sha='+c.sha+'&per_page=100'),
    'workflow_runs','incomplete_runs');
  const deployments=rows.filter(r=>r.path===release.DEPLOY);
  requireValue(deployments.length===1&&deployments[0].id===c.run.id
    &&!rows.some(r=>directInterfaceChild(r)
      ||(r.event==='workflow_run'&&r.display_title==='deploy-proof:v1:'+c.id+':1')),'interface_origin');
  const [parent]=deployments;
  validRun(parent,c,release.DEPLOY,'push','Deploy production');
  requireValue(parent.status==='in_progress'&&parent.conclusion===null&&parent.created_at===c.run.created_at
    &&parent.head_commit?.id===pin.merge&&release.same(parent.head_commit,c.run.head_commit)
    &&typeof parent.head_commit.message==='string'&&!parent.head_commit.message.includes(ACTIVATION.marker),
    'interface_origin');
  const jobs=await verifyInterfaceJobs(get,{sha:c.sha,deploy:parent.id},parent,{proof,producing:true});
  await requireInterfaceBinding(api,pin,parent.created_at);
  return {jobs,created_at:parent.created_at};
}

function verifyInterfaceTerminal(jobs,c,bindingName=null) {
  const rows=release.boundedList(jobs,'jobs','incomplete_interface_closer');
  const pending=bindingName===null;
  // A skipped configuration or recovery job is not evidence of a second
  // successful publisher. Reject any step in either skipped job.
  const names=new Set(rows.map(j=>j.name));
  requireValue(names.size===rows.length&&names.has('configure')&&names.has('release-slot')
    &&rows.every(j=>j.run_id===c.run&&j.run_attempt===1&&j.head_sha===c.sha&&Array.isArray(j.steps)
      &&(j.name==='release-slot'||(['configure','release-slot-recovery'].includes(j.name)
        &&j.status==='completed'&&j.conclusion==='skipped'&&j.steps.length===0))),
    'interface_terminal_jobs');
  const job=rows.find(j=>j.name==='release-slot');
  const binding=pending?release.TERMINAL_BINDING_STEP:bindingName;
  const checkout='Checkout exact installed release tools without persisted credentials';
  const allowed=new Set(['Set up job',checkout,'Prepare the exact release proof before terminal publication',
    binding,release.TERMINAL_STEP,'Post '+checkout,'Complete job']);
  requireValue(job.status===(pending?'in_progress':'completed')&&job.conclusion===(pending?null:'success')
    &&job.steps.every(s=>typeof s.name==='string'&&id(s.number))
    &&new Set(job.steps.map(s=>s.name)).size===job.steps.length
    &&new Set(job.steps.map(s=>s.number)).size===job.steps.length,'interface_terminal_ambiguous');
  for(const name of [binding,release.TERMINAL_STEP]){
    const step=job.steps.find(s=>s.name===name);
    requireValue(step&&(!pending||(step.conclusion===null&&['queued','pending'].includes(step.status))),
      'interface_terminal_started');
  }
  requireValue(job.steps.every(s=>allowed.has(s.name)),'interface_terminal_ambiguous');
  if(!pending)onlyMetadataSteps(job,allowed,[binding,release.TERMINAL_STEP]);
}

// Pure rehearsal format. No CLI, production writer or admission accepts this
// schema. In particular there is no new "performed" stage for the original APP.
function interfaceTerminalRecord(preview) {
  const {installation,interface:p,closer_run_id:run,binding:b,gates}=preview;
  const {publisher:pin,core}=p;
  const hash=value=>require('node:crypto').createHash('sha256').update(value).digest('hex');
  const assets=['manager3.css','reader.css','manager3.js','reader.js'];
  const hex=v=>typeof v==='string'&&/^[a-f0-9]{64}$/.test(v);
  requireValue(release.same(installation,release.installationReceipt(installation))
    &&release.keys(p,['kind','phase','baseline_eligible','repository_sha','application_sha','core',
      'publisher','run_id','operation','switch_digest','assets','transfer'])
    &&release.keys(p.transfer,['job_id','artifact_id','zip_sha256','created_at'])
    &&id(p.transfer.job_id)&&id(p.transfer.artifact_id)&&hex(p.transfer.zip_sha256)&&release.stamp(p.transfer.created_at)
    &&release.keys(pin,['pr','merge','base','source','version','comment_id','owner_id','updated_at'])
    &&release.keys(core,['commit','blob','record_digest'])&&sha(core.commit)&&sha(core.blob)&&hex(core.record_digest)
    &&p.kind==='manager3_interface'&&p.phase==='pending_closure'&&p.baseline_eligible===false
    &&p.repository_sha===pin.merge&&sha(pin.merge)&&p.application_sha===pin.base&&pin.base===installation.sha
    &&pin.base!==pin.merge&&sha(pin.source)&&typeof pin.version==='string'
    &&/^[a-f0-9]{64}-[a-f0-9]{64}$/.test(pin.version)&&pin.version.endsWith('-'+hash(pin.base))
    &&p.operation===hash(pin.merge+'/activate')&&release.keys(p.assets,assets)&&assets.every(k=>hex(p.assets[k]))
    &&p.switch_digest===release.digest(interfaceActivation(p))
    &&[run,p.run_id].every(v=>typeof v==='string'&&release.positive(v))
    &&new Set([installation.run_id,p.run_id,run]).size===3,'invalid_interface_proof');
  requireValue(id(pin.pr)&&id(pin.owner_id)&&id(pin.comment_id)&&stamp(pin.updated_at)
    &&release.same(b,bindingSnapshot({...pin,head_sha:pin.source}))
    &&Array.isArray(gates)&&gates.length===REQUIRED.length
    &&gates.every((g,i)=>release.keys(g,['path','run_id','run_attempt','head_sha','conclusion'])
      &&g.path===PREFIX+REQUIRED[i][0]&&g.head_sha===pin.merge&&g.run_attempt===1
      &&typeof g.run_id==='string'&&release.positive(g.run_id)
      &&(g.conclusion==='success'||(g.path===PREFIX+ACTIVATION.file&&g.conclusion==='skipped')))
    &&new Set(gates.map(g=>g.run_id)).size===gates.length&&gates[0].run_id===p.run_id
    &&preview.kind===p.kind&&preview.phase===p.phase&&preview.application_sha===pin.base
    &&preview.repository_sha===pin.merge&&preview.baseline_eligible===false
    &&preview.ready===false&&preview.perform_actions===false,'invalid_interface_proposal');
  return release.clone({...installation,repository_release:{
    schema:'anytour.manager3-interface.rehearsal.v1',kind:p.kind,phase:'pending_terminal',
    application_sha:pin.base,repository_sha:pin.merge,baseline_eligible:false,interface:p,
    release:{run_id:p.run_id,run_attempt:1,event:'push'},
    closure:{run_id:run,run_attempt:1,job:'release-slot',terminal_step:release.TERMINAL_STEP,binding:b,gates}}});
}
function interfaceActivation(p) {
  return {schema:'anytour.manager3-ui-switch.v1',action:'activate',operation:p.operation,
    application_sha:p.application_sha,repository_sha:p.repository_sha,source:p.publisher.source,
    version:p.publisher.version,assets:p.assets};
}
async function verifyInterfaceWave(api,r,terminalJobs,bindingName) {
  const get=path=>api('GET',release.API_ROOT+path);
  const c={sha:r.repository_sha,deploy:Number(r.release.run_id),run:Number(r.closure.run_id),
    activation:false,configure:'skipped',closedInterface:true};
  const snapshot=await selectReleaseRuns(await get('/actions/runs?head_sha='+c.sha+'&per_page=100'),c,get);
  requireValue(!snapshot.waiting&&gateState(snapshot.runs,c)==='ready'
    &&release.same(r.closure.gates,gateReferences(snapshot.runs)),'gates_changed');
  const rows=snapshot.runs.workflow_runs;
  const parent=rows.find(x=>x.id===c.deploy);
  requireValue(parent.head_commit?.id===c.sha&&typeof parent.head_commit.message==='string'
    &&!parent.head_commit.message.includes(ACTIVATION.marker),'interface_intent_changed');
  const activation=rows.find(x=>x.path===PREFIX+ACTIVATION.file&&x.event==='workflow_run');
  const monitor=rows.find(x=>x.path===PREFIX+'modeled-conversion-monitor.yml'&&x.event==='workflow_run');
  verifyActivation(await get('/actions/runs/'+activation.id+'/attempts/1/jobs?per_page=100'),activation,c,monitor.id);
  verifyInterfaceTerminal(terminalJobs,c,bindingName);
  await completedInterfaceJobs(get,c,parent,r.interface,rows);
  await verifyMetadataConsumers(api,snapshot.runs,c);
}

function verifyInterfaceBinding(pin,pr,b,createdAt) {
  requireValue(b&&pin.pr===b.pr&&pin.comment_id===b.comment_id&&pin.owner_id===b.owner_id
    &&pin.updated_at===b.updated_at&&pin.source===b.head_sha
    &&stamp(pr.merged_at)&&b.updated_at<=pr.merged_at&&pr.merged_at<=createdAt,'interface_binding_changed');
}

// Recheck the raw marker on the final read. A parsed binding alone loses
// duplicate JSON keys and does not account for other marker versions.
async function requireInterfaceBinding(api,pin,createdAt) {
  const pr=await release.currentMergedPull(api,pin.merge);
  const b=binding(pr,pin.merge);
  verifyInterfaceBinding(pin,pr,b,createdAt);
  const record=await api('GET',release.API_ROOT+'/issues/comments/'+b.comment_id);
  require('./manager3_ui_publisher').checkBinding(pin,pr,record);
  return b;
}

async function closeRelease({ env, event, api, sleep, now = Date.now, prepare = false, proofFile = null, manager3 = null }) {
  const c = context(env, event);
  if(manager3!==null){
    requireValue(prepare===true&&proofFile===null&&env.PREPARED_RECORD_DIGEST===undefined
      &&env.GITHUB_JOB==='release-slot'&&!c.deployAttempt&&!c.activation&&c.configure==='skipped',
      'interface_preview_only');
    const inputs={...manager3};
    if(inputs.restore){
      const {authority,...expected}=inputs.restore;
      inputs.restore={authority,...release.clone(expected)};
    }
    await release.sourceContext(env,event,api,release.CLOSER);
    const receipts=require('./manager3_ui_proof');
    manager3=Object.hasOwn(inputs,'restore')
      ? await receipts.receiveRestoreReceipt(api,event.workflow_run,inputs,c.run)
      : await receipts.receiveReceipt(api,event.workflow_run,inputs);
  }
  const endpoint = path => '/repos/' + REPOSITORY + path;
  const get = path => api('GET', endpoint(path));
  const main = async () => {
    requireValue((await get('/git/ref/heads/main'))?.object?.sha === c.sha, 'main_changed');
  };
  await main();
  if(c.deployAttempt===2)c.recovery=await readRecovery(get,c);
  const snapshot=async()=>selectReleaseRuns(await get('/actions/runs?head_sha='+c.sha+'&per_page=100'),c,get);
  const pulls = await get('/commits/' + c.sha + '/pulls?per_page=100');
  requireValue(Array.isArray(pulls) && pulls.length < 100, 'incomplete_pulls');
  const merged = pulls.filter(p => p.merge_commit_sha === c.sha && p.state === 'closed');
  requireValue(merged.length === 1, 'ambiguous_pull');
  const pr = await get('/pulls/' + merged[0].number);
  const before = await api('GET', endpoint('/contents/deploy_status.json?ref=diagnostics'), undefined, true);
  if(!prepare&&env.PREPARED_RECORD_DIGEST!==undefined){
    requireValue(/^[0-9a-f]{64}$/.test(env.PREPARED_RECORD_DIGEST)
      &&before?.repository_release?.phase==='pending_terminal'
      &&before.repository_release.closure?.run_id===String(c.run)
      &&release.digest(before)===env.PREPARED_RECORD_DIGEST,'prepared_result_changed');
  }
  const terminalPrepared=before?.repository_release?.repository_sha===c.sha
    &&before.repository_release.phase==='pending_terminal';
  let b = binding(pr, c.sha);
  if(manager3)verifyInterfaceBinding(manager3.pin,pr,terminalPrepared?null:b,event.workflow_run.created_at);
  if (!b) {requireValue(!terminalPrepared,'prepared_binding_removed');return 'not_opted_in';}
  const recordPath = '/issues/comments/' + b.comment_id;
  // An unchanged terminal has its own honest text. Read the typed result before
  // interpreting a pre-existing terminal, never translate it into an installation.
  if(before?.repository_release?.repository_sha===c.sha&&before.repository_release.kind==='application_unchanged')
    b={...b,released:release.terminalBody('application_unchanged',b.pr)};
  if (recordState(await get(recordPath), b) === 'released') {
    requireValue(!terminalPrepared&&!manager3,'prepared_terminal_already_released');return 'already_released';
  }
  const deadline = now() + 18 * 60 * 1000;
  let initialGates,initialRuns,initialJobs;
  while (true) {
    await main();
    const observed = await snapshot();
    const pending = [];
    const state = gateState(observed.runs, c, pending);
    if (state === 'ready' && !observed.waiting) {
      if(manager3){initialGates=gateReferences(observed.runs);initialRuns=observed.runs.workflow_runs;}
      break;
    }
    if (now() >= deadline) throw new Refusal('gate_deadline', [...pending, ...observed.pending]);
    await sleep(Math.min(20000, deadline - now()));
  }
  const closerJobs=()=>get('/actions/runs/'+c.run+'/attempts/1/jobs?per_page=100');
  const jobs=await closerJobs();
  verifyConfigure(jobs,c);
  // Read the existing exact installation evidence. Only the opt-in,
  // read-only interface preview also checks the current static responses.
  const deploy = await api('GET', endpoint('/contents/deploy_status.json?ref=diagnostics'), undefined, true);
  const ops = await api('GET', endpoint('/contents/ops_status.json?ref=diagnostics'), undefined, true);
  if(!prepare&&env.PREPARED_RECORD_DIGEST!==undefined)
    requireValue(release.digest(deploy)===env.PREPARED_RECORD_DIGEST&&deploy?.repository_release?.phase==='pending_terminal',
      'prepared_result_changed');
  let typed=null;
  let originalCore=null;
  if(manager3){
    verifyInterfaceTerminal(jobs,c);
    originalCore=await release.readRecord(api);
    requireValue(release.same(before,deploy)&&release.same(originalCore.record,deploy)
      &&ops?.sha===manager3.pin.base,'interface_CORE_changed');
    initialJobs=await completedInterfaceJobs(get,c,event.workflow_run,manager3.proof,initialRuns,manager3.readVerification);
  }else if(deploy?.repository_release){
    requireValue(prepare||(/^[0-9a-f]{64}$/.test(env.PREPARED_RECORD_DIGEST||'')
      &&release.digest(deploy)===env.PREPARED_RECORD_DIGEST),'prepared_result_changed');
    typed=await release.readRecord(api);
    requireValue(release.same(typed.record,deploy),'deployment_result_changed');
    const r=release.validateRelease(deploy).release;
    requireValue(r.repository_sha===c.sha&&r.release.run_id===String(c.deploy)
      &&(r.kind==='installed'||(!c.recovery&&c.deployAttempt!==2)),'deployment_result_mismatch');
    if(r.kind==='application_unchanged'){
      requireValue(c.configure==='skipped'&&!c.activation,'unchanged_intent_executed');
      await release.verifyUnchanged(api,typed);
    }else{
      verifyTelemetry(deploy,ops,c);
      await release.authenticatePublication(api,typed);
    }
  }else{
    requireValue(!prepare,'typed_release_result_missing');verifyTelemetry(deploy, ops, c);
  }
  // Fresh admission to update this one record, never another owner's slot.
  let current = binding(await get('/pulls/' + b.pr), c.sha);
  if(current&&typed?.record.repository_release.kind==='application_unchanged')
    current={...current,released:release.terminalBody('application_unchanged',current.pr)};
  requireValue(JSON.stringify(current) === JSON.stringify(b), 'binding_changed');
  await main();
  if(c.recovery)c.recovery=await readRecovery(get,c);
  const finalSnapshot = await snapshot();
  const finalRuns = finalSnapshot.runs;
  requireValue(gateState(finalRuns, c) === 'ready' && !finalSnapshot.waiting, 'gates_changed');
  const activation = finalRuns.workflow_runs.find(r => r.path === PREFIX + ACTIVATION.file
    && r.event === 'workflow_run');
  verifyActivation(await get('/actions/runs/' + activation.id + '/attempts/1/jobs?per_page=100'), activation, c,
    finalRuns.workflow_runs.find(r => r.path === PREFIX + 'modeled-conversion-monitor.yml' && r.event === 'workflow_run')?.id);
  if(manager3){
    await verifyMetadataConsumers(api,finalRuns,c);
    const preview=manager3.inspect ? await manager3.inspect(c,originalCore)
      : await release.resolveManager3Interface(api,c,originalCore,manager3);
    const finalJobs=await completedInterfaceJobs(get,c,event.workflow_run,manager3.proof,finalRuns.workflow_runs,manager3.readVerification);
    requireValue(release.same(initialJobs,finalJobs),'interface_jobs_changed');
    const closing=await closerJobs();
    verifyConfigure(closing,c);
    verifyInterfaceTerminal(closing,c);
    const latest=await snapshot();
    const gates=gateReferences(finalRuns);
    requireValue(!latest.waiting&&gateState(latest.runs,c)==='ready'
      &&release.same(gates,initialGates)&&release.same(gates,gateReferences(latest.runs)),'gates_changed');
    requireValue(release.same(await release.readRecord(api),originalCore),'interface_CORE_changed');
    // A restore or revocation during the Jobs reads invalidates the proof
    // even though immutable asset URLs can still return exactly the same bytes.
    if(manager3.confirmLive){
      preview.terminal_attestation=await manager3.confirmLive();
      const signedJobs=await completedInterfaceJobs(get,c,event.workflow_run,manager3.proof,
        latest.runs.workflow_runs,manager3.readVerification);
      requireValue(release.same(initialJobs,signedJobs),'interface_jobs_changed');
    }else await release.observeManager3Interface(manager3);
    requireValue(release.same(await release.readRecord(api),originalCore),'interface_CORE_changed');
    await main();
    const fresh=await requireInterfaceBinding(api,manager3.pin,event.workflow_run.created_at);
    requireValue(release.same(fresh,b),'binding_changed');
    return {...preview,binding:bindingSnapshot(b),gates,closer_run_id:String(c.run)};
  }
  if (recordState(await get(recordPath), b) === 'released') {
    requireValue(!typed,'prepared_terminal_already_released');return 'already_released';
  }
  if(typed){
    if(typed.record.repository_release.kind==='application_unchanged')await verifyUnchangedJobs(api,finalRuns,c);
    if(prepare){
      requireValue(typed.record.repository_release.phase==='pending_closure','terminal_already_prepared');
      const prepared=await prepareRecord(api,typed,c,b,finalRuns);
      // Every fail-capable publication is before the only terminal mutation.
      // A competing diagnostics writer is a conflict, not a blind rebase/retry.
      const location=await publishDiagnostics(api,prepared,typed);
      const proof=release.publicationProof(prepared,location,String(c.run),1);
      if(proofFile)release.saveJson(proofFile,proof);
      return {publication_artifact:release.publicationName('pending_terminal',c.run,1),
        publication_file:proofFile||'',record_digest:release.digest(prepared)};
    }
    const r=typed.record.repository_release;
    requireValue(r.phase==='pending_terminal'&&r.closure.run_id===String(c.run)
      &&release.same(r.closure.binding,bindingSnapshot(b))
      &&release.same(r.closure.gates,gateReferences(finalRuns)),'terminal_proposal_changed');
    const fresh=await release.readRecord(api);
    requireValue(fresh.blob===typed.blob&&fresh.record_digest===typed.record_digest,'deployment_result_changed');
    await release.authenticatePublication(api,fresh);
    // No slow artifact/job verification after the last publisher admission.
    // Re-read main, the binding and the owned record immediately before PATCH.
    const lastSnapshot=await snapshot();
    requireValue(gateState(lastSnapshot.runs,c)==='ready'&&!lastSnapshot.waiting,'gates_changed');
    let lastBinding=binding(await get('/pulls/'+b.pr),c.sha);
    if(lastBinding&&r.kind==='application_unchanged')lastBinding={...lastBinding,released:release.terminalBody(r.kind,b.pr)};
    requireValue(release.same(lastBinding,b),'binding_changed');
    await main();
    requireValue(recordState(await get(recordPath),b)==='active','prepared_terminal_already_released');
  }
  // GitHub comments have no atomic compare-and-swap. This relies on the existing
  // single-publisher contract and this workflow's existing serialized execution.
  // One PATCH only. A transport/write/readback failure is UNKNOWN, never retried.
  let written;
  try { written = await api('PATCH', endpoint(recordPath), { body: b.released }); }
  catch { throw new Refusal('write_unknown'); }
  requireValue(written?.id === b.comment_id && written.body === b.released, 'write_unknown');
  let readback;
  try { readback = await get(recordPath); } catch { throw new Refusal('write_unknown'); }
  requireValue(readback?.id === b.comment_id && readback.body === b.released, 'write_unknown');
  return 'released';
}

const INSTALL_JOBS = ['verify-inventory','verify-syntax','verify / application','verify / diagnostics','deploy'];
const VERIFY_STEPS = {check:'Verify installed production checks',download:'Download exact installed diagnostic snapshot',
  status:'Publish verification stage status',publication:release.PENDING_BINDING_STEP,
  cleanup:'Remove acknowledged diagnostic snapshot'};
function stepResult(job,name) {
  requireValue(job && Array.isArray(job.steps),'incomplete_job_steps');
  const rows=job.steps.filter(s=>name===release.PENDING_BINDING_STEP
    ?typeof s?.name==='string'&&s.name.startsWith(name)&&(/^[0-9a-f]{64}$/.test(s.name.slice(name.length))
      ||(s.name===name&&s.conclusion==='skipped'))
    :s?.name===name);
  requireValue(rows.length===1&&rows[0].status==='completed'&&['success','failure','skipped'].includes(rows[0].conclusion),'incomplete_job_steps');
  return rows[0].conclusion;
}
function executionShape(j) {
  return {name:j.name,run_id:j.run_id,head_sha:j.head_sha,status:j.status,conclusion:j.conclusion,
    started_at:j.started_at,completed_at:j.completed_at,runner_id:j.runner_id,runner_name:j.runner_name,labels:j.labels,
    steps:(j.steps||[]).map(s=>({number:s.number,name:s.name,status:s.status,conclusion:s.conclusion,
      started_at:s.started_at,completed_at:s.completed_at}))};
}
function copiedExecution(a,b,retryStarted) {
  return !!b&&a?.status==='completed'&&a.conclusion==='success'&&stamp(a.started_at)&&stamp(a.completed_at)&&
    Date.parse(a.completed_at)<Date.parse(retryStarted)&&id(a.runner_id)&&typeof a.runner_name==='string'&&a.runner_name.length>0&&
    Array.isArray(a.labels)&&Array.isArray(a.steps)&&a.steps.length>0&&
    JSON.stringify(executionShape(a))===JSON.stringify(executionShape(b));
}
function trustedAttempt(run,c,attempt,event='push') {
  requireValue(run?.id===c.deploy&&run.path===PREFIX+'deploy.yml'&&run.name==='Deploy production'&&
    run.event===event&&run.head_branch==='main'&&run.head_repository?.full_name===REPOSITORY&&
    run.head_sha===c.sha&&run.head_commit?.id===c.sha&&run.run_attempt===attempt&&
    stamp(run.created_at)&&stamp(run.run_started_at)&&stamp(run.updated_at),'untrusted_deployment_attempt');
}
function deploymentHistory(history,first,current,c,admitting=false,exhausted=false) {
  requireValue(!exhausted||!admitting,'invalid_verification_history_mode');
  trustedAttempt(first,c,1);trustedAttempt(current,c,2);
  requireValue(first.status==='completed'&&first.conclusion==='failure'&&
    Date.parse(first.updated_at)<Date.parse(current.run_started_at),'original_attempt_not_failed');
  requireValue(admitting?current.status==='in_progress'&&current.conclusion===null:
    current.status==='completed'&&current.conclusion===(exhausted?'failure':'success'),'invalid_recovery_attempt');
  requireValue(Array.isArray(history?.jobs)&&history.total_count===history.jobs.length&&history.jobs.length<100&&
    history.jobs.every(j=>j&&typeof j==='object'&&!Array.isArray(j))&&
    new Set(history.jobs.map(j=>j.id)).size===history.jobs.length,'incomplete_deployment_jobs');
  const names=new Set([...INSTALL_JOBS,'verify']);
  for(const j of history.jobs)requireValue(id(j.id)&&j.run_id===c.deploy&&j.head_sha===c.sha&&
    names.has(j.name)&&[1,2].includes(j.run_attempt)&&Array.isArray(j.steps),'untrusted_deployment_job');
  const at=(name,attempt,required=true)=>{
    const rows=history.jobs.filter(j=>j.name===name&&j.run_attempt===attempt);
    requireValue(rows.length<=1&&(!required||rows.length===1),'ambiguous_deployment_job');return rows[0]||null;
  };
  for(const name of INSTALL_JOBS) {
    const old=at(name,1),latest=at(name,2,false);
    requireValue(old.status==='completed'&&old.conclusion==='success'&&
      old.steps.length>0&&old.steps.every(s=>s.status==='completed'&&s.conclusion==='success'),'installation_unconfirmed');
    requireValue(!latest||copiedExecution(old,latest,current.run_started_at),'installation_or_source_replayed');
  }
  const old=at('verify',1),latest=at('verify',2);
  requireValue(old.status==='completed'&&old.conclusion==='failure','original_verification_not_failed');
  requireValue(admitting?latest.status==='in_progress'&&latest.conclusion===null:
    latest.status==='completed'&&latest.conclusion===(exhausted?'failure':'success'),'recovery_not_confirmed');
  if(exhausted){
    const matches={check:'failure',download:'skipped',status:'success',publication:'success',cleanup:'skipped'};
    for(const job of [old,latest]){
      for(const [key,result] of Object.entries(matches)){
        requireValue(stepResult(job,VERIFY_STEPS[key])===result,'unclassified_exhausted_verification');
      }
    }
    return {firstVerifyId:old.id,latestVerifyId:latest.id};
  }
  const results=Object.fromEntries(Object.entries(VERIFY_STEPS).map(([key,name])=>[key,stepResult(old,name)]));
  requireValue(results.check!=='success'||results.download!=='skipped','unclassified_original_verification');
  requireValue(results.cleanup!=='success'||(results.download==='success'&&results.status==='success'),'invalid_original_verification');
  const plan={};
  for(const key of Object.keys(VERIFY_STEPS)) {
    // A successful status publisher may have recorded a failed check/copy.
    const needed=results[key]!=='success'||(['status','publication'].includes(key)&&(results.check!=='success'||results.download!=='success'))
      ||(key==='publication'&&results.status!=='success');
    plan['run_'+key]=needed;
    plan[key+'_result']=needed?'skipped':'success';
    if(!admitting)requireValue(stepResult(latest,VERIFY_STEPS[key])===(needed?'success':'skipped'),'accepted_step_replayed_or_unconfirmed');
  }
  const published=old.steps.filter(s=>typeof s.name==='string'&&s.name.startsWith(release.PENDING_BINDING_STEP)
    &&/^[0-9a-f]{64}$/.test(s.name.slice(release.PENDING_BINDING_STEP.length)));
  return {plan,smokeAttempt:results.check==='success'?1:2,
    diagnosticsAttempt:results.download==='success'?1:2,
    publicationDigest:published.length===1?published[0].name.slice(release.PENDING_BINDING_STEP.length):null};
}
async function readRecovery(get,c,admitting=false) {
  const first=await get('/actions/runs/'+c.deploy+'/attempts/1');
  const current=await get('/actions/runs/'+c.deploy+'/attempts/2');
  const history=await get('/actions/runs/'+c.deploy+'/jobs?filter=all&per_page=100');
  return deploymentHistory(history,first,current,c,admitting);
}
async function admitVerification({env,api}) {
  requireValue(env.GITHUB_REPOSITORY===REPOSITORY&&(['push','workflow_dispatch'].includes(env.GITHUB_EVENT_NAME))&&
    (env.GITHUB_EVENT_NAME==='push'||env.GITHUB_RUN_ATTEMPT==='1')&&
    env.GITHUB_REF==='refs/heads/main'&&env.GITHUB_JOB==='verify'&&/^[1-9][0-9]*$/.test(env.GITHUB_RUN_ID||'')&&
    ['1','2'].includes(env.GITHUB_RUN_ATTEMPT)&&sha(env.GITHUB_SHA)&&id(Number(env.GITHUB_RUN_ID)),'untrusted_verification_context');
  const c={sha:env.GITHUB_SHA,deploy:Number(env.GITHUB_RUN_ID)};
  const get=path=>api('GET','/repos/'+REPOSITORY+path);
  requireValue((await get('/git/ref/heads/main'))?.object?.sha===c.sha,'main_changed');
  if(env.GITHUB_RUN_ATTEMPT==='1') {
    const run=await get('/actions/runs/'+c.deploy);
    trustedAttempt(run,c,1,env.GITHUB_EVENT_NAME);
    const jobs=await get('/actions/runs/'+c.deploy+'/attempts/1/jobs?per_page=100');
    requireValue(Array.isArray(jobs?.jobs)&&jobs.total_count===jobs.jobs.length&&jobs.jobs.length<100,'incomplete_deployment_jobs');
    for(const name of INSTALL_JOBS) {
      const rows=jobs.jobs.filter(j=>j.name===name);
      requireValue(rows.length===1&&rows[0].run_id===c.deploy&&rows[0].head_sha===c.sha&&
        rows[0].status==='completed'&&rows[0].conclusion==='success','installation_unconfirmed');
    }
    return {run_check:true,run_download:true,run_status:true,run_publication:true,run_cleanup:true,
      check_result:'skipped',download_result:'skipped',status_result:'skipped',publication_result:'skipped',cleanup_result:'skipped',
      smoke_attempt:1,diagnostics_attempt:1};
  }
  const pulls=await get('/commits/'+c.sha+'/pulls?per_page=100');
  requireValue(Array.isArray(pulls)&&pulls.length<100,'incomplete_pulls');
  const merged=pulls.filter(p=>p.merge_commit_sha===c.sha&&p.state==='closed');
  requireValue(merged.length===1,'ambiguous_pull');
  const b=binding(await get('/pulls/'+merged[0].number),c.sha);
  requireValue(b!==null,'recovery_not_bound');
  requireValue(recordState(await get('/issues/comments/'+b.comment_id),b)==='active','record_not_active');
  const proof=await readRecovery(get,c,true);
  requireValue((await get('/git/ref/heads/main'))?.object?.sha===c.sha,'main_changed');
  requireValue(recordState(await get('/issues/comments/'+b.comment_id),b)==='active','record_not_active');
  return {...proof.plan,smoke_attempt:proof.smokeAttempt,diagnostics_attempt:proof.diagnosticsAttempt,
    publication_digest:proof.publicationDigest||''};
}
async function selectRecoveryRuns(snapshot,c,get) {
  if(!c.recovery)return snapshot;
  const runs=snapshot?.workflow_runs;
  requireValue(Array.isArray(runs)&&snapshot.total_count===runs.length&&runs.length<100,'incomplete_runs');
  const deployTag=attempt=>'deploy-proof:v1:'+c.deploy+':'+attempt;
  const monitors=runs.filter(r=>r.path===PREFIX+'modeled-conversion-monitor.yml'&&r.event==='workflow_run');
  const oldMonitor=monitors.filter(r=>r.display_title===deployTag(1));
  const newMonitor=monitors.filter(r=>r.display_title===deployTag(2));
  requireValue(oldMonitor.length<=1&&newMonitor.length<=1,'ambiguous_run');
  const ignored=new Set(),oldPaths=new Set();
  const known=new Set(REQUIRED.filter(r=>r[1]==='workflow_run').map(r=>PREFIX+r[0]).concat(CLOSER));
  for(const run of runs.filter(r=>r.event==='workflow_run')) {
    requireValue(known.has(run.path),'unclassified_gate');
    const activation=run.path===PREFIX+ACTIVATION.file;
    const oldTag=activation&&oldMonitor.length?'monitor-proof:v1:'+oldMonitor[0].id+':1':deployTag(1);
    const newTag=activation&&newMonitor.length?'monitor-proof:v1:'+newMonitor[0].id+':1':deployTag(2);
    requireValue(run.display_title===oldTag||run.display_title===newTag,'untrusted_gate_origin');
    if(run.display_title===oldTag) {
      requireValue(!oldPaths.has(run.path),'ambiguous_run');oldPaths.add(run.path);
      requireValue(run.run_attempt===1&&run.head_sha===c.sha&&run.head_branch==='main'&&
        run.head_repository?.full_name===REPOSITORY&&run.status==='completed'&&
        ['success','skipped'].includes(run.conclusion),'original_wave_not_skipped');
      const jobs=await get('/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100');
      requireValue(Array.isArray(jobs?.jobs)&&jobs.total_count===jobs.jobs.length&&jobs.jobs.length>0&&jobs.jobs.length<100&&
        jobs.jobs.every(j=>j.run_id===run.id&&j.head_sha===c.sha&&j.status==='completed'&&
          j.conclusion==='skipped'&&Array.isArray(j.steps)&&j.steps.length===0),'original_wave_executed');
      ignored.add(run.id);
    }
  }
  const selected=runs.filter(r=>!ignored.has(r.id));
  return {...snapshot,total_count:selected.length,workflow_runs:selected};
}
function stageStatus(env) {
  requireValue(['1','2'].includes(env.SMOKE_ATTEMPT)&&['1','2'].includes(env.DIAGNOSTICS_ATTEMPT),'invalid_status_attempt');
  requireValue(sha(env.GITHUB_SHA)&&id(Number(env.GITHUB_RUN_ID))&&['1','2'].includes(env.GITHUB_RUN_ATTEMPT),'invalid_status_context');
  const outcome=(key)=>env[key+'_OUTCOME']==='success'||env[key+'_ACCEPTED']==='success'?'success':'failure';
  return {schema:2,sha:env.GITHUB_SHA,run_id:env.GITHUB_RUN_ID,install_attempt:1,
    smoke_attempt:Number(env.SMOKE_ATTEMPT),diagnostics_attempt:Number(env.DIAGNOSTICS_ATTEMPT),
    provenance:'success',key:'success',bundle:'success',sync:'success',migration:'success',
    max_webhook:'success',metrika_cron:'success',install_checks:'success',
    smoke:outcome('CHECK'),diagnostics:outcome('DOWNLOAD')};
}

function bindingSnapshot(b) {
  return {pr:b.pr,head_sha:b.head_sha,comment_id:b.comment_id,owner_id:b.owner_id,updated_at:b.updated_at};
}
function gateReferences(snapshot) {
  return REQUIRED.map(([file,event])=>{
    const rows=snapshot.workflow_runs.filter(r=>r.path===PREFIX+file&&r.event===event);
    requireValue(rows.length===1,'ambiguous_run');const r=rows[0];
    return {path:r.path,run_id:String(r.id),run_attempt:r.run_attempt,head_sha:r.head_sha,conclusion:r.conclusion};
  });
}
const NOOP_JOBS = new Map([
  ['live-session-diagnostics.yml','publish'],['max-production-health.yml','inspect'],
  ['max-tls-preflight.yml','strict-tls-preflight'],['modeled-conversion-monitor.yml','monitor'],
  ['publish-conversation-diagnostics.yml','publish'],['telegram-production-health.yml','inspect'],
  ['tour-selection-host.yml','host'],
]);
const NOOP_PREPARATION = new Set(['Resolve exact production source','Checkout exact production source',
  'Verify exact source is current main','Checkout','Verify current main before private capture',
  'Run actions/checkout@v4','Require current authoritative main before loading deployment credentials',
  release.RESOLVER_STEP,'Set up job','Complete job','Post Checkout exact production source','Post Checkout',
  'Post Run actions/checkout@v4']);
// These exact workflow/job pairs also remove local runner files. Cleanup is
// unconditional, including when no production action was admitted.
const NOOP_LOCAL_CLEANUP = new Map([
  ['publish-conversation-diagnostics.yml','Remove private capture files'],
  ['modeled-conversion-monitor.yml','Remove private ephemeral monitor data'],
]);
function onlyMetadataSteps(job,allowed,required) {
  requireValue(Array.isArray(job.steps)&&job.steps.length>0&&job.steps.length<100
    &&new Set(job.steps.map(s=>s.number)).size===job.steps.length,'incomplete_noop_steps');
  for(const name of required)requireValue(job.steps.filter(s=>s.name===name&&s.status==='completed'&&s.conclusion==='success').length===1,
    'noop_resolution_unconfirmed');
  for(const step of job.steps)requireValue(step.status==='completed'
    &&(allowed.has(step.name)?['success','skipped'].includes(step.conclusion):step.conclusion==='skipped'),
    'unchanged_operation_executed');
}
// A direct reader runs before (and is required by) the terminal. Authenticate
// just its unique origin and Deploy proof here. The closer still requires the
// full wave and verifies every skipped action after all readers finish.
async function verifyInterfaceReader(api,c,parent,{pin,proof}) {
  const get=path=>api('GET',release.API_ROOT+path);
  const file=c.workflow.slice(PREFIX.length);
  requireValue(NOOP_JOBS.has(file)&&NOOP_JOBS.get(file)===c.job,'interface_consumer_job');
  const rows=release.boundedList(await get('/actions/runs?head_sha='+c.sha+'&per_page=100'),
    'workflow_runs','incomplete_runs');
  const deployments=rows.filter(r=>r.path===release.DEPLOY);
  const readers=rows.filter(r=>r.path===c.workflow&&r.event==='workflow_run');
  requireValue(deployments.length===1&&deployments[0].id===parent.id&&parent.event==='push'
    &&parent.run_attempt===1&&readers.length===1&&String(readers[0].id)===c.id,'interface_origin');
  const [deploy]=deployments,[reader]=readers;
  validRun(deploy,c,release.DEPLOY,'push','Deploy production');
  validRun(reader,c,c.workflow,'workflow_run',REQUIRED.find(([name])=>name===file)[2],
    'deploy-proof:v1:'+parent.id+':1');
  requireValue(deploy.status==='completed'&&deploy.conclusion==='success'
    &&deploy.created_at===parent.created_at&&deploy.head_commit?.id===c.sha
    &&typeof deploy.head_commit.message==='string'&&!deploy.head_commit.message.includes(ACTIVATION.marker)
    &&parent.head_commit?.id===c.sha&&parent.head_commit.message===deploy.head_commit.message
    &&reader.status==='in_progress'&&reader.conclusion===null&&reader.created_at>=deploy.created_at
    &&reader.display_title===c.run.display_title&&reader.created_at===c.run.created_at,'interface_origin');
  const jobs=await completedInterfaceJobs(get,{sha:c.sha,deploy:parent.id},deploy,proof,[reader]);
  requireValue(id(pin.pr),'interface_binding_changed');
  const pr=await get('/pulls/'+pin.pr);
  verifyInterfaceBinding(pin,pr,binding(pr,c.sha),deploy.created_at);
  return jobs;
}
async function verifyMetadataConsumers(api,snapshot,c) {
  const get=path=>api('GET','/repos/'+REPOSITORY+path);
  for(const [file,name]of NOOP_JOBS){
    const run=snapshot.workflow_runs.find(r=>r.path===PREFIX+file&&r.event==='workflow_run');
    requireValue(run,'noop_workflow_missing');
    const jobs=release.boundedList(await get('/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100'),'jobs','incomplete_noop_jobs');
    requireValue(jobs.length===(file==='tour-selection-host.yml'?2:1),'unknown_noop_job');
    const job=jobs.find(j=>j.name===name);
    requireValue(job&&job.run_id===run.id&&job.head_sha===c.sha&&job.status==='completed'
      &&job.conclusion==='success','noop_job_unconfirmed');
    const cleanup=NOOP_LOCAL_CLEANUP.get(file);
    const allowed=new Set(NOOP_PREPARATION),required=[release.RESOLVER_STEP];
    if(cleanup){allowed.add(cleanup);required.push(cleanup);}
    onlyMetadataSteps(job,allowed,required);
    if(file==='tour-selection-host.yml'){
      const editor=jobs.find(j=>j.name==='independent-editor');
      requireValue(editor&&editor.run_id===run.id&&editor.head_sha===c.sha&&editor.status==='completed'
        &&editor.conclusion==='skipped'&&Array.isArray(editor.steps)&&editor.steps.length===0,'independent_editor_executed');
    }
  }
}
async function verifyUnchangedJobs(api,snapshot,c) {
  await verifyMetadataConsumers(api,snapshot,c);
  const get=path=>api('GET','/repos/'+REPOSITORY+path);
  const jobs=release.boundedList(await get('/actions/runs/'+c.deploy+'/attempts/1/jobs?per_page=100'),'jobs','incomplete_noop_jobs');
  requireValue(jobs.length===INSTALL_JOBS.length+1&&jobs.every(j=>[...INSTALL_JOBS,'verify'].includes(j.name)),'unknown_noop_job');
  const deployment=jobs.find(j=>j.name==='deploy'),verification=jobs.find(j=>j.name==='verify');
  for(const j of [deployment,verification])requireValue(j?.run_id===c.deploy&&j.head_sha===c.sha
    &&j.status==='completed'&&j.conclusion==='success','noop_job_unconfirmed');
  const deployAllowed=new Set(['Set up job','Complete job','Post Checkout exact deployment SHA',
    'Require the complete deployment verification','Checkout exact deployment SHA','Verify deployment SHA is current main',
    'Resolve original accepted installation and complete release intent','Prepare canonical SSH private key',
    'Select installation or prove the unchanged application without mutation','Fail failed installation']);
  onlyMetadataSteps(deployment,deployAllowed,['Select installation or prove the unchanged application without mutation']);
  const verificationAllowed=new Set(['Set up job','Complete job','Post Checkout exact installed verification SHA',
    'Checkout exact installed verification SHA','Publish the proven unchanged result without installed stages',
    'Require complete installed verification']);
  const publications=verification.steps.filter(s=>typeof s.name==='string'&&s.name.startsWith(release.PENDING_BINDING_STEP)
    &&/^[0-9a-f]{64}$/.test(s.name.slice(release.PENDING_BINDING_STEP.length)));
  requireValue(publications.length===1,'publication_step_unconfirmed');verificationAllowed.add(publications[0].name);
  onlyMetadataSteps(verification,verificationAllowed,['Publish the proven unchanged result without installed stages',publications[0].name]);
}
async function prepareRecord(api,location,c,b,snapshot) {
  const record=release.clone(location.record),r=record.repository_release;
  r.phase='pending_terminal';r.release.run_attempt=c.deployAttempt||1;
  r.closure={run_id:String(c.run),run_attempt:1,job:'release-slot',terminal_step:release.TERMINAL_STEP,
    binding:bindingSnapshot(b),expected_terminal:release.terminalBody(r.kind,b.pr),gates:gateReferences(snapshot)};
  if(r.kind==='installed'){
    const host=snapshot.workflow_runs.find(x=>x.path===release.HOST&&x.event==='workflow_run');
    const observed=await release.hostObservation(api,host,c.sha);
    requireValue(observed.observation.status!=='blocked','installed_runtime_contradiction');
    r.observation=observed.observation;r.observation_producer=observed.producer;
    r.baseline_eligible=r.release.event==='push'&&r.intent_scan.status==='no_registered_intent'
      &&r.observation.status==='known'&&c.configure==='skipped'&&!c.activation;
  }
  release.validateRelease(record);return record;
}
const PUBLIC_DIAGNOSTIC_JSON = new Set(['deploy_status.json','ops_status.json','autopilot_snapshot.json',
  'architecture_inventory.json','public_live_status.json','public_daily_status.json']);
// A completed binding names the first UI commit independently of its record.
// Walk only a short linear history. Every later tree must actually change
// another public diagnostic and leave the exact deploy_status entry alone.
async function interfacePublicationCommit(api,location,base) {
  const get=path=>api('GET',release.API_ROOT+path);
  const seen=new Set();
  let current=location.commit,newer=null;
  for(let depth=0;depth<=8;depth++){
    const commit=await get('/git/commits/'+current);
    requireValue(commit?.sha===current&&sha(commit.tree?.sha)&&Array.isArray(commit.parents)
      &&commit.parents.length===1&&sha(commit.parents[0]?.sha),'interface_publication_parent');
    const root=await get('/git/trees/'+commit.tree.sha);
    requireValue(root?.sha===commit.tree.sha&&root.truncated===false&&Array.isArray(root.tree)
      &&root.tree.length<10000,'interface_history_tree');
    const tree=new Map();
    for(const e of root.tree){
      requireValue(e&&typeof e.path==='string'&&e.path&&!/[\/\\\r\n]/.test(e.path)&&!tree.has(e.path)
        &&sha(e.sha)&&typeof e.mode==='string'&&['blob','tree','commit'].includes(e.type),'interface_history_entry');
      tree.set(e.path,{mode:e.mode,type:e.type,sha:e.sha});
    }
    const status=tree.get(release.RECORD_PATH);
    requireValue(status?.type==='blob'&&status.mode==='100644'&&status.sha===location.blob,
      'interface_history_record_changed');
    const digest=release.digest(Object.fromEntries(tree));
    requireValue(!seen.has(digest),'interface_history_repeated_tree');
    seen.add(digest);
    if(newer){
      for(const path of tree.keys())requireValue(newer.has(path),'interface_history_deletion');
      for(const [path,file]of newer){
        const previous=tree.get(path);
        if(previous&&release.same(previous,file))continue;
        requireValue(path!==release.RECORD_PATH&&PUBLIC_DIAGNOSTIC_JSON.has(path)
          &&file.type==='blob'&&file.mode==='100644'
          &&(!previous||(previous.type==='blob'&&previous.mode==='100644')),'interface_history_change');
      }
    }
    if(commit.parents[0].sha===base)return current;
    newer=tree;
    current=commit.parents[0].sha;
  }
  throw new Refusal('interface_history_limit');
}

function diagnosticsTree(entries,record) {
  requireValue(Array.isArray(entries)&&entries.length<10000&&new Set(entries.map(e=>e.path)).size===entries.length,
    'invalid_diagnostics_tree');
  const edits=[];let existing=false;
  for(const e of entries){
    requireValue(e&&typeof e.path==='string'&&e.path.length>0&&!e.path.includes('/')&&!/[\r\n\\]/.test(e.path)
      &&['blob','tree','commit'].includes(e.type)&&sha(e.sha),'invalid_diagnostics_tree');
    if(e.path==='deploy_status.json'){
      requireValue(e.type==='blob'&&e.mode==='100644','unsafe_status_entry');existing=true;continue;
    }
    // Preserve the exact old privacy allowlist: no copied raw capture, root
    // unknown JSON, production-diagnostics directory or legacy migration log.
    if(e.path==='production-diagnostics'||e.path==='migration.log'
      ||(e.type==='blob'&&e.path.endsWith('.json')&&!PUBLIC_DIAGNOSTIC_JSON.has(e.path)))
      edits.push({path:e.path,mode:e.mode,type:e.type,sha:null});
  }
  requireValue(existing,'installation_record_missing');
  edits.push({path:'deploy_status.json',mode:'100644',type:'blob',content:release.wire(record)});return edits;
}
async function publishDiagnostics(api,record,expected=null) {
  release.validateRelease(record,false);
  const endpoint='/repos/'+REPOSITORY;
  const previous=await release.readRecord(api);
  if(expected)requireValue(previous.blob===expected.blob&&previous.record_digest===expected.record_digest,
    'diagnostics_compare_conflict');
  const commit=await api('GET',endpoint+'/git/commits/'+previous.commit);
  requireValue(commit?.sha===previous.commit&&sha(commit.tree?.sha),'untrusted_diagnostics_commit');
  const root=await api('GET',endpoint+'/git/trees/'+commit.tree.sha);
  requireValue(root?.sha===commit.tree.sha&&root.truncated===false,'incomplete_diagnostics_tree');
  const edits=diagnosticsTree(root.tree,record);
  const tree=await api('POST',endpoint+'/git/trees',{base_tree:commit.tree.sha,tree:edits});
  requireValue(sha(tree?.sha),'diagnostics_tree_write_unknown');
  const written=await api('POST',endpoint+'/git/commits',{message:'Record the exact production release result',
    tree:tree.sha,parents:[previous.commit]});
  requireValue(sha(written?.sha),'diagnostics_commit_write_unknown');
  // One non-force ref update. A concurrent publisher holds the slot; no retry,
  // rebase or user-content overwrite is silently performed.
  let updated,uncertain=false;
  try{updated=await api('PATCH',endpoint+'/git/refs/heads/diagnostics',{sha:written.sha,force:false});}
  catch(error){
    // An explicit API refusal is final. A lost/undecodable response is resolved
    // only by the exact existing readback below, never by a second mutation.
    requireValue(['transport_failed','invalid_response'].includes(error?.code),'diagnostics_write_unknown');
    uncertain=true;
  }
  requireValue(uncertain||updated?.object?.sha===written.sha,'diagnostics_write_unknown');
  const exact=await release.readRecord(api,written.sha);
  requireValue(release.same(exact.record,record),'diagnostics_write_unknown');
  const fresh=await release.readRecord(api);
  requireValue(fresh.blob===exact.blob&&fresh.record_digest===exact.record_digest,'diagnostics_write_unknown');
  await release.requireAncestry(api,written.sha,fresh.commit);
  return exact;
}
async function publishPending({env,event,api,record,proofFile,repository=process.cwd()}) {
  const c=await release.sourceContext(env,event,api,release.DEPLOY);
  requireValue(c.job==='verify'&&['push','workflow_dispatch'].includes(c.event),'untrusted_publisher_context');
  const {release:r,installation}=release.validateRelease(record,false);
  requireValue(r.phase==='pending_closure'&&r.repository_sha===c.sha&&r.release.run_id===c.id
    &&r.release.run_attempt===c.attempt&&r.release.event===c.event,'publisher_result_mismatch');
  const previous=await release.readRecord(api);
  if(r.kind==='application_unchanged'){
    requireValue(c.attempt===1&&c.event==='push'&&event.forced===false,'untrusted_unchanged_publisher');
    await release.requireCurrentBinding(api,c.sha);
    const baseline=await release.readBaseline(api,r.baseline,previous.commit);
    requireValue(release.same(baseline.installation,installation)
      &&release.same(release.installationReceipt(previous.record),installation),'installation_receipt_changed');
    requireValue(release.compareObservations(baseline.release.observation,r.observation).kind==='application_unchanged',
      'runtime_observation_changed');
    const preview=release.v2(repository,installation,c,event);
    requireValue(preview.decision==='no_install_candidate'
      &&release.same(release.contentSummary(preview.comparison,installation.sha,c.sha),r.content)
      &&release.same(release.intentScan(repository,installation.sha,c.sha),r.intent_scan),'content_plan_changed');
    requireValue(String(r.observation_producer.run_id)===c.id&&r.observation_producer.run_attempt===1,
      'runtime_observer_mismatch');
  }else{
    // This admission preserves the original negative schema-2 status as well.
    // Success of the writer is never success of its failed check/download.
    await admitVerification({env,api});
  }
  const location=await publishDiagnostics(api,record,previous);
  const proof=release.publicationProof(record,location,c.id,c.attempt);
  if(proofFile)release.saveJson(proofFile,proof);
  return {publication_artifact:release.publicationName('pending_closure',c.id,c.attempt),
    publication_file:proofFile||'',record_digest:release.digest(record)};
}
async function resumePublication({env,event,api,proofFile}) {
  const c=await release.sourceContext(env,event,api,release.DEPLOY);
  requireValue(c.job==='verify'&&c.attempt===2&&c.event==='push','untrusted_publication_recovery');
  const plan=await admitVerification({env,api});
  requireValue(plan.run_status===false&&plan.run_publication===true,'publication_recovery_not_needed');
  const location=await release.readRecord(api),r=release.validateRelease(location.record).release;
  requireValue(r.kind==='installed'&&r.phase==='pending_closure'&&r.repository_sha===c.sha
    &&r.release.run_id===c.id&&r.release.run_attempt===1&&/^[0-9a-f]{64}$/.test(plan.publication_digest||'')
    &&location.record_digest===plan.publication_digest,'publication_recovery_source_changed');
  const proof=release.publicationProof(location.record,location,c.id,2);
  if(proofFile)release.saveJson(proofFile,proof);
  return {publication_artifact:release.publicationName('pending_closure',c.id,2),
    publication_file:proofFile||'',record_digest:location.record_digest};
}

function makeApi(token, fetchImpl = globalThis.fetch) {
  requireValue(typeof token === 'string' && token.length > 0 && typeof fetchImpl === 'function', 'missing_capability');
  const read=release.makeReadApi(token,fetchImpl);
  const api=async (method, path, body, raw = false) => {
    if(method==='GET')return read(method,path,body,raw);
    requireValue(['POST', 'PATCH'].includes(method) && path.startsWith('/repos/' + REPOSITORY + '/')
      && !/[\r\n\\]/.test(path), 'invalid_request');
    const comment=/^\/repos\/pyatkoff\/max-search-bot\/issues\/comments\/[1-9][0-9]*$/.test(path);
    const reference=path==='/repos/'+REPOSITORY+'/git/refs/heads/diagnostics';
    requireValue((method==='PATCH'&&((comment&&release.keys(body,['body']))
      ||(reference&&release.keys(body,['sha','force'])&&sha(body.sha)&&body.force===false)))
      ||(method==='POST'&&['/git/trees','/git/commits'].some(p=>path==='/repos/'+REPOSITORY+p)), 'invalid_write_target');
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 20000);
    try {
      const response = await fetchImpl('https://api.github.com' + path, {
        method, redirect: 'error', signal: controller.signal,
        headers: { Authorization: 'Bearer ' + token, Accept: raw ? 'application/vnd.github.raw+json' : 'application/vnd.github+json',
          'Content-Type': 'application/json', 'X-GitHub-Api-Version': '2022-11-28' },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
      });
      requireValue(response.ok, 'api_http_' + (Number.isInteger(response.status) ? response.status : 'unknown'));
      try { return release.parseJson(await release.responseBytes(response,release.MAX_API),release.MAX_API); }
      catch(error) { if(error instanceof release.Refusal)throw error;throw new Refusal('invalid_response'); }
    } catch (error) {
      if (error instanceof Refusal) throw error;
      throw new Refusal('transport_failed');
    } finally { clearTimeout(timer); }
  };
  api.artifact=read.artifact;api.jobLog=read.jobLog;
  api.disableTransientReads=()=>{read.transientReads=false;};return api;
}
function recoveryLog(bytes,expected='api_http_503'){
  requireValue(['api_http_503','untrusted_terminal_continuation'].includes(expected),'invalid_terminal_failure');
  requireValue(Buffer.isBuffer(bytes)&&bytes.length>0&&bytes.length<=2*1024*1024,'original_terminal_log_unavailable');
  const s=bytes.toString('utf8');requireValue(Buffer.from(s).equals(bytes),'original_terminal_log_unavailable');
  const outcomes=s.split(/\r?\n/).filter(x=>/^\d{4}-\d\d-\d\dT[0-9:.]+Z release_slot=/.test(x));
  requireValue(outcomes.length===1&&outcomes[0].endsWith('Z release_slot=held reason='+expected),
    'original_terminal_not_prewrite');
}
async function continuationPredecessors(api){
  const p=release.TERMINAL_RECOVERY,get=path=>api('GET',release.API_ROOT+path);
  for(const [source,id,jobId,outcome]of [[p.continuation_sha,p.continuation_run_id,p.continuation_job_id,'failure'],
    [p.observation_sha,p.observation_run_id,p.observation_job_id,'success'],
    [p.read_failure_sha,p.read_failure_run_id,p.read_failure_job_id,'failure']]){
    const run=await get('/actions/runs/'+id);
    release.runIdentity(run,{id,attempt:1,head:source,workflow:CLOSER,event:'push',branch:p.branch,conclusion:outcome});
    const jobs=release.boundedList(await get('/actions/runs/'+id+'/attempts/1/jobs?per_page=100'),'jobs','incomplete_continuation_predecessor');
    const own=jobs.filter(j=>j.id===jobId&&j.name==='release-slot-recovery');
    requireValue(own.length===1&&own[0].head_sha===source&&own[0].run_id===Number(id)&&own[0].run_attempt===1
      &&own[0].status==='completed'&&own[0].conclusion===outcome&&Array.isArray(own[0].steps),'continuation_predecessor_changed');
    const steps=own[0].steps;
    if(outcome==='failure'){
      const prep=steps.filter(s=>s.name==='Prepare continuation of the original pre-write read refusal');
      const bind=steps.filter(s=>s.name===release.TERMINAL_BINDING_STEP);
      const terminal=steps.filter(s=>s.name===release.TERMINAL_STEP);
      requireValue(prep.length===1&&prep[0].status==='completed'&&prep[0].conclusion==='failure'
        &&bind.length===1&&bind[0].status==='completed'&&bind[0].conclusion==='skipped'
        &&terminal.length===1&&terminal[0].status==='completed'&&terminal[0].conclusion==='skipped',
        'continuation_predecessor_has_writes');
      const initial=source===p.continuation_sha;
      requireValue((await get('/contents/tools/release_slot_close.js?ref='+source))?.sha===(initial?
        '4bce0a0fe076ffc4fa481a8f0ba1cce98477ec4d':'dba0df10089ba3dd98ab6b1ef735bbe11b434547'),
        'continuation_predecessor_changed');
      recoveryLog(await api.jobLog(jobId),initial?'untrusted_terminal_continuation':'api_http_503');
    }else{
      requireValue(jobs.length===1&&steps.filter(s=>!['Set up job','Complete job'].includes(s.name)).length===1
        &&steps.some(s=>s.name==='Read only allowlisted native event and run identity'&&s.conclusion==='success'),
        'observation_predecessor_changed');
      const bytes=await api.jobLog(jobId),lines=bytes.toString('utf8').split(/\r?\n/).filter(s=>/Z TERMINAL_CONTEXT /.test(s));
      requireValue(lines.length===1,'observation_predecessor_changed');let actual;
      try{actual=JSON.parse(lines[0].split(' TERMINAL_CONTEXT ')[1]);}catch{throw new Refusal('observation_predecessor_changed');}
      requireValue(actual.env?.GITHUB_SHA===source&&actual.env.GITHUB_RUN_ID===id&&actual.env.GITHUB_RUN_ATTEMPT==='1'
        &&actual.env.GITHUB_REF==='refs/heads/'+p.branch&&actual.env.GITHUB_JOB==='release-slot-recovery'
        &&actual.event?.before===p.continuation_sha&&actual.event.after===source&&actual.event.created===false
        &&actual.event.deleted===false&&actual.event.forced===false&&actual.native?.actor_id===p.owner_id
        &&actual.native.id===Number(id)&&actual.native.status==='in_progress','observation_predecessor_changed');
    }
  }
}
function terminalReads(base,{sleep=ms=>new Promise(r=>setTimeout(r,ms))}={}){
  // The legacy1505 continuation keeps its original shared phase ceiling. Do
  // not multiply it by the common transport's newer per-request read ceiling.
  base.disableTransientReads?.();
  let remaining=2;
  const read=async(action,label)=>{
    while(true){
      try{return await action();}
      catch(error){
        if(error?.code!=='api_http_503'||remaining===0){if(error&&typeof error==='object')error.terminalReadScope=label;throw error;}
        remaining--;await sleep(1000);
      }
    }
  };
  const api=(method,path,body,raw=false)=>method==='GET'?read(()=>base(method,path,body,raw),path.replace(release.API_ROOT+'/','')):base(method,path,body,raw);
  api.jobLog=id=>read(()=>base.jobLog(id),'job_log');api.artifact=meta=>read(()=>base.artifact(meta),'artifact');return api;
}
async function resumeTerminal({env,event,api,prepare=false,proofFile=null,readOptions={}}){
  if(env.GITHUB_REF==='refs/heads/ops/close-pr1751-heartbeat-exact-20261127')
    return require('./release_slot_1751_terminal').resume({env,event,api,prepare,proofFile});
  if(env.GITHUB_REF==='refs/heads/ops/recover-pr1701-terminal-20261125')
    return require('./release_slot_1701_recovery').resume({env,event,api,prepare,proofFile});
  if(env.GITHUB_REF==='refs/heads/'+release.PUBLISHER_BODY_RECOVERY.branch)
    return resumePublisherBodyTerminal({env,event,api,prepare,proofFile});
  if(env.GITHUB_REF==='refs/heads/'+release.PUBLISHER_TIMESTAMP_RECOVERY.branch)
    return resumePublisherBodyTerminal({env,event,api,prepare,proofFile},release.PUBLISHER_TIMESTAMP_RECOVERY);
  if(env.GITHUB_REF==='refs/heads/'+release.OBSERVER_TERMINAL_RECOVERY.branch)
    return resumePublisherBodyTerminal({env,event,api,prepare,proofFile},release.OBSERVER_TERMINAL_RECOVERY);
  if(env.GITHUB_REF==='refs/heads/'+release.PRIOR_WAVE_RECOVERY.branch)
    return resumePriorWaveTerminal({env,event,api,prepare,proofFile});
  if(release.unpublishedTerminalProfileForRef(env.GITHUB_REF))
    return resumeUnpublishedTerminal({env,event,api,prepare,proofFile});
  if(event?.before===release.GATE_RECOVERY.before)
    return resumeGateTerminal({env,event,api,prepare,proofFile});
  api=terminalReads(api,readOptions);
  const p=release.TERMINAL_RECOVERY,root=release.API_ROOT;
  const get=path=>api('GET',root+path);
  requireValue(env.GITHUB_REPOSITORY===REPOSITORY&&env.GITHUB_EVENT_NAME==='push'
    &&env.GITHUB_REF==='refs/heads/'+p.branch&&env.GITHUB_WORKFLOW_REF===REPOSITORY+'/'+CLOSER+'@refs/heads/'+p.branch
    &&env.GITHUB_JOB==='release-slot-recovery'&&env.GITHUB_RUN_ATTEMPT==='1'
    &&sha(env.GITHUB_SHA)&&env.GITHUB_SHA!==p.sha&&/^[1-9][0-9]*$/.test(env.GITHUB_RUN_ID||'')
    &&event?.repository?.full_name===REPOSITORY&&event.ref===env.GITHUB_REF&&event.after===env.GITHUB_SHA
    &&event.before===p.read_failure_sha&&event.created===false&&event.deleted===false&&event.forced===false,
    'untrusted_terminal_continuation');
  const runId=String(env.GITHUB_RUN_ID),source=env.GITHUB_SHA;
  const main=async()=>requireValue((await get('/git/ref/heads/main'))?.object?.sha===p.sha,'main_changed');
  await main();
  const native=await get('/actions/runs/'+runId);
  release.runIdentity(native,{id:runId,attempt:1,head:source,workflow:CLOSER,event:'push',branch:p.branch,completed:false});
  requireValue(['queued','in_progress'].includes(native.status)&&native.actor?.id===p.owner_id,'untrusted_terminal_continuation');
  const nativeJobs=release.boundedList(await get('/actions/runs/'+runId+'/attempts/1/jobs?per_page=100'),'jobs','incomplete_continuation_jobs');
  const executing=nativeJobs.filter(j=>j.name==='release-slot-recovery');
  requireValue(executing.length===1&&executing[0].run_id===Number(runId)&&executing[0].run_attempt===1
    &&executing[0].head_sha===source&&executing[0].status==='in_progress'&&executing[0].conclusion===null
    &&id(executing[0].runner_id),'continuation_job_not_active');
  const relation=await get('/compare/'+p.read_failure_sha+'...'+source+'?per_page=1');
  requireValue(relation?.status==='ahead'&&relation.merge_base_commit?.sha===p.read_failure_sha,'recovery_source_changed');
  await continuationPredecessors(api);
  const ci=release.boundedList(await get('/actions/runs?head_sha='+source+'&per_page=100'),'workflow_runs','incomplete_recovery_ci');
  for(const [name,path]of [['Regression tests',PREFIX+'regression-tests.yml'],['Retired domain guard',PREFIX+'retired-domain-guard.yml']]){
    const matches=ci.filter(r=>r.name===name&&r.event==='pull_request');
    requireValue(matches.length===1&&matches[0].path===path&&matches[0].head_sha===source&&matches[0].head_repository?.full_name===REPOSITORY
      &&matches[0].run_attempt===1&&matches[0].status==='completed'&&matches[0].conclusion==='success','recovery_ci_unconfirmed');
  }
  const original=await release.readRecord(api,p.commit);
  requireValue(original.blob===p.blob&&original.record_digest===p.record_digest,'original_terminal_changed');
  const record=release.clone(original.record),r=record.repository_release;
  r.closure.run_id=runId;r.closure.job='release-slot-recovery';
  r.closure.recovery={source_sha:source,original_commit:p.commit,original_blob:p.blob,
    original_record_digest:p.record_digest,original_run_id:p.run_id,original_job_id:p.job_id};
  const failure=await release.authenticateFailedTerminal(api,record);
  const originalCode=await get('/contents/tools/release_slot_close.js?ref='+p.sha);
  requireValue(originalCode?.sha==='66cf67b48a40517dc4b2afd38b891c5396baeefe','original_terminal_source_changed');
  requireValue(typeof api.jobLog==='function','original_terminal_log_unavailable');
  recoveryLog(await api.jobLog(p.job_id));
  const meta=await release.findArtifact(api,failure.run,release.publicationName('pending_terminal',p.run_id,1));
  const proof=await release.artifactJson(api,meta,release.PUBLICATION_FILE,failure.run,meta.name);
  release.validatePublication(proof,original.record);
  requireValue(proof.blob===p.blob,'original_terminal_changed');
  await release.requireAncestry(api,proof.commit,p.commit);
  const c={sha:p.sha,deploy:Number(r.release.run_id),run:Number(p.run_id),configure:'skipped',activation:false,terminalRecovery:true};
  const pr=await get('/pulls/'+p.pr),b=binding(pr,p.sha);
  requireValue(release.same(bindingSnapshot(b),r.closure.binding),'binding_changed');
  const endpoint='/issues/comments/'+p.comment_id;
  const active=async()=>requireValue(recordState(await get(endpoint),b)==='active','prepared_terminal_already_released');
  const gates=async()=>{
    const observed=await selectReleaseRuns(await get('/actions/runs?head_sha='+p.sha+'&per_page=100'),c,get),s=observed.runs;
    requireValue(gateState(s,c)==='ready'&&!observed.waiting&&release.same(gateReferences(s),r.closure.gates),'gates_changed');
    verifyConfigure(await get('/actions/runs/'+p.run_id+'/attempts/1/jobs?per_page=100'),c);
    const activation=s.workflow_runs.find(x=>x.path===PREFIX+ACTIVATION.file&&x.event==='workflow_run');
    verifyActivation(await get('/actions/runs/'+activation.id+'/attempts/1/jobs?per_page=100'),activation,c,
      s.workflow_runs.find(x=>x.path===PREFIX+'modeled-conversion-monitor.yml'&&x.event==='workflow_run')?.id);
  };
  await gates();await release.deploymentProof(api,release.installationReceipt(record));
  verifyTelemetry(record,await api('GET',root+'/contents/ops_status.json?ref=diagnostics',undefined,true),c);
  await active();await main();
  const location=await release.readRecord(api);
  if(prepare){
    requireValue(location.blob===original.blob&&location.record_digest===p.record_digest,'prepared_result_changed');
    const saved=await publishDiagnostics(api,record,location);
    if(proofFile)release.saveJson(proofFile,release.publicationProof(record,saved,runId,1));
    return {publication_artifact:release.publicationName('pending_terminal',runId,1),
      publication_file:proofFile||'',record_digest:release.digest(record)};
  }
  requireValue(env.PREPARED_RECORD_DIGEST===release.digest(record)&&release.same(location.record,record),'prepared_result_changed');
  await release.authenticatePublication(api,location);
  await gates();requireValue(release.same(bindingSnapshot(binding(await get('/pulls/'+p.pr),p.sha)),r.closure.binding),'binding_changed');
  const last=await release.readRecord(api);
  requireValue(last.blob===location.blob&&last.record_digest===location.record_digest,'deployment_result_changed');
  await main();await active();
  let written;try{written=await api('PATCH',root+endpoint,{body:b.released});}catch{throw new Refusal('write_unknown');}
  requireValue(written?.id===p.comment_id&&written.body===b.released,'write_unknown');
  let back;try{back=await get(endpoint);}catch{throw new Refusal('write_unknown');}
  requireValue(back?.id===p.comment_id&&back.body===b.released,'write_unknown');return 'released';
}
async function resumeGateTerminal({env,event,api,prepare=false,proofFile=null,
  sleep=ms=>new Promise(r=>setTimeout(r,ms)),now=Date.now}){
  const p=release.GATE_RECOVERY,root=release.API_ROOT,get=path=>api('GET',root+path);
  const x=await release.gateContinuationContext({env,event,api,workflow:CLOSER,job:'release-slot-recovery'});
  const c={sha:p.sha,deploy:Number(p.deploy),deployAttempt:2,run:Number(p.run_id),configure:'skipped',
    activation:false,terminalRecovery:true,gateRecovery:true};
  c.recovery=await readRecovery(get,c);
  const snapshot=async()=>{
    const observed=await selectReleaseRuns(await get('/actions/runs?head_sha='+p.sha+'&per_page=100'),c,get);
    requireValue(gateState(observed.runs,c)==='ready'&&!observed.waiting,'gates_changed');
    verifyConfigure(await get('/actions/runs/'+p.run_id+'/attempts/1/jobs?per_page=100'),c);
    const a=observed.runs.workflow_runs.find(r=>r.path===PREFIX+ACTIVATION.file&&r.event==='workflow_run');
    verifyActivation(await get('/actions/runs/'+a.id+'/attempts/1/jobs?per_page=100'),a,c,
      observed.runs.workflow_runs.find(r=>r.path===PREFIX+'modeled-conversion-monitor.yml'&&r.event==='workflow_run')?.id);
    return observed.runs;
  };
  // Wait only for the one original native push child. Never start/retry a gate.
  const deadline=now()+3*60*1000;let tls;
  while(true){
    const rows=release.boundedList(await get('/actions/runs?head_sha='+x.source+'&per_page=100'),'workflow_runs','incomplete_continuation_runs');
    const found=rows.filter(r=>r.path===p.tls_workflow&&r.event==='push'&&r.head_branch===p.branch);
    requireValue(found.length<=1,'ambiguous_tls_continuation');
    if(found.length&&found[0].status==='completed'){
      tls=await release.continuationTls(api,String(found[0].id),x.source);break;
    }
    if(found.length)requireValue(['queued','in_progress'].includes(found[0].status)&&found[0].conclusion===null,'tls_continuation_unconfirmed');
    requireValue(now()<deadline,'tls_continuation_deadline');await sleep(Math.min(5000,deadline-now()));
  }
  const gates=await snapshot(),record=release.clone(x.original.record),r=record.repository_release;
  r.phase='pending_terminal';
  r.closure={run_id:x.runId,run_attempt:1,job:'release-slot-recovery',terminal_step:release.TERMINAL_STEP,
    binding:bindingSnapshot(x.b),expected_terminal:x.b.released,
    gates:gateReferences(gates).map(g=>g.path===p.tls_workflow?{path:p.tls_workflow,
      run_id:String(tls.id),run_attempt:1,head_sha:x.source,conclusion:'success'}:g),
    recovery:{kind:'unstarted_tls_v1',source_sha:x.source,original_commit:p.commit,original_blob:p.blob,
      original_record_digest:p.record_digest,original_run_id:p.run_id,original_job_id:p.job_id,tls_run_id:String(tls.id)}};
  release.validateRelease(record);await release.authenticateFailedTerminal(api,record);
  verifyTelemetry(record,await api('GET',root+'/contents/ops_status.json?ref=diagnostics',undefined,true),c);
  const active=async()=>{
    requireValue((await get('/git/ref/heads/main'))?.object?.sha===p.sha,'main_changed');
    requireValue(release.same(bindingSnapshot(binding(await get('/pulls/'+p.pr),p.sha)),r.closure.binding),'binding_changed');
    requireValue(recordState(await get('/issues/comments/'+p.comment_id),x.b)==='active','prepared_terminal_already_released');
  };
  await active();const current=await release.readRecord(api);
  if(prepare){
    requireValue(current.blob===p.blob&&current.record_digest===p.record_digest,'prepared_result_changed');
    await release.requireAncestry(api,p.commit,current.commit);
    const saved=await publishDiagnostics(api,record,current);
    if(proofFile)release.saveJson(proofFile,release.publicationProof(record,saved,x.runId,1));
    return {publication_artifact:release.publicationName('pending_terminal',x.runId,1),
      publication_file:proofFile||'',record_digest:release.digest(record)};
  }
  requireValue(env.PREPARED_RECORD_DIGEST===release.digest(record)&&release.same(current.record,record),'prepared_result_changed');
  await release.authenticatePublication(api,current);
  const lastGates=await snapshot();
  requireValue(release.same(gateReferences(lastGates),gateReferences(gates)),'gates_changed');
  const last=await release.readRecord(api);
  requireValue(last.blob===current.blob&&last.record_digest===current.record_digest,'deployment_result_changed');await active();
  let written;try{written=await api('PATCH',root+'/issues/comments/'+p.comment_id,{body:x.b.released});}
  catch{throw new Refusal('write_unknown');}
  requireValue(written?.id===p.comment_id&&written.body===x.b.released,'write_unknown');
  let back;try{back=await get('/issues/comments/'+p.comment_id);}catch{throw new Refusal('write_unknown');}
  requireValue(back?.id===p.comment_id&&back.body===x.b.released,'write_unknown');return 'released';
}
function publisherBodyRecord(record,b){
  const p=release.PUBLISHER_BODY_RECOVERY;
  requireValue(release.same(bindingSnapshot(b),{pr:p.pr,head_sha:p.head_sha,comment_id:p.comment_id,
    owner_id:p.owner_id,updated_at:p.updated_at})&&record?.id===p.comment_id&&record.user?.id===p.owner_id
    &&record.issue_url==='https://api.github.com/repos/'+REPOSITORY+'/issues/1122'
    &&['OWNER','MEMBER','COLLABORATOR'].includes(record.author_association),'foreign_record');
  requireValue(record.updated_at===p.updated_at&&typeof record.body==='string'
    &&Buffer.byteLength(record.body,'utf8')===p.body_bytes
    &&require('node:crypto').createHash('sha256').update(record.body,'utf8').digest('hex')===p.body_sha256,
    'publisher_body_changed');return 'active';
}
async function resumePublisherBodyTerminal({env,event,api,prepare=false,proofFile=null},p=release.PUBLISHER_BODY_RECOVERY){
  const root=release.API_ROOT,get=q=>api('GET',root+q);
  const ref='refs/heads/'+p.branch,source=env.GITHUB_SHA,runId=env.GITHUB_RUN_ID;
  requireValue(env.GITHUB_REPOSITORY===REPOSITORY&&env.GITHUB_EVENT_NAME==='push'&&env.GITHUB_REF===ref
    &&env.GITHUB_WORKFLOW_REF===REPOSITORY+'/'+CLOSER+'@'+ref&&env.GITHUB_JOB==='release-slot-recovery'
    &&env.GITHUB_RUN_ATTEMPT==='1'&&env.GITHUB_ACTOR==='pyatkoff'&&env.GITHUB_TRIGGERING_ACTOR==='pyatkoff'
    &&sha(source)&&source!==p.sha&&/^[1-9][0-9]*$/.test(runId||'')&&id(Number(runId))
    &&event?.repository?.full_name===REPOSITORY&&event.repository.id===1342493152
    &&event.sender?.id===p.owner_id&&event.sender.login==='pyatkoff'
    &&event.ref===ref&&event.after===source&&event.before==='0'.repeat(40)
    &&event.created===true&&event.deleted===false&&event.forced===false,'untrusted_publisher_body_continuation');
  const main=async()=>requireValue((await get('/git/ref/heads/main'))?.object?.sha===p.sha,'main_changed');
  await main();
  const native=await get('/actions/runs/'+runId);
  release.runIdentity(native,{id:runId,attempt:1,head:source,workflow:CLOSER,event:'push',branch:p.branch,completed:false});
  requireValue(['queued','in_progress'].includes(native.status)&&native.conclusion===null
    &&native.actor?.id===p.owner_id&&native.triggering_actor?.id===p.owner_id,'publisher_continuation_not_active');
  const jobs=release.boundedList(await get('/actions/runs/'+runId+'/attempts/1/jobs?per_page=100'),
    'jobs','incomplete_publisher_continuation_jobs');
  const own=jobs.filter(j=>j.name==='release-slot-recovery');
  requireValue(jobs.length===3&&own.length===1&&own[0].run_id===native.id&&own[0].run_attempt===1
    &&own[0].head_sha===source&&own[0].status==='in_progress'&&own[0].conclusion===null
    &&id(own[0].runner_id)&&Array.isArray(own[0].steps)
    &&['configure','release-slot'].every(name=>{const rows=jobs.filter(j=>j.name===name);return rows.length===1
      &&rows[0].run_id===native.id&&rows[0].run_attempt===1&&rows[0].head_sha===source
      &&rows[0].status==='completed'&&rows[0].conclusion==='skipped'&&Array.isArray(rows[0].steps)&&rows[0].steps.length===0;}),
    'publisher_continuation_not_active');
  const runs=release.boundedList(await get('/actions/workflows/modeled-conversion-value-export.yml/runs?branch='+p.branch+'&event=push&per_page=100'),
    'workflow_runs','incomplete_continuation_runs');
  requireValue(runs.length===1&&String(runs[0].id)===runId&&runs[0].head_sha===source
    &&runs[0].run_attempt===1,'replayed_terminal_continuation');
  requireValue((await get('/git/ref/heads/'+p.branch))?.object?.sha===source,'publisher_recovery_source_changed');
  const sourceFiles=await release.publisherBodySource(api,source,null,{local:true,profile:p});
  const proof=await release.failedPublisherBodyTerminal(api,p),original=proof.original,b=proof.binding;
  const active=async()=>{
    await main();
    requireValue(release.same(bindingSnapshot(binding(await get('/pulls/'+p.pr),p.sha)),bindingSnapshot(b)),'binding_changed');
    const current=await get('/issues/comments/'+p.comment_id);
    if(p===release.OBSERVER_TERMINAL_RECOVERY){
      requireValue(recordState(current,b)==='active','prepared_terminal_already_released');
    }else if(p===release.PUBLISHER_TIMESTAMP_RECOVERY){
      requireValue(recordState(current,{...b,updated_at:p.active_updated_at})==='active','publisher_timestamp_changed');
    }else requireValue(publisherBodyRecord(current,b)==='active','publisher_body_changed');
  };
  await active();await release.requireOps(api,p.sha);
  const record=release.clone(original.record),r=record.repository_release;
  // Preserve the optional runtime observation as unobserved; no new baseline is asserted.
  r.phase='pending_terminal';
  r.closure={run_id:runId,run_attempt:1,job:'release-slot-recovery',terminal_step:release.TERMINAL_STEP,
    binding:bindingSnapshot(b),expected_terminal:b.released,gates:gateReferences(proof.snapshot),
    recovery:{...release.publisherRecoveryEvidence(p),source_sha:source,source_files:sourceFiles,
      original_commit:p.commit,original_blob:p.blob,original_record_digest:p.record_digest,
      original_run_id:p.run_id,original_job_id:p.job_id}};
  release.validateRelease(record);
  const location=await release.readRecord(api);
  if(prepare){
    requireValue(location.blob===p.blob&&location.record_digest===p.record_digest,'prepared_result_changed');
    await release.requireAncestry(api,p.commit,location.commit);await active();
    const saved=await publishDiagnostics(api,record,location);
    if(proofFile)release.saveJson(proofFile,release.publicationProof(record,saved,runId,1));
    return {publication_artifact:release.publicationName('pending_terminal',runId,1),
      publication_file:proofFile||'',record_digest:release.digest(record)};
  }
  requireValue(env.PREPARED_RECORD_DIGEST===release.digest(record)&&release.same(location.record,record),'prepared_result_changed');
  await release.authenticatePublication(api,location);
  const lastProof=await release.failedPublisherBodyTerminal(api,p);
  requireValue(release.same(gateReferences(lastProof.snapshot),r.closure.gates),'gates_changed');
  const last=await release.readRecord(api);
  requireValue(last.blob===location.blob&&last.record_digest===location.record_digest,'deployment_result_changed');
  await release.requireOps(api,p.sha);await active();
  // One final PATCH to the original record; no short-BUSY normalization or second publisher.
  let written;try{written=await api('PATCH',root+'/issues/comments/'+p.comment_id,{body:b.released});}
  catch{throw new Refusal('write_unknown');}
  requireValue(written?.id===p.comment_id&&written.body===b.released,'write_unknown');
  try{const back=await get('/issues/comments/'+p.comment_id);
    requireValue(recordState(back,b)==='released','write_unknown');}
  catch{throw new Refusal('write_unknown');}return 'released';
}
async function resumePriorWaveTerminal({env,event,api,prepare=false,proofFile=null}){
  const p=release.PRIOR_WAVE_RECOVERY,root=release.API_ROOT,get=path=>api('GET',root+path);
  const ref='refs/heads/'+p.branch,source=env.GITHUB_SHA;
  requireValue(env.GITHUB_REPOSITORY===REPOSITORY&&env.GITHUB_EVENT_NAME==='push'&&env.GITHUB_REF===ref
    &&env.GITHUB_WORKFLOW_REF===REPOSITORY+'/'+CLOSER+'@'+ref&&env.GITHUB_JOB==='release-slot-recovery'
    &&env.GITHUB_RUN_ATTEMPT==='1'&&sha(source)&&source!==p.sha&&/^[1-9][0-9]*$/.test(env.GITHUB_RUN_ID||'')
    &&event?.repository?.full_name===REPOSITORY&&event.ref===ref&&event.after===source
    &&event.before==='0'.repeat(40)&&event.created===true&&event.deleted===false&&event.forced===false,
    'untrusted_unpublished_terminal_continuation');
  const main=async()=>requireValue((await get('/git/ref/heads/main'))?.object?.sha===p.sha,'main_changed');
  await main();
  const runId=String(env.GITHUB_RUN_ID),native=await get('/actions/runs/'+runId);
  release.runIdentity(native,{id:runId,attempt:1,head:source,workflow:CLOSER,event:'push',branch:p.branch,completed:false});
  requireValue(['queued','in_progress'].includes(native.status)&&native.actor?.id===p.owner_id,'unpublished_continuation_not_active');
  const nativeJobs=release.boundedList(await get('/actions/runs/'+runId+'/attempts/1/jobs?per_page=100'),
    'jobs','incomplete_unpublished_continuation_jobs');
  const own=nativeJobs.filter(j=>j.name==='release-slot-recovery');
  requireValue(nativeJobs.length===3&&own.length===1&&own[0].run_id===native.id&&own[0].run_attempt===1
    &&own[0].head_sha===source&&own[0].status==='in_progress'&&own[0].conclusion===null&&id(own[0].runner_id)
    &&['configure','release-slot'].every(n=>{const rows=nativeJobs.filter(j=>j.name===n);return rows.length===1
      &&rows[0].run_id===native.id&&rows[0].head_sha===source&&rows[0].status==='completed'
      &&rows[0].conclusion==='skipped'&&Array.isArray(rows[0].steps)&&rows[0].steps.length===0;}),'unpublished_continuation_not_active');
  const branchRuns=release.boundedList(await get('/actions/workflows/modeled-conversion-value-export.yml/runs?branch='+p.branch+'&event=push&per_page=100'),
    'workflow_runs','incomplete_continuation_runs');
  requireValue(branchRuns.length===1&&String(branchRuns[0].id)===runId&&branchRuns[0].head_sha===source
    &&branchRuns[0].run_attempt===1,'replayed_terminal_continuation');
  requireValue((await get('/git/ref/heads/'+p.branch))?.object?.sha===source,'recovery_source_changed');
  const relation=await get('/compare/'+p.sha+'...'+source+'?per_page=1');
  requireValue(relation?.status==='ahead'&&relation.merge_base_commit?.sha===p.sha,'recovery_source_changed');
  const ci=release.boundedList(await get('/actions/runs?head_sha='+source+'&per_page=100'),
    'workflow_runs','incomplete_recovery_ci');
  for(const [name,path]of [['Regression tests',PREFIX+'regression-tests.yml'],['Retired domain guard',PREFIX+'retired-domain-guard.yml']]){
    const rows=ci.filter(r=>r.name===name&&r.event==='pull_request');
    requireValue(rows.length===1&&rows[0].path===path&&rows[0].head_sha===source&&rows[0].head_repository?.full_name===REPOSITORY
      &&rows[0].run_attempt===1&&rows[0].status==='completed'&&rows[0].conclusion==='success','recovery_ci_unconfirmed');
  }
  const proof=await release.failedPriorWaveTerminal(api),original=proof.original;
  const pr=await get('/pulls/'+p.pr),b=binding(pr,p.sha),q=p.previous;
  requireValue(b&&release.same(bindingSnapshot(b),{pr:p.pr,head_sha:p.head_sha,comment_id:p.comment_id,
    owner_id:p.owner_id,updated_at:p.updated_at}),'binding_changed');
  const previous={...proof.previousBinding,released:q.terminal};
  const active=async(oldReleased=false)=>{
    await main();
    requireValue(release.same(bindingSnapshot(binding(await get('/pulls/'+p.pr),p.sha)),bindingSnapshot(b)), 'binding_changed');
    requireValue(release.same(bindingSnapshot(binding(await get('/pulls/'+q.pr),q.sha)),bindingSnapshot(previous)), 'previous_binding_changed');
    requireValue(recordState(await get('/issues/comments/'+p.comment_id),b)==='active','prepared_terminal_already_released');
    requireValue(recordState(await get('/issues/comments/'+q.comment_id),previous)===(oldReleased?'released':'active'),
      'previous_publisher_changed');
  };
  await active();await release.requireOps(api,p.sha);
  const record=release.clone(original.record),r=record.repository_release;
  r.phase='pending_terminal';
  r.closure={run_id:runId,run_attempt:1,job:'release-slot-recovery',terminal_step:release.TERMINAL_STEP,
    binding:bindingSnapshot(b),expected_terminal:b.released,gates:gateReferences(proof.snapshot),
    recovery:{kind:'prior_failed_wave_v1',source_sha:source,original_commit:p.commit,original_blob:p.blob,
      original_record_digest:p.record_digest,original_run_id:p.run_id,original_job_id:p.job_id,superseded:release.clone(q)}};
  release.validateRelease(record);
  const location=await release.readRecord(api);
  if(prepare){
    requireValue(location.blob===p.blob&&location.record_digest===p.record_digest,'prepared_result_changed');
    await release.requireAncestry(api,p.commit,location.commit);await active();
    const saved=await publishDiagnostics(api,record,location);
    if(proofFile)release.saveJson(proofFile,release.publicationProof(record,saved,runId,1));
    return {publication_artifact:release.publicationName('pending_terminal',runId,1),publication_file:proofFile||'',record_digest:release.digest(record)};
  }
  requireValue(env.PREPARED_RECORD_DIGEST===release.digest(record)&&release.same(location.record,record),'prepared_result_changed');
  await release.authenticatePublication(api,location);
  const lastProof=await release.failedPriorWaveTerminal(api);
  requireValue(release.same(gateReferences(lastProof.snapshot),r.closure.gates),'gates_changed');
  const last=await release.readRecord(api);
  requireValue(last.blob===location.blob&&last.record_digest===location.record_digest,'deployment_result_changed');
  await release.requireOps(api,p.sha);await active();
  // Ordered, not atomic: an unknown first mutation must never release the current slot.
  const finish=async(bound,body)=>{
    let written;try{written=await api('PATCH',root+'/issues/comments/'+bound.comment_id,{body});}
    catch{throw new Refusal('write_unknown');}
    requireValue(written?.id===bound.comment_id&&written.body===body,'write_unknown');
    let back;try{back=await get('/issues/comments/'+bound.comment_id);}catch{throw new Refusal('write_unknown');}
    requireValue(recordState(back,{...bound,released:body})==='released','write_unknown');
  };
  await finish(previous,q.terminal);
  // Recheck current main and both bindings/records after the earlier superseded write.
  await active(true);
  await finish(b,b.released);return 'released';
}
async function resumeUnpublishedTerminal({env,event,api,prepare=false,proofFile=null}){
  const p=release.unpublishedTerminalProfileForRef(env.GITHUB_REF)||release.UNPUBLISHED_TERMINAL_RECOVERY,root=release.API_ROOT,get=path=>api('GET',root+path);
  const ref='refs/heads/'+p.branch,source=env.GITHUB_SHA;
  requireValue(env.GITHUB_REPOSITORY===REPOSITORY&&env.GITHUB_EVENT_NAME==='push'&&env.GITHUB_REF===ref
    &&env.GITHUB_WORKFLOW_REF===REPOSITORY+'/'+CLOSER+'@'+ref&&env.GITHUB_JOB==='release-slot-recovery'
    &&env.GITHUB_RUN_ATTEMPT==='1'&&sha(source)&&source!==p.sha&&/^[1-9][0-9]*$/.test(env.GITHUB_RUN_ID||'')
    &&event?.repository?.full_name===REPOSITORY&&event.ref===ref&&event.after===source
    &&event.before==='0'.repeat(40)&&event.created===true&&event.deleted===false&&event.forced===false,
    'untrusted_unpublished_terminal_continuation');
  const main=async()=>requireValue((await get('/git/ref/heads/main'))?.object?.sha===p.sha,'main_changed');
  await main();
  const runId=String(env.GITHUB_RUN_ID),native=await get('/actions/runs/'+runId);
  release.runIdentity(native,{id:runId,attempt:1,head:source,workflow:CLOSER,event:'push',branch:p.branch,completed:false});
  requireValue(['queued','in_progress'].includes(native.status)&&native.actor?.id===p.owner_id,'unpublished_continuation_not_active');
  const nativeJobs=release.boundedList(await get('/actions/runs/'+runId+'/attempts/1/jobs?per_page=100'),
    'jobs','incomplete_unpublished_continuation_jobs');
  const own=nativeJobs.filter(j=>j.name==='release-slot-recovery');
  requireValue(nativeJobs.length===3&&own.length===1&&own[0].run_id===native.id&&own[0].run_attempt===1
    &&own[0].head_sha===source&&own[0].status==='in_progress'&&own[0].conclusion===null&&id(own[0].runner_id)
    &&['configure','release-slot'].every(n=>{const rows=nativeJobs.filter(j=>j.name===n);return rows.length===1
      &&rows[0].run_id===native.id&&rows[0].head_sha===source&&rows[0].status==='completed'
      &&rows[0].conclusion==='skipped'&&Array.isArray(rows[0].steps)&&rows[0].steps.length===0;}),'unpublished_continuation_not_active');
  const relation=await get('/compare/'+p.sha+'...'+source+'?per_page=1');
  requireValue(relation?.status==='ahead'&&relation.merge_base_commit?.sha===p.sha,'recovery_source_changed');
  const ci=release.boundedList(await get('/actions/runs?head_sha='+source+'&per_page=100'),
    'workflow_runs','incomplete_recovery_ci');
  for(const [name,path]of [['Regression tests',PREFIX+'regression-tests.yml'],['Retired domain guard',PREFIX+'retired-domain-guard.yml']]){
    const rows=ci.filter(r=>r.name===name&&r.event==='pull_request');
    requireValue(rows.length===1&&rows[0].path===path&&rows[0].head_sha===source&&rows[0].head_repository?.full_name===REPOSITORY
      &&rows[0].run_attempt===1&&rows[0].status==='completed'&&rows[0].conclusion==='success','recovery_ci_unconfirmed');
  }
  const original=await release.failedUnpublishedTerminal(api,p),pr=await get('/pulls/'+p.pr),b=binding(pr,p.sha);
  requireValue(b&&release.same(bindingSnapshot(b),original.record.repository_release.closure.binding),'binding_changed');
  const active=async()=>requireValue(recordState(await get('/issues/comments/'+p.comment_id),b)==='active','prepared_terminal_already_released');
  await active();await release.requireOps(api,p.sha);await main();
  const record=release.clone(original.record),r=record.repository_release;
  r.closure.run_id=runId;r.closure.job='release-slot-recovery';
  r.closure.recovery={kind:'unpublished_terminal_v1',source_sha:source,original_commit:p.commit,original_blob:p.blob,
    original_record_digest:p.record_digest,original_run_id:p.run_id,original_job_id:p.job_id};
  release.validateRelease(record);
  const location=await release.readRecord(api);
  if(prepare){
    requireValue(location.blob===p.blob&&location.record_digest===p.record_digest,'prepared_result_changed');
    await active();await main();
    const saved=await publishDiagnostics(api,record,location);
    if(proofFile)release.saveJson(proofFile,release.publicationProof(record,saved,runId,1));
    return {publication_artifact:release.publicationName('pending_terminal',runId,1),publication_file:proofFile||'',record_digest:release.digest(record)};
  }
  requireValue(env.PREPARED_RECORD_DIGEST===release.digest(record)&&release.same(location.record,record),'prepared_result_changed');
  await release.authenticatePublication(api,location);
  // Every original gate and binding is read again before the one terminal write.
  await release.failedUnpublishedTerminal(api,p);
  requireValue(release.same(bindingSnapshot(binding(await get('/pulls/'+p.pr),p.sha)),r.closure.binding),'binding_changed');
  const last=await release.readRecord(api);
  requireValue(last.blob===location.blob&&last.record_digest===location.record_digest,'deployment_result_changed');
  await release.requireOps(api,p.sha);await active();await main();
  let written;try{written=await api('PATCH',root+'/issues/comments/'+p.comment_id,{body:b.released});}
  catch{throw new Refusal('write_unknown');}
  requireValue(written?.id===p.comment_id&&written.body===b.released,'write_unknown');
  let back;try{back=await get('/issues/comments/'+p.comment_id);}catch{throw new Refusal('write_unknown');}
  requireValue(back?.id===p.comment_id&&back.body===b.released,'write_unknown');return 'released';
}
module.exports = { REQUIRED, CLOSER, ACTIVATION, context, binding, gateState, selectPreviousFailedWave, recordState, verifyTelemetry,
  publisherBodyRecord,resumePublisherBodyTerminal,
  resumeUnpublishedTerminal,resumePriorWaveTerminal,
  recoveryLog,resumeTerminal,resumeGateTerminal,terminalReads,
  interfaceTerminalRecord,interfaceActivation,interfacePublicationCommit,verifyInterfaceWave,verifyInterfaceReader,verifyInterfaceProducer,requireInterfaceBinding,
  verifyInterfaceTerminal, verifyConfigure, verifyActivation, closeRelease, makeApi, INSTALL_JOBS, VERIFY_STEPS, stepResult, copiedExecution,
  deploymentHistory, admitVerification, selectRecoveryRuns, selectReleaseRuns, stageStatus, bindingSnapshot, gateReferences,
  onlyMetadataSteps,verifyUnchangedJobs,prepareRecord,PUBLIC_DIAGNOSTIC_JSON,diagnosticsTree,publishDiagnostics,
  publishPending,resumePublication };
if (typeof require === 'function' && require.main === module) {
  (async () => {
    const mode=process.argv.slice(2);
    if(mode.length) {
      if(['--prepare-terminal-continuation','--finish-terminal-continuation'].includes(mode[0])){
        const args=release.argumentsOf(mode,[mode[0]]),env=process.env;
        requireValue(release.keys(args,mode[0]==='--prepare-terminal-continuation'?['command','proof']:['command']),'invalid_arguments');
        const run=env.GITHUB_REF==='refs/heads/ops/recover-pr1921-terminal-20261208'?require('./release_slot_1921_recovery').close:resumeTerminal;
        const result=await run({env,event:release.readJson(env.GITHUB_EVENT_PATH),api:makeApi(env.GITHUB_TOKEN),
          prepare:mode[0]==='--prepare-terminal-continuation',proofFile:args.proof||null});
        release.outputs(typeof result==='string'?{release_slot:result}:result);return;
      }
      if(['--publish-pending','--resume-publication','--prepare-closure'].includes(mode[0])){
        const args=release.argumentsOf(mode,[mode[0]]),env=process.env,event=release.readJson(env.GITHUB_EVENT_PATH),
          api=makeApi(env.GITHUB_TOKEN);
        requireValue(release.keys(args,mode[0]==='--publish-pending'?['command','record','proof']:['command','proof']),'invalid_arguments');
        const result=mode[0]==='--publish-pending'
          ?await publishPending({env,event,api,record:release.readJson(args.record),proofFile:args.proof})
          :mode[0]==='--resume-publication'?await resumePublication({env,event,api,proofFile:args.proof})
          :await closeRelease({env,event,api,sleep:ms=>new Promise(resolve=>setTimeout(resolve,ms)),prepare:true,proofFile:args.proof});
        release.outputs(typeof result==='string'?{release_slot:result,publication_artifact:'',publication_file:'',record_digest:''}:result);return;
      }
      requireValue(mode.length===1&&['--admit-verification','--stage-status'].includes(mode[0]),'invalid_mode');
      const result=mode[0]==='--stage-status'?stageStatus(process.env):await admitVerification({env:process.env,api:makeApi(process.env.GITHUB_TOKEN)});
      if(mode[0]==='--stage-status')process.stdout.write(JSON.stringify(result)+'\n');
      else for(const [key,value] of Object.entries(result))process.stdout.write(key+'='+String(value)+'\n');
      return;
    }
    const api=makeApi(process.env.GITHUB_TOKEN);
    requireValue(/^[0-9a-f]{64}$/.test(process.env.PREPARED_RECORD_DIGEST||''),'prepared_result_missing');
    let event;
    try { event = JSON.parse(require('node:fs').readFileSync(process.env.GITHUB_EVENT_PATH, 'utf8')); }
    catch { throw new Refusal('invalid_event'); }
    const result = await closeRelease({ env: process.env, event, api,
      sleep: ms => new Promise(resolve => setTimeout(resolve, ms)) });
    process.stdout.write('release_slot=' + result + '\n');
  })().catch(error => {
    process.stderr.write('release_slot=held reason=' + (error instanceof Refusal||error instanceof release.Refusal ? error.code : 'internal_failure') + '\n');
    if(typeof error?.terminalReadScope==='string'&&/^[a-z0-9_.?=&/:-]{1,250}$/i.test(error.terminalReadScope))
      process.stderr.write('terminal_read_scope='+error.terminalReadScope+'\n');
    if (error instanceof Refusal && error.code === 'gate_deadline' && Array.isArray(error.pending))
      process.stderr.write('release_slot_pending=' + JSON.stringify(error.pending) + '\n');
    process.exitCode = 1;
  });
}



