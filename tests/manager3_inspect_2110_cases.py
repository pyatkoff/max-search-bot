"""Read-only incident observer on an entirely synthetic checkout and private tree."""
import fcntl
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

import run_manager3_build_source as build
from manager3_build_source import _digest
from manager3_app_core import _expected
import manager3_inspect_2110 as probe
import manager3_ui_journal as journal
import deploy_app_writer_state as writer


ROOT = build.ROOT
HELPER = Path(probe.__file__).read_bytes()


class Inspect2110Cases(unittest.TestCase):
    def setUp(self):
        checkout = build.Source()
        self.addCleanup(checkout.doCleanups)
        checkout.setUp()
        for module in probe.MODULES:
            path = Path('tools', module + '.py')
            (checkout.repo / path).parent.mkdir(exist_ok=True)
            (checkout.repo / path).write_bytes((ROOT / path).read_bytes())
        for name in writer.DEPENDENCY_ROOTS:
            (checkout.repo / name).mkdir(exist_ok=True)
        (checkout.repo / build.ui.READ_PROFILE).write_bytes(build.ui.DEFAULT_READ)
        self.base = checkout.commit('config/dummy.php', 'migrations/dummy.php')
        a = checkout.commit(build.ui.INTERFACE['reader.css'])
        checkout.git('checkout', '-q', '--detach', self.base)
        self.installed = self.base
        sandbox = tempfile.TemporaryDirectory()
        self.addCleanup(sandbox.cleanup)
        self.top = Path(sandbox.name).resolve()
        self.app = self.top / 'www/app'
        self.app.mkdir(parents=True)
        build.ui.git(self.app, 'clone', '-q', '--no-local', str(checkout.repo), '.')
        build.ui.git(self.app, 'checkout', '-q', '--detach', self.base)
        self.private = self.app.parent / 'max-search-bot-private-logs'
        self.root = self.private / 'manager3-ui-releases'
        self.history = self.private / 'manager3-ui-operations'
        self.locks = [self.top / 'channel-post-operations/monitor-price-after-collection-v1.jsonl']
        for name in ('hotel-catalogue', 'manager2-style', 'manager3-ui'):
            self.locks.append(self.private / (name + '-releases/operation.lock'))
        for lock in self.locks:
            lock.parent.mkdir(parents=True, exist_ok=True)
            lock.write_bytes(b'private lock material')
        (self.history / 'available').mkdir(parents=True)
        self.writer = self.private / 'app-writer-state.json'
        self.published = []
        self.intents = []
        self.current = self.root / 'current'
        previous = 'bundled'
        with self.locks[-1].open('rb') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            for i, source in enumerate((a,), 1):
                snap = journal.observe(self.app, lock.fileno(), installed=self.base)
                package, files = build.ui.package(checkout.repo, self.base, source, interface=True)
                version = package['version']
                slot = dict(comment_id=123, grant_at=f'2026-01-01T10:0{i+2}:00Z', owner_id=456, updated_at=f'2026-01-01T10:0{i}:00Z')
                owner = dict(**package, pr=10+i, slot=slot, previous=previous)
                action = 'publish'
                command = dict(**owner, action=action, run_id=str(i), merge='e'*40, record_sha256='a'*64)
                intent = dict(operation='manager3_interface_rotation', action=action, run_id=str(i),
                              active=previous, target=version, installed=self.base, source=source,
                              merge=command['merge'], review_sha256='b'*64, publisher_sha256=_digest(owner),
                              record_sha256=command['record_sha256'], revoked=False)
                operation = self.history / f'confirmed-rotation-{i:08d}/operation.json'
                operation.parent.mkdir(mode=0o700)
                operation.write_bytes(journal.next_operation(snap, intent, command))
                operation.chmod(0o600)
                self.intents.append(_digest(intent))
                folder = self.root / version
                folder.mkdir(mode=0o700, exist_ok=True)
                for name, data in files.items():
                    (folder / name).write_bytes(data)
                if self.current.is_symlink():
                    self.current.unlink()
                self.current.symlink_to(folder)
                previous = version
                self.published.append((str(i), owner['pr'], source, version))
            final = journal.observe(self.app, lock.fileno(), installed=self.base)
            self.served = final.assets[version]
            self.intent = _digest(intent)
        from manager3_restore_history import bundled_digests
        self.retained = bundled_digests(self.app,self.base)
        build.ui.git(self.app, 'checkout', '-q', '--detach', self.installed)
        writer.publish(self.app, self.installed, 'PENDING: 0\nCHECKSUM_MISMATCH: 0\n')
        self.writer_sha = journal._hash(_expected(self.app, self.installed))

    def fingerprint(self):
        # Read timestamps can change. Directories, ctimes, inodes and content must stay intact.
        def entry(path):
            info = path.lstat()
            data = (os.readlink(path) if path.is_symlink() else
                    journal._hash(path.read_bytes()) if path.is_file() else None)
            return info.st_ino, info.st_ctime_ns, info.st_mode, data
        return {p.relative_to(self.top): entry(p) for p in self.top.rglob('*')}

    def invoke(self, *, success=False, original=False, failure=None, **pins):
        source = HELPER
        if not original:
            # Inject synthetic constants solely in the disposable test interpreter.
            # The shipped entry point has no caller-controlled pin or checkout.
            run, pr, source_sha, active = self.published[-1]
            values = dict(APP=self.installed, WAIT=0.1, PREFIX_COUNT=0, PREFIX_TIP=journal._hash(b''),
                          ACTIVE=active, RETAINED='bundled', RUNS=('1',))
            values.update(pins)
            snippet = ''.join(f'{name} = {value!r}\n' for name, value in values.items())
            source = source.replace(b"if __name__ == '__main__':", snippet.encode() + b"if __name__ == '__main__':")
        before = self.fingerprint()
        output = subprocess.run([sys.executable, '-I', '-S', '-B', '-'], cwd=self.app, input=source,
                                timeout=12, capture_output=True)
        self.assertEqual(self.fingerprint(), before)
        self.assertEqual(output.stderr, b'')
        if success or failure is not None:
            self.assertEqual(output.returncode, 0 if success else failure)
        else:
            self.assertIn(output.returncode, range(20, 35))
        expected = dict(schema=probe.SCHEMA, phase='unconfirmed', perform_actions=False)
        if success:
            expected.update(phase='observed', installed=self.installed, active=self.published[-1][-1],
                            previous='bundled', failed_run_in_journal=False, profile='conditional', previous_profile='conditional',
                            sequence=1, prefix=journal._hash(b''), intents=self.intents,
                            writer_sha256=self.writer_sha, served=self.served, retained=self.retained,
                            confirmed_run='1', pending=False, php_assets=8)
        self.assertEqual(output.stdout, journal._wire(expected))

    def test_isolated_php_and_no_files_created(self):
        self.invoke(success=True)
        self.invoke(original=True, failure=20)
        self.invoke(ACTIVE='bundled', failure=28)
        self.invoke(RETAINED=self.published[0][-1])
        self.invoke(FAILED='1',failure=28)
        self.invoke(REFUSED=self.published[0][-1])
        self.invoke(RUNS=('2','1'))
        self.invoke(APP='0'*40)
        self.invoke(PREFIX_TIP='0'*64)
        self.invoke(RUNS=('9',))
        self.invoke(RUNS=())

    def test_all_locks_busy_or_missing_without_creating_any(self):
        for index, lock in enumerate(self.locks):
            with lock.open('rb') as other:
                fcntl.flock(other, fcntl.LOCK_EX | fcntl.LOCK_NB)
                self.invoke(failure=22 + index)
            saved = lock.rename(self.top / 'moved')
            self.invoke(failure=21)
            saved.rename(lock)
        self.invoke(success=True)

    def test_price_released_during_contention_before_one_read(self):
        with self.locks[-1].open('rb') as busy, patch.object(probe, 'time') as clock:
            clock.monotonic.return_value = 0
            fcntl.flock(busy, fcntl.LOCK_EX | fcntl.LOCK_NB)

            def release(delay):
                # Even a busy innermost UI lock cannot retain the PRICE lock.
                for path in self.locks[:-1]:
                    with path.open('rb') as free:
                        fcntl.flock(free, fcntl.LOCK_EX | fcntl.LOCK_NB)
                fcntl.flock(busy, fcntl.LOCK_UN)
                clock.monotonic.return_value += delay

            clock.sleep.side_effect = release
            with self.assertRaisesRegex(BlockingIOError, 'after admission'):
                with probe.locked(self.locks) as fds:
                    self.assertEqual(len(fds), 4)
                    raise BlockingIOError('after admission')
            clock.sleep.assert_called_once()

    def test_one_shared_deadline_per_observation(self):
        with self.locks[0].open('rb') as busy, patch.object(probe, 'time') as clock:
            fcntl.flock(busy, fcntl.LOCK_EX | fcntl.LOCK_NB)
            clock.monotonic.return_value = 0

            def advance(delay):
                self.assertGreater(delay, 0)
                clock.monotonic.return_value += delay
                self.assertLessEqual(clock.monotonic.return_value, 120)

            clock.sleep.side_effect = advance
            with self.assertRaises(BlockingIOError):
                with probe.locked(self.locks):
                    self.fail('busy monitor')
            self.assertEqual(clock.monotonic.return_value, probe.WAIT)

    def test_pending_or_switched_without_confirmation(self):
        (self.history / 'available').rename(self.history / 'pending')
        self.invoke(failure=27)
        (self.history / 'pending').rename(self.history / 'available')
        self.current.unlink()
        self.invoke()
        self.current.symlink_to(self.root / 'unknown')
        self.invoke()

    def test_wrong_writer_or_active_asset(self):
        previous = self.writer.read_bytes()
        self.writer.write_bytes(previous + b' ')
        self.invoke()
        self.writer.write_bytes(previous)
        for entry in self.published:
            path = self.root / entry[-1] / 'reader.css'
            original = path.read_bytes()
            path.write_bytes(b'altered')
            self.invoke()
            path.write_bytes(original)

    def test_changed_profile_or_bundled_asset(self):
        for name in (build.ui.READ_PROFILE, build.ui.INTERFACE['reader.css']):
            path = self.app / name
            previous = path.read_bytes()
            path.write_bytes(previous + b' ')
            self.invoke()
            path.write_bytes(previous)
        self.invoke(success=True)

    def test_local_python_substitution_not_executed(self):
        path = self.app / 'tools/manager3_ui_journal.py'
        path.write_text('open("not-allowed", "w").close()\n')
        self.invoke()
        self.assertFalse((self.app / 'not-allowed').exists())


if __name__ == '__main__':
    unittest.main()
