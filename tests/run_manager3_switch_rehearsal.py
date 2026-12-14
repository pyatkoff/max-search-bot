"""One disposable checkout per test. There is deliberately no production writer entry point."""
from hashlib import sha256
import subprocess
import json
import fcntl
from pathlib import Path
import unittest

import run_manager3_deploy_prewrite_regression as fixture
import manager3_ui_preflight as reader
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
from manager3_ui_snapshot import ExpectedStyles, _same

app = Path.cwd()
if app != Path(fixture_path) or app != Path(__file__).resolve().parent / 'app':
    raise ValueError('fixture only')
home = app.parent
root = home / 'max-search-bot-private-logs/manager3-ui-releases'
pointer = root / 'current'
op = grant['operation']
attempt = home / (op + '.attempt')
confirmed = home / (op + '.confirmed')
wire = json.dumps(grant, sort_keys=True).encode()

def save(path):
    with path.open('xb') as f:
        f.write(wire)
        f.flush()
        os.fsync(f.fileno())
    sync(path.parent)

def sync(path):
    fd = os.open(path, os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)

def stop(where):
    if cut == where:
        print('fixture_exit=' + where, flush=True)
        os._exit(88)

def check():
    _same(home / 'grant', wire)
    _same(home / 'max-search-bot-private-logs/app-writer-state.json', b'original')

check()
if cut == 'reconcile':
    _same(attempt, wire)
    active = 'current' in os.listdir(root)
else:
    active = grant['action'] == 'restore'
    if attempt.exists():
        sys.exit('fixture_replay_refused')
observed = inspect_slot(app, grant['repository_sha'], home / 'monitor', active=active)
if observed != grant['package']:
    raise ValueError('different receipt')
check()
before, after = ('v3', 'bundled') if active else ('bundled', 'v3')
if cut == 'reconcile':
    print('fixture_observed=' + before, flush=True)
    sys.exit(0)

save(attempt)
stop('before')
check()
if active:
    pointer.unlink()
else:
    pointer.symlink_to(root / observed['version'])
sync(root)
stop('after')
receipt = tuple(observed[key] for key in ('base', 'source', 'version'))
expected = ExpectedStyles.prepare(app, receipt[0], active=receipt, interface=True)
if expected.first_switch(app, 6).state != after:
    raise ValueError('missing resulting state')
save(confirmed)
print('fixture_observed=' + after, flush=True)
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

        self.assertEqual(self.assets if active else self.before, responses())
        if cut == 'complete' and mode == 'ok':
            self.assertIn('fixture_observed=' + ('v3' if action == 'activate' else 'bundled'), log)
            self.assertEqual(grant, json.loads((self.home / (operation + '.confirmed')).read_bytes()))
            observer = prepare_observer(self.app, self.merge, self.package, action, operation)
            with (self.registry / 'operation.lock').open('rb') as lock:
                fd = lock.fileno()
                fcntl.flock(fd, fcntl.LOCK_EX)
                result = observer.observe_locked(fd)
                fcntl.flock(fd, fcntl.LOCK_SH)
                bodies = responses()
                self.assertEqual(result, observer.result(bodies))
                fcntl.flock(fd, fcntl.LOCK_EX)
                self.assertEqual(result, observer.observe_locked(fd))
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

    def test_death_before_pointer(self):
        self.assertIn('fixture_exit=before', self.transition('activate', 'before'))
        self.assertIn('fixture_observed=bundled', self.transition('activate', 'reconcile'))
        self.assertIn('fixture_replay_refused', self.transition('activate', 'retry'))
        self.assertFalse((self.registry / 'current').is_symlink())

    def test_death_after_pointer_requires_separate_restore(self):
        self.assertIn('fixture_exit=after', self.transition('activate', 'after'))
        self.assertIn('fixture_observed=v3', self.transition('activate', 'reconcile'))
        self.assertIn('fixture_replay_refused', self.transition('activate', 'retry'))
        self.transition('restore', mode='released')
        self.assertTrue((self.registry / 'current').is_symlink())
        self.assertFalse(list(self.home.glob('*.confirmed')))
        self.transition('restore')

    def test_interrupted_restore_is_observed_without_retry(self):
        self.transition('activate')
        self.assertIn('fixture_exit=after', self.transition('restore', 'after'))
        self.assertIn('fixture_observed=bundled', self.transition('restore', 'reconcile'))
        self.assertIn('fixture_replay_refused', self.transition('restore', 'retry'))


if __name__ == '__main__':
    unittest.main()
