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
const upload = 'Upload the Manager3 switch receipt';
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
  R.requireValue(parent.event === 'push' && parent.run_attempt === 1 && id(parent.id)
    && id(parent.repository?.id) && parent.repository.full_name === R.REPOSITORY
    && parent.head_repository?.id === parent.repository.id, 'interface_origin');
  const name = artifactName(parent.id);
  const meta = await R.findArtifact(api, parent, name);
  R.requireValue(id(meta.id) && meta.workflow_run?.repository_id === parent.repository.id
    && meta.workflow_run.head_repository_id === parent.repository.id, 'interface_artifact_origin');
  const packet = await R.artifactJson(api, meta, member, parent, name);
  const {pin, activation, job_id} = packet;
  R.requireValue(R.same(packet, receiptPacket(pin, activation, job_id))
    && pin.merge === parent.head_sha && pin.run_id === String(parent.id), 'interface_transfer_mismatch');
  const transfer = {job_id, artifact_id:meta.id, zip_sha256:meta.digest.slice(7), created_at:meta.created_at};
  return {...inputs, pin, activation, proof:proposal(pin, activation, transfer)};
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
module.exports = {collectInterfaceProof, receiptPacket, receiveReceipt, receiptBinding, artifactName, member, upload};
