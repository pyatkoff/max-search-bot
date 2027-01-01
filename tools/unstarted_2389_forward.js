'use strict';

const {createHash} = require('node:crypto');
const {isDeepStrictEqual: equal} = require('node:util');
const {binding, census, complete, installationSteps, jobs, nativeLog, proveCheckedSuccessor,
  verifyPull, verifyRun} = require('./partial_install_1662_forward');

// PR #2389 never reached checkout. This only admits a new fully checked main push.
const BASE = 'e4beb607975d2e49330b20fd5e108d0395e3e006';
const BRANCH = 'fix/manager3-2389-checked-forward-20270102';
const CHECKOUT = '7a940b2191567b1af2de146730dda169aa3cc231';
const HEAD = '852f8dc370820bdc286609860f48be1f46081584';
const TREE = 'dbbe7e0b8a29b0babdd5babafc3659c754ace0c5';
const BIND = {comment_id:6930365076, head_sha:HEAD, owner_id:226193297, updated_at:'2027-01-01T22:54:30Z'};
const DIAGNOSTICS = '2e3fbdf33eb6e585faf3d06334dcec59096eb983';
const BASELINE_BLOB = '41060b00e75c59e3e7f54616db2e5b038486396a';
const BASELINE_DIGEST = 'e31aac5063932f5c6223047162b55854bf85d11b48826d714ad4d30985402d1f';
const DEPLOY = 53212484007;
const FORWARD = Object.freeze({pr:2389,sha:BASE,deploy:String(DEPLOY)});
const JOB = 164787674190;
const INSTALLER_LOG = '18426cf6942074a4c496172fdb1c22fdb30db64b06f9d1b8a1144a56cba85f19';
const AUDIT = 53215075575;
const AUDIT_JOB = 164792531944;
const AUDIT_LOG = '7a5efcf7eeeadb8b83d7980c8517ae690a78e97ea7eaa2fe57296e326052ca61';
const SOURCE = '13777c9f52a7c0880259a6cbab50d817e595f1f0';
const AUDIT_FILE = 'manager3-readback-2389.yml';
const PREFIX = '.github/workflows/';
const FILES = {
  '.github/workflows/deploy.yml':'modified',
  'resources/max2-common-v2/release-manifest.json':'modified',
  'tests/fixtures/pr2357/release_priority.js.txt':'added',
  'tests/run_deploy_2389_bundle.py':'added',
  'tests/run_deployment_release_regression.js':'modified',
  'tools/deploy_2389_bundle.sh':'added',
  'tools/deployment_release.js':'modified',
  'tools/release_priority.js':'modified',
  'tools/unstarted_2389_forward.js':'added'
};
const MANIFEST_BLOB = '5861343b73ff1bbc60b6f2b960e048d0ff3ff81c';

const CHILDREN = [
  ['modeled-pipeline-monitor-activation.yml',53213713579,406292013,{'activate':164788218854}],
  ['max-tls-preflight.yml',53213708215,349298737,{'strict-tls-preflight':164788203588}],
  ['max-production-health.yml',53213708286,346592110,{'inspect':164788202993}],
  ['live-session-diagnostics.yml',53213708218,341564607,{'publish':164788201906}],
  ['tour-selection-host.yml',53213708134,396440679,{'host':164788202462,'independent-editor':164788256487}],
  ['telegram-production-health.yml',53213708140,345804963,{'inspect':164788202838}],
  ['publish-conversation-diagnostics.yml',53213708259,341141254,{'publish':164788242527}],
  ['modeled-conversion-value-export.yml',53213708207,404979772,{'configure':164788203243,'release-slot':164788204109,'release-slot-recovery':164788240911}],
  ['modeled-conversion-monitor.yml',53213708245,406167317,{'monitor':164788203358}]
];

function must(value, reason) {
  if (!value) throw new Error('unstarted-install-2389: ' + reason);
}
function allowedLog(job) {
  return job === JOB || job === AUDIT_JOB;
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
  const [location,run,pull] = await Promise.all([
    R.readRecord(api, DIAGNOSTICS), read.get('/actions/runs/53204296408'), read.get('/pulls/2388')
  ]);
  const prior = R.validateRelease(location.record).release;
  must(location.blob === BASELINE_BLOB && location.record_digest === BASELINE_DIGEST &&
    prior.kind === 'installed' && prior.repository_sha === CHECKOUT && prior.application_sha === CHECKOUT &&
    prior.release.run_id === '53204296408' && prior.closure?.run_id === '53205938409', 'previous installation changed');
  verifyRun(run,53204296408,'deploy.yml',340734782,CHECKOUT,'main','push','success');
  verifyPull(pull,2388,CHECKOUT,'4990e8c052f109bb9331e08da1f3a0e277fe5fd3');
  const {pr, ...saved} = prior.closure.binding;
  must(pr === 2388 && equal(saved,binding(pull)) && saved.comment_id === BIND.comment_id &&
    saved.owner_id === BIND.owner_id && saved.updated_at === '2027-01-01T21:44:20Z',
  'previous publisher changed');
  await R.resolveCurrent(api,{sha:CHECKOUT},location);
  await R.requireOps(api,CHECKOUT);
}

// Sync uses continue-on-error. Bind both the actual SCP failure before the
// remote sync command and the skipped stages, not the step's API conclusion.
function requireScpFailure(lines) {
  const clean = lines.map(line => line.replace(/\x1b\[[0-9;]*[A-Za-z]/g,''));
  const bundle = '/tmp/max-search-production-' + BASE + '.bundle';
  const failure = 'scp: write remote "' + bundle + '": Failure';
  const index = clean.indexOf(failure);
  must(index > 0 && clean.lastIndexOf(failure) === index &&
    clean[index+1] === 'scp: failed to upload file /home/runner/work/_temp/production-deploy.bundle to ' + bundle &&
    clean[index+2] === '##[error]Process completed with exit code 1.' &&
    clean[index+3] === '##[group]Run test "$PROVENANCE_OUTCOME" = success' &&
    clean.slice(0,index).includes('  PREVIOUS_MAIN_SHA: ' + CHECKOUT), 'original SCP refusal changed');
  must(equal(clean.slice(index+3).filter(line => /^  [A-Z_]+_OUTCOME: /.test(line)), [
    '  PROVENANCE_OUTCOME: success','  PLAN_OUTCOME: success','  RELEASE_OUTCOME: success',
    '  KEY_OUTCOME: success','  BUNDLE_OUTCOME: success','  SYNC_OUTCOME: failure',
    '  MIGRATION_OUTCOME: skipped','  MAX_WEBHOOK_OUTCOME: skipped','  METRIKA_CRON_OUTCOME: skipped',
    '  INSTALLED_OUTCOME: skipped']), 'installer outcome changed');
  must(!clean.some(line => /^(?:production_sha|monitor_journal_lock|app_migration_pending_zero)=/.test(line)),
    'original sync write observed');
}

// A historical capacity observation is not permission to install or clean up.
function requireReadback(lines) {
  const volume = {free_inodes:24340637,free_mib:72,read_only:false,writable:true};
  const receipt = {accepted_checkout:true,app:volume,partial_bytes:82513920,quota:'no_warning',
    same_device:true,tmp:volume};
  must(equal(lines.filter(l => /^(PR2389_STORAGE\b|##\[error\])/.test(l)),
    ['PR2389_STORAGE ' + JSON.stringify(receipt)]), 'readback result changed');
}

function requireSteps(job, id, name, result, steps) {
  must(job?.id === id && job.name === name && job.conclusion === result && Array.isArray(job.steps) &&
    job.steps.every(s => s.status === 'completed') &&
    equal(job.steps.map(s => [s.number,s.name,s.conclusion]),steps), 'job changed: ' + name);
}
function requireDeployment(records) {
  must(records.length === 6,'deployment job count changed');
  const get = name => records.find(row => row.name === name);
  for (const [name,id] of [['verify-syntax',164784352878],['verify-inventory',164784737873],
    ['verify / diagnostics',164784737835],['verify / application',164784737853]]) {
    const syntax = name === 'verify-syntax';
    const checks = syntax ? ['PHP syntax check','Select bounded production verification profile'] :
      [name === 'verify-inventory' ? 'Run assigned architecture checks' : 'Run every required group in this lane'];
    const names = ['Set up job','Checkout exact verification SHA','Setup PHP',...checks,
      'Post Checkout exact verification SHA','Complete job'];
    const numbers = syntax ? [1,2,3,4,5,10,11] : [1,2,3,4,8,9];
    requireSteps(get(name),id,name,'success',names.map((n,i) => [numbers[i],n,'success']));
  }
  const numbers = [1,2,3,4,5,6,7,8,9,10,11,12,13,14,28,29];
  requireSteps(get('deploy'),JOB,'deploy','failure',
    installationSteps.map(([name,result],i) => [numbers[i],name,result]));
  requireSteps(get('verify'),164788184641,'verify','skipped',[]);
}

async function downstream(read, all) {
  const parent = 'deploy-proof:v1:' + DEPLOY + ':1';
  const activation = 'monitor-proof:v1:53213708245:1';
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
  const [run,commit,head,pr,all,records,artifacts,log] = await Promise.all([
    read.get('/actions/runs/' + DEPLOY),read.get('/git/commits/' + BASE),read.get('/git/commits/' + HEAD),
    read.get('/pulls/2389'),census(read,BASE),jobs(read,DEPLOY,BASE),
    read.get('/actions/runs/' + DEPLOY + '/artifacts?per_page=100'),read.jobLog(JOB)
  ]);
  verifyRun(run,DEPLOY,'deploy.yml',340734782,BASE,'main','push','failure');
  verifyPull(pr,2389,BASE,HEAD);
  must(equal(binding(pr),BIND) && pr.base.sha === CHECKOUT && pr.head.ref === 'feature/manager3-lifecycle48-20270102' &&
    pr.user?.id === BIND.owner_id && commit.sha === BASE && equal(commit.parents.map(p => p.sha),[CHECKOUT,HEAD]) &&
    commit.tree?.sha === TREE && head.sha === HEAD && equal(head.parents.map(p => p.sha),[CHECKOUT]) &&
    head.tree?.sha === TREE && pr.changed_files === 31,'original source changed');
  const deployments = all.filter(r => r.path === PREFIX + 'deploy.yml' || r.workflow_id === 340734782);
  must(run.head_commit?.id === BASE && complete(artifacts,'artifacts').length === 0 &&
    deployments.length === 1,'original deployment repeated or artifacts changed');
  verifyRun(deployments[0],DEPLOY,'deploy.yml',340734782,BASE,'main','push','failure');
  requireDeployment(records);
  requireScpFailure(nativeLog(log,INSTALLER_LOG));
  await downstream(read,all);
}

async function readback(read) {
  const path = PREFIX + AUDIT_FILE;
  const [run,commit,relation,all,records,artifacts,log] = await Promise.all([
    read.get('/actions/runs/' + AUDIT),read.get('/git/commits/' + SOURCE),
    read.get('/compare/' + BASE + '...' + SOURCE + '?per_page=1'),census(read,SOURCE),
    jobs(read,AUDIT,SOURCE),read.get('/actions/runs/' + AUDIT + '/artifacts?per_page=100'),read.jobLog(AUDIT_JOB)
  ]);
  verifyRun(run,AUDIT,AUDIT_FILE,477227174,SOURCE,'ops/manager3-readback-2389-20270102','push','success');
  must(commit.sha === SOURCE && equal(commit.parents.map(p => p.sha),[BASE]) &&
    relation.status === 'ahead' && relation.merge_base_commit?.sha === BASE &&
    equal(relation.files.map(f => [f.filename,f.status,f.sha]),[[path,'added','ff9245f60066aacf4e3c7c53426fbb3335360c84']]) &&
    equal(all.filter(r => r.path === path || r.workflow_id === 477227174).map(r => r.id),[AUDIT]) &&
    complete(artifacts,'artifacts').length === 0 && records.length === 1,'readback source or history changed');
  const steps = ['Set up job','Confirm exact failed installation and unchanged owner',
    'Check only the accepted application and transfer capacity','Complete job'];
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
  must(Number.isSafeInteger(options?.pr) && options.pr > 2389,'invalid successor number');
  must(/^[0-9a-f]{40}$/.test(MANIFEST_BLOB) &&
    FILES['resources/max2-common-v2/release-manifest.json'] === 'modified','successor manifest not pinned');
  const R = require('./deployment_release');
  must(typeof options.api === 'function' && typeof options.api.jobLog === 'function','read-only adapter missing');
  // Check the forward marker on every successor read, including the final anchors.
  const api = async (method,path) => {
    const response = await options.api(method,path);
    if (path === R.API_ROOT + '/pulls/' + options.pr) R.forwardMarker(response,options.head,2389);
    return response;
  };
  api.jobLog = id => options.api.jobLog(id);
  return proveCheckedSuccessor({...options,api}, {
    previousPr:2389, main:BASE, head:HEAD, binding:BIND, pr:options.pr, branch:BRANCH,
    files:FILES, manifestBlob:MANIFEST_BLOB, diagnostics:DIAGNOSTICS, baselineBytes,
    history:async read => {
      const [head, merge] = await Promise.all([
        read.get('/git/commits/' + options.head),
        options.phase === 'installation' ? read.get('/git/commits/' + options.source) : null
      ]);
      requireTrees(head,merge,options);
      // The readback describes the failed attempt only. It is not a live space check.
      await Promise.all([priorInstallation(options.api,read),originalInstallation(read),readback(read)]);
      return {previous_pr:2389,previous_sha:BASE,previous_run_id:String(DEPLOY),
        previous_installation:'unstarted_sync',previous_install_job_id:JOB,
        previous_application_sha:CHECKOUT,previous_accepted_record_sha256:BASELINE_DIGEST,
        previous_readback_run:AUDIT,expected_checkout_sha:CHECKOUT};
    }
  });
}

module.exports = {BASE,BRANCH,CHECKOUT,JOB,FORWARD,requireTrees,allowedLog,proveForward,requireScpFailure,requireReadback,requireDeployment};
