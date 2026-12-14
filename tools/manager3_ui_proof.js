'use strict';

// Collect evidence for the existing publisher. This is not a deploy_status
// record, terminal decision or admission. The caller must pin the authenticated
// previous CORE and the operation before switching. Never infer them from SSH.
const {createHash} = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const R = require('./deployment_release');
const {checkPublisher} = require('./manager3_ui_publisher');
const hash = bytes => createHash('sha256').update(bytes).digest('hex');
const assets = ['manager3.css', 'reader.css', 'manager3.js', 'reader.js'];

// One immutable receipt from deploy. Neither authority nor a proof of active
// state travels with the ZIP. verify and its direct children reconstruct the
// same candidate independently, then check Jobs, the previous APP and assets.
const member = 'manager3-receipt.json';
const activationStep = 'Activate the exact Manager3 interface';
const upload = 'Upload the Manager3 switch receipt';
const confirm = 'Confirm the uploaded Manager3 switch receipt';
const artifactName = run => 'manager3-receipt-' + run + '-1';
const id = n => Number.isSafeInteger(n) && n > 0;
const hex = v => typeof v === 'string' && /^[a-f0-9]{64}$/.test(v);

function receiptPacket(pin, activation, jobId) {
  R.requireValue(R.keys(pin, ['base','merge','source','version','pr','owner_id','comment_id','updated_at',
    'core','operation','run_id']) && [pin.base,pin.merge,pin.source].every(R.sha)
    && [pin.pr,pin.comment_id,pin.owner_id,jobId].every(id) && R.stamp(pin.updated_at)
    && typeof pin.run_id === 'string' && R.positive(pin.run_id) && pin.operation === hash(pin.merge + '/activate')
    && R.keys(pin.core, ['commit','blob','record_digest']) && R.sha(pin.core.commit)
    && R.sha(pin.core.blob) && hex(pin.core.record_digest) && typeof pin.version === 'string'
    && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(pin.version) && pin.version.endsWith('-' + hash(pin.base)),
    'invalid_switch_pin');
  R.requireValue(R.keys(activation?.assets, assets) && assets.every(k => hex(activation.assets[k]))
    && R.same(activation, {schema:'anytour.manager3-ui-switch.v1', action:'activate', operation:pin.operation,
      application_sha:pin.base, repository_sha:pin.merge, source:pin.source, version:pin.version, assets:activation.assets}),
    'unexpected_switch_receipt');
  return R.clone({schema:'anytour.manager3-transfer.v1', run_attempt:1, job_id:jobId, pin, activation});
}

function proposal(pin, activation, transfer) {
  const {core, operation, run_id, ...publisher} = pin;
  return {kind:'manager3_interface', phase:'pending_closure', baseline_eligible:false,
    repository_sha:pin.merge, application_sha:pin.base, core, publisher, run_id, operation,
    switch_digest:R.digest(activation), assets:activation.assets, ...(transfer ? {transfer} : {})};
}

async function receiveReceipt(api, parent, inputs) {
  R.requireValue(R.keys(inputs, ['repository','output','observe','readAsset']) &&
    typeof inputs.observe === 'function' && typeof inputs.readAsset === 'function', 'interface_transfer_inputs');
  return {...inputs, ...await readPacket(api, parent)};
}

async function transferMetadata(api, parent, name) {
  R.requireValue(parent.event === 'push' && parent.run_attempt === 1 && id(parent.id)
    && id(parent.repository?.id) && parent.repository.full_name === R.REPOSITORY
    && parent.head_repository?.id === parent.repository.id, 'interface_origin');
  const meta = await R.findArtifact(api, parent, name);
  R.requireValue(id(meta.id) && meta.workflow_run?.repository_id === parent.repository.id
    && meta.workflow_run.head_repository_id === parent.repository.id, 'interface_artifact_origin');
  R.requireArtifactMeta(meta, parent, name);
  return meta;
}

async function readPacket(api, parent) {
  const name = artifactName(parent.id);
  const meta = await transferMetadata(api, parent, name);
  const packet = await R.artifactJson(api, meta, member, parent, name);
  const {pin, activation, job_id} = packet;
  R.requireValue(R.same(packet, receiptPacket(pin, activation, job_id))
    && pin.merge === parent.head_sha && pin.run_id === String(parent.id), 'interface_transfer_mismatch');
  const transfer = {job_id, artifact_id:meta.id, zip_sha256:meta.digest.slice(7), created_at:meta.created_at};
  return {pin, activation, proof:proposal(pin, activation, transfer)};
}

function runningStep(job, step) {
  const running = job.steps.filter(s => s.status === 'in_progress');
  const [current] = running;
  R.requireValue(running.length === 1 && current.name === step && current.conclusion === null
    && current.completed_at === null && R.stamp(current.started_at) && current.started_at >= job.started_at
    && id(current.number), 'interface_transfer_step');
  return current;
}

// Offline rehearsal of the existing deploy job. GITHUB_JOB identifies a
// logical job, so resolve its numeric ID from attempt 1 before packaging.
async function activeDeploy({api, env, event}, pin, step) {
  const c = await R.sourceContext(env, event, api, R.DEPLOY);
  R.requireValue(c.job === 'deploy' && c.attempt === 1 && c.event === 'push'
    && c.sha === pin.merge && c.id === pin.run_id && event.ref === 'refs/heads/main'
    && event.forced === false && event.before === pin.base && event.after === pin.merge,
    'interface_transfer_context');
  const rows = R.boundedList(await api('GET', R.API_ROOT + '/actions/runs?head_sha=' + c.sha + '&per_page=100'),
    'workflow_runs', 'incomplete_runs').filter(r => r.path === R.DEPLOY);
  R.requireValue(rows.length === 1 && rows[0].id === c.run.id && rows[0].run_attempt === 1
    && rows[0].status === 'in_progress' && rows[0].head_sha === c.sha, 'interface_origin');
  const jobs = R.boundedList(await api('GET', R.API_ROOT + '/actions/runs/' + c.id + '/attempts/1/jobs?per_page=100'),
    'jobs', 'incomplete_interface_jobs').filter(j => j.name === 'deploy');
  const [job] = jobs;
  R.requireValue(jobs.length === 1 && id(job.id) && job.run_id === c.run.id && job.run_attempt === 1
    && job.head_sha === c.sha && job.status === 'in_progress' && job.conclusion === null
    && job.completed_at === null && R.stamp(job.started_at) && Array.isArray(job.steps),
    'interface_transfer_job');
  const current = runningStep(job, step);
  if (step === confirm) {
    const prior = job.steps.filter(s => s.name === upload);
    R.requireValue(prior.length === 1 && prior[0].status === 'completed' && prior[0].conclusion === 'success'
      && id(prior[0].number) && prior[0].number < current.number && R.stamp(prior[0].started_at)
      && R.stamp(prior[0].completed_at) && prior[0].completed_at <= current.started_at,
      'interface_upload_unconfirmed');
  }
  await require('./release_slot_close').requireInterfaceBinding(api, pin, c.run.created_at);
  return {parent:c.run, job};
}

async function prepareTransfer(context, pin, activation) {
  const original = R.clone({pin, activation});
  const {job} = await activeDeploy(context, original.pin, activationStep);
  return receiptPacket(original.pin, original.activation, job.id);
}

// The two upload-artifact outputs are strings. Read the creation time from
// Actions, verify the downloaded ZIP, then supply the next step's digest.
// No upload, CLI, workflow or permission change is implemented here.
async function confirmTransfer(context, packet, outputs) {
  const original = R.clone(packet);
  const artifactId = outputs['artifact-id'], digest = outputs['artifact-digest'];
  const {parent, job} = await activeDeploy(context, original.pin, confirm);
  const {pin, activation, proof} = await readPacket(context.api, parent);
  R.requireValue(artifactId === String(proof.transfer.artifact_id) && digest === proof.transfer.zip_sha256
    && R.same(original, receiptPacket(pin, activation, job.id)), 'interface_upload_mismatch');
  return receiptBinding(proof, job);
}

// Retain enough information in the final proof to check the original binding
// even after Actions expires its archive. Never read an expired ZIP as input.
function receiptBinding(proof, deploy) {
  const {transfer} = proof;
  const uploads = deploy.steps?.filter(s => s.name === upload);
  R.requireValue(R.keys(transfer, ['job_id','artifact_id','zip_sha256','created_at'])
    && id(transfer.artifact_id) && hex(transfer.zip_sha256) && R.stamp(transfer.created_at)
    && transfer.job_id === deploy.id && uploads?.length === 1
    && uploads[0].started_at <= transfer.created_at && transfer.created_at <= uploads[0].completed_at,
    'interface_transfer_job');
  return R.digest({transfer, switch_digest:proof.switch_digest});
}

async function collectInterfaceProof(repo, output, expected, activation, observe, readAsset, transfer) {
  const pin = R.clone(expected);
  const {base, merge, source, version, operation, run_id, core} = pin;
  R.requireValue(R.keys(core, ['commit', 'blob', 'record_digest']) && R.sha(core.commit) && R.sha(core.blob)
    && typeof run_id === 'string' && R.positive(run_id) && /^[a-f0-9]{64}$/.test(operation)
    && operation === hash(merge + '/activate') && typeof version === 'string' && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(version)
    && R.sha(base) && version.split('-')[1] === hash(base), 'invalid_switch_pin');
  const wire = fs.readFileSync(path.join(output, version, 'manifest.json'));
  R.requireValue(hash(wire) === version.split('-')[0], 'invalid_switch_manifest');
  const manifest = JSON.parse(wire);
  R.requireValue(manifest.schema === 'anytour.manager3-ui.v3' && manifest.base === base
    && R.keys(manifest.assets, assets), 'invalid_switch_manifest');
  const result = {schema: 'anytour.manager3-ui-switch.v1', action: 'activate', operation,
    application_sha: base, repository_sha: merge, source, version, assets: manifest.assets};
  R.requireValue(R.same(activation, result), 'unexpected_switch_receipt');

  // Retain the original install receipt. A static switch performs no CORE
  // synchronization or migrations and cannot advance their recorded run.
  async function readBack() {
    // The package and merge tree have now been independently verified.
    await Promise.all(assets.map(async name => {
      const response = await readAsset('/manager3/assets/release.php?asset=' + name + '&release=' + version);
      R.requireValue(response?.status === 200 && response.redirected === false && Buffer.isBuffer(response.bytes)
        && response.contentType?.split(';')[0].trim().toLowerCase() ===
           (name.endsWith('.css') ? 'text/css' : 'application/javascript')
        && hash(response.bytes) === manifest.assets[name], 'interface_readback_mismatch');
    }));
  }
  const publisher = await checkPublisher(repo, output, pin, async () => {
    // Immutable URLs are still valid after restore. A valid asset by itself
    // cannot establish which version the server is currently selecting.
    const observation = await observe();
    const location = observation.location;
    R.requireValue(location?.commit === core.commit && location.blob === core.blob
      && location.record_digest === core.record_digest && R.digest(location.record) === core.record_digest,
      'changed_CORE_record');
    const installation = R.installationReceipt(location.record);
    R.requireValue(installation.sha === base && installation.run_id !== run_id, 'wrong_CORE_installation');
    if (location.record.repository_release) {
      const {release} = R.validateRelease(location.record);
      R.requireValue(release.kind === 'installed' && release.phase === 'pending_terminal'
        && release.repository_sha === base, 'wrong_CORE_release');
    }
    R.requireValue(observation.active && R.same(observation.active, result), 'inactive_switch');
    return observation;
  }, readBack);
  return proposal({...publisher, core, run_id, operation}, result, transfer);
}
module.exports = {collectInterfaceProof, transferMetadata, runningStep, prepareTransfer, confirmTransfer, receiveReceipt, receiptBinding,
  artifactName, member, activationStep, upload, confirm};
