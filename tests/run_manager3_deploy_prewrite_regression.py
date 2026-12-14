"""Run Deploy's real invalidation boundary against synthetic Git and private locks only."""
from pathlib import Path
import fcntl
import os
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
                     'tools/manager3_deploy_prewrite.py'):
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

    def run_boundary(self, *, candidate=None, before='', expected=False):
        monitor = (ROOT / 'tools/deploy_monitor_lock.sh').read_text().replace(
            '/var/www/anytoour/data/channel-post-operations/monitor-price-after-collection-v1.jsonl', str(self.app.parent / 'monitor'))
        script = monitor + (ROOT / 'tools/deploy_locked_migrations.sh').read_text() + """
private=../max-search-bot-private-logs
exec 8< "$private/hotel-catalogue-releases/operation.lock"
exec 7< "$private/manager2-style-releases/operation.lock"
flock -xn 8
flock -xn 7
""" + before + '\ndeploy_invalidate_writer_state "$1"\n'
        result = subprocess.run(['bash', '-c', script, 'fixture', candidate or self.merge], cwd=self.app,
                                env={'PATH': os.environ['PATH']}, capture_output=True, text=True, timeout=15)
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


if __name__ == '__main__':
    unittest.main()
