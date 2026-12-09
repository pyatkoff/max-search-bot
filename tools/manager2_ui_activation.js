#!/usr/bin/env node
'use strict';

const fs = require('node:fs');
const path = require('node:path');
const {createHash} = require('node:crypto');
const {VERSION, OPERATION, readFile, privateDirectory, requireThat, currentVersion,
  checkApplication, syncPath, transact} = require('./catalogue_release_transaction');

const ASSETS = ['admin.css', 'manager2.css', 'manager2.js', 'reply-editor.js', 'request-profile-panel.js'];
const SHA = /^[a-f0-9]{40}$/;
const DIGEST = /^[a-f0-9]{64}$/;
const CONTRACT = 'manager2-ui-operation-v1';
const digest = value => createHash('sha256').update(value).digest('hex');

function packageFiles(directory, approved, application) {
  privateDirectory(directory);
  const names = ['manifest.json', ...ASSETS];
  requireThat(fs.readdirSync(directory).sort().join('\n') === names.sort().join('\n'),
    'manager2_package_members_changed');
  const wire = readFile(path.join(directory, 'manifest.json'), 8192);
  requireThat(digest(wire) === approved, 'manager2_package_digest_changed');
  const manifest = JSON.parse(wire);
  requireThat(manifest?.schema === 'anytour.manager2-ui.v1' &&
    manifest.base === application && SHA.test(manifest.source) && manifest.source !== application &&
    manifest.assets && Object.keys(manifest.assets).sort().join('\n') === ASSETS.join('\n'),
  'manager2_package_contract_changed');
  const files = new Map([['manifest.json', wire]]);
  for (const name of ASSETS) {
    const data = readFile(path.join(directory, name), 1024 * 1024);
    requireThat(data.length > 0 && digest(data) === manifest.assets[name], 'manager2_asset_digest_changed');
    files.set(name, data);
  }
  return files;
}

function verifyVersion(releases, version, application) {
  if (version === 'bundled') return;
  requireThat(VERSION.test(version) && version.endsWith('-' + digest(application)),
    'manager2_version_requires_core');
  packageFiles(path.join(releases, version), version.slice(0, 64), application);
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

function run(args) {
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
      requireThat(prior?.state === 'activated' && prior.request.application === application &&
        VERSION.test(prior.to) && (actual === prior.to || (pending && actual === prior.from)),
      'invalid_manager2_activation_receipt');
      verifyVersion(releases, prior.from, application);
      return {contract:CONTRACT, request, from:prior.to, to:prior.from, state:'rolled_back'};
    }

    requireThat(!fs.lstatSync(path.join(lockRoot, 'current'), {throwIfNoEntry:false}) &&
      !fs.lstatSync(path.join(lockRoot, 'pending.json'), {throwIfNoEntry:false}), 'manager2_css_selected');
    const version = approved + '-' + digest(application);
    requireThat(previous !== version && (actual === previous || (pending && actual === version)),
      'manager2_ui_selection_changed');
    verifyVersion(releases, previous, application);
    const files = packageFiles(directory, approved, application);
    if (!fs.lstatSync(path.join(releases, version), {throwIfNoEntry:false})) {
      requireThat(!pending, 'manager2_ui_version_missing');
      storeVersion(releases, version, files);
    }
    verifyVersion(releases, version, application);
    return {contract:CONTRACT, request, from:previous, to:version, state:'activated'};
  });
}

if (require.main === module) {
  try {
    process.stdout.write(JSON.stringify(run(process.argv.slice(2))) + '\n');
  } catch (error) {
    process.stderr.write((error.code || error.message) + '\n');
    process.exitCode = 1;
  }
}
