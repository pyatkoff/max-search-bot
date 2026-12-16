"""Production migration guard with a synthetic confirmed v2 profile on a disposable APP."""
import json
import subprocess


class ProfileGuardCases:
    def assert_active_profile(self, package, original):
        record = self.history / 'confirmed-rotation-00000001' / 'operation.json'
        self.assertEqual(record.read_bytes(), original)
        self.assertEqual(json.loads(original)['schema'], 'anytour.manager3-ui-rotation.v2')
        self.assertTrue((self.history / 'available').is_dir())
        self.assertFalse((self.history / 'pending').exists())
        script = r"""
require 'services/Manager3WorkspaceAssets.php';
$root = getcwd();
if (Manager3WorkspaceAssets::active($root) !== $argv[1]
    || Manager3WorkspaceAssets::transcriptProfile($root) !== 'full') exit(1);
$hashes = json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
foreach ($hashes as $name=>$digest) {
    foreach ([$argv[1]=>'full','bundled'=>'conditional'] as $version=>$expected) {
        $profile = null;
        $data = Manager3WorkspaceAssets::asset($root,$version,$name,$version==='bundled' ? $digest : '',$profile);
        if ($profile !== $expected || $data === null || hash('sha256',$data) !== $digest) exit(2);
    }
}
"""
        assets = json.loads((package / 'manifest.json').read_bytes())['assets']
        self.assertEqual(len(assets), 4)
        subprocess.run(['php', '-n', '-r', script, package.name], input=json.dumps(assets).encode(),
                       cwd=self.app, check=True, timeout=10)

    def test_active_profile_through_app_update_and_revert(self):
        candidate, package = self.rotated_registry(change='manager/assets/workspace-v2-conversation.js', full_v2=True)
        original = (self.history / 'confirmed-rotation-00000001' / 'operation.json').read_bytes()
        self.assert_active_profile(package, original)
        # Revert via a new descendant containing the old tree. Never reset a checkout.
        revert = subprocess.check_output(['git', '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid',
                                          'commit-tree', 'HEAD^{tree}', '-p', candidate, '-m', 'APP revert'],
                                         cwd=self.app, text=True, timeout=5).strip()
        self.assert_compatible_checkout(candidate, package)
        self.assert_active_profile(package, original)
        self.guard = self.guard.replace(candidate, revert)
        self.prefix = self.prefix.replace(candidate, revert)
        self.assert_compatible_checkout(revert, package)
        self.assert_active_profile(package, original)

    def test_profile_rejects_app_contract_drift_before_invalidation(self):
        self.assert_contract_drift_refused('services/Manager3ReadV1.php')

    def test_profile_rejects_observation_reader_change(self):
        self.assert_contract_drift_refused('tools/manager3_observed_2079.js')

    def assert_contract_drift_refused(self, change):
        _, package = self.rotated_registry(change=change, full_v2=True)
        original = (self.history / 'confirmed-rotation-00000001' / 'operation.json').read_bytes()
        self.execute(reject=True)
        self.assert_active_profile(package, original)
