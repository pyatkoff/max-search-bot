"""One-shot adapter tests. Only synthetic channel stubs exist on the child PATH."""
from hashlib import sha256
import json
from pathlib import Path
import runpy
import shutil
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
CHANNEL = 'tools/manager3_inspect_channel_2100.sh'
HELPER = 'tools/manager3_inspect_2100.py'
PINS = runpy.run_path(str(ROOT / HELPER))
RETAINED = PINS['RETAINED']
REF = 'refs/heads/ops/trace-pr2100-20261217'
FINGERPRINT = 'SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0'


def wire(**record):
    return (json.dumps(dict(schema=PINS['SCHEMA'], perform_actions=False, **record),
                       sort_keys=True, separators=(',', ':')) + '\n').encode()


YES = wire(phase='observed', installed=PINS['APP'], active='bundled', previous=RETAINED,
           sequence=11, prefix=PINS['PREFIX_TIP'], intents=['0' * 64] * 8,
           writer_sha256='1' * 64, pending=False, served={}, retained={}, php_assets=8)
NO = wire(phase='unconfirmed')


FAKE = r'''
import os
from pathlib import Path
import sys

name = Path(sys.argv[0]).name
with open('calls', 'a') as log:
    print(name, file=log)
assert 'KEY_VALUE' not in os.environ
args = sys.argv[1:]
if name == 'ssh-keyscan':
    assert args == ['-T', '8', '-t', 'ed25519,ecdsa,rsa', 'fixture.invalid']
    print('fixture.invalid fake-host-key')
elif name == 'ssh-keygen' and args[0] == '-y':
    assert args[1] == '-f'
    value = Path(args[2])
    assert value.stat().st_mode & 0o777 == 0o600
    assert value.read_bytes() in (b'dummy', b'PRIVATE KEY\ndummy\n')
elif name == 'ssh-keygen':
    assert args == ['-lf', '-'] and sys.stdin.read() == 'fixture.invalid fake-host-key\n'
    print('256', os.environ['FAKE_PIN'])
elif name == 'ssh':
    assert args[0:2] == ['-T', '-i'] and args[-2] == 'local@fixture.invalid'
    folder = Path(args[2]).parent
    assert args[3:-2] == ['-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'ConnectTimeout=10',
                          '-o', 'StrictHostKeyChecking=yes', '-o', 'GlobalKnownHostsFile=/dev/null',
                          '-o', 'UserKnownHostsFile=' + str(folder / 'known_hosts')]
    assert (folder / 'known_hosts').read_bytes() == b'fixture.invalid fake-host-key\n'
    Path('command').write_text(args[-1])
    Path('payload').write_bytes(sys.stdin.buffer.read())
    print('unexpected diagnostic', file=sys.stderr)
    sys.stdout.buffer.write(Path('reply').read_bytes())
    sys.exit(int(os.environ['FAKE_EXIT']))
else:
    raise AssertionError(name)
'''


class Channel2100(unittest.TestCase):
    def setUp(self):
        sandbox = tempfile.TemporaryDirectory()
        self.addCleanup(sandbox.cleanup)
        self.root = Path(sandbox.name)
        self.temp = self.root / 'temp'
        self.temp.mkdir()
        (self.root / 'tools').mkdir()
        for path in (CHANNEL, HELPER):
            shutil.copyfile(ROOT / path, self.root / path)
        # Substitute the digest only in this temporary checkout for the synthetic response.
        wrapper = self.root / CHANNEL
        actual = 'bf5899d88502d554dcdd7b4fe3621c4f46a2a339dac5eb7320d0c6bdcc8fa825'
        self.assertEqual(wrapper.read_text().count(actual), 1)
        wrapper.write_text(wrapper.read_text().replace(actual, sha256(YES).hexdigest()))
        self.git('init', '-q')
        self.sha = self.commit()
        binaries = self.root / 'bin'
        binaries.mkdir()
        for tool in ('git', 'cmp', 'sha256sum', 'cat', 'mktemp', 'chmod', 'tr', 'rm', 'timeout', 'base64', 'awk'):
            (binaries / tool).symlink_to(shutil.which(tool))
        for tool in ('ssh-keyscan', 'ssh-keygen', 'ssh'):
            fake = binaries / tool
            fake.write_text(f'#!{sys.executable} -I\n' + FAKE)
            fake.chmod(0o700)
        self.env = dict(PATH=str(binaries), RUNNER_TEMP=str(self.temp), GITHUB_REF=REF, GITHUB_SHA=self.sha,
                        DEPLOY_USER='local', DEPLOY_HOST='fixture.invalid', KEY_VALUE='ZHVtbXk=',
                        FAKE_PIN=FINGERPRINT)

    def git(self, *args):
        return subprocess.check_output(['git', *args], cwd=self.root, env={'PATH': '/usr/bin:/bin',
                                       'GIT_CONFIG_GLOBAL': '/dev/null', 'GIT_CONFIG_NOSYSTEM': '1'})

    def commit(self):
        self.git('add', 'tools')
        self.git('-c', 'user.name=fixture', '-c', 'user.email=local@fixture.invalid', 'commit', '-qm', 'fixture')
        return self.git('rev-parse', 'HEAD').decode().strip()

    def invoke(self, *, output=b'', status=1, attempts=0, reply=YES, remote=0, args=(), label=None, **changes):
        (self.root / 'reply').write_bytes(reply)
        (self.root / 'calls').write_text('')
        env = dict(self.env, FAKE_EXIT=str(remote), **changes)
        proc = subprocess.run(['/bin/bash', CHANNEL, *args], cwd=self.root, capture_output=True,
                              env=env, timeout=10)
        self.assertEqual(list(self.temp.iterdir()), [])
        self.assertEqual(proc.stderr, b'' if label is None else f'Manager3 inspection stopped at {label}\n'.encode())
        self.assertEqual(proc.stdout, output)
        self.assertEqual(proc.returncode, status)
        calls = (self.root / 'calls').read_text().splitlines()
        self.assertEqual(calls.count('ssh'), attempts)
        return calls

    def test_existing_transport_setup_matches(self):
        source = (ROOT / 'tools/manager3_app_transport.sh').read_text()
        self.assertEqual(sha256(source.encode()).hexdigest(),
                         'd91981380c02f09506485a58f57ce3466fea35864c18c075ba377502afa6cab9')
        self.assertIn(source[source.index('work='):source.index('timeout 180')], (ROOT / CHANNEL).read_text())

    def test_one_fixed_channel(self):
        for key in ('ZHVtbXk=', r'PRIVATE KEY\ndummy'):
            calls = self.invoke(output=YES, status=0, attempts=1, KEY_VALUE=key)
            self.assertEqual(calls, ['ssh-keygen', 'ssh-keyscan', 'ssh-keygen', 'ssh'])
            self.assertEqual((self.root / 'payload').read_bytes(), (ROOT / HELPER).read_bytes())
            self.assertEqual((self.root / 'command').read_text(),
                             "set -eu; cd '/var/www/anytoour/data/www/app.anytoour.ru'; "
                             "export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 "
                             "GIT_OPTIONAL_LOCKS=0; test \"$(git rev-parse HEAD)\" = '"
                             + PINS['APP'] + "'; git diff --quiet HEAD -- tools; exec python3 -I -S -B -")

    def test_reject_ref_sha_arguments_and_changed_sources_before_connecting(self):
        for bad in (dict(GITHUB_REF='refs/heads/main'), dict(GITHUB_SHA='1' * 40), dict(args=('publish',)),
                    dict(DEPLOY_HOST='-bad'), dict(DEPLOY_USER='other@other')):
            self.assertEqual(self.invoke(**bad), [])
        for path in (CHANNEL, HELPER):
            (self.root / path).write_bytes((ROOT / path).read_bytes() + b'\n')
            self.assertEqual(self.invoke(), [])
            shutil.copyfile(ROOT / path, self.root / path)
        (self.root / HELPER).write_bytes(b'print(42)\n')
        self.assertEqual(self.invoke(GITHUB_SHA=self.commit()), [])

    def test_wrong_host_or_unusable_key(self):
        self.assertEqual(self.invoke(FAKE_PIN='wrong'), ['ssh-keygen', 'ssh-keyscan', 'ssh-keygen'])
        self.assertEqual(self.invoke(KEY_VALUE='!!!'), [])

    def test_never_echo_diagnostics_or_retry(self):
        labels = ('checkout lock_file monitor_busy catalogue_busy style_busy manager3_busy installed_tree '
                  'journal chain writer active_files active_php retained_php relock final_state').split()
        for code, label in enumerate(labels, 20):
            self.invoke(reply=NO, remote=code, label=label, attempts=1)
        self.invoke(reply=NO, remote=1, label='channel', attempts=1)
        self.invoke(reply=b'private', remote=22, label='channel', attempts=1)
        for reply, remote in ((NO, 0), (YES, 1), (YES, 255), (YES[:-1], 0), (YES + b'private', 0),
                              (b'banner\n' + YES, 0), (b'', 124), (b'private', 1)):
            self.invoke(reply=reply, remote=remote, attempts=1, label='response_digest' if not remote else 'channel')


if __name__ == '__main__':
    unittest.main()
