"""Git and PHP integration for one four-file Manager3 interface release, entirely offline."""
from hashlib import sha256
from pathlib import Path
import fcntl
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
import manager3_ui_preflight as check
from manager3_ui_snapshot import ExpectedStyles
from manager3_return_rehearsal import rehearse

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

    def pin(self, base, source):
        receipt, _ = ui.package(self.app, base, source, interface=True)
        return base, source, receipt['version']

    def test_return_after_retirement(self):
        old = self.pin(self.base, self.edit(INBOX))
        self.git('switch', '--detach', self.base)
        base = self.edit('unrelated.txt')
        rebuilt = self.pin(base, self.edit(INBOX))
        result = rehearse(self.app, original=old, rebuilt=rebuilt)
        self.assertEqual(result['profile'], 'conditional')
        self.assertFalse(result['manager3_admitted'] or result['perform_actions'])
        self.assertEqual(len(result['assets']), 4)
        self.assertNotEqual(old[2], rebuilt[2])
        with self.assertRaisesRegex(ValueError, 'different APP'):
            rehearse(self.app, original=old, rebuilt=old)
        with self.assertRaisesRegex(ValueError, 'unexpected Manager3 receipt'):
            rehearse(self.app, original=old, rebuilt=(*rebuilt[:2], old[2]))
        with self.assertRaisesRegex(ValueError, 'changed Manager3 asset'):
            rehearse(self.app, original=old, rebuilt=self.pin(base, self.edit(SHELL)))
        self.git('switch', '--detach', base)
        changed = self.edit('manager3/manager3-session.mjs')
        with self.assertRaisesRegex(ValueError, 'incompatible Manager3 CORE'):
            rehearse(self.app, original=old, rebuilt=self.pin(changed, self.edit(INBOX)))

    def test_return_cannot_combine_profile_change_and_assets(self):
        profile = self.app / ui.READ_PROFILE
        profile.write_bytes(ui.DEFAULT_READ)
        base = self.commit()
        profile.write_bytes(ui.FULL_READ)
        full = self.pin(base, self.commit())
        combined = self.pin(base, self.edit(INBOX))
        self.git('switch', '--detach', base)
        newer = self.edit('unrelated.txt')
        profile.write_bytes(ui.FULL_READ)
        rebuilt = self.pin(newer, self.commit())
        self.assertEqual(rehearse(self.app, original=full, rebuilt=rebuilt)['profile'], 'full')
        with self.assertRaisesRegex(ValueError, 'separate profile publish required'):
            rehearse(self.app, original=combined, rebuilt=self.pin(newer, self.edit(INBOX)))
        self.git('switch', '--detach', newer)
        with self.assertRaisesRegex(ValueError, 'changed Manager3 read profile'):
            rehearse(self.app, original=combined, rebuilt=self.pin(newer, self.edit(INBOX)))

    def test_existing_styles_must_reject_script_changes(self):
        with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
            ui.package(self.app, self.base, self.edit(INBOX), styles=True)

    def test_four_immutable_urls_on_switch_and_exact_rollback(self):
        source = self.edit(*ui.INTERFACE_CHANGES)
        report = check.preflight(self.app, self.base, source, interface=True)
        self.assertEqual(report['before'], report['restored'])
        self.assertEqual(set(report['v3']), {'manager3.css', 'reader.css', 'manager3.js', 'reader.js'})
        for name, digest in report['v3'].items():
            self.assertNotEqual(digest, report['before'][name])
        self.assertEqual(report['v3'], report['retained'])

    def test_each_input_matches_the_ordinary_bundled_page_and_rolls_back(self):
        targets = {path: name for name, path in ui.STYLES.items()}
        targets[SHELL] = 'manager3.js'
        for module in ('reader', 'inbox'):
            targets[f'manager3/manager3-{module}.mjs'] = 'reader.js'
        self.assertCountEqual(ui.INTERFACE_CHANGES, targets)
        for path, output in targets.items():
            with self.subTest(path=path):
                self.git('switch', '--detach', self.base)
                source = self.edit(path)
                ordinary = check._observe(self.app, ui.style_pair(self.app, source))
                report = check.preflight(self.app, self.base, source, interface=True)
                hashes = {name: sha256(data).hexdigest() for name, data in ordinary.items()}
                self.assertEqual(report['v3'], hashes)
                self.assertEqual(report['before'], report['restored'])
                self.assertEqual(report['retained'], hashes)
                changed = {name for name in hashes if hashes[name] != report['before'][name]}
                self.assertEqual(changed, {output})

    def test_refuse_changed_modes_and_additional_modules(self):
        for path in ('manager3/manager3-reader.mjs', INBOX):
            with self.subTest(path=path):
                self.git('switch', '--detach', self.base)
                (self.app / path).chmod(0o755)
                self.git('update-index', '--chmod=+x', path)
                self.git('-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid',
                         'commit', '-qm', 'changed module mode')
                with self.assertRaisesRegex(ValueError, 'invalid Manager3 asset mode'):
                    ui.package(self.app, self.base, self.git('rev-parse', 'HEAD'), interface=True)
        self.git('switch', '--detach', self.base)
        with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
            ui.package(self.app, self.base, self.edit(INBOX, 'manager3/manager3-extra.mjs'), interface=True)

    def test_services_other_app_and_template_stay_core(self):
        for path in (*ui.LOADER, *(p for p in ui.CORE if p not in ui.INTERFACE_CHANGES), 'extra.js'):
            with self.subTest(path=path):
                source = self.edit(INBOX, path)
                with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
                    ui.package(self.app, self.base, source, interface=True)
                self.git('restore', '--source', self.base, '--staged', '--worktree', '.')
                self.commit()

    def test_ideas_reader_and_view_ship_together_without_losing_styles(self):
        # The installed reader does not project the optional dates. A package
        # can render a list yet still serve the wrong order with the old parser.
        css = self.edit(ui.STYLES['reader.css'])
        first = check.preflight(self.app, self.base, css)
        for path, label in (('manager3/manager3-reader.mjs', b'activity projection'), (INBOX, b'idea order')):
            with (self.app / path).open('ab') as stream:
                stream.write(b'\n/* ' + label + b' */\n')
        source = self.commit()
        with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
            ui.package(self.app, self.base, source, styles=True)
        ordinary = check._observe(self.app, ui.style_pair(self.app, source))
        self.assertIn(b'/* activity projection */', ordinary['reader.js'])
        self.assertIn(b'/* idea order */', ordinary['reader.js'])
        report = check.preflight(self.app, self.base, source, interface=True)
        self.assertEqual(report['v3'], {k: sha256(v).hexdigest() for k, v in ordinary.items()})
        self.assertEqual(first['before'], report['before'])
        for name in ('manager3.css', 'reader.css', 'manager3.js'):
            self.assertEqual(first['v2'][name], report['v3'][name])
        self.assertNotEqual(first['v2']['reader.js'], report['v3']['reader.js'])
        self.assertEqual(report['v3'], report['retained'])
        self.assertEqual(report['before'], report['restored'])

    def test_switch_reader_with_the_same_styles_and_restore_the_previous_version(self):
        # The fixture has its own disposable checkout and registry. Both
        # packages are prepared before the lock, from one unchanged CORE.
        css = self.edit(ui.STYLES['reader.css'])
        revised = self.edit('manager3/manager3-reader.mjs', INBOX)
        self.git('switch', '--detach', self.base)
        registry = self.app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.mkdir(parents=True)
        snapshots = []
        for source in (css, revised):
            output = self.app.parent / source
            ui.prepare(self.app, self.base, source, output, interface=True)
            version = ui.verify(self.app, self.base, source, output, interface=True)['version']
            snapshots.append(ExpectedStyles.prepare(self.app, self.base,
                             active=(self.base, source, version), interface=True))
            (output / version).rename(registry / version)
        old, new = snapshots
        self.assertNotEqual(old.receipt[2], new.receipt[2])
        for name in ui.INTERFACE:
            self.assertEqual(dict(old.files)[name] != dict(new.files)[name], name == 'reader.js')

        readings = []
        with (registry / 'operation.lock').open('xb') as lock:
            fd = lock.fileno()
            fcntl.flock(fd, fcntl.LOCK_EX)
            self.assertEqual(old.first_switch(self.app, fd).state, 'bundled')
            for active, other in ((old, new), (new, old), (old, new)):
                staged = registry / 'fixture-link'
                staged.symlink_to(registry / active.receipt[2])
                staged.replace(registry / 'current')
                state = active.first_switch(self.app, fd)
                self.assertEqual(state.state, 'v3')
                fcntl.flock(fd, fcntl.LOCK_UN)
                readings.append(check._observe(self.app, dict(active.files), active.receipt[2]))
                for name in ui.INTERFACE:
                    url = f'{check.ENDPOINT}?asset={name}&release={other.receipt[2]}'
                    self.assertEqual(check._php(self.app, url), dict(other.files)[name])
                fcntl.flock(fd, fcntl.LOCK_EX)
                active.recheck_first_switch(self.app, fd, state)
        self.assertNotEqual(readings[0], readings[1])
        self.assertEqual(readings[0], readings[2])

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
