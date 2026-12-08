'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const {requireCheckoutFailure, originalChildren} = require('../tools/partial_install_1818_forward');

const original = [
  '{"ok":true,"check_only":false,"containment_ok":true,"write_checked":true,"write_ok":true,"outside_document_root":true,"legacy_fenced":true,"directory_private":true,"file_private":true}',
  'production_sha=33ea8a0e2cb5df0313c5580753106250df57637b',
  'curl: (7) Failed to connect to app.***.ru port 443 after 549 ms: Could not connect to server',
  'public_runtime_log_fence path=structured_events.log attempt=1 curl_exit=7 http=000 dns_s=0.438165 connect_s=0.000000 tls_s=0.000000 first_byte_s=0.000000 total_s=0.548211',
  '##[error]Process completed with exit code 7.',
  '  SYNC_OUTCOME: failure'
];

test('pin the single original checkout and the refusal before the first byte', () => {
  assert.doesNotThrow(() => requireCheckoutFailure(original));
  for (const [from,to] of [['production_sha=','other_sha='], ['"legacy_fenced":true','"legacy_fenced":false'],
    ['attempt=1','attempt=2'], ['curl_exit=7','curl_exit=0'], ['http=000','http=403'],
    ['exit code 7','exit code 0'], ['OUTCOME: failure','OUTCOME: success']]) {
    assert.throws(() => requireCheckoutFailure(original.map(line => line.replace(from,to))));
  }
  assert.throws(() => requireCheckoutFailure([...original,original[1]]));
});

test('fully account for the original deployment and its monitor, despite subsequent scheduled monitoring', () => {
  const title = 'deploy-proof:v1:46397919013:1';
  const runs = [46398749210,46398749280,46398749292,46398749429,46398749197,46398749130,46398749153,46398749247]
    .map(id => ({id, event:'workflow_run', display_title:title}));
  runs.push({id:46398774508, event:'workflow_run', display_title:'monitor-proof:v1:46398749280:1'});
  const later = {id:46440738144, event:'workflow_run', display_title:'monitor-proof:v1:46440676000:1'};
  assert.deepEqual(originalChildren([...runs, later]),runs);
  for (const altered of [runs.slice(1), [...runs,runs[0]], [...runs,{...later,display_title:title}],
    [...runs.slice(0,-1),later], runs.map(row=>({...row,event:'workflow_dispatch'}))]) {
    assert.throws(() => originalChildren(altered), /original child set changed/);
  }
});

test('the normal log reader can fetch the two pinned receipts and refuses neighbouring job IDs', async () => {
  const {makeReadApi} = require('../tools/deployment_release');
  const requests = [];
  const read = makeReadApi('test', async (url, options) => {
    assert.equal(options.method,'GET');
    requests.push(url);
    return new Response('job output');
  });
  const jobs = [141778904478,142256419699];
  for (const id of jobs) assert.equal((await read.jobLog(id)).toString(),'job output');
  await assert.rejects(() => read.jobLog(141778904479), /untrusted_terminal_log/);
  assert.deepEqual(requests, jobs.map(id =>
    'https://api.github.com/repos/pyatkoff/max-search-bot/actions/jobs/' + id + '/logs'));
});
