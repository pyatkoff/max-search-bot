"""Offline Git projections only. No signing, fake admission, network or registry."""
from pathlib import Path
import json
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
from manager3_build_source import observe_source, REVIEW_ONLY
from manager3_restore_history import send


def check_received(repo, proof):
    # Private offline fixture. No worker identity, signatures or admission.
    source = proof['source']
    merge = ui.git(repo, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                   'commit-tree', source + '^{tree}', '-p', proof['base'], '-p', source,
                   '-m', 'local graph only').decode().strip()
    with tempfile.TemporaryDirectory() as work:
        packet = send(repo, proof['base'], source, Path(work) / 'delivery')
    program = r"""
const assert = require('node:assert/strict');
const R = require('./tools/deployment_release');
const {withReviewedBuild} = require('./tools/manager3_restore_history');
const [repo,merge,raw] = process.argv.slice(1);
const proof = JSON.parse(raw);
const {schema, reviewed, base, source, version, transfer_sha256, assets, bundled, review_sha256} = proof;
const binding = {schema, reviewed, base, source, version, transfer_sha256, assets, bundled};
const pin = {base,source,merge,version,reviewed,transfer_sha256,review_sha256};
const bytes = require('node:fs').readFileSync(0);
let inspected = 0;
async function check() {
  const receive = change => withReviewedBuild(bytes,repo,{...pin,...change},()=>{inspected++;});
  await assert.rejects(receive({review_sha256:''}),/build_review_required/);
  await assert.rejects(receive({reviewed:base}),/build_review_changed/);
  for(const field of ['assets','bundled']) {
    const changed = R.clone(binding);
    changed[field]['reader.js'] = '0'.repeat(64);
    await assert.rejects(receive({review_sha256:R.digest(changed)}),/build_review_changed/);
  }
  assert.equal(inspected,0);
  const {history_receipt:result} = await receive({});
  assert.equal(inspected,1);
  assert.ok(R.same(result.assets,assets));
  assert.ok(R.same(result.bundled,bundled));
  assert.equal(result.transfer_sha256,transfer_sha256);
}
check().catch(()=>{process.exitCode=1;});
"""
    subprocess.run(['node', '-e', program, str(repo), merge, json.dumps(proof)], cwd=ROOT,
                   input=packet, stdout=subprocess.DEVNULL, check=True, timeout=60)


class Source(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.repo = Path(temporary.name)
        self.git('init', '-q', '--template=')
        for name in (*ui.INTERFACE_CORE, *REVIEW_ONLY):
            path = self.repo / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes((ROOT / name).read_bytes())
        self.base = self.commit()

    def git(self, *args):
        return ui.git(self.repo, *args).decode().strip()

    def commit(self, *files, body=b'\n/* fixture */\n'):
        for name in files:
            with (self.repo / name).open('ab') as stream:
                stream.write(body)
        self.git('add', '-A')
        self.git('-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','-qm','fixture')
        return self.git('rev-parse', 'HEAD')

    def test_exact_projection(self):
        css, js = ui.INTERFACE['reader.css'], ui.INTERFACE['reader.js']
        source = self.commit(css, js)
        reviewed = self.commit(*REVIEW_ONLY)
        proof = observe_source(self.repo, self.base, reviewed, source)
        check_received(self.repo, proof)
        self.assertEqual(proof['kind'], 'css+js')
        self.assertEqual(proof['changed'], sorted([css, js]))
        self.assertEqual(proof['review_only'], sorted(REVIEW_ONLY))
        self.assertFalse(proof['manager3_admitted'] or proof['perform_actions'])
        with self.assertRaises(ValueError):
            observe_source(self.repo, self.base, reviewed, reviewed)

    def test_mixed_and_changed_source(self):
        source = self.commit(ui.INTERFACE['reader.js'])
        for name in ('manager3/workspace.php','manager3/manager3-reader.mjs','services/Manager3PreviewAccess.php'):
            self.git('checkout', '-q', '--detach', source)
            with self.assertRaises(ValueError):
                observe_source(self.repo, self.base, self.commit(name), source)
        self.git('checkout','-q','--detach',source)
        with self.assertRaisesRegex(ValueError, 'different'):
            observe_source(self.repo, self.base, self.commit(ui.INTERFACE['reader.js']), source)
        with self.assertRaisesRegex(ValueError, 'incomplete'):
            observe_source(self.repo, self.base, self.commit(ui.INTERFACE['reader.css']), source)


if __name__ == '__main__':
    unittest.main()
