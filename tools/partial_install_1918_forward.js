'use strict';

const {createHash} = require('node:crypto');
const {isDeepStrictEqual: equal} = require('node:util');
const {
  binding, census, complete, installationSteps, jobs, nativeLog, proveCheckedSuccessor, verifyPull, verifyRun
} = require('./partial_install_1662_forward');
const {checkedHttpsPreflight, requireCheckoutTimeout} = require('./partial_install_1721_forward');

const BRANCH = 'fix/pr1918-checked-forward-install-20261208';
const RESUME_BRANCH = 'fix/pr1919-checked-forward-log-admission-20261208';
const RESUME_BASE = '59e30626a95fb2ec03a2bffa1c426d3211237b98';
const RESUME_HEAD = '942f45fad86cc802fc06afb947700e0b676b20e5';
const RESUME_RUN = 48084031958;
const RESUME_JOB = 147542978525;
const RESUME_LOG = '578efcb0d39fa1806eb26407204398df83f64e71f1c38f87b9e74498a2aa07e8';
const MAIN = "507c25cd1ac3232d7e451d3c72d0cfa46d4a13a1";
const HEAD = "4865305c0f1541909acaa48564715b12f51e9375";
const PRIOR = "adbaf1bcf96efefd8e7b1068592f9c04870cdabb";
const DIAGNOSTICS = "2c7fa50cad9836cc6b4b0383406db07683c94e7c";
const BASELINE_BLOB = "3db99be67681280175a00340db96b85c8d0c494e";
const BASELINE_DIGEST = "0ac7d0b5ae5e53c4c90ccc1e2e5e8a48f416c825b1cefd7a5d62d46edd172665";
const DEPLOY = 48067060882;
const INSTALLER = 147482651270;
const FINAL_VERIFY = 147484358608;
const BIND = {"comment_id":6930365076,"head_sha":"4865305c0f1541909acaa48564715b12f51e9375","owner_id":226193297,"updated_at":"2026-12-08T13:08:53Z"};
const MANIFEST_BLOB = "0da8c7a0c5c311318e98ec6474ce0cc00a62b952";
const INSTALLER_LOG = "bc7a6905462e194a9ed8e83c4adbfc9017ae7ed86eed199d28db72005d24f44e";
const CHILDREN = [
  [
    "modeled-pipeline-monitor-activation.yml",
    48068414091,
    406292013,
    {
      "activate": 147484522543
    }
  ],
  [
    "publish-conversation-diagnostics.yml",
    48068401043,
    341141254,
    {
      "publish": 147484406541
    }
  ],
  [
    "max-tls-preflight.yml",
    48068400955,
    349298737,
    {
      "strict-tls-preflight": 147484406845
    }
  ],
  [
    "tour-selection-host.yml",
    48068401011,
    396440679,
    {
      "independent-editor": 147484411086,
      "host": 147484412082
    }
  ],
  [
    "modeled-conversion-value-export.yml",
    48068401140,
    404979772,
    {
      "release-slot-recovery": 147484407362,
      "configure": 147484490353,
      "release-slot": 147484511517
    }
  ],
  [
    "modeled-conversion-monitor.yml",
    48068401004,
    406167317,
    {
      "monitor": 147484486950
    }
  ],
  [
    "max-production-health.yml",
    48068401026,
    346592110,
    {
      "inspect": 147484496422
    }
  ],
  [
    "telegram-production-health.yml",
    48068401056,
    345804963,
    {
      "inspect": 147484505784
    }
  ],
  [
    "live-session-diagnostics.yml",
    48068401092,
    341564607,
    {
      "publish": 147484475964
    }
  ]
];
const ORIGINAL_FILES = [
  [
    "config/AnyTourPublisherV36WavePlan.php",
    "4ef1585e96219c010ffc50e08b7bf4738d2ef9ab",
    "modified"
  ],
  [
    "telegram_webhook.php",
    "ef5d17faef2a94fde60c0499283e3a48c50dffe1",
    "modified"
  ],
  [
    "tests/run_anytour_publisher_connection_regression.php",
    "cace59b367701b97e3408d401f9e264a5e93deb9",
    "modified"
  ],
  [
    "tools/anytour_existing_post_batch.php",
    "53b1d3a39d3b2469fecd48e932c75a548dfb7bf6",
    "modified"
  ],
  [
    "tools/anytour_telegram_v36_transfer.php",
    "e45920b1205e26343bde9d5431c2407fcfc619d2",
    "modified"
  ]
];
const FILES = {
  ".github/workflows/deploy.yml": "modified",
  "resources/max2-common-v2/release-manifest.json": "modified",
  "tests/run_partial_install_1662_forward_sync.py": "modified",
  "tools/deployment_release.js": "modified",
  "tools/partial_install_1721_forward.js": "modified",
  "tools/partial_install_1918_forward.js": "added",
  "tools/release_priority.js": "modified"
};

const AUDIT = Object.freeze({
  "run": 48082673651,
  "job": 147534640461,
  "workflow": 445543836,
  "source": "dcc088636e4a4495b235595f065d5a00622edfba",
  "branch": "audit/pr1918-partial-install-preflight-recovered-20261208",
  "path": ".github/workflows/pr1918-partial-install-preflight.yml",
  "blob": "f6c940363cd8622b3be8d35900dfff1a5390decf",
  "digest": "e005e45293e0b619d8b0b81988918d715b42994771c71da5b87cd01958028acc"
});
const RESUME_BIND = {...BIND, head_sha:RESUME_HEAD, updated_at:'2026-12-08T14:41:18Z'};
const RESUME_MANIFEST_BLOB = 'cd36fa3f10da0a1d664d314a4aebfa400d08b109';
const RESUME_FILES = {
  '.github/workflows/deploy.yml':'modified',
  'resources/max2-common-v2/release-manifest.json':'modified',
  'tests/run_partial_install_1662_forward_sync.py':'modified',
  'tests/run_partial_install_1721_forward_regression.js':'modified',
  'tools/deployment_release.js':'modified',
  'tools/partial_install_1918_forward.js':'modified',
  'tools/release_priority.js':'modified'
};
const RESUME_CHILDREN = [
  ['modeled-pipeline-monitor-activation.yml',48085146821,406292013],
  ['telegram-production-health.yml',48085125394,345804963],
  ['modeled-conversion-monitor.yml',48085124959,406167317],
  ['max-tls-preflight.yml',48085125087,349298737],
  ['publish-conversation-diagnostics.yml',48085125328,341141254],
  ['live-session-diagnostics.yml',48085125025,341564607],
  ['max-production-health.yml',48085124976,346592110],
  ['modeled-conversion-value-export.yml',48085125051,404979772],
  ['tour-selection-host.yml',48085125325,396440679]
];

function must(value, reason) {
  if (!value) throw new Error('partial-install-1918: ' + reason);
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
    R.readRecord(api, DIAGNOSTICS), read.get('/actions/runs/48061460329'), read.get('/pulls/1916'),
    read.get('/actions/runs/48066310596/artifacts?per_page=100')
  ]);
  const prior = R.validateRelease(location.record).release;
  must(location.blob === BASELINE_BLOB && location.record_digest === BASELINE_DIGEST &&
    prior.kind === 'installed' && prior.repository_sha === PRIOR && prior.application_sha === PRIOR &&
    prior.release.run_id === '48061460329' && prior.closure?.run_id === '48066310596',
  'previous installation changed');
  verifyRun(run,48061460329,'deploy.yml',340734782,PRIOR,'main','push','success');
  verifyPull(pull,1916,PRIOR,'65f9da8a696000495f9ae26e2d9e53bd827c16a7');
  const {pr, ...saved} = prior.closure.binding;
  must(pr === 1916 && equal(saved, binding(pull)) && saved.comment_id === BIND.comment_id &&
    saved.owner_id === BIND.owner_id && Date.parse(saved.updated_at) < Date.parse(BIND.updated_at),
  'previous publisher binding changed');
  await R.authenticatePublication(api, location, {closed:true});
  const proofs = complete(artifacts, 'artifacts');
  must(proofs.length === 1 && proofs[0].id === 16170107071 && !proofs[0].expired &&
    proofs[0].name === 'deployment-release-terminal-48066310596-1' &&
    proofs[0].digest === 'sha256:9e4a11527248b848ea4dcc8d2033bd0015e65665f0e8ad588f807daeb54afb29' &&
    proofs[0].workflow_run?.id === 48066310596 && proofs[0].workflow_run.head_sha === PRIOR,
  'previous terminal artifact changed');
}

function originalChildren(candidates) {
  const parent = 'deploy-proof:v1:' + DEPLOY + ':1';
  const activation = 'monitor-proof:v1:48068401004:1';
  const original = candidates.filter(row => row.event === 'workflow_run' &&
    (row.display_title === parent || row.display_title === activation));
  must(original.length === CHILDREN.length && new Set(original.map(row => row.id)).size === CHILDREN.length &&
    CHILDREN.every(([,id]) => original.some(row => row.id === id)), 'original child set changed');
  return original;
}

async function originalInstallation(read) {
  const [run, git, pr, files, all, records, artifacts, log] = await Promise.all([
    read.get('/actions/runs/' + DEPLOY), read.get('/git/commits/' + MAIN), read.get('/pulls/1918'),
    read.get('/pulls/1918/files?per_page=100&page=1'), census(read, MAIN), jobs(read, DEPLOY, MAIN),
    read.get('/actions/runs/' + DEPLOY + '/artifacts?per_page=100'), read.jobLog(INSTALLER)
  ]);
  verifyRun(run,DEPLOY,'deploy.yml',340734782,MAIN,'main','push','failure');
  verifyPull(pr,1918,MAIN,HEAD);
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
  requireCheckoutTimeout(nativeLog(log, INSTALLER_LOG), MAIN);
  const downstream = originalChildren(all);
  await Promise.all(CHILDREN.map(async ([file, id, workflow, expected]) => {
    const child = downstream.find(r => r.id === id);
    verifyRun(child,id,file,workflow,MAIN,'main','workflow_run','skipped');
    const activation = file === 'modeled-pipeline-monitor-activation.yml';
    must(child.display_title === (activation ? 'monitor-proof:v1:48068401004:1' : 'deploy-proof:v1:' + DEPLOY + ':1'),
      'child parent changed');
    const rows = await jobs(read, id, MAIN);
    must(equal(Object.fromEntries(rows.map(row => [row.name,row.id])), expected) &&
      rows.every(row => row.conclusion === 'skipped' && equal(row.steps, [])), 'downstream ran or changed');
  }));
}

async function checkedHistory(api, read) {
  const [, , status] = await Promise.all([priorInstallation(api, read),
    originalInstallation(read), checkedHttpsPreflight(read, AUDIT, MAIN)]);
  return {previous_pr:1918, previous_sha:MAIN, previous_run_id:String(DEPLOY),
    previous_installation:'partial_after_checkout', previous_install_job_id:INSTALLER,
    previous_application_sha:PRIOR, previous_accepted_record_sha256:BASELINE_DIGEST,
    previous_public_check_run:AUDIT.run, previous_observed_http:status};
}

function proveForward(options) {
  return proveCheckedSuccessor(options, {
    previousPr:1918, main:MAIN, head:HEAD, binding:BIND, pr:options.pr, branch:BRANCH,
    files:FILES, manifestBlob:MANIFEST_BLOB, diagnostics:DIAGNOSTICS, baselineBytes,
    history:read => checkedHistory(options.api, read)
  });
}

function allowedLog(job) {
  return job === INSTALLER || job === AUDIT.job || job === RESUME_JOB;
}

function requireUnstartedLog(lines) {
  const refusal = 'deployment_release=refused reason=untrusted_terminal_log';
  const outcome = '  PLAN_OUTCOME: failure';
  must(lines.filter(line => line === refusal).length === 1 &&
    lines.filter(line => line === outcome).length === 1 &&
    lines.indexOf(refusal) < lines.indexOf(outcome) &&
    !lines.some(line => line.startsWith('production_sha=')), 'PR1919 read-only refusal changed');
}

async function proveUnstarted1919(read) {
  const [run, commit, rows, all, artifacts, rawLog] = await Promise.all([
    read.get('/actions/runs/' + RESUME_RUN), read.get('/git/commits/' + RESUME_BASE),
    jobs(read,RESUME_RUN,RESUME_BASE), census(read,RESUME_BASE),
    read.get('/actions/runs/' + RESUME_RUN + '/artifacts?per_page=100'), read.jobLog(RESUME_JOB)
  ]);
  verifyRun(run,RESUME_RUN,'deploy.yml',340734782,RESUME_BASE,'main','push','failure');
  must(run.head_commit?.id === RESUME_BASE && commit.sha === RESUME_BASE &&
    equal(commit.parents.map(row => row.sha), [MAIN,RESUME_HEAD]) &&
    complete(artifacts,'artifacts').length === 0 &&
    equal(all.filter(row => row.path === '.github/workflows/deploy.yml').map(row => row.id),[RESUME_RUN]),
  'PR1919 merge, run or artifacts changed');
  const results = {
    'verify-syntax':[147539513068,'success'], 'verify-inventory':[147540342114,'success'],
    'verify / application':[147540342059,'success'], 'verify / diagnostics':[147540342085,'success'],
    deploy:[RESUME_JOB,'failure'], verify:[147543373319,'skipped']
  };
  must(rows.length === Object.keys(results).length &&
    rows.every(row => equal([row.id,row.conclusion],results[row.name])) &&
    equal(rows.find(row => row.name === 'verify').steps,[]), 'PR1919 verification changed');
  const installer = rows.find(row => row.id === RESUME_JOB);
  const untouched = ['Prepare canonical SSH private key','Select installation or prove the unchanged application without mutation',
    'Build exact deployment bundle','Sync canonical production checkout','Apply database migrations and fence the old hotel contour',
    'Reconcile canonical MAX webhook ownership','Ensure Metrika offline uploader cron','Apply profile and retain exact diagnostic snapshot'];
  const step = (name, conclusion) => installer.steps.filter(row =>
    row.name === name && row.status === 'completed' && row.conclusion === conclusion).length === 1;
  must(step('Resolve original accepted installation and complete release intent','success') &&
    step('Fail failed installation','failure') && untouched.every(name => step(name,'skipped')),
  'PR1919 protected steps changed');
  requireUnstartedLog(nativeLog(rawLog,RESUME_LOG));

  const deployOrigin = 'deploy-proof:v1:' + RESUME_RUN + ':1';
  const monitorOrigin = 'monitor-proof:v1:48085124959:1';
  const wave = all.filter(row => row.event === 'workflow_run' &&
    [deployOrigin,monitorOrigin].includes(row.display_title));
  must(wave.length === RESUME_CHILDREN.length && new Set(wave.map(row => row.id)).size === wave.length,
    'PR1919 downstream set changed');
  await Promise.all(RESUME_CHILDREN.map(async ([file,id,workflow]) => {
    const row = wave.find(item => item.id === id);
    verifyRun(row,id,file,workflow,RESUME_BASE,'main','workflow_run','skipped');
    must(row.display_title === (file === 'modeled-pipeline-monitor-activation.yml' ? monitorOrigin : deployOrigin),
      'PR1919 downstream parent changed');
    const children = await jobs(read,id,RESUME_BASE);
    must(children.length > 0 && children.every(item => item.conclusion === 'skipped' && equal(item.steps,[])),
      'PR1919 downstream step executed');
  }));
}

function proveResume(options) {
  return proveCheckedSuccessor(options, {
    previousPr:1919, main:RESUME_BASE, head:RESUME_HEAD, binding:RESUME_BIND, pr:options.pr,
    branch:RESUME_BRANCH, files:RESUME_FILES, manifestBlob:RESUME_MANIFEST_BLOB,
    diagnostics:DIAGNOSTICS, baselineBytes,
    history:async read => {
      const [original] = await Promise.all([checkedHistory(options.api, read),proveUnstarted1919(read)]);
      return {...original, unstarted_successor_run:String(RESUME_RUN), expected_checkout_sha:MAIN};
    }
  });
}

module.exports = {BASE: MAIN, BRANCH, RESUME_BASE, RESUME_BRANCH, proveForward, proveResume, allowedLog, requireUnstartedLog};
