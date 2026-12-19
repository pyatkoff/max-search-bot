"""One diagnostic only. Local synthetic cases never open the transport."""
import fcntl
import hashlib
from pathlib import Path
import runpy
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
HELPER = ROOT / 'tools/manager3_inspect_2144.py'
READ = runpy.run_path(str(HELPER))


class Checks(unittest.TestCase):
    def test_locked(self):
        with tempfile.TemporaryDirectory() as work:
            paths = [Path(work) / str(n) for n in range(4)]
            for p in paths:
                p.touch(mode=0o600)
            with READ['locked'](paths) as fds:
                self.assertEqual(len(fds), 4)
                for path in paths:
                    with path.open('rb') as f, self.assertRaises(BlockingIOError):
                        fcntl.flock(f, fcntl.LOCK_SH | fcntl.LOCK_NB)
            for path in paths:
                with path.open('rb') as f:
                    fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    self.assertEqual(f.read(), b'')
            with self.assertRaises(FileNotFoundError):
                with READ['locked']([*paths[:3], Path(work) / 'absent']):
                    self.fail()
            with paths[0].open('rb') as f:
                fcntl.flock(f, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_request(self):
        text = (ROOT / 'tools/manager3_inspect_channel_2144.sh').read_text()
        self.assertIn(hashlib.sha256(HELPER.read_bytes()).hexdigest() + '  -', text)
        self.assertIn("GIT_OPTIONAL_LOCKS=0", text)
        self.assertIn("exec python3 -I -S -B -", text)
        self.assertNotIn("git fetch", text)
        self.assertNotIn("git reset", text)
        self.assertNotIn("config.php", HELPER.read_text())

    def test_aggregate_only(self):
        subprocess.run(['node', '-e', """
const assert=require('node:assert/strict'),E=require('./tools/manager3_inspect_evidence_2144');
const R=require('./tools/deployment_release'), test=value=>E.verify(Buffer.from(R.wire(value)));
const fixture={...E.required, ...Object.fromEntries(E.hashes.map(x=>[x,'a'.repeat(64)])),
    ui_active:true,server_active:false,guard_active_conflict:true};
assert(test(fixture).tracked_clean);
assert(test({...fixture,ui_active:false,server_active:true}).server_active);
assert(!test({...fixture,ui_active:false,guard_active_conflict:false}).guard_active_conflict);
for(const diff of [{candidate:'0'.repeat(40)},{foo:'unexpected'},{writer_preserved:false},
    {guard_active_conflict:false},{pending:true},{writer_sha256:'invalid'},{perform_actions:true},
    {journal_stable:false},{tracked_clean:false},{ui_active:1},{migration_file_117_absent:false}])
    assert.throws(()=>test({...fixture,...diff}));
assert.throws(()=>E.verify(Buffer.from('{}')));
"""], cwd=ROOT, timeout=8, check=True)


if __name__ == '__main__':
    unittest.main()
