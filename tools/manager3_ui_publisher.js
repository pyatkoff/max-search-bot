'use strict';

// Offline comparison only. No lease, network, checkout, switch or terminal write.
// For a first v3 from the installed base and an ordinary two-parent merge.
// The existing publisher must supply independent trusted pins and fresh reads.
// This does not authenticate admission, PRICE, deployed state or CI.
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {binding, recordState} = require('./release_slot_close');

function checkObservation(pin, observation) {
  if (observation?.admitted !== true || observation.main !== pin.merge || observation.installed !== pin.base)
    throw new Error('stale Manager3 publisher context');
  checkBinding(pin, observation.pr, observation.record);
}

function checkBinding(pin, pr, record) {
  const slot = binding(pr, pin.merge);
  if (!slot || slot.pr !== pin.pr || slot.head_sha !== pin.source || slot.owner_id !== pin.owner_id
      || slot.comment_id !== pin.comment_id || slot.updated_at !== pin.updated_at
      || recordState(record, slot) !== 'active')
    throw new Error('changed Manager3 publisher');
  // The slot parser already validated the four scalar fields. For this read
  // also reject duplicate keys (JSON.parse keeps only the last) or other markers.
  const wire = pr.body.match(/<!-- release-slot-close:v1 (\{[^\r\n]*\}) -->/)[1];
  if (pr.body.match(/<!--\s*release-slot-close:/g)?.length !== 1
      || wire.replace(/\s/g, '') !== JSON.stringify(JSON.parse(wire)))
    throw new Error('ambiguous Manager3 publisher binding');
}

function checkSource(repo, output, pin, {bundled = false} = {}) {
  const {base, source, merge, version} = pin;
  const options = {encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'pipe'],
    env: {PATH: process.env.PATH, GIT_ALLOW_PROTOCOL: '', GIT_NO_LAZY_FETCH: '1', GIT_OPTIONAL_LOCKS: '0'}};
  const git = (...args) => execFileSync('git', ['--no-replace-objects', '-C', repo, ...args], options).trim();
  // A merged PR and busy slot do not establish that the reviewed tree was merged cleanly.
  if (git('show', '-s', '--no-notes', '--format=%P %T', merge) !==
      [base, source, git('rev-parse', source + '^{tree}')].join(' '))
    throw new Error('unexpected Manager3 merge');
  let receipt;
  try {
    receipt = JSON.parse(execFileSync('python3', ['-B', path.join(__dirname, 'manager3_ui_package.py'),
      'verify', '--interface', '--repository', repo, '--base', base, '--source', source, '--output', output,
      ...(bundled ? ['--bundled-digests'] : [])], options));
  } catch {
    throw new Error('unverified Manager3 package');
  }
  if (receipt.base !== base || receipt.source !== source || receipt.version !== version)
    throw new Error('changed Manager3 receipt');
  if (bundled) return receipt.bundled;
}

async function checkPublisher(repo, output, expected, readFresh, verifyReadback) {
  // Keep the original tuple stable even if a later read updates the caller's context.
  const {pr, merge, base, source, version, comment_id, owner_id, updated_at} = expected;
  if (![merge, base, source].every(value => typeof value === 'string' && /^[a-f0-9]{40}$/.test(value)))
    throw new Error('invalid Manager3 publisher SHA');
  const pin = Object.freeze({pr, merge, base, source, version, comment_id, owner_id, updated_at});
  checkObservation(pin, await readFresh());
  checkSource(repo, output, pin);
  if (verifyReadback) await verifyReadback();
  checkObservation(pin, await readFresh());
  return pin;
}

module.exports = {checkPublisher, checkBinding, checkSource};
