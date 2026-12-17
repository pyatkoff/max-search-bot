"""Both ends of the publisher channel with real Git and PHP, entirely local."""
from datetime import datetime, timedelta, timezone
from io import BytesIO
import json
from pathlib import Path
import subprocess
import tempfile
import time
import unittest
from unittest.mock import patch

import run_manager3_build_source as fixture
from manager3_inspect_2124_cases import Inspect2124Cases
from manager3_inspect_channel_2124_cases import Channel2124
from manager3_journal_cases import JournalCases
from manager3_delivery_lock_cases import DeliveryLockCases
from manager3_delivery_v2_lock_cases import IndependentLockCases
from run_manager3_ui_pair import fixture_record
from manager3_build_source import _digest
import deploy_app_writer_state as writer
import manager3_app_delivery as delivery
from manager3_app_switch import Unknown

ROOT = fixture.ROOT
ui = fixture.ui


class Delivery(DeliveryLockCases, IndependentLockCases, unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.top = Path(temp.name).resolve()
        self.source = source = fixture.Source()
        self.addCleanup(source.doCleanups)
        source.setUp()
        for name in writer.DEPENDENCY_ROOTS:
            (source.repo / name).mkdir(exist_ok=True)
        (source.repo / ui.READ_PROFILE).write_bytes(ui.DEFAULT_READ)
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

    def channel(self, action, decision=None):
        command = ['node',str(ROOT / 'tests/manager3_delivery_channel.js'),action]
        return subprocess.run(command,cwd=self.top,input=json.dumps(decision or self.decision).encode(),
                              stdout=subprocess.PIPE,timeout=60,check=True).stdout

    def server_owner(self):
        import manager3_server
        owner = self.decision['publisher']
        source, base = self.source, owner['base']
        source.git('checkout', '-q', '--detach', base)
        head = source.commit('services/Manager3ReadHttp.php', body=b'\n// independent PHP release\n')
        merge = source.git('-c','user.name=Fixture','-c','user.email=fixture@example.invalid',
                           'commit-tree',head+'^{tree}','-p',base,'-p',head,'-m','synthetic server PR')
        pin, _, _ = manager3_server.project(source.repo, base, head)
        return dict(owner, server=True, branch='server/m3-synthetic', source=head, merge=merge,
                    version=pin['version'], pr=201)

    def test_server_independent_rotations_and_rejection(self):
        import manager3_server
        ui_owner = self.decision['publisher']
        first = self.rotate(ui_owner, 'publish', 'bundled', 1, independent=True)
        service = self.server_owner()
        with self.assertRaises(ValueError):
            self.rotate(dict(service, server=False), 'publish', 'bundled', 2, independent=True)
        with self.assertRaises(ValueError):
            self.rotate(service, 'publish', 'bundled', 2)
        with self.assertRaises(ValueError):
            manager3_server.project(self.source.repo, ui_owner['base'], ui_owner['source'])
        self.source.git('checkout','-q','--detach',ui_owner['base'])
        mixed = self.source.commit('services/Manager3ReadV1.php', 'services/Manager3ReadApp.php')
        with self.assertRaises(ValueError):
            manager3_server.project(self.source.repo, ui_owner['base'], mixed)
        second = self.rotate(service, 'publish', 'bundled', 2, independent=True, channel=True)
        self.assertEqual((self.registry / 'current').readlink().name, first['target'])
        root = self.registry.parent / 'manager3-server/releases'
        self.assertEqual((root / 'current').readlink().name, second['target'])
        self.rotate(ui_owner, 'restore', 'bundled', 3, independent=True, channel=True)
        self.assertEqual((root / 'current').readlink().name, second['target'])
        restored = self.rotate(service, 'restore', 'bundled', 4, independent=True, channel=True)
        self.assertEqual(restored['retained'],second['served'])
        self.assertFalse((root / 'current').is_symlink())
        self.assertFalse((self.registry / 'current').is_symlink())

    def test_invalid_server_blocks_ui_and_never_loads(self):
        self.rotate(self.decision['publisher'], 'publish', 'bundled', 1, independent=True)
        service = self.server_owner()
        second = self.rotate(service, 'publish', 'bundled', 2, independent=True)
        root = self.registry.parent / 'manager3-server/releases'
        code = root / second['target'] / 'Manager3ReadV1.php'
        code.chmod(0o600)
        code.write_bytes(b'<?php echo "unexpected";')
        code.chmod(0o400)
        probe = subprocess.run(['php','-n','-r',
            'require "services/Manager3ReadPortV1.php"; require "services/Manager3ReadServer.php"; '
            'try { Manager3ReadServer::load(); } catch (RuntimeException $e) { exit(42); }'],
            cwd=self.app,stdout=subprocess.PIPE)
        self.assertEqual((probe.returncode,probe.stdout),(42,b''))
        with self.assertRaises(ValueError):
            self.rotate(self.decision['publisher'], 'restore', 'bundled', 3, independent=True)
        self.assertTrue((self.registry / 'current').is_symlink())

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

        # The closed original pair remains immutable across later independent releases.
        legacy = {path: path.read_bytes() for path in self.history.glob('confirmed-*/operation.json')}
        self.assertEqual(len(legacy), 2)
        published = self.rotate(self.decision['publisher'], 'publish', 'bundled', 1)
        self.assertEqual(published['served'], activated['served'])
        self.assertEqual({path: path.read_bytes() for path in legacy}, legacy)

    def successor(self, body=b'\n/* B */\n'):
        src = self.source
        base = self.decision['publisher']['base']
        src.git('checkout', '-q', '--detach', base)
        source = src.commit(ui.INTERFACE['reader.css'], ui.INTERFACE['reader.js'], body=body)
        merge = src.git('-c','user.name=Fixture','-c','user.email=fixture@example.invalid',
                        'commit-tree',source+'^{tree}','-p',base,'-p',source,'-m','synthetic PR B')
        return dict(self.decision['publisher'], pr=15, source=source, merge=merge,
                    version=ui.package(src.repo,base,source,interface=True)[0]['version'])

    def rotate(self, owner, action, previous, attempt, *, channel=False, independent=False):
        self.source.git('checkout', '-q', '--detach', owner['merge'])
        slot = dict(owner['slot'], updated_at=f'2026-01-01T10:{attempt:02d}:00Z')
        publisher = dict(owner, slot=slot, run_id=str(100+attempt), action=action, previous=previous)
        if independent:
            expires = datetime.fromisoformat(owner['expires_at'].replace('Z', '+00:00')) + timedelta(seconds=attempt)
            grant = expires - timedelta(minutes=30)
            publisher['slot'] = dict(owner['slot'], grant_at=grant.strftime('%Y-%m-%dT%H:%M:%SZ'))
            publisher['expires_at'] = expires.strftime('%Y-%m-%dT%H:%M:%SZ')
        decision = dict(self.decision, publisher=publisher)
        if channel:
            result = json.loads(self.channel(action, decision))
        else:
            frame = BytesIO(delivery.build(self.source.repo, decision))
            meta = json.loads(frame.readline())
            with tempfile.TemporaryDirectory(dir=self.registry.parent) as temp:
                result = delivery.install(self.app, Path(temp), meta, frame, lambda d: (d, int(time.time()*1000)))
        self.assertEqual(result['phase'], 'rotation_confirmed')
        self.assertEqual(result['previous'], previous)
        self.assertEqual(result['command_sha256'], _digest(publisher))
        self.assertEqual(result['installed'], owner['base'])
        self.assertEqual(result['source'], owner['source'])
        self.assertEqual(result['version'], owner['version'])
        return result

    def test_delayed_dispatch_cannot_extend_grant(self):
        # Approval at 10:01, dispatch at 10:03. Refresh was still valid at
        # 10:30:59. The command arrives two seconds later within WINDOW.
        owner = self.decision['publisher']
        publisher = dict(owner, slot=dict(owner['slot'], grant_at='2026-01-01T10:01:00Z'),
                         action='publish', previous='bundled', run_id='101',
                         expires_at='2026-01-01T10:33:00Z')
        decision = dict(self.decision, publisher=publisher)
        frame = BytesIO(delivery.build(self.source.repo, decision))
        meta = json.loads(frame.readline())
        arrival = datetime(2026, 1, 1, 10, 31, 1, tzinfo=timezone.utc)
        with tempfile.TemporaryDirectory(dir=self.registry.parent) as temp, \
             patch.object(delivery, 'datetime', wraps=datetime) as wall:
            wall.now.return_value = arrival
            with self.assertRaises(ValueError, msg='late UI write accepted'):
                delivery.install(self.app, Path(temp), meta, frame, lambda d: (d, int(time.time()*1000)-2000))
        self.assertFalse(self.registry.exists() or self.history.exists())

    def test_separate_grants_keep_one_app_snapshot(self):
        owner = self.decision['publisher']
        free = dict(owner['slot'])
        published = self.rotate(owner, 'publish', 'bundled', 1, channel=True, independent=True)
        with self.assertRaises(ValueError):
            self.rotate(owner, 'restore', 'bundled', 1, independent=True)
        self.assertFalse((self.history/'pending').exists())
        self.assertEqual((self.registry/'current').readlink(), self.registry/owner['version'])
        restored = self.rotate(owner, 'restore', 'bundled', 2, channel=True, independent=True)
        self.assertEqual(restored['served'], published['retained'])
        self.assertEqual(owner['slot'], free)
        self.assertFalse((self.registry/'current').is_symlink())
        self.assertEqual(len(list(self.history.glob('confirmed-rotation-*'))), 2)
        self.assertEqual(ui.git(self.app,'status','--porcelain'), b'')

    def test_rotate_two_releases_and_restore_both_with_different_acquisitions(self):
        first = self.decision['publisher']
        second = self.successor()
        a = self.rotate(first, 'publish', 'bundled', 1)
        b = self.rotate(second, 'publish', a['target'], 2, channel=True)
        self.assertEqual(b['retained'], a['served'])
        self.assertEqual((self.registry/'current').readlink(), self.registry/second['version'])
        with self.assertRaises(ValueError):
            self.rotate(second, 'restore', 'bundled', 3)
        with self.assertRaises(ValueError):
            self.rotate(second, 'restore', a['target'], 2)
        with self.assertRaises(ValueError):
            self.rotate(dict(second, pr=87), 'restore', a['target'], 3)
        self.assertFalse((self.history/'pending').exists())
        restore = self.rotate(second, 'restore', a['target'], 3, channel=True)
        self.assertEqual(restore['served'], a['served'])
        self.assertEqual(restore['retained'], b['served'])
        final = self.rotate(first, 'restore', 'bundled', 4)
        self.assertEqual(final['served'], a['retained'])
        self.assertFalse((self.registry/'current').is_symlink())
        self.assertEqual(len(list(self.history.glob('confirmed-rotation-*'))),4)
        self.assertEqual(ui.git(self.app,'status','--porcelain'),b'')

    def full_profile(self, start, pr, *, change_ui=False):
        src = self.source
        src.git('checkout', '-q', '--detach', start)
        (src.repo / ui.READ_PROFILE).write_bytes(ui.FULL_READ)
        if change_ui:
            with (src.repo / ui.INTERFACE['reader.js']).open('ab') as stream:
                stream.write(b'\n/* next */\n')
        head = src.commit()
        owner = self.decision['publisher']
        base = owner['base']
        merge = src.git('-c','user.name=Fixture','-c','user.email=fixture@example.invalid',
                        'commit-tree', head+'^{tree}', '-p',base, '-p',head,'-m','read profile')
        return dict(owner, pr=pr, source=head, merge=merge,
                    version=ui.package(src.repo,base,head,interface=True)[0]['version'])

    def test_mixed_read_profile_never_provisions_the_first_registry(self):
        mixed = self.full_profile(self.decision['publisher']['source'],17)
        with self.assertRaises(ValueError):
            self.rotate(mixed,'publish','bundled',1)
        self.assertFalse(self.registry.exists() or self.history.exists())

    def test_compatible_app_retains_profile_and_requires_exact_retirement(self):
        first = self.decision['publisher']
        self.rotate(first,'publish','bundled',1)
        full = self.full_profile(first['source'],16)
        active = self.rotate(full,'publish',first['version'],2)
        base = self.advance_app(first, 'README.md')
        same_ui = self.successor(body=b'\n/* fixture */\n')
        with self.assertRaises(ValueError):
            self.rotate(same_ui,'retire',full['version'],3)
        self.assertEqual((self.registry/'current').readlink(), self.registry/full['version'])
        self.assertFalse((self.history/'pending').exists())
        same = self.full_profile(same_ui['source'],17)
        retired = self.rotate(same,'retire',full['version'],3,channel=True)
        self.assertEqual(retired['installed'],base)
        self.assertEqual(retired['retained'],active['served'])
        self.assertEqual(retired['target'],'bundled')

    def test_read_profile_on_bundled_changes_no_assets_and_restores(self):
        full = self.full_profile(self.decision['publisher']['base'], 16)
        result = self.rotate(full, 'publish', 'bundled', 1, channel=True)
        self.assertEqual(result['served'], result['retained'])
        self.assertEqual(self.rotate(full,'restore','bundled',2,channel=True)['target'], 'bundled')
        self.assertFalse((self.registry/'current').is_symlink())

    def test_read_profile_preserves_active_ui_and_switches_back_in_order(self):
        first = self.decision['publisher']
        initial = self.rotate(first,'publish','bundled',1)
        full = self.full_profile(first['source'],16)
        mixed = self.full_profile(first['source'],17,change_ui=True)
        for wrong in [mixed, self.full_profile(first['base'],18)]:
            with self.assertRaises(ValueError):
                self.rotate(wrong,'publish',first['version'],2)
            self.assertFalse((self.history/'pending').exists())
            self.assertFalse((self.registry/wrong['version']).exists())
        changed = self.rotate(full,'publish',first['version'],2,channel=True)
        self.assertEqual(changed['served'],initial['served'])
        self.assertEqual(changed['retained'],initial['served'])
        self.assertNotEqual(changed['target'],initial['target'])
        with self.assertRaises(ValueError):
            self.rotate(self.successor(),'publish',full['version'],3)
        self.assertFalse((self.history/'pending').exists())
        newer = self.rotate(mixed,'publish',full['version'],3,channel=True)
        self.assertNotEqual(newer['served'],initial['served'])
        for previous, owner, index in [(full,mixed,4),(first,full,5)]:
            restored = self.rotate(owner,'restore',previous['version'],index,channel=True)
            self.assertEqual(restored['served'],initial['served'])
            self.assertEqual(restored['target'],previous['version'])
        self.assertEqual(ui.git(self.app,'status','--porcelain'),b'')
        self.assertEqual(len(list(self.history.glob('confirmed-rotation-*'))),5)

    def advance_app(self, first, path):
        # Simulate the separately approved APP checkout and its writer receipt.
        self.source.git('checkout', '-q', '--detach', first['base'])
        base = self.source.commit(path)
        ui.git(self.app, 'fetch', '-q', str(self.source.repo), base)
        ui.git(self.app, 'checkout', '-q', '--detach', base)
        (self.registry.parent / 'app-writer-state.json').rename(self.top / 'prior-receipt')
        writer.publish(self.app, base, 'PENDING: 0\nCHECKSUM_MISMATCH: 0\n')
        record = fixture_record(base, run_id='21')
        self.decision = dict(record=record, publisher=dict(first, base=base, record_sha256=_digest(record)))
        return base

    def test_retire_rejects_different_core_even_if_all_four_assets_match(self):
        first = self.decision['publisher']
        old = self.rotate(first, 'publish', 'bundled', 1)['target']
        self.advance_app(first, 'manager3/workspace.php')
        same = self.successor(body=b'\n/* fixture */\n')
        with self.assertRaises(ValueError):
            self.rotate(same, 'retire', old, 2)
        self.assertFalse((self.history / 'pending').exists())
        self.assertEqual((self.registry / 'current').readlink(), self.registry / old)

    def test_retire_requires_new_base_and_exact_active_assets_before_reserving(self):
        first = self.decision['publisher']
        live = self.rotate(first, 'publish', 'bundled', 1)
        old = live['target']
        with self.assertRaises(ValueError):
            self.rotate(self.successor(), 'retire', old, 2)

        base = self.advance_app(first, 'README.md')
        wrong = self.successor()
        with self.assertRaises(ValueError):
            self.rotate(wrong, 'retire', old, 2)
        self.assertFalse((self.registry / wrong['version']).exists())
        self.assertFalse((self.history / 'pending').exists())
        self.assertTrue((self.history / 'available').is_dir())
        self.assertEqual((self.registry / 'current').readlink(), self.registry / old)

        same = self.successor(body=b'\n/* fixture */\n')
        self.assertNotEqual(same['version'], old)
        with self.assertRaises(ValueError):
            self.rotate(same, 'retire', 'bundled', 2)
        retired = self.rotate(same, 'retire', old, 2, channel=True)
        self.assertEqual((retired['active'], retired['target']), (old, 'bundled'))
        self.assertEqual(retired['served'], live['retained'])
        self.assertEqual(retired['retained'], live['served'])
        self.assertFalse((self.registry / 'current').is_symlink())
        for version in (old, same['version']):
            self.assertTrue((self.registry / version / 'manifest.json').is_file())
        self.assertEqual(ui.git(self.app, 'rev-parse', 'HEAD').decode().strip(), base)
        self.assertEqual(ui.git(self.app, 'status', '--porcelain'), b'')
        self.assertEqual(self.rotate(wrong, 'publish', 'bundled', 3)['target'], wrong['version'])

    def test_rotation_holds_slot_on_identical_file_replacement_during_readback(self):
        first = self.decision['publisher']
        self.rotate(first, 'publish', 'bundled', 1)
        second = self.successor()
        file = self.registry / first['version'] / 'reader.js'
        observe = delivery.page._observe

        def replace(*args):
            result = observe(*args)
            saved = file.rename(self.top / 'original')
            file.write_bytes(saved.read_bytes())
            return result

        with patch.object(delivery.page, '_observe', side_effect=replace), self.assertRaises(Unknown):
            self.rotate(second, 'publish', first['version'], 2)
        self.assertTrue((self.history/'pending/operation.json').is_file())
        self.assertFalse((self.history/'available').exists())
        self.assertEqual((self.registry/'current').readlink(), self.registry/second['version'])

    def test_rotation_stops_on_journal_sync_error_before_the_pointer(self):
        first = self.decision['publisher']
        with patch('manager3_app_rotation._sync_dir', side_effect=OSError('unknown')), self.assertRaises(Unknown):
            self.rotate(first, 'publish', 'bundled', 1)
        self.assertTrue((self.history/'pending').is_dir())
        self.assertFalse((self.history/'available').exists())
        self.assertFalse((self.registry/'current').is_symlink())

    def test_rotation_never_acknowledges_partial_page_or_adopts_pending(self):
        first = self.decision['publisher']
        with patch.object(delivery.page, '_observe', return_value={}), self.assertRaises(Unknown):
            self.rotate(first, 'publish', 'bundled', 1)
        self.assertTrue((self.history/'pending/operation.json').is_file())
        self.assertFalse((self.history/'available').exists())
        self.assertEqual((self.registry/'current').readlink(),self.registry/first['version'])
        with self.assertRaises(ValueError):
            self.rotate(first, 'restore', 'bundled', 2)
        self.assertTrue((self.history/'pending/operation.json').is_file())


if __name__ == '__main__':
    unittest.main()
