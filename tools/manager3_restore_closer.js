'use strict';

// Rehearse only the existing release-slot prepare step. No CLI, writer,
// artifact publication, GITHUB_OUTPUT or instruction to finish the slot.
const R = require('./deployment_release');
const C = require('./release_slot_close');
const {checkCheckout} = require('./manager3_restore_verify');
const {withRestoreBuild} = require('./manager3_restore_history');
const checkout = 'Checkout exact installed release tools without persisted credentials';
const prepare = 'Prepare the exact release proof before terminal publication';

async function activePreparation(get, c, started) {
  const jobs = await get('/actions/runs/' + c.run + '/attempts/1/jobs?per_page=100');
  C.verifyConfigure(jobs, c);
  C.verifyInterfaceTerminal(jobs, c);
  const job = jobs.jobs.find(j => j.name === 'release-slot');
  const steps = [...job.steps].sort((a,b) => a.number - b.number);
  const names = ['Set up job', checkout, prepare, R.TERMINAL_BINDING_STEP, R.TERMINAL_STEP,
    'Post ' + checkout, 'Complete job'];
  const current = steps[2];
  R.requireValue(Number.isSafeInteger(job.id) && job.id > 0 && R.stamp(job.started_at)
    && started <= job.started_at && job.completed_at === null
    && steps.length >= 5 && steps.every((s,i) => s.name === names[i] && s.number === i+1)
    && steps.slice(0,2).every((s,i) => s.status === 'completed' && s.conclusion === 'success'
      && R.stamp(s.started_at) && R.stamp(s.completed_at)
      && (i ? steps[i-1].completed_at : job.started_at) <= s.started_at && s.started_at <= s.completed_at)
    && current.status === 'in_progress' && current.conclusion === null && current.completed_at === null
    && R.stamp(current.started_at) && steps[1].completed_at <= current.started_at
    && steps.slice(3).every(s => ['pending','queued'].includes(s.status) && s.conclusion === null
      && s.started_at === null && s.completed_at === null), 'restore_closer_step');
  return {job_id:job.id, step_number:current.number, started_at:current.started_at};
}

async function prepareRestoreClosure({env, fetchImpl, build, restore, readAsset, observe}) {
  env = {...env};
  const event = R.readJson(env.GITHUB_EVENT_PATH);
  const c = C.context(env, event);
  R.requireValue(R.keys(restore, ['pin','writer_sha256','authority']), 'restore_closer_inputs');
  const {authority, ...expected} = restore;
  restore = {authority, ...R.clone(expected)};
  const repo = event.repository.id, parent = event.workflow_run;
  R.requireValue(typeof fetchImpl === 'function' && typeof observe === 'function'
    && typeof env.GITHUB_WORKSPACE === 'string' && env.GITHUB_WORKSPACE.startsWith('/')
    && env.GITHUB_JOB === 'release-slot' && env.GITHUB_WORKFLOW_SHA === c.sha
    && env.PREPARED_RECORD_DIGEST === undefined && !c.activation && !c.deployAttempt && c.configure === 'skipped'
    && Number.isSafeInteger(repo) && repo > 0 && String(repo) === env.GITHUB_REPOSITORY_ID
    && repo === parent.repository?.id && repo === parent.head_repository?.id
    && c.sha === restore?.pin?.merge && String(c.deploy) === restore?.pin?.run_id, 'restore_closer_context');

  // The default depth-one checkout identifies the runner. A separate,
  // independently supplied history must still prove both merge parents,
  // their exact trees, the package and the original bundled asset digests.
  checkCheckout(env.GITHUB_WORKSPACE, c.sha);
  const api = R.makeReadApi(env.GITHUB_TOKEN, fetchImpl);
  api.transientReads = false;
  const get = path => api('GET', R.API_ROOT + path);
  const current = async () => {
    const deployed = await get('/actions/runs/' + c.deploy);
    R.runIdentity(deployed, {id:c.deploy, attempt:1, head:c.sha, workflow:R.DEPLOY, event:'push'});
    R.requireValue(deployed.repository?.id === repo && deployed.head_repository?.id === repo
      && deployed.created_at === parent.created_at && deployed.run_started_at === parent.run_started_at
      && R.stamp(parent.updated_at) && deployed.updated_at === parent.updated_at
      && R.same(deployed.head_commit, parent.head_commit), 'restore_closer_parent');
    const {run} = await R.sourceContext(env, event, api, R.CLOSER);
    R.requireValue(R.stamp(run.run_started_at) && parent.updated_at <= run.run_started_at
      && run.repository?.id === repo && run.head_repository?.id === repo
      && run.display_title === 'deploy-proof:v1:' + c.deploy + ':1', 'restore_closer_origin');
    return activePreparation(get, c, run.run_started_at);
  };
  const preparation = await current();
  let started;
  const live = (...args) => {
    R.requireValue(started === undefined && args[1] === 'terminal_readback', 'restore_closer_challenge');
    started = performance.now();
    return observe(...args);
  };
  const {preview, history_receipt} = await withRestoreBuild(build, env.GITHUB_WORKSPACE, restore.pin, (repository, output) =>
    C.closeRelease({api, env, event, prepare:true,
      sleep:async () => { throw new R.Refusal('restore_closer_waiting'); },
      manager3:{repository, output, restore, readAsset, observe:live}}));
  R.requireValue(preview?.kind === 'manager3_restore' && preview.phase === 'restore_evidence_only'
    && preview.ready === false && preview.perform_actions === false && preview.baseline_eligible === false,
    'restore_closer_result');
  // Signature acquisition is an external round trip. Re-read the gates and
  // the active prepare job after it, while the original challenge is fresh.
  const latest = await C.selectReleaseRuns(await get('/actions/runs?head_sha=' + c.sha + '&per_page=100'), c, get);
  R.requireValue(!latest.waiting && C.gateState(latest.runs, c) === 'ready'
    && R.same(C.gateReferences(latest.runs), preview.gates), 'restore_closer_gates');
  R.requireValue(R.same(await current(), preparation) && preparation.job_id !== preview.verify_job_id
    && preparation.job_id !== preview.restore.transfer.job_id, 'restore_closer_changed');
  checkCheckout(env.GITHUB_WORKSPACE, c.sha);
  R.requireValue(performance.now() - started < 10000, 'restore_admission_expired');
  return {preview, preparation, history_receipt};
}

module.exports = {prepareRestoreClosure};
