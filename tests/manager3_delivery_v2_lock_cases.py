"""Synthetic v1 → bundled → independent v2, with real competing flock holders."""
from datetime import datetime, timedelta, timezone
from pathlib import Path
import fcntl
import json
import subprocess
import time
from unittest.mock import patch

import manager3_app_delivery as delivery
import manager3_app_rotation as rotation
from manager3_app_switch import Unknown


class IndependentLockCases:
    def after_v1(self):
        owner = self.decision['publisher']
        self.rotate(owner, 'publish', 'bundled', 1)
        self.rotate(owner, 'restore', 'bundled', 2)
        second = self.successor()
        second['slot'] = dict(owner['slot'], updated_at='2026-01-01T10:03:00Z')
        return second

    def registry_snapshot(self):
        return {path: (path.lstat().st_ino, path.lstat().st_ctime_ns,
                       path.readlink() if path.is_symlink() else path.read_bytes() if path.is_file() else None)
                for root in (self.registry, self.history) for path in (root, *root.rglob('*'))}

    def test_independent_busy_channel_stays_unknown(self):
        owner = self.after_v1()
        self.source.git('checkout', '-q', '--detach', owner['merge'])
        expires = datetime.fromisoformat(owner['expires_at'].replace('Z', '+00:00'))
        grant = (expires - timedelta(minutes=30)).strftime('%Y-%m-%dT%H:%M:%SZ')
        publisher = dict(owner, action='publish', previous='bundled', run_id='103',
                         slot=dict(owner['slot'], grant_at=grant))
        decision = dict(self.decision, publisher=publisher)
        before = self.registry_snapshot()
        channel = Path(__file__).with_name('manager3_delivery_channel.js').resolve()
        # The channel's rejection fixture checks manager3_unknown even before the challenge.
        for blocked, label in zip(self.lock_paths(), ('monitor', 'catalogue', 'style', 'manager3')):
            with self.subTest(lock=label), blocked.open('rb') as holder:
                fcntl.flock(holder, fcntl.LOCK_SH)
                mode = 'busy-monitor' if label == 'monitor' else 'replay'
                result = subprocess.run(['node', str(channel), mode], cwd=self.top,
                                        input=json.dumps(decision).encode(), capture_output=True,
                                        timeout=60, check=False)
                self.assertEqual(result.returncode, 0, result.stderr.decode())
                self.assertEqual(result.stdout, b'')
                self.assertEqual(self.registry_snapshot(), before)
                self.assertEqual(result.stderr.decode().strip(),
                                 'Manager3 delivery stopped: InitialLockBusy lock=' + label)
        self.assert_released()

    def test_monitor_contention_before_challenge_does_not_consume_write_lease(self):
        owner = self.after_v1()
        before = self.registry_snapshot()
        monitor = self.lock_paths()[0]
        elapsed = 0
        with monitor.open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock, \
             patch.object(rotation, '_reserve', wraps=rotation._reserve) as reserve:
            fcntl.flock(holder, fcntl.LOCK_SH)
            clock.monotonic.side_effect = lambda: elapsed

            def advance(delay):
                nonlocal elapsed
                self.assert_released(monitor)
                self.assertEqual(self.registry_snapshot(), before)
                reserve.assert_not_called()
                elapsed += delay
                if elapsed >= 6:
                    fcntl.flock(holder, fcntl.LOCK_UN)

            clock.sleep.side_effect = advance
            result = self.rotate(owner, 'publish', 'bundled', 3, independent=True)
            self.assertEqual(result['target'], owner['version'])
            self.assertGreaterEqual(elapsed, 6)
            reserve.assert_called_once()
        self.assert_released()

    def test_expired_grant_during_monitor_probe_rejects_before_refresh(self):
        owner = self.after_v1()
        before = self.registry_snapshot()
        monitor = self.lock_paths()[0]
        with monitor.open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock, \
             patch.object(delivery, 'datetime', wraps=datetime) as wall, \
             patch.object(rotation, '_reserve') as reserve:
            wall.now.return_value = datetime.now(timezone.utc)
            fcntl.flock(holder, fcntl.LOCK_SH)

            def expire(delay):
                wall.now.return_value += timedelta(hours=1)
                fcntl.flock(holder, fcntl.LOCK_UN)

            clock.sleep.side_effect = expire
            with self.assertRaises(ValueError):
                self.rotate(owner, 'publish', 'bundled', 3, independent=True)
            clock.sleep.assert_called_once()
            reserve.assert_not_called()
            self.assertEqual(self.registry_snapshot(), before)
        self.assert_released()

    def exercise_handoff(self, release):
        owner = self.after_v1()
        before = self.registry_snapshot()
        first, *_, last = self.lock_paths()
        elapsed = 0
        with first.open('rb') as a, last.open('rb') as b, \
             patch.object(delivery, 'time', wraps=time) as clock, \
             patch.object(rotation, '_reserve', wraps=rotation._reserve) as reserve:
            # Contention beginning after the probe still gets only one second.
            acquire = delivery._acquire

            def race(*args):
                self.assert_released()
                fcntl.flock(a, fcntl.LOCK_SH)
                return acquire(*args)

            gate = patch.object(delivery, '_acquire', side_effect=race)
            gate.start()
            self.addCleanup(gate.stop)
            clock.monotonic.side_effect = lambda: elapsed

            def advance(delay):
                nonlocal elapsed
                self.assertGreater(delay, 0)
                self.assert_released(first if elapsed == 0 else last)
                self.assertEqual(self.registry_snapshot(), before)
                reserve.assert_not_called()
                if elapsed == 0:
                    fcntl.flock(a, fcntl.LOCK_UN)
                    fcntl.flock(b, fcntl.LOCK_SH | fcntl.LOCK_NB)
                elif release:
                    fcntl.flock(b, fcntl.LOCK_UN)
                elapsed += delay
                self.assertLessEqual(elapsed, 1.000001)

            clock.sleep.side_effect = advance
            if release:
                result = self.rotate(owner, 'publish', 'bundled', 3, independent=True)
                self.assertEqual(result['target'], owner['version'])
                self.assertEqual(clock.sleep.call_count, 2)
                reserve.assert_called_once()
            else:
                with self.assertRaises(BlockingIOError) as error:
                    self.rotate(owner, 'publish', 'bundled', 3, independent=True)
                self.assertAlmostEqual(elapsed, 1)
                reserve.assert_not_called()
                self.assertEqual(self.registry_snapshot(), before)
                self.assertEqual(type(error.exception).__name__, 'InitialLockBusy')
                self.assertEqual(error.exception.lock, 'manager3')
        self.assert_released()

    def test_independent_lock_handoff_single_budget(self):
        self.exercise_handoff(False)

    def test_independent_lock_handoff_one_reservation(self):
        self.exercise_handoff(True)

    def test_independent_after_php_is_unknown(self):
        owner = self.after_v1()
        observe = rotation.page._observe
        with self.lock_paths()[-1].open('rb') as holder:
            def interfere(*args):
                result = observe(*args)
                fcntl.flock(holder, fcntl.LOCK_SH | fcntl.LOCK_NB)
                return result

            with patch.object(rotation.page, '_observe', side_effect=interfere), \
                 patch.object(delivery, 'time', wraps=time) as clock, \
                 patch.object(rotation, '_reserve', wraps=rotation._reserve) as reserve:
                with self.assertRaises(Unknown) as error:
                    self.rotate(owner, 'publish', 'bundled', 3, independent=True)
                self.assertIs(type(error.exception.__cause__), BlockingIOError)
                clock.sleep.assert_not_called()
                reserve.assert_called_once()
        self.assertTrue((self.history / 'pending/operation.json').is_file())
        self.assertFalse((self.history / 'available').exists())
        self.assertEqual((self.registry / 'current').readlink(), self.registry / owner['version'])

    def test_independent_other_io_error_is_not_lock_timeout(self):
        owner = self.after_v1()
        before = self.registry_snapshot()
        with patch.object(delivery, '_open_lock', side_effect=BlockingIOError), \
             patch.object(rotation, '_reserve') as reserve:
            with self.assertRaises(BlockingIOError) as error:
                self.rotate(owner, 'publish', 'bundled', 3, independent=True)
            self.assertIs(type(error.exception), BlockingIOError)
            reserve.assert_not_called()
        self.assertEqual(self.registry_snapshot(), before)
