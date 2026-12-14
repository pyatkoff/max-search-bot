'use strict';

// Collect evidence for the existing publisher. This is not a deploy_status
// record, terminal decision or admission. The caller must pin the authenticated
// previous CORE and the operation before switching. Never infer them from SSH.
const {createHash, KeyObject, randomBytes, verify: verifySignature} = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const R = require('./deployment_release');
const {transferMetadata, runningStep} = require('./manager3_transfer');
const {readPublisher} = require('./manager3_slot_observation');
const {checkPublisher, checkSource} = require('./manager3_ui_publisher');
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

function validatePin(pin, action) {
  R.requireValue(R.keys(pin, ['base','merge','source','version','pr','owner_id','comment_id','updated_at',
    'core','operation','run_id']) && [pin.base,pin.merge,pin.source].every(R.sha)
    && [pin.pr,pin.comment_id,pin.owner_id].every(id) && R.stamp(pin.updated_at)
    && typeof pin.run_id === 'string' && R.positive(pin.run_id) && pin.operation === hash(pin.merge + '/' + action)
    && R.keys(pin.core, ['commit','blob','record_digest']) && R.sha(pin.core.commit)
    && R.sha(pin.core.blob) && hex(pin.core.record_digest) && typeof pin.version === 'string'
    && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(pin.version) && pin.version.endsWith('-' + hash(pin.base)),
    'invalid_switch_pin');
}

function receiptPacket(pin, activation, jobId) {
  validatePin(pin, 'activate');
  R.requireValue(id(jobId), 'invalid_switch_pin');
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

function readManifest(output, {base, version}) {
  const wire = fs.readFileSync(path.join(output, version, 'manifest.json'));
  R.requireValue(hash(wire) === version.split('-')[0], 'invalid_switch_manifest');
  const manifest = JSON.parse(wire);
  R.requireValue(manifest.schema === 'anytour.manager3-ui.v3' && manifest.base === base
    && R.keys(manifest.assets, assets), 'invalid_switch_manifest');
  return manifest;
}

// A static switch never advances the installed CORE or its migration record.
function verifyCore({core, base, run_id}, location) {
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
}

async function readBack(readAsset, expected, version) {
  await Promise.all(assets.map(async name => {
    const release = version ?? ('bundled&sha=' + expected[name]);
    const response = await readAsset('/manager3/assets/release.php?asset=' + name + '&release=' + release);
    R.requireValue(response?.status === 200 && response.redirected === false && Buffer.isBuffer(response.bytes)
      && response.contentType?.split(';')[0].trim().toLowerCase() ===
         (name.endsWith('.css') ? 'text/css' : 'application/javascript')
      && hash(response.bytes) === expected[name], 'interface_readback_mismatch');
  }));
}

async function collectInterfaceProof(repo, output, expected, activation, observe, readAsset, transfer) {
  const pin = R.clone(expected);
  const {base, merge, source, version, operation, run_id, core} = pin;
  R.requireValue(R.keys(core, ['commit', 'blob', 'record_digest']) && R.sha(core.commit) && R.sha(core.blob)
    && typeof run_id === 'string' && R.positive(run_id) && /^[a-f0-9]{64}$/.test(operation)
    && operation === hash(merge + '/activate') && typeof version === 'string' && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(version)
    && R.sha(base) && version.split('-')[1] === hash(base), 'invalid_switch_pin');
  const manifest = readManifest(output, pin);
  const result = {schema: 'anytour.manager3-ui-switch.v1', action: 'activate', operation,
    application_sha: base, repository_sha: merge, source, version, assets: manifest.assets};
  R.requireValue(R.same(activation, result), 'unexpected_switch_receipt');

  const publisher = await checkPublisher(repo, output, pin, async () => {
    // Immutable URLs are still valid after restore. A valid asset by itself
    // cannot establish which version the server is currently selecting.
    const observation = await observe();
    verifyCore(pin, observation.location);
    R.requireValue(observation.active && R.same(observation.active, result), 'inactive_switch');
    return observation;
  }, () => readBack(readAsset, manifest.assets, version));
  return proposal({...publisher, core, run_id, operation}, result, transfer);
}

// Both ends reconstruct the original activation, grant and confirmation
// against an independent acquisition and key. Neither is supplied by the ZIP.
function restoreEvidence(output, expected, restoreAuthority, run, confirmation) {
  R.requireValue(R.keys(expected, ['pin', 'writer_sha256']), 'invalid_restore_pin');
  const {pin, writer_sha256} = R.clone(expected);
  // The runner supplies an independent, trusted public key. An observation
  // cannot select a key or turn a challenge echo into evidence of fresh consent.
  // Sign only fixed-size digests, scoped to this repository and operation.
  R.requireValue(restoreAuthority instanceof KeyObject && restoreAuthority.type === 'public'
    && restoreAuthority.asymmetricKeyType === 'ed25519', 'restore_authority_required');
  const {core, operation, run_id, ...publisher} = pin;
  const {base, merge, source, version, pr, owner_id, comment_id, updated_at} = publisher;
  validatePin(pin, 'restore');
  R.requireValue(hex(writer_sha256) && run_id === run, 'invalid_restore_pin');
  const common = {schema:'anytour.manager3-ui-switch.v1', application_sha:base, repository_sha:merge, source, version};
  const activation = {...common, action:'activate', operation:hash(merge + '/activate'),
    assets:readManifest(output, pin).assets};
  const installed = proposal({...pin, operation:activation.operation}, activation);
  const grant = {action:'restore', operation, repository_sha:merge, package:{base, source, version},
    publisher:{pr, owner_id, comment_id, updated_at}, run_id, run_attempt:1, admitted:true, price_clear:true, writer_sha256};
  const result = R.clone(confirmation);
  const digests = {pin_digest:R.digest(pin), origin_digest:R.digest(installed),
    grant_digest:R.digest(grant), switch_digest:R.digest(result)};
  const proof = attestations => ({kind:'manager3_restore', phase:'bundled_verified', baseline_eligible:false,
    application_sha:base, repository_sha:merge, core, publisher, run_id, operation,
    activation_digest:installed.switch_digest, ...digests,
    authority_digest:hash(restoreAuthority.export({type:'spki', format:'der'})), attestations,
    assets:result.assets, perform_actions:false, ready:false});
  function authenticate(stage, previous_digest, challenge, signature) {
    const statement = {schema:'anytour.manager3-restore-admission.v1', repository:R.REPOSITORY,
      stage, previous_digest, challenge, ...digests};
    R.requireValue(hex(challenge) && typeof signature === 'string' && /^[a-f0-9]{128}$/.test(signature)
      && verifySignature(null, Buffer.from(R.wire(statement)), restoreAuthority, Buffer.from(signature, 'hex')),
      'restore_signature_invalid');
    return {stage, challenge, signature};
  }
  async function fresh(observe, stage, previous_digest) {
    const challenge = randomBytes(32).toString('hex');
    const started = performance.now();
    const current = R.clone(await observe(challenge, stage, previous_digest));
    R.requireValue(performance.now() - started < 10000, 'restore_admission_expired');
    R.requireValue(current?.challenge === challenge && current.pin_digest === digests.pin_digest
      && R.same(current.admission, grant), 'restore_admission_changed');
    R.requireValue(R.same(current.confirmation, result), 'restore_confirmation_changed');
    R.requireValue(R.keys(current, ['challenge','pin_digest','confirmation','admission','signature']),
      'restore_signature_invalid');
    return authenticate(stage, previous_digest, challenge, current.signature);
  }
  async function read(repository, readAsset) {
    const verify = () => checkSource(repository, output, pin, {bundled:true});
    const bundled = verify();
    R.requireValue(R.keys(bundled, assets) && assets.every(name => hex(bundled[name]))
      && R.same(result, {...common, action:'restore', operation, assets:bundled}), 'unexpected_restore_receipt');
    await readBack(readAsset, bundled);
    R.requireValue(R.same(verify(), bundled), 'restore_source_changed');
  }
  return {pin, publisher, installed, proof, authenticate, fresh, read};
}

// Offline evidence for an immediate return under the installing publisher.
// The independent caller retains the activation proof and pins the restore
// grant before switching. Neither the server nor a bundled URL can supply it.
async function collectRestoreProof(context, output, expected, previous, confirmation, observe, readAsset) {
  const evidence = restoreEvidence(output, expected, context.restoreAuthority, context.env.GITHUB_RUN_ID, confirmation);
  const {pin, publisher} = evidence;
  R.requireValue(R.same(previous, evidence.installed), 'unexpected_restore_origin');
  const checkLive = async (stage, previous_digest) => {
    const live = await readPublisher(context, publisher);
    R.requireValue(context.env.GITHUB_RUN_ID === pin.run_id && R.same(live, publisher), 'changed_restore_publisher');
    verifyCore(pin, await R.readRecord(context.api));
    return evidence.fresh(observe, stage, previous_digest);
  };
  const first = await checkLive('before_readback', null);
  await evidence.read(process.cwd(), readAsset);
  const last = await checkLive('after_readback', R.digest(first));
  return evidence.proof([first, last]);
}

// The same installing publisher may return to bundled assets within its
// switch step. Only one of the two packets may occupy the artifact slot.
async function prepareRestoreTransfer(context, output, expected, previous, confirmation, observe, readAsset) {
  const original = R.clone({expected, previous, confirmation});
  const {pin} = original.expected;
  const before = await activeDeploy(context, pin, activationStep);
  const proof = await collectRestoreProof(context, output, original.expected, original.previous,
    original.confirmation, observe, readAsset);
  const {job} = await activeDeploy(context, pin, activationStep);
  R.requireValue(R.same(before.job, job), 'interface_jobs_changed');
  verifyCore(pin, await R.readRecord(context.api));
  return {schema:'anytour.manager3-restore-transfer.v1', run_attempt:1, job_id:job.id, proof};
}

async function confirmRestoreTransfer(context, output, expected, packet, outputs) {
  const original = R.clone({expected, packet});
  const artifactId = outputs['artifact-id'], digest = outputs['artifact-digest'];
  const {parent, job} = await activeDeploy(context, original.expected.pin, confirm);
  const archived = await readRestorePacket(context.api, parent, output, original.expected, context.restoreAuthority);
  const {proof} = archived;
  R.requireValue(artifactId === String(proof.transfer.artifact_id) && digest === proof.transfer.zip_sha256
    && archived.packet.job_id === job.id && R.same(original.packet, archived.packet), 'interface_upload_mismatch');
  return receiptBinding(proof, job);
}

async function readRestorePacket(api, parent, output, expected, authority) {
  const name = artifactName(parent.id);
  const meta = await transferMetadata(api, parent, name);
  const packet = await R.artifactJson(api, meta, member, parent, name);
  const {job_id, proof:archived} = packet;
  R.requireValue(R.keys(packet, ['schema','run_attempt','job_id','proof']) && id(job_id)
    && packet.schema === 'anytour.manager3-restore-transfer.v1' && packet.run_attempt === 1
    && Array.isArray(archived?.attestations) && archived.attestations.length === 2
    && R.keys(archived.assets, assets) && assets.every(k => hex(archived.assets[k])), 'restore_transfer_invalid');
  const {pin} = expected;
  R.requireValue(pin.merge === parent.head_sha, 'restore_transfer_origin');
  const receipt = {schema:'anytour.manager3-ui-switch.v1', action:'restore', operation:pin.operation,
    application_sha:pin.base, repository_sha:pin.merge, source:pin.source, version:pin.version, assets:archived.assets};
  const evidence = restoreEvidence(output, expected, authority, String(parent.id), receipt);
  const [first,last] = archived.attestations;
  R.requireValue(first?.challenge !== last?.challenge, 'restore_challenge_repeated');
  const rebuilt = evidence.proof([
    evidence.authenticate('before_readback', null, first?.challenge, first?.signature),
    evidence.authenticate('after_readback', R.digest(first), last?.challenge, last?.signature)]);
  R.requireValue(R.same(archived, rebuilt), 'restore_proof_changed');
  const transfer = {job_id, artifact_id:meta.id, zip_sha256:meta.digest.slice(7), created_at:meta.created_at};
  const proof = {...rebuilt, transfer};
  return {packet, proof, evidence};
}

// verify and the closer reconstruct the signed receipt independently. Neither
// reader may rely on an earlier runner's answer to its own live challenge.
async function receiveRestoreReceipt(api, parent, inputs, closer) {
  R.requireValue(R.keys(inputs, ['repository','output','observe','readAsset','restore'])
    && typeof inputs.observe === 'function' && typeof inputs.readAsset === 'function'
    && R.keys(inputs.restore, ['pin','writer_sha256','authority']), 'restore_transfer_inputs');
  const {repository, output, observe, readAsset, restore} = inputs;
  const {authority, ...original} = restore;
  const expected = R.clone(original);
  const {pin} = expected;
  const {proof, evidence} = await readRestorePacket(api, parent, output, expected, authority);
  // Two ordered verify steps carry all 128 bytes, including the digest
  // of the complete tuple. Re-encode both fields to reject noncanonical
  // base64url, including alternate encodings of the unused low bits.
  let verified;
  function binding(verify_job_id, verify_attestation) {
    const proof_digest = R.digest({proof, verify_job_id, verify_attestation});
    const {challenge, signature} = verify_attestation;
    const encode = hex => Buffer.from(hex, 'hex').toString('base64url');
    const proof_binding = {request:encode(proof_digest + challenge), signature:encode(signature)};
    return {verify_job_id, verify_attestation, proof_digest, proof_binding};
  }
  function readVerification(jobId, request, signature) {
    R.requireValue(id(jobId) && [request, signature].every(value =>
      typeof value === 'string' && /^[a-zA-Z0-9_-]{86}$/.test(value)), 'interface_publication_mismatch');
    const challenge = Buffer.from(request, 'base64url').subarray(32).toString('hex');
    const previous = R.digest({proof, verify_job_id:jobId});
    const attestation = evidence.authenticate('verify_readback', previous, challenge,
      Buffer.from(signature, 'base64url').toString('hex'));
    const current = binding(jobId, attestation);
    R.requireValue(R.same({request, signature}, current.proof_binding) && (!verified || R.same(verified, current)),
      'interface_publication_mismatch');
    verified = current;
    return current.proof_binding;
  }
  async function inspect(c, location) {
    R.requireValue(closer === undefined || verified, 'interface_publication_mismatch');
    await R.requireManager3Core(api, c, location, pin);
    await evidence.read(repository, readAsset);
    return {kind:'manager3_restore', phase:'restore_evidence_only', application_sha:pin.base,
      repository_sha:pin.merge, restore:proof, ...verified, ready:false, perform_actions:false, baseline_eligible:false};
  }
  async function confirmVerify(verify_job_id) {
    R.requireValue(closer === undefined && id(verify_job_id), 'restore_transfer_origin');
    const previous = R.digest({proof, verify_job_id});
    const attestation = await evidence.fresh(observe, 'verify_readback', previous);
    await R.requireOps(api, pin.base);
    return binding(verify_job_id, attestation);
  }
  async function confirmLive() {
    R.requireValue(verified && id(Number(closer)), 'restore_transfer_origin');
    const {verify_job_id, verify_attestation} = verified;
    const previous = R.digest({proof, verify_job_id, verify_attestation, closer_run_id:String(closer)});
    const terminal = await evidence.fresh(observe, 'terminal_readback', previous);
    await R.requireOps(api, pin.base);
    return terminal;
  }
  return closer === undefined ? {pin, proof, inspect, confirmVerify}
    : {pin, proof, inspect, readVerification, confirmLive};
}

module.exports = {collectInterfaceProof, collectRestoreProof, transferMetadata, runningStep, prepareTransfer,
  confirmTransfer, prepareRestoreTransfer, confirmRestoreTransfer, receiveReceipt, receiveRestoreReceipt, receiptBinding, artifactName, member, activationStep, upload, confirm};
