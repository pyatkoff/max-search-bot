'use strict';

const {createHash} = require('node:crypto');
const {isDeepStrictEqual: equal} = require('node:util');
const {binding, census, complete, installationSteps, jobs, nativeLog, proveCheckedSuccessor,
  verifyPull, verifyRun} = require('./partial_install_1662_forward');

const BASE = '6aaeb068045b6135ffc21f53e92fa115b6939172';
const BRANCH = 'fix/pr1991-checked-forward-20261212';

// The successor file set and its reviewed manifest are one admission boundary.
const FILES = {
  'tests/fixtures/pr1973/release_priority.js.txt':'added',
  'tests/run_deployment_release_regression.js':'modified',
  'manager/ai-draft.php':'modified',
  'manager/assets/workspace-v2-ai-draft.js':'modified',
  'manager3/README.md':'modified',
  'services/Manager3PreviewAccess.php':'modified',
  'tests/fixtures/manager_ai_draft_http_fixture.php':'modified',
  'tests/run_manager3_preview_regression.php':'modified',
  'tests/run_manager_ai_draft_endpoint_regression.php':'modified',
  'tests/run_partial_install_1662_forward_sync.py':'modified',
  'tests/visual/manager-ai-draft.spec.js':'modified',
  'tools/install_manager3_owner_preview.php':'removed',
  '.github/workflows/deploy.yml':'modified',
  'resources/max2-common-v2/release-manifest.json':'modified',
  'tests/run_partial_install_1991_forward_regression.js':'added',
  'tools/deployment_release.js':'modified',
  'tools/partial_install_1991_forward.js':'added',
  'tools/release_priority.js':'modified'
};
const MANIFEST_BLOB = 'ef79df1ebc48f843b7cafcfa95c276d02d327619';

const HEAD = '546183195ae2858dab32c51648e99552eec729d0';
const TREE = '7b2984e288e31dced5f80689aadd88175c2338af';
const PRIOR = '6efa6b8e9a3a93f766fa37c5c26410a330aa961c';
const BIND = {comment_id:6930365076, head_sha:HEAD, owner_id:226193297, updated_at:'2026-12-12T13:32:37Z'};
const DIAGNOSTICS = 'fe3ce8721a05f72b770cb77fb0c90403163d75b4';
const BASELINE_BLOB = 'cf23c7a9f88583df9b576955d9ea2a5ec4985792';
const BASELINE_DIGEST = '34375e6be32cf161217d26c6edff6ef01e2667119dcfa5070c9f05c005d43082';
const DEPLOY = 48980634334;
const INSTALLER = 150654033366;
const INSTALLER_LOG = 'e01813e91ac4490ad35937e6ad2cb66988ada081180c49386a67d9523657513f';
const AUDIT = 48981902627;
const AUDIT_JOB = 150656487625;
const AUDIT_LOG = '3216bdbe75fa5517cab4b98da8067f8d03a0fb6f48db970ac0d256f8136179a0';
const SOURCE = 'a2acb9ac4bc87ff80827d3e087f485fbbccd0100';
const AUDIT_FILE = 'manager3-readback-1991.yml';
const PREFIX = '.github/workflows/';
const ORIGINAL_FILES = [
  ['.github/workflows/deploy.yml','88d861849f8678ed1d8d3f2dc1fe90481eb99a34','modified'],
  ['manager/ai-draft.php','6e35376e1cfd5fb3562428220f533088854625fc','modified'],
  ['manager/assets/workspace-v2-ai-draft.js','93c971b5a35d316e2d85440baf53f125cd49a415','modified'],
  ['manager3/README.md','68f6eba262fd169acff5f8193b7f9c9fbee4e92a','modified'],
  ['services/ManagerAutomaticDraftService.php','2d568b87fc4918040c7e3e12f230dcf69f6e6330','modified'],
  ['tests/fixtures/manager_ai_draft_http_fixture.php','0fe7a79772e9be517cf095bc4de0f1f6f2c5e7a0','modified'],
  ['tests/run_manager3_preview_regression.php','4d5c2156b9b8d46394115d260213867853e81877','modified'],
  ['tests/run_manager_ai_draft_endpoint_regression.php','e1f374f0b826a1a093d9a1df5ab3b93e3f9075a4','modified'],
  ['tests/run_manager_prepared_reply_regression.php','e3f7889e8a102130baf7dc9da15135429965947e','modified'],
  ['tests/visual/manager-ai-draft.spec.js','a0ea052f9d8a21701a955bbcd4354bd47d27da28','modified'],
  ['tools/install_manager3_owner_preview.php','49cb34a504ff8473e42ad646d2f8f5ed4612c0aa','added']
];
const CHILDREN = [
  ['modeled-pipeline-monitor-activation.yml',48981442988,406292013,{activate:150655053665}],
  ['tour-selection-host.yml',48981437852,396440679,{host:150655006673,'independent-editor':150655048957}],
  ['live-session-diagnostics.yml',48981437900,341564607,{publish:150655052437}],
  ['publish-conversation-diagnostics.yml',48981438051,341141254,{publish:150655054621}],
  ['max-tls-preflight.yml',48981438031,349298737,{'strict-tls-preflight':150655006414}],
  ['modeled-conversion-monitor.yml',48981437893,406167317,{monitor:150655035689}],
  ['modeled-conversion-value-export.yml',48981437855,404979772,
    {'release-slot-recovery':150655005920,'release-slot':150655006472,configure:150655050939}],
  ['telegram-production-health.yml',48981437887,345804963,{inspect:150655006298}],
  ['max-production-health.yml',48981438098,346592110,{inspect:150655006996}]
];

function must(value, reason) {
  if (!value) throw new Error('partial-install-1991: ' + reason);
}
function allowedLog(job) {
  return job === INSTALLER || job === AUDIT_JOB;
}

function baselineBytes(file) {
  must(file?.type === 'file' && file.path === 'deploy_status.json' && file.encoding === 'base64' &&
    file.sha === BASELINE_BLOB && file.size === 4206 && typeof file.content === 'string', 'previous record changed');
  const encoded = file.content.replace(/\n/g, '');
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
    R.readRecord(api, DIAGNOSTICS), read.get('/actions/runs/48973947933'), read.get('/pulls/1887'),
    read.get('/actions/runs/48974783937/artifacts?per_page=100')
  ]);
  const prior = R.validateRelease(location.record).release;
  must(location.blob === BASELINE_BLOB && location.record_digest === BASELINE_DIGEST &&
    prior.kind === 'installed' && prior.repository_sha === PRIOR && prior.application_sha === PRIOR &&
    prior.release.run_id === '48973947933' && prior.closure?.run_id === '48974783937', 'previous installation changed');
  verifyRun(run,48973947933,'deploy.yml',340734782,PRIOR,'main','push','success');
  verifyPull(pull,1887,PRIOR,'34dccf1caddbfabcec2a1c291ddf90acb44d896d');
  const {pr, ...saved} = prior.closure.binding;
  must(pr === 1887 && equal(saved,binding(pull)) && saved.comment_id === BIND.comment_id &&
    saved.owner_id === BIND.owner_id && Date.parse(saved.updated_at) < Date.parse(BIND.updated_at),
  'previous publisher changed');
  await R.authenticatePublication(api,location,{closed:true});
  const proofs = complete(artifacts,'artifacts');
  const item = proofs[0];
  must(proofs.length === 1 && item.id === 16616972221 && item.expired === false &&
    item.name === 'deployment-release-terminal-48974783937-1' && item.size_in_bytes === 503 &&
    item.digest === 'sha256:f8d67cda3af3234c071659ec0ec0575e3afd8e7163cdc0d1a86f981f518bea9a' &&
    item.workflow_run?.id === 48974783937 && item.workflow_run.head_sha === PRIOR, 'terminal artifact changed');
}

// The profile step has continue-on-error. The job API reports success even
// though the installer and the final outcome check each exited with code 1.
function requirePreviewFailure(lines) {
  const error = '##[error]Process completed with exit code 1.';
  const selected = lines.filter(line =>
    /^(production_sha=|MANAGER3_OWNER_PREVIEW=|##\[error\]|  (?:[A-Z_]+_OUTCOME|RELEASE_KIND):)/.test(line));
  must(equal(selected, ['production_sha=' + BASE,'MANAGER3_OWNER_PREVIEW=unconfirmed',error,
    '  PROVENANCE_OUTCOME: success','  PLAN_OUTCOME: success','  RELEASE_OUTCOME: success',
    '  RELEASE_KIND: installed','  KEY_OUTCOME: success','  BUNDLE_OUTCOME: success','  SYNC_OUTCOME: success',
    '  MIGRATION_OUTCOME: success','  MAX_WEBHOOK_OUTCOME: success','  METRIKA_CRON_OUTCOME: success',
    '  INSTALLED_OUTCOME: failure',error]), 'installer outcome changed');
}
function requireReadback(lines) {
  const checks = {functions:true,source:true,canonical_dir:true,directory_writable:true,
    acl_present:false,marker_present:false,unique:true,case_match:false,case_only_difference:true,
    active_admin:true,project_member:true,allowed:false};
  must(equal(lines.filter(l => /^(M3_READBACK\b|##\[error\])/.test(l)),
    ['M3_READBACK ' + JSON.stringify({stage:'done',checks})]), 'readback result changed');
}

function requireSteps(job, id, name, result, steps) {
  must(job?.id === id && job.name === name && job.conclusion === result && Array.isArray(job.steps) &&
    job.steps.every(s => s.status === 'completed') &&
    equal(job.steps.map(s => [s.number,s.name,s.conclusion]),steps), 'job changed: ' + name);
}
function requireDeployment(records) {
  must(records.length === 6,'deployment job count changed');
  const get = name => records.find(row => row.name === name);
  for (const [name,id] of [['verify-syntax',150652413350],['verify-inventory',150652794474],
    ['verify / diagnostics',150652794516],['verify / application',150652794521]]) {
    const syntax = name === 'verify-syntax';
    const checks = syntax ? ['PHP syntax check','Select bounded production verification profile'] :
      [name === 'verify-inventory' ? 'Run assigned architecture checks' : 'Run every required group in this lane'];
    const names = ['Set up job','Checkout exact verification SHA','Setup PHP',...checks,
      'Post Checkout exact verification SHA','Complete job'];
    const numbers = syntax ? [1,2,3,4,5,10,11] : [1,2,3,4,8,9];
    requireSteps(get(name),id,name,'success',names.map((n,i) => [numbers[i],n,'success']));
  }
  const numbers = [1,2,3,4,5,6,7,8,9,10,11,12,13,14,28,29];
  requireSteps(get('deploy'),INSTALLER,'deploy','failure',
    installationSteps.map(([name],i) => [numbers[i],name,i === 13 ? 'failure' : 'success']));
  requireSteps(get('verify'),150654991397,'verify','skipped',[]);
}

async function downstream(read, all) {
  const parent = 'deploy-proof:v1:' + DEPLOY + ':1';
  const activation = 'monitor-proof:v1:48981437893:1';
  const wave = all.filter(r => r.event === 'workflow_run' && [parent,activation].includes(r.display_title));
  must(wave.length === CHILDREN.length,'child set changed');
  await Promise.all(CHILDREN.map(async ([file,id,workflow,expected]) => {
    const run = wave.find(r => r.id === id);
    verifyRun(run,id,file,workflow,BASE,'main','workflow_run','skipped');
    must(run.display_title === (file === 'modeled-pipeline-monitor-activation.yml' ? activation : parent),
      'child origin changed');
    const rows = await jobs(read,id,BASE);
    must(equal(Object.fromEntries(rows.map(row => [row.name,row.id])),expected) &&
      rows.every(row => row.conclusion === 'skipped' && equal(row.steps,[])), 'downstream executed or changed');
  }));
}

async function originalInstallation(read) {
  const [run,commit,head,pr,files,all,records,artifacts,log] = await Promise.all([
    read.get('/actions/runs/' + DEPLOY),read.get('/git/commits/' + BASE),read.get('/git/commits/' + HEAD),
    read.get('/pulls/1991'),read.get('/pulls/1991/files?per_page=100&page=1'),census(read,BASE),
    jobs(read,DEPLOY,BASE),read.get('/actions/runs/' + DEPLOY + '/artifacts?per_page=100'),read.jobLog(INSTALLER)
  ]);
  verifyRun(run,DEPLOY,'deploy.yml',340734782,BASE,'main','push','failure');
  verifyPull(pr,1991,BASE,HEAD);
  // PR1991 was squashed. Its single-parent commit has exactly the reviewed head tree.
  must(equal(binding(pr),BIND) && pr.base.sha === PRIOR && pr.head.ref === 'prep/m3-personal-preview-20261212' &&
    pr.user?.id === BIND.owner_id && commit.sha === BASE && equal(commit.parents.map(p => p.sha),[PRIOR]) &&
    commit.tree?.sha === TREE && head.sha === HEAD && head.tree?.sha === TREE &&
    pr.changed_files === ORIGINAL_FILES.length && Array.isArray(files) &&
    equal(files.map(f => [f.filename,f.sha,f.status]),ORIGINAL_FILES),'squashed source changed');
  const deployments = all.filter(r => r.path === PREFIX + 'deploy.yml' || r.workflow_id === 340734782);
  must(run.head_commit?.id === BASE && complete(artifacts,'artifacts').length === 0 &&
    deployments.length === 1,'original deployment repeated or artifacts changed');
  verifyRun(deployments[0],DEPLOY,'deploy.yml',340734782,BASE,'main','push','failure');
  requireDeployment(records);
  requirePreviewFailure(nativeLog(log,INSTALLER_LOG));
  await downstream(read,all);
}

async function readback(read) {
  const path = PREFIX + AUDIT_FILE;
  const [run,commit,relation,all,records,artifacts,log] = await Promise.all([
    read.get('/actions/runs/' + AUDIT),read.get('/git/commits/' + SOURCE),
    read.get('/compare/' + BASE + '...' + SOURCE + '?per_page=1'),census(read,SOURCE),
    jobs(read,AUDIT,SOURCE),read.get('/actions/runs/' + AUDIT + '/artifacts?per_page=100'),read.jobLog(AUDIT_JOB)
  ]);
  verifyRun(run,AUDIT,AUDIT_FILE,451157245,SOURCE,'ops/manager3-readback-1991-20261212','push','success');
  must(commit.sha === SOURCE && equal(commit.parents.map(p => p.sha),[BASE]) &&
    relation.status === 'ahead' && relation.merge_base_commit?.sha === BASE &&
    equal(relation.files.map(f => [f.filename,f.status,f.sha]),[[path,'added','faf02b58d9a7099246936ed21343885ad1c0115e']]) &&
    equal(all.filter(r => r.path === path || r.workflow_id === 451157245).map(r => r.id),[AUDIT]) &&
    complete(artifacts,'artifacts').length === 0 && records.length === 1,'readback source or history changed');
  const steps = ['Set up job','Confirm exact failed installation and unchanged owner',
    'Read current booleans only','Complete job'];
  requireSteps(records[0],AUDIT_JOB,'readback','success',steps.map((s,i) => [i+1,s,'success']));
  requireReadback(nativeLog(log,AUDIT_LOG));
}

function requireTrees(head, merge, options) {
  must(head?.sha === options.head && /^[a-f0-9]{40}$/.test(head.tree?.sha) &&
    equal(head.parents?.map(p=>p.sha),[BASE]), 'successor must be one reviewed commit');
  if (options.phase === 'installation') {
    must(merge?.sha === options.source && equal(merge.parents?.map(p=>p.sha),[BASE,options.head]) &&
      merge.tree?.sha === head.tree.sha, 'merged tree differs from reviewed head');
  }
}

async function proveForward(options) {
  must(Number.isSafeInteger(options?.pr) && options.pr > 1991,'invalid successor number');
  must(/^[0-9a-f]{40}$/.test(MANIFEST_BLOB) &&
    FILES['resources/max2-common-v2/release-manifest.json'] === 'modified','successor manifest not pinned');
  return proveCheckedSuccessor(options, {
    previousPr:1991, main:BASE, head:HEAD, binding:BIND, pr:options.pr, branch:BRANCH,
    files:FILES, manifestBlob:MANIFEST_BLOB, diagnostics:DIAGNOSTICS, baselineBytes,
    history:async read => {
      const [head, merge] = await Promise.all([
        read.get('/git/commits/' + options.head),
        options.phase === 'installation' ? read.get('/git/commits/' + options.source) : null
      ]);
      requireTrees(head,merge,options);
      // The readback describes the failed attempt only. Never infer current grants from it.
      await Promise.all([priorInstallation(options.api,read),originalInstallation(read),readback(read)]);
      return {previous_pr:1991,previous_sha:BASE,previous_run_id:String(DEPLOY),
        previous_installation:'partial_after_checkout',previous_install_job_id:INSTALLER,
        previous_application_sha:PRIOR,previous_accepted_record_sha256:BASELINE_DIGEST,
        previous_readback_run:AUDIT,expected_checkout_sha:BASE};
    }
  });
}

module.exports = {requireTrees,BASE,BRANCH,allowedLog,proveForward,requirePreviewFailure,requireReadback,requireDeployment};
