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

function phpAssetHashes(f) {
  const read = spawnSync('php', ['-r', `
    require $argv[1].'/services/Manager2WorkspaceAssets.php';
    require $argv[1].'/services/Manager2WorkspaceStyle.php';
    $app=$argv[2];
    $ui=Manager2WorkspaceAssets::active($app);
    foreach(array_slice($argv,3) as $file){
      if($ui!==null){
        $bytes=Manager2WorkspaceAssets::asset($app,$ui,$file);
      }elseif($file==='manager2.css' && str_starts_with($href=Manager2WorkspaceStyle::href($app),'/manager2/workspace-style.php?')){
        parse_str(parse_url($href,PHP_URL_QUERY),$query);
        $bytes=Manager2WorkspaceStyle::bytes($app,$query['v']);
      }else{
        $bytes=file_get_contents($app.'/manager2/assets/'.$file);
      }
      if(!is_string($bytes))exit(1);
      $hashes[$file]=hash('sha256',$bytes);
    }
    echo json_encode($hashes);
  `, path.resolve(__dirname,'..'), f.app, ...ASSETS], {encoding:'utf8'});
  assert.equal(read.status, 0, read.stderr);
  return JSON.parse(read.stdout);
}

test('inspect reports the five selected hashes, not just the files at the bundled URLs', t => {
  const f = fixture(t);
  const inspect = () => {
    const result = f.command('inspect', f.app, f.base);
    assert.equal(result.status, 0, result.stderr);
    return JSON.parse(result.stdout);
  };
  const bundle = Object.fromEntries(ASSETS.map(file => [file, digest('bundled ' + file)]));
  const selected = Object.fromEntries(ASSETS.map(file => [file, digest('fixture ' + file)]));
  const initial = {application_sha:f.base, ui:'bundled', style:'bundled', assets:bundle};
  assert.deepEqual(inspect(), initial);
  assert.deepEqual(initial.assets, phpAssetHashes(f));
  assert.equal(fs.existsSync(f.releases), false);
  assert.equal(f.command(...f.args).status, 0);
  const operations = path.join(f.releases, 'operations');
  const before = fs.readdirSync(operations);
  const active = inspect();
  assert.deepEqual(active, {...initial, ui:f.version, ui_base:f.base, ui_source:'f'.repeat(40), assets:selected});
  assert.deepEqual(active.assets, phpAssetHashes(f));
  assert.deepEqual(fs.readdirSync(operations), before);
  for (const file of ASSETS) {
    assert.equal(digest(fs.readFileSync(path.join(f.app,'manager2/assets',file))), bundle[file]);
  }
  fs.writeFileSync(path.join(f.releases,f.version,'request-profile-panel.js'), 'tampered');
  const bad = f.command('inspect', f.app, f.base);
  assert.equal(bad.status, 1);
  assert.equal(bad.stdout, '');
  assert.match(bad.stderr, /manager2_asset_digest_changed/);
});

test('inspect accounts for a separate style and refuses ambiguous selection', t => {
  const f = fixture(t);
  const css = 'body{color:green}';
  const style = digest(css) + '-' + 'c'.repeat(64);
  const dir = path.join(f.style,style);
  fs.mkdirSync(dir);
  fs.writeFileSync(path.join(dir,'style.css'), css);
  fs.symlinkSync(dir, path.join(f.style,'current'));
  const args = ['inspect',f.app,f.base];
  const result = f.command(...args);
  assert.equal(result.status, 0, result.stderr);
  const observed = JSON.parse(result.stdout);
  assert.equal(observed.style, style);
  assert.deepEqual(observed.assets, phpAssetHashes(f));
  for (const file of ASSETS) {
    assert.equal(observed.assets[file], digest(file==='manager2.css' ? css : 'bundled '+file));
  }
  fs.writeFileSync(path.join(dir,'style.css'), 'changed');
  assert.equal(f.command(...args).status, 1);
  fs.writeFileSync(path.join(dir,'style.css'), css);
  fs.mkdirSync(f.releases);
  fs.symlinkSync(path.join(f.releases,f.version),path.join(f.releases,'current'));
  assert.match(f.command(...args).stderr,/manager2_conflicting_releases/);
});

test('inspect never creates a lock or emits a partial result on busy, pending or wrong checkout', t => {
  const f = fixture(t);
  const args = ['inspect',f.app,f.base];
  function refused(r) {
    assert.equal(r.status,1);
    assert.equal(r.stdout,'');
  }
  const lock = path.join(f.style,'operation.lock');
  refused(spawnSync('flock',['-x',lock,process.execPath,CLI,...args],{encoding:'utf8',timeout:5000}));
  refused(f.command('inspect', f.app, 'a'.repeat(40)));
  fs.mkdirSync(f.releases);
  for (const dir of [f.style,f.releases]) {
    const pending=path.join(dir,'pending.json');
    fs.symlinkSync('absent', pending);
    refused(f.command(...args));
    fs.unlinkSync(pending);
  }
  fs.unlinkSync(lock);
  refused(f.command(...args));
  assert.equal(fs.existsSync(lock),false);
});

test('inspect refuses a digest-valid manifest rejected by PHP and never logs its contents', t => {
  const f = fixture(t);
  const manifest = JSON.parse(fs.readFileSync(path.join(f.input,'manifest.json')));
  const current = path.join(f.releases,'current');
  fs.mkdirSync(f.releases);
  for (const wire of [
    JSON.stringify({...manifest, extra:[[[[[[[['private_fixture']]]]]]]]})+'\n',
    'private_fixture is invalid JSON',
  ]) {
    const dir = path.join(f.releases,digest(wire)+'-'+digest(f.base));
    fs.cpSync(f.input,dir,{recursive:true});
    fs.writeFileSync(path.join(dir,'manifest.json'),wire);
    fs.symlinkSync(dir,current);
    assert.equal(phpAssetHashes(f)['manager2.js'], digest('bundled manager2.js'));
    const result = f.command('inspect',f.app,f.base);
    assert.equal(result.status,1);
    assert.equal(result.stdout,'');
    assert.doesNotMatch(result.stderr,/private_fixture|manager2-ui-/);
    fs.unlinkSync(current);
  }
});

test('inspect can share a reader lock, never substitutes a broken pointer, and releases after failure', t => {
  const f = fixture(t);
  const lock = path.join(f.style,'operation.lock');
  const args = ['inspect',f.app,f.base];
  const result = spawnSync('flock',['-s',lock,process.execPath,CLI,...args],{encoding:'utf8',timeout:5000});
  assert.equal(result.status,0,result.stderr);
  fs.mkdirSync(f.releases);
  const current = path.join(f.releases,'current');
  fs.symlinkSync(path.join(f.releases,f.version),current);
  assert.equal(f.command(...args).status,1);
  fs.unlinkSync(current);
  assert.equal(f.command(...f.args).status,0);
  assert.equal(JSON.parse(f.command(...args).stdout).ui,f.version);
});

function snapshots(t, activate = false) {
  const f = fixture(t);
  if (activate) assert.equal(f.command(...f.args).status, 0);
  const before = path.join(path.dirname(f.app), 'before.json');
  const after = path.join(path.dirname(f.app), 'after.json');
  fs.writeFileSync(before, f.command('inspect', f.app, f.base).stdout);
  f.git(['-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','--allow-empty','-qm','next']);
  const next = f.git(['rev-parse','HEAD']);
  const wire = f.command('inspect', f.app, next).stdout;
  fs.writeFileSync(after, wire);
  const compare = (from = f.base, to = next) => f.command('compare', from, to, before, after);
  return {...f, before, after, next, wire, compare};
}

function refusedComparison(result, reason) {
  assert.equal(result.status, 1);
  assert.equal(result.stdout, '');
  assert.equal(result.stderr, reason + '\n');
}

test('compare pins separate checkouts and detects each of the five bundled asset changes', t => {
  const f = snapshots(t);
  assert.deepEqual(JSON.parse(f.compare().stdout),
    {state:'selection_unchanged', before:f.base, after:f.next, assets:5});
  refusedComparison(f.compare(f.next, f.base), 'manager2_snapshot_checkout_mismatch');
  refusedComparison(f.compare(f.base, f.base), 'manager2_invalid_comparison');
  refusedComparison(f.compare('0'.repeat(40)), 'manager2_invalid_comparison');
  for (const name of ASSETS) {
    const data = JSON.parse(f.wire);
    data.assets[name] = digest('changed');
    fs.writeFileSync(f.after, JSON.stringify(data) + '\n');
    refusedComparison(f.compare(), 'manager2_selected_assets_changed');
  }
});

test('compare rejects incomplete, duplicate or malformed evidence without echoing contents', t => {
  const f = snapshots(t);
  const data = JSON.parse(f.wire);
  const hash = data.assets['admin.css'];
  for (const invalid of [
    'private-data', f.wire.replace('{','{"ui":"private-data",'), 'private-data'.repeat(500),
    {...data, ui:['bundled']}, {...data, ui_source:f.next}, {...data, assets:[]},
    {...data, assets:{...data.assets, other:hash}},
    {...data, assets:{...data.assets, 'admin.css':undefined}},
    {...data, assets:{...data.assets, 'admin.css':[hash]}},
    {...data, assets:{...data.assets, 'admin.css':hash.toUpperCase()}},
  ]) {
    fs.writeFileSync(f.after, typeof invalid === 'string' ? invalid : JSON.stringify(invalid) + '\n');
    refusedComparison(f.compare(), 'manager2_invalid_snapshot');
  }
});

test('compare verifies UI manifest identity and detects a switch to identical bundled bytes', t => {
  const f = snapshots(t, true);
  assert.equal(f.compare().status, 0);
  const data = JSON.parse(f.wire);
  for (const delta of [{ui_base:f.next}, {ui_source:f.next}, {style:f.version},
    {assets:{...data.assets, 'admin.css':digest('changed')}}]) {
    fs.writeFileSync(f.after, JSON.stringify({...data,...delta}) + '\n');
    refusedComparison(f.compare(), 'manager2_invalid_snapshot');
  }
  delete data.ui_base;
  delete data.ui_source;
  data.ui = 'bundled';
  fs.writeFileSync(f.after, JSON.stringify(data) + '\n');
  refusedComparison(f.compare(), 'manager2_selection_changed');
});

test('compare binds style content and detects a changed contract with unchanged CSS', t => {
  const f = snapshots(t);
  const data = JSON.parse(f.wire);
  const style = data.assets['manager2.css'] + '-' + digest('contract');
  const write = (file, application_sha, style) =>
    fs.writeFileSync(file, JSON.stringify({...data, application_sha, style}) + '\n');
  write(f.before, f.base, style);
  write(f.after, f.next, style);
  assert.equal(f.compare().status, 0);
  write(f.after, f.next, style.slice(0,65) + digest('new contract'));
  refusedComparison(f.compare(), 'manager2_selection_changed');
  write(f.after, f.next, digest('different css') + style.slice(64));
  refusedComparison(f.compare(), 'manager2_invalid_snapshot');
});

test('compare accepts the sorted packager manifest and catches a repack of the same assets', t => {
  const f = snapshots(t, true);
  const data = JSON.parse(f.wire);
  const manifest = {assets:data.assets, base:data.ui_base, schema:'anytour.manager2-ui.v1', source:data.ui_source};
  data.ui = digest(JSON.stringify(manifest) + '\n') + '-' + digest(manifest.base);
  fs.writeFileSync(f.after, JSON.stringify(data) + '\n');
  refusedComparison(f.compare(), 'manager2_selection_changed');
  data.application_sha = f.base;
  fs.writeFileSync(f.before, JSON.stringify(data) + '\n');
  assert.equal(f.compare().status, 0);
});
