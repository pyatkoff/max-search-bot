'use strict';

const assert = require('node:assert/strict');
const {verifyReport} = require('../tools/verify_manager3_browser_report');

function fixture(browser) {
  const specs = [];
  function add(title, attachments = []) {
    const run = {status: 'passed', retry: 0, attachments};
    specs.push({title, tests: [{projectName: browser, expectedStatus: 'passed', status: 'expected', results: [run]}]});
  }
  for (const size of ['390x844', '390x420', '390x520', '430x932', '768x900', '1440x900']) {
    const [width, height] = size.split('x').map(Number);
    // Only the envelope and dimensions are read by the report checker.
    const image = Buffer.from('89504e470d0a1a0a0000000d4948445200000000000000000000000049454e44ae426082', 'hex');
    image.writeUInt32BE(width, 16);
    image.writeUInt32BE(height, 20);
    for (const theme of ['light', 'dark']) {
      add('Manager3 closed visual foundation ' + size + ' ' + theme, ['list', 'dialogue', 'ideas'].map(screen => ({
        name: ['manager3', screen, size, theme].join('-'), contentType: 'image/png', body: image.toString('base64')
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
    ...[0, 13].map(index => (p, r) => {
      for (const report of [p, r]) report.suites[0].specs.splice(index, 1);
      r.stats.expected--;
    })
  ]) {
    const {plan: p, result: r} = fixture(browser);
    const test = r.suites[0].specs[0].tests[0];
    mutate(p, r, test, test.results[0]);
    assert.throws(() => verifyReport(p, r, browser), String(mutate));
    count++;
  }
}
console.log('Manager3 browser reports:', count, 'checks passed');
