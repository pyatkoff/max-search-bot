'use strict';

const BASE = 'e2cf6dc189d531cc47e1687d883c925e473b7b32';
const PR = 1895;
const BRANCH = 'fix/telegram-health-transient-backlog-20261207';
const OWNER = 226193297;
const COMMENT = 6930365076;
const ACQUIRED = '2026-12-07T15:52:00Z';
const DEPLOY = 47859391193;
const HEALTH = 47861206845;
const CLOSER = 47861206814;
const HEALTH_JOB = 146775468001;
const CLOSER_JOB = 146775469961;
const RECORD_BLOB = '8b069ac2440b245640e86f978fcd57e6e15f2ab6';
const RECORD_DIGEST = 'bfe39566000e7a1db24d7690680e44d3360de67fa03732fcaacc8c10ccce4b4a';
const HEALTH_FILE = '.github/workflows/telegram-production-health.yml';
const SCOPE = new Map([
  ['.github/workflows/deploy.yml', 'modified'],
  [HEALTH_FILE, 'modified'],
  ['config/AnyTourPublisherHotelButtonWave.php', 'modified'],
  ['config/anytour_publisher_hotel_button_wave_20261207.json', 'modified'],
  ['resources/max2-common-v2/release-manifest.json', 'modified'],
  ['tests/check_ci_workflow_scopes.py', 'modified'],
  ['tests/run_deployment_release_regression.js', 'modified'],
  ['tests/run_telegram_health_1894_forward_regression.js', 'added'],
  ['tools/anytour_existing_post_batch.php', 'modified'],
  ['tools/deployment_release.js', 'modified'],
  ['tools/release_priority.js', 'modified'],
  ['tools/telegram_health_1894_forward.js', 'added'],
]);

function proof(ok, reason) {
  if (!ok) throw new Error('pr1894_forward_' + reason);
}

function exactStep(job, name, conclusion) {
  const steps = job.steps.filter(step => step.name === name);
  proof(steps.length === 1 && steps[0].status === 'completed'
    && steps[0].conclusion === conclusion, 'step_changed');
}

function verifyFailure(healthJobs, closerJobs, healthLog, closerLog) {
  const health = healthJobs.find(job => job.id === HEALTH_JOB);
  const closer = closerJobs.find(job => job.id === CLOSER_JOB);
  proof(healthJobs.length === 1 && closerJobs.length === 3 && health && closer, 'jobs_changed');
  for (const [job, run, name] of [[health, HEALTH, 'inspect'], [closer, CLOSER, 'release-slot']]) {
    proof(job.run_id === run && job.run_attempt === 1 && job.name === name &&
      job.head_sha === BASE && job.status === 'completed' && job.conclusion === 'failure'
      && Array.isArray(job.steps), 'failure_changed');
  }
  exactStep(health, 'Wait for exact active-server SHA', 'success');
  exactStep(health, 'Inspect Telegram webhook and exercise real controller smoke', 'failure');
  exactStep(health, 'Inspect dedicated archive status and protected entry points without writes', 'skipped');
  exactStep(closer, 'Prepare the exact release proof before terminal publication', 'failure');
  exactStep(closer, 'Bind the terminal candidate to the original closer run — ', 'skipped');
  exactStep(closer, 'Release only the admitted publisher after all original mandatory gates', 'skipped');
  proof(['configure', 'release-slot-recovery'].every(name => closerJobs.some(job => job.name === name
    && job.run_id === CLOSER && job.run_attempt === 1 && job.conclusion === 'skipped'
    && Array.isArray(job.steps) && job.steps.length === 0)), 'closer_side_job_executed');
  const lines = raw => raw.toString().split(/\r?\n/).filter(line => !line.includes('\u001b[36;1m'));
  const backlog = lines(healthLog).filter(line => /"pending_update_count":/.test(line));
  const outcome = lines(closerLog).filter(line => /Z release_slot=/.test(line));
  proof(backlog.length === 1 && /"pending_update_count": 1,$/.test(backlog[0])
    && lines(healthLog).some(line => /Z Active server SHA verified: /.test(line) && line.endsWith(BASE))
    && !lines(healthLog).some(line => /Z TELEGRAM START SMOKE: OK$/.test(line))
    && outcome.length === 1 && outcome[0].endsWith('Z release_slot=held reason=required_gate_failed'),
  'failure_reason_changed');
}

function changedFiles(rows, R) {
  proof(Array.isArray(rows) && rows.length === SCOPE.size, 'scope_count');
  const files = Object.fromEntries(rows.map(file => {
    proof(SCOPE.has(file.filename) && SCOPE.get(file.filename) === file.status &&
      !Object.hasOwn(file, 'previous_filename') && R.sha(file.sha), 'scope_file');
    return [file.filename, file.sha];
  }));
  proof(Object.keys(files).length === SCOPE.size, 'scope_duplicate');
  return files;
}

async function anchors(get, ctx, R, C) {
  const [main, original, target, record, compare, files] = await Promise.all([
    get('/git/ref/heads/main'), get('/pulls/1894'), get('/pulls/' + PR),
    get('/issues/comments/' + COMMENT), get('/compare/' + BASE + '...' + ctx.head + '?per_page=1'),
    get('/pulls/' + PR + '/files?per_page=100&page=1'),
  ]);
  const installed = ctx.phase === 'installation';
  proof(main.object?.sha === (ctx.source || BASE), 'main_changed');
  const prior = C.binding(original, BASE);
  proof(original.number === 1894 && original.user?.id === OWNER && prior?.head_sha ===
    '2dee44a068398d7de434d610ca2d9734007694fd' && prior.comment_id === COMMENT
    && prior.owner_id === OWNER && prior.updated_at === ACQUIRED, 'original_binding_changed');
  proof(target.number === PR && target.user?.id === OWNER && target.draft === false
    && target.base?.ref === 'main' && target.base.repo?.full_name === R.REPOSITORY
    && target.head?.ref === BRANCH && target.head.sha === ctx.head
    && target.head.repo?.full_name === R.REPOSITORY
    && (installed ? target.state === 'closed' && target.merged === true && target.merge_commit_sha === ctx.source
      : target.state === 'open' && target.merged === false && target.base.sha === BASE), 'successor_changed');
  const compared = changedFiles(compare.files, R);
  proof(compare.status === 'ahead' && compare.merge_base_commit?.sha === BASE &&
    target.changed_files === SCOPE.size && R.same(compared, changedFiles(files, R))
    && compared[HEALTH_FILE] === '0b5388eb6274f9c5932f556d5f7f85941f53a62b'
    && compared['config/anytour_publisher_hotel_button_wave_20261207.json'] ===
      'be8dc732a992cdfd46a6be79eae2e306ce8e4e2e', 'successor_scope_changed');
  const current = installed ? target : {...target, state:'closed', merged:true, merge_commit_sha:BASE};
  const before = ctx.phase === 'before_handoff';
  const binding = before ? prior : C.binding(current, ctx.source || BASE);
  proof(binding?.comment_id === COMMENT && binding.owner_id === OWNER &&
    (before || Date.parse(binding.updated_at) > Date.parse(ACQUIRED)) &&
    C.recordState(record, binding) === 'active', 'publisher_changed');
  return {binding:C.bindingSnapshot(binding), files:compared};
}

async function originalRelease(api, get, R, C) {
  const location = await R.readRecord(api);
  const release = R.validateRelease(location.record).release;
  proof(location.blob === RECORD_BLOB && location.record_digest === RECORD_DIGEST
    && release.phase === 'pending_closure' && release.kind === 'installed'
    && release.repository_sha === BASE && release.application_sha === BASE
    && R.same(release.release, {run_id:String(DEPLOY),run_attempt:1,event:'push'}), 'original_record_changed');
  const c = {sha:BASE,deploy:DEPLOY,run:CLOSER,activation:false};
  const [gates, health, closer, healthLog, closerLog, , ops] = await Promise.all([
    C.selectReleaseRuns(await get('/actions/runs?head_sha=' + BASE + '&per_page=100'), c, get),
    get('/actions/runs/' + HEALTH + '/attempts/1/jobs?per_page=100'),
    get('/actions/runs/' + CLOSER + '/attempts/1/jobs?per_page=100'),
    api.jobLog(HEALTH_JOB), api.jobLog(CLOSER_JOB), R.authenticatePublication(api, location),
    R.requireOps(api, BASE),
  ]);
  C.verifyTelemetry(location.record, ops, c);
  proof(!gates.waiting, 'original_gates_pending');
  const runs = gates.runs.workflow_runs;
  const activationPath = R.PREFIX + C.ACTIVATION.file;
  const monitor = runs.find(run => run.path === R.PREFIX + 'modeled-conversion-monitor.yml' && run.event === 'workflow_run');
  const origin = 'deploy-proof:v1:' + DEPLOY + ':1';
  const required = C.REQUIRED.map(([file,event]) => [R.PREFIX + file,event]).concat([[R.CLOSER,'workflow_run']]);
  proof(runs.every(run => run.event !== 'workflow_run' || required.some(([path]) => path === run.path)),
    'unknown_original_gate');
  for (const [path, event] of required) {
    const matches = runs.filter(run => run.path === path && (path === R.DEPLOY || run.event === event));
    proof(matches.length === 1, 'original_gate_count');
    const run = matches[0];
    const expectedId = path === R.DEPLOY ? DEPLOY : path === HEALTH_FILE ? HEALTH : path === R.CLOSER ? CLOSER : run.id;
    const conclusion = [HEALTH_FILE, R.CLOSER].includes(path) ? 'failure' :
      path === activationPath ? run.conclusion : 'success';
    proof(path !== activationPath || ['success','skipped'].includes(conclusion), 'activation_changed');
    R.runIdentity(run, {id:expectedId,attempt:1,head:BASE,workflow:path,event,conclusion});
    if (event === 'workflow_run') {
      proof(run.display_title === (path === activationPath ? 'monitor-proof:v1:' + monitor?.id + ':1' : origin),
        'original_gate_origin_changed');
    }
  }
  const activation = runs.find(run => run.path === activationPath && run.event === 'workflow_run');
  C.verifyActivation(await get('/actions/runs/' + activation.id + '/attempts/1/jobs?per_page=100'), activation, c, monitor.id);
  verifyFailure(R.boundedList(health, 'jobs', 'original_health_jobs_incomplete'),
    R.boundedList(closer, 'jobs', 'original_closer_jobs_incomplete'), healthLog, closerLog);
  return location;
}

async function sourceChecks(get, head, R) {
  const runs = R.boundedList(await get('/actions/runs?head_sha=' + head + '&per_page=100'),
    'workflow_runs', 'successor_runs_incomplete');
  for (const file of ['regression-tests.yml','retired-domain-guard.yml','workspace-v2-visual-qa.yml']) {
    const path = R.PREFIX + file;
    const matches = runs.filter(run => run.path === path && run.event === 'pull_request');
    proof(matches.length === 1, 'successor_checks_missing');
    const run = matches[0];
    const visualRetry = file === 'workspace-v2-visual-qa.yml' && run.run_attempt === 2;
    R.runIdentity(run, {id:run.id,attempt:visualRetry ? 2 : 1,head,workflow:path,event:'pull_request',branch:BRANCH});
    if (visualRetry) {
      // The final workflow job already authenticates all browser receipts
      // against github.run_attempt. Require that completed aggregate itself.
      const current = await get('/actions/runs/' + run.id + '/attempts/2');
      R.runIdentity(current, {id:run.id,attempt:2,head,workflow:path,event:'pull_request',branch:BRANCH});
      const jobs = R.boundedList(await get('/actions/runs/' + run.id + '/attempts/2/jobs?per_page=100'),
        'jobs', 'successor_visual_jobs_incomplete');
      const final = jobs.filter(job => job.name === 'screenshots');
      proof(final.length === 1 && final[0].run_id === run.id && final[0].run_attempt === 2
        && final[0].head_sha === head && final[0].status === 'completed'
        && final[0].conclusion === 'success', 'successor_visual_attempt_unconfirmed');
      exactStep(final[0], 'Require the selected current-run evidence', 'success');
    }
  }
}

async function proveForward({api, head, phase, source, runId, event}) {
  const R = require('./deployment_release');
  const C = require('./release_slot_close');
  proof(R.sha(head) && ['before_handoff','after_handoff','installation'].includes(phase), 'context');
  if (phase === 'installation') {
    proof(R.sha(source) && R.positive(runId) && event?.repository?.full_name === R.REPOSITORY
      && event.sender?.id === OWNER && event.ref === 'refs/heads/main' && event.before === BASE
      && event.after === source && event.head_commit?.id === source && event.forced === false
      && Object.keys(event.inputs || {}).length === 0, 'install_event');
  } else proof(source === undefined && runId === undefined && event === undefined, 'unexpected_install_event');
  const get = path => api('GET', R.API_ROOT + path);
  const ctx = {head,phase,source};
  const first = await anchors(get, ctx, R, C);
  const [original] = await Promise.all([originalRelease(api, get, R, C), sourceChecks(get, head, R)]);
  if (phase === 'installation') {
    const [commit, run, history] = await Promise.all([
      get('/git/commits/' + source), get('/actions/runs/' + runId),
      get('/actions/workflows/deploy.yml/runs?head_sha=' + source + '&branch=main&per_page=100'),
    ]);
    proof(commit.sha === source && R.same(commit.parents.map(parent => parent.sha), [BASE,head]), 'not_direct_successor');
    R.runIdentity(run, {id:runId,attempt:1,head:source,workflow:R.DEPLOY,event:'push',completed:false});
    const deployments = R.boundedList(history, 'workflow_runs', 'successor_deploys_incomplete');
    proof(run.actor?.id === OWNER && run.triggering_actor?.id === OWNER && run.status === 'in_progress'
      && deployments.length === 1 && deployments[0].id === run.id && deployments[0].run_attempt === 1,
    'successor_deploy_replayed');
  }
  const [last, record] = await Promise.all([anchors(get, ctx, R, C), R.readRecord(api)]);
  proof(R.same(first,last) && record.commit === original.commit &&
    record.blob === original.blob && record.record_digest === original.record_digest, 'evidence_changed');
  return {expectedCheckout:BASE,binding:last.binding};
}

module.exports = { BASE, PR, HEALTH_JOB, CLOSER_JOB, proveForward, verifyFailure };
