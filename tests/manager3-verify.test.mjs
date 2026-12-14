import test from 'node:test';
import assert from 'node:assert/strict';
import verifier from '../tools/manager3_verify.js';

const {collect, compare, checkTap} = verifier;
const report = () => ({
  config:{rootDir:process.cwd()}, errors:[],
  suites:[{file:'tests/visual/manager3-shell.spec.js', suites:[{title:'inbox', specs:[
    {title:'preview', tests:[{projectName:'webkit', expectedStatus:'passed', status:'expected',
      results:[{retry:0, status:'passed'}]}]}
  ]}]}],
  stats:{expected:1, unexpected:0, skipped:0, flaky:0}
});
const plan = () => {
  const input = report();
  input.suites[0].suites[0].specs[0].tests[0].results = [];
  return collect(input, 'webkit', true);
};
test('Manager3 accepts exactly the planned engine, file and complete title', () => {
  compare(plan(), collect(report(), 'webkit', false));
  const other = report();
  other.suites[0].suites[0].title = 'different';
  assert.throws(() => compare(plan(), collect(other, 'webkit', false)));
  assert.throws(() => compare(plan(), new Set()));
  assert.throws(() => compare(new Set(), plan()));
});
test('Manager3 rejects mismatched, partial and non-passing reports', () => {
  for (const change of [
    r => { r.suites = []; },
    r => { r.errors = [{message:'failure'}]; },
    r => { r.suites[0].file = 'other.spec.js'; },
    r => { r.suites.push(r.suites[0]); },
    r => { r.stats.skipped = 1; },
    r => { r.stats.expected = 2; },
    (_, t) => { t.projectName = 'chromium'; },
    (_, t) => { t.status = 'flaky'; },
    (_, t) => { t.annotations = [{type:'fixme'}]; },
    (_, t) => { t.expectedStatus = 'failed'; },
    (_, t) => { t.results[0].status = 'skipped'; },
    (_, t) => { t.results[0].retry = 1; },
    (_, t) => { t.results.push(t.results[0]); }
  ]) {
    const input = report();
    change(input, input.suites[0].suites[0].specs[0].tests[0]);
    assert.throws(() => collect(input, 'webkit', false));
  }
});
test('Manager3 requires complete Node TAP totals', () => {
  const ok = '# tests 5\n# pass 5\n# fail 0\n# cancelled 0\n# skipped 0\n# todo 0\n';
  assert.equal(checkTap(ok), 5);
  for (const bad of [ok.replace('pass 5','pass 4'), ok.replace('skipped 0','skipped 1'),
    ok.replace('# todo 0',''), ok + '# pass 5\n']) assert.throws(() => checkTap(bad));
});
