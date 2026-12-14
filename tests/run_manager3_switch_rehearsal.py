"""One disposable checkout per test. There is deliberately no production writer entry point."""
from base64 import b64encode
from contextlib import ExitStack
from hashlib import sha256
import subprocess
import json
import fcntl
from pathlib import Path
import unittest

import run_manager3_deploy_prewrite_regression as fixture
import manager3_ui_preflight as reader
from manager3_ui_switch import check_confirmation
from manager3_deploy_prewrite import held
from manager3_ui_snapshot import _identity, _same
import manager3_ui_package as ui
from manager3_ui_switch_result import prepare_observer


# Injected only into a temporary copy of the prewrite process by the test.
# The workflow always exits before any mutation for this stage.
STAND = r"""
import fcntl, json, os, sys, time
from pathlib import Path
from hashlib import sha256
sys.path.append(str(Path.cwd() / 'tools'))
from manager3_deploy_prewrite import inspect_slot
from manager3_ui_snapshot import _same, PreparedInterface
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
    if cut in ('revoke', 'replay_admission') and where == 'before':
        (home / 'admission').write_text('null')
    if cut == 'changed_price_lock' and where == 'before':
        (home / 'monitor').rename(home / 'former_monitor')
        (home / 'monitor').touch()
    if cut == 'changed_m2_lock' and where == 'before':
        lock = private / 'manager2-style-releases/operation.lock'
        lock.rename(home / 'former_m2_lock')
        lock.touch()
    if cut == 'changed_stage' and where == 'before':
        (root / package['version'] / 'reader.js').write_bytes(b'different')
    if cut in ('price_revoked', 'price_replay') and where == 'before':
        admission = home / 'admission'
        admission.write_text(json.dumps(dict(json.loads(admission.read_text()), price_clear=False)))
    if cut == 'writer_replaced' and where == 'before':
        (private / 'app-writer-state.json').write_bytes(b'original')
    if cut == 'lost_activation' and where == 'before':
        (private / (sha256((merge + '/activate').encode()).hexdigest() + '.attempt')).unlink()
    if cut == 'changed_core' and where == 'before':
        (app / 'services/Manager3PreviewAccess.php').write_bytes(b'changed')
    if cut == 'lost_proof' and where == 'before':
        (private / (sha256((merge + '/activate').encode()).hexdigest() + '.confirmed')).unlink()

sync_directory = switch._sync
def sync_and_interrupt(directory):
    sync_directory(directory)
    stop('before' if directory == private else 'after')
switch._sync = sync_and_interrupt

def confirm(intent):
    _same(home / 'grant', wire)
    _same(private / 'app-writer-state.json', b'original')
    expected = dict(operation=op, action=action, package=package, repository_sha=merge,
                    publisher_digest=grant['publisher_digest'])
    if 'recovery_snapshot' in grant:
        expected['recovery_snapshot'] = grant['recovery_snapshot']
    return intent == expected and grant['price_clear'] is True

building = time.monotonic_ns()
prepared = PreparedInterface(app, package['base'], package['source'])
if prelock:
    print('fixture_prepared_ns=' + str(time.monotonic_ns() - building), flush=True)
    import manager3_ui_package as ui
    def forbidden(*args, **kwargs):
        raise AssertionError('rebuilt interface after preparation')
    ui.package = ui._reader = ui.read_blobs = forbidden
    paths = (monitor, private / 'hotel-catalogue-releases/operation.lock',
             private / 'manager2-style-releases/operation.lock', root / 'operation.lock')
    started = time.monotonic_ns()
    for fd, path in zip((9, 8, 7, 6), paths, strict=True):
        original = os.open(path, os.O_RDONLY)
        if original != fd:
            os.dup2(original, fd)
            os.close(original)
        fcntl.flock(fd, (fcntl.LOCK_SH if fd == 6 else fcntl.LOCK_EX) | fcntl.LOCK_NB)

observer = prepare_observer(app, merge, package, action, op, prepared=prepared,
                            publisher_digest=grant['publisher_digest'])
active = 'current' in os.listdir(root)
try:
    if cut == 'reconcile':
        fcntl.flock(6, fcntl.LOCK_EX | fcntl.LOCK_NB)
        state = inspect_attempt(observer, monitor)
        if action == 'activate' and state == 'v3':
            observer.observe_locked()
            (home / 'recovery').write_text(observer.snapshot_digest())
    elif use_runner:
        change = switch.activate_locked if action == 'activate' else switch.restore_locked
        state = change(observer, monitor, b'original')
    else:
        if inspect_slot(app, merge, monitor, active=active, prepared=prepared) != package:
            raise ValueError('different receipt')
        state = perform(observer, monitor, confirm, recovery_snapshot=grant.get('recovery_snapshot'))
except Replay:
    sys.exit('fixture_replay_refused')
if prelock:
    print('fixture_locked_ns=' + str(time.monotonic_ns() - started), flush=True)
print('fixture_observed=' + state, flush=True)
"""


# The production entry point never reads this file. Exercise its actual
# duplex loop with a runner-only, independently pinned synthetic grant.
RUNNER = r"""
from pathlib import Path
import json
import subprocess
import time
import select
import signal
from contextlib import closing
from types import SimpleNamespace
import run_deploy_sync

delay = 0
if cut in ('stall_probe', 'stall_prewrite'):
    run_deploy_sync.ADMISSION_TIMEOUT = 0.5
if cut == 'short_checkout':
    sys.argv[4] = str(int(time.time()) + 2)
run_deploy_sync.time = SimpleNamespace(time=time.time, monotonic=lambda: time.monotonic() + delay)
with subprocess.Popen(['node', str(Path(sys.path[0]).parent / 'tests/manager3_admission_fixture.cjs')],
                      stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as issuer, closing(issuer.stdin):
    authority = issuer.stdout.readline().strip()
    if cut == 'wrong_key':
        authority = authority[:-2] + ('00' if authority[-2:] != '00' else '01')
    saved = None

    def fresh(query):
        global saved, delay
        if cut == 'stall_' + query['stage'] or cut == 'short_checkout':
            # No request on the issuer pipe. Its output cannot become ready.
            started = time.monotonic()
            armed = signal.getitimer(signal.ITIMER_REAL)[0]
            try:
                select.select([issuer.stdout], [], [], 4)
            except Exception:
                # A transport may catch TimeoutError and resume its wait.
                Path('../timeout-caught').touch()
                select.select([issuer.stdout], [], [], 4)
            finally:
                Path('../wait.json').write_text(json.dumps(dict(stage=query['stage'], armed=armed,
                    elapsed=time.monotonic()-started)))
            raise AssertionError('issuer wait was not interrupted')
        if saved and cut in ('replay_admission', 'price_replay'):
            return saved
        if saved and cut == 'late_admission':
            delay += 11
        if saved and cut == 'other_nonce':
            query['nonce'] = '0' * 64
        if saved and cut == 'other_request':
            query['request_digest'] = '0' * 64
        if saved and cut == 'other_chain':
            query['previous_signature'] = '0' * 128
        print(json.dumps(query), file=issuer.stdin, flush=True)
        response = json.loads(issuer.stdout.readline())
        if saved and cut == 'wrong_signature':
            response['signature'] = '0' * 128
        if saved and cut == 'unsigned':
            del response['signature']
        saved = response
        return response

    run_deploy_sync.run(Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3], int(sys.argv[4]), sys.argv[5:],
                        read_admission=fresh, admission_key=authority)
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

    def transition(self, action, cut='complete', mode='ok', *, prelock=False):
        publisher = dict(pr=7, owner_id=8 if mode == 'replacement' else 9, comment_id=14,
                         updated_at='2026-01-01T00:00:00Z')
        operation = sha256((self.merge + '/' + action).encode()).hexdigest()
        grant = dict(action=action, operation=operation, repository_sha=self.merge, package=self.package,
                     publisher_digest=sha256(json.dumps(publisher, sort_keys=True).encode()).hexdigest(),
                     synthetic=True, price_clear=True)
        if cut == 'wrong_publisher_pin':
            grant['publisher_digest'] = '0' * 64
        self.publisher_digest = grant['publisher_digest']
        if action == 'restore' and (self.home / 'recovery').exists():
            grant['recovery_snapshot'] = (self.home / 'recovery').read_text()
        use_runner = cut != 'reconcile' and 'recovery_snapshot' not in grant
        runner = None
        if use_runner:
            admission = dict(action=action, operation=operation, repository_sha=self.merge, package=self.package,
                             publisher=publisher,
                             run_id='14', run_attempt=1, admitted=True, price_clear=True,
                             writer_sha256=sha256(b'original').hexdigest())
            if cut == 'wrong_version':
                admission['package'] = dict(self.package, version='0' * 64 + '-' + '1' * 64)
            if cut == 'wrong_run':
                admission['run_id'] = '15'
            if cut == 'wrong_operation':
                admission['operation'] = sha256((self.merge + '/restore').encode()).hexdigest()
            if cut == 'activation_grant':
                admission.update(action='activate', operation=sha256((self.merge + '/activate').encode()).hexdigest())
            if cut == 'initial_price_denied':
                admission['price_clear'] = False
            if cut == 'initial_revoked':
                admission = None
            (self.home / 'admission').write_text(json.dumps(admission))
            runner = self.home / 'runner.py'
            runner.write_text(f"cut={cut!r}\nimport sys\nsys.path.insert(0, {str(fixture.ROOT / 'tools')!r})\n" + RUNNER)
            if cut == 'no_grant':
                runner = None
        if cut != 'reconcile':
            (self.home / 'grant').write_text(json.dumps(grant, sort_keys=True))
        (self.home / 'stand.py').write_text(
            f'prelock={prelock!r}\nuse_runner={use_runner!r}\nfixture_path={str(self.app)!r}\ngrant={grant!r}\ncut={cut!r}\n' + STAND)
        # Reuse the production lock sequence and runner. Substitute only the
        # test process and explicitly refuse the ordinary APP continuation.
        script = self.script().replace('python3 -ISB tools/manager3_deploy_prewrite.py "$1" "$deploy_monitor_journal"',
                                       'python3 -ISB ../stand.py').replace(
            '    python3 -ISB ../stand.py || return 1', '    python3 -ISB ../stand.py || return 1\n    return 1')
        script = script.replace('deploy_invalidate_writer_state "$1"', 'deploy_invalidate_writer_state ' + self.merge)
        if prelock:
            # This synthetic server starts before the locks. All other cases
            # continue to exercise the existing lock-owning shell.
            script = 'python3 -ISB ../stand.py'
        self.channel[1].write_text(script)
        log = self.send(self.channel, mode, runner_script=runner)
        self.assertNotIn('manager3_v3_restore=', log)
        self.assertEqual(self.package, json.loads((self.registry / 'receipt.json').read_bytes()))
        active = (self.registry / 'current').is_symlink()
        def responses():
            return reader._observe(self.app, self.assets if active else {}, self.stage.name if active else None)

        if cut == 'changed_core':
            self.assertTrue(active)
            self.assertEqual((self.app / 'services/Manager3PreviewAccess.php').read_bytes(), b'changed')
            return log
        if cut == 'changed_stage':
            self.assertFalse(active)
            self.assertNotEqual((self.stage / 'reader.js').read_bytes(), self.assets['reader.js'])
        self.assertEqual(self.assets if active else self.before, responses())
        if cut == 'complete' and mode == 'ok':
            self.assertIn('fixture_observed=' + ('v3' if action == 'activate' else 'bundled'), log)
            self.assertEqual({k: grant[k] for k in ('action', 'operation', 'package', 'repository_sha', 'publisher_digest')},
                             json.loads((self.private / (operation + '.confirmed')).read_bytes())['intent'])
            observer = prepare_observer(self.app, self.merge, self.package, action, operation,
                                        publisher_digest=self.publisher_digest)
            runner, _, env, _ = self.channel
            output = self.home / ('build-' + operation)
            if use_runner:
                ui.prepare(runner, self.base, self.source, output, interface=True)
            with ExitStack() as stack:
                # Acquire fresh evidence locks in Deploy order after the server process exits.
                locks = {}
                for path in (self.home / 'monitor', self.private / 'hotel-catalogue-releases/operation.lock',
                             self.private / 'manager2-style-releases/operation.lock', self.registry / 'operation.lock'):
                    fd = stack.enter_context(path.open('rb')).fileno()
                    fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    locks[path] = fd
                writer = _identity(self.writer)

                def verify():
                    for name, number in locks.items():
                        held(name, number, 'WRITE')
                    self.assertEqual(_identity(self.writer), writer)
                    _same(self.writer, b'original')
                    return check_confirmation(observer, fd)

                result = verify()
                fcntl.flock(fd, fcntl.LOCK_SH)
                bodies = responses()
                self.assertEqual(result, observer.result(bodies))
                fcntl.flock(fd, fcntl.LOCK_EX)
                final = verify()
                self.assertEqual(result, final)
                if use_runner:
                    payload = dict(package=self.package, merge=self.merge, operation=operation,
                                   confirmation=result, final=final, prior=getattr(self, 'activation_proof', None),
                                   bodies={k: b64encode(v).decode() for k, v in bodies.items()})
                    self.replay = (runner, output, env, payload)
                    fcntl.flock(fd, fcntl.LOCK_SH)
                    proof = self.collect()
                    fcntl.flock(fd, fcntl.LOCK_EX)
                    self.assertEqual(result, verify())
                    self.assertEqual(proof['assets'], result['assets'])
                    if action == 'activate':
                        self.activation_proof = proof
                    else:
                        self.assertEqual(proof['activation_digest'], self.activation_proof['switch_digest'])
                        self.assertEqual(proof['kind'], 'manager3_restore')
                        self.assertIs(proof['ready'], False)
                        self.assertIs(proof['perform_actions'], False)
                    phase = 'pending_closure' if action == 'activate' else 'bundled_verified'
                    self.assertEqual((self.base, self.merge, phase, False),
                                     (proof['application_sha'], proof['repository_sha'],
                                      proof['phase'], proof['baseline_eligible']))
            print(json.dumps(result, sort_keys=True), flush=True)
        return log

    def collect(self, *, negative=False):
        runner, output, env, payload = self.replay
        raw = subprocess.check_output(
            ['node', str(fixture.ROOT / 'tests/manager3_interface_receipt.cjs'), str(runner), str(output)],
            env=env, cwd=runner, input=json.dumps(dict(payload, negative=negative)).encode(), timeout=20)
        return json.loads(raw)

    def test_restore_proof_refuses_stale_publisher_grant_and_content(self):
        self.transition('activate')
        self.transition('restore')
        self.assertEqual(self.collect(negative=True), {'refused': True})

    def test_prepared_round_trip(self):
        for action in ('activate', 'restore'):
            log = self.transition(action, prelock=True)
            self.assertIn('fixture_locked_ns=', log)
            # The independent receipt collector also reads main twice after each operation.
            self.assertEqual((self.home / 'reads').read_text(), '121212')
            (self.home / 'reads').unlink()

    def refused_restore(self, cut, mode='ok', reads='1212'):
        self.transition('activate')
        (self.home / 'reads').unlink()
        log = self.transition('restore', cut, mode, prelock=True)
        self.assertNotIn('fixture_observed=', log)
        self.assertEqual((self.home / 'reads').read_text(), reads)
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 2)
        self.assertEqual(len(list(self.private.glob('*.confirmed'))), 1)

    def test_restore_requires_distinct_grant(self):
        self.refused_restore('activation_grant', reads='12')

    def test_restore_is_not_a_cli_capability(self):
        self.refused_restore('no_grant', reads='12')

    def test_restore_refuses_revocation(self):
        self.refused_restore('revoke')
        self.assertIn('fixture_replay_refused', self.transition('restore', 'retry'))

    def test_restore_rejects_cached_admission_after_revocation(self):
        self.refused_restore('replay_admission')

    def test_restore_rejects_cached_admission_after_price_revocation(self):
        self.refused_restore('price_replay')

    def test_restore_refuses_late_signed_response(self):
        self.refused_restore('late_admission')

    def stalled_admission(self, cut, stage):
        self.transition('activate')
        log = self.transition('restore', cut, prelock=True)
        self.assertFalse((self.home / 'timeout-caught').exists())
        self.assertIn('TimeoutError:', log)
        self.assertNotIn('fixture_observed=', log)
        wait = json.loads((self.home / 'wait.json').read_text())
        self.assertEqual(wait['stage'], stage)
        ceiling = 2 if cut == 'short_checkout' else 0.5
        self.assertTrue(0 < wait['armed'] <= ceiling)
        self.assertLess(wait['elapsed'], ceiling + 1)
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 2 if stage == 'prewrite' else 1)
        self.assertEqual(len(list(self.private.glob('*.confirmed'))), 1)
        with ExitStack() as locks:
            for path in (self.home / 'monitor', self.private / 'hotel-catalogue-releases/operation.lock',
                         self.private / 'manager2-style-releases/operation.lock', self.registry / 'operation.lock'):
                fd = locks.enter_context(path.open('rb')).fileno()
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if stage == 'prewrite':
            self.assertIn('fixture_replay_refused', self.transition('restore', 'retry'))

    def test_successful_read_restores_only_remaining_checkout_budget(self):
        import signal
        import time
        from run_deploy_sync import admission_window
        self.assertEqual(signal.getitimer(signal.ITIMER_REAL), (0, 0))
        signal.setitimer(signal.ITIMER_REAL, 40)
        try:
            with admission_window():
                self.assertTrue(0 < signal.getitimer(signal.ITIMER_REAL)[0] <= 10)
                time.sleep(0.05)
            self.assertTrue(10 < signal.getitimer(signal.ITIMER_REAL)[0] < 39.96)
        finally:
            signal.setitimer(signal.ITIMER_REAL, 0)

    def test_stalled_probe_stops_before_intent(self):
        self.stalled_admission('stall_probe', 'probe')

    def test_stalled_prewrite_preserves_intent_without_replay(self):
        self.stalled_admission('stall_prewrite', 'prewrite')

    def test_shorter_checkout_budget_survives_admission(self):
        self.stalled_admission('short_checkout', 'probe')

    def test_restore_refuses_wrong_challenge(self):
        self.refused_restore('other_nonce')

    def blocked_probe(self, cut, reason='Manager3 initial admission refused'):
        self.transition('activate')
        log = self.transition('restore', cut)
        self.assertIn(reason, log)
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 1)
        self.assertEqual(len(list(self.private.glob('*.confirmed'))), 1)

    def test_restore_requires_independent_key_before_intent(self):
        self.blocked_probe('wrong_key', 'Manager3 admission unconfirmed')

    def test_restore_refuses_initial_price_denial_before_intent(self):
        self.blocked_probe('initial_price_denied')

    def test_restore_refuses_initial_revocation_before_intent(self):
        self.blocked_probe('initial_revoked')

    def test_restore_refuses_wrong_request_signature(self):
        self.refused_restore('other_request')

    def test_restore_refuses_wrong_probe_signature(self):
        self.refused_restore('other_chain')

    def test_restore_refuses_forged_signature(self):
        self.refused_restore('wrong_signature')

    def test_restore_refuses_unsigned_final_grant(self):
        self.refused_restore('unsigned')

    def test_restore_refuses_price_revocation(self):
        self.refused_restore('price_revoked')

    def test_restore_rechecks_writer_identity(self):
        self.refused_restore('writer_replaced')

    def test_restore_rechecks_core(self):
        self.refused_restore('changed_core')

    def test_restore_rechecks_monitor(self):
        self.refused_restore('changed_price_lock')

    def test_restore_rechecks_manager2_lock(self):
        self.refused_restore('changed_m2_lock')

    def test_restore_refuses_different_publisher_even_with_its_own_grant(self):
        self.transition('activate')
        log = self.transition('restore', 'other_grant', 'replacement', prelock=True)
        self.assertNotIn('fixture_observed=', log)
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertEqual(len(list(self.private.glob('*.attempt'))), 1)

    def test_restore_rechecks_owner(self):
        self.refused_restore('owner', 'new_owner')

    def test_restore_rechecks_slot(self):
        self.refused_restore('released', 'late_release')

    def test_restore_rechecks_single_publisher(self):
        self.refused_restore('duplicate', 'late_duplicate', reads='121')

    def test_restore_rechecks_main(self):
        self.refused_restore('main', 'late_main')

    def test_restore_rechecks_version(self):
        self.blocked_probe('wrong_version')

    def test_install_then_restore_and_retain_version(self):
        self.transition('activate')
        self.transition('restore')
        for name, body in self.assets.items():
            url = f'{reader.ENDPOINT}?asset={name}&release={self.stage.name}'
            self.assertEqual(body, reader._php(self.app, url))

    def test_replaced_link_or_incomplete_read_blocks_confirmation(self):
        self.transition('activate')
        operation = sha256((self.merge + '/activate').encode()).hexdigest()
        observer = prepare_observer(self.app, self.merge, self.package, 'activate', operation,
                                    publisher_digest=self.publisher_digest)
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

    def test_runner_refuses_a_different_server_publisher_pin(self):
        self.refused('wrong_publisher_pin')

    def refused_before_intent(self, cut):
        log = self.transition('activate', cut)
        self.assertIn('Manager3 initial admission refused', log)
        self.assertFalse((self.registry / 'current').is_symlink())
        self.assertFalse(list(self.private.glob('*.attempt')))
        self.assertFalse(list(self.private.glob('*.confirmed')))

    def test_no_authority_for_another_run(self):
        self.refused_before_intent('wrong_run')

    def test_no_authority_for_another_operation(self):
        self.refused_before_intent('wrong_operation')

    def test_no_authority_for_another_version(self):
        self.refused_before_intent('wrong_version')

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
        observer = prepare_observer(self.app, self.merge, self.package, 'activate', operation,
                                    publisher_digest=self.publisher_digest)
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
