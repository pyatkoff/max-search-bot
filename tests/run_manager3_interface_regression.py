"""Git and PHP integration for one four-file Manager3 interface release, entirely offline."""
from hashlib import sha256
from pathlib import Path
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
import manager3_ui_preflight as check
from manager3_ui_snapshot import ExpectedStyles

INBOX = 'manager3/manager3-inbox.mjs'
SHELL = 'manager3/assets/manager3.js'


class Interface(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.app = Path(tmp.name) / 'app'
        self.out = self.app.parent / 'build'
        self.app.mkdir()
        self.git('init', '-q')
        for path in (*ui.CORE, *ui.LOADER, *ui.STYLES.values()):
            file = self.app / path
            file.parent.mkdir(parents=True, exist_ok=True)
            file.write_bytes((ROOT / path).read_bytes())
        self.base = self.commit()

    def git(self, *args):
        return ui.git(self.app, *args).strip().decode()

    def commit(self):
        self.git('add', '.')
        self.git('-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid', 'commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def edit(self, *paths):
        for path in paths:
            with (self.app / path).open('ab') as stream:
                stream.write(b'\n/* local change */\n')
        return self.commit()

    def test_existing_styles_must_reject_script_changes(self):
        with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
            ui.package(self.app, self.base, self.edit(INBOX), styles=True)

    def test_four_immutable_urls_on_switch_and_exact_rollback(self):
        source = self.edit(INBOX, SHELL, *ui.STYLES.values())
        report = check.preflight(self.app, self.base, source, interface=True)
        self.assertEqual(report['before'], report['restored'])
        self.assertEqual(set(report['v3']), {'manager3.css', 'reader.css', 'manager3.js', 'reader.js'})
        for name, digest in report['v3'].items():
            self.assertNotEqual(digest, report['before'][name])
        self.assertEqual(report['v3'], report['retained'])

    def test_inbox_only_matches_the_actual_bundled_script(self):
        source = self.edit(INBOX)
        ordinary = check._observe(self.app, ui.style_pair(self.app, source))
        report = check.preflight(self.app, self.base, source, interface=True)
        for name, data in ordinary.items():
            self.assertEqual(report['v3'][name], sha256(data).hexdigest())
            self.assertEqual(report['before'][name] != report['v3'][name], name == 'reader.js')

    def test_service_session_other_app_and_template_stay_core(self):
        for path in (*ui.LOADER, *(p for p in ui.CORE if p not in (INBOX, SHELL)), 'extra.js'):
            with self.subTest(path=path):
                source = self.edit(INBOX, path)
                with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
                    ui.package(self.app, self.base, source, interface=True)
                self.git('restore', '--source', self.base, '--staged', '--worktree', '.')
                self.commit()

    def test_next_core_can_keep_interface_only_on_identical_runtime(self):
        source = self.edit(INBOX)
        rec, _ = ui.package(self.app, self.base, source, interface=True)
        active = (self.base, source, rec['version'])
        self.git('restore', '--source', self.base, '--staged', '--worktree', '.')
        other = self.edit('unrelated.txt')
        ExpectedStyles.prepare(self.app, other, active=active, interface=True)
        for path in ui.INTERFACE_CORE:
            with self.subTest(path=path):
                changed = self.edit(path)
                with self.assertRaisesRegex(ValueError, 'incompatible Manager3 CORE'):
                    ExpectedStyles.prepare(self.app, changed, active=active, interface=True)
                self.git('restore', '--source', other, '--staged', '--worktree', '.')

    def test_refuse_new_module_dependency_and_ambiguous_format(self):
        with (self.app / INBOX).open('ab') as stream:
            stream.write(b"\nimport {extra} from './extra.mjs';\n")
        source = self.commit()
        with self.assertRaisesRegex(ValueError, 'invalid Manager3 reader'):
            ui.package(self.app, self.base, source, interface=True)
        with self.assertRaises(ValueError):
            ui.package(self.app, self.base, source, styles=True, interface=True)
        with self.assertRaises(ValueError):
            ui.package(self.app, self.base, self.base, interface=True)

    def test_no_trust_in_a_replaced_or_unverified_member(self):
        source = self.edit(INBOX)
        rec = ui.prepare(self.app, self.base, source, self.out, interface=True)
        for name in ('manager3.css', 'reader.css', 'manager3.js', 'reader.js', 'manifest.json'):
            member = self.out / rec['version'] / name
            saved = member.read_bytes()
            member.write_bytes(saved + b' ')
            with self.assertRaises(ValueError):
                ui.verify(self.app, self.base, source, self.out, interface=True)
            member.write_bytes(saved)
        self.assertEqual(ui.verify(self.app, self.base, source, self.out, interface=True), rec)


if __name__ == '__main__':
    unittest.main()
