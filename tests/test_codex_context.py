"""End-to-end checks in synthetic tasks. Run with python3 -B tests/test_codex_context.py."""
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import unittest

TOOLS = Path(__file__).resolve().parents[1] / 'tools'


class ContextTest(unittest.TestCase):
    def setUp(self):
        sandbox = tempfile.TemporaryDirectory()
        self.addCleanup(sandbox.cleanup)
        self.root = Path(sandbox.name) / 'repo'
        self.root.mkdir()
        (self.root / 'tools').mkdir()
        for name in ['codex_context.py', 'codex_log_summary.py']:
            shutil.copy(TOOLS/name, self.root/'tools')
        self.env = {**os.environ, 'TMPDIR':sandbox.name}
        for key in ('GIT_INDEX_FILE','GIT_DIR','GIT_WORK_TREE'):
            self.env.pop(key, None)
        self.src = self.root / 'guide.md'
        self.src.write_text('Один тур\nДва тура\n## History\nold\n')
        self.git('init','-q')
        self.git('add','guide.md')
        self.git('-c','user.name=Fixture','-c','user.email=test@example.invalid','commit','-qm','baseline')

    def git(self, *args):
        subprocess.run(['git', *args], cwd=self.root, env=self.env, check=True)

    def cli(self, *args, task='release', code=0, cwd=None):
        p = subprocess.run([sys.executable, '-B', self.root/'tools/codex_context.py', '--task', task, *args],
                           cwd=cwd or self.root, env=self.env, capture_output=True, text=True, timeout=15)
        self.assertEqual(p.returncode,code,(p.stderr,p.stdout[:150]))
        return p.stdout + p.stderr

    def original(self, text):
        return Path(text.partition('original=')[2].partition(' bytes=')[0])

    def test_snapshot_and_task_boundaries(self):
        request = ('read', self.src, '--until', '## History')
        out = self.cli(*request)
        self.assertIn('2: Два тура',out)
        self.assertNotIn('old',out)
        original = self.original(out)
        self.assertEqual(original.stat().st_mode & 0o777,0o400)
        self.assertEqual(original.parent.stat().st_mode & 0o777,0o700)
        self.assertEqual(original.read_bytes(),self.src.read_bytes())
        self.assertIn('unchanged',self.cli(*request))
        self.assertIn('Один',self.cli('--fresh',*request))
        self.assertIn('Один',self.cli(*request,task='separate'))
        self.assertIn('4: old',self.cli('read',self.src,'--start','4'))
        self.src.write_text('Новая версия')
        self.assertIn('Новая',self.cli(*request))
        self.assertIn('Два',original.read_text())

    def test_log_and_run(self):
        command = ('run','--',sys.executable,'-c',
                   'import sys;print("ERROR synthetic",file=sys.stderr);sys.exit(7)')
        for _ in range(2):
            out = self.cli(*command,code=7)
            self.assertIn('exit=7',out)
            self.assertIn('synthetic',self.original(out).read_text())
        self.assertNotIn('unchanged',out)
        self.src.write_text('ok\n'*50000+'ERROR fail here\n')
        self.assertIn('50001',self.cli('log',self.src))
        self.assertIn('unchanged',self.cli('log',self.src))

    def test_error_window_is_bounded_and_deduplicated(self):
        self.src.write_text('outside\nbefore\nerror A\nshared\nerror B\nafter\noutside')
        out = self.cli('read',self.src,'--match','error','--context','1')
        self.assertNotIn('outside',out)
        self.assertIn('2: before',out)
        self.assertIn('6: after',out)
        self.assertEqual(out.count('4: shared'),1)

    def test_structured(self):
        self.src.write_text('{"jobs":[{"id":1,"status":"pending"},{"id":2,"status":"skipped"}]}')
        out = self.cli('json',self.src,'jobs.*','--fields','status','--limit','1')
        self.assertIn('pending',out)
        self.assertNotIn('"id"',out)
        self.assertIn('matches=2 selected=1',out)
        self.assertIn('skipped',self.cli('json',self.src,'jobs.1.status'))
        self.cli('json',self.src,'jobs.*.missing',code=2)
        self.src.write_text('<r><item id="3"><a>ready</a><b>skip</b></item></r>')
        out = self.cli('xml',self.src,'.//item','--fields','@id,a')
        self.assertIn('"@id":"3"',out)
        self.assertIn('ready',out)
        self.assertNotIn('skip',out)
        self.src.write_text('<!DOCTYPE x [<!ENTITY msg "blocked">]><x>&msg;</x>')
        self.cli('xml',self.src,code=2)

    def test_index_rechecks_source_and_excludes_private_lines(self):
        self.src.write_text('Первый\nвыБор тура\npassword=private_value\n')
        self.assertIn('changed=1',self.cli('index','guide.md'))
        self.assertIn('changed=0',self.cli('index','guide.md'))
        self.assertIn('guide.md:2:',self.cli('search','выбор тура'))
        self.assertIn('unchanged',self.cli('search','выбор тура'))
        self.assertIn('no matching',self.cli('search','private_value'))
        self.src.write_text('другой тур\n')
        self.assertIn('no matching',self.cli('search','выбор тура'))
        self.assertIn('guide.md:1:',self.cli('search','тур'))
        (self.root/'local.md').write_text('not tracked')
        self.cli('index','local.md',code=2)
        self.src.unlink()
        self.cli('search','тур',code=2)

    def test_diff_and_budget(self):
        self.src.write_text('Один тур\nДва тура\n## History\nnew\n')
        out = self.cli('diff','guide.md')
        self.assertIn('-old',out)
        self.assertIn('+new',out)
        self.assertIn('unchanged',self.cli('diff','guide.md'))
        self.assertIn('truncated',self.cli('--budget','7','read',self.src))
        self.cli('diff','--base=--help',code=2)

    def test_checkpoint_is_replaced_and_does_not_grow(self):
        args = ('save','--goal','reduce','--rules','keep CI','--verified','abc',
                '--run','49172687701','--blocker','none','--next')
        path = Path(self.cli(*args,'first').strip())
        self.cli(*args,'second')
        self.cli(*args,'a'*2100,code=2)
        self.assertLessEqual(path.stat().st_size,2048)
        self.assertEqual(json.loads(path.read_text())['next'],'second')
        self.assertNotIn('first',self.cli('resume'))
        self.git('-c','user.name=Fixture','-c','user.email=test@example.invalid','commit','-qm','next','--allow-empty')
        self.assertIn('HEAD changed',self.cli('resume'))
        self.cli(*args,'password=bad',code=2)

    def test_selector_does_not_strip_privacy_context(self):
        self.src.write_text('{"account":{"access_token":"SYNTHETIC_ONLY"}}')
        self.assertNotIn("SYNTHETIC_ONLY",self.cli('json',self.src,'account.access_token',code=2))
        self.assertNotIn("SYNTHETIC_ONLY",self.cli('json',self.src,'account'))
        self.src.write_text('<r><token><value>SYNTHETIC_ONLY</value></token></r>')
        self.assertNotIn("SYNTHETIC_ONLY",self.cli('xml',self.src,'token',code=2))
        self.assertNotIn("SYNTHETIC_ONLY",self.cli('xml',self.src,'.//value'))
        self.assertNotIn("SYNTHETIC_ONLY",self.cli('xml',self.src))
        self.src.write_text('x'*250000)
        self.assertIn('[truncated]',self.cli('--budget','64','read',self.src))

    def test_index_versions_and_subdirs(self):
        self.src.write_text('coded one\ncoded two\n<token>DEMO_ONLY</token>')
        self.cli('index','guide.md')
        query = ('search','coded','--limit','1')
        self.assertIn('coded one',self.cli(*query,cwd=self.root/'tools'))
        self.assertIn('unchanged',self.cli(*query))
        self.src.write_text('coded one\ncoded three\n<token>DEMO_ONLY</token>')
        self.assertNotIn('unchanged',self.cli(*query))
        self.assertIn('no matching',self.cli('search','demo_only'))

    def test_bad_options_do_not_start_tests(self):
        self.cli('run','--limit','101','--',sys.executable,'-c',
                 'open("should-not-exist","w").close()',code=2)
        self.assertFalse((self.root/'should-not-exist').exists())

    def test_unreadable_state_and_secret_masks(self):
        self.src.write_text('Authorization: bearer example\nnormal\n')
        out = self.cli('read', self.src)
        self.assertNotIn('example',out)
        self.assertIn('normal',out)
        db = self.original(out).parent/'state.sqlite'
        with sqlite3.connect(db) as conn:
            self.assertEqual(conn.execute('select count(*) from files').fetchone()[0],1)
        db.parent.chmod(0o755)
        self.cli('read',self.src,code=2)


if __name__ == '__main__':
    unittest.main()
