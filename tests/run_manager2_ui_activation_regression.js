'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const {createHash} = require('node:crypto');
const {test} = require('node:test');

const CLI = path.resolve(__dirname, '../tools/manager2_ui_activation.js');
const ASSETS = ['admin.css', 'manager2.css', 'manager2.js', 'reply-editor.js', 'request-profile-panel.js'];
const digest = value => createHash('sha256').update(value).digest('hex');

function fixture(t) {
  const root = fs.mkdtempSync(path.join(fs.realpathSync(os.tmpdir()), 'manager2-ui-'));
  t.after(() => fs.rmSync(root, {recursive:true, force:true}));
  const app = path.join(root, 'app');
  const catalogue = path.join(root, 'max-search-bot-private-logs', 'hotel-catalogue-releases');
  const style = path.join(root, 'max-search-bot-private-logs', 'manager2-style-releases');
  const releases = path.join(root, 'max-search-bot-private-logs', 'manager2-ui-releases');
  const input = path.join(root, 'package');
  fs.mkdirSync(app);
  fs.mkdirSync(input, 0o700);
  fs.mkdirSync(catalogue, {recursive:true, mode:0o700});
  fs.mkdirSync(style, {mode:0o700});
  for (const dir of [catalogue, style]) fs.writeFileSync(path.join(dir, 'operation.lock'), '');
  function git(args) {
    const r = spawnSync('git', ['-C', app, ...args], {encoding:'utf8'});
    assert.equal(r.status, 0, r.stderr);
    return r.stdout.trim();
  }
  git(['init','-q']);
  git(['-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','--allow-empty','-qm','base']);
  const base = git(['rev-parse','HEAD']);
  const manifest = {schema:'anytour.manager2-ui.v1', base, source:'f'.repeat(40), assets:{}};
  for (const file of ASSETS) {
    const value = 'fixture ' + file;
    fs.writeFileSync(path.join(input, file), value);
    manifest.assets[file] = digest(value);
  }
  const wire = JSON.stringify(manifest) + '\n';
  fs.writeFileSync(path.join(input, 'manifest.json'), wire);
  const approved = digest(wire);
  const command = (...args) => spawnSync(process.execPath, [CLI, ...args], {encoding:'utf8'});
  const args = ['activate', app, base, 'bundled', input, approved, 'manager2-fixture-activate'];
  return {app, base, catalogue, style, releases, input, command, args, git,
    version:approved + '-' + digest(base)};
}

test('Manager2 activates exact bytes and rolls back under its own lock', t => {
  const f = fixture(t);
  const first = spawnSync('flock', ['-x', path.join(f.catalogue,'operation.lock'), process.execPath, CLI, ...f.args],
    {encoding:'utf8', timeout:5000});
  assert.equal(first.status, 0, first.stderr);
  const receipt = JSON.parse(first.stdout);
  assert.equal(receipt.to, f.version);
  assert.equal(receipt.state, 'activated');
  const dir = path.join(f.releases, f.version);
  const current = path.join(f.releases, 'current');
  assert.equal(fs.readlinkSync(current), dir);
  for (const file of ASSETS) assert.deepEqual(fs.readFileSync(path.join(dir, file)), fs.readFileSync(path.join(f.input, file)));
  assert.deepEqual(JSON.parse(f.command(...f.args).stdout), receipt);
  const rollback = ['rollback', f.app, f.base, f.args.at(-1), 'manager2-fixture-rollback'];
  const rolledBack = f.command(...rollback);
  assert.equal(rolledBack.status, 0, rolledBack.stderr);
  assert.equal(JSON.parse(rolledBack.stdout).state, 'rolled_back');
  assert.throws(() => fs.lstatSync(current), {code:'ENOENT'});
  assert.equal(fs.readFileSync(path.join(dir, 'manager2.js'), 'utf8'), 'fixture manager2.js');
  assert.equal(f.git(['rev-parse','HEAD']), f.base);
});

test('busy Manager2 lock, changed bytes and changed CORE all refuse before switching', t => {
  const f = fixture(t);
  const busy = spawnSync('flock', ['-x', path.join(f.style,'operation.lock'), process.execPath, CLI, ...f.args],
    {encoding:'utf8', timeout:5000});
  assert.equal(busy.status, 1, busy.stderr);
  assert.match(busy.stderr, /catalogue_operation_busy/);
  const asset = path.join(f.input, 'reply-editor.js');
  fs.writeFileSync(asset, 'changed');
  const mismatch = f.command(...f.args);
  assert.equal(mismatch.status, 1);
  assert.match(mismatch.stderr, /manager2_asset_digest_changed/);
  fs.writeFileSync(asset, 'fixture reply-editor.js');
  f.git(['-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','--allow-empty','-qm','changed']);
  const drift = f.command(...f.args);
  assert.equal(drift.status, 1);
  assert.match(drift.stderr, /catalogue_application_changed/);
  assert.throws(() => fs.lstatSync(path.join(f.releases, 'current')), {code:'ENOENT'});
});
