'use strict';

const assert = require('node:assert/strict');
const {verifyReport} = require('../tools/verify_manager3_browser_report');

const {crc32, deflateSync} = require('node:zlib');

function chunk(type, data) {
  const bytes = Buffer.alloc(12 + data.length);
  bytes.writeUInt32BE(data.length);
  bytes.write(type, 4);
  data.copy(bytes, 8);
  bytes.writeUInt32BE(crc32(bytes.subarray(4, -4)), bytes.length - 4);
  return bytes;
}

function image(width, height, channels, change = data => data) {
  const header = Buffer.from('89504e470d0a1a0a', 'hex');
  const info = Buffer.alloc(13);
  info.writeUInt32BE(width);
  info.writeUInt32BE(height, 4);
  info[8] = 8;
  info[9] = channels === 3 ? 2 : 6;
  const pixels = change(Buffer.alloc((1 + width * channels) * height));
  const parts = [header, chunk('IHDR', info)];
  if (pixels) {
    const stream = deflateSync(pixels, {level: 1});
    parts.push(chunk('IDAT', stream.subarray(0, 4)), chunk('IDAT', stream.subarray(4)));
  }
  return Buffer.concat([...parts, chunk('IEND', Buffer.alloc(0))]);
}

function fixture(browser) {
  const specs = [];
  function add(title, attachments = []) {
    const run = {status: 'passed', retry: 0, attachments};
    specs.push({title, tests: [{projectName: browser, expectedStatus: 'passed', status: 'expected', results: [run]}]});
  }
  for (const size of ['390x844', '390x420', '390x520', '430x932', '768x900', '1440x900']) {
    const [width, height] = size.split('x').map(Number);
    const body = image(width, height, browser === 'webkit' ? 4 : 3).toString('base64');
    for (const theme of ['light', 'dark']) {
      add('Manager3 closed visual foundation ' + size + ' ' + theme, ['list', 'dialogue', 'ideas'].map(screen => ({
        name: ['manager3', screen, size, theme].join('-'), contentType: 'image/png', body
      })));
    }
  }
  for (const width of [390, 1160]) add('Manager3 smart feed keeps server order without per-row status labels at ' + width);
  const result = {
    config: {forbidOnly: true, workers: 1, projects: [{name: browser, retries: 0}]},
    errors: [], stats: {expected: specs.length, unexpected: 0, flaky: 0, skipped: 0},
    suites: [{file: 'tests/visual/manager3-shell.spec.js', specs}]
  };
  const plan = structuredClone(result);
  for (const spec of plan.suites[0].specs) spec.tests[0].results = [];
  return {plan, result};
}

let count = 0;
for (const browser of ['webkit', 'chromium']) {
  const {plan, result} = fixture(browser);
  assert.equal(verifyReport(plan, result, browser), 14);
  count++;
  for (const mutate of [
    p => p.config.forbidOnly = false,
    p => p.config.projects[0].retries = 1,
    p => p.suites[0].specs[0].tests[0].results.push({}),
    (p, r) => r.suites[0].file = 'tests/visual/other.spec.js',
    (p, r) => r.suites[0].specs[0].title = 'changed',
    (p, r) => r.suites[0].specs.pop(),
    (p, r) => r.suites[0].specs.push(r.suites[0].specs[0]),
    (p, r) => r.stats.skipped++,
    (p, r) => r.stats.expected = 0,
    (p, r) => r.errors.push({message: 'runner error'}),
    (p, r, test) => test.projectName = 'firefox',
    (p, r, test) => test.expectedStatus = 'skipped',
    (p, r, test) => test.status = 'flaky',
    (p, r, test) => test.results.push(test.results[0]),
    (p, r, test, run) => run.retry++,
    (p, r, test, run) => run.status = 'failed',
    (p, r, test, run) => run.attachments.pop(),
    (p, r, test, run) => run.attachments.reverse(),
    (p, r, test, run) => run.attachments[0].body = 'broken',
    (p, r, test, run) => run.attachments[0].body = r.suites[0].specs[2].tests[0].results[0].attachments[0].body,
    ...[() => null, b => b.subarray(1), b => Buffer.concat([b, Buffer.alloc(1)]),
      b => { b[0] = 5; return b; }].map(change => (p, r, test, run) => {
      run.attachments[0].body = image(390, 844, 3, change).toString('base64');
    }),
    (p, r, test, run) => {
      const bytes = Buffer.from(run.attachments[0].body, 'base64');
      bytes[29] ^= 1; // IHDR checksum only, with intact pixels.
      run.attachments[0].body = bytes.toString('base64');
    },
    ...[0, 13].map(index => (p, r) => {
      for (const report of [p, r]) report.suites[0].specs.splice(index, 1);
      r.stats.expected--;
    })
  ]) {
    const p = structuredClone(plan), r = structuredClone(result);
    const test = r.suites[0].specs[0].tests[0];
    mutate(p, r, test, test.results[0]);
    assert.throws(() => verifyReport(p, r, browser), String(mutate));
    count++;
  }
}
console.log('Manager3 browser reports:', count, 'checks passed');
