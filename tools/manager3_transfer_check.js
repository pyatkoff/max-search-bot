'use strict';

// Read-only commissioning check for the receipt transport. Observe the existing
// APP publication in verify. This does not admit a switch or validate a release.
const R = require('./deployment_release');
const {transferMetadata, runningStep} = require('./manager3_ui_proof');
const {INSTALL_JOBS} = require('./release_slot_close');
const check = R.requireValue;
const probe = 'Check Manager3 receipt transport';
const id = n => Number.isSafeInteger(n) && n > 0;

async function inspect(api, run, mode, env) {
  const active = mode === '--verify';
  const jobs = R.boundedList(await api('GET', R.API_ROOT + '/actions/runs/' + run.id +
    '/attempts/1/jobs?per_page=100'), 'jobs', 'incomplete_interface_jobs');
  const byName = new Map(jobs.map(j => [j.name,j]));
  const names = [...INSTALL_JOBS, 'verify'];
  check(run.name === 'Deploy production' && R.stamp(run.run_started_at)
    && jobs.length === names.length && names.every(name => byName.has(name))
    && jobs.every(j => id(j.id) && j.run_id === run.id && j.head_sha === run.head_sha && j.run_attempt === 1
      && R.stamp(j.started_at) && j.started_at >= run.run_started_at
      && (active && j.name === 'verify' ? j.status === 'in_progress' && j.conclusion === null && j.completed_at === null
        : j.status === 'completed' && j.conclusion === 'success' && R.stamp(j.completed_at)
        && j.completed_at >= j.started_at)), 'interface_job_unconfirmed');
  const deploy = byName.get('deploy'), verify = byName.get('verify');
  check(deploy.completed_at <= verify.started_at && Array.isArray(verify.steps), 'interface_job_order');
  const matches = verify.steps.filter(s => s.name?.startsWith(R.PENDING_BINDING_STEP));
  const [upload] = matches;
  const current = active && runningStep(verify, probe);
  check(matches.length === 1 && upload.status === 'completed' && upload.conclusion === 'success'
    && id(upload.number) && R.stamp(upload.started_at) && R.stamp(upload.completed_at)
    && verify.started_at <= upload.started_at && upload.started_at <= upload.completed_at
    && (active ? upload.number < current.number && upload.completed_at <= current.started_at
      : upload.completed_at <= verify.completed_at), 'interface_upload_unconfirmed');
  const recordDigest = upload.name.slice(R.PENDING_BINDING_STEP.length);
  check(/^[0-9a-f]{64}$/.test(recordDigest), 'publication_step_unconfirmed');
  const name = R.publicationName('pending_closure', run.id, 1);
  const meta = await transferMetadata(api, run, name);
  check(upload.started_at <= meta.created_at && meta.created_at <= upload.completed_at, 'interface_transfer_job');
  if (active) check(env.PUBLICATION_ID === String(meta.id) && env.PUBLICATION_DIGEST === meta.digest.slice(7),
    'interface_upload_mismatch');

  // Explicit metadata mode never downloads a ZIP. Archive failure in any
  // stronger mode must propagate, with no fallback to metadata success.
  if (mode !== '--metadata') {
    const body = await R.artifactJson(api, meta, R.PUBLICATION_FILE, run, name);
    check(body?.phase === 'pending_closure' && body.repository_sha === run.head_sha
      && body.release_run_id === String(run.id) && body.release_run_attempt === 1
      && body.record_digest === recordDigest && R.sha(body.commit), 'publication_binding_mismatch');
    const saved = await R.readRecord(api, body.commit);
    R.validatePublication(body, saved.record);
    check(body.blob === saved.blob && saved.record.repository_release.release.event === 'push',
      'publication_binding_mismatch');
  }
  return {observation:'APP_publication', run_id:run.id, head_sha:run.head_sha, deploy_job_id:deploy.id,
    verify_job_id:verify.id, upload_step:upload.number, artifact_id:meta.id, created_at:meta.created_at,
    zip_sha256:meta.digest.slice(7), record_digest:recordDigest, archive_checked:mode !== '--metadata',
    manager3_admitted:false, perform_actions:false};
}

async function command(args, env, fetchImpl) {
  const [mode, runId, sha] = args;
  const api = R.makeReadApi(env.GITHUB_TOKEN, fetchImpl);
  api.transientReads = false;
  if (mode === '--verify' && args.length === 1) {
    const event = R.readJson(env.GITHUB_EVENT_PATH);
    const c = await R.sourceContext(env, event, api, R.DEPLOY);
    check(c.job === 'verify' && c.attempt === 1 && c.event === 'push' && event.forced === false
      && event.ref === 'refs/heads/main' && event.after === c.sha, 'interface_producer_context');
    return inspect(api, c.run, mode, env);
  }
  check(args.length === 3 && ['--archive','--metadata'].includes(mode)
    && R.positive(runId) && R.sha(sha), 'invalid_arguments');
  const run = await api('GET', R.API_ROOT + '/actions/runs/' + runId);
  R.runIdentity(run, {id:runId, attempt:1, head:sha, workflow:R.DEPLOY, event:'push'});
  return inspect(api, run, mode, env);
}

module.exports = {command, probe};
if (require.main === module) {
  command(process.argv.slice(2), process.env).then(result => process.stdout.write(R.wire(result))).catch(error => {
    process.stderr.write('manager3_transport=unconfirmed reason=' +
      (error instanceof R.Refusal ? error.code : 'observation_failed') + '\n');
    process.exitCode = 1;
  });
}
