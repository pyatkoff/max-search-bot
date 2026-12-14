"""Offline proof of CSS continuity across a compatible CORE update."""
from pathlib import Path
import fcntl
import json
from unittest import mock
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
import manager3_ui_package as ui
import manager3_ui_snapshot as snapshot
from manager3_ui_snapshot import ExpectedStyles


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

    def registry(self):
        root = self.repo.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        root.mkdir(parents=True)
        (self.out / self.version).rename(root / self.version)
        self.pointer = root / 'current'
        self.lock = root / 'operation.lock'
        self.lock.touch()
        self.active = ExpectedStyles.prepare(self.repo, self.b, active=(self.a, self.b, self.version))
        self.bundled = ExpectedStyles.prepare(self.repo, self.b, active=None)
        return root

    def test_snapshot_requires_this_exact_open_exclusive_lock(self):
        self.registry()
        with self.lock.open('rb') as writer, self.lock.open('rb') as other:
            fd = writer.fileno()
            for mode in (fcntl.LOCK_UN, fcntl.LOCK_SH):
                fcntl.flock(fd, mode)
                with self.assertRaisesRegex(ValueError, 'exclusive'):
                    self.bundled.verify_locked(self.repo, fd)
            fcntl.flock(fd, fcntl.LOCK_EX)
            self.bundled.verify_locked(self.repo, fd)
            with self.assertRaisesRegex(ValueError, 'exclusive'):
                self.bundled.verify_locked(self.repo, other.fileno())
            with self.assertRaises(BlockingIOError):
                fcntl.flock(other, fcntl.LOCK_SH | fcntl.LOCK_NB)
            self.lock.rename(self.lock.with_suffix('.old'))
            self.lock.touch()
            with self.assertRaisesRegex(ValueError, 'invalid Manager3 lock'):
                self.bundled.verify_locked(self.repo, fd)

    def test_snapshot_rechecks_pointer_pending_and_pair_without_git(self):
        root = self.registry()
        with self.lock.open('rb') as writer, mock.patch.object(ui, 'git', side_effect=AssertionError):
            fd = writer.fileno()
            fcntl.flock(fd, fcntl.LOCK_EX)
            self.bundled.verify_locked(self.repo, fd)
            with self.assertRaisesRegex(ValueError, 'pointer'):
                self.active.verify_locked(self.repo, fd)
            self.pointer.symlink_to(root / self.version)
            self.active.verify_locked(self.repo, fd)
            with self.assertRaisesRegex(ValueError, 'pointer'):
                self.bundled.verify_locked(self.repo, fd)
            pending = root / 'pending.json'
            pending.symlink_to('missing')
            with self.assertRaisesRegex(ValueError, 'pending'):
                self.active.verify_locked(self.repo, fd)
            pending.unlink()
            for path in (root / self.version / 'manifest.json', root / self.version / 'manager3.css',
                         root / self.version / 'reader.css', self.repo / self.inbox, self.repo / ui.CORE[0]):
                with self.subTest(file=path):
                    data = path.read_bytes()
                    path.write_bytes(data + b'!')
                    with self.assertRaisesRegex(ValueError, 'bytes'):
                        self.active.verify_locked(self.repo, fd)
                    path.write_bytes(data)
            self.active.verify_locked(self.repo, fd)
            (root / self.version / 'reader.css').unlink()
            with self.assertRaises(FileNotFoundError):
                self.active.verify_locked(self.repo, fd)

    def test_snapshot_catches_change_during_verification(self):
        root = self.registry()
        self.pointer.symlink_to(root / self.version)
        with self.lock.open('rb') as writer:
            fcntl.flock(writer, fcntl.LOCK_EX)
            original = snapshot._same
            def changed(path, data):
                original(path, data)
                if path.name == 'manifest.json':
                    self.pointer.unlink()
            with mock.patch.object(snapshot, '_same', changed):
                with self.assertRaisesRegex(ValueError, 'changed Manager3 pointer'):
                    self.active.verify_locked(self.repo, writer.fileno())

    def test_snapshot_needs_exact_installed_commit_even_when_bundled(self):
        for installed in ('HEAD', self.b + '^{tree}', self.git('rev-parse', 'HEAD^{tree}'), self.b[:8]):
            for active in (None, (self.a, self.b, self.version)):
                with self.subTest(installed=installed, active=active):
                    with self.assertRaisesRegex(ValueError, 'installed commit'):
                        ExpectedStyles.prepare(self.repo, installed, active=active)

    def test_snapshot_needs_trusted_source_version_and_compatible_core(self):
        with self.assertRaisesRegex(ValueError, 'version mismatch'):
            ExpectedStyles.prepare(self.repo, self.b, active=(self.a, self.b, 'unknown'))
        with self.assertRaises(subprocess.CalledProcessError):
            ExpectedStyles.prepare(self.repo, self.b, active=(self.a, 'f' * 40, self.version))
        c = self.commit({ui.CORE[0]: b'new template'})
        with self.assertRaisesRegex(ValueError, 'incompatible'):
            ExpectedStyles.prepare(self.repo, c, active=(self.a, self.b, self.version))


if __name__ == '__main__':
    unittest.main()
