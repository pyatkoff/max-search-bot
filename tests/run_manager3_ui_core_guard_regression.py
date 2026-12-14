"""Prove rejection of stale v3 CORE transitions in a disposable Linux checkout."""
from dataclasses import replace
import fcntl
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
from manager3_ui_core_guard import CoreInputs, PreparedCore


class Guard(unittest.TestCase):
    def git(self, *args):
        return ui.git(self.app, '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid',
                      *args).decode().strip()

    def put(self, path, data):
        dest = self.app / path
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(data)

    def commit(self):
        self.git('add', '.')
        self.git('commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.app = Path(tmp.name).resolve() / 'app'
        self.app.mkdir()
        self.git('init', '-q')
        for path in ui.INTERFACE_CORE:
            self.put(path, (ROOT / path).read_bytes())
        self.api = 'manager/manager3-read.php'
        self.put(self.api, b'baseline')
        base = self.commit()
        self.put(ui.INTERFACE['reader.js'], b'/* changed module */')
        source = self.commit()
        self.git('switch', '-q', '--detach', base)
        self.put('public/unrelated.txt', b'unrelated')
        candidate = self.commit()
        self.put(self.api, b'new contract')
        self.changed = self.commit()
        self.git('switch', '-q', '--detach', base)
        build = self.app.parent / 'build'
        version = ui.prepare(self.app, base, source, build, interface=True)['version']
        self.inputs = CoreInputs(base, candidate, (base, source, version))
        self.reg = self.app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        self.reg.mkdir(parents=True)
        self.target = self.reg / version
        (build / version).rename(self.target)
        self.pointer = self.reg / 'current'
        self.pointer.symlink_to(self.target)
        lock = (self.reg / 'operation.lock').open('xb')
        self.addCleanup(lock.close)
        self.fd = lock.fileno()

    def ready(self):
        proof = PreparedCore.prepare(self.app, self.inputs)
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        return proof

    def test_only_unrelated_successor_under_existing_exclusive_lock(self):
        proof = PreparedCore.prepare(self.app, self.inputs)
        with self.assertRaisesRegex(ValueError, 'exclusive'):
            proof.verify_locked(self.fd, lambda: self.inputs)
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        with patch.object(ui, 'package', side_effect=AssertionError):
            proof.verify_locked(self.fd, lambda: self.inputs)
        with (self.reg / 'operation.lock').open('rb') as other, self.assertRaises(BlockingIOError):
            fcntl.flock(other, fcntl.LOCK_SH | fcntl.LOCK_NB)

    def test_no_overlay_adoption_or_indirect_contract_change(self):
        for candidate in (self.changed, self.inputs.active[1], 'HEAD', self.inputs.installed):
            with self.subTest(candidate=candidate), self.assertRaises(ValueError):
                PreparedCore.prepare(self.app, replace(self.inputs, candidate=candidate))

    def test_recheck_inputs_including_different_source_with_identical_version(self):
        proof = self.ready()
        base, source, version = self.inputs.active
        sibling = self.git('commit-tree', source + '^{tree}', '-p', base, '-m', 'equivalent source')
        self.assertEqual(version, ui.package(self.app, base, sibling, interface=True)[0]['version'])
        for changed in (replace(self.inputs, candidate=self.changed), replace(self.inputs, installed=source),
                        replace(self.inputs, active=(base, sibling, version)), None):
            for sequence in ([changed], [self.inputs, changed]):
                with self.subTest(changed=changed), self.assertRaisesRegex(ValueError, 'stale'):
                    proof.verify_locked(self.fd, iter(sequence).__next__)

    def test_pending_pointer_or_payload_drift(self):
        proof = self.ready()
        pending = self.reg / 'pending.json'
        pending.symlink_to('missing')
        with self.assertRaises(ValueError):
            proof.verify_locked(self.fd, lambda: self.inputs)
        pending.unlink()
        js = self.target / 'reader.js'
        js.write_bytes(b'other')
        with self.assertRaises(ValueError):
            proof.verify_locked(self.fd, lambda: self.inputs)

    def test_rollback_or_replaced_lock_cancels_a_prepared_check(self):
        proof = self.ready()
        self.pointer.unlink()
        with self.assertRaisesRegex(ValueError, 'pointer'):
            proof.verify_locked(self.fd, lambda: self.inputs)
        self.pointer.symlink_to(self.target)
        lock = self.reg / 'operation.lock'
        lock.rename(self.reg / 'former')
        lock.touch()
        with self.assertRaisesRegex(ValueError, 'lock'):
            proof.verify_locked(self.fd, lambda: self.inputs)

    def test_same_target_replacement_is_stale(self):
        proof = self.ready()
        replacement = self.reg / 'other'
        replacement.symlink_to(self.target)
        replacement.replace(self.pointer)
        with self.assertRaises(ValueError):
            proof.verify_locked(self.fd, lambda: self.inputs)

    def test_staged_contract_hidden_by_restored_working_bytes(self):
        proof = self.ready()
        self.put(self.api, b'other contract')
        self.git('add', self.api)
        self.put(self.api, b'baseline')
        with self.assertRaisesRegex(ValueError, 'dirty'):
            proof.verify_locked(self.fd, lambda: self.inputs)

    def test_change_in_intervening_core_still_requires_review(self):
        self.git('switch', '-q', '--detach', self.changed)
        self.put('public/next.txt', b'another change')
        candidate = self.commit()
        self.git('switch', '-q', '--detach', self.changed)
        with self.assertRaisesRegex(ValueError, 'contracts'):
            PreparedCore.prepare(self.app, replace(self.inputs, installed=self.changed, candidate=candidate))

    def test_keep_v3_across_two_unrelated_cores(self):
        self.git('switch', '-q', '--detach', self.inputs.candidate)
        self.put('public/next.txt', b'another change')
        candidate = self.commit()
        self.git('switch', '-q', '--detach', self.inputs.candidate)
        self.inputs = replace(self.inputs, installed=self.inputs.candidate, candidate=candidate)
        self.ready().verify_locked(self.fd, lambda: self.inputs)

    def test_dirty_checkout_and_moved_head(self):
        proof = self.ready()
        for path in (self.api, 'services/added.php', ui.LOADER[0]):
            self.put(path, b'uncommitted')
            with self.subTest(path=path), self.assertRaises(ValueError):
                proof.verify_locked(self.fd, lambda: self.inputs)
            if path == 'services/added.php':
                (self.app / path).unlink()
            else:
                self.git('restore', '--', path)
        self.git('switch', '-q', '--detach', self.inputs.candidate)
        with self.assertRaisesRegex(ValueError, 'checkout'):
            proof.verify_locked(self.fd, lambda: self.inputs)


if __name__ == '__main__':
    unittest.main()
