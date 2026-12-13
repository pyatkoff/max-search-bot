"""Offline Git fixtures and interoperability with the production PHP reader."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
from manager3_ui_package import prepare, verify

CSS = 'manager3/assets/manager3.css'
JS = 'manager3/assets/manager3.js'
INBOX = 'manager3/manager3-inbox.css'


class PackageTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.app = Path(tmp.name) / 'app'
        self.out = Path(tmp.name) / 'build'
        self.app.mkdir()
        self.git('init', '-q')
        self.git('config', 'user.name', 'Fixture')
        self.git('config', 'user.email', 'fixture@example.invalid')
        for path in (CSS, JS, INBOX):
            self.write(path, b'original')
        self.base = self.commit()

    def git(self, *args):
        return subprocess.check_output(['git', '-C', self.app, *args], text=True).strip()

    def write(self, path, data):
        file = self.app / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_bytes(data)

    def commit(self):
        self.git('add', '-A')
        self.git('commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def build(self):
        self.write(CSS, b'body{color:red}')
        source = self.commit()
        self.write(CSS, b'dirty')
        self.write(JS, b'dirty')
        receipt = prepare(self.app, self.base, source, self.out)
        return source, receipt

    def test_shell_styles_round_trip(self):
        source, receipt = self.build()
        self.assertEqual(verify(self.app, self.base, source, self.out), receipt)
        self.assertEqual(receipt['source'], source)
        self.assertEqual(receipt['base'], self.base)
        registry = self.app.parent / 'max-search-bot-private-logs/manager3-ui-releases'
        self.assertFalse(registry.exists())
        registry.mkdir(parents=True)
        (registry / 'operation.lock').touch()
        version = receipt['version']
        (self.out / version).rename(registry / version)
        (registry / 'current').symlink_to(registry / version)
        php = """
        require $argv[1];
        $v = Manager3WorkspaceAssets::active($argv[2]);
        $files = [$v];
        foreach (['manager3.css','manager3.js','reader.css','reader.js'] as $file)
            $files[] = Manager3WorkspaceAssets::asset($argv[2],$v,$file);
        echo json_encode($files, JSON_THROW_ON_ERROR);
        """
        values = subprocess.check_output(['php', '-r', php, ROOT / 'services/Manager3WorkspaceAssets.php', self.app])
        self.assertEqual(json.loads(values), [version, 'body{color:red}', 'original', None, None])
        self.assertFalse((registry.parent / 'manager2-ui-releases').exists())

    def test_inbox_and_mixed_stay_core(self):
        for paths in [(INBOX,), (CSS, INBOX), (JS,), (CSS, JS), (CSS, 'manager3/workspace.php')]:
            with self.subTest(paths=paths):
                self.git('read-tree', '--reset', '-u', self.base)
                for path in paths:
                    self.write(path, b'changed')
                with self.assertRaises(ValueError):
                    prepare(self.app, self.base, self.commit(), self.out)
                self.assertFalse(self.out.exists())


    def test_refuse_changed_modes_in_both_directions(self):
        css = self.app / CSS
        css.chmod(0o755)
        modified = self.commit()
        css.chmod(0o644)
        original = self.commit()
        for before, after in [(self.base, modified), (modified, original)]:
            with self.assertRaises(ValueError):
                prepare(self.app, before, after, self.out)
        self.assertFalse(self.out.exists())

    def test_empty_oversize_and_invalid_text(self):
        for data in [b'', b'X' * (1024 * 1024 + 1), b'\xff']:
            self.write(CSS, data)
            with self.assertRaises(ValueError):
                prepare(self.app, self.base, self.commit(), self.out)
            self.assertFalse(self.out.exists())

    def test_unchanged_symlink_not_shipped(self):
        js = self.app / JS
        js.unlink()
        js.symlink_to('manager3.css')
        base = self.commit()
        self.write(CSS, b'next')
        with self.assertRaises(ValueError):
            prepare(self.app, base, self.commit(), self.out)

    def test_refuse_unrelated_or_inexact_inputs_and_noop(self):
        source, _ = self.build()
        tree = self.git('rev-parse', source + '^{tree}')
        foreign = self.git('commit-tree', tree, '-m', 'unrelated')
        for ref in ['HEAD', source[:10], self.base, tree, foreign]:
            with self.subTest(ref=ref), self.assertRaises((ValueError, subprocess.CalledProcessError)):
                prepare(self.app, self.base, ref, self.app.parent / 'invalid')

    def test_receipt_binds_exact_source_even_for_identical_bytes(self):
        source, receipt = self.build()
        tree = self.git('rev-parse', source + '^{tree}')
        other = self.git('commit-tree', tree, '-p', self.base, '-m', 'other source')
        with self.assertRaises(ValueError):
            verify(self.app, self.base, other, self.out)
        with self.assertRaises(FileExistsError):
            prepare(self.app, self.base, source, self.out)
        self.assertEqual(receipt, verify(self.app, self.base, source, self.out))

    def test_verify_rejects_wrong_or_missing_members(self):
        source, receipt = self.build()
        version = self.out / receipt['version']
        for path in (self.out / 'receipt.json', version / 'manifest.json', version / 'manager3.css', version / 'manager3.js'):
            raw = path.read_bytes()
            path.write_bytes(raw + b' ')
            with self.assertRaises(ValueError):
                verify(self.app, self.base, source, self.out)
            path.unlink()
            with self.assertRaises(ValueError):
                verify(self.app, self.base, source, self.out)
            copy = self.app.parent / 'copy'
            copy.write_bytes(raw)
            path.symlink_to(copy)
            with self.assertRaises(ValueError):
                verify(self.app, self.base, source, self.out)
            path.unlink()
            path.write_bytes(raw)
        self.assertEqual(receipt, verify(self.app, self.base, source, self.out))
        (version / 'reader.css').touch()
        with self.assertRaises(ValueError):
            verify(self.app, self.base, source, self.out)


if __name__ == '__main__':
    unittest.main()
