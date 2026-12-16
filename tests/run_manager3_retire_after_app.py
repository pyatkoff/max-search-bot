"""Offline rehearsal only. Every operation uses Delivery's disposable APP and local channel."""
from hashlib import sha256
import json
from pathlib import Path
import subprocess
import sys
import unittest

import run_manager3_app_delivery as fixture
import manager3_ui_preflight as page
import manager3_ui_journal as journal

REVIEWED = {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
}
BUNDLED = {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
}
BLOBS = {
    'manager3/manager3-inbox.css': '1710647b461875a8679866f30968f3ee77c6d50d',
    'manager3/manager3-inbox.mjs': '35e71aa6d0c9c5d76f63645ada3870dc74403d03',
}


class Rebuild(fixture.Delivery):
    def reviewed(self, pr):
        owner = self.decision['publisher']
        src = self.source
        src.git('checkout', '-q', '--detach', owner['base'])
        for file, blob in BLOBS.items():
            self.assertEqual(fixture.ui.git(REVIEW, 'rev-parse', 'HEAD:' + file).decode().strip(), blob)
            (src.repo / file).write_bytes(fixture.ui.git(REVIEW, 'cat-file', 'blob', blob))
        head = src.commit()
        merge = src.git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                        'commit-tree', head+'^{tree}', '-p', owner['base'], '-p', head, '-m', 'review fixture')
        release = fixture.ui.package(src.repo, owner['base'], head, interface=True)[0]
        return dict(owner, source=head, merge=merge, pr=pr, version=release['version'])

    def read_urls(self, version, expected):
        for name, digest in expected.items():
            url = f'{page.ENDPOINT}?asset={name}&release={version}'
            if version == 'bundled':
                url += '&sha=' + digest
            self.assertEqual(sha256(page._php(self.app, url)).hexdigest(), digest, (version, name))

    def test_retire_after_app_update_and_revert(self):
        """Model compatible APP receipts while the old pair is still serving."""
        app, src = self.app, self.source
        writer = self.registry.parent / 'app-writer-state.json'
        pointer = self.registry / 'current'
        original = self.decision['publisher']['base']
        rows, grants, retained = [], [], []

        def history():
            files = sorted(self.history.glob('confirmed-rotation-*/operation.json'))
            self.assertEqual([p.read_bytes() for p in files], rows)
            self.assertTrue((self.history / 'available').is_dir())
            self.assertFalse((self.history / 'pending').exists())

        def resources():
            self.read_urls('bundled', BUNDLED)
            for version in retained:
                self.read_urls(version, REVIEWED)

        def profile(expected):
            php = "require 'services/Manager3WorkspaceAssets.php'; echo Manager3WorkspaceAssets::transcriptProfile(getcwd());"
            actual = subprocess.check_output(['php', '-n', '-r', php], text=True, cwd=app, timeout=10)
            self.assertEqual(actual, expected)

        def switch(pack, action, previous, attempt, expected_profile):
            saved = writer.read_bytes()
            receipt = self.rotate(pack, action, previous, attempt, channel=True, independent=True)
            target = {'publish': pack['version'], 'retire': 'bundled', 'restore': previous}[action]
            profile(expected_profile)
            self.assertEqual(receipt['target'], target)
            self.assertEqual(receipt['served'], REVIEWED if target != 'bundled' else BUNDLED)
            self.assertEqual(receipt['retained'], BUNDLED if receipt['active'] == 'bundled' else REVIEWED)
            self.assertEqual(writer.read_bytes(), saved)
            self.assertEqual(fixture.ui.git(app, 'rev-parse', 'HEAD').decode().strip(), pack['base'])
            n = len(rows) + 1
            raw = (self.history / f'confirmed-rotation-{n:08d}/operation.json').read_bytes()
            row = json.loads(raw)
            self.assertEqual(row['schema'], 'anytour.manager3-ui-rotation.v2')
            self.assertEqual(row['sequence'], n)
            self.assertEqual(row['parent'], sha256(rows[-1] if rows else b'').hexdigest())
            self.assertEqual(row['intent']['installed'], pack['base'])
            self.assertEqual(row['intent']['action'], action)
            grants.append(row['owner']['slot']['grant_at'])
            self.assertEqual(grants, sorted(set(grants)))
            rows.append(raw)
            if pack['version'] not in retained:
                retained.append(pack['version'])
            if target == 'bundled':
                self.assertFalse(pointer.is_symlink())
            else:
                self.assertEqual(pointer.readlink(), self.registry / target)
            history()
            resources()

        # Original #2087 objects are used as data, never checked out into the test harness.
        first = self.reviewed(31)
        switch(first, 'publish', 'bundled', 1, 'conditional')
        active = self.full_profile(first['source'], 32)
        switch(active, 'publish', first['version'], 2, 'full')
        old = active['version']
        link = pointer.lstat()

        def unchanged():
            now = pointer.lstat()
            self.assertEqual((now.st_ino, now.st_ctime_ns), (link.st_ino, link.st_ctime_ns))
            self.assertEqual(pointer.readlink(), self.registry / old)
            profile('full')
            history()
            resources()

        def install(base, sequence):
            # A new independent synthetic APP receipt for each descendant, including the revert.
            previous = self.decision['publisher']
            fixture.ui.git(app, 'fetch', '-q', str(src.repo), base)
            journal.require_compatible(app, previous['base'], base)
            fixture.ui.git(app, 'checkout', '-q', '--detach', base)
            writer.rename(self.top / f'old-writer-{sequence}')
            fixture.writer.publish(app, base, 'PENDING: 0\nCHECKSUM_MISMATCH: 0\n')
            record = fixture.fixture_record(base, run_id=str(sequence))
            record['repository_release']['expected_terminal'] = 'установлено, выпуск свободен'
            slot = dict(previous['slot'], updated_at=f'2026-01-01T10:{sequence:02d}:00Z')
            owner = dict(previous, slot=slot, base=base, record_sha256=fixture._digest(record))
            self.decision = dict(record=record, publisher=owner)
            self.assertEqual(fixture.ui.git(app, 'status', '--porcelain'), b'')
            unchanged()

        src.git('checkout', '-q', '--detach', original)
        updated = src.commit('README.md')
        install(updated, 21)
        revert = src.git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                         'commit-tree', original+'^{tree}', '-p', updated, '-m', 'APP revert')
        self.assertNotEqual(revert, original)
        self.assertEqual(src.git('rev-parse', revert+'^{tree}'), src.git('rev-parse', original+'^{tree}'))
        install(revert, 22)

        # Matching tree and four assets alone cannot substitute for the installed base or profile.
        current = self.reviewed(33)
        exact = self.full_profile(current['source'], 34)
        self.assertEqual(len({first['version'], old, current['version'], exact['version']}), 4)
        saved = writer.read_bytes()
        for n, (pack, action, prior) in enumerate((
            (exact, 'restore', current['version']),
            (current, 'retire', old),
            (self.full_profile(current['source'], 35, change_ui=True), 'retire', old),
        ), 3):
            with self.subTest(case=n), self.assertRaises(ValueError):
                self.rotate(pack, action, prior, n, independent=True)
            self.assertFalse((self.registry / pack['version']).exists())
            self.assertEqual(writer.read_bytes(), saved)
            unchanged()

        switch(exact, 'retire', old, 6, 'conditional')
        # Retire clears the stack. Rebuild in two steps, then unwind only the new pairs.
        switch(current, 'publish', 'bundled', 7, 'conditional')
        switch(exact, 'publish', current['version'], 8, 'full')
        switch(exact, 'restore', current['version'], 9, 'conditional')
        switch(current, 'restore', 'bundled', 10, 'conditional')
        self.assertEqual(len(rows), 7)
        self.assertEqual(len(retained), 4)


if __name__ == '__main__':
    REVIEW = Path(sys.argv.pop(1)).resolve()
    unittest.main(defaultTest='Rebuild.test_retire_after_app_update_and_revert', verbosity=2)
