"""Real, independent flock holders on disposable APP files."""
import fcntl
from datetime import datetime, timezone
import time
from unittest.mock import patch

import manager3_app_delivery as delivery
import manager3_app_rotation as rotation
from manager3_app_switch import Unknown


class DeliveryLockCases:
    def lock_paths(self):
        return [self.top / 'channel-post-operations/monitor-price-after-collection-v1.jsonl',
                *(self.registry.parent / name / 'operation.lock' for name in
                  ('hotel-catalogue-releases', 'manager2-style-releases', 'manager3-ui-releases'))]

    def assert_released(self, except_path=None):
        for path in self.lock_paths():
            if path != except_path:
                with path.open('rb') as probe:
                    fcntl.flock(probe, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_wait_for_each_lock_releases_the_others_before_sleep(self):
        a = self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
        second = self.successor()
        action = 'publish'
        for i, blocked in enumerate(self.lock_paths(), 2):
            with self.subTest(path=blocked.parent.name), blocked.open('rb') as holder:
                fcntl.flock(holder, fcntl.LOCK_SH)

                def release(delay):
                    self.assertGreater(delay, 0)
                    self.assert_released(blocked)
                    self.assertFalse((self.history / 'pending').exists())
                    self.assertTrue((self.history / 'available').is_dir())
                    fcntl.flock(holder, fcntl.LOCK_UN)

                with patch.object(delivery, 'time', wraps=time) as clock, \
                     patch.object(rotation, '_reserve', wraps=rotation._reserve) as reserve:
                    clock.sleep.side_effect = release
                    self.rotate(second, action, a['target'], i)
                    clock.sleep.assert_called_once()
                    reserve.assert_called_once()
                action = 'restore' if action == 'publish' else 'publish'
                self.assert_released()

    def test_timeout_does_not_reserve_or_leave_any_locks(self):
        a = self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
        second = self.successor()
        blocked = self.lock_paths()[-1]
        with blocked.open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock:
            fcntl.flock(holder, fcntl.LOCK_SH)
            elapsed = 0

            def advance(delay):
                nonlocal elapsed
                self.assert_released(blocked)
                self.assertGreater(delay, 0)
                elapsed += delay
                self.assertLessEqual(elapsed, 1.001)

            clock.monotonic.side_effect = lambda: elapsed
            clock.sleep.side_effect = advance
            with self.assertRaises(BlockingIOError):
                self.rotate(second, 'publish', a['target'], 2)
            self.assertGreater(elapsed, 0)
        self.assert_released()
        self.assertFalse((self.history / 'pending').exists())
        self.assertFalse((self.registry / second['version']).exists())
        self.assertEqual((self.registry / 'current').readlink(), self.registry / a['target'])

    def test_initial_pair_still_refuses_contention_immediately(self):
        with self.lock_paths()[0].open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock:
            fcntl.flock(holder, fcntl.LOCK_SH)
            with self.assertRaises(BlockingIOError):
                self.rotate(self.decision['publisher'], 'activate', 'bundled', 1)
            clock.sleep.assert_not_called()
        self.assertFalse(self.registry.exists() or self.history.exists())

    def test_publisher_expiry_also_stops_the_wait(self):
        owner = self.decision['publisher']
        with self.lock_paths()[0].open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock, \
             patch.object(delivery, 'datetime', wraps=datetime) as wall:
            wall.now.return_value = datetime.now(timezone.utc)
            fcntl.flock(holder, fcntl.LOCK_SH)

            def expired(delay):
                wall.now.return_value = datetime.fromisoformat(owner['expires_at'].replace('Z', '+00:00'))
                fcntl.flock(holder, fcntl.LOCK_UN)

            clock.sleep.side_effect = expired
            with self.assertRaises(ValueError):
                self.rotate(owner, 'publish', 'bundled', 1)
            clock.sleep.assert_called_once()
        self.assertFalse(self.registry.exists() or self.history.exists())

    def test_lock_replacement_during_wait_rejects_even_a_later_lock(self):
        a = self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
        second = self.successor()
        first, *_, last = self.lock_paths()
        with first.open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock:
            fcntl.flock(holder, fcntl.LOCK_SH)

            def replace(delay):
                last.rename(self.top / 'prior-lock')
                last.touch()
                fcntl.flock(holder, fcntl.LOCK_UN)

            clock.sleep.side_effect = replace
            with self.assertRaises(ValueError):
                self.rotate(second, 'publish', a['target'], 2)
            clock.sleep.assert_called_once()
        self.assert_released()
        self.assertFalse((self.history / 'pending').exists())
        self.assertFalse((self.registry / second['version']).exists())

    def test_wait_cannot_renew_expired_authority_or_provision_a_new_registry(self):
        blocked = self.lock_paths()[1]
        with blocked.open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock:
            fcntl.flock(holder, fcntl.LOCK_SH)
            clock.monotonic.return_value = 10

            def oversleep(delay):
                clock.monotonic.return_value += delivery.WINDOW + 1
                fcntl.flock(holder, fcntl.LOCK_UN)

            clock.sleep.side_effect = oversleep
            with self.assertRaises(ValueError):
                self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
            clock.sleep.assert_called_once()
        self.assertFalse(self.registry.exists() or self.history.exists())

    def test_lock_contention_after_php_still_means_unknown(self):
        a = self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
        second = self.successor()
        observe = rotation.page._observe
        with self.lock_paths()[-1].open('rb') as holder:
            def read(*args):
                result = observe(*args)
                fcntl.flock(holder, fcntl.LOCK_SH | fcntl.LOCK_NB)
                return result

            with patch.object(rotation.page, '_observe', side_effect=read), \
                 patch.object(delivery, 'time', wraps=time) as clock, \
                 patch.object(rotation, '_reserve', wraps=rotation._reserve) as reserve:
                with self.assertRaises(Unknown) as error:
                    self.rotate(second, 'publish', a['target'], 2)
                self.assertIsInstance(error.exception.__cause__, BlockingIOError)
                clock.sleep.assert_not_called()
                reserve.assert_called_once()
        self.assertTrue((self.history / 'pending/operation.json').is_file())
        self.assertFalse((self.history / 'available').exists())
        self.assertEqual((self.registry / 'current').readlink(), self.registry / second['version'])

    def test_first_publish_checks_pending_catalogue_before_creating_registry(self):
        self.check_first_publish_conflict(1)

    def test_first_publish_checks_pending_style_before_creating_registry(self):
        self.check_first_publish_conflict(2)

    def test_first_publish_checks_writer_receipt_before_creating_registry(self):
        self.check_first_publish_conflict(0)

    def check_first_publish_conflict(self, index):
        # Another component may leave a pending operation or invalidate the
        # APP receipt while the first UI publication waits for its lock.
        blocked = self.lock_paths()[index]
        with blocked.open('rb') as holder, patch.object(delivery, 'time', wraps=time) as clock:
            fcntl.flock(holder, fcntl.LOCK_EX | fcntl.LOCK_NB)

            def finish(delay):
                self.assertGreater(delay, 0)
                self.assertFalse(self.registry.exists() or self.history.exists())
                if index:
                    (blocked.parent / 'pending.json').touch()
                else:
                    (self.registry.parent / 'app-writer-state.json').write_bytes(b'{}\n')
                fcntl.flock(holder, fcntl.LOCK_UN)

            clock.sleep.side_effect = finish
            with self.assertRaises(ValueError):
                self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
            clock.sleep.assert_called_once()
        self.assertFalse(self.registry.exists() or self.history.exists())

    def test_busy_monitor_preserves_both_versions_and_history_on_restore(self):
        a = self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
        second = self.successor()
        b = self.rotate(second, 'publish', a['target'], 2)
        current = self.registry / 'current'
        self.assertEqual(current.readlink(), self.registry / b['target'])
        self.assertEqual(a['served'], b['retained'])

        def snapshot():
            return {path: (path.lstat().st_ino, path.lstat().st_ctime_ns,
                           path.readlink() if path.is_symlink() else path.read_bytes() if path.is_file() else None)
                    for root in (self.registry, self.history) for path in (root, *root.rglob('*'))}

        before = snapshot()
        with self.lock_paths()[0].open('rb') as holder:
            fcntl.flock(holder, fcntl.LOCK_EX | fcntl.LOCK_NB)
            with self.assertRaises(BlockingIOError):
                self.rotate(second, 'restore', a['target'], 3)
        self.assert_released()
        self.assertEqual(snapshot(), before)
