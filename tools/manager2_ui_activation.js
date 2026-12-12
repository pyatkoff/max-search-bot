#!/usr/bin/env node
'use strict';

const fs = require('node:fs');
const path = require('node:path');
const {createHash} = require('node:crypto');
const {execFileSync} = require('node:child_process');
const {VERSION, OPERATION, readFile, privateDirectory, requireThat, currentVersion,
  checkApplication, syncPath, withLock, transact} = require('./catalogue_release_transaction');

const ASSETS = ['admin.css', 'manager2.css', 'manager2.js', 'reply-editor.js', 'request-profile-panel.js'];
const SHA = /^[a-f0-9]{40}$/;
const DIGEST = /^[a-f0-9]{64}$/;
const CONTRACT = 'manager2-ui-operation-v1';
const digest = value => createHash('sha256').update(value).digest('hex');

function packageFiles(directory, approved) {
  privateDirectory(directory);
  const names = ['manifest.json', ...ASSETS];
  requireThat(fs.readdirSync(directory).sort().join('\n') === names.sort().join('\n'),
    'manager2_package_members_changed');
  const wire = readFile(path.join(directory, 'manifest.json'), 8192);
  requireThat(digest(wire) === approved, 'manager2_package_digest_changed');
  const manifest = JSON.parse(wire);
  requireThat(manifest?.schema === 'anytour.manager2-ui.v1' &&
    SHA.test(manifest.base) && SHA.test(manifest.source) && manifest.source !== manifest.base &&
    manifest.assets && Object.keys(manifest.assets).join('\n') === ASSETS.join('\n'),
  'manager2_package_contract_changed');
  const files = new Map([['manifest.json', wire]]);
  for (const name of ASSETS) {
    const data = readFile(path.join(directory, name), 1024 * 1024);
    requireThat(data.length > 0 && digest(data) === manifest.assets[name], 'manager2_asset_digest_changed');
    files.set(name, data);
  }
  return {files, manifest};
}

function verifyVersion(releases, version) {
  requireThat(VERSION.test(version), 'manager2_version_requires_core');
  const {manifest} = packageFiles(path.join(releases, version), version.slice(0, 64));
  requireThat(version.endsWith('-' + digest(manifest.base)), 'manager2_version_requires_core');
  return manifest;
}

function storeVersion(releases, version, files) {
  const temp = fs.mkdtempSync(path.join(releases, '.staged-ui-'));
  try {
    for (const [file, bytes] of files) {
      const target = path.join(temp, file);
      fs.writeFileSync(target, bytes, {flag: 'wx', mode: 0o600});
      syncPath(target);
    }
    syncPath(temp);
    fs.renameSync(temp, path.join(releases, version));
    syncPath(releases);
  } finally {
    fs.rmSync(temp, {recursive: true, force: true});
  }
}

function verifyCompatible(app, candidate, releases, version) {
  if (version === 'bundled') return;
  const manifest = verifyVersion(releases, version);
  if (manifest.base === candidate) return;
  const env = Object.fromEntries(Object.entries(process.env).filter(([key]) => !key.startsWith('GIT_')));
  const git = (...args) => execFileSync('git', ['-C', app, ...args],
    {env, timeout:10000, maxBuffer:4 * 1024 * 1024, stdio:['ignore','pipe','pipe']});
  // Absorbing the deployed bytes into a normally checked CORE package is always possible.
  if (ASSETS.every(file => digest(git('show', candidate + ':manager2/assets/' + file)) === manifest.assets[file])) {
    return;
  }
  // Serve an independent overlay across unrelated updates only if its shared runtime contract is unchanged.
  const changed = git('diff', '--name-only', '-z', manifest.base, candidate, '--',
    'manager', 'manager2', 'services', 'migrations', 'ai', 'config.php').toString('utf8')
    .split('\0').filter(file => file && file !== 'manager2/README.md');
  requireThat(changed.length === 0, 'manager2_ui_incompatible_core');
}

function coreCompatible(app, candidate) {
  requireThat(path.isAbsolute(app) && fs.realpathSync(app) === app &&
    SHA.test(candidate), 'invalid_manager2_core_candidate');
  const releases = path.join(path.dirname(app), 'max-search-bot-private-logs', 'manager2-ui-releases');
  if (!fs.lstatSync(releases, {throwIfNoEntry:false})) return {state:'bundled'};
  privateDirectory(releases);
  requireThat(!fs.lstatSync(path.join(releases, 'pending.json'), {throwIfNoEntry:false}),
    'manager2_ui_release_pending');
  const version = currentVersion(releases);
  if (version === 'bundled') return {state:'bundled'};
  verifyCompatible(app, candidate, releases, version);
  return {state:'compatible', version};
}

// Local evidence only. Deploy must still run its compatibility guards under
// the exclusive lock. Never fall back to bundled files on an invalid pointer.
function inspect(app, expected) {
  requireThat(path.isAbsolute(app) && fs.realpathSync(app) === app && SHA.test(expected),
    'invalid_manager2_inspection');
  const root = path.join(path.dirname(app), 'max-search-bot-private-logs');
  const styles = path.join(root, 'manager2-style-releases');
  const releases = path.join(root, 'manager2-ui-releases');
  privateDirectory(root);
  function selection() {
    checkApplication(app, expected);
    if (fs.lstatSync(releases, {throwIfNoEntry:false})) privateDirectory(releases);
    for (const dir of [styles, releases]) {
      requireThat(!fs.lstatSync(path.join(dir, 'pending.json'), {throwIfNoEntry:false}),
        'manager2_release_pending');
    }
    const ui = currentVersion(releases);
    const style = currentVersion(styles);
    requireThat(ui === 'bundled' || style === 'bundled', 'manager2_conflicting_releases');
    return {ui, style};
  }
  return withLock(styles, () => {
    const {ui, style} = selection();
    const assets = {};
    const snapshot = {application_sha:expected, ui, style, assets};
    if (ui !== 'bundled') {
      const manifest = verifyVersion(releases, ui);
      // The PHP reader has a bounded JSON depth. Only report a plain manifest
      // from the packager, including its exact encoding and trailing newline.
      requireThat(Object.keys(manifest).sort().join(',') === 'assets,base,schema,source' &&
        typeof manifest.source === 'string' && typeof manifest.base === 'string' &&
        digest(JSON.stringify(manifest) + '\n') === ui.slice(0, 64), 'manager2_manifest_unreadable');
      snapshot.ui_base = manifest.base;
      snapshot.ui_source = manifest.source;
      for (const name of ASSETS) assets[name] = manifest.assets[name];
    } else {
      const bundled = path.join(app, 'manager2/assets');
      requireThat(fs.realpathSync(bundled) === bundled, 'invalid_manager2_asset_directory');
      for (const name of ASSETS) {
        if (name === 'manager2.css' && style !== 'bundled') {
          const dir = path.join(styles, style);
          privateDirectory(dir);
          const css = readFile(path.join(dir, 'style.css'), 131072);
          const hash = digest(css);
          requireThat(css.length && hash === style.slice(0, 64), 'manager2_style_digest_mismatch');
          assets[name] = hash;
        } else {
          const bytes = readFile(path.join(bundled, name), 1024 * 1024);
          requireThat(bytes.length, 'empty_manager2_asset');
          assets[name] = digest(bytes);
        }
      }
    }
    const after = selection();
    requireThat(after.ui === ui && after.style === style, 'manager2_selection_changed');
    return snapshot;
  }, {readOnly:true});
}

function run(args) {
  if (args[0] === 'inspect' && args.length === 3) return inspect(args[1], args[2]);
  if (args[0] === 'core-compatible' && args.length === 3) return coreCompatible(args[1], args[2]);
  const [action, app, application, previous, directory, approved, activateOperation] = args;
  const activate = action === 'activate';
  const operation = activate ? activateOperation : directory;
  requireThat((activate && args.length === 7) || (action === 'rollback' && args.length === 5),
    'usage: activate APP APP_SHA PREVIOUS PACKAGE_DIR APPROVED_SHA OPERATION | rollback APP APP_SHA ACTIVATION OPERATION');
  requireThat(path.isAbsolute(app) && fs.realpathSync(app) === app &&
    SHA.test(application) && OPERATION.test(operation), 'invalid_manager2_activation');
  requireThat(activate ? (previous === 'bundled' || VERSION.test(previous)) && DIGEST.test(approved) &&
    path.isAbsolute(directory) && fs.realpathSync(directory) === directory
    : OPERATION.test(previous) && previous !== operation, 'invalid_manager2_activation');
  const privateRoot = path.join(path.dirname(app), 'max-search-bot-private-logs');
  privateDirectory(privateRoot);
  const releases = path.join(privateRoot, 'manager2-ui-releases');
  const lockRoot = path.join(privateRoot, 'manager2-style-releases');
  // The CORE installer creates this lock before the activation command is made available.
  requireThat(fs.lstatSync(path.join(lockRoot, 'operation.lock'), {throwIfNoEntry:false})?.isFile(),
    'manager2_release_lock_unavailable');
  fs.mkdirSync(releases, {recursive:true, mode:0o700});
  const request = activate ? {action, application, operation, previous, approved}
    : {action, application, operation, activation:previous};
  return transact({releases, lockRoot, contract:CONTRACT, request}, (pending, prior) => {
    checkApplication(app, application);
    const actual = currentVersion(releases);
    if (!activate) {
      requireThat(prior?.state === 'activated' && prior.request?.operation === previous &&
        VERSION.test(prior.to) && (actual === prior.to || (pending && actual === prior.from)),
      'invalid_manager2_activation_receipt');
      requireThat(verifyVersion(releases, prior.to).base === prior.request.application,
        'invalid_manager2_activation_receipt');
      verifyCompatible(app, application, releases, prior.from);
      return {contract:CONTRACT, request, from:prior.to, to:prior.from, state:'rolled_back'};
    }

    requireThat(!fs.lstatSync(path.join(lockRoot, 'current'), {throwIfNoEntry:false}) &&
      !fs.lstatSync(path.join(lockRoot, 'pending.json'), {throwIfNoEntry:false}), 'manager2_css_selected');
    const version = approved + '-' + digest(application);
    requireThat(previous !== version && (actual === previous || (pending && actual === version)),
      'manager2_ui_selection_changed');
    verifyCompatible(app, application, releases, previous);
    const {files, manifest} = packageFiles(directory, approved);
    requireThat(manifest.base === application, 'manager2_package_contract_changed');
    if (!fs.lstatSync(path.join(releases, version), {throwIfNoEntry:false})) {
      requireThat(!pending, 'manager2_ui_version_missing');
      storeVersion(releases, version, files);
    }
    verifyVersion(releases, version);
    return {contract:CONTRACT, request, from:previous, to:version, state:'activated'};
  });
}

if (require.main === module) {
  try {
    process.stdout.write(JSON.stringify(run(process.argv.slice(2))) + '\n');
  } catch (error) {
    // Inspection output may be shared. Do not expose raw JSON or local paths.
    const reason = error.code || error.message;
    const redact = process.argv[2] === 'inspect' && !/^(?:manager2|catalogue|invalid_manager2)_[a-z_]+$/.test(reason);
    process.stderr.write((redact ? 'manager2_inspection_failed' : reason) + '\n');
    process.exitCode = 1;
  }
}
