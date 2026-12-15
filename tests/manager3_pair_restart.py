"""Offline cold start of the pair reader. All state belongs to one throwaway test."""
import fcntl
import json
import os
from pathlib import Path
import secrets
import stat
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

import run_manager3_ui_pair as fixture

pair = fixture.pair
check = unittest.TestCase()


def wire(data):
    return json.dumps(data, sort_keys=True, separators=(',', ':')).encode('ascii')


def write_once(path, data):
    with open(path, 'xb', opener=lambda name, flags: os.open(name, flags, 0o600)) as out:
        out.write(wire(data))
        out.flush()
        os.fsync(out.fileno())
    pair._sync_dir(path.parent)


def read_private(path):
    pair._private_directory(path.parent)
    before = pair._identity(path)
    if path.resolve(strict=True) != path or not stat.S_ISREG(path.lstat().st_mode):
        raise ValueError('invalid fixture owner entry')
    with open(path, 'rb', opener=lambda name, flags: os.open(
            name, flags | os.O_NOFOLLOW | os.O_NONBLOCK)) as stream:
        info = os.fstat(stream.fileno())
        if (info.st_mode != (stat.S_IFREG | 0o600) or info.st_uid != os.geteuid()
                or info.st_nlink != 1 or info.st_size > 16384):
            raise ValueError('invalid fixture owner file')
        raw = stream.read(16385)
    data = json.loads(raw)
    if (not isinstance(data, dict) or wire(data) != raw or pair._identity(path) != before
            or before != (info.st_dev, info.st_ino, info.st_ctime_ns)):
        raise ValueError('changed fixture owner entry')
    return data


def install(phase):
    owner = Path.cwd() / 'owner'
    owner.mkdir(mode=0o700)
    case = fixture.Pair()
    case.setUp()
    case.core_receipt(resume=True, stop_phase=phase,
                      handoff=lambda data: write_once(owner / 'installation', data))
    raise AssertionError('original shell survived installation')


def grant(nonce):
    # Stand-in for a trusted, independent decision after the old shell exited.
    # Only this test issuer asserts permission. Never use the public UI receipt,
    # the installed HEAD or a checkpoint to obtain authority.
    owner = Path.cwd() / 'owner'
    outcome = read_private(owner / 'installation')
    prior = outcome['intent']
    intent = dict(prior, installed=prior['candidate'], operation='resume_manager3_pair',
                  record_sha256=pair._digest(outcome['record']), checkout_sha256=pair._digest(prior))
    del intent['candidate']
    write_once(owner / 'decision', dict(nonce=nonce, installation=pair._digest(outcome), intent=intent))


def recover(nonce, *, probe=False):
    root = Path.cwd()
    owner = root / 'owner'
    pair._private_directory(root)
    outcome = read_private(owner / 'installation')
    expected = pair._digest(outcome)

    def trusted():
        result = read_private(owner / 'installation')
        if pair._digest(result) != expected:
            raise ValueError('changed fixture installation')
        return result

    def decision():
        result = read_private(owner / 'decision')
        if (set(result) != {'nonce', 'installation', 'intent'} or result['nonce'] != nonce
                or result['installation'] != expected):
            raise ValueError('stale fixture decision')
        return result['intent']

    def child(name):
        path = root / name
        if path.parent != root or path.resolve(strict=True) != path:
            raise ValueError('invalid fixture directory')
        pair._private_directory(path)
        return path

    decision()  # Require the fresh owner binding before using any saved Git inputs.
    source = child(outcome['source'])
    tree = child(outcome['tree'])
    app = tree / 'app'
    registry = tree / 'max-search-bot-private-logs/manager3-ui-releases'
    monitor, lock = tree / 'monitor.jsonl', registry / 'operation.lock'
    prior = outcome['intent']
    active = prior['active']['version']
    candidate = prior['candidate']
    inputs = dict(installed_repo=source, installed=prior['installed'], record_digest=prior['record_sha256'],
                  read_record=lambda: trusted()['prior'])
    current = pair.prepare_received_switch(source, outcome['current'], **inputs)
    reviewed = pair.prepare_received_pair(source, outcome['preparation'], current=current,
                                          fixture_sha256=outcome['fixture_sha256'], **inputs)
    prepared = reviewed.prepare_next_core(app, candidate)
    record_digest = pair._digest(outcome['record'])

    def seal():
        value = fixture.Pair().installation_seal(app)
        if value != trusted()['seal']:
            raise ValueError('different fixture install')
        return value

    def observe(outer, inner, **changes):
        args = dict(active_version=active, publisher_sha256=prior['publisher_sha256'],
                    read_intent=decision, record_digest=record_digest,
                    read_record=lambda: trusted()['record'], read_seal=seal)
        return pair._resume_checkpoint(app, registry, prepared, outer, inner, **{**args, **changes})

    if probe:
        # No inherited lock, authority callback or reconstructed install result.
        for path in (monitor, lock):
            with path.open('rb') as held:
                fcntl.flock(held, fcntl.LOCK_EX | fcntl.LOCK_NB)
                with check.assertRaises(BlockingIOError), pair._pair_locks(monitor, lock):
                    check.fail('contended lock')
        # A competing reader or writer can appear while PHP is reading assets.
        with pair._pair_locks(monitor, lock) as (outer, inner), lock.open('rb') as rival:
            def contend(*args):
                fcntl.flock(rival, fcntl.LOCK_EX | fcntl.LOCK_NB)
                raise OSError('interrupted readback')

            with patch.object(pair.page, '_observe', contend), check.assertRaises(BlockingIOError):
                a, b = reviewed.current.expected, reviewed.successor.expected
                if a.receipt[2] != active:
                    a, b = b, a
                pair._read_versions(app, inner, registry, a, b)
    with pair._pair_locks(monitor, lock) as (outer, inner), patch.object(
            pair.ui, 'git', side_effect=AssertionError('Git inside recovery window')):
        intent = decision()
        if probe:
            for stale in (None, prior, dict(intent, revoked=True), dict(intent, publisher_sha256='0' * 64)):
                with check.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                    observe(outer, inner, read_intent=iter((decision(), stale)).__next__)
            with check.assertRaisesRegex(ValueError, 'installation receipt'):
                observe(outer, inner, read_record=lambda: dict(trusted()['record'], run_id='13'))
            with check.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                observe(outer, inner, read_seal=iter((seal(), None)).__next__)
            reads = []

            def count_reads():
                reads.append(True)
                return trusted()['record']

            observe(outer, inner, read_record=count_reads)
            # Even loss in the very last receipt callback must be detected.
            for lost in (inner, outer):
                remaining = len(reads)

                def lose_lock():
                    nonlocal remaining
                    remaining -= 1
                    if not remaining:
                        fcntl.flock(lost, fcntl.LOCK_UN)
                    return trusted()['record']

                with check.assertRaisesRegex(ValueError, 'exclusive'):
                    observe(outer, inner, read_record=lose_lock)
                check.assertEqual(remaining, 0)
                fcntl.flock(lost, fcntl.LOCK_EX | fcntl.LOCK_NB)
            return
        rebound = observe(outer, inner)
        check.assertEqual(rebound.rebind_sha256, pair._digest(intent))
        a, b = rebound.current.expected, rebound.successor.expected
        if a.receipt[2] != active:
            a, b = b, a
        reading = pair._read_versions(app, inner, registry, a, b)
        check.assertEqual(pair._digest(reading), outcome['reading'])
        # Reading both versions temporarily releases the inner lock for PHP.
        # Reject revocation or a lost lock even after a matching readback.
        check.assertEqual(observe(outer, inner).rebind_sha256, rebound.rebind_sha256)
    result = dict(active=active, retained=b.receipt[2], candidate=candidate, record_sha256=record_digest,
                  checkout_sha256=pair._digest(prior), rebind_sha256=rebound.rebind_sha256,
                  before_sha256=outcome['reading'], after_sha256=pair._digest(reading))
    for path in (tree / 'installation', tree / 'publisher/spent/checkpoint', tree / 'publisher-receipts/ack'):
        check.assertNotIn(path.read_bytes(), wire(result))
    print(json.dumps(result))


def refusals(nonce):
    # The test authority controls only its own directory. The reader must
    # observe a changed decision even when the PHP readback itself succeeds.
    owner = Path.cwd() / 'owner'
    decision = owner / 'decision'
    install = owner / 'installation'
    grant = read_private(decision)
    recover(nonce, probe=True)
    with check.assertRaisesRegex(ValueError, 'stale fixture decision'):
        recover('wrong challenge')
    read_versions = pair._read_versions

    def revoke(*args):
        reading = read_versions(*args)
        write_once(owner / 'revoked', dict(grant, intent=dict(grant['intent'], revoked=True)))
        (owner / 'revoked').replace(decision)
        return reading

    with patch.object(pair, '_read_versions', revoke), check.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
        recover(nonce)
    with check.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
        recover(nonce)
    outcome = read_private(install)
    write_once(owner / 'other', dict(outcome, record=fixture.fixture_record(outcome['record']['sha'], '13')))
    (owner / 'other').replace(install)
    with check.assertRaisesRegex(ValueError, 'stale fixture decision'):
        recover(nonce)
    install.rename(owner / 'unfinished')
    with check.assertRaises(FileNotFoundError):
        recover(nonce)


def restart_receipt():
    results = []
    for phase in ('before', 'switched'):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve()
            env = dict(PATH=os.environ['PATH'], TMPDIR=str(root), GIT_ALLOW_PROTOCOL='',
                       GIT_NO_LAZY_FETCH='1', GIT_CONFIG_NOSYSTEM='1', GIT_CONFIG_GLOBAL=os.devnull)
            # Identical synthetic commit times for two independently built histories.
            env['GIT_AUTHOR_DATE'] = env['GIT_COMMITTER_DATE'] = '2026-12-15T00:00:00Z'

            def run(action, arg, status=0):
                script = ('import sys; sys.path.insert(0, sys.argv[1]); '
                          f'import manager3_pair_restart as test; test.{action}(sys.argv[2])')
                command = [sys.executable, '-IB', '-c', script, str(Path(__file__).resolve().parent), arg]
                if action == 'install':
                    command = ['/bin/sh', '-c', '"$@"; status=$?; exit "$status"', 'publisher', *command]
                process = subprocess.run(command, cwd=root, env=env, close_fds=True, stdin=subprocess.DEVNULL,
                                         stdout=subprocess.PIPE, timeout=90)
                check.assertEqual(process.returncode, status)
                return process.stdout

            check.assertEqual(run('install', phase, 75), b'')
            nonce = secrets.token_hex(32)
            check.assertEqual(run('grant', nonce), b'')
            def inventory():
                return {f: pair._identity(f) for f in root.rglob('*')
                        if f.relative_to(root).parts[0] != 'owner'}

            before = inventory()
            results.append(json.loads(run('recover', nonce)))
            check.assertEqual(inventory(), before)
            check.assertEqual(run('refusals', nonce), b'')
            check.assertEqual(inventory(), before)
    check.assertEqual(results[0]['active'], results[1]['retained'])
    check.assertEqual(results[0]['retained'], results[1]['active'])
    return dict(synthetic=True, host_reboot=False, publisher_shell_exit=75, checkouts=results,
                manager3_admitted=False, perform_actions=False)
