"""Offline supervisor replacement using a separate, disposable SQLite witness."""
from contextlib import closing
import json
import os
from pathlib import Path
import sqlite3
import stat
import subprocess
import sys

import manager3_pair_restart as restart

check, pair = restart.check, restart.pair


def record(history, action, digest):
    # A new history is provisioned exactly once, before invoking any worker.
    # Neither the witness nor the authority is on the recoverable volume.
    pair._private_directory(history)
    if os.listdir(history):
        raise FileExistsError('supervisor already attempted')
    owner, witness = history / 'owner', history / 'witness'
    owner.mkdir(mode=0o700)
    witness.mkdir(mode=0o700)
    pair._sync_dir(history)
    database = witness / 'status.db'
    with open(database, 'xb', opener=lambda name, flags: os.open(name, flags, 0o600)):
        pass
    with closing(sqlite3.connect(database, timeout=0)) as db:
        db.execute('PRAGMA synchronous=FULL')
        db.execute('CREATE TABLE observed (id INTEGER PRIMARY KEY CHECK(id=1), decision, receipt, completion)')
        db.commit()
        pair._sync_dir(witness)
        worker = action if action in ('before_sync', 'after_sync') else 'issue'
        completion = restart.owner_process(owner, worker, digest)
        if completion is None:
            os._exit(75)
        # Store only a clean, independently verified issuance. No supervisor
        # response reaches the driver, even on the committed path.
        reply = restart.owner_reply(owner, 'initial', completion)
        check.assertEqual(reply, dict(challenge='initial', decision_sha256=digest, revoked=False))
        proof = pair._digest(restart.read_private(owner / 'receipt'))
        db.execute('INSERT INTO observed VALUES (1, ?, ?, ?)', (digest, proof, completion))
        if action == 'before_commit':
            os._exit(75)
        db.commit()
        os._exit(75)


def reconcile(history, challenge):
    owner, witness = history / 'owner', history / 'witness'
    database = witness / 'status.db'
    completion = None
    try:
        identity = pair._private_directory(witness)
        info = database.lstat()
        if (set(os.listdir(witness)) != {'status.db'} or info.st_mode != (stat.S_IFREG | 0o600)
                or info.st_uid != os.geteuid() or info.st_nlink != 1):
            raise ValueError('unavailable witness')
        before = pair._identity(database)
        # No creation, repair, journal replay or state transition on restart.
        with closing(sqlite3.connect(database.as_uri() + '?mode=ro', uri=True, timeout=0)) as db:
            db.execute('PRAGMA query_only=ON')
            rows = db.execute('SELECT decision, receipt, completion FROM observed WHERE id=1').fetchmany(2)
        if len(rows) == 1:
            decision, proof, value = rows[0]
            if (proof == pair._digest(restart.read_private(owner / 'receipt'))
                    and restart.read_private(owner / 'issued/binding') == dict(decision_sha256=decision)
                    and pair._identity(database) == before and pair._private_directory(witness) == identity):
                completion = value
    except (OSError, ValueError, sqlite3.Error):
        pass
    # The historical observation never overrides a subsequent revocation.
    return restart.owner_process(owner, 'read', challenge, completion=completion)


def request(action):
    history = Path.cwd()
    value = json.load(sys.stdin)
    if action == 'read':
        print(json.dumps(reconcile(history, value)))
    elif action in ('confirmed', 'before_commit', 'before_sync', 'after_sync'):
        record(history, action, value)
    else:
        raise AssertionError('unknown supervisor operation')


def supervisor(history, action, value):
    script = ('import sys; sys.path.insert(0, sys.argv[1]); '
              'import manager3_pair_supervisor as test; test.request(sys.argv[2])')
    result = subprocess.run([sys.executable, '-IB', '-c', script, str(Path(__file__).resolve().parent), action],
                            cwd=history, env={}, input=restart.wire(value), stdout=subprocess.PIPE,
                            close_fds=True, timeout=10)
    if action == 'read':
        result.check_returncode()
        return json.loads(result.stdout)
    check.assertEqual(result.returncode, 75)
    check.assertEqual(result.stdout, b'')


def supervisor_case(parent, expected, observe, challenges, baseline, reads):
    for action in ('before_sync', 'after_sync', 'before_commit', 'confirmed'):
        history = parent / ('supervisor-' + action)
        history.mkdir(mode=0o700)
        pair._sync_dir(parent)
        supervisor(history, action, expected)
        owner = history / 'owner'
        check.assertTrue((owner / 'receipt').is_file())

        def inventory():
            return {p: pair._identity(p) for p in [history, *history.rglob('*')]}

        def answer(token):
            check.assertNotIn(token, challenges)
            challenges.add(token)
            return supervisor(history, 'read', token)

        before = inventory()
        start = len(challenges)
        if action == 'confirmed':
            check.assertEqual(observe('recover', answer), baseline)
            check.assertEqual(len(challenges) - start, reads)
            check.assertEqual(inventory(), before)
            restart.owner_process(owner, 'revoke')
            before = inventory()
        start = len(challenges)
        observe('denied_before_git', answer)
        check.assertEqual(len(challenges) - start, 1)
        check.assertEqual(inventory(), before)
    return dict(supervisor_exit=75, confirmed_reads=reads, unconfirmed_refusals=3,
                revoked_before_git_refused=True, witness_unchanged=True, writes_replayed=0)
