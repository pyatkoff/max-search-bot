import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
from ci_job_delta import compare


class Delta(unittest.TestCase):
    def setUp(self):
        self.job = dict(run_id=10, id=1, name='test', status='completed', conclusion='success',
                        steps=[dict(name='step', status='completed', conclusion='success')])
        self.full = dict(jobs=[self.job], total_count=1)

    def test_unchanged(self):
        report = compare(self.full, self.full)
        self.assertEqual(report['details'], [])
        self.assertEqual(report['changed_ids'], [])

    def test_pending_and_skips(self):
        for conclusion in (None, 'skipped', 'failure', 'cancelled'):
            report = compare(dict(jobs=[dict(self.job, conclusion=conclusion, steps=None)]))
            self.assertEqual(report['coverage'], 'unknown')
            self.assertEqual(report['steps_unobserved'], [1])
            self.assertEqual(report['details'][0][3], conclusion or 'unknown')

    def test_step_failure_inside_success(self):
        job = dict(self.job, steps=[dict(name='partial', status='completed', conclusion='failure')])
        report = compare(dict(jobs=[job]), self.full)
        self.assertEqual(report['details'][0][4][0][-1], 'failure')
        self.assertEqual(report['changed_ids'], [1])

    def test_partial(self):
        report = compare(dict(jobs=[dict(self.job, id=2)], total_count=2), self.full)
        self.assertEqual(report['coverage'], 'partial')
        self.assertEqual(report['missing_since_previous'], [1])
        self.assertEqual(report['changed_ids'], [2])

    def test_reject(self):
        for jobs in ([], [self.job, self.job], [dict(self.job, run_id=11)]):
            with self.assertRaises(ValueError):
                compare(dict(jobs=jobs), self.full)


if __name__ == '__main__':
    unittest.main()
