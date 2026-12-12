'use strict';

const {createHash} = require('node:crypto');
const {isDeepStrictEqual: equal} = require('node:util');
const {
  binding, census, complete, installationSteps, jobs, nativeLog, proveCheckedSuccessor, verifyPull, verifyRun
} = require('./partial_install_1662_forward');
const {checkedHttpsPreflight} = require('./partial_install_1721_forward');

const BRANCH = 'fix/pr1818-checked-forward-install-20261201';
const MAIN = "33ea8a0e2cb5df0313c5580753106250df57637b";
const HEAD = "f07c82ec0608a65f11e91861c7dd27a3409e2291";
const PRIOR = "2f850f71df97a668baaabbb988c7fe9d821a892b";
const DIAGNOSTICS = "126ee2e2212b9bad2762f2d3c6690db5e12bebcb";
const BASELINE_BLOB = "e2349fb56e4deb33bb6d5b37cc59978f6cb794de";
const BASELINE_DIGEST = "c735129d7de51f01ae67306726ab44729c2a269a5ff725597c196c4cff63db08";
const DEPLOY = 46397919013;
const INSTALLER = 141778904478;
const FINAL_VERIFY = 141779361684;
const BIND = {"comment_id":6818332618,"head_sha":"f07c82ec0608a65f11e91861c7dd27a3409e2291","owner_id":226193297,"updated_at":"2026-11-30T10:11:37Z"};
const MANIFEST_BLOB = "4e21df9e28abf518fa83624214a2624067b63bc6";
const INSTALLER_LOG = "266dad9cbb8d19786cc0f0aa76c517cbc5f4e186352c5158e01954ecf6fb7dac";
const CHILDREN = [
  ["modeled-pipeline-monitor-activation.yml",46398774508,406292013,{"activate":141779488312}],
  ["tour-selection-host.yml",46398749210,396440679,{"independent-editor":141779399857,"host":141779400170}],
  ["modeled-conversion-monitor.yml",46398749280,406167317,{"monitor":141779399917}],
  ["live-session-diagnostics.yml",46398749292,341564607,{"publish":141779400043}],
  ["max-tls-preflight.yml",46398749429,349298737,{"strict-tls-preflight":141779399829}],
  ["publish-conversation-diagnostics.yml",46398749197,341141254,{"publish":141779400835}],
  ["modeled-conversion-value-export.yml",46398749130,404979772,{"release-slot-recovery":141779398965,"configure":141779399611,"release-slot":141779400911}],
  ["telegram-production-health.yml",46398749153,345804963,{"inspect":141779398963}],
  ["max-production-health.yml",46398749247,346592110,{"inspect":141779400064}]
];
const ORIGINAL_FILES = [
  ["tests/fixtures/telegram-647-archive.html","be6266c32db5b8cf371a70872dabba779a0a40ef","added"],
  ["tests/fixtures/telegram-647-embed.html","7682e8c894199422c132e013635529da5140cc9e","added"],
  ["tests/run_channel_post_automation_regression.php","30654f5d6feef6acc44b0253b98fc40656da9a68","modified"],
  ["tools/anytour_existing_post_batch.php","838b2cd2560eefd2a3edbc7e52496e999bf5b335","modified"]
];
const FILES = {
  ".github/workflows/deploy.yml": "modified",
  "resources/max2-common-v2/release-manifest.json": "modified",
  "tests/fixtures/pr1785/release_priority.js.txt": "added",
  "tests/run_deploy_diagnostics_contract_regression.php": "modified",
  "tests/run_deployment_release_regression.js": "modified",
  "tests/run_partial_install_1662_forward_sync.py": "modified",
  "tests/run_partial_install_1818_forward_regression.js": "added",
  "tools/check_public_runtime_log_fence.sh": "modified",
  "tools/deployment_release.js": "modified",
  "tools/partial_install_1721_forward.js": "modified",
  "tools/partial_install_1818_forward.js": "added",
  "tools/release_priority.js": "modified"
};

const AUDIT = Object.freeze({
  run:46534405756, job:142256419699, workflow:436301035,
  source:'deb8cb51dfea98d3ac91dbca7c9336b0949d4329', branch:'audit/pr1818-partial-install-preflight-20261201',
  path:'.github/workflows/pr1818-partial-install-preflight.yml', blob:'44647c1d79471a07c3f05aefaf6571915b7e13cb',
  digest:'fa502779c2edfde38c44aab8948b57502a43153d3a755f236b16dd801d60cf39'
});

function must(value, reason) {
  if (!value) throw new Error('partial-install-1818: ' + reason);
}

function baselineBytes(file) {
  must(file?.type === 'file' && file.path === 'deploy_status.json' && file.encoding === 'base64' &&
    file.sha === BASELINE_BLOB && file.size === 4206 && typeof file.content === 'string', 'previous record changed');
  const encoded = file.content.replace(/\n/g,'');
  const bytes = Buffer.from(encoded, 'base64');
  must(bytes.toString('base64') === encoded && bytes.length === file.size &&
    createHash('sha256').update(bytes).digest('hex') === BASELINE_DIGEST &&
    createHash('sha1').update('blob ' + bytes.length + '\0').update(bytes).digest('hex') === BASELINE_BLOB,
  'previous record bytes changed');
  return bytes;
}

async function priorInstallation(api, read) {
  const R = require('./deployment_release');
  const [location, run, pull, artifacts] = await Promise.all([
    R.readRecord(api, DIAGNOSTICS), read.get('/actions/runs/46393723960'), read.get('/pulls/1817'),
    read.get('/actions/runs/46395080177/artifacts?per_page=100')
  ]);
  const prior = R.validateRelease(location.record).release;
  must(location.blob === BASELINE_BLOB && location.record_digest === BASELINE_DIGEST &&
    prior.kind === 'installed' && prior.repository_sha === PRIOR && prior.application_sha === PRIOR &&
    prior.release.run_id === '46393723960' && prior.closure?.run_id === '46395080177',
  'previous installation changed');
  verifyRun(run,46393723960,'deploy.yml',340734782,PRIOR,'main','push','success');
  verifyPull(pull,1817,PRIOR,'eaa87e3881efcbcd4496132a5f96cd7dc89ed0bc');
  const {pr, ...saved} = prior.closure.binding;
  must(pr === 1817 && equal(saved, binding(pull)) && saved.comment_id === BIND.comment_id &&
    saved.owner_id === BIND.owner_id && Date.parse(saved.updated_at) < Date.parse(BIND.updated_at),
  'previous publisher binding changed');
  await R.authenticatePublication(api, location, {closed:true});
  const proofs = complete(artifacts, 'artifacts');
  must(proofs.length === 1 && proofs[0].id === 15364329536 && !proofs[0].expired &&
    proofs[0].name === 'deployment-release-terminal-46395080177-1' &&
    proofs[0].digest === 'sha256:2d101bf5027f211cceec3d96f7ba1bffd22f6ed3d5ef8d82532459338bdb28bd' &&
    proofs[0].workflow_run?.id === 46395080177 && proofs[0].workflow_run.head_sha === PRIOR,
  'previous terminal artifact changed');
}

// The step was marked successful because it continues on error. Its native output
// and the skipped migration establish where this installation actually stopped.
function requireCheckoutFailure(lines) {
  const marker = 'production_sha=' + MAIN;
  const index = lines.indexOf(marker);
  must(index > 0 && lines.lastIndexOf(marker) === index, 'unique checkout missing');
  const guard = JSON.parse(lines[index - 1]);
  must(['ok','containment_ok','write_checked','write_ok','outside_document_root','legacy_fenced',
    'directory_private','file_private'].every(key => guard[key] === true) && guard.check_only === false,
  'local containment missing');
  must(lines[index + 1] === 'curl: (7) Failed to connect to app.***.ru port 443 after 549 ms: Could not connect to server' &&
    lines[index + 2] === 'public_runtime_log_fence path=structured_events.log attempt=1 curl_exit=7 http=000 dns_s=0.438165 connect_s=0.000000 tls_s=0.000000 first_byte_s=0.000000 total_s=0.548211' &&
    lines[index + 3] === '##[error]Process completed with exit code 7.' &&
    lines.slice(index + 3).includes('  SYNC_OUTCOME: failure'), 'original HTTPS failure changed');
}

function originalChildren(candidates) {
  const parent = 'deploy-proof:v1:' + DEPLOY + ':1';
  const activation = 'monitor-proof:v1:46398749280:1';
  const original = candidates.filter(row => row.event === 'workflow_run' &&
    (row.display_title === parent || row.display_title === activation));
  must(original.length === CHILDREN.length && new Set(original.map(row => row.id)).size === CHILDREN.length &&
    CHILDREN.every(([,id]) => original.some(row => row.id === id)), 'original child set changed');
  return original;
}

async function originalInstallation(read) {
  const [run, git, pr, files, all, records, artifacts, log] = await Promise.all([
    read.get('/actions/runs/' + DEPLOY), read.get('/git/commits/' + MAIN), read.get('/pulls/1818'),
    read.get('/pulls/1818/files?per_page=100&page=1'), census(read, MAIN), jobs(read, DEPLOY, MAIN),
    read.get('/actions/runs/' + DEPLOY + '/artifacts?per_page=100'), read.jobLog(INSTALLER)
  ]);
  verifyRun(run,DEPLOY,'deploy.yml',340734782,MAIN,'main','push','failure');
  verifyPull(pr,1818,MAIN,HEAD);
  must(equal(binding(pr), BIND) && git.sha === MAIN && equal(git.parents.map(p => p.sha), [PRIOR, HEAD]) &&
    pr.changed_files === ORIGINAL_FILES.length && Array.isArray(files) &&
    equal(files.map(f => [f.filename, f.sha, f.status]), ORIGINAL_FILES), 'original merge changed');
  must(complete(artifacts, 'artifacts').length === 0 &&
    equal(all.filter(r => r.path === '.github/workflows/deploy.yml').map(r => r.id), [DEPLOY]),
  'original deploy repeated or new artifact');
  const outcomes = Object.fromEntries(records.map(r => [r.name, r.conclusion]));
  must(equal(outcomes, {'verify-inventory':'success','verify-syntax':'success',
    'verify / diagnostics':'success','verify / application':'success',deploy:'failure',verify:'skipped'}),
  'original verification outcomes changed');
  const install = records.find(r => r.id === INSTALLER);
  const verify = records.find(r => r.id === FINAL_VERIFY);
  must(install?.name === 'deploy' && verify?.name === 'verify' && equal(verify.steps, []) &&
    install.steps.every(s => s.status === 'completed') && equal(install.steps.map(s => [s.name, s.conclusion]), installationSteps),
  'original installation stages changed');
  requireCheckoutFailure(nativeLog(log, INSTALLER_LOG));
  const downstream = originalChildren(all);
  await Promise.all(CHILDREN.map(async ([file, id, workflow, expected]) => {
    const child = downstream.find(r => r.id === id);
    verifyRun(child,id,file,workflow,MAIN,'main','workflow_run','skipped');
    const activation = file === 'modeled-pipeline-monitor-activation.yml';
    must(child.display_title === (activation ? 'monitor-proof:v1:46398749280:1' : 'deploy-proof:v1:' + DEPLOY + ':1'),
      'child parent changed');
    const rows = await jobs(read, id, MAIN);
    must(equal(Object.fromEntries(rows.map(row => [row.name,row.id])), expected) &&
      rows.every(row => row.conclusion === 'skipped' && equal(row.steps, [])), 'downstream ran or changed');
  }));
}

async function checkedHistory(api, read) {
  const [, , status] = await Promise.all([priorInstallation(api, read),
    originalInstallation(read), checkedHttpsPreflight(read, AUDIT, MAIN)]);
  return {previous_pr:1818, previous_sha:MAIN, previous_run_id:String(DEPLOY),
    previous_installation:'partial_after_checkout', previous_install_job_id:INSTALLER,
    previous_application_sha:PRIOR, previous_accepted_record_sha256:BASELINE_DIGEST,
    previous_public_check_run:AUDIT.run, previous_observed_http:status};
}

function proveForward(options) {
  return proveCheckedSuccessor(options, {
    previousPr:1818, main:MAIN, head:HEAD, binding:BIND, pr:options.pr, branch:BRANCH,
    files:FILES, manifestBlob:MANIFEST_BLOB, diagnostics:DIAGNOSTICS, baselineBytes,
    history:read => checkedHistory(options.api, read)
  });
}

module.exports = {BRANCH, proveForward, checkedHistory, requireCheckoutFailure, originalChildren};
