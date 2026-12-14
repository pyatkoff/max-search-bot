'use strict';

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
