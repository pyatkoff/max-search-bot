"""Offline Git projections only. No signing, fake admission, network or registry."""
from pathlib import Path
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
from manager3_build_source import observe_source, REVIEW_ONLY


class Source(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.repo = Path(temporary.name)
        self.git('init', '-q', '--template=')
        for name in (*ui.INTERFACE_CORE, *REVIEW_ONLY):
            path = self.repo / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes((ROOT / name).read_bytes())
        self.base = self.commit()

    def git(self, *args):
        return ui.git(self.repo, *args).decode().strip()

    def commit(self, *files, body=b'\n/* fixture */\n'):
        for name in files:
            with (self.repo / name).open('ab') as stream:
                stream.write(body)
        self.git('add', '-A')
        self.git('-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','-qm','fixture')
        return self.git('rev-parse', 'HEAD')

    def test_exact_projection(self):
        css, js = ui.INTERFACE['reader.css'], ui.INTERFACE['reader.js']
        source = self.commit(css, js)
        reviewed = self.commit(*REVIEW_ONLY)
        proof = observe_source(self.repo, self.base, reviewed, source)
        self.assertEqual(proof['kind'], 'css+js')
        self.assertEqual(proof['changed'], sorted([css, js]))
        self.assertEqual(proof['review_only'], sorted(REVIEW_ONLY))
        self.assertFalse(proof['manager3_admitted'] or proof['perform_actions'])
        with self.assertRaises(ValueError):
            observe_source(self.repo, self.base, reviewed, reviewed)

    def test_mixed_and_changed_source(self):
        source = self.commit(ui.INTERFACE['reader.js'])
        for name in ('manager3/workspace.php','manager3/manager3-reader.mjs','services/Manager3PreviewAccess.php'):
            self.git('checkout', '-q', '--detach', source)
            with self.assertRaises(ValueError):
                observe_source(self.repo, self.base, self.commit(name), source)
        self.git('checkout','-q','--detach',source)
        with self.assertRaisesRegex(ValueError, 'different'):
            observe_source(self.repo, self.base, self.commit(ui.INTERFACE['reader.js']), source)
        with self.assertRaisesRegex(ValueError, 'incomplete'):
            observe_source(self.repo, self.base, self.commit(ui.INTERFACE['reader.css']), source)


if __name__ == '__main__':
    unittest.main()
