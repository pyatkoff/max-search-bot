import json
import subprocess
import tempfile
import unittest
from pathlib import Path
from development_coding_pilot import execute, digest, Refused, parse_spec


class PilotTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.parent = Path(self.tmp.name).resolve()
        self.root = self.parent / 'repo'
        self.root.mkdir()
        self.call('init', '-q')
        self.call('config', 'user.email', 'fixture@example.invalid')
        self.call('config', 'user.name', 'Fixture')
        for name, value in [('services/code.py', 'value = 1\n'), ('services/other.py', 'value = 0\n'), ('tests/check.py', 'from pathlib import Path\nassert Path("services/code.py").read_text() == "value = 2\\n"\n')]:
            path = self.root / name
            path.parent.mkdir(exist_ok=True)
            path.write_text(value)
        self.call('add', '.')
        self.call('commit', '-qm', 'base')
        self.spec = {'task_id': 'fixture', 'base_sha': self.call('rev-parse','HEAD').strip(), 'allowed_paths':['services/code.py'], 'prompt':'change value', 'test_argv':['python3','tests/check.py']}
        self.calls = 0
        self.behavior = 'good'

    def call(self, *args):
        return subprocess.check_output(['git', *args], cwd=self.root, text=True)

    def fake(self, argv, cwd, out, err, stdin, timeout):
        self.calls += 1
        err.write_bytes(b'')
        if argv[0] == 'fake-codex':
            if self.behavior == 'outside':
                (cwd / 'services/other.py').write_text('value = 4\n')
            elif self.behavior == 'new':
                (cwd / 'untracked').write_text('unexpected\n')
            elif self.behavior == 'mode':
                (cwd / 'services/code.py').chmod(0o755)
            elif self.behavior == 'head':
                self.call('commit','--allow-empty','-qm','unauthorized')
            (cwd / 'services/code.py').write_text('value = 2\n')
            out.write_bytes(b'{"type":"thread.started","thread_id":"fixture-thread"}\n' + (b'' if self.behavior == 'missing' else b'{"type":"turn.completed"}\n'))
            return 1 if self.behavior == 'agentfail' else 0
        out.write_bytes(b'fixture test\n')
        if self.behavior == 'testmutates':
            (cwd / 'services/code.py').write_text('value = 3\n')
        return 1 if self.behavior == 'testfail' else 0

    def run_job(self):
        raw = json.dumps(self.spec).encode()
        return execute(self.root, self.parent / 'result', raw, digest(raw), ['fake-codex'], driver=self.fake)

    def test_candidate(self):
        r = self.run_job()
        self.assertEqual(r['outcome'], 'candidate_for_review')
        self.assertEqual(r['paths'], ['services/code.py'])
        self.assertRegex(r['candidate_tree'], r'^[0-9a-f]{40}$')
        self.assertEqual(self.calls, 2)
        self.assertFalse(r['release_authority'])
        self.assertEqual(r['patch_sha256'], digest((self.parent/'result/candidate.patch').read_bytes()))
        self.assertEqual(self.call('rev-parse','HEAD').strip(), self.spec['base_sha'])

    def test_subprocess_and_tree(self):
        raw = json.dumps(self.spec).encode()
        agent = self.parent / 'fixture_agent.py'
        agent.write_text("from pathlib import Path\nimport sys\nsys.stdin.read()\nPath('services/code.py').write_text('value = 2\\n')\nprint('{\"type\":\"thread.started\",\"thread_id\":\"subprocess-fixture\"}')\nprint('{\"type\":\"turn.completed\"}')\n")
        r = execute(self.root, self.parent / 'result', raw, digest(raw), ['python3', str(agent)])
        self.assertEqual(r['outcome'], 'candidate_for_review')
        self.assertEqual(r['test_exit'], 0)
        self.call('add','--','services/code.py')
        self.assertEqual(r['candidate_tree'], self.call('write-tree').strip())

    def test_wrong_digest(self):
        with self.assertRaises(Refused): parse_spec(json.dumps(self.spec).encode(), '0'*64)
        self.assertEqual(self.calls, 0)

    def test_traversal(self):
        self.spec['allowed_paths'] = ['services/../config.php']
        with self.assertRaises(Refused): self.run_job()
        self.assertEqual(self.calls, 0)

    def test_dirty_base(self):
        (self.root/'services/code.py').write_text('dirty\n')
        with self.assertRaises(Refused): self.run_job()
        self.assertEqual(self.calls, 0)

    def test_existing_receipt(self):
        (self.parent/'result').mkdir()
        with self.assertRaises(FileExistsError): self.run_job()
        self.assertEqual(self.calls, 0)

    def test_remote(self):
        self.call('remote','add','origin','https://example.invalid/repo')
        with self.assertRaises(Refused): self.run_job()
        self.assertEqual(self.calls, 0)

    def test_changed_acceptance(self):
        self.spec['allowed_paths'].append('tests/check.py')
        with self.assertRaises(Refused): self.run_job()
        self.assertEqual(self.calls, 0)

    def test_missing_turn(self):
        self.behavior = 'missing'
        self.assertEqual(self.run_job()['reason'],'turn_not_confirmed')
        self.assertEqual(self.calls, 1)

    def test_agent_failure(self):
        self.behavior = 'agentfail'
        self.assertEqual(self.run_job()['outcome'],'unknown')
        self.assertEqual(self.calls, 1)

    def test_scope(self):
        self.behavior = 'outside'
        self.assertEqual(self.run_job()['reason'],'out_of_scope')
        self.assertEqual(self.calls, 1)

    def test_new_file(self):
        self.behavior = 'new'
        self.assertEqual(self.run_job()['reason'],'non_modification')

    def test_mode(self):
        self.behavior = 'mode'
        self.assertEqual(self.run_job()['reason'],'mode_or_type_change')

    def test_head(self):
        self.behavior = 'head'
        self.assertEqual(self.run_job()['reason'],'head_moved')

    def test_failed_test(self):
        self.behavior = 'testfail'
        self.assertEqual(self.run_job()['outcome'],'terminal_blocked')

    def test_mutating_test(self):
        self.behavior = 'testmutates'
        self.assertEqual(self.run_job()['reason'],'test_mutated_source')


if __name__ == '__main__': unittest.main()
