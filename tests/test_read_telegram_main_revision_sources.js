'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {createHash} = require('node:crypto');
const {API_ROOT} = require('../tools/deployment_release');
const {collectRevisionSources} = require('../tools/read_telegram_main_revision_sources');

function fixture(ids) {
  const bytes = Buffer.from(JSON.stringify({schema: 1, operation: 'telegram_main_hotel_revision_identity_v1',
    native: {run_id: 10}, originals: ids.map(run_id => ({run_id})), rows: ids.map(() => ({}))}));
  return [bytes, createHash('sha256').update(bytes).digest('hex')];
}

test('three GETs per distinct run and independent original failures', async () => {
  const calls = [];
  let active = 0;
  let peak = 0;
  const read = async (method, path) => {
    assert.equal(method, 'GET');
    calls.push(path);
    peak = Math.max(peak, ++active);
    await new Promise(resolve => setImmediate(resolve));
    --active;
    if (path.includes('/22/artifacts')) throw new Error('unavailable');
    return {path};
  };
  const result = await collectRevisionSources(...fixture([21, 22, 21, 23]), read);
  assert.equal(result.write_admission, false);
  assert.deepEqual(result.unavailable_runs, [22]);
  assert.equal(calls.length, 12);
  assert.equal(new Set(calls).size, 12);
  assert.equal(peak, 6);
  assert.equal(Object.keys(result.responses).length, 9);
  assert.ok(!Object.hasOwn(result.responses, 'actions/runs/22'));
  assert.equal(result.responses['actions/runs/23'].path, API_ROOT + '/actions/runs/23');
});

test('unavailable shared native evidence stops before reading other runs', async () => {
  const calls = [];
  await assert.rejects(collectRevisionSources(...fixture([21]), async (_method, path) => {
    calls.push(path);
    throw new Error('missing');
  }), /revision_source_unavailable/);
  assert.equal(calls.length, 3);
  assert.ok(calls.every(path => path.includes('/runs/10')));
});

test('requires the approved descriptor digest, bounded scope and positive numeric IDs before any GET', async () => {
  let calls = 0;
  const read = async () => { ++calls; };
  const [bytes] = fixture([21]);
  await assert.rejects(collectRevisionSources(bytes, '0'.repeat(64), read), /revision_descriptor_changed/);
  await assert.rejects(collectRevisionSources(...fixture(Array(26).fill(21)), read), /invalid_revision_sources/);
  await assert.rejects(collectRevisionSources(...fixture(['21']), read), /invalid_revision_run/);
  assert.equal(calls, 0);
});
