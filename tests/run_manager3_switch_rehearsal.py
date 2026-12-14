"""One disposable checkout per test. There is deliberately no production writer entry point."""
from hashlib import sha256
import subprocess
import json
import fcntl
from pathlib import Path
import unittest

import run_manager3_deploy_prewrite_regression as fixture
import manager3_ui_preflight as reader
from manager3_ui_switch import check_confirmation
import manager3_ui_package as ui
from manager3_ui_switch_result import prepare_observer


# Injected only into a temporary copy of the prewrite process by the test.
# The workflow always exits before any mutation for this stage.
STAND = r"""
import json, os, sys
from pathlib import Path
from hashlib import sha256
sys.path.append(str(Path.cwd() / 'tools'))
from manager3_deploy_prewrite import inspect_slot
from manager3_ui_snapshot import _same
import manager3_ui_switch as switch
from manager3_ui_switch import perform, inspect_attempt, Replay
from manager3_ui_switch_result import prepare_observer

app = Path.cwd()
if app != Path(fixture_path) or app != Path(__file__).resolve().parent / 'app':
    raise ValueError('fixture only')
home = app.parent
monitor = home / 'monitor'
private = home / 'max-search-bot-private-logs'
root = private / 'manager3-ui-releases'
op = grant['operation']
merge = grant['repository_sha']
action = grant['action']
package = grant['package']
wire = json.dumps(grant, sort_keys=True).encode()

def stop(where):
    if cut == where:
        print('fixture_exit=' + where, flush=True)
        os._exit(88)
    if cut == 'revoke' and where == 'before':
        (home / 'grant').write_text('revoked')

sync_directory = switch._sync
def sync_and_interrupt(directory):
    sync_directory(directory)
    stop('before' if directory == private else 'after')
switch._sync = sync_and_interrupt

def confirm(intent):
    if cut == 'lost_activation':
        (private / (sha256((merge + '/activate').encode()).hexdigest() + '.attempt')).unlink()
    if cut == 'changed_price_lock':
        (home / 'monitor').rename(home / 'former_monitor')
        (home / 'monitor').touch()
    if cut == 'changed_stage':
        (root / package['version'] / 'reader.js').write_bytes(b'different')
    _same(home / 'grant', wire)
    _same(private / 'app-writer-state.json', b'original')
    return (intent == dict(operation=op, action=action, package=package, repository_sha=merge)
            and grant['price_clear'] is True)

observer = prepare_observer(app, merge, package, action, op)
active = 'current' in os.listdir(root)
try:
    if cut == 'reconcile':
        import fcntl
        fcntl.flock(6, fcntl.LOCK_EX | fcntl.LOCK_NB)
        state = inspect_attempt(observer, monitor)
    else:
        if inspect_slot(app, merge, monitor, active=active) != package:
            raise ValueError('different receipt')
        state = perform(observer, monitor, confirm)
except Replay:
    sys.exit('fixture_replay_refused')
print('fixture_observed=' + state, flush=True)
"""


class Switch(unittest.TestCase):
    git = fixture.Prewrite.git
    commit = fixture.Prewrite.commit
    merged = fixture.Prewrite.merged
    script = fixture.Prewrite.script
    send = fixture.Prewrite.send

    def setUp(self):
        fixture.Prewrite.setUp(self)
        self.home = self.app.parent
        self.stage = fixture.Prewrite.stage(self)
        self.channel = fixture.Prewrite.duplex(self)
        self.package = json.loads((self.registry / 'receipt.json').read_bytes())
        self.before = reader._observe(self.app, {})
        self.assets = {name: (self.stage / name).read_bytes() for name in ui.INTERFACE}

    def transition(self, action, cut='complete', mode='ok'):
        operation = sha256((self.merge + '/' + action).encode()).hexdigest()
        grant = dict(action=action, operation=operation, repository_sha=self.merge, package=self.package,
                     synthetic=True, price_clear=True)
        if cut != 'reconcile':
            (self.home / 'grant').write_text(json.dumps(grant, sort_keys=True))
        (self.home / 'stand.py').write_text(
            f'fixture_path={str(self.app)!r}\ngrant={grant!r}\ncut={cut!r}\n' + STAND)
        # Reuse the production lock sequence and runner. Substitute only the
        # test process and explicitly refuse the ordinary APP continuation.
        script = self.script().replace('python3 -ISB tools/manager3_deploy_prewrite.py "$1" "$deploy_monitor_journal"',
                                       'python3 -ISB ../stand.py').replace(
            '    python3 -ISB ../stand.py || return 1', '    python3 -ISB ../stand.py || return 1\n    return 1')
        self.channel[1].write_text(script.replace('deploy_invalidate_writer_state "$1"',
                                                 'deploy_invalidate_writer_state ' + self.merge))
        log = self.send(self.channel, mode)
        self.assertEqual(self.package, json.loads((self.registry / 'receipt.json').read_bytes()))
        active = (self.registry / 'current').is_symlink()
        def responses():
            return reader._observe(self.app, self.assets if active else {}, self.stage.name if active else None)

        if cut == 'changed_stage':
            self.assertFalse(active)
            self.assertNotEqual((self.stage / 'reader.js').read_bytes(), self.assets['reader.js'])
        self.assertEqual(self.assets if active else self.before, responses())
        if cut == 'complete' and mode == 'ok':
            self.assertIn('fixture_observed=' + ('v3' if action == 'activate' else 'bundled'), log)
            self.assertEqual({k: grant[k] for k in ('action', 'operation', 'package', 'repository_sha')},
                             json.loads((self.private / (operation + '.confirmed')).read_bytes())['intent'])
            observer = prepare_observer(self.app, self.merge, self.package, action, operation)
            with (self.registry / 'operation.lock').open('rb') as lock:
                fd = lock.fileno()
                fcntl.flock(fd, fcntl.LOCK_EX)
                result = check_confirmation(observer, fd)
                fcntl.flock(fd, fcntl.LOCK_SH)
                bodies = responses()
                self.assertEqual(result, observer.result(bodies))
                fcntl.flock(fd, fcntl.LOCK_EX)
                self.assertEqual(result, check_confirmation(observer, fd))
            if action == 'activate':
                # Feed the exact Python receipt and four PHP response bodies to
                # the runner. Its independent package has no live registry files.
                output = self.home / ('build-' + operation)
                ui.prepare(self.app, self.base, self.source, output, interface=True)
                payload = dict(package=self.package, merge=self.merge, operation=operation,
                               activation=result, bodies={k: v.decode() for k, v in bodies.items()})
                raw = subprocess.check_output(
                    ['node', str(fixture.ROOT / 'tests/manager3_interface_receipt.cjs'),
                     str(self.app), str(output)], input=json.dumps(payload).encode(), timeout=20)
                proof = json.loads(raw)
                self.assertEqual((self.base, self.merge, 'pending_closure', False),
                                 (proof['application_sha'], proof['repository_sha'],
                                  proof['phase'], proof['baseline_eligible']))
            print(json.dumps(result, sort_keys=True), flush=True)
        return log

    def test_install_then_restore_and_retain_version(self):
        self.transition('activate')
        self.transition('restore')
        for name, body in self.assets.items():
            url = f'{reader.ENDPOINT}?asset={name}&release={self.stage.name}'
            self.assertEqual(body, reader._php(self.app, url))

    def test_replaced_link_or_incomplete_read_blocks_confirmation(self):
        self.transition('activate')
        operation = sha256((self.merge + '/activate').encode()).hexdigest()
        observer = prepare_observer(self.app, self.merge, self.package, 'activate', operation)
        with (self.registry / 'operation.lock').open('rb') as lock:
            fd = lock.fileno()
            with self.assertRaises(ValueError):
                observer.observe_locked(fd)
            fcntl.flock(fd, fcntl.LOCK_EX)
            observer.observe_locked(fd)
            with self.assertRaises(ValueError):
                observer.result({'reader.js': self.assets['reader.js']})
            (self.registry / 'current').unlink()
            (self.registry / 'current').symlink_to(self.stage)
            with self.assertRaises(ValueError):
                observer.observe_locked(fd)

    def test_revocation_after_intent_keeps_the_old_pointer_and_cannot_replay(self):
        self.transition('activate', 'revoke')
        self.assertFalse((self.registry / 'current').is_symlink())
        self.assertFalse(list(self.private.glob('*.confirmed')))
        self.assertIn('fixture_observed=bundled', self.transition('activate', 'reconcile', mode='released'))
        self.assertIn('fixture_replay_refused', self.transition('activate', 'retry'))

    def test_monitor_changed_during_confirmation(self):
        self.transition('activate', 'changed_price_lock')
        self.assertFalse((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 1)
        self.assertFalse(list(self.private.glob('*.confirmed')))

    def test_changed_bytes_during_confirmation(self):
        self.transition('activate', 'changed_stage')
        self.assertFalse((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 1)
        self.assertFalse(list(self.private.glob('*.confirmed')))

    def test_changed_pointer_between_processes(self):
        self.transition('activate')
        operation = sha256((self.merge + '/activate').encode()).hexdigest()
        observer = prepare_observer(self.app, self.merge, self.package, 'activate', operation)
        with (self.registry / 'operation.lock').open('rb') as lock:
            fcntl.flock(lock.fileno(), fcntl.LOCK_EX)
            (self.registry / 'current').unlink()
            (self.registry / 'current').symlink_to(self.stage)
            with self.assertRaises(ValueError):
                check_confirmation(observer, lock.fileno())

    def test_missing_activation_record_during_restore(self):
        self.transition('activate')
        self.transition('restore', 'lost_activation')
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.confirmed'))), 1)

    def test_death_before_pointer(self):
        self.assertIn('fixture_exit=before', self.transition('activate', 'before'))
        self.assertIn('fixture_observed=bundled', self.transition('activate', 'reconcile', mode='released'))
        self.assertIn('fixture_replay_refused', self.transition('activate', 'retry'))
        self.assertFalse((self.registry / 'current').is_symlink())

    def test_death_after_pointer_requires_separate_restore(self):
        self.assertIn('fixture_exit=after', self.transition('activate', 'after'))
        self.assertIn('fixture_observed=v3', self.transition('activate', 'reconcile', mode='released'))
        self.assertIn('fixture_replay_refused', self.transition('activate', 'retry'))
        self.transition('restore', mode='released')
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertFalse(list(self.private.glob('*.confirmed')))
        self.transition('restore')

    def test_interrupted_restore_is_observed_without_retry(self):
        self.transition('activate')
        self.assertIn('fixture_exit=after', self.transition('restore', 'after'))
        self.assertIn('fixture_observed=bundled', self.transition('restore', 'reconcile'))
        self.assertIn('fixture_replay_refused', self.transition('restore', 'retry'))


if __name__ == '__main__':
    unittest.main()
