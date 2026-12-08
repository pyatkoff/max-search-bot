'use strict';

// Linux staging: exercise the real catalogue transaction in a fresh directory.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const {withLock, currentVersion, transact} = require('../tools/catalogue_release_transaction');

const contract = 'release-isolation-staging';
const version = 'a'.repeat(64) + '-' + 'b'.repeat(64);
const activate = {action: 'activate', operation: 'stage-activate-01', previous: 'bundled'};
const rollback = {action: 'rollback', operation: 'stage-rollback-01', activation: activate.operation};

function execute(root, request) {
  const releases = path.join(root, 'catalogue');
  return transact({releases, contract, request}, (pending, prior) => {
    const actual = currentVersion(releases);
    if (request.action === 'rollback') {
      assert.equal(prior.request.operation, request.activation);
      assert.equal(actual, version);
      return {contract, request, from: version, to: 'bundled'};
    }
    assert.ok(actual === 'bundled' || (pending && actual === version));
    return {contract, request, from: 'bundled', to: version};
  });
}

if (process.argv[2] === '--crash-child') {
  const [root] = process.argv.slice(3);
  assert.equal(path.dirname(root), os.tmpdir());
  assert.match(path.basename(root), /^anytour-isolation-/);
  const receipts = path.join(root, 'catalogue', 'operations', activate.operation + '.json');
  const link = fs.linkSync;
  // Kill at the real receipt publication edge, after the real pointer switch.
  fs.linkSync = (from, to) => {
    if (to === receipts) {
      assert.equal(currentVersion(path.join(root, 'catalogue')), version);
      assert.equal(fs.existsSync(path.join(root, 'catalogue', 'pending.json')), true);
      process.kill(process.pid, 'SIGKILL');
    }
    return link(from, to);
  };
  execute(root, activate);
  throw new Error('kill point was not reached');
}

const root = fs.mkdtempSync(path.join(os.tmpdir(), 'anytour-isolation-'));
try {
  const releases = path.join(root, 'catalogue');
  const other = path.join(root, 'other');
  fs.mkdirSync(releases, {mode: 0o700});
  fs.mkdirSync(other, {mode: 0o700});
  fs.mkdirSync(path.join(releases, version), {mode: 0o700});
  fs.mkdirSync(path.join(other, version), {mode: 0o700});
  fs.symlinkSync(path.join(other, version), path.join(other, 'current'));
  withLock(releases, () => {
    const lock = path.join(releases, 'operation.lock');
    const blocked = spawnSync('flock', ['-n', '-E', '75', lock, 'true']);
    assert.equal(blocked.status, 75);
  });

  const worker = spawnSync(process.execPath, [__filename, '--crash-child', root], {timeout: 10000});
  assert.equal(worker.error, undefined);
  assert.equal(worker.signal, 'SIGKILL', worker.stderr.toString());

  const pointer = path.join(releases, 'current');
  const pending = path.join(releases, 'pending.json');
  const receipts = path.join(releases, 'operations', activate.operation + '.json');
  assert.equal(currentVersion(releases), version);
  assert.equal(fs.existsSync(pending), true);
  assert.equal(fs.existsSync(receipts), false);
  assert.throws(() => execute(root, {...activate, operation: 'stage-competing-01'}), /catalogue_release_pending/);

  const pointerBefore = fs.lstatSync(pointer);
  const recovered = execute(root, activate);
  assert.equal(recovered.to, version);
  assert.deepEqual(JSON.parse(fs.readFileSync(receipts, 'utf8')), recovered);
  assert.equal(fs.existsSync(pending), false);
  const pointerAfter = fs.lstatSync(pointer);
  assert.equal(pointerAfter.ino, pointerBefore.ino);
  assert.equal(pointerAfter.ctimeMs, pointerBefore.ctimeMs);
  assert.deepEqual(execute(root, activate), recovered);

  const restored = execute(root, rollback);
  assert.equal(restored.to, 'bundled');
  assert.equal(currentVersion(releases), 'bundled');
  assert.equal(currentVersion(other), version);
  assert.deepEqual(execute(root, rollback), restored);
  assert.throws(() => execute(root, {...rollback, operation: 'stage-rollback-02'}),
    /catalogue_activation_already_rolled_back/);
  console.log('PASS real flock, SIGKILL after pointer switch, exact receipt recovery, isolated rollback');
} finally {
  fs.rmSync(root, {recursive: true, force: true});
}
