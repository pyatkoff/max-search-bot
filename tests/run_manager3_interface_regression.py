"""Git and PHP integration for one four-file Manager3 interface release, entirely offline."""
from hashlib import sha256
from pathlib import Path
import fcntl
import subprocess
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

    def test_app_preserves_active_interface_before_invalidating_writer_state(self):
        owner = 'manager/lib/ManagerHttp.php'
        publisher = ('.github/workflows/deploy.yml', 'tools/deploy_hotel_catalogue_guard.sh',
                     'tools/deploy_locked_migrations.sh')
        protected = (
            *publisher,
            'integrations/MaxCredentialProvider.php',
            'integrations/MaxInboundMediaDownloadAdapter.php',
            'services/DiagnosticLogger.php',
            'services/ManagerMediaConversation.php',
            'services/ProjectClientCredentialStore.php',
            'services/ProjectClientRegistry.php',
            'services/ProjectMaxConnection.php',
            'services/MaxTlsConfig.php',
            'services/Manager3ReadAccess.php',
            'services/Manager3ConversationSnapshot.php',
            'services/Manager3InboxSnapshot.php',
            'services/RegionalTerritoryCatalog.php',
            'services/ConversationEntryRegionService.php',
            'services/ProjectConfiguration.php',
            'manager3/workspace.php', 'services/Manager3ReadHttp.php', 'manager3/assets/release.php',
            'manager/manager3-read.php', 'manager/manager3-preview.php',
            'services/ManagerRequestContext.php', 'services/ManagerAuthService.php',
            'services/ManagerConversationAccessPolicy.php', 'services/ManagerPreparedReplyService.php',
            'services/ManagerMaxMediaService.php', 'services/ManagerTelegramMediaService.php', 'services/MaxInboundMediaArchiveService.php',
            'services/RegionalRoutingScopeService.php',
        )
        for path in (owner, *protected):
            dest = self.app / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes((ROOT / path).read_bytes())
        http = self.app / owner
        self.base = self.commit()
        source = self.edit(INBOX, SHELL, *ui.STYLES.values())
        version = ui.prepare(self.app, self.base, source, self.out, interface=True)['version']
        self.git('switch', '--detach', self.base)
        good = self.edit('other.php')
        bad = [source]
        # Changing a shared method is outside the Manager3 path prefixes.
        # Even a callable new signature is not proof about the method body.
        original = http.read_bytes()
        for old, new in (
            (b'startJson()', b'startJson(string $required)'),
            (b'startJson()', b'startJson(?string $optional = null)'),
            (b'self::start();', b'self::start(); /* changed JSON starter */'),
            (b'require_once', b'file_put_contents("candidate-ran", "1"); require_once'),
        ):
            self.assertEqual(original.count(old), 1)
            changed = original.replace(old, new, 1)
            self.assertNotEqual(original, changed)
            http.write_bytes(changed)
            bad.append(self.commit())
            self.git('switch', '--detach', good)
        for path in protected:
            bad.append(self.edit(path))
            self.assertEqual(self.git('diff', '--name-status', good, bad[-1]), 'M\t' + path)
            self.git('switch', '--detach', good)
        self.git('switch', '--detach', self.base)
        # Reverting the guard itself must be detected by the trusted publisher
        # before running anything from the proposed tree.
        for path in publisher:
            (self.app / path).unlink()
            stripped = self.commit()
            result = subprocess.run(
                ['bash', '-c', 'source "$1"; deploy_manager3_compatible_app "$2" "$3" "$4"',
                 'preflight', ROOT / 'tools/deploy_hotel_catalogue_guard.sh', self.base, good, stripped],
                cwd=self.app, capture_output=True, timeout=10)
            self.assertEqual(result.returncode, 1, result)
            self.git('switch', '--detach', self.base)
        registry = self.app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.parent.mkdir(parents=True)
        bootstrap = r'''
set -euo pipefail
source "$1/deploy_hotel_catalogue_guard.sh"
deploy_lock_manager3_release "$2"
[[ ! -e "$2" && ! -L "$2" ]]
if flock -xn "${2%/*}" -c true; then exit 2; fi
mkdir "$2"
if deploy_check_manager3_lock "$2"; then exit 3; fi
'''
        subprocess.run(['bash', '-c', bootstrap, 'bootstrap', ROOT / 'tools', registry],
                       cwd=self.app, check=True, timeout=10)
        (registry / 'operation.lock').touch()
        package = (self.out / version).rename(registry / version)
        (registry / 'current').symlink_to(package)
        assets = {name: (package / name).read_bytes() for name in ui.INTERFACE}
        self.assertEqual(check._observe(self.app, assets, version), assets)
        state = registry.parent / 'app-writer-state.json'
        state.write_bytes(b'prior')
        # Use Deploy's conditional call (errexit disabled inside the guard).
        # Only the unrelated monitor is stubbed. Git and PHP are real.
        script = r'''
set -euo pipefail
source "$1/deploy_hotel_catalogue_guard.sh"
source "$1/deploy_locked_migrations.sh"
deploy_monitor_check_inode() { :; }
if ! deploy_hotel_catalogue_guard "$PWD" "$2"; then exit 1; fi
if [[ "$3" == moved ]]; then mv ../max-search-bot-private-logs/manager3-ui-releases/current ../old; fi
if [[ "$3" == unlocked ]]; then flock -u 6; fi
deploy_invalidate_writer_state
git reset --hard "$2"
'''
        def sync(candidate, *, allowed=False, moved=False, installed=None, unlocked=False):
            result = subprocess.run(['bash', '-c', script, 'sync', ROOT / 'tools', candidate,
                                     'moved' if moved else 'unlocked' if unlocked else 'stable'],
                                    cwd=self.app, capture_output=True, timeout=10)
            self.assertEqual(result.returncode, 0 if allowed else 1, result)
            self.assertEqual(self.git('rev-parse', 'HEAD'), candidate if allowed else (installed or self.base))
            self.assertFalse((self.app / 'candidate-ran').exists())
            if moved:
                (self.app.parent / 'old').rename(registry / 'current')
            self.assertEqual((registry / 'current').readlink(), package)
            if allowed or moved or unlocked:
                self.assertIn(b'manager3_ui_guard=compatible', result.stdout)
            else:
                self.assertIn(b'manager3_ui_guard=refused', result.stderr)
            if allowed:
                self.assertFalse(state.exists())
            else:
                self.assertEqual(state.read_bytes(), b'prior')

        def busy():
            result = subprocess.run(['bash', '-c', script, 'sync', ROOT / 'tools', good, 'stable'],
                                    cwd=self.app, capture_output=True, timeout=10)
            self.assertEqual(result.returncode, 1, result)
            self.assertIn(b'manager3_ui_guard=lock_unavailable', result.stderr)
            self.assertEqual(state.read_bytes(), b'prior')
            self.assertEqual(self.git('rev-parse', 'HEAD'), self.base)

        with (registry / 'operation.lock').open('rb') as writer:
            fcntl.flock(writer, fcntl.LOCK_EX | fcntl.LOCK_NB)
            busy()
        (registry / 'pending.json').touch()
        busy()
        (registry / 'pending.json').unlink()
        sync(good, unlocked=True)
        for candidate in bad:
            with self.subTest(candidate=candidate):
                sync(candidate)
        # The installed checkout must also match the active base, even if
        # the incoming commit restores that base's shared method.
        self.git('switch', '--detach', bad[1])
        sync(good, installed=bad[1])
        self.git('switch', '--detach', self.base)
        (package / 'reader.js').write_bytes(b'corrupt')
        sync(good)
        (package / 'reader.js').write_bytes(assets['reader.js'])
        sync(good, moved=True)
        sync(good, allowed=True)
        self.assertEqual(check._observe(self.app, assets, version), assets)
        # Roll APP back while preserving the same active interface.
        self.assertTrue((self.app / 'other.php').is_file())
        state.write_bytes(b'prior')
        sync(self.base, allowed=True)
        self.assertFalse((self.app / 'other.php').exists())
        self.assertEqual(check._observe(self.app, assets, version), assets)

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
