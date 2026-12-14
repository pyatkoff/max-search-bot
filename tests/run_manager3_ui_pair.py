"""Offline A -> B -> A regression and optional synthetic receipt. No live registry."""
from hashlib import sha256
import json
import sys
import unittest
from unittest.mock import patch

import run_manager3_build_source as fixtures
import manager3_ui_pair as pair
import manager3_ui_package as ui


class Pair(unittest.TestCase):
    def setUp(self):
        self.local = fixtures.Source()
        self.addCleanup(self.local.doCleanups)
        self.local.setUp()
        self.repo = self.local.repo
        self.base = self.local.base
        self.module = 'manager3/manager3-reader.mjs'
        self.first = self.pin(self.local.commit(ui.STYLES['reader.css'], self.module))
        self.second = self.pin(self.local.commit(ui.SHELL_FILES['manager3.js'], 'manager3/manager3-transport.mjs'))

    def pin(self, source):
        receipt, _ = ui.package(self.repo, self.base, source, interface=True)
        return source, receipt['version']

    def run_pair(self):
        return pair.rehearse(self.repo, self.base, self.first, self.second)

    def test_exact_return_and_old_links(self):
        proof = self.run_pair()
        self.assertEqual(proof['base'], self.base)
        self.assertEqual(proof['before'], proof['restored'])
        self.assertFalse(proof['manager3_admitted'] or proof['perform_actions'])
        self.assertEqual(proof['current_source'], self.first[0])
        self.assertEqual(proof['next_source'], self.second[0])
        for phase, visible, other in (('before', self.first, self.second), ('switched', self.second, self.first),
                                      ('restored', self.first, self.second)):
            reading = proof[phase]
            for pin, label, assets in ((visible, 'version', 'assets'), (other, 'retained', 'retained_assets')):
                self.assertEqual(reading[label], pin[1])
                _, files = ui.package(self.repo, self.base, pin[0], interface=True)
                self.assertEqual(reading[assets], {name: sha256(files[name]).hexdigest() for name in ui.INTERFACE})
        fields = {k: v for k, v in proof.items() if k not in ('fixture_sha256', 'manager3_admitted', 'perform_actions')}
        self.assertEqual(proof['fixture_sha256'], pair._digest(fields))
        self.assertEqual(self.local.git('rev-parse', 'HEAD'), self.second[0])
        self.assertFalse(self.local.git('status', '--porcelain'))

    def test_stale_or_unverified_source(self):
        wrong = (self.second[0], self.first[1])
        with self.assertRaisesRegex(ValueError, 'unexpected Manager3 receipt'):
            pair.rehearse(self.repo, self.base, self.first, wrong)
        with self.assertRaisesRegex(ValueError, 'unchanged'):
            pair.rehearse(self.repo, self.base, self.first, self.first)
        with self.assertRaisesRegex(ValueError, 'stale'):
            pair.rehearse(self.repo, self.base, self.second, self.first)
        mixed = self.local.commit('services/Manager3ReadHttp.php')
        with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
            pair.rehearse(self.repo, self.base, self.first, (mixed, self.second[1]))
        self.local.git('checkout', '-q', '--detach', self.base)
        branch = self.pin(self.local.commit(ui.STYLES['manager3.css']))
        with self.assertRaisesRegex(ValueError, 'stale'):
            pair.rehearse(self.repo, self.base, self.first, branch)

    def test_reader_cannot_hide_a_reverted_module(self):
        self.local.git('restore', '--source', self.base, '--', self.module)
        dropped = self.pin(self.local.commit())
        with self.assertRaisesRegex(ValueError, 'implicit Manager3 input rollback'):
            pair.rehearse(self.repo, self.base, self.first, dropped)

    def test_recheck_both_directories_and_installed_api_before_rollback(self):
        observe = pair.page._observe
        for target in ('api', 'standby', 'current'):
            seen = []

            def drift(app, files, version):
                seen.append(version)
                result = observe(app, files, version)
                if version == self.second[1]:
                    registry = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
                    if target == 'api':
                        path = app / 'services/Manager3ReadHttp.php'
                        path.write_bytes(path.read_bytes() + b' ')
                    elif target == 'standby':
                        path = registry / self.first[1] / 'reader.js'
                        copy = app.parent / 'copy'
                        copy.write_bytes(path.read_bytes())
                        copy.replace(path)
                    else:
                        replacement = app.parent / 'replacement'
                        replacement.symlink_to(registry / version)
                        replacement.replace(registry / 'current')
                return result

            with self.subTest(target=target), patch.object(pair.page, '_observe', drift):
                with self.assertRaisesRegex(ValueError, 'different|stale'):
                    self.run_pair()
                self.assertEqual(seen, [self.first[1], self.second[1]])

    def test_wrong_bytes_on_previously_open_page(self):
        read = pair.page._php

        def corrupt(app, url=None):
            data = read(app, url)
            if url and 'asset=reader.js' in url and url.endswith(self.first[1]):
                root = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
                if (root / 'current').readlink().name == self.second[1]:
                    return data + b' '
            return data

        with patch.object(pair.page, '_php', corrupt), self.assertRaisesRegex(ValueError, 'lost retained'):
            self.run_pair()


if __name__ == '__main__':
    if sys.argv[1:] == ['--receipt']:
        fixture = Pair()
        try:
            fixture.setUp()
            print(json.dumps(fixture.run_pair(), sort_keys=True))
        finally:
            fixture.doCleanups()
    else:
        unittest.main()
