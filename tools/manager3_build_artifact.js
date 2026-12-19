'use strict';

// Local commissioning only. The caller supplies independent pins, recipient
// material and a read API. Never publish, install, sign a grant or close a slot.
const {execFileSync} = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const R = require('./deployment_release');
const {transferMetadata} = require('./manager3_transfer');
const {prepareRestoreBuild, withReviewedBuild} = require('./manager3_restore_history');
const {receiverCheck, confirmDestination} = require('./manager3_build_receiver');
const check = R.requireValue;
const uploadStep = 'Transfer sealed Manager3 build';
const hash = data => crypto.createHash('sha256').update(data).digest('hex');
const digest = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
const id = value => Number.isSafeInteger(value) && value > 0;
const artifactName = run => 'manager3-build-' + run + '-1';

function bounded(command, args, input) {
  try {
    return execFileSync(command, args, {input, stdio:['pipe','pipe','pipe'], timeout:30000,
      maxBuffer:R.MAX_ARCHIVE, env:{PATH:process.env.PATH, GIT_ALLOW_PROTOCOL:'', GIT_NO_LAZY_FETCH:'1', GIT_OPTIONAL_LOCKS:'0'}});
  } catch {
    throw new R.Refusal('build_transport_invalid');
  }
}

// The package builder independently rejects additions, mode changes, and
// anything outside the interface. Classify both sides of the transfer from
// the verified trees, never from a filename in the archive.
function scope(repository, base, source) {
  check(R.sha(base) && R.sha(source), 'build_revision');
  const names = bounded('git', ['--no-replace-objects','-C',repository,'diff','--no-ext-diff',
    '--no-renames','--ignore-submodules=none','--name-only','-z',base,source,'--']).toString().split('\0');
  check(names.pop()==='' && names.length>0, 'build_empty');
  const css = ['manager3/assets/manager3.css','manager3/manager3-inbox.css'];
  const js = ['manager3/assets/manager3.js',
    'manager3/manager3-reader.mjs','manager3/manager3-inbox.mjs'];
  const read = 'manager3/read-profile.json';
  check(names.every(n=>css.includes(n) || js.includes(n) || n===read), 'build_requires_app');
  return [names.some(n=>css.includes(n)) && 'css', names.some(n=>js.includes(n)) && 'js',
    names.includes(read) && 'read'].filter(Boolean).join('+');
}

function recipient(cert, fingerprint) {
  // Pin exact certificate bytes before using the public key. Do not select
  // a recipient certificate or private key from any transferred material.
  const bytes = fs.readFileSync(cert);
  check(digest(fingerprint) && hash(bytes) === fingerprint, 'build_recipient');
  const certificate = new crypto.X509Certificate(bytes);
  const now = Date.now();
  check(Date.parse(certificate.validFrom) <= now && now < Date.parse(certificate.validTo)
    && certificate.publicKey.asymmetricKeyType === 'rsa', 'build_certificate');
  return certificate.toString();
}

// Before the merge. Only the sealed member goes in the upload directory.
// The build receipt returned here travels independently of the ZIP.
function prepareBuildArtifact(repository, {base, source, certificate_sha256}, cert, directory, destination = {}) {
  const certificate = recipient(cert, certificate_sha256);
  const kind = scope(repository, base, source);
  const pin = {base, source, kind, certificate_sha256};
  confirmDestination(destination, pin);
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-build-'));
  try {
    const output = path.join(temp, 'package');
    const packet = prepareRestoreBuild(repository, {base, source}, output);
    const {version} = R.readJson(path.join(output, 'receipt.json'));
    // Seal to a private copy of the exact verified certificate even if the
    // external file changes between preparation and the OpenSSL call.
    const copy = path.join(temp, 'recipient.pem');
    fs.writeFileSync(copy, certificate, {flag:'wx', mode:0o600});
    confirmDestination(destination, pin);
    const sealed = bounded('openssl', ['cms','-encrypt','-binary','-outform','DER','-aes-256-gcm',
      '-recip',copy,'-keyopt','rsa_padding_mode:oaep','-keyopt','rsa_oaep_md:sha256'], packet);
    check(sealed.length > 0 && sealed.length <= R.MAX_ARCHIVE - 4096, 'build_size');
    fs.mkdirSync(directory, {mode:0o700});
    fs.writeFileSync(path.join(directory, 'manager3-ui.p7m'), sealed, {flag:'wx', mode:0o600});
    return {base, source, kind, version, certificate_sha256, sealed_sha256:hash(sealed), transfer_sha256:hash(packet)};
  } finally {
    fs.rmSync(temp, {recursive:true, force:true});
  }
}

function checkCheckout(checkout, merge) {
  const git = (...args) => bounded('git', ['--no-replace-objects','-C',checkout,...args]).toString().trim();
  check(git('rev-parse','--show-toplevel') === checkout && git('rev-parse','HEAD') === merge
    && !git('status','--porcelain=v1'), 'build_checkout');
}

async function origin(api, pin) {
  const {run_id, repository_id, job_id, merge, artifact_id, zip_sha256} = pin;
  const url = R.API_ROOT + '/actions/runs/' + run_id;
  const run = await api('GET', url);
  R.runIdentity(run, {id:run_id, attempt:1, head:merge, workflow:R.DEPLOY, event:'push'});
  check(run.repository?.id === repository_id && R.stamp(run.run_started_at) && R.stamp(run.updated_at)
    && run.created_at <= run.run_started_at, 'build_run');
  const jobs = R.boundedList(await api('GET', url + '/attempts/1/jobs?per_page=100'), 'jobs', 'build_jobs');
  const producers = jobs.filter(j => j.name === 'deploy');
  const [job] = producers;
  check(producers.length === 1 && job.id === job_id && job.run_id === run_id && job.run_attempt === 1
    && job.head_sha === merge && job.status === 'completed' && job.conclusion === 'success'
    && R.stamp(job.started_at) && R.stamp(job.completed_at) && run.run_started_at <= job.started_at
    && job.completed_at <= run.updated_at && Array.isArray(job.steps), 'build_job');
  const uploads = job.steps.filter(s => s.name === uploadStep);
  const [step] = uploads;
  check(uploads.length === 1 && step.number === pin.upload_number && step.status === 'completed' && step.conclusion === 'success'
    && R.stamp(step.started_at) && R.stamp(step.completed_at) && job.started_at <= step.started_at
    && step.completed_at <= job.completed_at, 'build_step');
  const meta = await transferMetadata(api, run, artifactName(run_id));
  check(meta.id === artifact_id && meta.digest === 'sha256:' + zip_sha256
    && step.started_at <= meta.created_at && meta.created_at <= step.completed_at, 'build_artifact');
  return R.clone({meta, started_at:run.run_started_at, completed_at:job.completed_at, step});
}

// A separate consumer gets its own checkout of the exact merge. The producer
// directory and plaintext are not inputs. No archive or keys in the result.
async function inspectBuildArtifact(context, inspect) {
  const {api, checkout, expected, cert, key} = context;
  const pin = R.clone(expected);
  check(R.keys(pin,['base','source','reviewed','review_sha256','merge','kind','version','certificate_sha256','sealed_sha256',
    'transfer_sha256','zip_sha256','run_id','repository_id','job_id','artifact_id','upload_number',
    'receiver_run_id','receiver_job_id']) && ['css','js','css+js','read','css+read','js+read','css+js+read'].includes(pin.kind)
    && [pin.run_id,pin.repository_id,pin.job_id,pin.artifact_id,pin.upload_number,
      pin.receiver_run_id,pin.receiver_job_id].every(id)
    && [pin.base,pin.source,pin.merge,pin.reviewed].every(R.sha)
    && [pin.zip_sha256,pin.sealed_sha256,pin.transfer_sha256,pin.review_sha256].every(digest)
    && typeof pin.version === 'string' && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(pin.version)
    && typeof inspect === 'function', 'build_pin');
  const current = receiverCheck(context, pin);
  const receiver = await current('download');
  recipient(cert, pin.certificate_sha256);
  checkCheckout(checkout, pin.merge);
  const initial = await origin(api, pin);
  const bytes = await api.artifact(R.clone(initial.meta));
  check(Buffer.isBuffer(bytes) && bytes.length === initial.meta.size_in_bytes && hash(bytes) === pin.zip_sha256,
    'build_zip');
  const sealed = bounded('python3', ['-B',path.join(__dirname,'manager3_build_member.py'),String(R.MAX_ARCHIVE)], bytes);
  check(hash(sealed) === pin.sealed_sha256, 'build_member');
  const packet = bounded('openssl', ['cms','-decrypt','-binary','-inform','DER','-recip',cert,
    '-inkey',key,'-passin','pass:'], sealed);
  check(hash(packet) === pin.transfer_sha256, 'build_packet');
  const {history_receipt} = await withReviewedBuild(packet, checkout, pin, async (repository, output) => {
    check(scope(repository, pin.base, pin.source) === pin.kind, 'build_class');
    check(R.same(initial, await origin(api, pin)), 'build_changed');
    check(R.same(receiver, await current('inspect')), 'build_receiver_changed');
    checkCheckout(checkout, pin.merge);
    await inspect(repository, output);
  });
  return {phase:'transport_only', kind:pin.kind, binding_sha256:R.digest(pin),
    reviewed:pin.reviewed, review_sha256:pin.review_sha256,
    receiver_run_id:pin.receiver_run_id, receiver_job_id:pin.receiver_job_id, receiver_step:receiver.step.number,
    history_receipt, artifact_id:pin.artifact_id, zip_sha256:pin.zip_sha256,
    run_id:pin.run_id, job_id:pin.job_id, step:initial.step.number, manager3_admitted:false, perform_actions:false};
}

// Bind the pre-lock A -> B -> A rehearsal to the exact received B. The publisher
// must independently supply the rehearsal digest and authenticated current APP
// and UI observations. This check grants no admission or filesystem authority.
function matchPairedBuild(pin, fixture, observed) {
  check(R.keys(observed,['fixture_sha256','core_sha256','current_version','current_review_sha256','bundled'])
    && R.keys(fixture,['schema','base','reviews','core_sha256','current_source','next_source','before',
      'switched','restored','fixture_sha256','manager3_admitted','perform_actions']), 'build_pair_fields');
  const {fixture_sha256, manager3_admitted, perform_actions, ...proof} = fixture;
  const {base, reviews, core_sha256, current_source, next_source, before, switched, restored} = proof;
  check(proof.schema==='anytour.manager3-pair-fixture.v2' && manager3_admitted===false
    && perform_actions===false && digest(fixture_sha256) && fixture_sha256===observed.fixture_sha256
    && R.digest(proof)===fixture_sha256, 'build_pair_fixture');
  check(R.sha(base) && base===pin.base && digest(core_sha256) && core_sha256===observed.core_sha256
    && R.sha(current_source) && next_source===pin.source && current_source!==next_source
    && Array.isArray(reviews) && reviews.length===2, 'build_pair_base');
  const assets = ['manager3.css','reader.css','manager3.js','reader.js'];
  const complete = files => R.keys(files,assets) && assets.every(key=>digest(files[key]));
  const reading = record => R.keys(record,['version','assets','retained','retained_assets'])
    && complete(record.assets) && complete(record.retained_assets);
  check(complete(observed.bundled) && reading(before) && reading(switched) && R.same(before,restored)
    && before.version===observed.current_version && switched.version===pin.version
    && before.version!==switched.version && before.version===switched.retained
    && switched.version===before.retained && R.same(before.assets,switched.retained_assets)
    && R.same(switched.assets,before.retained_assets), 'build_pair_rollback');
  for (const [index, visible] of [before,switched].entries()) {
    const review = reviews[index];
    check(R.keys(review,['reviewed','source','version','changed','review_only','review_sha256','transfer_sha256'])
      && R.sha(review.reviewed) && R.sha(review.source) && digest(review.transfer_sha256)
      && review.source===(index ? next_source : current_source) && review.version===visible.version
      && typeof review.version==='string' && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(review.version)
      && review.review_sha256===(index ? pin.review_sha256 : observed.current_review_sha256)
      && (!index || (review.reviewed===pin.reviewed && review.transfer_sha256===pin.transfer_sha256)),
      'build_pair_review');
    // withReviewedBuild recomputes B from the decrypted transfer. Bind A to
    // the same independently observed bundled fallback, including both scripts.
    const {reviewed, source, version, transfer_sha256} = review;
    check(R.digest({schema:'anytour.manager3-reviewed-ui.v1',reviewed,base,source,version,transfer_sha256,
      assets:visible.assets,bundled:observed.bundled})===review.review_sha256, 'build_pair_assets');
  }
  check(assets.every(name => before.assets[name] === observed.bundled[name]
    || switched.assets[name] !== observed.bundled[name]), 'build_pair_implicit_rollback');
  return {fixture_sha256,core_sha256,rollback_version:before.version,
    rollback_review_sha256:reviews[0].review_sha256,next_version:switched.version,
    next_review_sha256:reviews[1].review_sha256};
}

async function inspectPairedBuild(context, fixture, observed, inspect) {
  check(typeof inspect === 'function', 'build_pin');
  const expected = R.clone(context.expected);
  const pair = matchPairedBuild(expected, fixture, observed);
  // The recovered checkout exists only during inspect. Pass a private copy
  // of the verified pins for read-only preparation, never the transport context.
  const {base,source,version,reviewed,review_sha256,transfer_sha256,merge} = expected;
  const pin = {base,source,version,reviewed,review_sha256,transfer_sha256,merge};
  const receipt = await inspectBuildArtifact({...context,expected}, (repo, output) =>
    inspect(repo, output, R.clone({pin,pair,manager3_admitted:false,perform_actions:false})));
  return {...receipt,pair};
}

module.exports = {prepareBuildArtifact, inspectBuildArtifact, matchPairedBuild, inspectPairedBuild, uploadStep, artifactName};
