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

async function collectInterfaceProof(repo, output, expected, activation, observe, readAsset) {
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
  return {kind: 'manager3_interface', phase: 'pending_closure', baseline_eligible: false,
    repository_sha: merge, application_sha: base, core, publisher, run_id, operation,
    switch_digest: R.digest(result), assets: manifest.assets};
}
module.exports = {collectInterfaceProof};
