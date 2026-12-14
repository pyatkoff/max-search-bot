'use strict';
const crypto = require('node:crypto');

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {binding, recordState} = require('../tools/release_slot_close');
const root = path.resolve(__dirname, '..');
const repo = {full_name: 'pyatkoff/max-search-bot'};

async function exercise(dir) {
  const app = path.join(dir, 'app'), output = path.join(dir, 'build');
  fs.mkdirSync(app);
  const env = {PATH: process.env.PATH, GIT_ALLOW_PROTOCOL: '', GIT_NO_LAZY_FETCH: '1',
    GIT_AUTHOR_DATE: '2026-01-01T00:00:00Z', GIT_COMMITTER_DATE: '2026-01-01T00:00:00Z'};
  const run = (cmd, ...args) => execFileSync(cmd, args, {cwd: app, env, encoding: 'utf8'}).trim();
  const git = (...args) => run('git', '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid', ...args);
  const commit = message => {
    git('add', '.');
    git('commit', '-qm', message);
    return git('rev-parse', 'HEAD');
  };
  git('init', '-q');
  const core = run('python3', '-B', '-c',
    'import sys; sys.path.insert(0,sys.argv[1]); import manager3_ui_package as ui; print(*ui.INTERFACE_CORE)',
    path.join(root, 'tools'));
  for (const file of core.split(' ')) {
    fs.mkdirSync(path.dirname(path.join(app, file)), {recursive: true});
    fs.copyFileSync(path.join(root, file), path.join(app, file));
  }
  const base = commit('core');
  for (const file of ['assets/manager3.css', 'manager3-inbox.css', 'assets/manager3.js', 'manager3-inbox.mjs']) {
    fs.appendFileSync(path.join(app, 'manager3', file), '\n/* fixture */\n');
  }
  const source = commit('interface'), tree = git('rev-parse', 'HEAD^{tree}');
  const sibling = git('commit-tree', tree, '-p', base, '-m', 'same bytes');
  const merge = (head, result = tree) => git('commit-tree', result, '-p', base, '-p', head, '-m', 'merged');
  const main = merge(source);
  const prepare = (head, dest) => JSON.parse(run('python3', '-B', path.join(root, 'tools/manager3_ui_package.py'),
    'prepare', '--interface', '--repository', app, '--base', base, '--source', head, '--output', dest));
  const {version} = prepare(source, output);
  assert.equal(prepare(sibling, output + '-sibling').version, version);

  const marker = {comment_id: 14, owner_id: 9, updated_at: '2026-01-01T00:00:00Z', head_sha: source};
  const body = value => '<!-- release-slot-close:v1 ' + JSON.stringify(value) + ' -->';
  const pr = {merged: true, state: 'closed', number: 7, merge_commit_sha: main, body: body(marker),
    head: {repo, sha: source}, base: {repo, ref: 'main'}};
  const record = {id: 14, user: {id: 9}, author_association: 'MEMBER', updated_at: marker.updated_at,
    issue_url: 'https://api.github.com/repos/' + repo.full_name + '/issues/1122', body: 'PR7: выпуск занят'};
  const snapshot = {pr, record, main, installed: base, admitted: true};
  const expected = {pr: 7, merge: main, base, source, version, comment_id: 14, owner_id: 9, updated_at: marker.updated_at};
  const wrongTree = merge(source, git('rev-parse', base + '^{tree}'));
  const forged = {...pr, merge_commit_sha: wrongTree};
  assert.equal(recordState(record, binding(forged, wrongTree)), 'active');
  console.log('Existing slot check alone accepts a different merge tree');
  const {checkPublisher} = require('../tools/manager3_ui_publisher');
  let reads = 0;
  const result = await checkPublisher(app, output, expected, async () => { reads++; return snapshot; });
  assert.equal(reads, 2);
  assert.deepEqual(result, expected);
  await verifyInterface(app, output, expected, snapshot, sibling);
  let rejected = 0;
  async function refuse(pin, observations, pattern) {
    await assert.rejects(checkPublisher(app, output, pin, async () => observations.shift()), pattern);
    rejected++;
  }
  await refuse({...expected, merge: wrongTree}, [{...snapshot, main: wrongTree, pr: forged}], /merge/);
  const other = merge(sibling);
  await refuse({...expected, merge: other}, [{...snapshot, main: other, pr: {...pr, merge_commit_sha: other}}], /merge/);
  await refuse({...expected, version: '0'.repeat(64) + version.slice(64)}, [snapshot], /receipt/);
  const drift = [
    {main: source}, {installed: source}, {admitted: false}, {admitted: 'true'},
    {pr: {...pr, body: pr.body.replace('{', '{"owner_id":8,')}},
    {pr: {...pr, body: pr.body + '<!-- release-slot-close:v2 {} -->'}},
    {pr: {...pr, body: ''}}, {pr: {...pr, body: pr.body + pr.body}},
    {pr: {...pr, head: {repo, sha: sibling}, body: body({...marker, head_sha: sibling})}},
    {record: {...record, body: 'PR7: установлено, выпуск свободен'}},
    {record: {...record, issue_url: record.issue_url + '0'}},
    {record: {...record, updated_at: '2026-01-01T00:00:01Z'}},
    {record: {...record, user: {id: 8}}, pr: {...pr, body: body({...marker, owner_id: 8})}},
    {record: {...record, id: 15}, pr: {...pr, body: body({...marker, comment_id: 15})}},
  ];
  for (const change of drift) await refuse(expected, [snapshot, {...snapshot, ...change}], /publisher|binding|record/);
  await refuse(expected, [snapshot], /publisher/);
  fs.appendFileSync(path.join(output, version, 'reader.js'), 'x');
  await refuse(expected, [snapshot], /package/);
  console.log(JSON.stringify({synthetic: true, reads, result, rejected}));
}

const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-slot-'));
exercise(tmp).finally(() => fs.rmSync(tmp, {recursive: true, force: true}));

async function verifyInterface(app, output, expected, snapshot, sibling) {
  const {base, merge: main, source, version, ...binding} = expected;
  const marker = {comment_id: binding.comment_id, owner_id: binding.owner_id, updated_at: binding.updated_at};
  const {collectInterfaceProof} = require('../tools/manager3_ui_proof');
  const R = require('../tools/deployment_release');
  const receipt = {schema: 2, sha: base, run_id: '123', install_attempt: 1, smoke_attempt: 1,
    diagnostics_attempt: 1, reported_at: marker.updated_at,
    ...Object.fromEntries(R.INSTALL_STAGES.map(s => [s, 'success']))};
  const sha256 = bytes => crypto.createHash('sha256').update(bytes).digest('hex');
  const operation = sha256(main + '/activate');
  const activated = {schema: 'anytour.manager3-ui-switch.v1', action: 'activate', operation,
    application_sha: base, repository_sha: main, source, version,
    assets: JSON.parse(fs.readFileSync(path.join(output, version, 'manifest.json'))).assets};
  const installed = R.releaseRecord(receipt, {sha: base, id: receipt.run_id, attempt: 1, event: 'push'},
    {content: R.contentSummary(null, base, base), intent: {status: 'no_registered_intent'}});
  const previous = installed.repository_release;
  previous.phase = 'pending_terminal';
  previous.closure = {run_id: '125', run_attempt: 1, job: 'release-slot', terminal_step: R.TERMINAL_STEP,
    binding: {...marker, pr: 6, head_sha: '9'.repeat(40)}, expected_terminal: R.terminalBody('installed', 6),
    gates: require('../tools/release_slot_close').REQUIRED.map(([file], i) => ({
      path: R.PREFIX + file, run_id: String(100 + i), run_attempt: 1, head_sha: base, conclusion: 'success'}))};
  const coreRef = {commit: '1'.repeat(40), blob: '2'.repeat(40), record_digest: R.digest(installed)};
  const pin = {...expected, operation, run_id: '456', core: coreRef};
  const read = async url => {
    const file = new URL(url, 'https://test.invalid').searchParams.get('asset');
    assert.equal(url, '/manager3/assets/release.php?asset=' + file + '&release=' + version);
    return {status: 200, redirected: false,
      contentType: file.endsWith('.css') ? 'text/css; charset=utf-8' : 'application/javascript',
      bytes: fs.readFileSync(path.join(output, version, file))};
  };
  const observe = async () => ({...snapshot, active: activated, location: {...coreRef, record: installed}});
  const prove = (proof = activated, current = observe, readFile = read) =>
    collectInterfaceProof(app, output, pin, proof, current, readFile);
  const other = {...activated, operation: sha256('operation')};
  await assert.rejects(collectInterfaceProof(app, output, {...pin, operation: other.operation},
    other, async () => ({...await observe(), active: other}), read), /invalid_switch_pin/);
  const proof = await prove();
  await interfaceClosure(app, output, pin, activated, read);
  assert.equal(proof.application_sha, base);
  assert.equal(proof.repository_sha, main);
  assert.equal(proof.baseline_eligible, false);
  assert.equal(proof.kind, 'manager3_interface');
  assert.equal(proof.core.record_digest, R.digest(installed));
  assert.deepEqual(proof.assets, activated.assets);
  assert.throws(() => R.validateRelease({...receipt, repository_release: proof}));
  for (const delta of [{action: 'restore'}, {application_sha: main}, {repository_sha: base},
      {operation: sha256('another')}, {version: version + '1'}, {source: sibling}, {assets: {}},
      {assets: {...activated.assets, 'reader.js': sha256('other')}}, {migration: 'success'}]) {
    await assert.rejects(prove({...activated, ...delta}), /switch/);
  }
  for (const file of Object.keys(activated.assets)) {
    await assert.rejects(prove(activated, observe, async url => url.includes('asset=' + file + '&') ?
      {status: 200, redirected: false, bytes: Buffer.from('old version')} : read(url)), /readback/);
  }
  await assert.rejects(prove(activated, observe, async url => ({...await read(url), redirected: true})), /readback/);
  await assert.rejects(prove(activated, observe, async url => ({...await read(url), contentType: 'text/html'})), /readback/);
  let activeReads = 0;
  await assert.rejects(prove(activated, async () => {
    const current = await observe();
    if (++activeReads === 2) current.active = {...activated, action: 'restore'};
    return current;
  }), /inactive_switch/);
  assert.equal(activeReads, 2);
  let observations = 0;
  await assert.rejects(prove(activated, async () => {
    const live = await observe();
    if (++observations === 2) live.location.blob = '3'.repeat(40);
    return live;
  }), /CORE/);
  assert.equal(observations, 2);
}

async function interfaceClosure(repository, output, expected, activation, readAsset) {
  const R = require('../tools/deployment_release');
  const C = require('../tools/release_slot_close');
  const {fixture, installNoopJobs} = require('./run_deployment_release_regression');
  const {collectInterfaceProof} = require('../tools/manager3_ui_proof');
  const {base, merge, source} = expected;
  // Close a real synthetic full release first. Its authenticated diagnostics
  // and successful Jobs remain the only evidence for APP.
  const f = fixture(base);
  const prepared = await C.closeRelease({...f.options(), prepare: true});
  f.bindTerminal(prepared.record_digest);
  assert.equal(await C.closeRelease(f.options()), 'released');
  f.complete();
  const location = await R.readRecord(f.api);
  const {commit, blob, record_digest} = location;
  const {parent, own} = f.start(merge, 3100, 3200, 56);
  installNoopJobs(f);
  const marker = {comment_id: f.comment.id, head_sha: source, owner_id: f.comment.user.id,
    updated_at: f.comment.updated_at};
  f.pr.head.sha = source;
  f.pr.body = '<!-- release-slot-close:v1 ' + JSON.stringify(marker) + ' -->';
  f.pr.merged_at = parent.created_at;
  const pin = {...expected, ...marker, pr: f.pr.number, run_id: String(parent.id), core: {commit, blob, record_digest}};
  const observation = {admitted: true, price_clear: true, active: activation, installed: base,
    operation: pin.operation, run_id: pin.run_id};
  const proof = await collectInterfaceProof(repository, output, pin, activation, async () =>
    ({...observation, main: merge, pr: f.pr, record: f.comment, location}), readAsset);
  const jobs = f.jobs.get(parent.id);
  const deploy = jobs.find(j => j.name === 'deploy');
  const verify = jobs.find(j => j.name === 'verify');
  deploy.steps[0].name = 'Activate the exact Manager3 interface';
  verify.steps[0].name = 'Bind the Manager3 interface proof — ' + R.digest(proof);
  verify.steps.splice(1, 1);
  const slot = f.jobs.get(own.id).find(j => j.name === 'release-slot');
  slot.steps = [R.TERMINAL_BINDING_STEP, R.TERMINAL_STEP].map((name, i) =>
    ({name, number: i + 1, status: 'pending', conclusion: null}));
  const start = f.calls.length;
  let reads = 0;
  const observe = async () => { reads++; return R.clone(observation); };
  const manager3 = {repository, output, pin, activation, proof, observe, readAsset};
  const check = (change = {}, options = {}) => C.closeRelease({...f.options(), prepare: true,
    manager3: {...manager3, ...change}, ...options});
  const result = await check();
  assert.equal(result.kind, 'manager3_interface');
  assert.equal(result.repository_sha, merge);
  assert.equal(result.application_sha, base);
  assert.deepEqual(result.installation, R.installationReceipt(location.record));
  assert.deepEqual(result.interface, proof);
  assert.equal(result.gates.length, C.REQUIRED.length);
  assert.equal(result.binding.head_sha, source);
  assert.equal(result.ready, false);
  assert.equal(result.perform_actions, false);
  assert.equal(result.baseline_eligible, false);
  assert.equal(result.phase, 'pending_closure');
  assert.equal(reads, 3);
  assert.throws(() => R.validateRelease({...result.installation, repository_release: result}));
  assert.throws(() => R.terminalBody(result.kind, 56));
  await assert.rejects(check({}, {prepare: false}), /interface_preview_only/);
  await assert.rejects(check({}, {env: {...f.wave.env, PREPARED_RECORD_DIGEST: R.digest(result)}}), /interface_preview_only/);
  await assert.rejects(check({proof: {...proof, switch_digest: 'a'.repeat(64)}}), /interface_publication/);
  await assert.rejects(check({activation: {...activation, action: 'restore'}}), /switch_receipt/);
  await assert.rejects(check({pin: {...pin, run_id: '999'}}), /interface_source/);
  await assert.rejects(check({readAsset: async url => ({...await readAsset(url), bytes: Buffer.from('x')})}), /readback/);
  for (const [delta, error] of [[{active: null}, /inactive_switch/], [{admitted: false}, /admission/],
    [{price_clear: false}, /admission/], [{operation: '0'.repeat(64)}, /admission/]]) {
    let count = 0;
    await assert.rejects(check({observe: async () => ++count === 1 ? observation :
      {...observation, ...delta}}), error);
    assert.equal(count, 2);
  }
  let last = 0;
  await assert.rejects(check({observe: async () => ++last === 3 ? {...observation, admitted: false}
    : observation}), /interface_admission_revoked/);
  assert.equal(last, 3);
  const oldProof = f.jobs.get(2000).find(j => j.name === 'release-slot').steps.at(-1);
  oldProof.conclusion = 'failure';
  await assert.rejects(check(), /terminal_step_unconfirmed/);
  oldProof.conclusion = 'success';
  deploy.steps[1].conclusion = 'success';
  await assert.rejects(check(), /operation_executed/);
  deploy.steps[1].conclusion = 'skipped';
  for (const step of slot.steps) {
    const name = step.name;
    step.name += 'unexpected suffix';
    await assert.rejects(check(), /interface_terminal/, 'altered pending step ' + name);
    step.name = name;
  }
  const pending = slot.steps.pop();
  await assert.rejects(check(), /interface_terminal/);
  slot.steps.push({...pending, status: 'completed', conclusion: 'failure'});
  await assert.rejects(check(), /interface_terminal/);
  slot.steps[1] = pending;
  const originalBinding = verify.steps[0].name;
  const forged = {...proof, application_sha: merge};
  verify.steps[0].name = 'Bind the Manager3 interface proof — ' + R.digest(forged);
  await assert.rejects(check({proof: forged}), /interface_proof_changed/);
  verify.steps[0].name = originalBinding;
  const originalHead = f.head;
  for (const changedAt of [2, 3]) {
    let observations = 0;
    await assert.rejects(check({observe: async () => {
      if (++observations === changedAt) f.putRecord(location.record, originalHead);
      return observation;
    }}), /interface_CORE_changed/, 'CORE changed at observation ' + changedAt);
    assert.equal(observations, changedAt);
    f.head = originalHead;
  }
  const consumer = f.wave.wave.find(r => r.path.endsWith('live-session-diagnostics.yml'));
  const operation = f.jobs.get(consumer.id)[0].steps[1];
  operation.conclusion = 'success';
  await assert.rejects(check(), /operation_executed/);
  operation.conclusion = 'skipped';
  const competing = {...parent, event: 'workflow_dispatch', id: 4100};
  f.runs.set(competing.id, competing);
  await assert.rejects(check(), /ambiguous_run/);
  f.runs.delete(competing.id);
  const tls = f.wave.wave.find(r => r.path.endsWith('max-tls-preflight.yml'));
  tls.conclusion = 'failure';
  await assert.rejects(check(), /required_gate_failed/);
  tls.conclusion = 'success';
  const original = f.comment;
  await assert.rejects(check({observe: async () => {
    f.comment = {...original, body: 'PR56: установлено, выпуск свободен'};
    return observation;
  }}), /publisher|record|released/);
  await assert.rejects(check(), /released/);
  f.comment = original;
  assert.deepEqual(await check(), result);
  assert.equal(f.calls.slice(start).every(c => c.method === 'GET'), true);
  assert.deepEqual(await R.readRecord(f.api), location);
  console.log(JSON.stringify({synthetic: true, kind: result.kind, gates: result.gates.length,
    installation: result.installation.run_id, interface: result.interface.run_id, writes: 0}));
}
