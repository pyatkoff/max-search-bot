"""Offline rehearsal only. Every operation uses Delivery's disposable APP and local channel."""
from hashlib import sha256
import json
from pathlib import Path
import sys
import unittest

import run_manager3_app_delivery as fixture
import manager3_ui_preflight as page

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

    def test_rebuild_across_generations(self):
        prior = self.reviewed(18)
        old = prior['version']
        self.assertEqual(self.rotate(prior, 'publish', 'bundled', 1)['served'], REVIEWED)
        self.assertEqual(self.rotate(prior, 'restore', 'bundled', 2)['served'], BUNDLED)
        prefix = [(p, p.read_bytes()) for p in self.history.glob('confirmed-rotation-*/operation.json')]
        self.assertEqual(len(prefix), 2)

        # Model a new APP identity after confirmed return to bundled.
        base = self.advance_app(prior, 'README.md')
        record = self.decision['record']
        record['repository_release']['expected_terminal'] = 'установлено, выпуск свободен'
        owner = self.decision['publisher']
        owner.update(record_sha256=fixture._digest(record),
                     slot=dict(owner['slot'], updated_at='2026-01-01T10:03:00Z'))
        writer = self.registry.parent / 'app-writer-state.json'
        snapshot = writer.read_bytes()
        current = self.reviewed(19)
        full = self.full_profile(current['source'], 20)
        self.assertEqual(len({old, current['version'], full['version']}), 3)
        self.read_urls(old, REVIEWED)
        grants = []
        for index, (action, pack, previous, target, expected) in enumerate((
            ('publish', current, 'bundled', current['version'], REVIEWED),
            ('publish', full, current['version'], full['version'], REVIEWED),
            ('restore', full, current['version'], current['version'], REVIEWED),
            ('restore', current, 'bundled', 'bundled', BUNDLED),
        ), 3):
            result = self.rotate(pack, action, previous, index, channel=True, independent=True)
            self.assertEqual(result['target'], target)
            self.assertEqual(result['served'], expected)
            self.assertEqual(result['retained'], BUNDLED if index == 3 else REVIEWED)
            self.assertEqual(writer.read_bytes(), snapshot)
            self.assertEqual(fixture.ui.git(self.app, 'rev-parse', 'HEAD').decode().strip(), base)
            self.assertTrue((self.history / 'available').is_dir())
            self.assertFalse((self.history / 'pending').exists())
            for path, raw in prefix:
                self.assertEqual(path.read_bytes(), raw)
            row = json.loads((self.history / f'confirmed-rotation-{index:08d}/operation.json').read_bytes())
            self.assertEqual(row['schema'], 'anytour.manager3-ui-rotation.v2')
            self.assertEqual(row['sequence'], index)
            grants.append(row['owner']['slot']['grant_at'])
            self.read_urls(old, REVIEWED)
        self.assertEqual(grants, sorted(set(grants)))
        self.assertFalse((self.registry / 'current').is_symlink())
        self.read_urls('bundled', BUNDLED)
        for version in (current['version'], full['version']):
            self.read_urls(version, REVIEWED)


if __name__ == '__main__':
    REVIEW = Path(sys.argv.pop(1)).resolve()
    unittest.main(defaultTest='Rebuild.test_rebuild_across_generations', verbosity=2)
