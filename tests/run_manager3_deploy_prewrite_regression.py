"""Run Deploy's real invalidation boundary against synthetic Git and private locks only."""
from pathlib import Path
import fcntl
import json
import os
import shutil
import time
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui


class Prewrite(unittest.TestCase):
    def git(self, *args):
        return ui.git(self.app, '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid',
                      *args).decode().strip()

    def commit(self):
        self.git('add', '.')
        self.git('commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        home = Path(temp.name).resolve()
        self.app = home / 'app'
        self.app.mkdir()
        self.private = home / 'max-search-bot-private-logs'
        self.private.mkdir()
        self.registry = self.private / 'manager3-ui-releases'
        self.writer = self.private / 'app-writer-state.json'
        self.writer.write_bytes(b'original')
        (home / 'monitor').touch()
        for name in ('hotel-catalogue-releases', 'manager2-style-releases'):
            (self.private / name).mkdir()
            (self.private / name / 'operation.lock').touch()
        self.git('init', '-q')
        for path in (*ui.INTERFACE_CORE, 'tools/manager3_ui_package.py', 'tools/manager3_ui_snapshot.py',
                     'tools/manager3_deploy_prewrite.py', 'tools/manager3_ui_switch_result.py',
                     'tools/manager3_ui_switch.py'):
            target = self.app / path
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_bytes((ROOT / path).read_bytes())
        self.base = self.commit()
        for path in ui.INTERFACE.values():
            with (self.app / path).open('ab') as stream:
                stream.write(b'\n/* fixture */\n')
        self.source = self.commit()
        self.tree = self.git('rev-parse', 'HEAD^{tree}')
        self.merge = self.merged(self.tree, self.source)
        self.git('switch', '-q', '--detach', self.base)

    def merged(self, tree, source):
        return self.git('commit-tree', tree, '-p', self.base, '-p', source, '-m', 'fixture')

    def stage(self):
        receipt = ui.prepare(self.app, self.base, self.source, self.registry, interface=True)
        (self.registry / 'operation.lock').touch()
        return self.registry / receipt['version']

    def script(self, before=''):
        monitor = (ROOT / 'tools/deploy_monitor_lock.sh').read_text().replace(
            '/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl', str(self.app.parent / 'monitor'))
        script = monitor + (ROOT / 'tools/deploy_locked_migrations.sh').read_text() + """
private=../max-search-bot-private-logs
exec 8< "$private/hotel-catalogue-releases/operation.lock"
exec 7< "$private/manager2-style-releases/operation.lock"
flock -xn 8
flock -xn 7
""" + before + '\ndeploy_invalidate_writer_state "$1"\n'
        return script

    def run_boundary(self, *, candidate=None, before='', expected=False):
        script = self.script(before)
        result = subprocess.run(['bash', '-c', script, 'fixture', candidate or self.merge], cwd=self.app,
                                env={'PATH': os.environ['PATH']}, capture_output=True, text=True, timeout=15, stdin=subprocess.DEVNULL)
        self.assertEqual(result.returncode == 0, expected, result.stdout + result.stderr)
        if expected:
            self.assertFalse(self.writer.exists())
        else:
            self.assertEqual(self.writer.read_bytes(), b'original')
        self.assertEqual(self.git('rev-parse', 'HEAD'), self.base)
        return result.stdout + result.stderr

    def test_pending_never_invalidates_writer(self):
        self.stage()
        (self.registry / 'pending.json').symlink_to('absent')
        self.run_boundary()

    def test_workflow_binds_candidate_before_reset(self):
        workflow = (ROOT / '.github/workflows/deploy.yml').read_text()
        self.assertEqual(workflow.count("deploy_invalidate_writer_state '$EXPECTED_SHA'; git reset --hard '$EXPECTED_SHA'"), 1)

    def test_ordinary_app_without_registry(self):
        self.run_boundary(expected=True)
        self.assertFalse(self.registry.exists())

    def test_empty_locked_registry_allows_ordinary_app(self):
        self.registry.mkdir()
        (self.registry / 'operation.lock').touch()
        self.run_boundary(expected=True)
        self.assertEqual(os.listdir(self.registry), ['operation.lock'])

    def test_changed_installed_helper_cannot_clear_writer(self):
        self.stage()
        (self.app / 'tools/manager3_deploy_prewrite.py').write_text('raise SystemExit(0)\n')
        self.run_boundary()

    def test_verified_package_still_requires_publisher(self):
        self.stage()
        log = self.run_boundary()
        self.assertIn('manager3_v3=verified', log)
        self.assertIn('publisher_required', log)
        self.assertFalse((self.registry / 'current').exists())

    def test_unrelated_tree_or_other_parent_same_bytes(self):
        self.stage()
        sibling = self.git('commit-tree', self.tree, '-p', self.base, '-m', 'same bytes')
        for candidate in (self.source, self.merged(self.tree, sibling),
                          self.merged(self.git('rev-parse', self.base + '^{tree}'), self.source)):
            self.assertNotIn('manager3_v3=verified', self.run_boundary(candidate=candidate))

    def test_busy_or_unlocked_or_wrong_descriptor(self):
        self.stage()
        with (self.registry / 'operation.lock').open('rb') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.assertNotIn('manager3_v3=verified', self.run_boundary())
        for fd in (7, 8, 9):
            self.assertNotIn('manager3_v3=verified', self.run_boundary(before=f'flock -u {fd}'))
        self.assertNotIn('manager3_v3=verified', self.run_boundary(before='exec 7<&8'))

    def test_corruption_and_unexpected_pointer(self):
        package = self.stage()
        for file in (package / 'reader.js', self.registry / 'receipt.json', self.app / ui.LOADER[0]):
            original = file.read_bytes()
            file.write_bytes(original + b' ')
            self.assertNotIn('manager3_v3=verified', self.run_boundary())
            file.write_bytes(original)
        (self.registry / 'current').symlink_to('unknown')
        self.assertNotIn('manager3_v3=verified', self.run_boundary())


    def duplex(self):
        home = self.app.parent
        runner = home / 'runner'
        shutil.copytree(self.app, runner)
        ui.git(runner, 'switch', '-q', '--detach', self.merge)
        script = home / 'script'
        script.write_text(self.script().replace('deploy_invalidate_writer_state "$1"', 'deploy_invalidate_writer_state ' + self.merge))
        # Execute the real duplex script locally. The fake SSH endpoint must
        # never inherit the runner's API token, even on a failed observation.
        binary = home / 'bin'
        binary.mkdir()
        (binary / 'ssh').write_text("""#!/bin/bash
set -eu
test -z "${MANAGER3_SLOT_READ+x}"
cd ../app
exec bash -c "${!#}"
""")
        (binary / 'ssh').chmod(0o700)
        (binary / 'node').write_text('#!/bin/bash\nexec ' + shutil.which('node') + ' --require ' +
                                     str(ROOT / 'tests/manager3_slot_fixture.cjs') + ' "$@"\n')
        (binary / 'node').chmod(0o700)
        env = {'PATH': str(binary) + ':' + os.environ['PATH'], 'MANAGER3_SLOT_READ': 'fixture-only',
               'GITHUB_SHA': self.merge, 'GITHUB_REPOSITORY': 'pyatkoff/max-search-bot',
               'GITHUB_EVENT_NAME': 'push', 'GITHUB_EVENT_PATH': str(home / 'event.json'),
               'GITHUB_JOB': 'deploy', 'GITHUB_RUN_ID': '14', 'GITHUB_RUN_ATTEMPT': '1',
               'GITHUB_REF': 'refs/heads/main',
               'GITHUB_WORKFLOW_REF': 'pyatkoff/max-search-bot/.github/workflows/deploy.yml@refs/heads/main'}
        event = dict(before=self.base, after=self.merge, ref=env['GITHUB_REF'], forced=False,
                     repository={'full_name': env['GITHUB_REPOSITORY']})
        return runner, script, env, event

    def send(self, channel, mode, *, runner_script=None):
        runner, script, env, event = channel
        home = self.app.parent
        (home / 'event.json').write_text(json.dumps(dict(event, mode=mode, source=self.source)))
        result = subprocess.run(['python3', '-B', str(runner_script or ROOT / 'tools/run_deploy_sync.py'),
                                 str(script), str(home / 'receipt'), self.merge,
                                 str(int(time.time()) + 40), 'fixture'], cwd=runner, env=env,
                                capture_output=True, text=True, timeout=12)
        log = result.stdout + result.stderr
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('fixture-only', log)
        self.assertNotIn('manager3_v3_probe=', log)
        self.assertNotIn('manager3_v3_activate=', log)
        self.assertFalse((home / 'receipt').exists())
        self.assertEqual(self.writer.read_bytes(), b'original')
        self.assertEqual(self.git('rev-parse', 'HEAD'), self.base)
        return log

    def test_locked_slot_roundtrip(self):
        stage = self.stage()
        home = self.app.parent
        channel = self.duplex()
        for mode in ('ok', 'late', 'released', 'changed_main', 'other_owner', 'duplicate', 'drift'):
            with self.subTest(mode=mode):
                log = self.send(channel, mode)
                self.assertIn('manager3_v3=verified', log)
                self.assertEqual('slot_observed switch_disabled' in log, mode == 'ok', log)
                self.assertEqual((home / 'reads').read_text(), '1' if mode == 'late' else '12')
                (home / 'reads').unlink()
                self.assertFalse((self.registry / 'current').exists())
                if mode == 'drift':
                    self.assertTrue((stage / 'reader.js').read_bytes().endswith(b'changed'))


if __name__ == '__main__':
    unittest.main()
