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
        (home / 'admission').write_text('null')
    if cut == 'changed_price_lock' and where == 'before':
        (home / 'monitor').rename(home / 'former_monitor')
        (home / 'monitor').touch()
    if cut == 'changed_stage' and where == 'before':
        (root / package['version'] / 'reader.js').write_bytes(b'different')
    if cut == 'price_revoked' and where == 'before':
        admission = home / 'admission'
        admission.write_text(json.dumps(dict(json.loads(admission.read_text()), price_clear=False)))
    if cut == 'writer_replaced' and where == 'before':
        (private / 'app-writer-state.json').write_bytes(b'original')
    if cut == 'lost_proof' and where == 'before':
        (private / (sha256((merge + '/activate').encode()).hexdigest() + '.confirmed')).unlink()

sync_directory = switch._sync
def sync_and_interrupt(directory):
    sync_directory(directory)
    stop('before' if directory == private else 'after')
switch._sync = sync_and_interrupt

def confirm(intent):
    if cut == 'lost_activation':
        (private / (sha256((merge + '/activate').encode()).hexdigest() + '.attempt')).unlink()
    _same(home / 'grant', wire)
    _same(private / 'app-writer-state.json', b'original')
    expected = dict(operation=op, action=action, package=package, repository_sha=merge)
    if 'recovery_snapshot' in grant:
        expected['recovery_snapshot'] = grant['recovery_snapshot']
    return intent == expected and grant['price_clear'] is True

observer = prepare_observer(app, merge, package, action, op)
active = 'current' in os.listdir(root)
try:
    if cut == 'reconcile':
        import fcntl
        fcntl.flock(6, fcntl.LOCK_EX | fcntl.LOCK_NB)
        state = inspect_attempt(observer, monitor)
        if action == 'activate' and state == 'v3':
            observer.observe_locked()
            (home / 'recovery').write_text(observer.snapshot_digest())
    elif use_runner:
        state = switch.activate_locked(observer, monitor, b'original')
    else:
        if inspect_slot(app, merge, monitor, active=active) != package:
            raise ValueError('different receipt')
        state = perform(observer, monitor, confirm, recovery_snapshot=grant.get('recovery_snapshot'))
except Replay:
    sys.exit('fixture_replay_refused')
print('fixture_observed=' + state, flush=True)
"""


# The production entry point never reads this file. Exercise its actual
# duplex loop with a runner-only, independently pinned synthetic grant.
RUNNER = r"""
from pathlib import Path
import json
from run_deploy_sync import run

def fresh():
    return json.loads(Path('../admission').read_text())

run(Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3], int(sys.argv[4]), sys.argv[5:], read_admission=fresh)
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
        if action == 'restore' and (self.home / 'recovery').exists():
            grant['recovery_snapshot'] = (self.home / 'recovery').read_text()
        use_runner = action == 'activate' and cut != 'reconcile'
        runner = None
        if use_runner:
            admission = dict(action=action, operation=operation, repository_sha=self.merge, package=self.package,
                             publisher=dict(pr=7, owner_id=9, comment_id=14, updated_at='2026-01-01T00:00:00Z'),
                             run_id='14', run_attempt=1, admitted=True, price_clear=True,
                             writer_sha256=sha256(b'original').hexdigest())
            if cut == 'wrong_version':
                admission['package'] = dict(self.package, version='0' * 64 + '-' + '1' * 64)
            if cut == 'wrong_run':
                admission['run_id'] = '15'
            if cut == 'wrong_operation':
                admission['operation'] = sha256((self.merge + '/restore').encode()).hexdigest()
            (self.home / 'admission').write_text(json.dumps(admission))
            runner = self.home / 'runner.py'
            runner.write_text(f"import sys\nsys.path.insert(0, {str(fixture.ROOT / 'tools')!r})\n" + RUNNER)
            if cut == 'no_grant':
                runner = None
        if cut != 'reconcile':
            (self.home / 'grant').write_text(json.dumps(grant, sort_keys=True))
        (self.home / 'stand.py').write_text(
            f'use_runner={use_runner!r}\nfixture_path={str(self.app)!r}\ngrant={grant!r}\ncut={cut!r}\n' + STAND)
        # Reuse the production lock sequence and runner. Substitute only the
        # test process and explicitly refuse the ordinary APP continuation.
        script = self.script().replace('python3 -ISB tools/manager3_deploy_prewrite.py "$1" "$deploy_monitor_journal"',
                                       'python3 -ISB ../stand.py').replace(
            '    python3 -ISB ../stand.py || return 1', '    python3 -ISB ../stand.py || return 1\n    return 1')
        self.channel[1].write_text(script.replace('deploy_invalidate_writer_state "$1"',
                                                 'deploy_invalidate_writer_state ' + self.merge))
        log = self.send(self.channel, mode, runner_script=runner)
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

    def refused(self, cut='complete', mode='ok'):
        log = self.transition('activate', cut, mode)
        self.assertNotIn('fixture_observed=', log)
        self.assertFalse((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 1)
        self.assertFalse(list(self.private.glob('*.confirmed')))

    def test_observation_is_insufficient(self):
        self.refused('no_grant')

    def test_no_authority_for_another_run(self):
        self.refused('wrong_run')

    def test_no_authority_for_another_operation(self):
        self.refused('wrong_operation')

    def test_no_authority_for_another_version(self):
        self.refused('wrong_version')

    def test_new_owner_in_both_final_reads(self):
        self.refused(mode='new_owner')
        self.assertEqual((self.home / 'reads').read_text(), '1212')

    def test_second_deploy_after_journaling(self):
        self.refused(mode='late_duplicate')
        self.assertEqual((self.home / 'reads').read_text(), '121')

    def test_slot_released_during_last_read(self):
        self.refused(mode='late_release')
        self.assertEqual((self.home / 'reads').read_text(), '1212')

    def test_price_clear_revoked_before_final_grant(self):
        self.refused('price_revoked')
        self.assertEqual((self.home / 'reads').read_text(), '1212')

    def test_identical_writer_bytes_replaced(self):
        self.refused('writer_replaced')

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

    def test_restore_rejects_replaced_pointer_even_with_identical_target(self):
        self.transition('activate')
        pointer = self.registry / 'current'
        pointer.unlink()
        pointer.symlink_to(self.stage)
        self.transition('restore', 'replaced_pointer')
        self.assertTrue(pointer.is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 1)

    def test_missing_activation_record_during_restore(self):
        self.transition('activate')
        self.transition('restore', 'lost_activation')
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.confirmed'))), 1)

    def test_confirmation_disappears_during_restore(self):
        self.transition('activate')
        self.transition('restore', 'lost_proof')
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertFalse(list(self.private.glob('*.confirmed')))

    def test_recovery_requires_explicit_fresh_snapshot(self):
        self.transition('activate', 'after')
        self.transition('restore', 'without_recovery')
        self.transition('activate', 'reconcile')
        pointer = self.registry / 'current'
        pointer.unlink()
        pointer.symlink_to(self.stage)
        self.transition('restore', 'stale_recovery')
        self.assertTrue(pointer.is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 1)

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
