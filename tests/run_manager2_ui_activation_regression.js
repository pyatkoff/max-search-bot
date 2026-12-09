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
  fs.mkdirSync(path.join(app, 'manager2/assets'), {recursive:true});
  for (const file of ASSETS) fs.writeFileSync(path.join(app, 'manager2/assets', file), 'bundled ' + file);
  git(['init','-q']);
  git(['add','.']);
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
  const host = path.resolve(__dirname, '../services/Manager2WorkspaceAssets.php');
  const read = () => spawnSync('php', ['-r',
    'require $argv[1]; $v=Manager2WorkspaceAssets::active($argv[2]); echo json_encode([$v,Manager2WorkspaceAssets::asset($argv[2],$argv[3],"manager2.js"),Manager2WorkspaceAssets::asset($argv[2],$argv[3],"../../config.php")]);',
    host, f.app, f.version], {encoding:'utf8'});
  const selected = read();
  assert.equal(selected.status, 0, selected.stderr);
  assert.deepEqual(JSON.parse(selected.stdout), [f.version, 'fixture manager2.js', null]);
  assert.deepEqual(JSON.parse(f.command(...f.args).stdout), receipt);
  const rollback = ['rollback', f.app, f.base, f.args.at(-1), 'manager2-fixture-rollback'];
  const rolledBack = f.command(...rollback);
  assert.equal(rolledBack.status, 0, rolledBack.stderr);
  assert.equal(JSON.parse(rolledBack.stdout).state, 'rolled_back');
  assert.throws(() => fs.lstatSync(current), {code:'ENOENT'});
  assert.equal(fs.readFileSync(path.join(dir, 'manager2.js'), 'utf8'), 'fixture manager2.js');
  assert.deepEqual(JSON.parse(read().stdout), [null, 'fixture manager2.js', null]);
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

test('CORE needs compatibility proof while Manager2 is selected', t => {
  const f = fixture(t);
  const applied = f.command(...f.args);
  assert.equal(applied.status, 0, applied.stderr);
  const reading = candidate => f.command('core-compatible', f.app, candidate);
  const commit = () => {
    f.git(['add','.']);
    f.git(['-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','-qm','successor']);
    return f.git(['rev-parse','HEAD']);
  };
  fs.writeFileSync(path.join(f.app, 'README.md'), 'unrelated');
  assert.equal(reading(commit()).status, 0);
  fs.mkdirSync(path.join(f.app,'manager'));
  fs.writeFileSync(path.join(f.app, 'manager/api.php'), 'shared API change');
  const refused = reading(commit());
  assert.equal(refused.status, 1);
  assert.match(refused.stderr, /manager2_ui_incompatible_core/);
  for (const asset of ASSETS) {
    fs.copyFileSync(path.join(f.input, asset), path.join(f.app,'manager2/assets',asset));
  }
  assert.equal(reading(commit()).status, 0);
});

test('Manager2 can replace and roll back an overlay after an unrelated CORE release', t => {
  const f = fixture(t);
  const first = f.command(...f.args);
  assert.equal(first.status, 0, first.stderr);
  fs.writeFileSync(path.join(f.app, 'README.md'), 'unrelated CORE update');
  f.git(['add','.']);
  f.git(['-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','-qm','successor']);
  const successor = f.git(['rev-parse','HEAD']);
  assert.equal(f.command('core-compatible', f.app, successor).status, 0);

  const file = path.join(f.input, 'manifest.json');
  const manifest = JSON.parse(fs.readFileSync(file, 'utf8'));
  manifest.base = successor;
  manifest.source = 'e'.repeat(40);
  const wire = JSON.stringify(manifest) + '\n';
  fs.writeFileSync(file, wire);
  const approved = digest(wire);
  const secondOperation = 'manager2-fixture-successor';
  const second = f.command('activate', f.app, successor, f.version, f.input, approved, secondOperation);
  assert.equal(second.status, 0, second.stderr);
  assert.equal(JSON.parse(second.stdout).from, f.version);
  const firstRollback = f.command('rollback', f.app, successor, secondOperation, 'manager2-fixture-back-to-overlay');
  assert.equal(firstRollback.status, 0, firstRollback.stderr);
  assert.equal(JSON.parse(firstRollback.stdout).to, f.version);
  const bundled = f.command('rollback', f.app, successor, f.args.at(-1), 'manager2-fixture-back-to-bundled');
  assert.equal(bundled.status, 0, bundled.stderr);
  assert.equal(JSON.parse(bundled.stdout).to, 'bundled');
  assert.throws(() => fs.lstatSync(path.join(f.releases, 'current')), {code:'ENOENT'});
});

test('workflow activates only the immutable artifact ID from its package upload', () => {
  const workflow = fs.readFileSync(path.resolve(__dirname, '../.github/workflows/manager2-ui-package.yml'), 'utf8');
  const [packaging, publication] = workflow.split('\n  publish:\n');
  assert.match(packaging, /artifact_id: \$\{\{ steps\.retained\.outputs\.artifact_id \|\| steps\.upload\.outputs\.artifact-id \}\}/);
  assert.match(packaging, /artifact_digest: \$\{\{ steps\.retained\.outputs\.artifact_digest \|\| steps\.upload\.outputs\.artifact-digest \}\}/);
  assert.match(packaging, /- uses: actions\/upload-artifact@v4\n        id: upload/);
  const bytes = publication.match(/- name: Require the exact uploaded Manager2 artifact\n([\s\S]*?)      - uses: actions\/download-artifact@v4\n([\s\S]*?)      - name:/);
  assert.ok(bytes, 'validate the native package identity before downloading');
  assert.match(bytes[1], /ARTIFACT_ID: \$\{\{ needs\.package\.outputs\.artifact_id \}\}/);
  assert.match(bytes[1], /ARTIFACT_DIGEST: \$\{\{ needs\.package\.outputs\.artifact_digest \}\}/);
  assert.match(bytes[2], /artifact-ids: \$\{\{ needs\.package\.outputs\.artifact_id \}\}/);
  assert.match(bytes[2], /^          merge-multiple: true$/m);
  assert.doesNotMatch(bytes[2], /^          name:/m);

  const guard = bytes[1].split('        run: |\n')[1];
  assert.ok(guard);
  for (const [id, digest, valid] of [
    ['731', 'a'.repeat(64), true],
    ['', 'a'.repeat(64), false],
    ['731,732', 'a'.repeat(64), false],
    ['0', 'a'.repeat(64), false],
    ['731', '', false],
    ['731', 'not-a-digest', false],
  ]) {
    const result = spawnSync('bash', ['-c', guard], {
      env: {...process.env, ARTIFACT_ID: id, ARTIFACT_DIGEST: digest},
    });
    assert.equal(result.status === 0, valid, 'unexpected decision for ID ' + id + ' and digest ' + digest);
  }
});
