import json
import subprocess
import tempfile
import unittest
from pathlib import Path

from development_coding_pilot import candidate_tree, digest, execute, Refused
from development_coding_review import review


class ReviewTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.parent = Path(self.tmp.name).resolve()
        self.root = self.parent / 'author'
        self.root.mkdir()
        self.git(self.root, 'init', '-q')
        self.git(self.root, 'config', 'user.email', 'fixture@example.invalid')
        self.git(self.root, 'config', 'user.name', 'Fixture')
        files = {'services/code.py': 'value = 1\n', 'services/other.py': 'value = 0\n',
                 'tests/check.py': 'from pathlib import Path\nassert Path("services/code.py").read_text() == "value = 2\\n"\n'}
        for name, value in files.items():
            path = self.root / name
            path.parent.mkdir(exist_ok=True)
            path.write_text(value)
        self.git(self.root, 'add', '.')
        self.git(self.root, 'commit', '-qm', 'base')
        self.base = self.git(self.root, 'rev-parse', 'HEAD').strip()
        self.check = self.parent / 'reviewer'
        subprocess.run(['git', 'clone', '-q', '--no-local', str(self.root), str(self.check)], check=True)
        self.git(self.check, 'remote', 'remove', 'origin')
        self.raw = json.dumps({'task_id': 'fixture', 'base_sha': self.base,
                               'allowed_paths': ['services/code.py'], 'prompt': 'change value',
                               'test_argv': ['python3', 'tests/check.py']}).encode()
        self.spec_hash = digest(self.raw)
        agent = self.parent / 'fixture_agent.py'
        agent.write_text("from pathlib import Path\nimport sys\nsys.stdin.read()\nPath('services/code.py').write_text('value = 2\\n')\nprint('{\"type\":\"thread.started\",\"thread_id\":\"fixture-author\"}')\nprint('{\"type\":\"turn.completed\"}')\n")
        r = execute(self.root, self.parent / 'producer', self.raw, self.spec_hash, ['python3', str(agent)])
        self.assertEqual(r['outcome'], 'candidate_for_review')
        self.proposal = (self.parent / 'producer/receipt.json').read_bytes()
        self.patch = (self.parent / 'producer/candidate.patch').read_bytes()
        self.output = self.parent / 'verification'

    def git(self, root, *args):
        return subprocess.check_output(['git', *args], cwd=root, text=True)

    def changed_proposal(self, **fields):
        p = json.loads(self.proposal)
        p.update(fields)
        return json.dumps(p).encode()

    def run_review(self, *, patch=None, proposal=None, pin=None, author='original-author-run', reviewer='original-review-run', driver=None):
        patch = self.patch if patch is None else patch
        proposal = self.proposal if proposal is None else proposal
        kwargs = {} if driver is None else {'driver': driver}
        return review(self.check, self.output, self.raw, self.spec_hash, patch, proposal,
                      digest(proposal) if pin is None else pin, author, reviewer, **kwargs)

    def test_separate_checkout_and_native_test(self):
        r = self.run_review()
        self.assertEqual(r['outcome'], 'source_verified')
        self.assertEqual(r['candidate_tree'], json.loads(self.proposal)['candidate_tree'])
        self.assertEqual(r['test_exit'], 0)
        self.assertFalse(r['queue_accepted'])
        self.assertFalse(r['release_authority'])
        self.assertEqual(self.git(self.check, 'rev-parse', 'HEAD').strip(), self.base)
        self.assertEqual(self.git(self.check, 'write-tree').strip(), r['candidate_tree'])
        self.assertNotEqual(r['producer_run_id'], r['reviewer_run_id'])

    def test_same_run_refuses(self):
        with self.assertRaisesRegex(Refused, 'distinct_original_runs_required'):
            self.run_review(reviewer='original-author-run')

    def test_bad_receipt_hash(self):
        with self.assertRaisesRegex(Refused, 'producer_receipt_digest'):
            self.run_review(pin='0' * 64)

    def test_duplicate_receipt_field(self):
        p = self.proposal.strip()[:-1] + b', "task_id": "fixture"}'
        with self.assertRaisesRegex(Refused, 'duplicate_receipt_field'):
            self.run_review(proposal=p)

    def test_wrong_task(self):
        with self.assertRaisesRegex(Refused, 'producer_spec_mismatch'):
            self.run_review(proposal=self.changed_proposal(task_id='foreign'))

    def test_unknown_not_accepted(self):
        with self.assertRaisesRegex(Refused, 'producer_not_candidate'):
            self.run_review(proposal=self.changed_proposal(outcome='unknown'))

    def test_corrupt_patch(self):
        with self.assertRaisesRegex(Refused, 'producer_patch_digest'):
            self.run_review(patch=self.patch + b'altered')

    def test_wrong_tree(self):
        with self.assertRaisesRegex(Refused, 'independent_tree_mismatch'):
            self.run_review(proposal=self.changed_proposal(candidate_tree='0' * 40))
        self.assertFalse(self.output.exists())

    def test_outside_path_even_with_matching_tree(self):
        (self.root / 'services/other.py').write_text('value = 99\n')
        patch = self.git(self.root, 'diff', 'HEAD').encode()
        spec = json.loads(self.raw)
        tree = candidate_tree(self.root, spec, patch)
        with self.assertRaisesRegex(Refused, 'tree_out_of_scope'):
            self.run_review(patch=patch, proposal=self.changed_proposal(patch_sha256=digest(patch), candidate_tree=tree))
        self.assertFalse(self.output.exists())

    def test_dirty_review_checkout(self):
        (self.check / 'services/other.py').write_text('dirty\n')
        with self.assertRaisesRegex(Refused, 'dirty_base'):
            self.run_review()

    def test_existing_receipt_no_replay(self):
        self.output.mkdir()
        with self.assertRaises(FileExistsError):
            self.run_review()

    def test_real_negative_test(self):
        # The producer's fixture is intentionally forged into a plausible patch
        # that fails the unchanged acceptance test in the separate checkout.
        (self.root / 'services/code.py').write_text('value = 3\n')
        patch = self.git(self.root, 'diff', 'HEAD').encode()
        tree = candidate_tree(self.root, json.loads(self.raw), patch)
        r = self.run_review(patch=patch, proposal=self.changed_proposal(patch_sha256=digest(patch), candidate_tree=tree))
        self.assertEqual(r['outcome'], 'source_rejected')
        self.assertNotEqual(r['test_exit'], 0)
        self.assertFalse(r['queue_accepted'])

    def test_mutating_review_test(self):
        def mutate(argv, cwd, out, err, stdin, timeout):
            (cwd / 'services/code.py').write_text('value = 4\n')
            out.write_bytes(b'changed\n')
            err.write_bytes(b'')
            return 0
        r = self.run_review(driver=mutate)
        self.assertEqual(r['outcome'], 'unknown')
        self.assertEqual(r['reason'], 'review_test_mutated_source')


if __name__ == '__main__':
    unittest.main()
