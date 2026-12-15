"""Both ends of the publisher channel with real Git and PHP, entirely local."""
from datetime import datetime, timedelta, timezone
import json
from pathlib import Path
import subprocess
import tempfile
import unittest

import run_manager3_build_source as fixture
from run_manager3_ui_pair import fixture_record
from manager3_build_source import _digest
import deploy_app_writer_state as writer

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
