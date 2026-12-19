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
CONVERSATION = 'manager/assets/workspace-v2-conversation.js'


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

    def test_unbound_version_is_not_a_bundled_rollback(self):
        self.provision()
        (self.registry / VERSION).mkdir()
        self.execute(reject=True)
        self.confirm('bundled', VERSION)
        self.confirm(VERSION, 'bundled')
        (self.registry / VERSION.replace('1', '3')).mkdir()
        self.execute(reject=True)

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

    def rotated_registry(self, *, change='new-endpoint.php', substitute=False, restore=False,
                         with_api=False, symlink=False):
        """Create a real checkout and a confirmed publish. Only SQL is stubbed."""
        from manager3_build_source import _digest, READ_API
        import manager3_ui_journal as journal

        def git(*args):
            return ui.git(self.app, *args).decode().strip()

        def commit():
            git('add', '.')
            git('-c', 'user.name=Guard', '-c', 'user.email=test@example.invalid',
                'commit', '-qm', 'APP fixture')
            return git('rev-parse', 'HEAD')

        self.provision()
        git('init', '-q', '--template=')
        for path in (*ui.INTERFACE_CORE, *READ_API, CONVERSATION, 'manager/api.php', 'tools/manager3_ui_journal.py',
                     'tools/deploy_locked_migrations.sh', 'tools/deploy_app_writer_state.py'):
            target = self.app / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes((ROOT / path).read_bytes())
        for directory in ('config', 'migrations'):
            (self.app / directory).mkdir()
            (self.app / directory / 'fixture').write_bytes(b'data')
        base = commit()
        (self.app / 'manager3/manager3-inbox.css').write_text('.reviewed {color:green}')
        source = commit()
        pin, files = ui.package(self.app, base, source, interface=True)
        version = pin['version']
        git('checkout', '-q', '--detach', base)
        target = self.app / change
        target.parent.mkdir(exist_ok=True, parents=True)
        if symlink:
            target.unlink()
            target.symlink_to('../api.php')
        else:
            target.write_text('open("executed-substitute","w").close()\n' if substitute else 'changed')
        if with_api:
            (self.app / 'manager/api.php').write_text('<?php // changed API')
        candidate = commit()
        git('checkout', '-q', '--detach', base)
        self.guard = self.guard.replace(CANDIDATE, candidate)
        self.prefix = self.prefix.replace(CANDIDATE, candidate)
        with self.lock.open('rb') as fd:
            fcntl.flock(fd, fcntl.LOCK_EX)
            state = journal.observe(self.app, fd.fileno(), installed=base)
            p = dict(slot=dict(comment_id=123, owner_id=456, updated_at='2026-01-01T10:00:00Z'),
                     pr=11, base=base, source=source, version=version, previous='bundled',
                     action='publish', run_id='13', merge='c'*40, record_sha256='d'*64)
            owner = {k: p[k] for k in ('slot', 'pr', 'base', 'source', 'version', 'previous')}
            intent = dict(operation='manager3_interface_rotation', action=p['action'], run_id=p['run_id'],
                          publisher_sha256=_digest(owner), active='bundled', target=version,
                          installed=base, source=source, merge=p['merge'], review_sha256='a'*64,
                          record_sha256=p['record_sha256'], revoked=False)
            saved = self.history / 'confirmed-rotation-00000001'
            saved.mkdir(mode=0o700)
            operation = saved / 'operation.json'
            operation.write_bytes(journal.next_operation(state, intent, p))
            operation.chmod(0o600)
            package = self.registry / version
            package.mkdir(mode=0o700)
            for name, raw in files.items():
                (package / name).write_bytes(raw)
            pointer = self.registry / 'current'
            pointer.symlink_to(package)
            if restore:
                state = journal.observe(self.app, fd.fileno(), installed=base)
                p.update(action='restore', run_id='14')
                p['slot']['updated_at'] = '2026-01-01T10:01:00Z'
                intent.update(action=p['action'], active=version, target='bundled', run_id=p['run_id'],
                              publisher_sha256=_digest(owner))
                second = self.history / 'confirmed-rotation-00000002'
                second.mkdir(mode=0o700)
                path = second / 'operation.json'
                path.write_bytes(journal.next_operation(state, intent, p))
                path.chmod(0o600)
                pointer.unlink()
        return candidate, package

    def add_server(self):
        import manager3_server
        import manager3_ui_journal as journal
        from manager3_build_source import _digest
        base = ui.git(self.app, 'rev-parse', 'HEAD').decode().strip()
        name = 'services/Manager3ReadHttp.php'
        with (self.app / name).open('ab') as stream:
            stream.write(b'\n// independent release\n')
        ui.git(self.app, '-c', 'user.name=Guard', '-c', 'user.email=test@example.invalid',
               'commit', '-qm', 'server fixture', '--', name)
        source = ui.git(self.app, 'rev-parse', 'HEAD').decode().strip()
        ui.git(self.app, 'checkout', '-q', '--detach', base)
        pin, _, files = manager3_server.project(self.app, base, source)
        root = self.private / 'manager3-server'
        (root / 'operations/available').mkdir(parents=True)
        (root / 'releases').mkdir()
        with self.lock.open('rb') as fd:
            fcntl.flock(fd, fcntl.LOCK_EX)
            state = journal.observe(self.app, fd.fileno(), installed=base, server=True)
            owner = dict(slot=dict(comment_id=123, owner_id=456, updated_at='2026-01-01T10:00:00Z',
                                   grant_at='2026-01-01T11:00:00Z'), pr=21, base=base, source=source,
                         version=pin['version'], previous='bundled')
            p = dict(owner, server=True, action='publish', run_id='33', merge='c'*40, record_sha256='d'*64)
            intent = dict(operation='manager3_server_rotation', action=p['action'], run_id=p['run_id'],
                          publisher_sha256=_digest(owner), active='bundled', target=pin['version'],
                          installed=base, source=source, merge=p['merge'], review_sha256=pin['review_sha256'],
                          record_sha256=p['record_sha256'], revoked=False)
            saved = root / 'operations/confirmed-rotation-00000001'
            saved.mkdir()
            operation = saved / 'operation.json'
            operation.write_bytes(journal.next_operation(state, intent, p))
            operation.chmod(0o600)
            package = root / 'releases' / pin['version']
            package.mkdir()
            for name, raw in files.items():
                (package / name).write_bytes(raw)
                (package / name).chmod(0o400)
            (root / 'releases/current').symlink_to(package)
            return package

    def check_review(self, head, *, stale=False):
        def git(*args):
            return ui.git(self.app, *args).decode().strip()

        base = git('rev-parse', 'HEAD')
        merge = git('-c', 'user.name=Guard', '-c', 'user.email=test@example.invalid',
                    'commit-tree', head + '^{tree}', '-p', base, '-p', head, '-m', 'tested merge')
        result = subprocess.run(
            [sys.executable, '-B', str(ROOT / 'tools/manager3_app_preflight.py'),
             base, merge if stale else head, merge], cwd=self.app, text=True, capture_output=True, timeout=10)
        self.assertEqual(git('rev-parse', 'HEAD'), base)
        self.assertEqual(self.receipt.read_text(), 'original')
        return result

    def test_preflight_matches_locked_service_addition(self):
        candidate, _ = self.rotated_registry(change='services/Max2HotelEntryReceipt.php')
        self.add_server()
        result = self.check_review(candidate)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn('services/Max2HotelEntryReceipt.php', result.stdout)
        self.execute(reject=True)

    def test_preflight_catches_migration_with_server_only(self):
        candidate, _ = self.rotated_registry(change='migrations/117_max2_hotel_entry_receipts.sql', restore=True)
        self.add_server()
        result = self.check_review(candidate)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertIn('migrations/117_max2_hotel_entry_receipts.sql', result.stdout)
        self.execute(reject=True)

    def test_preflight_requires_exact_merge_and_preserves_composer_exception(self):
        candidate, _ = self.rotated_registry(change=CONVERSATION)
        result = self.check_review(candidate)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.check_review(candidate, stale=True).returncode, 2)

    def test_preflight_does_not_run_candidate_validator(self):
        candidate, _ = self.rotated_registry(change='tools/manager3_ui_journal.py', substitute=True)
        result = self.check_review(candidate)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertFalse((self.app / 'executed-substitute').exists())

    def test_active_server_with_bundled_ui_blocks_incompatible_app(self):
        self.rotated_registry(change='services/Manager3ReadApp.php', restore=True)
        self.add_server()
        self.execute(reject=True)

    def test_active_server_and_ui_survive_compatible_app(self):
        candidate, package = self.rotated_registry()
        server = self.add_server()
        self.execute(reject=True, between='touch ' + shlex.quote(str(server / 'Manager3ReadV1.php')))
        self.assert_compatible_checkout(candidate, package)
        self.assertEqual((server.parent / 'current').readlink(), server)

    def test_active_survives_compatible_checkout_and_writer_reseal(self):
        self.assert_compatible_checkout(*self.rotated_registry())

    def test_active_survives_regular_change_to_other_workspace_composer(self):
        candidate, package = self.rotated_registry(change=CONVERSATION)
        self.execute(reject=True, between='echo dirty >> ' + CONVERSATION)
        ui.git(self.app, 'restore', CONVERSATION)
        self.assert_compatible_checkout(candidate, package)

    def test_active_rejects_other_workspace_composer_with_api_change(self):
        self.rotated_registry(change=CONVERSATION, with_api=True)
        self.execute(reject=True)

    def test_active_rejects_other_workspace_composer_replaced_by_symlink(self):
        self.rotated_registry(change=CONVERSATION, symlink=True)
        self.execute(reject=True)

    def assert_compatible_checkout(self, candidate, package):
        pointer = self.registry / 'current'
        identity = pointer.lstat()
        script = self.prefix + self.guard + f"""
deploy_invalidate_writer_state
git checkout -q --detach {candidate}
deploy_locked_hotel_op() {{ :; }}
php() {{
  if [[ "$2" == migration-status ]]; then printf 'PENDING: 0\\nCHECKSUM_MISMATCH: 0\\n'; fi
}}
deploy_locked_migrations {candidate} <<< "public_log_fence_ok={candidate}"
"""
        result = subprocess.run(['bash', '-c', script], cwd=self.app, text=True, capture_output=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('app_migration_pending_zero=' + candidate, result.stdout)
        self.assertEqual(json.loads(self.receipt.read_bytes())['app_sha'], candidate)
        self.assertEqual(pointer.readlink(), package)
        self.assertEqual(identity.st_ctime_ns, pointer.lstat().st_ctime_ns)
        php = "require 'services/Manager3WorkspaceAssets.php'; echo Manager3WorkspaceAssets::active(getcwd());"
        self.assertEqual(subprocess.check_output(['php', '-n', '-r', php], cwd=self.app, timeout=5),
                         package.name.encode())

    def test_restored_bundled_keeps_history_without_pinning_inactive_core(self):
        _, package = self.rotated_registry(change='manager3/manager3-inbox.css', restore=True)
        self.execute(reject=True, between='touch ' + shlex.quote(str(package / 'reader.js')))
        self.execute()

    def test_active_refuses_different_checkout_before_migration(self):
        candidate, _ = self.rotated_registry()
        script = self.prefix + self.guard + f'deploy_locked_migrations {candidate} </dev/null'
        result = subprocess.run(['bash', '-c', script], cwd=self.app, text=True, capture_output=True, timeout=5)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('manager3_core_guard=checkout_changed', result.stderr)
        self.assertNotIn('app_migration_gate_ready', result.stdout)

    def test_active_rejects_changed_publisher_before_execution(self):
        self.rotated_registry(change='tools/manager3_ui_journal.py', substitute=True)
        self.execute(reject=True)
        self.assertFalse((self.app / 'executed-substitute').exists())

    def test_active_rejects_changed_indirect_contract(self):
        self.rotated_registry(change='services/Manager3ReadHttp.php')
        self.execute(reject=True)

    def test_active_rejects_changed_bundled_core(self):
        self.rotated_registry(change='manager3/manager3-inbox.css')
        self.execute(reject=True)

    def test_observer_uses_pinned_objects_and_detects_drift(self):
        _, package = self.rotated_registry()
        self.execute(reject=True, between='flock -u 6')
        self.execute(reject=True, between='echo changed >> tools/manager3_ui_journal.py')
        ui.git(self.app, 'restore', 'tools/manager3_ui_journal.py')
        self.execute(reject=True, between='touch ' + shlex.quote(str(package / 'reader.css')))
        self.execute(reject=True, between='echo changed >> manager3/workspace.php')
        ui.git(self.app, 'restore', 'manager3/workspace.php')
        self.execute(reject=True, between='mv ../max-search-bot-private-logs/manager3-ui-operations/{available,pending}')
        (self.history / 'pending').rename(self.history / 'available')
        (self.registry / 'current').unlink()
        self.execute(reject=True)


if __name__ == '__main__':
    unittest.main()
