"""Offline Git projections only. No signing, fake admission, network or registry."""
from pathlib import Path
from hashlib import sha256
import fcntl
from io import BytesIO
import json
from unittest.mock import patch
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
from manager3_build_source import observe_source, prepare_received_switch, READ_API, REVIEW_ONLY
from manager3_restore_history import send, receive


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
        for name in (*ui.INTERFACE_CORE, *READ_API, *REVIEW_ONLY):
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

    def test_review_binds_every_script_and_preserves_the_old_bundle(self):
        for name in (p for p in ui.INTERFACE_CHANGES if p.endswith(('.mjs', '.js'))):
            with self.subTest(script=name):
                self.git('checkout', '-q', '--detach', self.base)
                source = self.commit(name)
                reviewed = self.commit(*REVIEW_ONLY)
                proof = observe_source(self.repo, self.base, reviewed, source)
                self.assertEqual(proof['kind'], 'js')
                self.assertEqual(proof['changed'], [name])
                changed = {k for k, v in proof['assets'].items() if v != proof['bundled'][k]}
                self.assertEqual(changed, {'reader.js' if name.endswith('.mjs') else 'manager3.js'})
                with self.assertRaisesRegex(ValueError, 'different Manager3 source'):
                    observe_source(self.repo, self.base, self.commit(name), source)

    def test_received_switch(self):
        source = self.commit(*ui.INTERFACE_CHANGES)
        reviewed = self.commit(*REVIEW_ONLY)
        pin = observe_source(self.repo, self.base, reviewed, source)
        pin['merge'] = self.git('-c','user.name=Fixture','-c','user.email=fixture@example.invalid',
                                'commit-tree', source + '^{tree}', '-p', self.base, '-p', source, '-m', 'fixture')
        root = self.repo / 'fixture'
        root.mkdir()
        packet = send(self.repo, self.base, source, root / 'sender')
        repo = root / 'received'
        with patch('sys.stdin') as stdin:
            stdin.buffer = BytesIO(packet)
            receipt = receive(repo, self.base, source, pin['merge'], self.repo)
        self.assertEqual(receipt['transfer_sha256'], pin['transfer_sha256'])
        record = dict.fromkeys(('provenance', 'key', 'bundle', 'sync', 'migration', 'max_webhook',
                                'metrika_cron', 'install_checks', 'smoke', 'diagnostics'), 'success')
        record.update(schema=2, sha=self.base, run_id='11', install_attempt=1, repository_release={
            'kind':'installed', 'phase':'pending_terminal', 'repository_sha':self.base,
            'application_sha':self.base, 'release':{'run_id':'11'}})
        def digest(data):
            return sha256((json.dumps(data, sort_keys=True, separators=(',', ':')) + '\n').encode()).hexdigest()
        evidence = dict(installed_repo=self.repo, record_digest=digest(record), read_record=lambda: record)
        failed = dict(record, smoke='failure')
        with self.assertRaisesRegex(ValueError, 'receipt'):
            prepare_received_switch(repo, pin, installed=self.base,
                                    installed_repo=self.repo, record_digest=digest(failed), read_record=lambda: failed)
        with self.assertRaisesRegex(ValueError, 'installed'):
            prepare_received_switch(repo, pin, installed=source, **evidence)
        for key, value in (('merge', source), ('reviewed', self.base),
                           ('review_sha256', None), ('transfer_sha256', '0' * 64)):
            with self.subTest(key=key), self.assertRaises(ValueError):
                prepare_received_switch(repo, {**pin, key: value}, installed=self.base, **evidence)
        snapshot = prepare_received_switch(repo, pin, installed=self.base, **evidence)
        later = json.loads(json.dumps(record))
        later['run_id'] = later['repository_release']['release']['run_id'] = '12'
        replacement = prepare_received_switch(repo, pin, installed=self.base,
                                              installed_repo=self.repo, record_digest=digest(later), read_record=lambda: later)
        app = root / 'app'
        for name, data in ui.read_blobs(self.repo, self.base, (*ui.INTERFACE_CORE, *READ_API)).items():
            (app / name).parent.mkdir(parents=True, exist_ok=True)
            (app / name).write_bytes(data)
        (app / '.git').mkdir()
        head = app / '.git/HEAD'
        head.write_text(self.base + '\n')
        registry = root / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.mkdir(parents=True)
        staged = (root / 'package' / pin['version']).rename(registry / pin['version'])
        with (registry / 'operation.lock').open('xb') as lock:
            fd = lock.fileno()
            fcntl.flock(fd, fcntl.LOCK_EX)
            with patch.object(ui, 'git', side_effect=AssertionError('Git inside lock')):
                checked = snapshot.first_switch(app, fd)
                self.assertEqual(checked.state, 'bundled')
                snapshot.recheck_first_switch(app, fd, checked)
                with self.assertRaisesRegex(ValueError, 'stale'):
                    replacement.recheck_first_switch(app, fd, checked)
                # APP changed after preparation, with exactly the same UI bytes.
                head.write_text(reviewed + '\n')
                with self.assertRaisesRegex(ValueError, 'checkout'):
                    snapshot.recheck_first_switch(app, fd, checked)
                head.write_text(self.base + '\n')
                # Another installation of the very same SHA must not reuse the proof.
                record['run_id'] = record['repository_release']['release']['run_id'] = '12'
                with self.assertRaisesRegex(ValueError, 'receipt'):
                    snapshot.first_switch(app, fd)
                record['run_id'] = record['repository_release']['release']['run_id'] = '11'
                head.write_text('ref: refs/heads/main\n')
                ref = app / '.git/refs/heads/main'
                ref.parent.mkdir(parents=True)
                ref.write_text(self.base + '\n')
                snapshot.first_switch(app, fd)
                ref.write_text(source + '\n')
                with self.assertRaisesRegex(ValueError, 'checkout'):
                    snapshot.first_switch(app, fd)
                ref.write_text(self.base + '\n')
                for path in (staged / 'reader.css', staged / 'reader.js', app / 'manager3/workspace.php',
                             *(app / name for name in READ_API)):
                    data = path.read_bytes()
                    path.write_bytes(data + b' ')
                    with self.assertRaisesRegex(ValueError, 'different'):
                        snapshot.first_switch(app, fd)
                    path.write_bytes(data)
                with self.assertRaisesRegex(ValueError, 'stale'):
                    snapshot.recheck_first_switch(app, fd, checked)
                # Only this temporary fixture switches pointers, never the checker.
                current = registry / 'current'
                self.assertFalse(current.is_symlink())
                current.symlink_to(staged)
                active = snapshot.first_switch(app, fd)
                self.assertEqual(active.state, 'v3')
                snapshot.recheck_first_switch(app, fd, active)
                # A matching HEAD and receipt alone cannot prove rollback compatibility.
                for name in READ_API:
                    with self.subTest(rollback_dependency=name):
                        endpoint = app / name
                        original = endpoint.read_bytes()
                        endpoint.write_bytes(original[:-1] + bytes([original[-1] ^ 1]))
                        try:
                            with self.assertRaisesRegex(ValueError, 'different'):
                                snapshot.recheck_first_switch(app, fd, active)
                        finally:
                            endpoint.write_bytes(original)
                        # Restoring bytes also changes ctime. Acquire fresh evidence.
                        active = snapshot.first_switch(app, fd)
                        self.assertEqual(active.state, 'v3')
                        snapshot.recheck_first_switch(app, fd, active)
                self.assertTrue(current.is_symlink())
                current.unlink()
                self.assertEqual(snapshot.first_switch(app, fd).state, 'bundled')

    def test_mixed_and_changed_source(self):
        source = self.commit(ui.INTERFACE['reader.js'])
        for name in (*ui.LOADER, *READ_API, *(p for p in ui.CORE if p not in ui.INTERFACE_CHANGES)):
            self.git('checkout', '-q', '--detach', source)
            mixed = self.commit(name)
            with self.subTest(path=name), self.assertRaisesRegex(ValueError, 'unverified Manager3 scope'):
                observe_source(self.repo, self.base, mixed, source)
            with self.subTest(transferred=name), self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
                ui.package(self.repo, self.base, mixed, interface=True)
        self.git('checkout','-q','--detach',source)
        with self.assertRaisesRegex(ValueError, 'different'):
            observe_source(self.repo, self.base, self.commit(ui.INTERFACE['reader.js']), source)
        with self.assertRaisesRegex(ValueError, 'incomplete'):
            observe_source(self.repo, self.base, self.commit(ui.INTERFACE['reader.css']), source)


if __name__ == '__main__':
    unittest.main()
