"""Offline Git fixtures and interoperability with the production PHP reader."""
from hashlib import sha256
from html.parser import HTMLParser
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as builder
from manager3_ui_package import prepare, verify, check_transition

CSS = 'manager3/assets/manager3.css'
JS = 'manager3/assets/manager3.js'
INBOX = 'manager3/manager3-inbox.css'
CORE = ('manager3/workspace.php', JS, 'manager3/manager3-reader.mjs', 'manager3/manager3-session.mjs',
        'manager3/manager3-transport.mjs', 'manager3/manager3-inbox.mjs', 'manager3/manager3-start.mjs')


class PackageChecks:
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.app = Path(tmp.name) / 'app'
        self.out = Path(tmp.name) / 'build'
        self.app.mkdir()
        self.git('init', '-q')
        self.git('config', 'user.name', 'Fixture')
        self.git('config', 'user.email', 'fixture@example.invalid')
        for path in (CSS, INBOX):
            self.write(path, b'original')
        if self.styles:
            for path in CORE:
                self.write(path, path.encode())
        else:
            self.write(JS, b'original')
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
        receipt = prepare(self.app, self.base, source, self.out, styles=self.styles)
        return source, receipt

    def test_refuse_changed_modes_in_both_directions(self):
        css = self.app / (INBOX if self.styles else CSS)
        css.chmod(0o755)
        modified = self.commit()
        css.chmod(0o644)
        original = self.commit()
        for before, after in [(self.base, modified), (modified, original)]:
            with self.assertRaises(ValueError):
                prepare(self.app, before, after, self.out, styles=self.styles)
        self.assertFalse(self.out.exists())

    def test_empty_oversize_and_invalid_text(self):
        for data in [b'', b'X' * (1024 * 1024 + 1), b'\xff']:
            self.write(INBOX if self.styles else CSS, data)
            with self.assertRaises(ValueError):
                prepare(self.app, self.base, self.commit(), self.out, styles=self.styles)
            self.assertFalse(self.out.exists())

    def test_unchanged_symlink_not_shipped(self):
        js = self.app / JS
        js.unlink()
        js.symlink_to('manager3.css')
        base = self.commit()
        self.write(CSS, b'next')
        with self.assertRaises(ValueError):
            prepare(self.app, base, self.commit(), self.out, styles=self.styles)

    def test_refuse_unrelated_or_inexact_inputs_and_noop(self):
        source, _ = self.build()
        tree = self.git('rev-parse', source + '^{tree}')
        foreign = self.git('commit-tree', tree, '-m', 'unrelated')
        for ref in ['HEAD', source[:10], self.base, tree, foreign]:
            with self.subTest(ref=ref), self.assertRaises((ValueError, subprocess.CalledProcessError)):
                prepare(self.app, self.base, ref, self.app.parent / 'invalid', styles=self.styles)

    def test_receipt_binds_exact_source_even_for_identical_bytes(self):
        source, receipt = self.build()
        tree = self.git('rev-parse', source + '^{tree}')
        other = self.git('commit-tree', tree, '-p', self.base, '-m', 'other source')
        with self.assertRaises(ValueError):
            verify(self.app, self.base, other, self.out, styles=self.styles)
        with self.assertRaises(FileExistsError):
            prepare(self.app, self.base, source, self.out, styles=self.styles)
        self.assertEqual(receipt, verify(self.app, self.base, source, self.out, styles=self.styles))

    def test_verify_rejects_wrong_or_missing_members(self):
        source, receipt = self.build()
        version = self.out / receipt['version']
        with self.assertRaises(ValueError):
            verify(self.app, self.base, source, self.out, styles=not self.styles)
        for path in [self.out / 'receipt.json', *version.iterdir()]:
            raw = path.read_bytes()
            path.write_bytes(raw + b' ')
            with self.assertRaises(ValueError):
                verify(self.app, self.base, source, self.out, styles=self.styles)
            path.unlink()
            with self.assertRaises(ValueError):
                verify(self.app, self.base, source, self.out, styles=self.styles)
            copy = self.app.parent / 'copy'
            copy.write_bytes(raw)
            path.symlink_to(copy)
            with self.assertRaises(ValueError):
                verify(self.app, self.base, source, self.out, styles=self.styles)
            path.unlink()
            path.hardlink_to(copy)
            with self.assertRaises(ValueError):
                verify(self.app, self.base, source, self.out, styles=self.styles)
            path.unlink()
            path.write_bytes(raw)
        self.assertEqual(receipt, verify(self.app, self.base, source, self.out, styles=self.styles))
        (version / ('manager3.js' if self.styles else 'reader.css')).touch()
        with self.assertRaises(ValueError):
            verify(self.app, self.base, source, self.out, styles=self.styles)


class PackageTest(PackageChecks, unittest.TestCase):
    styles = False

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


class StylesheetLinks(HTMLParser):
    def __init__(self):
        super().__init__()
        self.urls = []

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag == 'link' and attributes.get('rel') == 'stylesheet':
            self.urls.append(attributes['href'])


class StylesTest(PackageChecks, unittest.TestCase):
    styles = True

    def preflight_fixture(self):
        for path in (*builder.LOADER, *CORE, CSS, INBOX):
            self.write(path, (ROOT / path).read_bytes())
        base = self.commit()
        self.write(INBOX, b'.m3in-row{padding:1px}')
        return base, self.commit()

    def test_offline_preflight_checks_real_handlers_in_an_isolated_copy(self):
        base, source = self.preflight_fixture()
        # Dirty checkout bytes must neither execute nor enter the overlay.
        self.write(INBOX, b'dirty')
        self.write(builder.LOADER[0], b'<?php exit(42);')
        command = [sys.executable, ROOT / 'tools/manager3_ui_preflight.py',
                   '--repository', self.app, '--base', base, '--source', source]
        proof = json.loads(subprocess.check_output(command))
        receipt, files = builder.package(self.app, base, source, styles=True)
        self.assertEqual(proof['fixture'], receipt)
        self.assertEqual(proof['installed_files'], {
            path: sha256((ROOT / path).read_bytes()).hexdigest()
            for path in (*builder.LOADER, *CORE, CSS, INBOX)
        })
        self.assertEqual(proof['before'], proof['restored'])
        self.assertEqual(set(proof['before']), {'manager3.css', 'manager3.js', 'reader.css', 'reader.js'})
        for name in builder.STYLES:
            self.assertEqual(proof['v2'][name], sha256(files[name]).hexdigest())
        self.assertNotEqual(proof['v2']['reader.css'], proof['before']['reader.css'])
        for name in ('manager3.css', 'manager3.js', 'reader.js'):
            self.assertEqual(proof['v2'][name], proof['before'][name])
        self.assertEqual((self.app / INBOX).read_bytes(), b'dirty')
        self.assertFalse((self.app.parent / 'max-search-bot-private-logs').exists())
        mixed = subprocess.run(command[:-1] + [self.commit()], capture_output=True)
        self.assertEqual((mixed.returncode, mixed.stdout), (1, b''))

    def test_preflight_rejects_unknown_php_before_execution(self):
        import manager3_ui_preflight as probe
        self.preflight_fixture()
        self.write(builder.LOADER[0], b'<?php exit(42);')
        base = self.commit()
        self.write(CSS, b'body{}')
        source = self.commit()
        with patch.object(probe, '_php', side_effect=AssertionError), self.assertRaisesRegex(ValueError, 'PHP'):
            probe.preflight(self.app, base, source)

    def test_preflight_rechecks_snapshot_after_each_unlocked_reader(self):
        import manager3_ui_preflight as probe
        base, source = self.preflight_fixture()
        real = probe._observe
        for stage in (1, 2, 3):
            pages = 0

            def changed(app, *args):
                nonlocal pages
                pages += 1
                result = real(app, *args)
                if pages == stage:
                    (app / CORE[0]).write_bytes(b'changed after reader')
                return result

            with self.subTest(stage=stage), patch.object(probe, '_observe', changed):
                with self.assertRaisesRegex(ValueError, 'different Manager3 bytes'):
                    probe.preflight(self.app, base, source)
                self.assertEqual(pages, stage)

    def test_preflight_must_not_unlink_a_replacement_even_with_the_same_target(self):
        import manager3_ui_preflight as probe
        base, source = self.preflight_fixture()
        real = probe._observe

        def replaced(app, styles, version=None):
            result = real(app, styles, version)
            if version is not None:
                root = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
                replacement = root / 'other'
                replacement.symlink_to(root / version)
                replacement.replace(root / 'current')
            return result

        with patch.object(probe, '_observe', replaced), self.assertRaisesRegex(ValueError, 'stale'):
            probe.preflight(self.app, base, source)

    def test_preflight_refuses_partial_activation_js_drift_and_false_rollback(self):
        import manager3_ui_preflight as probe
        base, source = self.preflight_fixture()
        real = probe._php
        version = builder.package(self.app, base, source, styles=True)[0]['version'].encode()
        shell = sha256((ROOT / CSS).read_bytes()).hexdigest().encode()
        cases = [('mixed', 2, 'unexpected Manager3 release'),
                 ('script', 2, 'changed Manager3 scripts'),
                 ('script', 3, 'incomplete Manager3 rollback'),
                 ('style', 3, 'unexpected Manager3 style bytes')]
        for fault, stage, reason in cases:
            pages = 0
            script = b''

            def faulty(app, url=None):
                nonlocal pages, script
                if pages == stage and fault == 'script' and url and 'asset=reader.js&' in url:
                    return script + b'!'
                output = real(app, url)
                if url is None:
                    pages += 1
                    if pages == stage and fault == 'mixed':
                        # An unchanged sheet still needs the v2 URL, even if its bytes match.
                        return output.replace(version, b'bundled&amp;sha=' + shell, 1)
                    if pages == stage and fault == 'script':
                        # The new URL and response agree with each other but differ from CORE.
                        return output.replace(sha256(script).hexdigest().encode(),
                                              sha256(script + b'!').hexdigest().encode())
                elif pages == 1 and 'asset=reader.js&' in url:
                    script = output
                elif pages == stage and fault == 'style' and 'asset=reader.css&' in url:
                    return output + b'!'
                return output

            with self.subTest(fault=fault, stage=stage), patch.object(probe, '_php', faulty):
                with self.assertRaisesRegex(ValueError, reason):
                    probe.preflight(self.app, base, source)

    def test_read_core_and_styles_in_bounded_git_calls(self):
        # The tree order differs from the manifest. The payload has embedded delimiters.
        self.write(INBOX, b'new\n\x00body\n')
        source = self.commit()
        with patch.object(builder, 'git', wraps=builder.git) as calls:
            receipt, files = builder.package(self.app, self.base, source, styles=True)
        self.assertEqual(files['reader.css'], b'new\n\x00body\n')
        self.assertEqual(files['manager3.css'], b'original')
        self.assertEqual(list(json.loads(files['manifest.json'])['core']), list(CORE))
        self.assertEqual(receipt['source'], source)
        self.assertLessEqual(calls.call_count, 8)

    def test_batch_rejects_incomplete_or_misidentified_records(self):
        self.write(CSS, b'changed')
        source = self.commit()
        original = builder.git
        for defect in ('short', 'missing delimiter', 'extra', 'wrong object', 'wrong size', 'wrong type'):
            def interrupted(*args, **kwargs):
                data = original(*args, **kwargs)
                if args[1:3] != ('cat-file', '--batch'):
                    return data
                header, rest = data.split(b'\n', 1)
                oid, _, size = header.split()
                return {
                    'short': data[:-2],
                    'missing delimiter': data[:-1],
                    'extra': data + b'x',
                    'wrong object': b'0' * 40 + data[40:],
                    'wrong size': oid + b' blob 1\n' + rest,
                    'wrong type': oid + b' tree ' + size + b'\n' + rest,
                }[defect]
            with self.subTest(defect=defect), patch.object(builder, 'git', interrupted):
                with self.assertRaises(ValueError):
                    prepare(self.app, self.base, source, self.out, styles=True)
                self.assertFalse(self.out.exists())

    def test_tree_inventory_requires_each_path_once(self):
        original = builder.git
        tree = original(self.app, 'ls-tree', '-l', '-z', self.base, '--', CSS, INBOX)
        first = tree.split(b'\0', 1)[0] + b'\0'
        for incomplete in (tree[:-1], first, tree + first, tree.replace(CSS.encode(), b'other')):
            with patch.object(builder, 'git', return_value=incomplete) as calls:
                with self.assertRaises(ValueError):
                    builder.read_blobs(self.app, self.base, (CSS, INBOX))
                calls.assert_called_once()

    def test_equal_style_blobs_and_exact_size_limit(self):
        body = b'x' * (1024 * 1024)
        for path in (INBOX, CSS):
            self.write(path, body)
        source = self.commit()
        receipt = prepare(self.app, self.base, source, self.out, styles=True)
        for name in ('reader.css', 'manager3.css'):
            self.assertEqual((self.out / receipt['version'] / name).read_bytes(), body)
        self.assertEqual(verify(self.app, self.base, source, self.out, styles=True), receipt)

    def test_style_package_matches_php_and_pins_both_core_scripts(self):
        for path in CORE:
            self.write(path, (ROOT / path).read_bytes())
        base = self.commit()
        self.write(INBOX, b'.m3in-row{padding:12px}')
        source = self.commit()
        receipt = prepare(self.app, base, source, self.out, styles=True)
        self.assertEqual(receipt, verify(self.app, base, source, self.out, styles=True))
        self.write(CSS, b'body{margin:0}')
        combined = self.commit()
        command = [sys.executable, ROOT / 'tools/manager3_ui_package.py', 'verify', '--styles',
                   '--repository', self.app, '--base', base, '--source', source, '--output', self.out,
                   '--current-version', receipt['version']]
        self.assertEqual(json.loads(subprocess.check_output([*command, '--next-styles', combined])),
                         {**receipt, 'next_styles': combined})
        self.assertEqual(json.loads(subprocess.check_output([*command, '--next-core', base])),
                         {**receipt, 'next_core': base})
        for extra in [[], ['--next-core', combined], ['--next-styles', source]]:
            self.assertNotEqual(subprocess.run([*command, *extra], capture_output=True).returncode, 0)
        registry = self.app.parent / 'max-search-bot-private-logs/manager3-ui-releases'
        registry.mkdir(parents=True)
        (registry / 'operation.lock').touch()
        version = receipt['version']
        (self.out / version).rename(registry / version)
        (registry / 'current').symlink_to(registry / version)
        php = """
        require $argv[1];
        $app=$argv[2];
        $urls=Manager3WorkspaceAssets::previewUrls($app);
        foreach ($urls as $file=>$url) {
            parse_str(parse_url($url,PHP_URL_QUERY),$q);
            $bytes=Manager3WorkspaceAssets::asset($app,$q['release'],$file,$q['sha']??'');
            if ($bytes===null) exit(1);
            $result[$file]=[$q['release'],$q['sha']??null,hash('sha256',$bytes)];
        }
        echo json_encode($result,JSON_THROW_ON_ERROR);
        """
        response = json.loads(subprocess.check_output(
            ['php', '-r', php, ROOT / 'services/Manager3WorkspaceAssets.php', self.app]))
        self.assertEqual(set(response), {'manager3.css', 'reader.css', 'manager3.js', 'reader.js'})
        self.assertEqual(response['manager3.css'], [version, None, sha256(b'original').hexdigest()])
        self.assertEqual(response['reader.css'], [version, None, sha256((self.app / INBOX).read_bytes()).hexdigest()])
        for name in ('manager3.js', 'reader.js'):
            release, digest, actual = response[name]
            self.assertEqual((release, digest), ('bundled', actual))

    def test_php_serves_both_v2_pages_across_switch_and_rollback(self):
        endpoint = 'manager3/assets/release.php'
        for path in (*CORE, 'services/Manager3WorkspaceAssets.php', endpoint):
            self.write(path, (ROOT / path).read_bytes())
        base = self.commit()
        registry = self.app.parent / 'max-search-bot-private-logs/manager3-ui-releases'
        registry.mkdir(parents=True)
        (registry / 'operation.lock').touch()

        def stage(pair, output):
            self.write(CSS, pair[0])
            self.write(INBOX, pair[1])
            source = self.commit()
            receipt = prepare(self.app, base, source, output, styles=True)
            self.assertEqual(verify(self.app, base, source, output, styles=True), receipt)
            version = receipt['version']
            (output / version).rename(registry / version)
            return source, version

        def switch_and_render(version):
            pending = registry / 'pending'
            pending.symlink_to(registry / version)
            pending.replace(registry / 'current')
            render = """
            require 'services/Manager3WorkspaceAssets.php';
            $urls = Manager3WorkspaceAssets::previewUrls(getcwd());
            manager3Render($urls['manager3.css'], $urls['manager3.js'], $urls['reader.css'], $urls['reader.js']);
            """
            page = StylesheetLinks()
            page.feed(subprocess.check_output(['php', '-r', render], cwd=self.app).decode())
            page.close()
            self.assertEqual(page.urls, [f'/{endpoint}?asset={name}&release={version}'
                                         for name in ('manager3.css', 'reader.css')])
            return page.urls

        def fetch(url):
            # Execute the real GET handler in a fresh CLI process, without a listener.
            request = """
            $_SERVER['REQUEST_METHOD'] = 'GET';
            parse_str(parse_url($argv[1], PHP_URL_QUERY), $_GET);
            http_response_code(200);
            require $argv[2];
            if (http_response_code() !== 200) exit(1);
            """
            return subprocess.check_output(['php', '-r', request, url, endpoint], cwd=self.app)

        first = (b'body{margin:1px}', b'.m3in-row{padding:10px}')
        second = (b'body{margin:2px}', b'.m3in-row{padding:12px}')
        source, old_version = stage(first, self.out)
        successor, new_version = stage(second, self.out.with_name('successor'))
        check_transition(self.app, base, source, old_version, next_styles=successor)
        # A fallback to the checkout must match neither published pair.
        self.git('restore', '--source', base, '--', CSS, INBOX)
        old_page = switch_and_render(old_version)
        self.assertEqual(tuple(map(fetch, old_page)), first)
        new_page = switch_and_render(new_version)
        self.assertEqual(tuple(map(fetch, new_page)), second)
        self.assertEqual(tuple(map(fetch, old_page)), first)
        restored_page = switch_and_render(old_version)
        self.assertEqual(restored_page, old_page)
        self.assertEqual(tuple(map(fetch, restored_page)), first)
        self.assertEqual(tuple(map(fetch, new_page)), second)

    def test_successor_must_preserve_the_active_inbox(self):
        self.write(INBOX, b'new inbox')
        active = self.commit()
        receipt = prepare(self.app, self.base, active, self.out, styles=True)
        self.write(CSS, b'new shell')
        combined = self.commit()
        self.write(INBOX, b'original')
        reverted = self.commit()
        # A sibling made from the old base can look like a valid shell-only update.
        sibling = self.git('commit-tree', self.git('rev-parse', reverted+'^{tree}'), '-p', self.base, '-m', 'sibling')
        for target in (sibling, reverted, active):
            with self.subTest(target=target), self.assertRaises(ValueError):
                check_transition(self.app, self.base, active, receipt['version'], next_styles=target)
        with self.assertRaises(ValueError):
            check_transition(self.app, self.base, active, 'wrong', next_styles=combined)
        check_transition(self.app, self.base, active, receipt['version'], next_styles=combined)

    def test_core_cannot_silently_mask_styles_or_change_their_contract(self):
        self.write('other.php', b'unrelated')
        unrelated = self.commit()
        self.git('read-tree', '--reset', '-u', self.base)
        self.write(CSS, b'styled shell')
        partial = self.commit()
        self.write(INBOX, b'styled inbox')
        active = self.commit()
        version = prepare(self.app, self.base, active, self.out, styles=True)['version']
        for candidate in (self.base, unrelated, active):
            check_transition(self.app, self.base, active, version, next_core=candidate)
        self.write(CSS, b'other CSS')
        different = self.commit()
        self.write(CSS, b'styled shell')
        self.write(JS, b'changed behavior')
        drift = self.commit()
        self.write(JS, JS.encode())
        self.write('services/Manager3WorkspaceAssets.php', b'older reader')
        loader = self.commit()
        for candidate in (partial, different, drift, loader, 'HEAD'):
            with self.subTest(candidate=candidate), self.assertRaises(ValueError):
                check_transition(self.app, self.base, active, version, next_core=candidate)

    def test_exact_cli_package_for_each_style_and_both(self):
        for index, paths in enumerate([(CSS,), (INBOX,), (CSS, INBOX)]):
            with self.subTest(paths=paths):
                self.git('read-tree', '--reset', '-u', self.base)
                for path in paths:
                    self.write(path, path.encode())
                source = self.commit()
                for path in (*CORE, CSS, INBOX):
                    self.write(path, b'dirty')
                out = self.out.parent / str(index)
                args = ['--repository', self.app, '--base', self.base, '--source', source, '--output', out]
                cli = [sys.executable, ROOT / 'tools/manager3_ui_package.py']
                receipt = json.loads(subprocess.check_output([*cli, 'prepare', '--styles', *args]))
                self.assertEqual(json.loads(subprocess.check_output([*cli, 'verify', '--styles', *args])), receipt)
                files = {name: path.encode() if path in paths else b'original'
                         for name, path in [('manager3.css', CSS), ('reader.css', INBOX)]}
                manifest = {
                    'schema': 'anytour.manager3-ui.v2', 'base': self.base,
                    'core': {path: sha256(path.encode()).hexdigest() for path in CORE},
                    'assets': {name: sha256(data).hexdigest() for name, data in files.items()},
                }
                wire = json.dumps(manifest, separators=(',', ':')).encode()
                version = sha256(wire).hexdigest() + '-' + sha256(self.base.encode()).hexdigest()
                self.assertEqual(receipt, {'base': self.base, 'source': source, 'version': version})
                self.assertEqual((out / 'receipt.json').read_bytes(), json.dumps(receipt, sort_keys=True).encode())
                self.assertEqual({p.name for p in out.iterdir()}, {'receipt.json', version})
                self.assertEqual({p.name: p.read_bytes() for p in (out / version).iterdir()},
                                 {**files, 'manifest.json': wire})
                self.assertFalse((self.app.parent / 'max-search-bot-private-logs').exists())

    def test_mixed_or_other_changes_require_core(self):
        for paths in [(JS,), (CSS, JS), (INBOX, CORE[0]), (CSS, INBOX, CORE[-1]), (CSS, 'extra.css')]:
            with self.subTest(paths=paths):
                self.git('read-tree', '--reset', '-u', self.base)
                for path in paths:
                    self.write(path, b'changed')
                with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
                    prepare(self.app, self.base, self.commit(), self.out, styles=True)
                self.assertFalse(self.out.exists())

    def test_both_styles_must_exist_at_each_revision(self):
        (self.app / INBOX).unlink()
        removed = self.commit()
        self.write(INBOX, b'restored')
        restored = self.commit()
        for before, after in [(self.base, removed), (removed, restored)]:
            with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
                prepare(self.app, before, after, self.out, styles=True)
        self.assertFalse(self.out.exists())


if __name__ == '__main__':
    unittest.main()
