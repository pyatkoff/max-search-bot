"""Exercise both orders with independent grants and the PHP reader in a disposable APP."""
from hashlib import sha256
import json
from pathlib import Path
import subprocess
from unittest.mock import patch

import manager3_app_rotation as rotation
import manager3_ui_package as ui


class IndependentProfileCases:
    def read_installed_profile(self, prior=''):
        probe = Path(__file__).resolve().parent / 'support/manager3-active-profile.php'
        return json.loads(subprocess.check_output(['php', '-n', str(probe), prior], cwd=self.app, timeout=10))

    def test_v2_profile_then_ui_and_reverse(self):
        self.check_profile_order(profile_first=True)

    def test_v2_ui_then_profile_and_reverse(self):
        self.check_profile_order(profile_first=False)

    def check_profile_order(self, *, profile_first):
        owner = self.decision['publisher']
        writer = self.registry.parent / 'app-writer-state.json'
        receipt = writer.read_bytes()
        base = self.read_installed_profile()
        self.assertEqual((base['active'], base['profile']), ('bundled', 'conditional'))
        self.assertEqual(base['data']['messages'][0]['id'], 41)
        first = self.full_profile(owner['base'], 16) if profile_first else owner
        second = self.full_profile(owner['source'], 17)
        first_profile = 'full' if profile_first else 'conditional'
        prior = sha256(b'').hexdigest()
        grants = []

        def transition(action, candidate, previous, expected_profile, step):
            nonlocal prior
            result = self.rotate(candidate, action, previous, step, channel=True, independent=True)
            target = candidate['version'] if action == 'publish' else previous
            self.assertEqual(result['target'], target)
            self.assertEqual(len(result['served']), 4)
            self.assertEqual(result['installed'], owner['base'])
            self.assertEqual(writer.read_bytes(), receipt)
            self.assertEqual(ui.git(self.app, 'rev-parse', 'HEAD').decode().strip(), owner['base'])
            self.assertEqual(ui.git(self.app, 'status', '--porcelain'), b'')
            actual = self.read_installed_profile(base['digest'])
            self.assertEqual((actual['active'], actual['profile']), (target, expected_profile))
            self.assertEqual(actual['digest'], base['digest'])
            if expected_profile == 'full':
                self.assertEqual(actual['data'], base['data'])
            else:
                self.assertTrue(actual['data']['same_transcript'])
                self.assertNotIn('messages', actual['data'])
            raw = (self.history / f'confirmed-rotation-{step:08d}/operation.json').read_bytes()
            row = json.loads(raw)
            self.assertEqual(row['schema'], 'anytour.manager3-ui-rotation.v2')
            self.assertEqual((row['sequence'], row['parent']), (step, prior))
            self.assertEqual((row['intent']['action'], row['intent']['target']), (action, target))
            self.assertEqual(row['intent']['run_id'], result['run_id'])
            prior = sha256(raw).hexdigest()
            slot = row['owner']['slot'].copy()
            grants.append(slot.pop('grant_at'))
            self.assertEqual(slot, owner['slot'])
            self.assertTrue((self.history / 'available').is_dir())
            self.assertFalse((self.history / 'pending').exists())
            return result

        a = transition('publish', first, 'bundled', first_profile, 1)
        b = transition('publish', second, first['version'], 'full', 2)
        self.assertEqual(b['previous_profile'], first_profile)
        self.assertEqual(b['retained'], a['served'])
        self.assertEqual(a['served'] == a['retained'], profile_first)
        self.assertEqual(b['served'] == b['retained'], not profile_first)
        c = transition('restore', second, first['version'], first_profile, 3)
        self.assertEqual(c['previous_profile'], first_profile)
        d = transition('restore', first, 'bundled', 'conditional', 4)
        for published, restored in ((a, d), (b, c)):
            self.assertEqual(restored['served'], published['retained'])
            self.assertEqual(restored['retained'], published['served'])
        self.assertEqual(grants, sorted(set(grants)))
        self.assertEqual(self.read_installed_profile(), base)

    def test_v2_mixed_profile_and_ui_refused_before_reservation(self):
        owner = self.decision['publisher']
        self.rotate(owner, 'publish', 'bundled', 1, channel=True, independent=True)
        mixed = self.full_profile(owner['source'], 18, change_ui=True)
        before = self.registry_snapshot()
        with patch.object(rotation, '_reserve', wraps=rotation._reserve) as reserve:
            with self.assertRaises(ValueError):
                self.rotate(mixed, 'publish', owner['version'], 2, independent=True)
            reserve.assert_not_called()
        self.assertEqual(self.registry_snapshot(), before)
        actual = self.read_installed_profile()
        self.assertEqual((actual['active'], actual['profile']), (owner['version'], 'conditional'))
