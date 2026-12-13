"""v3 → v3 → exact previous v3. All pointer changes are in a temporary fixture."""
import fcntl
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
import manager3_ui_preflight as reader
from manager3_ui_successor import Change, PreparedSuccessor


class Successor(unittest.TestCase):
    def git(self, *args):
        return ui.git(self.repo, '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid',
                      *args).decode().strip()

    def commit(self):
        self.git('add', '.')
        self.git('commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD')

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.top = Path(tmp.name).resolve()
        self.app = self.top / 'app'
        self.repo = self.top / 'source'
        self.repo.mkdir()
        self.git('init', '-q')
        for path in ui.INTERFACE_CORE:
            for directory in (self.app, self.repo):
                file = directory / path
                file.parent.mkdir(parents=True, exist_ok=True)
                file.write_bytes((ROOT / path).read_bytes())
        self.base = self.commit()
        self.registry = self.top / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        self.registry.mkdir(parents=True)
        self.current = self.registry / 'current'
        self.lock = (self.registry / 'operation.lock').open('xb')
        self.addCleanup(self.lock.close)
        self.fd = self.lock.fileno()
        self.first = self.stage('one')
        self.second = self.stage('two')
        self.current.symlink_to(self.registry / self.first[2])

    def stage(self, label):
        for path in ui.INTERFACE.values():
            with (self.repo / path).open('ab') as out:
                out.write(f'\n/* {label} */\n'.encode())
        source = self.commit()
        build = self.top / label
        ui.prepare(self.repo, self.base, source, build, interface=True)
        receipt = ui.verify(self.repo, self.base, source, build, interface=True)
        version = receipt['version']
        (build / version).rename(self.registry / version)
        return self.base, source, version

    def prepare(self):
        return PreparedSuccessor.prepare(self.repo, self.base, self.first, self.second)

    def change(self, action):
        first = (self.top / 'one' / 'receipt.json').read_bytes()
        second = (self.top / 'two' / 'receipt.json').read_bytes()
        current, target = (first, second) if action == 'advance' else (second, first)
        return Change.from_receipts(action, current, target)

    def capture(self, plan, action):
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        try:
            return plan.observe_locked(self.app, self.fd, action=action)
        finally:
            fcntl.flock(self.fd, fcntl.LOCK_UN)

    def switch(self, plan, observation, refresh):
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        try:
            target = plan.recheck_locked(self.app, self.fd, observation, refresh)
            temporary = self.top / 'next'
            temporary.symlink_to(self.registry / target[2])
            temporary.replace(self.current)
            return target
        finally:
            fcntl.flock(self.fd, fcntl.LOCK_UN)

    def page(self, expected):
        parsed = reader._Page()
        parsed.feed(reader._php(self.app).decode())
        parsed.close()
        links = parsed.styles + parsed.scripts
        self.assertEqual(links, [f'{reader.ENDPOINT}?asset={name}&release={expected.receipt[2]}'
                                 for name in ui.INTERFACE])
        bodies = self.fetch(links)
        self.assertEqual(bodies, [dict(expected.files)[name] for name in ui.INTERFACE])
        return links, bodies

    def fetch(self, links):
        return [reader._php(self.app, url) for url in links]

    def test_exact_return_and_old_urls_across_both_switches(self):
        plan = self.prepare()
        with patch.object(ui, 'git', side_effect=AssertionError):
            old_links, old = self.page(plan.previous)
            forward = self.capture(plan, 'advance')
            self.assertEqual(self.switch(plan, forward, lambda: self.change('advance')), self.second)
            new_links, new = self.page(plan.successor)
            self.assertTrue(all(a != b for a, b in zip(old, new, strict=True)))
            self.assertEqual(self.fetch(old_links), old)
            back = self.capture(plan, 'restore')
            self.assertEqual(self.switch(plan, back, lambda: self.change('restore')), self.first)
            self.assertEqual(self.page(plan.previous), (old_links, old))
            self.assertEqual(self.fetch(new_links), new)
            self.assertEqual(self.capture(plan, 'advance').change.current, self.first)

    def test_one_member_update_must_still_version_all_four(self):
        self.git('switch', '-q', '--detach', self.first[1])
        with (self.repo / ui.INTERFACE['reader.css']).open('ab') as out:
            out.write(b'/* inbox only */')
        source = self.commit()
        build = self.top / 'partial'
        receipt = ui.prepare(self.repo, self.base, source, build, interface=True)
        version = receipt['version']
        (build / version).rename(self.registry / version)
        plan = PreparedSuccessor.prepare(self.repo, self.base, self.first, (self.base, source, version))
        old_urls, old = self.page(plan.previous)
        observed = self.capture(plan, 'advance')
        self.switch(plan, observed, lambda: Change.from_receipts(
            'advance', (self.top / 'one' / 'receipt.json').read_bytes(), (build / 'receipt.json').read_bytes()))
        new_urls, new = self.page(plan.successor)
        self.assertTrue(all(a != b for a, b in zip(old_urls, new_urls, strict=True)))
        self.assertEqual([a != b for a, b in zip(old, new, strict=True)], [False, True, False, False])

    def test_corrupt_prior_version_or_pending_state_blocks_restore(self):
        plan = self.prepare()
        self.switch(plan, self.capture(plan, 'advance'), lambda: self.change('advance'))
        back = self.capture(plan, 'restore')
        pending = self.registry / 'pending.json'
        pending.symlink_to('missing')
        with self.assertRaisesRegex(ValueError, 'pending'):
            self.switch(plan, back, lambda: self.change('restore'))
        pending.unlink()
        back = self.capture(plan, 'restore')
        (self.registry / self.first[2] / 'manager3.js').write_bytes(b'changed after advance')
        with self.assertRaisesRegex(ValueError, 'bytes'):
            self.switch(plan, back, lambda: self.change('restore'))
        self.assertEqual(self.current.readlink(), self.registry / self.second[2])

    def test_same_bytes_on_sibling_are_not_a_successor(self):
        other = self.git('commit-tree', self.second[1] + '^{tree}', '-p', self.base, '-m', 'sibling')
        with self.assertRaisesRegex(ValueError, 'stale'):
            PreparedSuccessor.prepare(self.repo, self.base, self.first, (self.base, other, self.second[2]))
        for base, source, version in (self.first, (self.base, self.second[1], self.first[2]),
                                      (self.first[1], self.second[1], self.second[2])):
            with self.assertRaises(ValueError):
                PreparedSuccessor.prepare(self.repo, self.base, self.first, (base, source, version))

    def test_no_implicit_return_of_any_member_or_normalized_bundle(self):
        for path in (*ui.INTERFACE.values(), 'normalized'):
            self.git('switch', '-q', '--detach', self.second[1])
            target = ui.INTERFACE['reader.js'] if path == 'normalized' else path
            data = (self.app / target).read_bytes()
            if path == 'normalized':
                data = data.replace(b'import {', b'import { ', 1)
                self.assertNotEqual(data, (self.app / target).read_bytes())
            (self.repo / target).write_bytes(data)
            source = self.commit()
            version = ui.package(self.repo, self.base, source, interface=True)[0]['version']
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'rollback'):
                PreparedSuccessor.prepare(self.repo, self.base, self.first, (self.base, source, version))

    def test_revoke_or_wrong_direction_prevents_switch_and_return(self):
        plan = self.prepare()
        for action in ('advance', 'restore'):
            observed = self.capture(plan, action)
            wrong = 'advance' if action == 'restore' else 'restore'
            for stale in (None, False, self.change(wrong)):
                with self.subTest(action=action, stale=stale), self.assertRaisesRegex(ValueError, 'revoked'):
                    self.switch(plan, observed, lambda: stale)
                self.assertEqual(self.capture(plan, action), observed)
            self.switch(plan, observed, lambda: self.change(action))

    def test_source_substitution_even_with_identical_version_is_refused(self):
        plan = self.prepare()
        observed = self.capture(plan, 'advance')
        file = self.top / 'two' / 'receipt.json'
        record = json.loads(file.read_bytes())
        record['source'] = self.git('commit-tree', self.second[1] + '^{tree}', '-p', self.first[1], '-m', 'other')
        file.write_text(json.dumps(record))
        with self.assertRaisesRegex(ValueError, 'revoked'):
            self.switch(plan, observed, lambda: self.change('advance'))
        self.assertEqual(self.current.readlink(), self.registry / self.first[2])

    def test_duplicate_key_or_noncanonical_receipt_must_not_refresh(self):
        plan = self.prepare()
        observed = self.capture(plan, 'advance')
        for label in ('one', 'two'):
            file = self.top / label / 'receipt.json'
            original = file.read_bytes()
            for changed in (original + b' ', b'{"source":"untrusted",' + original[1:]):
                file.write_bytes(changed)
                with self.subTest(label=label), self.assertRaisesRegex(ValueError, 'receipt'):
                    self.switch(plan, observed, lambda: self.change('advance'))
                file.write_bytes(original)
                self.assertEqual(self.capture(plan, 'advance'), observed)

    def test_detect_repoint_during_refresh_and_changed_staged_bytes(self):
        plan = self.prepare()
        observed = self.capture(plan, 'advance')

        def replace():
            other = self.top / 'other'
            other.symlink_to(self.current.readlink())
            other.replace(self.current)
            return self.change('advance')

        with self.assertRaisesRegex(ValueError, 'stale'):
            self.switch(plan, observed, replace)
        observed = self.capture(plan, 'advance')
        (self.registry / self.second[2] / 'reader.js').write_bytes(b'wrong')
        with self.assertRaisesRegex(ValueError, 'bytes'):
            self.switch(plan, observed, lambda: self.change('advance'))
        self.assertEqual(self.current.readlink(), self.registry / self.first[2])


if __name__ == '__main__':
    unittest.main()
