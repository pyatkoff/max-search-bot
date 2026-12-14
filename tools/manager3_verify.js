'use strict';

// Independent local Manager3 verification. Never chooses a release or changes CI.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFile} = require('node:child_process');
const execute = require('node:util').promisify(execFile);
const root = path.resolve(__dirname, '..');
const spec = 'tests/visual/manager3-shell.spec.js';
const engines = ['webkit', 'chromium'];

function requireCheck(ok, message) {
  if (!ok) throw new Error(message);
}

function collect(report, engine, listing) {
  requireCheck(engines.includes(engine) && Array.isArray(report?.suites) &&
    !report.errors?.length, 'Invalid browser report');
  const keys = new Set();
  function visit(suite, titles, parentFile) {
    const file = suite.file || parentFile;
    const prefix = parentFile && suite.title ? [...titles, suite.title] : titles;
    for (const entry of suite.specs || []) {
      const fileName = entry.file || file;
      requireCheck(typeof fileName === 'string' && entry.title && entry.tests?.length &&
        path.resolve(report.config.rootDir, fileName) === path.join(root, spec), 'Wrong spec or empty case');
      for (const test of entry.tests) {
        const key = JSON.stringify([engine, spec, ...prefix, entry.title]);
        requireCheck(test.projectName === engine && test.expectedStatus === 'passed' &&
          !test.annotations?.some(a => ['skip', 'fixme', 'fail'].includes(a.type)) &&
          !keys.has(key), 'Wrong engine, skipped or duplicate case ' + key);
        if (!listing) {
          const result = test.results?.[0];
          requireCheck(test.status === 'expected' && test.results?.length === 1 &&
            result.status === 'passed' && result.retry === 0 && !result.error && !result.errors?.length,
            'Failed, skipped or retried case ' + key);
        }
        keys.add(key);
      }
    }
    for (const child of suite.suites || []) visit(child, prefix, file);
  }
  for (const suite of report.suites) visit(suite, [], null);
  requireCheck(keys.size > 0, 'Empty ' + engine + ' suite');
  if (!listing) {
    const stats = report.stats;
    requireCheck(stats?.expected === keys.size && stats.unexpected === 0 &&
      stats.skipped === 0 && stats.flaky === 0, 'Incomplete ' + engine + ' statistics');
  }
  return keys;
}

function compare(planned, actual) {
  for (const key of planned) requireCheck(actual.has(key), 'Missing ' + key);
  for (const key of actual) requireCheck(planned.has(key), 'Unplanned ' + key);
}

function checkTap(output) {
  const count = key => {
    const matches = [...output.matchAll(new RegExp('^# ' + key + ' (\\d+)\\r?$', 'gm'))];
    requireCheck(matches.length === 1, 'Missing or duplicate TAP total ' + key);
    return Number(matches[0][1]);
  };
  const n = count('tests');
  requireCheck(n > 0 && count('pass') === n &&
    ['fail', 'cancelled', 'skipped', 'todo'].every(k => count(k) === 0), 'Incomplete Node tests');
  return n;
}

async function run() {
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-verify-'));
  const env = {...process.env, TMPDIR:temp};
  for (const key of Object.keys(env)) {
    if (/^(PREPARED_REPLY_MYSQL_|PLAYWRIGHT_JSON_OUTPUT_|PW_TEST_)/.test(key)) delete env[key];
  }
  const runFile = async (label, file, args, extra = {}) => {
    try {
      return (await execute(file, args, {cwd:root, env:{...env, ...extra}, maxBuffer:16*1024*1024})).stdout;
    } catch (error) {
      // Do not dump the output of the HTTP fixture or browser payloads.
      throw new Error(label + ' failed (' + (error.code ?? error.signal ?? 'unknown') + ')');
    }
  };
  try {
    const manifest = require.resolve('@playwright/test/package.json');
    const cli = path.join(path.dirname(manifest), 'cli.js');
    const version = require('../.github/browser-qa/package.json').dependencies['@playwright/test'];
    requireCheck(require(manifest).version === version, 'Unexpected Playwright version');
    const tests = fs.readdirSync(path.join(root, 'tests')).filter(f => /^manager3-.*\.test\.mjs$/.test(f)).sort();
    for (const name of ['http', 'session', 'reader', 'transport']) {
      requireCheck(tests.includes('manager3-' + name + '.test.mjs'), 'Missing Node suite ' + name);
    }
    const preview = await runFile('PHP preview', 'php', ['tests/run_manager3_preview_regression.php']);
    requireCheck(/MANAGER3 PREVIEW: [1-9]\d* passed/.test(preview), 'Preview did not complete');
    const snapshot = await runFile('PHP snapshots', 'php', ['-r',
      "define('MANAGER_PREPARED_FIXTURE_ONLY',true); require 'tests/run_manager_prepared_reply_regression.php'; " +
      'preparedReplyManager3Read(); preparedReplyManager3Inbox(); echo "M3_CASES ".$preparedReplyPassed;']);
    const cases = /M3_CASES ([1-9]\d*)$/.exec(snapshot);
    requireCheck(cases, 'Snapshots did not complete');
    const node = await runFile('Node', process.execPath, ['--test', '--test-reporter=tap',
      '--test-concurrency=2', ...tests.map(name => 'tests/' + name)]);
    console.log('Manager3 snapshots ' + cases[1] + ', Node ' + checkTap(node));
    // Two processes total. Separate output paths prevent cross-project cleanup.
    const results = await Promise.allSettled(engines.map(async engine => {
      const collectOne = async listing => {
        const report = path.join(temp, engine + (listing ? '-plan' : '-actual') + '.json');
        const args = [cli, 'test', spec, '--browser=' + engine, '--workers=1', '--forbid-only',
          '--retries=0', '--output=' + path.join(temp, engine), '--reporter=json'];
        if (listing) args.push('--list');
        let failure;
        try {
          await runFile(engine, process.execPath, args, {PLAYWRIGHT_JSON_OUTPUT_NAME:report});
        } catch (error) { failure = error; }
        if (!fs.existsSync(report)) throw failure || new Error('Missing ' + engine + ' report');
        const keys = collect(JSON.parse(fs.readFileSync(report, 'utf8')), engine, listing);
        if (failure) throw failure;
        return keys;
      };
      const planned = await collectOne(true);
      compare(planned, await collectOne(false));
      console.log(engine + ' ' + planned.size + '/' + planned.size);
    }));
    const failed = results.filter(r => r.status === 'rejected');
    if (failed.length) throw new Error(failed.map(r => r.reason.message).join('\n'));
  } finally {
    fs.rmSync(temp, {recursive:true, force:true});
  }
}

module.exports = {collect, compare, checkTap};
if (require.main === module) run().catch(error => {
  console.error(error.message);
  process.exitCode = 1;
});
