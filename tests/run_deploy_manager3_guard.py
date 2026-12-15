"""Use the production sync shell against a private, disposable APP layout."""
from pathlib import Path
import fcntl
from hashlib import sha256
import json
import shlex
import subprocess
import sys
import tempfile
import time
import unittest

import run_deploy_monitor_lock_regression as monitor

ROOT = monitor.ROOT
sys.path.insert(0, str(ROOT / 'tools'))
from manager3_ui_pair import _operation
import manager3_ui_package as ui

VERSION = '1' * 64 + '-' + '2' * 64
CANDIDATE = 'a' * 40


class DeployManager3Guard(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.top = Path(tmp.name).resolve()
        self.app = self.top / 'app'
        self.app.mkdir()
        self.private = self.top / 'max-search-bot-private-logs'
        self.private.mkdir()
        self.receipt = self.private / 'app-writer-state.json'
        self.receipt.write_text('original')
        self.registry = self.private / 'manager3-ui-releases'
        self.lock = self.registry / 'operation.lock'
        self.history = self.private / 'manager3-ui-operations'
        journal = self.top / 'monitor'
        journal.touch()
        self.prefix = monitor.GUARD.replace(monitor.JOURNAL_BINDING,
                                             'deploy_monitor_journal=' + shlex.quote(str(journal)))
        self.prefix += (ROOT / 'tools/deploy_hotel_catalogue_guard.sh').read_text()
        self.prefix += (ROOT / 'tools/deploy_locked_migrations.sh').read_text()
        self.prefix += f'\ndeploy_hotel_catalogue_guard "$PWD" {CANDIDATE}\n'
        self.guard = f'deploy_manager3_core_guard "$PWD" {CANDIDATE}\n'

    def provision(self):
        self.registry.mkdir()
        self.lock.touch()
        (self.history / 'available').mkdir(parents=True)

    def confirm(self, active, target):
        directory = self.history / ('confirmed-' + target)
        directory.mkdir()
        record = directory / 'operation.json'
        record.write_bytes(_operation(active, target, '3' * 64))
        record.chmod(0o600)
        return record

    def execute(self, *, reject=False, between='', prior=''):
        script = self.prefix + prior + '\n' + self.guard + between + '\ndeploy_invalidate_writer_state\necho reset\n'
        result = subprocess.run(['bash', '-c', script], cwd=self.app, text=True, capture_output=True, timeout=5)
        if reject:
            self.assertNotEqual(result.returncode, 0, result.stdout)
            self.assertNotIn('reset', result.stdout)
            self.assertEqual(self.receipt.read_text(), 'original')
        else:
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertIn('reset', result.stdout)
            self.assertFalse(self.receipt.exists())

    def test_absent_stays_absent_under_outer_locks(self):
        self.execute(reject=True, prior='flock -u 9')
        self.execute()
        self.assertFalse(self.registry.exists() or self.history.exists())

    def test_orphan_or_late_provisioning(self):
        self.execute(reject=True, between='mkdir ../max-search-bot-private-logs/manager3-ui-operations')
        self.execute(reject=True)

    def test_pending_or_active_before_invalidation(self):
        self.provision()
        for name in ('pending.json', 'current'):
            entry = self.registry / name
            entry.symlink_to(self.registry / VERSION)
            self.execute(reject=True)
            entry.unlink()
        (self.registry / VERSION).mkdir()
        (self.registry / 'current').symlink_to(self.registry / VERSION)
        self.confirm('bundled', VERSION)
        self.execute(reject=True)
        (self.registry / 'current').unlink()
        self.execute(reject=True)
        record = self.confirm(VERSION, 'bundled')
        original = record.read_bytes()
        record.write_bytes(original + b' ')
        self.execute(reject=True)
        record.write_bytes(original)
        self.execute()
        self.assertTrue((self.registry / VERSION).is_dir())
        self.assertEqual(record.read_bytes(), original)

    def test_interrupted_before_or_after_confirmation(self):
        self.provision()
        pending = (self.history / 'available').rename(self.history / 'pending')
        self.execute(reject=True)
        (pending / 'operation.json').write_bytes(_operation('bundled', VERSION, '4' * 64))
        self.execute(reject=True)
        pending.rename(self.history / ('confirmed-' + VERSION))
        self.execute(reject=True)

    def test_recheck_rejects_lost_lock_or_changed_history(self):
        self.provision()
        self.execute(reject=True, prior='flock -u 8')
        self.execute(reject=True, between='flock -u 6')
        self.execute(reject=True, between='flock -x 6')
        self.execute(reject=True, between='flock -s 7')
        self.execute(reject=True, between='mkdir ../max-search-bot-private-logs/manager3-ui-operations/pending')
        (self.history / 'pending').rmdir()
        self.execute(reject=True, between='mv ../max-search-bot-private-logs/manager3-ui-releases/operation.lock old; '
                                         'touch ../max-search-bot-private-logs/manager3-ui-releases/operation.lock')
        self.lock.unlink()
        self.lock.symlink_to(self.app / 'old')
        self.execute(reject=True)

    def test_replaced_manager3_lock_during_wait(self):
        self.provision()
        script = self.prefix + self.guard + 'deploy_invalidate_writer_state'
        with self.lock.open('rb') as writer:
            fcntl.flock(writer, fcntl.LOCK_EX)
            with subprocess.Popen(['bash', '-c', script], cwd=self.app, text=True,
                                  stdout=subprocess.PIPE, stderr=subprocess.STDOUT) as proc:
                try:
                    deadline = time.monotonic() + 3
                    fd = Path(f'/proc/{proc.pid}/fd/6')
                    while not fd.exists() or not fd.samefile(self.lock):
                        if proc.poll() is not None or time.monotonic() > deadline:
                            self.fail('APP did not wait for Manager3')
                        time.sleep(0.01)
                    self.lock.rename(self.top / 'old-lock')
                    self.lock.touch()
                    fcntl.flock(writer, fcntl.LOCK_UN)
                    output, _ = proc.communicate(timeout=3)
                    self.assertNotEqual(proc.returncode, 0)
                    self.assertIn('lock_replaced', output)
                    self.assertEqual(self.receipt.read_text(), 'original')
                finally:
                    fcntl.flock(writer, fcntl.LOCK_UN)
                    if proc.poll() is None:
                        proc.kill()

    def test_shell_retains_all_locks_while_waiting_for_the_migration_fence(self):
        self.provision()
        # After rollback, both the bundled page and in-flight links to the
        # retained package must keep working during a long APP migration.
        core = {}
        for path in ui.INTERFACE_CORE:
            data = (ROOT / path).read_bytes()
            target = self.app / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes(data)
            core[path] = sha256(data).hexdigest()
        assets = {name: sha256(name.encode()).hexdigest() for name in ui.INTERFACE}
        manifest = dict(schema='anytour.manager3-ui.v3', base=CANDIDATE, core=core, assets=assets)
        wire = json.dumps(manifest, separators=(',', ':')).encode()
        version = sha256(wire).hexdigest() + '-' + sha256(CANDIDATE.encode()).hexdigest()
        retained = self.registry / version
        retained.mkdir()
        (retained / 'manifest.json').write_bytes(wire)
        for name in assets:
            (retained / name).write_text(name)
        self.confirm('bundled', version)
        self.confirm(version, 'bundled')
        script = self.prefix + self.guard + f'deploy_invalidate_writer_state\ndeploy_locked_migrations {CANDIDATE}'
        with subprocess.Popen(['bash', '-c', script], cwd=self.app, text=True, stdin=subprocess.PIPE,
                              stdout=subprocess.PIPE, stderr=subprocess.STDOUT) as proc:
            try:
                for line in proc.stdout:
                    if line.rstrip() == 'app_migration_gate_ready=' + CANDIDATE:
                        break
                else:
                    self.fail('migration fence not reached')
                for lock in (self.top / 'monitor', self.private / 'hotel-catalogue-releases/operation.lock',
                             self.private / 'manager2-style-releases/operation.lock'):
                    with lock.open('rb') as another, self.assertRaises(BlockingIOError):
                        fcntl.flock(another, fcntl.LOCK_SH | fcntl.LOCK_NB)
                # An independent PHP process opens the registry alone.
                # Any attempt to take the monitor or catalogue locks would block.
                php = r'''
                    require 'services/Manager3WorkspaceAssets.php';
                    $urls = Manager3WorkspaceAssets::previewUrls(getcwd());
                    if (count($urls) !== 4) exit(1);
                    foreach ($urls as $name => $url) {
                        parse_str(parse_url($url, PHP_URL_QUERY), $q);
                        if ($q['release'] !== 'bundled' ||
                            !Manager3WorkspaceAssets::asset(getcwd(), 'bundled', $name, $q['sha']) ||
                            Manager3WorkspaceAssets::asset(getcwd(), $argv[1], $name) !== $name) exit(2);
                    }
                '''
                result = subprocess.run(['php', '-n', '-d', 'allow_url_fopen=0', '-r', php, version],
                                        cwd=self.app, text=True, capture_output=True, timeout=3)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                with self.lock.open('rb') as another, self.assertRaises(BlockingIOError):
                    fcntl.flock(another, fcntl.LOCK_EX | fcntl.LOCK_NB)
                (self.history / 'pending').mkdir()
                output, _ = proc.communicate('public_log_fence_ok=' + CANDIDATE + '\n', timeout=5)
                self.assertIn('manager3_core_guard=unconfirmed', output)
                self.assertNotEqual(proc.returncode, 0)
                self.assertFalse(self.receipt.exists())
            finally:
                if proc.poll() is None:
                    proc.kill()


if __name__ == '__main__':
    unittest.main()
