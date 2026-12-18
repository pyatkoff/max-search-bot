"""Exercise only disposable APP locks, writer proofs, UI paths and journal slots."""
from contextlib import contextmanager
from dataclasses import replace
import fcntl
from hashlib import sha256
import os
from pathlib import Path
import unittest
from unittest.mock import patch

import run_manager3_app_core as core
from manager3_app_core import prepare_first_switch
import manager3_app_switch as switch


@contextmanager
def installation():
    case = core.AppCore()
    try:
        case.setUp()
        received = case.ready.current
        base, source, prior = received.expected.receipt
        version = '1' * 64 + '-' + sha256(base.encode()).hexdigest()
        (case.registry / prior).rename(case.registry / version)
        expected = replace(received.expected, receipt=(base, source, version))
        case.plan = prepare_first_switch(replace(received, expected=expected), case.app)
        case.pointer = case.registry / 'current'
        case.operation = case.history / 'pending/operation.json'
        case.version = version
        case.acquire()
        with patch('subprocess.Popen', side_effect=AssertionError('unexpected process under APP locks')):
            yield case
    finally:
        case.doCleanups()


def capture(case, reverse=False):
    args = dict(active=case.version if reverse else 'bundled', target='bundled' if reverse else case.version,
                publisher_sha256=('b' if reverse else 'a') * 64)
    decision = case.plan.intent(**args)
    case.decision = decision
    return case.plan.capture(case.app, **case.fds, **args, read_intent=lambda: decision)


class AppSwitch(unittest.TestCase):
    def check_held(self, case):
        for key in ('app_fd', 'hotel_fd', 'style_fd'):
            with open('/proc/self/fd/' + str(case.fds[key]), 'rb') as other:
                with self.assertRaises(BlockingIOError):
                    fcntl.flock(other, fcntl.LOCK_SH | fcntl.LOCK_NB)

    def test_atomic_roundtrip_holds_outer_locks_and_leaves_both_confirmations(self):
        with installation() as case:
            files = {path: switch._identity(path) for path in (case.registry / case.version).iterdir()}
            for reverse in (False, True):
                window = capture(case, reverse)
                wire = switch._operation(window.active, window.target, switch._digest(case.decision))
                lock = case.registry / 'operation.lock'
                stages = []

                def refresh():
                    self.assertEqual(case.operation.read_bytes(), wire)
                    self.assertEqual(case.operation.stat().st_mode & 0o777, 0o600)
                    self.assertEqual(case.pointer.is_symlink(), reverse)
                    self.assertFalse((case.history / 'available').exists())
                    window.locks.check()
                    stages.append('reserved')
                    return True

                def page():
                    self.check_held(case)
                    with lock.open('rb') as inner:
                        fcntl.flock(inner, fcntl.LOCK_SH | fcntl.LOCK_NB)
                        self.assertEqual(case.pointer.is_symlink(), not reverse)
                        if not reverse:
                            self.assertEqual(case.pointer.readlink(), case.registry / case.version)
                        self.assertEqual(case.operation.read_bytes(), wire)
                        self.assertFalse((case.history / 'available').exists())
                        stages.append('page')
                    return True

                result = switch.execute(window, before_write=refresh)
                self.assertEqual(result.observation['target'], window.target)
                result.observation.clear()
                self.assertEqual(result.observation['phase'], 'first_switch_observation_only')
                window.locks.check()
                confirmed = result.confirm(page)
                self.assertEqual(confirmed, dict(result.observation, phase='first_switch_confirmed'))
                self.assertEqual(stages, ['reserved', 'page'])
                window.locks.check()
                self.assertFalse(case.operation.exists())
                self.assertEqual(os.listdir(case.history / 'available'), [])
                record = case.history / ('confirmed-' + window.target) / 'operation.json'
                self.assertEqual(record.read_bytes(), wire)
                with self.assertRaises(switch.Unknown):
                    result.confirm(self.fail)
                with self.assertRaises(switch.Unknown):
                    switch.execute(window)
            self.assertEqual(set(os.listdir(case.history)), {'available', 'confirmed-' + case.version,
                                                             'confirmed-bundled'})
            self.assertEqual(files, {path: switch._identity(path) for path in files})
            with self.assertRaises(ValueError):
                capture(case)

    def test_return_requires_matching_confirmed_forward_and_keeps_it_unchanged(self):
        for fault in ('missing', 'different', 'reversed', 'extra', 'replaced'):
            with self.subTest(fault=fault), installation() as case:
                switch.execute(capture(case)).confirm(lambda: True)
                prior = case.history / ('confirmed-' + case.version)
                path = prior / 'operation.json'
                if fault == 'missing':
                    prior.rename(case.app.parent / 'old')
                elif fault == 'different':
                    path.write_bytes(switch._operation('bundled', 'other', '1' * 64))
                elif fault == 'reversed':
                    path.write_bytes(switch._operation(case.version, 'bundled', '1' * 64))
                elif fault == 'extra':
                    (case.history / 'confirmed-other').mkdir()
                reverse = capture(case, True)
                if fault == 'replaced':
                    def refresh():
                        path.write_bytes(path.read_bytes())
                        return True
                    with self.assertRaises(switch.Unknown):
                        switch.execute(reverse, before_write=refresh)
                    self.assertTrue(case.operation.is_file())
                else:
                    with self.assertRaises(ValueError):
                        switch.execute(reverse)
                    self.assertTrue((case.history / 'available').is_dir())
                self.assertTrue(case.pointer.is_symlink())

    def test_read_only_preflight_rejects_drift_without_spending_slot(self):
        with installation() as case:
            window = capture(case)
            case.decision['revoked'] = True
            with self.assertRaises(ValueError):
                switch.execute(window)
            case.decision['revoked'] = False
            (case.history / 'available').rename(case.history / 'old')
            (case.history / 'available').mkdir()
            with self.assertRaises(ValueError):
                switch.execute(window)
            self.assertFalse(case.pointer.is_symlink())
            self.assertFalse((case.history / 'pending').exists())

    def test_refresh_is_followed_by_final_locked_recheck(self):
        for fault in ('refuse', 'revoke', 'wal', 'stage', 'receipt', 'absent'):
            with self.subTest(fault=fault), installation() as case:
                window = capture(case)

                def refresh():
                    if fault == 'refuse':
                        return False
                    if fault == 'absent':
                        return None
                    if fault == 'revoke':
                        case.decision['revoked'] = True
                    else:
                        entry = {'wal': case.operation, 'stage': case.registry / case.version / 'reader.js',
                                 'receipt': case.state}[fault]
                        original = entry.rename(case.app.parent / 'saved')
                        entry.write_bytes(original.read_bytes())
                        entry.chmod(0o600)
                    return True

                with self.assertRaises(switch.Unknown):
                    switch.execute(window, before_write=refresh)
                self.assertFalse(case.pointer.is_symlink())
                self.assertTrue(case.operation.is_file())
                self.assertFalse((case.history / 'available').exists())
                with self.assertRaises(switch.Unknown):
                    switch.execute(window)

    def test_failed_page_or_lost_continuity_never_acknowledges_or_retries(self):
        for fault in ('false', 'truthy', 'raise', 'revoke', 'pointer', 'wal', 'app_fd', 'style_fd', 'hotel_fd'):
            with self.subTest(fault=fault), installation() as case:
                result = switch.execute(capture(case))

                def page():
                    if fault == 'raise':
                        raise OSError('interrupted page')
                    if fault == 'false':
                        return False
                    if fault == 'truthy':
                        return 1
                    if fault == 'revoke':
                        case.decision['revoked'] = True
                    elif fault == 'pointer':
                        case.pointer.unlink()
                        case.pointer.symlink_to(case.registry / case.version)
                    elif fault == 'wal':
                        case.operation.write_bytes(case.operation.read_bytes())
                    else:
                        fcntl.flock(case.fds[fault], fcntl.LOCK_UN)
                    return True

                with self.assertRaises(switch.Unknown):
                    result.confirm(page)
                with self.assertRaises(switch.Unknown):
                    result.confirm(self.fail)
                self.assertEqual(os.listdir(case.history), ['pending'])
                self.assertTrue(case.operation.is_file())
                self.assertTrue(case.pointer.is_symlink())

    def test_busy_reader_prevents_relock_without_blocking_or_repeating_page(self):
        with installation() as case, (case.registry / 'operation.lock').open('rb') as reader:
            result = switch.execute(capture(case))

            def page():
                fcntl.flock(reader, fcntl.LOCK_SH | fcntl.LOCK_NB)
                return True

            with self.assertRaises(switch.Unknown):
                result.confirm(page)
            fcntl.flock(reader, fcntl.LOCK_UN)
            with self.assertRaises(switch.Unknown):
                result.confirm(self.fail)
            self.assertTrue(case.operation.is_file())

    def test_writer_change_requires_separate_app_review(self):
        from manager3_app_core import prepare
        case = core.AppCore()
        self.addCleanup(case.doCleanups)
        case.setUp()
        local = core.fixture.fixtures.Source()
        local.repo = case.candidate_repo
        for path in ('tools/manager3_app_switch.py', 'tools/manager3_app_admission.js',
                     'tools/manager3_app_publish.js', 'tools/manager3_app_delivery.py',
                     'tools/manager3_app_close.js', 'tools/release_slot_close.js',
                     'tools/manager3_app_history.js', 'tools/manager3_operation_state.js', 'tools/manager3_observed_2079.js',
                     'tools/manager3_observed_2124.js',
                     'tools/manager3_observed_2131.js', 'tools/release_priority.js',
                     'tools/deployment_release.js', '.github/workflows/modeled-conversion-value-export.yml',
                     'tools/manager3_app_transport.sh', '.github/workflows/manager3-ui-route.yml',
                     '.github/workflows/deploy.yml'):
            with self.subTest(path=path):
                local.git('checkout', '-q', '--detach', case.candidate)
                (local.repo / path).parent.mkdir(parents=True, exist_ok=True)
                changed = local.commit(path)
                with self.assertRaisesRegex(ValueError, 'publisher contracts'):
                    prepare(case.ready, case.app, local.repo, changed)

    def test_uncertain_first_rename_consumes_the_captured_window(self):
        for completed in (False, True):
            with self.subTest(completed=completed), installation() as case:
                window = capture(case)
                rename = Path.rename
                attempts = []

                def interrupt(source, destination):
                    attempts.append(source)
                    if completed:
                        rename(source, destination)
                    raise OSError('unknown rename outcome')

                with patch.object(Path, 'rename', interrupt):
                    for _ in range(2):
                        with self.assertRaises(switch.Unknown):
                            switch.execute(window)
                self.assertEqual(attempts, [case.history / 'available'])
                self.assertEqual((case.history / 'pending').exists(), completed)
                self.assertFalse(case.pointer.is_symlink())

    def test_identical_operation_replaced_during_fsync_is_not_durable_proof(self):
        with installation() as case:
            window = capture(case)
            sync = os.fsync

            def substitute(fd):
                sync(fd)
                if os.readlink('/proc/self/fd/' + str(fd)) == str(case.operation):
                    saved = case.operation.rename(case.app.parent / 'old')
                    case.operation.write_bytes(saved.read_bytes())

            with patch.object(os, 'fsync', substitute), self.assertRaises(switch.Unknown):
                switch.execute(window)
            self.assertFalse(case.pointer.is_symlink())
            self.assertTrue(case.operation.is_file())

    def test_sync_uncertainty_never_replays_or_discards_evidence(self):
        # The final history sync follows durable confirmation and creation of available.
        for step in range(1, 8):
            with self.subTest(step=step), installation() as case:
                window = capture(case)
                sync = os.fsync
                calls = []

                def interrupt(fd):
                    calls.append(os.readlink('/proc/self/fd/' + str(fd)))
                    sync(fd)
                    if len(calls) == step:
                        raise OSError('unknown sync outcome')

                with patch.object(os, 'fsync', interrupt), self.assertRaises(switch.Unknown):
                    result = switch.execute(window)
                    result.confirm(lambda: True)
                self.assertEqual(len(calls), step)
                self.assertEqual(case.pointer.is_symlink(), step >= 5)
                self.assertEqual((case.history / 'available').exists(), step == 7)
                self.assertEqual((case.history / 'pending').exists(), step < 6)
                self.assertEqual((case.history / ('confirmed-' + case.version)).exists(), step >= 6)
                with self.assertRaises(switch.Unknown):
                    switch.execute(window)
                if step >= 6:
                    with self.assertRaises(switch.Unknown):
                        result.confirm(self.fail)

    def test_interrupted_switch_never_retries_or_reverses_the_pointer(self):
        for reverse in (False, True):
            with self.subTest(rollback=reverse), installation() as case:
                if reverse:
                    switch.execute(capture(case)).confirm(lambda: True)
                window = capture(case, reverse)
                method = 'unlink' if reverse else 'symlink_to'
                write = getattr(Path, method)
                attempts = []

                def interrupt(path, *args, **kwargs):
                    attempts.append(path)
                    write(path, *args, **kwargs)
                    raise OSError('answer lost')

                with patch.object(Path, method, interrupt):
                    for _ in range(2):
                        with self.assertRaises(switch.Unknown):
                            switch.execute(window)
                self.assertEqual(attempts, [case.pointer])
                self.assertEqual(case.pointer.is_symlink(), not reverse)
                self.assertTrue(case.operation.is_file())
                with self.assertRaises(ValueError):
                    capture(case, not reverse)


if __name__ == '__main__':
    unittest.main()
