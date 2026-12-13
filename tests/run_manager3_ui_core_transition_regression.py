"""Offline proof of CSS continuity across a compatible CORE update."""
from pathlib import Path
import json
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
import manager3_ui_package as ui


class CoreTransitionTest(unittest.TestCase):
    def git(self, *args):
        return subprocess.check_output(
            ['git', '-C', self.repo, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', *args],
            text=True,
        ).strip()

    def commit(self, changes):
        for path, data in changes.items():
            file = self.repo / path
            file.parent.mkdir(parents=True, exist_ok=True)
            file.write_bytes(data)
        self.git('add', '-A')
        self.git('commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.repo = Path(tmp.name) / 'app'
        self.repo.mkdir()
        self.git('init', '-q')
        self.out = self.repo.parent / 'build'
        self.shell = 'manager3/assets/manager3.css'
        self.inbox = 'manager3/manager3-inbox.css'
        self.a = self.commit({path: path.encode() for path in (*ui.CORE, *ui.LOADER, self.shell, self.inbox)})
        self.b = self.commit({self.inbox: b'active inbox'})
        self.version = ui.prepare(self.repo, self.a, self.b, self.out, styles=True)['version']

    def check(self, c, d):
        ui.verify(self.repo, self.a, self.b, self.out, styles=True)
        return ui.check_transition(self.repo, self.a, self.b, self.version, next_core=c, after_core_styles=d)

    def test_cli_only_proposes_a_successor_for_a_verified_chain(self):
        c = self.commit({'other.php': b'unrelated'})
        d = self.commit({self.shell: b'new shell'})
        command = [sys.executable, ui.__file__, 'verify', '--styles', '--repository', self.repo,
                   '--base', self.a, '--source', self.b, '--output', self.out, '--current-version', self.version]
        chain = ['--next-core', c, '--after-core-styles', d]
        result = json.loads(subprocess.check_output(command + chain))
        self.assertEqual(result['proposed_styles'], ui.package(self.repo, c, d, styles=True)[0])
        self.assertEqual(result['next_core'], c)
        self.assertEqual(result['version'], self.version)
        for incomplete in [chain[2:], ['--next-styles', d, *chain[2:]]]:
            failure = subprocess.run(command + incomplete, capture_output=True)
            self.assertNotEqual(failure.returncode, 0)
            self.assertEqual(failure.stdout, b'')
        (self.out / 'receipt.json').write_bytes(b'{}')
        failure = subprocess.run(command + chain, capture_output=True)
        self.assertEqual(failure.returncode, 1)
        self.assertEqual(failure.stdout, b'')

    def test_follow_up_shell_change_preserves_inbox_after_unrelated_core(self):
        c = self.commit({'other.php': b'unrelated'})
        d = self.commit({self.shell: b'next shell'})
        with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
            ui.check_transition(self.repo, self.a, self.b, self.version, next_styles=d)
        self.check(c, d)
        receipt, files = ui.package(self.repo, c, d, styles=True)
        self.assertEqual((receipt['base'], receipt['source']), (c, d))
        self.assertEqual(files['manager3.css'], b'next shell')
        self.assertEqual(files['reader.css'], b'active inbox')
        self.assertEqual(ui.verify(self.repo, self.a, self.b, self.out, styles=True)['version'], self.version)

    def test_compatible_under_an_overlay_does_not_prove_css_adoption(self):
        c = self.commit({'other.php': b'unrelated', self.inbox: self.inbox.encode()})
        d = self.commit({self.shell: b'next shell'})
        ui.check_transition(self.repo, self.a, self.b, self.version, next_core=c)
        with self.assertRaisesRegex(ValueError, 'did not adopt'):
            self.check(c, d)

    def test_equal_css_from_a_sibling_does_not_prove_source_ancestry(self):
        tree = self.git('rev-parse', self.b + '^{tree}')
        c = self.git('commit-tree', tree, '-p', self.a, '-m', 'sibling')
        d = self.commit({self.shell: b'next shell'})
        sibling_d = self.git('commit-tree', d + '^{tree}', '-p', c, '-m', 'shell')
        with self.assertRaisesRegex(ValueError, 'stale'):
            self.check(c, sibling_d)

    def test_no_implicit_inbox_rollback_after_rebase(self):
        c = self.commit({'other.php': b'unrelated'})
        d = self.commit({self.shell: b'next shell', self.inbox: self.inbox.encode()})
        with self.assertRaisesRegex(ValueError, 'rollback'):
            self.check(c, d)

    def test_reject_stale_version_or_damaged_receipt(self):
        c = self.commit({'other.php': b'unrelated'})
        d = self.commit({self.shell: b'next shell'})
        active = self.version
        self.version = ui.package(self.repo, c, d, styles=True)[0]['version']
        with self.assertRaisesRegex(ValueError, 'version mismatch'):
            self.check(c, d)
        self.version = active
        (self.out / 'receipt.json').write_bytes(b'{}')
        with self.assertRaisesRegex(ValueError, 'unexpected Manager3 package bytes'):
            self.check(c, d)

    def test_script_change_requires_a_new_review(self):
        c = self.commit({'manager3/manager3-inbox.mjs': b'changed'})
        d = self.commit({self.shell: b'next shell'})
        with self.assertRaisesRegex(ValueError, 'incompatible Manager3 CORE'):
            self.check(c, d)


if __name__ == '__main__':
    unittest.main()
