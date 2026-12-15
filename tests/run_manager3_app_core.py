"""One local APP publisher, both retained UI directions. No remote or deployment commands."""
from contextlib import ExitStack
from dataclasses import replace
import fcntl
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import run_manager3_ui_pair as fixture
import deploy_app_writer_state as writer
import manager3_ui_pair as pair
from manager3_build_source import _check_installation
from manager3_ui_snapshot import ExpectedStyles


class AppCore(unittest.TestCase):
    def setUp(self):
        stack = ExitStack()
        self.addCleanup(stack.close)
        top = Path(stack.enter_context(tempfile.TemporaryDirectory())).resolve()
        app = self.app = top / 'www/app'
        app.mkdir(parents=True)
        self.private = app.parent / 'max-search-bot-private-logs'
        self.state = self.private / 'app-writer-state.json'
        self.history = self.private / 'manager3-ui-operations'
        (self.history / 'available').mkdir(parents=True)
        registry = self.registry = self.private / 'manager3-ui-releases'
        monitor = top / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'
        self.fds = {}
        for key, path in (('app_fd', monitor), ('hotel_fd', self.private / 'hotel-catalogue-releases/operation.lock'),
                          ('style_fd', self.private / 'manager2-style-releases/operation.lock'),
                          ('fd', registry / 'operation.lock')):
            path.parent.mkdir(parents=True)
            path.touch()
            desc = stack.enter_context(path.open('rb')).fileno()
            self.fds[key] = desc

        local = fixture.fixtures.Source()
        local.repo = app
        local.git('init', '-q', '--template=')
        paths = (*pair.ui.INTERFACE_CORE, *pair.READ_API)
        for name in (*paths, 'migrations/001.php', 'tools/example.py', 'config/example.php'):
            path = app / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(name.encode())
        self.base = local.commit()
        self.candidate = local.commit('tools/example.py')
        self.git = local.git
        self.git('checkout', '-q', '--detach', self.base)
        self.candidate_repo = top / 'candidate'
        self.candidate_repo.mkdir()
        pack = pair.ui.git(app, 'pack-objects', '--stdout', '--revs', input=(self.candidate + '\n').encode())
        pair.ui.git(self.candidate_repo, 'init', '-q', '--template=')
        pair.ui.git(self.candidate_repo, 'unpack-objects', '-q', input=pack)
        pair.ui.git(self.candidate_repo, 'checkout', '-q', '--detach', self.candidate)
        record = fixture.fixture_record(self.base)
        core = tuple(pair.ui.read_blobs(app, self.base, paths).items())

        def version(n):
            receipt = (self.base, n * 40, n * 64 + '-' + self.base)
            files = tuple((name, (n + name).encode()) for name in pair.ui.INTERFACE)
            expected = ExpectedStyles(self.base, receipt, files, core)
            return pair.ReceivedSwitch(expected, pair._digest(record), n * 64, n * 40, lambda: record)

        self.ready = pair.ReceivedPair(version('1'), version('2'), '3' * 64)
        fixture.Pair().stage_pair(self.ready, registry)
        self.publish(self.base)

    def acquire(self):
        for fd in self.fds.values():
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def publish(self, sha):
        self.state.unlink(missing_ok=True)
        writer.publish(self.app, sha, 'PENDING: 0\nCHECKSUM_MISMATCH: 0\n')

    def first(self, reverse=False):
        from manager3_app_core import prepare_first_switch
        switch = self.ready.current
        plan = prepare_first_switch(switch, self.app)
        version = switch.expected.receipt[2]
        if reverse:
            (self.registry / 'current').symlink_to(self.registry / version)
        args = dict(active=version if reverse else 'bundled', target='bundled' if reverse else version,
                    publisher_sha256='e' * 64)
        return plan, args, plan.intent(**args)

    def reserve(self, intent):
        slot = (self.history / 'available').rename(self.history / 'pending')
        record = slot / 'operation.json'
        record.write_bytes(pair._operation(intent['active'], intent['target'], pair._digest(intent)))
        return record

    def test_first_activation_and_return_require_independent_fresh_intent(self):
        for reverse in (False, True):
            with self.subTest(rollback=reverse):
                plan, args, intent = self.first(reverse)
                self.acquire()
                with patch('subprocess.Popen', side_effect=AssertionError('process under lock')):
                    def capture():
                        return plan.capture(self.app, **self.fds, **args, read_intent=lambda: intent)

                    window = capture()
                    with self.assertRaises((ValueError, FileNotFoundError)):
                        window.check_reserved()
                    record = self.reserve(intent)
                    before = record.stat()
                    reserved = window.check_reserved()
                    self.assertEqual(reserved.intent_sha256, pair._digest(intent))
                    self.assertEqual(record.stat().st_ctime_ns, before.st_ctime_ns)
                    with self.assertRaises(ValueError):
                        capture()
                    for name, value in (('publisher_sha256', 'd'*64), ('target', args['active']),
                                        ('installed', self.candidate), ('revoked', True)):
                        original = intent[name]
                        intent[name] = value
                        with self.assertRaises(ValueError):
                            window.check_reserved()
                        intent[name] = original
                    original = record.read_bytes()
                    record.write_bytes(original + b' ')
                    with self.assertRaises(ValueError):
                        window.check_reserved()
                    record.write_bytes(original)
                    (self.history / 'pending').rename(self.history / ('confirmed-' + args['target']))
                    (self.history / 'available').mkdir()
                    with self.assertRaises(ValueError):
                        capture()
                    self.assertEqual((self.registry / 'current').is_symlink(), reverse)
                for desc in self.fds.values():
                    fcntl.flock(desc, fcntl.LOCK_UN)

    def test_reserved_slot_must_be_the_one_observed_before_the_attempt(self):
        plan, args, intent = self.first()
        self.acquire()
        window = plan.capture(self.app, **self.fds, **args, read_intent=lambda: intent)
        (self.history / 'available').rename(self.history / 'old')
        (self.history / 'available').mkdir()
        self.reserve(intent)
        with self.assertRaisesRegex(ValueError, 'foreign'):
            window.check_reserved()

    def test_last_read_may_revoke_or_change_staged_files(self):
        plan, args, intent = self.first()
        self.acquire()
        def decide():
            if interrupt and next(interrupt):
                return change()
            return intent
        interrupt = None
        window = plan.capture(self.app, **self.fds, **args, read_intent=decide)
        self.reserve(intent)
        def change():
            return dict(intent, revoked=True)
        interrupt = iter((False, False, True))
        with self.assertRaisesRegex(ValueError, 'intent'):
            window.check_reserved()
        def change():
            (self.registry / args['target'] / 'reader.js').write_bytes(b'changed')
            return intent
        interrupt = iter((False, False, True))
        with self.assertRaisesRegex(ValueError, 'different'):
            window.check_reserved()

    def test_result_binds_the_original_pending_record_and_retained_files(self):
        for reverse in (False, True):
            with self.subTest(rollback=reverse):
                plan, args, intent = self.first(reverse)
                self.acquire()
                window = plan.capture(self.app, **self.fds, **args, read_intent=lambda: intent)
                record = self.reserve(intent)
                reserved = window.check_reserved()
                pointer = self.registry / 'current'
                with self.assertRaisesRegex(ValueError, 'target'):
                    reserved.observe_result()
                if reverse:
                    pointer.unlink()
                else:
                    pointer.symlink_to(self.registry / args['target'])
                with patch('subprocess.Popen', side_effect=AssertionError('process under lock')):
                    receipt = reserved.observe_result()
                    self.assertFalse(receipt['manager3_admitted'] or receipt['perform_actions'])
                    self.assertEqual(receipt['target'], args['target'])
                    self.assertEqual(receipt['intent_sha256'], pair._digest(intent))
                    intent['revoked'] = True
                    with self.assertRaisesRegex(ValueError, 'intent'):
                        reserved.observe_result()
                    intent['revoked'] = False
                    changed = record if not reverse else self.registry / args['active'] / 'reader.js'
                    original = changed.rename(self.app.parent / 'old-file')
                    changed.write_bytes(original.read_bytes())
                    original.unlink()
                    with self.assertRaises(ValueError):
                        reserved.observe_result()
                    self.assertEqual(pointer.is_symlink(), not reverse)
                    self.assertTrue(record.is_file())
                (self.history / 'pending').rename(self.history / ('confirmed-' + args['target']))
                (self.history / 'available').mkdir()
                pointer.unlink(missing_ok=True)
                for desc in self.fds.values():
                    fcntl.flock(desc, fcntl.LOCK_UN)

    def test_change_to_issuer_requires_review(self):
        from manager3_app_core import prepare
        local = fixture.fixtures.Source()
        local.repo = self.candidate_repo
        changed = local.commit('tools/deploy_app_writer_state.py')
        with self.assertRaisesRegex(ValueError, 'publisher contracts'):
            prepare(self.ready, self.app, local.repo, changed)

    def test_locked_migrations(self):
        from manager3_app_core import prepare
        plan = prepare(self.ready, self.app, self.candidate_repo, self.candidate)
        self.acquire()
        for side in (self.ready.current, self.ready.successor):
            active = side.expected.receipt[2]
            current = self.registry / 'current'
            current.unlink(missing_ok=True)
            current.symlink_to(self.registry / active)
            publisher = '4' * 64
            intent = plan.core._checkout_intent(active, publisher, lambda: None)

            def decision():
                if tamper and not next(tamper):
                    self.state.write_bytes(b'changed')
                return intent

            tamper = None

            def before(**change):
                return plan.before_checkout(self.app, **{**self.fds, **change}, active_version=active,
                                            publisher_sha256=publisher, read_intent=decision)

            with patch('subprocess.Popen', side_effect=AssertionError('subprocess in check')):
                with self.assertRaises(ValueError):
                    before(style_fd=self.fds['hotel_fd'])
                original = self.state.read_bytes()
                self.state.write_bytes(original.replace(b'"pending":0', b'"pending":1'))
                with self.assertRaises(ValueError):
                    before()
                self.state.write_bytes(original)
                observation, window = before()
                self.assertFalse(observation['manager3_admitted'] or observation['perform_actions'])
                with self.assertRaises(ValueError):
                    window.after_migrations()

            self.git('checkout', '-q', '--detach', self.candidate)
            with self.assertRaises(ValueError):
                window.after_migrations()
            self.publish(self.candidate)
            with patch('subprocess.Popen', side_effect=AssertionError('subprocess in check')):
                raw = self.state.read_bytes()
                for bad in (raw.replace(b'"checksum_mismatch":0', b'"checksum_mismatch":1'),
                            raw.replace(b'"pending":0', b'"pending":false'),
                            raw.replace(b'"tools/example.py"', b'"tools/other.py"')):
                    self.state.write_bytes(bad)
                    with self.assertRaises(ValueError):
                        window.after_migrations()
                self.state.write_bytes(raw)
                (self.history / 'pending').mkdir()
                with self.assertRaises(ValueError):
                    window.after_migrations()
                (self.history / 'pending').rmdir()
                # Restoring the journal shape does not restore its identity.
                with self.assertRaises(ValueError):
                    window.after_migrations()
            self.git('checkout', '-q', '--detach', self.base)
            self.publish(self.base)
            _, window = before()
            self.git('checkout', '-q', '--detach', self.candidate)
            self.publish(self.candidate)
            with patch('subprocess.Popen', side_effect=AssertionError('subprocess in check')):
                after = window.after_migrations()
                self.assertFalse(after['manager3_admitted'] or after['perform_actions'])
                self.assertEqual(after['intent_sha256'], observation['intent_sha256'])
                state = json.loads(self.state.read_bytes())
                with self.assertRaises(ValueError):
                    _check_installation(state, pair._digest(state), self.candidate)
                self.assertEqual(current.readlink(), self.registry / active)
                # An open descriptor on the same inode does not own the lock.
                with (self.private / 'hotel-catalogue-releases/operation.lock').open('rb') as alias:
                    different = replace(window, locks=replace(window.locks, hotel_fd=alias.fileno()))
                    with self.assertRaises(ValueError):
                        different.after_migrations()
                # The last authenticated decision must not mask receipt replacement.
                raw = self.state.read_bytes()
                tamper = iter((True, True, False))
                with self.assertRaises(ValueError):
                    window.after_migrations()
                tamper = None
                self.state.write_bytes(raw)
                intent['revoked'] = True
                with self.assertRaises(ValueError):
                    window.after_migrations()
                intent['revoked'] = False
                other = self.registry / intent['retained']['version'] / 'reader.js'
                raw = other.read_bytes()
                other.write_bytes(b'different')
                with self.assertRaises(ValueError):
                    window.after_migrations()
                other.write_bytes(raw)
                with self.assertRaises(ValueError):
                    window.after_migrations()
            self.git('checkout', '-q', '--detach', self.base)
            self.publish(self.base)


if __name__ == '__main__':
    unittest.main()
