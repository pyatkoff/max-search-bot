'use strict';
// Replay the disposable SSH rehearsal through the runner's evidence collector.
// All API responses come from the same synthetic publisher as the lock test.
const fs = require('node:fs');
const {generateKeyPairSync, sign} = require('node:crypto');
const R = require('../tools/deployment_release');
const {collectInterfaceProof, collectRestoreProof} = require('../tools/manager3_ui_proof');
const [app, output] = process.argv.slice(2);
process.chdir(app);
require('./manager3_slot_fixture.cjs');
const slotApi = R.makeReadApi('fixture-only');
const {package: pkg, merge, operation, confirmation, final, prior, bodies, negative} = JSON.parse(fs.readFileSync(0));
const updated_at = '2026-01-01T00:00:00Z';
const record = {schema: 2, sha: pkg.base, run_id: '13', install_attempt: 1, smoke_attempt: 1,
  diagnostics_attempt: 1, reported_at: updated_at, ...Object.fromEntries(R.INSTALL_STAGES.map(k => [k, 'success']))};
const core = {commit: '1'.repeat(40), blob: R.gitBlob(Buffer.from(R.wire(record))), record_digest: R.digest(record)};
const pin = {...pkg, operation, merge, core, pr: 7, run_id: '14', owner_id: 9, comment_id: 14, updated_at};
async function api(method, path) {
  if (method !== 'GET') throw Error('unexpected write');
  if (path === R.API_ROOT + '/git/ref/heads/diagnostics') return {object: {sha: core.commit}};
  if ([core.commit, '2'.repeat(40)].some(ref => path === R.API_ROOT + '/contents/' + R.RECORD_PATH + '?ref=' + ref)) {
    const bytes = Buffer.from(R.wire(record));
    return {type: 'file', encoding: 'base64', path: R.RECORD_PATH, sha: core.blob,
      size: bytes.length, content: bytes.toString('base64')};
  }
  return slotApi(method, path);
}

async function observe() {
  const main = await api('GET', R.API_ROOT + '/git/ref/heads/main');
  return {admitted: true, main: main.object.sha, installed: pkg.base, location: {...core, record},
    active: confirmation, pr: await api('GET', R.API_ROOT + '/pulls/7'),
    record: await api('GET', R.API_ROOT + '/issues/comments/14')};
}
async function replay(url) {
  const name = new URL(url, 'https://test.invalid').searchParams.get('asset');
  const version = prior ? 'bundled&sha=' + confirmation.assets[name] : pkg.version;
  if (url !== '/manager3/assets/release.php?asset=' + name + '&release=' + version) throw Error();
  return {status: 200, redirected: false, bytes: Buffer.from(bodies[name], 'base64'),
    contentType: name.endsWith('.css') ? 'text/css' : 'application/javascript'};
}
// In-memory rehearsal only. The signing side reads the original activation
// independently of any claim submitted to the collector.
const issuer = generateKeyPairSync('ed25519');
const context = {api, env: process.env, event: R.readJson('../event.json')};
if (prior && !negative) {
  fs.writeFileSync('../synthetic-authority.der', issuer.publicKey.export({type:'spki', format:'der'}));
}
const writer_sha256 = require('node:crypto').createHash('sha256').update('original').digest('hex');

function restore({original = prior, result = confirmation, last = final, readAsset = replay,
                  change = () => {}, transport = api, cached = false, relabel = false,
                  authority = issuer.publicKey, alterStatement = () => {}, afterSigning = () => {}} = {}) {
  let reads = 0;
  let saved;
  const read = async (challenge, stage, previous_digest) => {
    if (cached && saved) return saved;
    if (relabel && saved) return {...saved, challenge};
    const current = {challenge, pin_digest: R.digest(pin), confirmation: ++reads === 1 ? result : last,
      admission: R.readJson('../admission')};
    if (reads === 2) change(current);
    const statement = {schema:'anytour.manager3-restore-admission.v1', repository:R.REPOSITORY,
      stage, previous_digest, challenge, pin_digest:current.pin_digest, origin_digest:R.digest(prior),
      grant_digest:R.digest(current.admission), switch_digest:R.digest(current.confirmation)};
    if (reads === 2) alterStatement(statement);
    current.signature = sign(null, Buffer.from(R.wire(statement)), issuer.privateKey).toString('hex');
    if (reads === 2) afterSigning(current);
    saved = current;
    return current;
  };
  return collectRestoreProof({...context, restoreAuthority:authority, api: transport}, output, {pin, writer_sha256},
    original, result, read, readAsset);
}

function mockClock() {
  const actual = performance.now.bind(performance);
  const clock = {elapsed:0, restore: () => { delete performance.now; }};
  Object.defineProperty(performance, 'now', {configurable:true, value:() => actual() + clock.elapsed});
  return clock;
}

async function refusals() {
  const assert = require('node:assert/strict');
  const refuse = (options, reason) => assert.rejects(restore(options), reason);
  for (const delta of [{run_id: '15'}, {publisher: {...prior.publisher, owner_id: 8}},
                       {switch_digest: 'a'.repeat(64)}, {operation}]) {
    await refuse({original: {...prior, ...delta}}, /unexpected_restore_origin/);
  }
  for (const delta of [{action: 'activate'}, {assets: prior.assets}, {version: 'bundled'},
                       {operation: prior.operation}, {source: pkg.base}, {migration: 'success'}]) {
    await refuse({result: {...confirmation, ...delta}}, /unexpected_restore_receipt/);
  }
  for (const name of Object.keys(bodies)) {
    // The old v3 assets remain readable by version after restore.
    const old = fs.readFileSync(output + '/' + pkg.version + '/' + name);
    // A partial release may leave this asset identical to bundled. In that
    // case change one byte so the negative read still tests integrity.
    if (old.equals(Buffer.from(bodies[name], 'base64'))) old[0] ^= 1;
    await refuse({readAsset: async url => url.includes('asset=' + name + '&')
      ? {...await replay(url), bytes: old} : replay(url)}, /interface_readback_mismatch/);
  }
  for (const authority of [null, issuer.privateKey]) {
    await refuse({authority}, /restore_authority_required/);
  }
  await refuse({authority:generateKeyPairSync('ed25519').publicKey}, /restore_signature_invalid/);
  for (const field of ['repository', 'schema', 'stage', 'previous_digest', 'origin_digest', 'switch_digest',
                       'grant_digest', 'pin_digest']) {
    await refuse({alterStatement: row => { row[field] = 'a'.repeat(64); }}, /restore_signature_invalid/);
  }
  await refuse({afterSigning: row => { delete row.signature; }}, /restore_signature_invalid/);
  await refuse({afterSigning: row => { row.signature += 'ff'; }}, /restore_signature_invalid/);
  await refuse({afterSigning: row => { row.authority = 'replacement'; }}, /restore_signature_invalid/);
  const clock = mockClock();
  try {
    await refuse({afterSigning: () => { clock.elapsed = 10001; }}, /restore_admission_expired/);
  } finally {
    clock.restore();
  }
  await refuse({relabel: true}, /restore_signature_invalid/);
  await refuse({cached: true}, /restore_admission_changed/);
  await refuse({change: row => { row.pin_digest = R.digest({...pin, pr: 8}); }}, /restore_admission_changed/);
  await refuse({last: {...final, assets: prior.assets}}, /restore_confirmation_changed/);
  for (const delta of [{price_clear: false}, {admitted: false}, {action: 'activate'},
                       {writer_sha256: '0'.repeat(64)}, {package: {...pkg, version: 'bundled'}}]) {
    await refuse({change: current => Object.assign(current.admission, delta)}, /restore_admission_changed/);
  }
  for (const [path, mutate, reason] of [
    ['/git/ref/heads/diagnostics', row => { row.object.sha = '2'.repeat(40); }, /changed_CORE_record/],
    ['/git/ref/heads/main', row => { row.object.sha = pkg.base; }, /main_changed/],
    ['/issues/comments/14', row => { row.user.id = 8; }, /foreign_record/],
    ['/actions/workflows/deploy.yml/runs?', row => {
      row.total_count++;
      row.workflow_runs.push({...row.workflow_runs[0], id: 15});
    }, /ambiguous Manager3 deployment/],
  ]) {
    let calls = 0;
    await refuse({transport: async (method, url) => {
      const row = await api(method, url);
      if (url.includes(path) && ++calls === 2) mutate(row);
      return row;
    }}, reason);
    assert.equal(calls, 2);
  }
  // Last, invalidate this disposable runner's staged package during readback.
  await refuse({readAsset: async url => {
    if (url.includes('asset=reader.js&')) fs.appendFileSync(output + '/' + pkg.version + '/reader.js', 'changed');
    return replay(url);
  }}, /unverified Manager3 package/);
  return {refused: true};
}

(negative ? refusals() : prior ? restore() : collectInterfaceProof(app, output, pin, confirmation, observe, replay))
  .then(proof => process.stdout.write(JSON.stringify(proof)));
