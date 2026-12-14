'use strict';
// Replay the disposable SSH rehearsal through the runner's evidence collector.
// All API responses come from the same synthetic publisher as the lock test.
const fs = require('node:fs');
const R = require('../tools/deployment_release');
const {collectInterfaceProof} = require('../tools/manager3_ui_proof');
const [app, output] = process.argv.slice(2);
process.chdir(app);
require('./manager3_slot_fixture.cjs');
const api = R.makeReadApi('fixture-only');
const {package: pkg, merge, operation, activation, bodies} = JSON.parse(fs.readFileSync(0));
const updated_at = '2026-01-01T00:00:00Z';
const record = {schema: 2, sha: pkg.base, run_id: '13', install_attempt: 1, smoke_attempt: 1,
  diagnostics_attempt: 1, reported_at: updated_at, ...Object.fromEntries(R.INSTALL_STAGES.map(k => [k, 'success']))};
const core = {commit: '1'.repeat(40), blob: R.gitBlob(Buffer.from(R.wire(record))), record_digest: R.digest(record)};
const pin = {...pkg, operation, merge, core, pr: 7, run_id: '14', owner_id: 9, comment_id: 14, updated_at};
async function observe() {
  const main = await api('GET', R.API_ROOT + '/git/ref/heads/main');
  return {admitted: true, main: main.object.sha, installed: pkg.base, location: {...core, record},
    active: activation, pr: await api('GET', R.API_ROOT + '/pulls/7'),
    record: await api('GET', R.API_ROOT + '/issues/comments/14')};
}
async function replay(url) {
  const name = new URL(url, 'https://test.invalid').searchParams.get('asset');
  if (url !== '/manager3/assets/release.php?asset=' + name + '&release=' + pkg.version) throw Error();
  return {status: 200, redirected: false, bytes: Buffer.from(bodies[name]),
    contentType: name.endsWith('.css') ? 'text/css' : 'application/javascript'};
}
collectInterfaceProof(app, output, pin, activation, observe, replay)
  .then(proof => process.stdout.write(JSON.stringify(proof)));
