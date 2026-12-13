#!/usr/bin/env node
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const {crc32, inflateSync} = require('node:zlib');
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
  const width = bytes.readUInt32BE(16), height = bytes.readUInt32BE(20);
  assert.equal(width + 'x' + height, size);
  // The pinned Chromium and WebKit runners capture non-interlaced RGB or RGBA.
  assert.ok(bytes[25] === 2 || bytes[25] === 6);
  assert.equal(bytes[24], 8);
  assert.deepEqual(bytes.subarray(26, 29), Buffer.alloc(3));
  const data = [];
  let offset = 8, ended = false, previous;
  while (offset < bytes.length) {
    const length = bytes.readUInt32BE(offset);
    const type = bytes.toString('latin1', offset + 4, offset + 8);
    const end = offset + 8 + length;
    assert.ok(end + 4 <= bytes.length, 'Truncated PNG chunk');
    assert.equal(crc32(bytes.subarray(offset + 4, end)), bytes.readUInt32BE(end), 'PNG checksum');
    if (type === 'IDAT') {
      assert.ok(!data.length || previous === 'IDAT');
      data.push(bytes.subarray(offset + 8, end));
    } else if (type === 'IEND') {
      assert.equal(length, 0);
      assert.equal(end + 4, bytes.length);
      ended = true;
    } else if (offset !== 8) {
      assert.match(type, /^[a-z][A-Za-z]{3}$/, 'Unexpected critical PNG chunk');
    }
    previous = type;
    offset = end + 4;
  }
  assert.ok(ended && data.length, 'Incomplete PNG');
  // Bound decompression by the already verified viewport, including one filter byte per row.
  const stride = 1 + width * (bytes[25] === 2 ? 3 : 4);
  const compressed = Buffer.concat(data);
  const {buffer, engine} = inflateSync(compressed, {maxOutputLength: stride * height, info: true});
  assert.equal(engine.bytesWritten, compressed.length);
  assert.equal(buffer.length, stride * height);
  for (let i = 0; i < buffer.length; i += stride) assert.ok(buffer[i] <= 4, 'Invalid PNG row filter');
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
