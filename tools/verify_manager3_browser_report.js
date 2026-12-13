#!/usr/bin/env node
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const {collectCases} = require('./manager2_visual_inventory');
const {exactCases} = require('./manager2_visual_reuse');

const specFile = 'tests/visual/manager3-shell.spec.js';
const sizes = ['390x844', '390x420', '390x520', '430x932', '768x900', '1440x900'];

function checkCapture(attachment, name, size) {
  assert.equal(attachment.name, name);
  assert.equal(attachment.contentType, 'image/png');
  // Playwright embeds testInfo.attach({body}) in the JSON report itself.
  const bytes = Buffer.from(attachment.body, 'base64');
  assert.equal(bytes.toString('base64'), attachment.body);
  assert.equal(bytes.subarray(0, 16).toString('hex'), '89504e470d0a1a0a0000000d49484452');
  assert.equal(bytes.subarray(-12).toString('hex'), '0000000049454e44ae426082');
  assert.equal(bytes.readUInt32BE(16) + 'x' + bytes.readUInt32BE(20), size);
}

function verifyReport(plan, result, browser) {
  assert.ok(['chromium', 'webkit'].includes(browser));
  const options = {browser, expectedFiles: [specFile]};
  const expected = collectCases(plan, {...options, listing: true});
  const actual = collectCases(result, options);
  exactCases(actual, expected, 'Manager3');
  // A filtered listing and run can agree while missing the inbox entirely.
  const titles = new Set(expected.map(c => c.title.at(-1)));
  for (const width of [390, 1160]) {
    assert.ok(titles.has('Manager3 smart feed keeps server order without per-row status labels at ' + width));
  }
  for (const report of [plan, result]) {
    assert.equal(report.config.workers, 1);
    assert.equal(report.config.forbidOnly, true);
    assert.deepEqual(report.errors, []);
    const projects = report.config.projects.filter(p => p.name === browser);
    assert.equal(projects.length, 1);
    assert.equal(projects[0].retries, 0);
  }
  const {stats} = result;
  assert.deepEqual([stats.expected, stats.skipped, stats.unexpected, stats.flaky], [expected.length, 0, 0, 0]);
  const captures = new Map();
  for (const size of sizes) for (const theme of ['light', 'dark']) {
    captures.set('Manager3 closed visual foundation ' + size + ' ' + theme, {size, theme});
  }
  function visit(suite, listing) {
    for (const spec of suite.specs || []) for (const test of spec.tests) {
      assert.equal(test.results.length, listing ? 0 : 1);
      if (listing) continue;
      const [run] = test.results;
      assert.equal(run.retry, 0);
      const capture = captures.get(spec.title);
      if (!capture) continue;
      const images = run.attachments.filter(a => a.contentType === 'image/png');
      assert.equal(images.length, 3);
      for (const [i, screen] of ['list', 'dialogue', 'ideas'].entries()) {
        checkCapture(images[i], ['manager3', screen, capture.size, capture.theme].join('-'), capture.size);
      }
      captures.delete(spec.title);
    }
    for (const child of suite.suites || []) visit(child, listing);
  }
  plan.suites.forEach(s => visit(s, true));
  result.suites.forEach(s => visit(s, false));
  assert.equal(captures.size, 0, 'Missing Manager3 layouts');
  return actual.length;
}

if (require.main === module) {
  const [plan, result, browser] = process.argv.slice(2);
  const read = file => JSON.parse(fs.readFileSync(file, 'utf8'));
  console.log('Manager3', browser, verifyReport(read(plan), read(result), browser), 'cases passed');
}
module.exports = {verifyReport};
