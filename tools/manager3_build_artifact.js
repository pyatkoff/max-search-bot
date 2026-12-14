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
const {prepareRestoreBuild, withRestoreBuild} = require('./manager3_restore_history');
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

function recipient(cert, fingerprint) {
  // Pin exact certificate bytes before using the public key. Do not select
  // a recipient certificate or private key from any transferred material.
  check(digest(fingerprint) && hash(fs.readFileSync(cert)) === fingerprint, 'build_recipient');
}

// Before the merge. Only the sealed member goes in the upload directory.
// The build receipt returned here travels independently of the ZIP.
function prepareBuildArtifact(repository, {base, source, certificate_sha256}, cert, directory) {
  recipient(cert, certificate_sha256);
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-build-'));
  try {
    const output = path.join(temp, 'package');
    const packet = prepareRestoreBuild(repository, {base, source}, output);
    const {version} = R.readJson(path.join(output, 'receipt.json'));
    const sealed = bounded('openssl', ['cms','-encrypt','-binary','-outform','DER','-aes-256-gcm',
      '-recip',cert,'-keyopt','rsa_padding_mode:oaep','-keyopt','rsa_oaep_md:sha256'], packet);
    check(sealed.length > 0 && sealed.length <= R.MAX_ARCHIVE - 4096, 'build_size');
    fs.mkdirSync(directory, {mode:0o700});
    fs.writeFileSync(path.join(directory, 'manager3-ui.p7m'), sealed, {flag:'wx', mode:0o600});
    return {base, source, version, certificate_sha256, sealed_sha256:hash(sealed), transfer_sha256:hash(packet)};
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
  check(uploads.length === 1 && id(step.number) && step.status === 'completed' && step.conclusion === 'success'
    && R.stamp(step.started_at) && R.stamp(step.completed_at) && job.started_at <= step.started_at
    && step.completed_at <= job.completed_at, 'build_step');
  const meta = await transferMetadata(api, run, artifactName(run_id));
  check(meta.id === artifact_id && meta.digest === 'sha256:' + zip_sha256
    && step.started_at <= meta.created_at && meta.created_at <= step.completed_at, 'build_artifact');
  return R.clone({meta, started_at:run.run_started_at, completed_at:job.completed_at, step});
}

// A separate consumer gets its own checkout of the exact merge. The producer
// directory and plaintext are not inputs. No archive or keys in the result.
async function inspectBuildArtifact({api, checkout, expected, cert, key}, inspect) {
  const pin = R.clone(expected);
  check([pin.run_id,pin.repository_id,pin.job_id,pin.artifact_id].every(id)
    && [pin.base,pin.source,pin.merge].every(R.sha)
    && [pin.zip_sha256,pin.sealed_sha256,pin.transfer_sha256].every(digest)
    && typeof pin.version === 'string' && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(pin.version)
    && typeof inspect === 'function', 'build_pin');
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
  const {history_receipt} = await withRestoreBuild(packet, checkout, pin, async (repository, output) => {
    check(R.same(initial, await origin(api, pin)), 'build_changed');
    checkCheckout(checkout, pin.merge);
    await inspect(repository, output);
  });
  return {phase:'transport_only', history_receipt, artifact_id:pin.artifact_id, zip_sha256:pin.zip_sha256,
    run_id:pin.run_id, job_id:pin.job_id, step:initial.step.number, manager3_admitted:false, perform_actions:false};
}

module.exports = {prepareBuildArtifact, inspectBuildArtifact, uploadStep, artifactName};
