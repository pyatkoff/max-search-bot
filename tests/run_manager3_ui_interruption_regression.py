"""Process-loss rehearsal. All writes are confined to a disposable, synthetic application."""
from contextlib import contextmanager
import fcntl
from hashlib import sha256
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager2_ui_package as m2
import manager3_ui_package as ui
import manager3_ui_preflight as reader
from manager3_ui_snapshot import ExpectedStyles


class InterruptedFirstSwitch(unittest.TestCase):
    def git(self, *args):
        return subprocess.check_output(['git', '-C', self.repo, '-c', 'user.name=Fixture',
                                        '-c', 'user.email=fixture@example.invalid', *args], text=True).strip()

    def commit(self):
        self.git('add', '-A')
        self.git('commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        top = Path(tmp.name).resolve()
        self.repo, self.app = top / 'source', top / 'app'
        self.repo.mkdir()
        self.git('init', '-q')
        private = top / 'max-search-bot-private-logs'
        self.registry = private / 'manager3-ui-releases'
        self.registry.mkdir(parents=True)
        self.current = self.registry / 'current'
        self.lock = self.registry / 'operation.lock'
        self.lock.touch()
        for path in (*ui.LOADER, *ui.CORE, *ui.STYLES.values(), *m2.ASSETS):
            for directory in (self.repo, self.app):
                (directory / path).parent.mkdir(parents=True, exist_ok=True)
                (directory / path).write_bytes((ROOT / path).read_bytes())
        m2reader = 'services/Manager2WorkspaceAssets.php'
        (self.app / m2reader).write_bytes((ROOT / m2reader).read_bytes())
        base = self.commit()
        self.original = ui.style_pair(self.repo, base)
        for path in ui.STYLES.values():
            (self.repo / path).write_bytes(b'/* synthetic changed style ' + path.encode() + b' */')
        source = self.commit()
        build = top / 'build'
        ui.prepare(self.repo, base, source, build, styles=True)
        self.version = ui.verify(self.repo, base, source, build, styles=True)['version']
        self.target = self.registry / self.version
        (build / self.version).rename(self.target)
        self.snapshot = ExpectedStyles.prepare(self.repo, base, active=(base, source, self.version))

        # Use a distinct, non-bundled Manager2 overlay with a genuine five-member package.
        (self.repo / m2.ASSETS[0]).write_bytes(b'/* independent Manager2 */')
        other = self.commit()
        package = top / 'other'
        digest = m2.build(self.repo, source, other, package)
        self.m2 = private / 'manager2-ui-releases'
        self.m2.mkdir()
        self.m2target = self.m2 / (digest + '-' + sha256(source.encode()).hexdigest())
        package.rename(self.m2target)
        (self.m2 / 'current').symlink_to(self.m2target)
        self.neighbor = self.other_state()

    def other_state(self):
        paths = [self.m2, self.m2 / 'current', self.m2target, *self.m2target.iterdir(),
                 *(self.app / name for name in m2.ASSETS)]
        state = {}
        for path in paths:
            info = path.lstat()
            content = path.readlink() if path.is_symlink() else None if path.is_dir() else path.read_bytes()
            state[path] = (info.st_dev, info.st_ino, info.st_ctime_ns, content)
        return state

    def assert_neighbor(self):
        self.assertEqual(self.other_state(), self.neighbor)
        request = """
        require 'services/Manager2WorkspaceAssets.php';
        $version = Manager2WorkspaceAssets::active(getcwd());
        if ($version !== $argv[1]) exit(1);
        $result = [];
        foreach (array_slice($argv, 2) as $name) {
            $data = Manager2WorkspaceAssets::asset(getcwd(), $version, $name);
            if ($data === null) exit(2);
            $result[$name] = hash('sha256', $data);
        }
        echo json_encode($result);
        """
        expected = {Path(path).name: sha256((self.m2target / Path(path).name).read_bytes()).hexdigest()
                    for path in m2.ASSETS}
        result = subprocess.check_output(
            ['php', '-n', '-d', 'allow_url_fopen=0', '-d', f'open_basedir={self.app.parent}',
             '-r', request, self.m2target.name, *expected], cwd=self.app, env={'PATH': os.environ['PATH']},
            timeout=10)
        self.assertEqual(json.loads(result), expected)

    @contextmanager
    def locked(self):
        with self.lock.open('rb') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            yield lock.fileno()

    def inspect(self):
        with self.locked() as fd:
            return self.snapshot.first_switch(self.app, fd)

    def transition(self, observed, action, fresh):
        # The callback is a synthetic observation only. No publisher or credentials.
        with self.locked() as fd:
            expected = (action, observed)
            if fresh() != expected:
                raise ValueError('revoked or superseded')
            if self.other_state() != self.neighbor:
                raise ValueError('Manager2 changed')
            self.snapshot.recheck_first_switch(self.app, fd, observed)
            if action == 'install' and observed.state == 'bundled':
                self.current.symlink_to(self.target)
            elif action == 'restore' and observed.state == 'v2':
                self.current.unlink()
            else:
                raise ValueError('unexpected action')

    def test_revoke_and_stale_results_block_both_mutations(self):
        for action in ('install', 'restore'):
            observed = self.inspect()
            for result in (None, False, ('other', observed)):
                with self.subTest(action=action, result=bool(result)), self.assertRaisesRegex(ValueError, 'revoked'):
                    self.transition(observed, action, lambda: result)
                self.assertEqual(self.inspect(), observed)
            self.transition(observed, action, lambda: (action, observed))
            with self.assertRaisesRegex(ValueError, 'stale'):
                self.transition(observed, action, lambda: (action, observed))
        self.assertFalse(self.current.is_symlink())

    def test_same_version_repointed_during_refresh_must_survive(self):
        self.current.symlink_to(self.target)
        observed = self.inspect()

        def replaced():
            replacement = self.registry / 'replacement'
            replacement.symlink_to(self.target)
            replacement.replace(self.current)
            return 'restore', observed

        with self.assertRaisesRegex(ValueError, 'stale'):
            self.transition(observed, 'restore', replaced)
        self.assertEqual(self.current.readlink(), self.target)

    def test_incomplete_or_superseded_state_never_changes_pointer(self):
        for active in (False, True):
            if active:
                self.current.symlink_to(self.target)
            for path in (self.app / ui.CORE[1], self.target / 'reader.css', self.m2target / 'admin.css'):
                observed = self.inspect()
                action = 'restore' if active else 'install'
                data = path.read_bytes()
                path.write_bytes(data + b'!')
                with self.subTest(active=active, path=path), self.assertRaises(ValueError):
                    self.transition(observed, action, lambda: (action, observed))
                self.assertEqual(self.current.is_symlink(), active)
                path.write_bytes(data)
                self.neighbor = self.other_state()

    def test_pending_unknown_target_and_missing_pair_do_not_imply_bundled(self):
        pending = self.registry / 'pending.json'
        pending.symlink_to('missing')
        with self.assertRaisesRegex(ValueError, 'pending'):
            self.inspect()
        pending.unlink()
        self.current.symlink_to(self.registry / 'unknown')
        with self.assertRaisesRegex(ValueError, 'pointer'):
            self.inspect()
        self.assertEqual(self.current.readlink(), self.registry / 'unknown')
        self.current.unlink()
        (self.target / 'reader.css').unlink()
        with self.assertRaises(FileNotFoundError):
            self.inspect()

    def interrupt(self, after_link):
        # No inherited lock handle. Simulate process exit without any finally/cleanup.
        observed = self.inspect()
        create = Path.symlink_to

        def interrupt_link(path, target):
            if after_link:
                create(path, target)
            os._exit(73)

        pid = os.fork()
        if pid == 0:
            try:
                with patch.object(Path, 'symlink_to', interrupt_link):
                    self.transition(observed, 'install', lambda: ('install', observed))
            except BaseException:
                os._exit(3)
            os._exit(2)
        self.assertEqual(os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1]), 73)

    def test_exit_before_or_after_link_observe_before_recovery_and_never_replay(self):
        self.assert_neighbor()
        before = reader._observe(self.app, self.original)
        for after_link in (False, True):
            self.interrupt(after_link)
            observed = self.inspect()
            self.assertEqual(observed.state, 'v2' if after_link else 'bundled')
            self.assert_neighbor()
            if observed.state == 'v2':
                with self.assertRaisesRegex(ValueError, 'revoked'):
                    self.transition(observed, 'restore', lambda: None)
                self.assertEqual(self.inspect(), observed)
                active = reader._observe(self.app, dict(self.snapshot.files), self.version)
                for name in ('manager3.js', 'reader.js'):
                    self.assertEqual(before[name], active[name])
                self.transition(observed, 'restore', lambda: ('restore', observed))
            self.assertEqual(self.inspect().state, 'bundled')
            self.assertEqual(before, reader._observe(self.app, self.original))
            self.assert_neighbor()


if __name__ == '__main__':
    unittest.main()
