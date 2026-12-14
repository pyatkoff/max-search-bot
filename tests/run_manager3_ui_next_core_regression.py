"""Local Git, PHP and flock fixtures for the first APP after a Manager3 v3 switch."""
import fcntl
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
import manager3_ui_preflight as reader
from manager3_ui_next_core import prepare_next_core, verify_next_core


class NextCoreTest(unittest.TestCase):
    def git(self, *args):
        return ui.git(self.app, '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid',
                      *args).decode().strip()

    def commit(self):
        self.git('add', '.')
        self.git('commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        home = Path(tmp.name).resolve()
        self.app = home / 'app'
        self.app.mkdir()
        self.git('init', '-q')
        for path in ui.INTERFACE_CORE:
            target = self.app / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes((ROOT / path).read_bytes())
        self.base = self.commit()
        for path in ui.INTERFACE.values():
            with (self.app / path).open('ab') as stream:
                stream.write(b'\n/* local v3 */\n')
        self.source = self.commit()
        self.tree = self.git('rev-parse', 'HEAD^{tree}')
        self.merge = self.git('commit-tree', self.tree, '-p', self.base, '-p', self.source, '-m', 'merge')
        self.git('switch', '-q', '--detach', self.merge)
        (self.app / 'unrelated.txt').write_text('new APP')
        self.adopt = self.commit()
        self.git('switch', '-q', '--detach', self.merge)
        (self.app / 'unrelated.txt').write_text('new APP')
        self.git('restore', '--source', self.base, '--', *ui.INTERFACE.values())
        self.retain = self.commit()
        self.git('switch', '-q', '--detach', self.base)
        private = home / 'max-search-bot-private-logs'
        private.mkdir()
        self.registry = private / 'manager3-ui-releases'
        receipt = ui.prepare(self.app, self.base, self.source, self.registry, interface=True)
        self.version = receipt['version']
        self.active = self.base, self.source, self.version
        self.directory = self.registry / self.version
        self.pointer = self.registry / 'current'
        self.pointer.symlink_to(self.directory)
        self.lock = (self.registry / 'operation.lock').open('xb')
        self.addCleanup(self.lock.close)
        self.fd = self.lock.fileno()
        fcntl.flock(self.fd, fcntl.LOCK_EX)

    def verify(self, candidate=None):
        return verify_next_core(self.app, self.active, self.merge, candidate or self.adopt, self.fd)

    def exercise(self, candidate, mode):
        package = {name: (self.directory / name).read_bytes() for name in ui.INTERFACE}
        receipt = (self.registry / 'receipt.json').read_bytes()
        plan = self.verify(candidate)
        self.assertEqual((plan.mode, plan.active, plan.application_sha, plan.repository_sha, plan.candidate_sha),
                         (mode, self.active, self.base, self.merge, candidate))
        self.assertEqual(self.git('rev-parse', 'HEAD'), self.base)
        self.assertEqual(self.git('status', '--porcelain'), '')
        self.assertEqual((self.registry / 'receipt.json').read_bytes(), receipt)
        self.assertEqual(self.pointer.readlink(), self.directory)
        # Simulate the final state only in this disposable checkout. A real
        # writer would need its own atomicity, recovery and release checks.
        fcntl.flock(self.fd, fcntl.LOCK_UN)
        self.assertEqual(reader._observe(self.app, package, self.version), package)
        if mode == 'adopt':
            self.pointer.unlink()
        self.git('switch', '-q', '--detach', candidate)
        self.assertEqual(reader._observe(self.app, package, self.version if mode == 'retain' else None), package)
        for name, data in package.items():
            url = f'{reader.ENDPOINT}?asset={name}&release={self.version}'
            self.assertEqual(reader._php(self.app, url), data)

    def test_exact_adoption_includes_the_same_bundled_reader_and_keeps_old_urls(self):
        self.exercise(self.adopt, 'adopt')

    def test_unchanged_core_can_retain_the_verified_pointer(self):
        self.exercise(self.retain, 'retain')

    def test_release_and_writer_must_describe_the_real_checkout(self):
        plan = self.verify()
        release = {'application_sha': self.base, 'repository_sha': self.merge}
        status = {'sha': self.base, 'repository_release': release}
        writer = {'app_sha': self.base}
        plan.check_release(status, writer)
        for item, name, wrong in ((status, 'sha', self.merge), (writer, 'app_sha', self.adopt),
                                  (release, 'application_sha', self.source), (release, 'repository_sha', self.base)):
            with self.subTest(field=name), patch.dict(item, {name: wrong}), self.assertRaises(ValueError):
                plan.check_release(status, writer)
        self.git('switch', '-q', '--detach', self.merge)
        with self.assertRaisesRegex(ValueError, 'HEAD'):
            self.verify()

    def test_no_same_tree_sibling_wrong_merge_or_stale_commit(self):
        sibling = self.git('commit-tree', self.tree, '-p', self.base, '-m', 'same bytes')
        alternate = self.git('commit-tree', self.tree, '-p', self.base, '-p', sibling, '-m', 'other source')
        wrong_tree = self.git('commit-tree', self.base + '^{tree}', '-p', self.base, '-p', self.source, '-m', 'bad')
        for merge, candidate in ((self.merge, sibling), (self.merge, self.source), (self.merge, self.merge),
                                 (alternate, self.adopt), (wrong_tree, self.adopt), (self.merge, 'HEAD')):
            with self.subTest(merge=merge, candidate=candidate), self.assertRaises(ValueError):
                prepare_next_core(self.app, self.active, merge, candidate)
        with self.assertRaises(ValueError):
            prepare_next_core(self.app, (self.base, self.source, '0' * 64 + '-' + '0' * 64), self.merge, self.adopt)

    def test_no_partial_adoption_or_change_of_any_bound_file(self):
        for path in ui.INTERFACE_CORE:
            self.git('switch', '-q', '--detach', self.adopt)
            if path in ui.INTERFACE.values():
                self.git('restore', '--source', self.base, '--', path)
            else:
                with (self.app / path).open('ab') as stream:
                    stream.write(b'\n/* different contract */\n')
            changed = self.commit()
            self.git('switch', '-q', '--detach', self.base)
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'incompatible'):
                self.verify(changed)

    def test_recheck_refuses_changed_lock_pointer_pending_or_revocation_marker(self):
        prepared = prepare_next_core(self.app, self.active, self.merge, self.adopt)
        prepared.verify_locked(self.app, self.fd)
        with (self.registry / 'operation.lock').open('rb') as other, self.assertRaises(ValueError):
            prepared.verify_locked(self.app, other.fileno())
        for path in (self.registry / 'pending.json', self.registry / 'revoked', self.directory / 'extra'):
            path.symlink_to('absent')
            with self.subTest(path=path), self.assertRaises(ValueError):
                prepared.verify_locked(self.app, self.fd)
            path.unlink()
        self.pointer.unlink()
        with self.assertRaises(ValueError):
            prepared.verify_locked(self.app, self.fd)
        self.pointer.symlink_to(self.registry / 'wrong')
        with self.assertRaises(ValueError):
            prepared.verify_locked(self.app, self.fd)

    def test_recheck_requires_complete_installed_core_package_and_exact_receipt(self):
        prepared = prepare_next_core(self.app, self.active, self.merge, self.adopt)
        for path in (self.registry / 'receipt.json', self.app / ui.CORE[0], *self.directory.iterdir()):
            data = path.read_bytes()
            path.write_bytes(data + b'!')
            with self.subTest(path=path), self.assertRaises(ValueError):
                prepared.verify_locked(self.app, self.fd)
            path.write_bytes(data)
        (self.directory / 'reader.js').unlink()
        with self.assertRaises(ValueError):
            prepared.verify_locked(self.app, self.fd)

    def test_receipt_replaced_even_with_identical_bytes_during_last_check(self):
        prepared = prepare_next_core(self.app, self.active, self.merge, self.adopt)
        receipt = self.registry / 'receipt.json'
        original = prepared.expected.recheck_first_switch

        def replaced(*args):
            original(*args)
            temporary = self.app.parent / 'replacement'
            temporary.write_bytes(receipt.read_bytes())
            temporary.replace(receipt)

        with patch.object(type(prepared.expected), 'recheck_first_switch', side_effect=replaced):
            with self.assertRaisesRegex(ValueError, 'changed Manager3 release'):
                prepared.verify_locked(self.app, self.fd)


if __name__ == '__main__':
    unittest.main()
