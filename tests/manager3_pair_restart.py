"""Offline cold start of the pair reader. All state belongs to one throwaway test."""
import fcntl
import json
import os
from pathlib import Path
import re
import secrets
import select
import shutil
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

    def handoff(data):
        write_once(owner / 'installation', data)
        # Private one-way handoff to the fixture owner, before publisher exit.
        # Keep its expected result independent of all files on this volume.
        print(wire(data).decode('ascii'), flush=True)

    case.core_receipt(resume=True, stop_phase=phase, handoff=handoff)
    raise AssertionError('original shell survived installation')


def decision_for(outcome, nonce):
    prior = outcome['intent']
    intent = dict(prior, installed=prior['candidate'], operation='resume_manager3_pair',
                  record_sha256=pair._digest(outcome['record']), checkout_sha256=pair._digest(prior))
    del intent['candidate']
    return dict(nonce=nonce, installation=pair._digest(outcome), intent=intent)


def grant(nonce):
    # This on-disk copy is a cache, never an authority.
    owner = Path.cwd() / 'owner'
    write_once(owner / 'decision', decision_for(read_private(owner / 'installation'), nonce))


def owner_seal(slot, binding, completion):
    return dict(schema='anytour.manager3-fixture-owner.v2', decision_sha256=pair._digest(binding),
                completion_sha256=pair._digest(completion),
                directory=list(pair._private_directory(slot)), file=list(pair._identity(slot / 'binding')))


def issue_owner(root, digest):
    # The sole input is the digest from the original private handoff. No
    # grant, journal or path from the recoverable volume enters this store.
    pair._private_directory(root)
    if not isinstance(digest, str) or not re.fullmatch(r'[0-9a-f]{64}', digest):
        raise ValueError('invalid owner digest')
    if os.listdir(root):
        raise FileExistsError('owner already attempted')
    slot = root / 'issued'
    slot.mkdir(mode=0o700)
    pair._sync_dir(root)
    binding = dict(decision_sha256=digest)
    write_once(slot / 'binding', binding)
    # Only the commitment reaches disk. The supervisor receives the
    # matching value on a private pipe after both syncs and a clean exit.
    completion = secrets.token_hex(32)
    seal = owner_seal(slot, binding, completion)
    if read_private(slot / 'binding') != binding:
        raise ValueError('changed owner binding')
    write_once(root / 'receipt', seal)
    return completion


def owner_reply(root, challenge, completion=None):
    identity = pair._private_directory(root)
    slot = root / 'issued'
    if set(os.listdir(root)) != {'issued', 'receipt'}:
        raise ValueError('incomplete owner decision')
    pair._private_directory(slot)
    binding = read_private(slot / 'binding')
    seal = owner_seal(slot, binding, completion)
    saved = read_private(root / 'receipt')
    # A one-way stop remains a refusal even if the marker is later
    # removed. That changes the sealed directory's ctime.
    revoked = (not isinstance(completion, str) or not re.fullmatch(r'[0-9a-f]{64}', completion)
               or os.listdir(slot) != ['binding'] or wire(saved) != wire(seal)
               or pair._private_directory(root) != identity or owner_seal(slot, binding, completion) != seal)
    return dict(challenge=challenge, decision_sha256=binding['decision_sha256'], revoked=revoked)


def owner_request(action):
    root = Path.cwd()
    value = json.load(sys.stdin)
    if action == 'issue':
        print(json.dumps(issue_owner(root, value)))
    elif action in ('before_sync', 'after_sync'):
        sync = pair._sync_dir

        def interrupt(path):
            if path != root or not (root / 'receipt').is_file():
                return sync(path)
            if action == 'after_sync':
                sync(path)
            # Both histories leave a complete, visible receipt. Neither
            # gets to return the completion to the supervising process.
            os._exit(75)

        with patch.object(pair, '_sync_dir', interrupt):
            issue_owner(root, value)
        raise AssertionError('failed to interrupt receipt sync')
    elif action == 'check_spent':
        with (patch.object(Path, 'mkdir', side_effect=AssertionError('owner slot replay')),
              patch.object(sys.modules[__name__], 'write_once', side_effect=AssertionError('owner replay')),
              check.assertRaisesRegex(FileExistsError, 'owner already attempted')):
            issue_owner(root, value)
    elif action == 'revoke':
        slot = root / 'issued'
        pair._private_directory(root)
        pair._private_directory(slot)
        (slot / 'revoked').mkdir(mode=0o700)
        pair._sync_dir(slot)
    elif action == 'read':
        print(json.dumps(owner_reply(root, value['challenge'], value['completion'])))
    else:
        raise AssertionError('unknown owner operation')


def owner_process(authority, action, value=None, *, completion=None):
    # A fresh interpreter has no inherited authority. Only its supervisor
    # supplies the private completion. The volume reader never sees it.
    if action == 'read':
        value = dict(challenge=value, completion=completion)
    script = ('import sys; sys.path.insert(0, sys.argv[1]); '
              'import manager3_pair_restart as test; test.owner_request(sys.argv[2])')
    result = subprocess.run([sys.executable, '-IB', '-c', script, str(Path(__file__).resolve().parent), action],
                            cwd=authority, env={}, input=wire(value), stdout=subprocess.PIPE,
                            close_fds=True, timeout=5)
    if action in ('before_sync', 'after_sync'):
        check.assertEqual(result.returncode, 75)
        check.assertEqual(result.stdout, b'')
        return None
    result.check_returncode()
    return json.loads(result.stdout) if result.stdout else None


def uncertain_sync_case(authority, expected, observe, challenges, completion):
    for action in ('before_sync', 'after_sync'):
        root = authority.parent / action
        root.mkdir(mode=0o700)
        pair._sync_dir(root.parent)
        check.assertIsNone(owner_process(root, action, expected))
        check.assertEqual(read_private(root / 'issued/binding'), dict(decision_sha256=expected))
        check.assertTrue((root / 'receipt').is_file())

        def inventory():
            return {f: pair._identity(f) for f in [root, *root.rglob('*')]}

        before = inventory()
        owner_process(root, 'check_spent', expected)
        # A missing completion and one from a different issuance for
        # exactly the same decision must both fail on the first read.
        for supplied in (None, completion):
            def answer(token):
                check.assertNotIn(token, challenges)
                challenges.add(token)
                reply = owner_process(root, 'read', token, completion=supplied)
                check.assertIs(reply['revoked'], True)
                return reply

            start = len(challenges)
            observe('denied_before_git', answer)
            check.assertEqual(len(challenges) - start, 1)
            check.assertEqual(inventory(), before)
    return dict(before_sync_refused=True, after_sync_refused=True, foreign_completion_refused=True,
                refused_before_git=True, owner_unchanged=True, writes_replayed=0)


def owner_case(authority, observe, challenges, baseline, reads, completion):
    def answer(token):
        check.assertNotIn(token, challenges)
        challenges.add(token)
        return owner_process(authority, 'read', token, completion=completion)

    start = len(challenges)
    check.assertEqual(observe('recover', answer), baseline)
    check.assertEqual(len(challenges) - start, reads)
    start = len(challenges)

    def revoke(token):
        final = len(challenges) - start == reads - 1
        if final:
            owner_process(authority, 'revoke')
        reply = answer(token)
        check.assertIs(reply['revoked'], final)
        return reply

    observe('denied', revoke)
    check.assertEqual(len(challenges) - start, reads)
    # Another new reader sees the original, still valid cache, but must
    # stop before opening Git or taking the installation locks.
    observe('denied_before_git', answer)
    check.assertEqual(len(challenges) - start, reads + 1)
    return dict(fresh_process_reads=reads, final_revocation_refused=True,
                restarted_revocation_before_git_refused=True, writes_replayed=0)


def read_owner(challenge):
    # Only the isolated reader and its parent have these anonymous pipes.
    print(json.dumps(dict(challenge=challenge)), flush=True)
    if not select.select([sys.stdin], [], [], 5)[0]:
        raise ValueError('unavailable fixture owner')
    # One reply fits in an atomic pipe write. A partial reply is a refusal.
    line = os.read(sys.stdin.fileno(), 512)
    if not line or not line.endswith(b'\n'):
        raise ValueError('unavailable fixture owner')
    reply = json.loads(line)
    if wire(reply) + b'\n' != line:
        raise ValueError('invalid fixture owner reply')
    return reply


def recover(nonce, *, probe=False):
    # Keep all disposable PHP builds separate from the restored volume.
    scratch = Path.cwd().parent / 'scratch'
    pair._private_directory(scratch)
    check.assertEqual(Path(tempfile.gettempdir()), scratch)
    git = pair.ui.git

    def read_only(repo, command, *args, **kwargs):
        check.assertIn(command, {'ls-tree', 'cat-file', 'merge-base', 'diff', 'rev-list', 'rev-parse', 'show'})
        return git(repo, command, *args, **kwargs)

    write = os.write

    def write_pipe(fd, data):
        # git cat-file --batch consumes its blob queries on stdin.
        check.assertTrue(stat.S_ISFIFO(os.fstat(fd).st_mode), 'checkpoint replay')
        return write(fd, data)

    with (patch.object(pair.ui, 'git', read_only),
          patch.object(os, 'write', write_pipe),
          patch.object(os, 'symlink', side_effect=AssertionError('pointer replay'))):
        return read_pair(nonce, probe=probe)


def read_pair(nonce, *, probe):
    root = Path.cwd()
    owner = root / 'owner'
    identity = pair._private_directory(root)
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
        return pair._verified_resume_intent(result, read_owner, root=root, identity=identity)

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
            # The final approval must follow the last receipt, and neither
            # callback may release one of the required locks unnoticed.
            issued = len(reads)
            reads.clear()
            with check.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                observe(outer, inner, read_record=count_reads,
                        read_intent=lambda: dict(intent, revoked=len(reads) == issued))
            check.assertEqual(len(reads), issued)
            for lost in (inner, outer):
                def unlock():
                    fcntl.flock(lost, fcntl.LOCK_UN)
                    return decision()

                remaining_decisions = iter((True, True, False))
                with check.assertRaisesRegex(ValueError, 'exclusive'):
                    observe(outer, inner, read_intent=lambda: intent if next(remaining_decisions) else unlock())
                fcntl.flock(lost, fcntl.LOCK_EX | fcntl.LOCK_NB)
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
    if pair._private_directory(root) != identity:
        raise ValueError('changed Manager3 recovery root')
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
    # Restore both original cache entries. The parent still holds its own
    # evidence and controls revocation independently of this disk snapshot.
    write_once(owner / 'snapshot', outcome)
    (owner / 'snapshot').replace(install)
    write_once(owner / 'old', grant)
    (owner / 'old').replace(decision)


def denied(nonce):
    with check.assertRaisesRegex(ValueError, 'stale Manager3 publisher|unavailable fixture owner'):
        recover(nonce)


def denied_before_git(nonce):
    with (patch.object(pair.ui, 'git', side_effect=AssertionError('used stale repository')),
          patch.object(pair, '_pair_locks', side_effect=AssertionError('entered stale lock window')),
          check.assertRaisesRegex(ValueError, 'stale Manager3 publisher recovery decision')):
        recover(nonce)


def interrupted(nonce):
    with check.assertRaisesRegex(ValueError, 'changed Manager3 recovery root'):
        recover(nonce)


def reader(command, root, env, respond):
    # A bounded, local anonymous channel. Never pass a file descriptor from
    # the publisher, a network endpoint or an alternate on-disk decision.
    with subprocess.Popen(command, cwd=root, env=env, close_fds=True, stdin=subprocess.PIPE,
                          stdout=subprocess.PIPE, bufsize=0) as proc:
        result = None
        try:
            while True:
                if not select.select([proc.stdout], [], [], 90)[0]:
                    raise TimeoutError('fixture reader')
                line = proc.stdout.readline(4096)
                if not line:
                    break
                message = json.loads(line)
                if set(message) != {'challenge'}:
                    check.assertIsNone(result)
                    result = message
                    continue
                reply = respond(message['challenge'])
                if reply is None:
                    proc.stdin.close()
                else:
                    data = wire(reply) + b'\n'
                    check.assertLess(len(data), 512)
                    check.assertEqual(proc.stdin.write(data), len(data))
            check.assertEqual(proc.wait(timeout=5), 0)
        finally:
            if proc.poll() is None:
                proc.kill()
    return result


def volume_case(root, outcome, other, nonce, *, answer, observe, challenges, baseline, reads):
    # Park the entire original directory, not a reconstructed copy. Even
    # inode and ctime of every protected descendant must survive rollback.
    saved, newer = root.parent / 'saved', root.parent / 'newer'
    tree = Path(outcome['tree'])
    journal = tree / 'max-search-bot-private-logs/manager3-ui-operations'
    confirmations = list((root / journal).glob('confirmed-*/operation.json'))
    check.assertEqual(len(confirmations), 2)
    shutil.copytree(root, newer, symlinks=True)
    # Model a later local view, never execute a second installation.
    for name, data in (('installation', other), ('decision', decision_for(other, nonce))):
        write_once(newer / 'owner' / 'next', data)
        (newer / 'owner' / 'next').replace(newer / 'owner' / name)
    (newer / journal / 'available').rename(newer / journal / 'pending')

    def restore():
        old = pair._private_directory(root)
        root.rename(saved)
        newer.rename(root)
        check.assertEqual(read_private(root / 'owner/installation'), other)
        check.assertTrue((root / journal / 'pending').is_dir())
        root.rename(newer)
        saved.rename(root)
        check.assertNotEqual(pair._private_directory(root), old)
        check.assertEqual(read_private(root / 'owner/installation'), outcome)
        check.assertTrue((root / journal / 'available').is_dir())

    # A valid reply cannot bridge a directory swap during the last read.
    start = len(challenges)

    def overlap(token):
        reply = answer(token)
        if len(challenges) - start == reads:
            restore()
        return reply

    observe('interrupted', overlap)
    check.assertEqual(len(challenges) - start, reads)
    # Independent histories on identical restored bytes. A clean reader
    # still succeeds with an unchanged owner and both real journal entries.
    start = len(challenges)
    check.assertEqual(observe('recover', answer), baseline)
    check.assertEqual(len(challenges) - start, reads)
    changed = pair._digest(decision_for(other, nonce))
    for response in (dict(decision_sha256=changed), dict(revoked=True)):
        start = len(challenges)
        restore()
        observe('denied_before_git', lambda token: dict(answer(token), **response))
        check.assertEqual(len(challenges) - start, 1)
    return dict(restored_same_owner_reads=reads, confirmed_operations=len(confirmations), interrupted_refused=True,
                newer_install_before_git_refused=True, revoked_before_git_refused=True, writes_replayed=0)


def restart_receipt(*, with_recovery=False, with_volume=False, with_owner=False, with_sync=False,
                    with_supervisor=False):
    results, evidence, volumes, owners, syncs = [], [], [], [], []
    supervisors = []
    with_sync = with_sync or with_supervisor
    with_owner = with_owner or with_sync
    for phase in ('before', 'switched'):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve() / 'volume'
            scratch = root.parent / 'scratch'
            root.mkdir(mode=0o700)
            scratch.mkdir(mode=0o700)
            env = dict(PATH=os.environ['PATH'], TMPDIR=str(root), GIT_ALLOW_PROTOCOL='',
                       GIT_NO_LAZY_FETCH='1', GIT_CONFIG_NOSYSTEM='1', GIT_CONFIG_GLOBAL=os.devnull)
            # Identical synthetic commit times for two independently built histories.
            env['GIT_AUTHOR_DATE'] = env['GIT_COMMITTER_DATE'] = '2026-12-15T00:00:00Z'

            def run(action, arg, status=0, respond=None):
                script = ('import sys; sys.path.insert(0, sys.argv[1]); '
                          f'import manager3_pair_restart as test; test.{action}(sys.argv[2])')
                command = [sys.executable, '-IB', '-c', script, str(Path(__file__).resolve().parent), arg]
                if action == 'install':
                    command = ['/bin/sh', '-c', '"$@"; status=$?; exit "$status"', 'publisher', *command]
                if respond is not None:
                    return reader(command, root, dict(env, TMPDIR=str(scratch)), respond)
                process = subprocess.run(command, cwd=root, env=env, close_fds=True, stdin=subprocess.DEVNULL,
                                         stdout=subprocess.PIPE, timeout=90)
                check.assertEqual(process.returncode, status)
                return process.stdout

            outcome = json.loads(run('install', phase, 75))
            check.assertEqual(outcome['record'], fixture.fixture_record(outcome['intent']['candidate'], '12'))
            check.assertEqual(outcome['intent']['operation'], 'retain_manager3_pair')
            check.assertIs(outcome['intent']['revoked'], False)
            nonce = secrets.token_hex(32)
            expected = pair._digest(decision_for(outcome, nonce))
            if with_owner:
                authority = root.parent / 'authority'
                authority.mkdir(mode=0o700)
                pair._sync_dir(authority.parent)
                completion = owner_process(authority, 'issue', expected)
            check.assertEqual(run('grant', nonce), b'')

            def inventory(include_cache):
                return {f: pair._identity(f) for f in root.rglob('*')
                        if include_cache or f.relative_to(root).parts[0] != 'owner'}

            challenges = set()

            def answer(token):
                check.assertNotIn(token, challenges)
                challenges.add(token)
                return dict(challenge=token, decision_sha256=expected, revoked=False)

            def observe(action, respond):
                include_cache = action != 'refusals'
                before = inventory(include_cache)
                result = run(action, nonce, respond=respond)
                check.assertEqual(inventory(include_cache), before)
                if action != 'recover':
                    check.assertIsNone(result)
                return result

            results.append(observe('recover', answer))
            reads = len(challenges)
            # One cache check, one intent, then two observations, each ending
            # in an independent owner read after the final installation read.
            check.assertEqual(reads, 8)
            other = dict(outcome, record=fixture.fixture_record(outcome['record']['sha'], '13'))
            if with_volume:
                volumes.append(volume_case(root, outcome, other, nonce, answer=answer, observe=observe,
                                           challenges=challenges, baseline=results[-1], reads=reads))
            observe('refusals', answer)
            changed = pair._digest(decision_for(other, nonce))
            check.assertNotEqual(changed, expected)
            observe('denied', lambda token: dict(answer(token), decision_sha256=changed))
            observe('denied', lambda token: None)
            before = len(challenges)

            def revoke(token):
                result = answer(token)
                return dict(result, revoked=len(challenges) - before >= reads)

            # Revoke at the final observation after PHP. Persist the local
            # revocation, then roll back both entries to the earlier, valid
            # snapshot. The next clean reader must still stop before Git.
            observe('denied', revoke)
            check.assertEqual(len(challenges) - before, reads)
            cache = root / 'owner'
            prior = decision_for(outcome, nonce)
            write_once(cache / 'revoked', dict(prior, intent=dict(prior['intent'], revoked=True)))
            (cache / 'revoked').replace(cache / 'decision')
            write_once(cache / 'superseded', other)
            (cache / 'superseded').replace(cache / 'installation')
            pair._sync_dir(cache)
            for name, data in (('installation', outcome), ('decision', prior)):
                write_once(cache / 'snapshot', data)
                (cache / 'snapshot').replace(cache / name)
                check.assertEqual(read_private(cache / name), data)
            pair._sync_dir(cache)
            observe('denied', revoke)
            check.assertEqual(len(challenges) - before, reads + 1)
            evidence.append(dict(fresh_reads=reads, installation_mismatch_refused=True,
                                 unavailable_refused=True, final_revocation_refused=True,
                                 restored_cache_refused=True, installation_unchanged=True, writes_replayed=0))
            # A separate history starting from the original handoff and
            # restored volume. No in-memory responses after this stop.
            if with_supervisor:
                from manager3_pair_supervisor import supervisor_case
                supervisors.append(supervisor_case(root.parent, expected, observe, challenges, results[-1], reads))
            if with_sync:
                syncs.append(uncertain_sync_case(authority, expected, observe, challenges, completion))
            if with_owner:
                owners.append(owner_case(authority, observe, challenges, results[-1], reads, completion))
    check.assertEqual(results[0]['active'], results[1]['retained'])
    check.assertEqual(results[0]['retained'], results[1]['active'])
    receipt = dict(synthetic=True, host_reboot=False, publisher_shell_exit=75, checkouts=results,
                   manager3_admitted=False, perform_actions=False)
    if with_volume:
        receipt.update(volume=volumes)
    if with_owner:
        receipt.update(owner_restarts=owners)
    if with_sync:
        receipt.update(receipt_sync=syncs)
    if with_supervisor:
        receipt.update(supervisor_restarts=supervisors)
    if with_recovery:
        receipt.update(authority='anonymous_pipes', recovery=evidence)
    return receipt
