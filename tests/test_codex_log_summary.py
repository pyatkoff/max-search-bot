"""Synthetic offline cases for the compact local log reader."""
import json
from pathlib import Path
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
from codex_log_summary import summarize


class SummaryTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.path = Path(temp.name) / 'evidence'

    def check(self, data, *, tests=True, limit=8):
        data = data if isinstance(data, bytes) else data.encode()
        self.path.write_bytes(data)
        result = summarize(self.path, tests=tests, limit=limit)
        self.assertEqual(self.path.read_bytes(), data)
        return result

    def test_streaming(self):
        data = b'progress\n' * 30000 + b'Warning: slow\n' * 10
        data += b'\x1b[31m##[error]AssertionError near foo.js:45\x1b[0m\n' * 10
        result = self.check(data, tests=False, limit=1)
        for item in ['lines=30020', 'warnings=10', 'errors=10', 'L30011', 'foo.js:45']:
            self.assertIn(item, result)
        self.assertNotIn('\x1b', result)
        self.assertLess(len(result), 400)

    def test_secrets_and_long_lines(self):
        data = b'x' * 200000 + b'\n\xff ERROR AuthOrization: Bearer private-value\n'
        data += b'Error: {"password":"private-value"}\nWARN https://u:private-value@test.org\n'
        data += b'FAIL TOKEN=private-value\nFailure: ghp_1234567890private-value\n'
        result = self.check(data)
        self.assertNotIn('private-value', result)
        self.assertIn('oversize=1', result)
        self.assertIn('L2', result)
        self.assertIn('status=failed', result)

    def test_ci(self):
        self.assertIn('status=incomplete', self.check('PASS one\nPASS two\n'))
        self.assertIn('status=reported-pass', self.check('TOTAL 20 | PASS 20 | FAIL 0\n'))
        self.assertIn('status=failed', self.check('TOTAL 21 | FAIL 1\n'))
        self.assertIn('status=failed', self.check('3 passed\nProcess completed with exit code 1.\n'))
        self.assertIn('status=failed', self.check('FAIL x\n4 passed\n'))
        self.assertIn('status=partial', self.check('2 passed, 1 skipped, 1 flaky\n'))
        self.assertIn('status=incomplete', self.check('Running 20 tests\n2 passed\n'))

    def test_success_titles_are_not_diagnostics(self):
        cases = [
            'PASS handling failure and skipped jobs\nTOTAL 1 | FAIL 0\n',
            'PASS handling error\n1 CI evidence checks passed\n',
            '✔ ignores late failure\nℹ tests 1\nℹ pass 1\nℹ fail 0\nℹ skipped 0\n',
            '...\nRan 3 tests in 0.005s\n\nOK\n',
        ]
        for case in cases:
            self.assertIn('status=reported-pass', self.check(case))
        self.assertIn('status=incomplete', self.check('✔ only case\nℹ tests 2\nℹ pass 1\nℹ fail 0\n'))
        self.assertIn('status=failed', self.check('##[error] 2 passed then crash\n'))
        self.assertIn('status=partial', self.check('Ran 3 tests in 1s\nOK (skipped=1)\n'))

    def test_tap(self):
        ok = 'TAP version 13\nok 1 - first\nok 2 - second\n1..2\n'
        self.assertIn('status=reported-pass', self.check(ok))
        self.assertIn('status=incomplete', self.check(ok.replace('1..2', '1..3')))
        self.assertIn('status=incomplete', self.check(ok.replace('ok 2', 'ok 1')))
        self.assertIn('status=failed', self.check(ok + 'Bail out!\n'))
        self.assertIn('status=failed', self.check(ok.replace('ok 2', 'not ok 2')))
        result = self.check('TAP version 13\n1..2\nok 1 # SKIP\nnot ok 2 # TODO pending\n')
        for item in ['status=partial', 'skipped=1', 'todo=1']:
            self.assertIn(item, result)

    def test_playwright(self):
        spec = {'title': 'open chat', 'file': 'chat.spec.js', 'line': 45, 'tests': []}
        stats = dict(expected=0, skipped=0, unexpected=0, flaky=0)
        report = {'suites': [{'suites': [{'specs': [spec]}]}], 'stats': stats, 'errors': []}

        def add(status, *attempts):
            spec['tests'].append(dict(projectName='webkit', status=status, expectedStatus='passed',
                                      results=[{'status': a} for a in attempts]))
            stats[status] += 1

        add('expected', 'passed')
        self.assertIn('status=reported-pass', self.check(json.dumps(report)))
        add('flaky', 'failed', 'passed')
        add('skipped', 'skipped')
        result = self.check(json.dumps(report))
        for item in ['status=partial', 'flaky=1', 'skipped=1', 'retries=1', 'webkit', 'chat.spec.js:45']:
            self.assertIn(item, result)
        stats['expected'] = 2
        self.assertIn('status=incomplete', self.check(json.dumps(report)))
        stats['expected'] = 1
        add('unexpected', 'failed')
        self.assertIn('status=failed', self.check(json.dumps(report), limit=1))
        self.assertIn('unexpected', self.check(json.dumps(report), limit=1))

    def test_broken_input(self):
        for data in ('', '{"suites":[', '{"stats":{},"suites":[]}', '{"suites":[null]}'):
            self.assertIn('status=incomplete', self.check(data))
        with self.assertRaises(ValueError):
            self.check('x', limit=0)


if __name__ == '__main__':
    unittest.main()
