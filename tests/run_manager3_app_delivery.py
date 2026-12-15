"""Both ends of the publisher channel with real Git and PHP, entirely local."""
from datetime import datetime, timedelta, timezone
import json
from pathlib import Path
import shlex
import subprocess
import tempfile
import unittest
from unittest.mock import patch

import run_deploy_monitor_lock_regression as monitor
import run_manager3_build_source as fixture
from run_manager3_ui_pair import fixture_record
from manager3_build_source import _digest
import deploy_app_writer_state as writer
import manager3_app_core as core
import manager3_app_delivery as delivery

ROOT = fixture.ROOT
ui = fixture.ui


class Delivery(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.top = Path(temp.name).resolve()
        source = fixture.Source()
        self.addCleanup(source.doCleanups)
        source.setUp()
        for name in writer.DEPENDENCY_ROOTS:
            (source.repo / name).mkdir(exist_ok=True)
        for name in core._PUBLISHER_FILES:
            path = source.repo / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes((ROOT / name).read_bytes())
        base = source.commit('tools/fixture.py', 'config/fixture.php', 'migrations/fixture.php')
        head = source.commit(ui.INTERFACE['reader.css'], ui.INTERFACE['reader.js'])
        merge = source.git('-c','user.name=Fixture','-c','user.email=fixture@example.invalid',
                           'commit-tree',head+'^{tree}','-p',base,'-p',head,'-m','synthetic PR')
        source.git('checkout','-q','--detach',merge)
        (self.top / 'candidate').symlink_to(source.repo)
        (self.top / 'tools').symlink_to(ROOT / 'tools')
        self.app = self.top / 'www/app'
        self.app.mkdir(parents=True)
        ui.git(self.app, 'clone','-q','--no-local',str(source.repo),'.')
        ui.git(self.app, 'checkout','-q','--detach',base)
        private = self.app.parent / 'max-search-bot-private-logs'
        for path in [private / (name+'-releases/operation.lock') for name in ('hotel-catalogue','manager2-style')] + [
                self.top / 'channel-post-operations/monitor-price-after-collection-v1.jsonl']:
            path.parent.mkdir(parents=True,exist_ok=True)
            path.touch()
        writer.publish(self.app,base,'PENDING: 0\nCHECKSUM_MISMATCH: 0\n')
        record = fixture_record(base)
        record['repository_release']['expected_terminal'] = 'установлено, выпуск свободен'
        version = ui.package(source.repo,base,head,interface=True)[0]['version']
        self.decision = dict(record=record,publisher=dict(pr=12,slot=dict(comment_id=123,owner_id=456,updated_at='2026-01-01T10:00:00Z'),source=head,base=base,merge=merge,version=version,
            action='activate',run_id='13',record_sha256=_digest(record),
            expires_at=(datetime.now(timezone.utc)+timedelta(minutes=10)).strftime('%Y-%m-%dT%H:%M:%SZ')))
        self.history = private / 'manager3-ui-operations'
        self.registry = private / 'manager3-ui-releases'

    def channel(self, action):
        command = ['node',str(ROOT / 'tests/manager3_delivery_channel.js'),action]
        return subprocess.run(command,cwd=self.top,input=json.dumps(self.decision).encode(),
                              stdout=subprocess.PIPE,timeout=60,check=True).stdout

    def test_compatible_core_source_is_not_permission_to_move_an_active_first_ui(self):
        pub = self.decision['publisher']
        base, version = pub['base'], pub['version']
        source = (self.top / 'candidate').resolve()
        pin = delivery.prepare(source, pub, False)
        received = fixture.prepare_received_switch(
            source, pin, installed_repo=self.app, installed=base,
            record_digest=pub['record_sha256'], read_record=lambda: self.decision['record'])
        plan = core.prepare_first_switch(received, self.app)
        proposal = fixture.Source()
        proposal.repo = self.app.parent / 'proposed'
        proposal.repo.mkdir()
        ui.git(proposal.repo, 'clone', '-q', '--no-local', str(self.app), '.')
        good = proposal.commit('other.php')
        for path in ('manager/lib/ManagerHttp.php', 'services/Manager3ReadAccess.php',
                     'services/ManagerPreparedReplyService.php', 'services/indirect.php',
                     'manager3/manager3-session.mjs', ui.INTERFACE['reader.css'],
                     'config/fixture.php', 'tools/deploy_locked_migrations.sh',
                     'tools/deploy_hotel_catalogue_guard.sh', '.github/workflows/deploy.yml',
                     'tools/manager3_app_close.js', 'tools/manager3_restore_history.py'):
            proposal.git('checkout', '-q', '--detach', good)
            changed = proposal.commit(path)
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'incompatible|contracts'):
                plan.observe_core_source(proposal.repo, changed)
        proposal.git('checkout', '-q', '--detach', good)
        # Both commits match, but an independently trusted checkout has
        # different migration guards. Comparing the two commits alone fails.
        guard = proposal.repo / 'tools/deploy_locked_migrations.sh'
        original = guard.read_bytes()
        guard.write_bytes(original + b'\n# different checkout\n')
        with patch.object(ui, 'ROOT', proposal.repo), self.assertRaisesRegex(ValueError, 'unreviewed APP guards'):
            plan.observe_core_source(proposal.repo, good)
        guard.write_bytes(original)
        for candidate in (base, good[:12]):
            with self.subTest(candidate=candidate), self.assertRaisesRegex(ValueError, 'full CORE'):
                plan.observe_core_source(proposal.repo, candidate)
        # A real APP would already have imported the proposed objects for
        # its checkout. Keep HEAD at the verified installation.
        pack = ui.git(proposal.repo, 'pack-objects', '--stdout', '--revs', input=(good + '\n').encode())
        ui.git(self.app, 'unpack-objects', '-q', input=pack)
        report = plan.observe_core_source(self.app, good)
        self.assertEqual(report, dict(
            phase='first_core_source_observation_only', installed=base, candidate=good,
            source=pub['source'], version=version, merge=pub['merge'],
            review_sha256=pin['review_sha256'], record_sha256=pub['record_sha256'],
            manager3_admitted=False, perform_actions=False))
        self.assertFalse(self.registry.exists() or self.history.exists())

        # Both disposable APP copies can still read all four active URLs.
        # Only the original installation owns the first activation and return.
        self.channel('activate')
        for app in (self.app, proposal.repo):
            self.assertTrue(delivery.verify_page(app, pin, version))
        with self.assertRaisesRegex(ValueError, 'changed Manager3 checkout'):
            received._current(proposal.repo)
        record = self.history / ('confirmed-' + version) / 'operation.json'
        writer_state = self.registry.parent / 'app-writer-state.json'
        pointer = self.registry / 'current'
        evidence = (record, writer_state, pointer, self.history / 'available')
        before = tuple(core._identity(path) for path in evidence)
        self.assertEqual(plan.observe_core_source(proposal.repo, good), report)

        journal = self.top / 'channel-post-operations/monitor-price-after-collection-v1.jsonl'
        self.assertEqual(monitor.GUARD.count(monitor.JOURNAL_BINDING), 1)
        script = monitor.GUARD.replace(monitor.JOURNAL_BINDING, 'deploy_monitor_journal=' + shlex.quote(str(journal)))
        script += """
source tools/deploy_hotel_catalogue_guard.sh
source tools/deploy_locked_migrations.sh
deploy_hotel_catalogue_guard "$PWD" "$1"
deploy_manager3_core_guard "$PWD" "$1"
deploy_invalidate_writer_state
"""
        result = subprocess.run(['bash', '-c', script, 'sync', good], cwd=self.app,
                                capture_output=True, timeout=10)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(b'manager3_core_guard=active_requires_compatible_core', result.stderr)
        self.assertEqual(tuple(core._identity(path) for path in evidence), before)
        self.assertEqual(ui.git(self.app, 'rev-parse', 'HEAD').decode().strip(), base)
        self.assertTrue(delivery.verify_page(self.app, pin, version))
        self.decision['publisher'].update(action='rollback', run_id='14')
        self.assertEqual(json.loads(self.channel('rollback'))['target'], 'bundled')
        for app in (self.app, proposal.repo):
            self.assertTrue(delivery.verify_page(app, pin, 'bundled'))

    def test_roundtrip(self):
        self.channel('withdraw')
        self.assertFalse(self.history.exists() or self.registry.exists())
        self.channel('late')
        self.channel('damaged')
        self.assertFalse(self.history.exists() or self.registry.exists())
        activated = json.loads(self.channel('activate'))
        self.assertTrue((self.registry/'current').is_symlink())
        self.assertEqual(activated['target'], self.decision['publisher']['version'])
        self.decision['publisher'].update(action='rollback',run_id='14')
        self.decision['publisher']['slot']['comment_id'] += 1
        self.channel('foreign')
        self.assertTrue((self.registry/'current').is_symlink())
        self.assertFalse((self.history/'pending').exists())
        self.decision['publisher']['slot']['comment_id'] -= 1
        returned = json.loads(self.channel('rollback'))
        self.assertEqual(returned['target'], 'bundled')
        self.assertEqual({name for name in returned['served'] if returned['served'][name]!=activated['served'][name]},
                         {'reader.css','reader.js'})
        self.assertFalse((self.registry/'current').is_symlink())
        self.assertTrue((self.history/'confirmed-bundled/operation.json').is_file())
        self.channel('replay')
        self.assertFalse((self.registry/'current').is_symlink())
        self.assertEqual(ui.git(self.app,'rev-parse','HEAD').decode().strip(),returned['installed'])
        self.assertEqual(ui.git(self.app,'status','--porcelain'),b'')


if __name__ == '__main__':
    unittest.main()
