"""Offline CORE adoption and explicit restoration with an already active v3."""
from dataclasses import replace
import fcntl
from hashlib import sha256
import subprocess
import unittest

import run_manager3_ui_core_guard_regression as fixture
import manager3_ui_package as ui
import manager3_ui_preflight as reader
from manager3_ui_core_guard import Adoption, PreparedAdoption


class AdoptionTest(unittest.TestCase):
    git = fixture.Guard.git
    put = fixture.Guard.put
    commit = fixture.Guard.commit

    def setUp(self):
        fixture.Guard.setUp(self)
        self.pointer.unlink()
        base = self.inputs.installed
        self.git('switch', '-q', '--detach', base)
        for name, path in ui.INTERFACE.items():
            self.put(path, (self.app / path).read_bytes() + b'\n/* active ' + name.encode() + b' */\n')
        source = self.commit()
        self.put('public/other.txt', b'unrelated')
        candidate = self.commit()
        self.git('switch', '-q', '--detach', base)
        build = self.app.parent / 'active'
        ui.prepare(self.app, base, source, build, interface=True)
        version = ui.verify(self.app, base, source, build, interface=True)['version']
        self.target = self.reg / version
        (build / version).rename(self.target)
        self.pointer.symlink_to(self.target)
        self.change = Adoption(replace(self.inputs, candidate=candidate, active=(base, source, version)), 'adopt')

    def switch(self, change):
        plan = PreparedAdoption.prepare(self.app, change)
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        plan.before_locked(self.fd, lambda: change)
        if change.action == 'adopt':
            self.pointer.unlink()
            self.git('switch', '-q', '--detach', change.inputs.candidate)
        else:
            self.git('switch', '-q', '--detach', change.inputs.installed)
            self.pointer.symlink_to(self.target)
        plan.after_locked(self.fd, lambda: change)
        fcntl.flock(self.fd, fcntl.LOCK_UN)
        return plan

    def test_adopt_and_restore_under_one_writer_with_retained_urls(self):
        version = self.target.name
        files = {name: (self.target / name).read_bytes() for name in ui.INTERFACE}
        self.assertEqual(reader._observe(self.app, files, version), files)
        self.switch(self.change)
        self.assertEqual(reader._observe(self.app, files), files)
        for name, data in files.items():
            self.assertEqual(reader._php(self.app, f'{reader.ENDPOINT}?asset={name}&release={version}'), data)
        bundled = {name: f'{reader.ENDPOINT}?asset={name}&release=bundled&sha={sha256(data).hexdigest()}'
                   for name, data in files.items()}
        self.switch(replace(self.change, action='restore'))
        for name, url in bundled.items():
            with self.subTest(name=name):
                self.assertEqual(reader._php(self.app, url), files[name])
        self.assertEqual(reader._observe(self.app, files, version), files)

    def test_bundled_fallback_requires_current_intact_v3_and_matching_digest(self):
        sha = sha256((self.target / 'reader.css').read_bytes()).hexdigest()
        url = f'{reader.ENDPOINT}?asset=reader.css&release=bundled&sha={sha}'
        for invalid in (url.replace(sha, '0' * 64), url.replace('reader.css', 'manager3.css')):
            with self.assertRaises(subprocess.CalledProcessError):
                reader._php(self.app, invalid)
        self.pointer.unlink()
        with self.assertRaises(subprocess.CalledProcessError):
            reader._php(self.app, url)
        self.pointer.symlink_to(self.target)
        for path in (self.target / 'reader.js', self.app / 'manager3/manager3-session.mjs'):
            old = path.read_bytes()
            path.write_bytes(b'corrupt')
            with self.assertRaises(subprocess.CalledProcessError):
                reader._php(self.app, url)
            path.write_bytes(old)
        self.assertEqual(reader._php(self.app, url), (self.target / 'reader.css').read_bytes())

    def test_partial_or_unrelated_core_and_contract_drift(self):
        inputs = self.change.inputs
        for path in (*ui.INTERFACE.values(), self.api):
            self.git('switch', '-q', '--detach', inputs.candidate)
            self.put(path, (self.app / path).read_bytes() + b'\n')
            candidate = self.commit()
            self.git('switch', '-q', '--detach', inputs.installed)
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'contracts'):
                PreparedAdoption.prepare(self.app, Adoption(replace(inputs, candidate=candidate), 'adopt'))
        sibling = self.git('commit-tree', inputs.candidate + '^{tree}', '-p', inputs.installed, '-m', 'sibling')
        with self.assertRaises(subprocess.CalledProcessError):
            PreparedAdoption.prepare(self.app, Adoption(replace(inputs, candidate=sibling), 'adopt'))

    def test_revocation_both_directions_and_partial_switch(self):
        for action in ('adopt', 'restore'):
            change = replace(self.change, action=action)
            plan = PreparedAdoption.prepare(self.app, change)
            with self.assertRaisesRegex(ValueError, 'exclusive'):
                plan.before_locked(self.fd, lambda: change)
            fcntl.flock(self.fd, fcntl.LOCK_EX)
            with self.assertRaisesRegex(ValueError, 'stale'):
                plan.before_locked(self.fd, iter([change, None]).__next__)
            with self.assertRaises(ValueError):
                plan.after_locked(self.fd, lambda: change)
            self.switch(change)
            fcntl.flock(self.fd, fcntl.LOCK_EX)
            with self.assertRaisesRegex(ValueError, 'stale'):
                plan.after_locked(self.fd, iter([change, None]).__next__)
            fcntl.flock(self.fd, fcntl.LOCK_UN)

    def test_missing_pointer_does_not_prove_adoption(self):
        plan = PreparedAdoption.prepare(self.app, self.change)
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        plan.before_locked(self.fd, lambda: self.change)
        self.pointer.unlink()
        with self.assertRaises(ValueError):
            plan.after_locked(self.fd, lambda: self.change)

    def test_damaged_retained_package_blocks_completion_and_restore(self):
        plan = self.switch(self.change)
        restore = replace(self.change, action='restore')
        reverse = PreparedAdoption.prepare(self.app, restore)
        fcntl.flock(self.fd, fcntl.LOCK_EX)
        (self.target / 'reader.js').write_bytes(b'damaged')
        with self.assertRaises(ValueError):
            plan.after_locked(self.fd, lambda: self.change)
        with self.assertRaises(ValueError):
            reverse.before_locked(self.fd, lambda: restore)


if __name__ == '__main__':
    unittest.main()
