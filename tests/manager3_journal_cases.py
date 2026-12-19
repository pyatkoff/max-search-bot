"""Private Linux fixtures for the shared, read-only rotation observer."""
from datetime import datetime, timedelta, timezone
import fcntl
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import run_manager3_build_source as build
from manager3_build_source import _digest
import manager3_ui_journal as journal
import manager3_ui_package as ui
from manager3_ui_pair import _operation

BUNDLED = 'bundled'


class JournalCases(unittest.TestCase):
    def setUp(self):
        fixture = self.fixture = build.Source()
        self.addCleanup(fixture.doCleanups)
        fixture.setUp()
        # Use a detached local clone next to the temporary private tree.
        self.base = fixture.base
        self.a = self.pack(fixture.commit(ui.INTERFACE['reader.css']))
        self.b = self.pack(fixture.commit(ui.INTERFACE['reader.js']))
        fixture.git('checkout', '-q', '--detach', self.base)
        self.clean = fixture.commit('unrelated.txt')
        self.bad = fixture.commit('manager3/manager3-session.mjs')
        local = tempfile.TemporaryDirectory()
        self.addCleanup(local.cleanup)
        self.app = Path(local.name).resolve() / 'app'
        self.app.mkdir(parents=True)
        ui.git(self.app, 'clone', '-q', '--no-local', str(fixture.repo), '.')
        ui.git(self.app, 'checkout', '-q', '--detach', self.base)
        private = self.app.parent / 'max-search-bot-private-logs'
        self.registry = private / 'manager3-ui-releases'
        self.history = private / 'manager3-ui-operations'
        self.available = self.history / 'available'
        self.pending = self.history / 'pending'
        self.available.mkdir(parents=True)
        self.registry.mkdir()
        self.current = self.registry / 'current'
        self.lock = (self.registry / 'operation.lock').open('xb')
        self.addCleanup(self.lock.close)
        self.fd = self.lock.fileno()
        fcntl.flock(self.fd, fcntl.LOCK_EX)

    def pack(self, source, base=None):
        receipt, files = ui.package(self.fixture.repo, base or self.base, source, interface=True)
        return receipt, files

    def stage(self, package):
        receipt, files = package
        folder = self.registry / receipt['version']
        if not folder.exists():
            folder.mkdir()
            for name, data in files.items():
                (folder / name).write_bytes(data)

    def version(self, package):
        return package[0]['version'] if package else BUNDLED

    def read(self, **kw):
        return journal.observe(self.app, self.fd, installed=kw.pop('installed', self.base), **kw)

    def record(self, directory, data):
        directory.mkdir(exist_ok=True)
        operation = directory / 'operation.json'
        operation.write_bytes(data)
        operation.chmod(0o600)
        return operation

    def legacy(self):
        self.stage(self.a)
        version = self.version(self.a)
        for before, after in ((BUNDLED, version), (version, BUNDLED)):
            self.record(self.history / ('confirmed-' + after), _operation(before, after, 'd' * 64))

    def command(self, index, package, previous=None, action='publish', **changes):
        stamp = datetime(2026, 1, 1, tzinfo=timezone.utc) + timedelta(minutes=index)
        p = dict(**package[0], pr=18, slot=dict(comment_id=123, owner_id=456,
                 updated_at=stamp.strftime('%Y-%m-%dT%H:%M:%SZ')), merge='c' * 40,
                 record_sha256='e' * 64, action=action, run_id=str(index), previous=self.version(previous))
        p.update(changes)
        active, target = p['previous'], p['version']
        if action == 'restore':
            active, target = target, active
        elif action == 'retire':
            target = BUNDLED
        intent = dict(operation='manager3_interface_rotation', action=action, run_id=p['run_id'],
                      publisher_sha256=_digest({k: p[k] for k in journal.OWNER}), active=active, target=target,
                      installed=p['base'], source=p['source'], merge=p['merge'], review_sha256='b' * 64,
                      record_sha256=p['record_sha256'], revoked=False)
        return intent, p

    def rotate(self, index, package, previous=None, action='publish'):
        intent, publisher = self.command(index, package, previous, action)
        installed = publisher['base']

        def read(**kw):
            return self.read(installed=installed, **kw)

        before = read()
        data = journal.next_operation(before, intent, publisher)
        self.available.rename(self.pending)
        self.record(self.pending, data)
        self.stage(package)
        with self.assertRaises(ValueError):
            read()
        self.assertEqual(read(pending=data).active, intent['active'])
        with self.assertRaises(ValueError):
            read(pending=data, switched=True)
        if self.current.is_symlink():
            self.current.unlink()
        if intent['target'] != BUNDLED:
            self.current.symlink_to(self.registry / intent['target'])
        self.assertEqual(read(pending=data, switched=True).active, intent['target'])
        with self.assertRaises(ValueError):
            read(pending=data + b' ', switched=True)
        directory = self.history / f'confirmed-rotation-{before.sequence+1:08d}'
        self.pending.rename(directory)
        with self.assertRaises(ValueError):
            read()
        self.assertEqual(read(confirmed=data).sequence, before.sequence + 1)
        self.available.mkdir()
        self.assertEqual(read().active, intent['target'])
        return directory / 'operation.json'

    def test_closed_legacy_pair_repeated_publish_and_reverse_order(self):
        self.assertEqual(ui.INTERFACE_CORE, journal.INTERFACE_CORE)
        self.assertEqual(tuple(ui.INTERFACE), journal.ASSETS)
        self.legacy()
        with patch.object(journal, '_git', side_effect=AssertionError('Git under writer lock')):
            initial = self.read()
            self.rotate(1, self.a)
            self.rotate(2, self.b, self.a)
            self.rotate(3, self.b, self.a, 'restore')
            self.rotate(4, self.a, action='restore')
            self.rotate(5, self.a)
            self.rotate(6, self.b, self.a)
            final = self.read()
            self.assertEqual((final.sequence, final.active), (6, self.version(self.b)))
            self.assertEqual(final.assets[self.version(self.a)], json.loads(self.a[1]['manifest.json'])['assets'])
            self.assertEqual(final, self.read())
            self.assertNotEqual(initial.tip, final.tip)

    def test_pending_replay_wrong_owner_and_rollback_target(self):
        self.rotate(1, self.a)
        self.rotate(2, self.b, self.a)
        snapshot = self.read()
        changed = dict(snapshot.slot, owner_id=789, updated_at='2026-01-02T10:01:00Z')
        for args in (self.command(3, self.b, action='restore'),
                     self.command(3, self.b, self.a, 'restore', pr=19),
                     self.command(3, self.b, self.a, 'restore', run_id='1'),
                     self.command(3, self.b, self.a, 'restore', slot=changed),
                     self.command(3, self.b, self.a, 'restore', slot=snapshot.slot),
                     self.command(3, self.b, self.a, 'restore', merge='0' * 40),
                     self.command(3, self.a, self.b, version='0' * 64 + '-' + '0' * 64)):
            with self.assertRaises(ValueError):
                journal.next_operation(snapshot, *args)

    def test_confirmation_chain_gap_and_exact_record(self):
        first = self.rotate(1, self.a)
        second = self.rotate(2, self.b, self.a)
        original = first.read_bytes()
        first.write_bytes(original + b' ')
        with self.assertRaises(ValueError):
            self.read()
        first.write_bytes(original)
        first.chmod(0o644)
        with self.assertRaises(ValueError):
            self.read()
        first.chmod(0o600)
        # Replacing a historical record with a different internally valid
        # operation must invalidate the parent digest of its successor.
        data = json.loads(original)
        data['intent']['run_id'] = '12345'
        data['intent_sha256'] = _digest(data['intent'])
        first.write_bytes(journal._wire(data))
        with self.assertRaises(ValueError):
            self.read()
        first.write_bytes(original)
        second.parent.rename(self.history / 'confirmed-rotation-00000003')
        with self.assertRaises(ValueError):
            self.read()

    def test_registry_drift_and_aliases(self):
        self.legacy()
        self.rotate(1, self.b)
        snapshot = self.read()
        for package in (self.a, self.b):
            for name, data in package[1].items():
                path = self.registry / self.version(package) / name
                path.write_bytes(data + b' ')
                with self.assertRaises(ValueError):
                    self.read()
                path.write_bytes(data)
        self.assertNotEqual(snapshot.identities, self.read().identities)
        path = self.registry / self.version(self.a) / 'reader.js'
        copy = self.app / 'outside'
        os.link(path, copy)
        with self.assertRaises(ValueError):
            self.read()
        path.unlink()
        path.symlink_to(copy)
        with self.assertRaises(ValueError):
            self.read()

    def test_dangling_pointer_unknown_directory_and_ambiguous_slot(self):
        self.stage(self.a)
        with self.assertRaises(ValueError):
            self.read()
        self.legacy()
        for directory in (self.registry / 'pending.json', self.history / 'pending',
                          self.history / 'unknown', self.available / 'stale'):
            directory.mkdir()
            with self.assertRaises(ValueError):
                self.read()
            directory.rmdir()
        self.current.symlink_to(self.registry / self.version(self.a))
        with self.assertRaises(ValueError):
            self.read()
        self.current.unlink()
        self.rotate(1, self.a)
        self.current.unlink()
        with self.assertRaises((ValueError, OSError)):
            self.read()
        self.current.symlink_to(self.version(self.a))
        with self.assertRaises(ValueError):
            self.read()

    def test_descriptor_mode_and_live_read(self):
        self.rotate(1, self.a)
        with (self.registry / 'operation.lock').open('rb') as second:
            with self.assertRaises(ValueError):
                journal.observe(self.app, second.fileno(), installed=self.base)
        with self.assertRaises(ValueError):
            self.read(candidate=self.clean)
        fcntl.flock(self.fd, fcntl.LOCK_SH)
        with self.assertRaises(ValueError):
            self.read()
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        real = journal._Read.finish

        def during_finish(reader, private):
            self.current.unlink()
            self.current.symlink_to(self.registry / self.version(self.a))
            return real(reader, private)

        with patch.object(journal._Read, 'finish', during_finish), self.assertRaises(ValueError):
            self.read()

    def test_legacy_pair_is_sealed_by_first_rotation(self):
        self.legacy()
        self.rotate(1, self.b)
        prior = self.history / 'confirmed-bundled/operation.json'
        prior.write_bytes(_operation(self.version(self.a), BUNDLED, '8' * 64))
        with self.assertRaises(ValueError):
            self.read()

    def test_lost_lock_at_end_of_snapshot(self):
        self.rotate(1, self.a)
        real = journal._Read.finish

        def release(reader, private):
            state = real(reader, private)
            fcntl.flock(self.fd, fcntl.LOCK_UN)
            return state

        with patch.object(journal._Read, 'finish', release), self.assertRaises(ValueError):
            self.read()

    def test_retire_rebuilt_active_after_app_upgrade_and_start_again(self):
        self.rotate(1, self.a)
        self.rotate(2, self.b, self.a)
        with self.assertRaises(ValueError):
            journal.next_operation(self.read(), *self.command(3, self.a, self.b, 'retire'))
        self.fixture.git('checkout', '-q', '--detach', self.clean)
        ui.git(self.app, 'checkout', '-q', '--detach', self.clean)
        fresh_a = self.pack(self.fixture.commit(ui.INTERFACE['reader.css']), self.clean)
        fresh_b = self.pack(self.fixture.commit(ui.INTERFACE['reader.js']), self.clean)
        self.rotate(3, fresh_b, self.b, 'retire')
        retired = self.read(installed=self.clean)
        self.assertEqual((retired.stack, retired.active), ((), BUNDLED))
        self.assertEqual(retired.assets[self.version(self.b)], retired.assets[self.version(fresh_b)])
        self.assertEqual(len(retired.assets), 3)
        with self.assertRaises(ValueError):
            journal.next_operation(retired, *self.command(4, fresh_b, self.b, 'retire'))
        self.rotate(4, fresh_a)
        self.rotate(5, fresh_a, action='restore')

    def test_retire_rejects_different_content_under_reservation_and_in_history(self):
        self.rotate(1, self.a)
        ui.git(self.app, 'checkout', '-q', '--detach', self.clean)
        self.fixture.git('checkout', '-q', '--detach', self.clean)
        changed = self.pack(self.fixture.commit(ui.INTERFACE['reader.js']), self.clean)
        args = self.command(2, changed, self.a, 'retire')
        data = journal.next_operation(self.read(installed=self.clean), *args)
        self.available.rename(self.pending)
        self.record(self.pending, data)
        self.stage(changed)
        with self.assertRaises(ValueError):
            self.read(installed=self.clean, pending=data)
        self.pending.rename(self.history / 'confirmed-rotation-00000002')
        self.current.unlink()
        self.available.mkdir()
        with self.assertRaises(ValueError):
            self.read(installed=self.clean)

    def test_compatible_app_preserves_active_then_accepts_fresh_build(self):
        self.rotate(1, self.a)
        fcntl.flock(self.fd, fcntl.LOCK_SH)
        before = self.read(candidate=self.clean)
        with self.assertRaises(ValueError):
            self.read(candidate=self.bad)
        ui.git(self.app, 'checkout', '-q', '--detach', self.clean)
        self.assertEqual(self.read(installed=self.clean, candidate=self.clean).identities, before.identities)
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        self.fixture.git('checkout', '-q', '--detach', self.clean)
        new = self.pack(self.fixture.commit(ui.INTERFACE['reader.js']), self.clean)
        self.rotate(2, new, self.a)
        self.rotate(3, new, self.a, 'restore')
        path = self.app / 'manager3/manager3-session.mjs'
        path.write_bytes(path.read_bytes() + b'\n')
        with self.assertRaises(ValueError):
            self.read(installed=self.clean)


if __name__ == '__main__':
    unittest.main()
