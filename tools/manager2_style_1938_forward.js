'use strict';

const {createHash} = require('node:crypto');
const {isDeepStrictEqual: equal} = require('node:util');
const {complete, verifyRun, census, jobs, proveCheckedSuccessor} = require('./partial_install_1662_forward');

const BASE = 'b1dba2b40091e2539d14a51893f18dd36d255a81';
const HEAD = 'b66758537e3f1262cece198ebce0300a75ac6069';
const CHECKOUT = '61bdbf664ab9bb21ff43f163eed9d753defc525e';
const BRANCH = 'fix/pr1938-manager2-style-forward-20261209';
const RUN = 48296532289;
const JOB = 148280082813;
const ROLLBACK = 48298463320;
const ROLLBACK_JOB = 148284036209;
const ROLLBACK_SOURCE = '2f9836de50a978f3d1286da2913700acecd9d350';
const DIAGNOSTICS = 'f0e45b38fb5bcd94ffc0058601f266fe78613a40';
const BASELINE_BLOB = '5936cd75be0c58880e9a95018ea8d37d9decca15';
const BASELINE_DIGEST = 'c5ac7737f5b69a18c87ce46725e76b071db0b8aa0f10266b93e650885c97f26f';
const MANIFEST_BLOB = '818ac5e438218df9f3d317b695777d92ec3642d3';
const FILES = {
  '.github/workflows/deploy.yml': 'modified',
  'resources/max2-common-v2/release-manifest.json': 'modified',
  'tests/run_deployment_release_regression.js': 'modified',
  'tools/deployment_release.js': 'modified',
  'tools/release_priority.js': 'modified',
  'tools/manager2_style_1938_forward.js': 'added',
};
const DEPLOY_JOBS = new Map([
  ['verify-syntax', [148277311165, 'success']],
  ['verify / diagnostics', [148277923773, 'success']],
  ['verify / application', [148277923848, 'success']],
  ['verify-inventory', [148277924157, 'success']],
  ['deploy', [JOB, 'failure']],
  ['verify', [148280657111, 'skipped']],
]);
const CHILDREN = [48297501309, 48297501386, 48297501393, 48297501406,
  48297501480, 48297501483, 48297501641, 48297501966];
const ROLLBACK_LINE = 'MANAGER2_STYLE_ROLLBACK application=' + CHECKOUT +
  ' stylesheet_sha256=698966e6a632cae03a64c3464889f7f986bd69449facdd38bdf5f2c9f561b7c9' +
  ' receipt_sha256=8f7c76b92f57eaccae13306f5127cfd6c79a2a0422eeb482619e2151518fb4f7' +
  ' operation=manager2-style-1938-to-bundled-b1dba2b4 current=bundled';

function must(ok, reason) {
  if (!ok) throw new Error('manager2-style-forward-1938: ' + reason);
}

function baselineBytes(file) {
  must(file?.type === 'file' && file.path === 'deploy_status.json' && file.encoding === 'base64' &&
    file.sha === BASELINE_BLOB && file.size === 4206 && typeof file.content === 'string', 'baseline file changed');
  const encoded = file.content.replace(/\s/g, '');
  const data = Buffer.from(encoded, 'base64');
  must(data.length === file.size && data.toString('base64') === encoded &&
    createHash('sha256').update(data).digest('hex') === BASELINE_DIGEST, 'baseline bytes changed');
  return data;
}

function lines(raw) {
  must(typeof raw === 'string' || Buffer.isBuffer(raw), 'native log unavailable');
  return raw.toString().replace(/\x1b\[[0-9;]*[A-Za-z]/g, '').split(/\r?\n/)
    .filter(line => /^\d{4}-\d\d-\d\dT[\d:.]+Z /.test(line))
    .map(line => line.slice(line.indexOf(' ') + 1));
}

function checkStyleHistory(failed, rolledBack) {
  const sync = lines(failed);
  const marker = 'manager2_style_guard=incompatible_release';
  const at = sync.indexOf(marker);
  must(at > 0 && sync.lastIndexOf(marker) === at && sync[at + 1] === 'manager2_style_guard=refused' &&
    sync[at + 2] === 'locked_deployment_error: locked checkout/migration did not complete' &&
    sync[at + 3] === '##[error]Process completed with exit code 1.' &&
    !sync.some(line => /^production_sha=|^locked_migrations_receipt=/.test(line)),
  'original refusal changed');
  const matching = lines(rolledBack).filter(line => line.startsWith('MANAGER2_STYLE_ROLLBACK '));
  must(equal(matching, [ROLLBACK_LINE]), 'bundled style receipt changed');
}

async function history(api) {
  const [failed, main, all, original, artifacts, failureLog, rollback, rollbackCommit, rollbackJobs, rollbackLog,
    baseline, priorDeploy, priorCloser, priorJobs] = await Promise.all([
    api.get('/actions/runs/' + RUN), api.get('/git/commits/' + BASE), census(api, BASE), jobs(api, RUN, BASE),
    api.get('/actions/runs/' + RUN + '/artifacts?per_page=100'), api.jobLog(JOB),
    api.get('/actions/runs/' + ROLLBACK), api.get('/git/commits/' + ROLLBACK_SOURCE),
    jobs(api, ROLLBACK, ROLLBACK_SOURCE), api.jobLog(ROLLBACK_JOB),
    api.get('/contents/deploy_status.json?ref=' + DIAGNOSTICS), api.get('/actions/runs/48291093413'),
    api.get('/actions/runs/48292594169'), jobs(api, 48292594169, CHECKOUT),
  ]);
  verifyRun(failed, RUN, 'deploy.yml', 340734782, BASE, 'main', 'push', 'failure');
  must(main.sha === BASE && equal(main.parents.map(parent => parent.sha), [CHECKOUT, HEAD]) &&
    equal(all.filter(run => run.path === '.github/workflows/deploy.yml').map(run => run.id), [RUN]) &&
    complete(artifacts, 'artifacts').length === 0, 'original deployment identity changed');
  must(original.length === DEPLOY_JOBS.size &&
    original.every(job => equal([job.id, job.conclusion], DEPLOY_JOBS.get(job.name))) &&
    equal(original.find(job => job.name === 'verify').steps, []), 'original job census changed');
  const skipped = ['Apply database migrations and fence the old hotel contour', 'Reconcile canonical MAX webhook ownership',
    'Ensure Metrika offline uploader cron', 'Apply profile and retain exact diagnostic snapshot'];
  const install = original.find(job => job.id === JOB);
  const hasStep = (job, name, outcome) => job.steps.filter(step =>
    step.name === name && step.status === 'completed' && step.conclusion === outcome).length === 1;
  must(hasStep(install, 'Sync canonical production checkout', 'success') && skipped.every(name => hasStep(install, name, 'skipped')) &&
    hasStep(install, 'Fail failed installation', 'failure'), 'original installer steps changed');
  const wave = all.filter(run => run.display_title === 'deploy-proof:v1:' + RUN + ':1' || run.name === 'deploy-proof:v1:' + RUN + ':1');
  must(equal(wave.map(run => run.id).sort((a, b) => a - b), CHILDREN) &&
    wave.every(run => run.event === 'workflow_run' && run.run_attempt === 1 &&
      run.status === 'completed' && run.conclusion === 'skipped'), 'original downstream wave changed');

  verifyRun(rollback, ROLLBACK, 'manager2-1938-style-rollback.yml', 446872335, ROLLBACK_SOURCE,
    'ops/manager2-1938-style-rollback-b1dba2b4', 'push', 'success');
  must(rollbackCommit.sha === ROLLBACK_SOURCE && equal(rollbackCommit.parents.map(parent => parent.sha), [BASE]) &&
    rollbackJobs.length === 1 && rollbackJobs[0].id === ROLLBACK_JOB && rollbackJobs[0].conclusion === 'success' &&
    hasStep(rollbackJobs[0], 'Roll back the exact activation and verify bundled CSS bytes', 'success'),
  'rollback origin changed');
  checkStyleHistory(failureLog, rollbackLog);

  const record = JSON.parse(baselineBytes(baseline));
  const closure = record.repository_release.closure;
  verifyRun(priorDeploy, 48291093413, 'deploy.yml', 340734782, CHECKOUT, 'main', 'push', 'success');
  verifyRun(priorCloser, 48292594169, 'modeled-conversion-value-export.yml', 404979772, CHECKOUT, 'main', 'workflow_run', 'success');
  const terminal = priorJobs.find(job => job.name === 'release-slot');
  must(record.sha === CHECKOUT && record.run_id === '48291093413' && closure.binding.pr === 1946 &&
    priorCloser.display_title === 'deploy-proof:v1:48291093413:1' && terminal?.conclusion === 'success' &&
    hasStep(terminal, 'Bind the terminal candidate to the original closer run — ' + BASELINE_DIGEST, 'success') &&
    hasStep(terminal, closure.terminal_step, 'success'), 'installed predecessor terminal changed');
  return {previous_pr: 1938, previous_sha: BASE, previous_run_id: String(RUN), expected_checkout_sha: CHECKOUT};
}

function proveForward(options) {
  return proveCheckedSuccessor(options, {
    previousPr: 1938, main: BASE, head: HEAD, pr: options.pr, branch: BRANCH, files: FILES, manifestBlob: MANIFEST_BLOB,
    binding: {comment_id: 6930365076, head_sha: HEAD, owner_id: 226193297, updated_at: '2026-12-09T11:56:23Z'},
    diagnostics: DIAGNOSTICS, baselineBytes, history,
  });
}

module.exports = {BASE, BRANCH, JOB, ROLLBACK_JOB, proveForward, checkStyleHistory};
