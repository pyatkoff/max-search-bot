'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const {BASE, verifyFailure, proveForward} = require('../tools/telegram_health_1894_forward');

const step = (name, conclusion) => ({name, conclusion, status:'completed'});
const job = (id, run_id, name, conclusion, steps) => ({
  id, run_id, name, conclusion, steps, status:'completed', run_attempt:1, head_sha:BASE,
});
const health = [job(146775468001, 47861206845, 'inspect', 'failure', [
  step('Wait for exact active-server SHA', 'success'),
  step('Inspect Telegram webhook and exercise real controller smoke', 'failure'),
  step('Inspect dedicated archive status and protected entry points without writes', 'skipped'),
])];
const closer = [
  job(146775469961, 47861206814, 'release-slot', 'failure', [
    step('Prepare the exact release proof before terminal publication', 'failure'),
    step('Bind the terminal candidate to the original closer run — ', 'skipped'),
    step('Release only the admitted publisher after all original mandatory gates', 'skipped'),
  ]),
  job(146775472048, 47861206814, 'configure', 'skipped', []),
  job(146775571126, 47861206814, 'release-slot-recovery', 'skipped', []),
];
const status = '2026-12-07T16:01:38Z Active server SHA verified: ' + BASE + '\r\n'
  + '2026-12-07T16:01:41Z             "pending_update_count": 1,\r\n';
const terminal = '2026-12-07T16:01:55Z release_slot=held reason=required_gate_failed\n';

test('matches only the original read-only backlog failure', () => {
  verifyFailure(health, closer, Buffer.from(status), Buffer.from(terminal));
  assert.throws(() => verifyFailure(health, closer, status.replace('": 1,','": 2,'), terminal), /failure_reason_changed/);
  assert.throws(() => verifyFailure(health, closer, status + status, terminal), /failure_reason_changed/);
  assert.throws(() => verifyFailure(health, closer, status.replace(BASE, 'a'.repeat(40)), terminal), /failure_reason_changed/);
  assert.throws(() => verifyFailure(health, closer, status, terminal.replace('required_gate_failed','write_unknown')), /failure_reason_changed/);
});

test('a possible write or a second attempt prevents recovery', () => {
  const changed = structuredClone(closer);
  changed[0].steps[2].conclusion = 'failure';
  assert.throws(() => verifyFailure(health, changed, status, terminal), /step_changed/);
  changed[0].steps[2].conclusion = 'skipped';
  changed[0].run_attempt = 2;
  assert.throws(() => verifyFailure(health, changed, status, terminal), /failure_changed/);
  assert.throws(() => verifyFailure(health, closer, status + '2026-12-07T16:01:42Z TELEGRAM START SMOKE: OK\n', terminal),
    /failure_reason_changed/);
});

test('a manual or forced installation is refused before reading GitHub', async () => {
  const api = () => { throw new Error('an unexpected API request was made'); };
  await assert.rejects(proveForward({api,head:'a'.repeat(40),phase:'installation'}), /install_event/);
  await assert.rejects(proveForward({api,head:'a'.repeat(40),phase:'installation',source:'b'.repeat(40),runId:1,
    event:{repository:{full_name:'pyatkoff/max-search-bot'}, sender:{id:226193297}, ref:'refs/heads/main',
      before:BASE, after:'b'.repeat(40), head_commit:{id:'b'.repeat(40)}, forced:true}}), /install_event/);
});

test('the sync checks the recovered checkout under the existing lock before fetch', () => {
  const workflow = fs.readFileSync(path.join(__dirname, '../.github/workflows/deploy.yml'), 'utf8');
  const pin = workflow.indexOf('test "$PREVIOUS_MAIN_SHA" = ' + BASE);
  const remote = workflow.indexOf('cat <<\'PR1894_CHECKOUT\'');
  const guard = workflow.indexOf('if [[ "$(git rev-parse HEAD)" != ' + BASE, remote);
  const lock = workflow.indexOf('cat tools/deploy_monitor_lock.sh', pin);
  const fetch = workflow.indexOf("git fetch '$remote_bundle'", guard);
  assert.ok(pin >= 0 && lock > pin && remote > lock && guard > remote && fetch > guard);
});

test('the button journal reports started provider writes and stops on an uncertain response', () => {
  const php = fs.readFileSync(path.join(__dirname, '../tools/anytour_existing_post_batch.php'), 'utf8');
  const row = php.split('function publisherHotelButtonWaveExecuteRow(')[1]
    .split('function applyPublisherHotelButtonWave(')[0];
  assert.match(row, /\$base = \[[\s\S]*?'operation'=>\$key\];/);
  assert.match(row, /'provider_write_attempts'=>1,'publication_id'=>\$saved/);
  assert.match(row, /'provider_write_attempts'=>\$attempts\]/);
  const wave = php.split('function applyPublisherHotelButtonWave(')[1];
  assert.ok(wave.includes("if (!$result['ok'] && $result['provider_write_attempts'] > 0) break;"));
});
