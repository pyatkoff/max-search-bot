"""Read-only, lock-bound validation shared by the Manager3 writer and APP checkout.

Deploy loads this module from the exact candidate commit. Its only dependencies
are the standard library and local Git objects. A publisher never spawns Git
while holding the writer locks.
"""
from dataclasses import dataclass
from datetime import datetime
from hashlib import sha1, sha256
import json
import os
from pathlib import Path
import re
import stat
import subprocess


CONTRACT_DIFF = ('--no-ext-diff', '--no-textconv', '--ignore-submodules=none', '--no-renames',
                 '--raw', '--no-abbrev', '-z')
INTERFACE_PATHS = (
    'manager', 'manager3', 'services', 'integrations', 'migrations', 'ai', 'config.php',
    'tools/manager3_ui_package.py', 'tools/manager3_ui_snapshot.py', 'tools/manager3_build_source.py',
    'tools/manager3_ui_pair.py', 'tools/manager3_ui_journal.py', 'tools/manager3_app_rotation.py',
    'tools/manager3_restore_history.py', 'tools/manager3_server.py', 'tools/manager3_ui_verify.js',
    'tools/manager3_receipt_archive.js',
)
CONTRACT_PATHS = (
    *INTERFACE_PATHS, 'tools/manager3_app_core.py', 'tools/manager3_app_switch.py',
    'tools/manager3_app_admission.js', 'tools/manager3_app_publish.js', 'tools/manager3_app_delivery.py',
    'tools/manager3_app_close.js', 'tools/release_slot_close.js', 'tools/manager3_app_history.js',
    'tools/manager3_operation_state.js', 'tools/manager3_observed_2079.js',
    'tools/manager3_observed_2124.js',
    'tools/manager3_observed_2131.js',
    'tools/release_priority.js', 'tools/deployment_release.js', '.github/workflows/modeled-conversion-value-export.yml',
    'tools/manager3_app_transport.sh', '.github/workflows/manager3-ui-route.yml', '.github/workflows/deploy.yml',
    'tools/deploy_app_writer_state.py', 'tools/deploy_locked_migrations.sh', 'tools/deploy_monitor_lock.sh',
    'tools/deploy_hotel_catalogue_guard.sh',
)
INTERFACE_CORE = (
    'manager3/workspace.php', 'manager3/assets/manager3.js', 'manager3/manager3-reader.mjs',
    'manager3/manager3-session.mjs', 'manager3/manager3-transport.mjs', 'manager3/manager3-inbox.mjs',
    'manager3/manager3-start.mjs', 'services/Manager3WorkspaceAssets.php', 'services/Manager3PreviewAccess.php',
    'manager3/assets/release.php', 'manager3/assets/manager3.css', 'manager3/manager3-inbox.css',
)
ASSETS = ('manager3.css', 'reader.css', 'manager3.js', 'reader.js')
SERVER_FILES = ('Manager3ReadHttp.php', 'Manager3ReadV1.php')
SERVER_CORE = ('manager/manager3-read.php', 'services/Manager3ReadServer.php',
               'services/Manager3ReadPortV1.php', 'services/Manager3ReadApp.php',
               'services/Manager3ReadHttp.php', 'services/Manager3ReadV1.php')
OWNER = ('slot', 'pr', 'base', 'source', 'version', 'previous')
VERSION = r'[0-9a-f]{64}-[0-9a-f]{64}'
ROTATION = 'confirmed-rotation-'
BUNDLED = 'bundled'


def _check(ok):
    if not ok:
        raise ValueError('unconfirmed Manager3 history or incompatible CORE')


def _matches(pattern, value):
    return isinstance(value, str) and re.fullmatch(pattern, value) is not None


def _wire(value):
    return (json.dumps(value, sort_keys=True, separators=(',', ':')) + '\n').encode()


def _hash(data):
    return sha256(data).hexdigest()


def _git(app, *args, data=None):
    try:
        return subprocess.check_output(
            ['git', '--no-replace-objects', '-C', str(app), *args], input=data, stderr=subprocess.DEVNULL,
            env={**os.environ, 'GIT_NO_LAZY_FETCH': '1', 'GIT_ALLOW_PROTOCOL': '', 'GIT_OPTIONAL_LOCKS': '0'},
            timeout=10)
    except subprocess.SubprocessError as exc:
        raise ValueError('Manager3 CORE unavailable') from exc


def require_compatible(app, installed, candidate):
    """Compare committed trees without consulting PR files or a remote."""
    for ref in (installed, candidate):
        _check(_matches('[0-9a-f]{40}', ref) and _git(app, 'cat-file', '-t', ref) == b'commit\n')
    _git(app, 'merge-base', '--is-ancestor', installed, candidate)
    check_contract_diff(_git(app, 'diff', *CONTRACT_DIFF, installed, candidate, '--', *CONTRACT_PATHS))


def check_contract_diff(changes):
    # This composer is loaded only by /manager/ and /manager2/. The adjacent
    # workspace-v2.js owns shared logout and must still block a transition.
    # Limit the exception to an ordinary edit between committed trees. Keep
    # the complete CONTRACT_PATHS for the lock holder's dirty checkout check.
    if changes:
        _check(re.fullmatch(rb':100644 100644 [a-f0-9]{40} [a-f0-9]{40} M\x00'
                            rb'manager/assets/workspace-v2-conversation\.js\x00', changes))


def _verify_tree(app, ref, files):
    entries = _git(app, 'ls-tree', '-z', '-l', ref, '--', *files).split(b'\0')
    _check(entries.pop() == b'' and len(entries) == len(files))
    blobs = {}
    for entry in entries:
        match = re.fullmatch(rb'100644 blob ([0-9a-f]{40}) +([0-9]+)\t(.+)', entry)
        _check(match)
        oid, length, path = match.groups()
        name = path.decode()
        _check(name in files and len(files[name]) == int(length)
               and sha1(b'blob ' + length + b'\0' + files[name]).hexdigest().encode() == oid)
        blobs[name] = oid
    _check(blobs.keys() == files.keys())
    data = b''.join(oid + b'\n' for oid in blobs.values())
    expected = b''.join(oid + b' blob %d\n' % len(files[name]) + files[name] + b'\n'
                        for name, oid in blobs.items())
    _check(_git(app, 'cat-file', '--batch', data=data) == expected)


class _Read:
    """Track every inode and ctime, including directories and the pointer itself."""
    def __init__(self):
        self.seen = {}

    def inspect(self, path, kind=stat.S_ISDIR):
        info = path.lstat()
        _check(kind(info.st_mode))
        if not stat.S_ISLNK(info.st_mode):
            _check(path.resolve(strict=True) == path)
        if not stat.S_ISDIR(info.st_mode):
            _check(info.st_nlink == 1)
        key = info.st_dev, info.st_ino, info.st_ctime_ns
        _check(self.seen.setdefault(path, key) == key)
        return info

    def names(self, path):
        self.inspect(path)
        return set(os.listdir(path))

    def read(self, path, limit, *, journal=False):
        info = self.inspect(path, stat.S_ISREG)
        _check(0 < info.st_size <= limit)
        if journal:
            _check(stat.S_IMODE(info.st_mode) == 0o600)
        with open(path, 'rb', opener=lambda p, f: os.open(p, f | os.O_NOFOLLOW | os.O_NONBLOCK)) as stream:
            _check(os.path.samestat(info, os.fstat(stream.fileno())))
            data = stream.read(limit + 1)
            _check(len(data) == info.st_size)
        self.inspect(path, stat.S_ISREG)
        return data

    def check_lock(self, root, fd, mode):
        _check(os.path.samestat(self.inspect(root / 'operation.lock', stat.S_ISREG), os.fstat(fd)))
        lines = Path(f'/proc/self/fdinfo/{fd}').read_text().splitlines()
        _check(any(p[:1] == ['lock:'] and p[2:5] == ['FLOCK', 'ADVISORY', mode]
                   and p[7:] == ['0', 'EOF'] for p in map(str.split, lines)))

    def finish(self, private):
        for path, key in self.seen.items():
            info = path.lstat()
            _check(key == (info.st_dev, info.st_ino, info.st_ctime_ns))
        return {str(p.relative_to(private)): v for p, v in self.seen.items() if p.is_relative_to(private)}


def _mapping(data):
    value = json.loads(data)
    _check(type(value) is dict)
    return value


def _manifest(read, root, version, server=False):
    core, assets = (SERVER_CORE, SERVER_FILES) if server else (INTERFACE_CORE, ASSETS)
    _check(_matches(VERSION, version))
    path = root / version
    _check(read.names(path) == {'manifest.json', *assets})
    wire = read.read(path / 'manifest.json', 8192)
    manifest = _mapping(wire)
    keys = ('schema', 'base', 'core', 'assets')
    if server:
        _check(manifest.get('schema') == 'anytour.manager3-server.v1')
        for name in ('manifest.json', *assets):
            _check(stat.S_IMODE(read.inspect(path / name, stat.S_ISREG).st_mode) == 0o400)
    elif manifest.get('schema') == 'anytour.manager3-ui.v4':
        keys += ('read',)
        _check(manifest.get('read') == {'schema':'anytour.manager3-read.v1', 'transcript':'full'}
               and tuple(manifest['read']) == ('schema', 'transcript'))
    else:
        _check(manifest.get('schema') == 'anytour.manager3-ui.v3')
    _check(tuple(manifest) == keys
           and _matches('[0-9a-f]{40}', manifest['base'])
           and version == _hash(wire) + '-' + _hash(manifest['base'].encode())
           and wire == json.dumps(manifest, separators=(',', ':')).encode())
    for key, names in (('core', core), ('assets', assets)):
        values = manifest[key]
        _check(type(values) is dict and tuple(values) == names
               and all(_matches('[0-9a-f]{64}', digest) for digest in values.values()))
    for name in assets:
        _check(_hash(read.read(path / name, 1 << 20)) == manifest['assets'][name])
    return manifest


def _record(read, history, name, limit=4096):
    directory = history / name
    _check(read.names(directory) == {'operation.json'})
    return read.read(directory / 'operation.json', limit, journal=True)


def _legacy(read, history, names):
    if not names:
        return set(), _hash(b'')
    _check(len(names) == 2 and 'confirmed-bundled' in names)
    legacy = next(iter(names - {'confirmed-bundled'}))
    _check(legacy.startswith('confirmed-'))
    version = legacy.removeprefix('confirmed-')
    _check(_matches(VERSION, version))
    records = []
    for source, target in ((BUNDLED, version), (version, BUNDLED)):
        data = _record(read, history, 'confirmed-' + target, 1024)
        digest = _mapping(data).get('intent_sha256')
        _check(_matches('[0-9a-f]{64}', digest))
        _check(data == _wire(dict(schema='anytour.manager3-ui-attempt.v1', active=source,
                                  target=target, intent_sha256=digest)))
        records.append(data)
    return {version}, _hash(b''.join(records))


@dataclass(frozen=True)
class Snapshot:
    installed: str
    sequence: int
    tip: str
    active: str
    identities: dict
    assets: dict
    profiles: dict
    stack: tuple
    slot: dict | None
    runs: frozenset
    ready: bool


def _transition(data, sequence, tip, stack, slot, runs, retirements, server=False):
    record = _mapping(data)
    independent = record.get('schema') == 'anytour.manager3-ui-rotation.v2'
    if server:
        _check(record.get('schema') == 'anytour.manager3-server-rotation.v1')
        independent = True
    _check(set(record) == {'schema', 'sequence', 'parent', 'owner', 'intent', 'intent_sha256'}
           and (independent or record['schema'] == 'anytour.manager3-ui-rotation.v1')
           and type(record['sequence']) is int and record['sequence'] == sequence + 1
           and record['parent'] == tip and _wire(record) == data)
    owner, intent = record['owner'], record['intent']
    _check(type(owner) is dict and owner.keys() == set(OWNER) and type(intent) is dict
           and record['intent_sha256'] == _hash(_wire(intent)))
    current = owner['slot']
    keys = {'comment_id', 'owner_id', 'updated_at'}
    if independent:
        keys.add('grant_at')
    _check(type(current) is dict and set(current) == keys)
    stamp = current['updated_at']
    _check(_matches(r'[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z', stamp))
    datetime.strptime(stamp, '%Y-%m-%dT%H:%M:%SZ')
    _check(all(type(value) is int and value > 0 for value in (owner['pr'], current['owner_id'], current['comment_id'])))
    if independent:
        # The APP terminal can be unchanged across several UI operations.
        grant = current['grant_at']
        _check(_matches(r'[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z', grant) and grant > stamp)
        datetime.strptime(grant, '%Y-%m-%dT%H:%M:%SZ')
        if slot:
            _check(grant > slot.get('grant_at', slot['updated_at'])
                   and (stamp >= slot['updated_at'] if 'grant_at' in slot else stamp > slot['updated_at'])
                   and all(slot[key] == current[key] for key in ('comment_id', 'owner_id')))
    elif slot:
        _check(stamp > slot['updated_at'] and {**slot, 'updated_at': stamp} == current)
    version, previous = owner['version'], owner['previous']
    action, run = intent.get('action'), intent.get('run_id')
    _check(action in ('publish', 'restore', 'retire') and _matches('[1-9][0-9]{0,19}', run) and run not in runs
           and _matches(VERSION, version) and version != previous
           and (previous == BUNDLED or _matches(VERSION, previous)))
    if action == 'retire':
        _check(stack and owner['base'] != stack[-1]['base'])
        active, target = previous, BUNDLED
    else:
        active, target = (previous, version) if action == 'publish' else (version, previous)
    _check(active == (stack[-1]['version'] if stack else BUNDLED))
    _check(set(intent) == {'operation', 'action', 'run_id', 'publisher_sha256', 'active', 'target',
                           'installed', 'source', 'merge', 'review_sha256', 'record_sha256', 'revoked'}
           and intent['operation'] == ('manager3_server_rotation' if server else 'manager3_interface_rotation') and intent['revoked'] is False
           and intent['publisher_sha256'] == _hash(_wire(owner))
           and intent['active'] == active and intent['target'] == target
           and intent['installed'] == owner['base'] and intent['source'] == owner['source']
           and all(_matches('[0-9a-f]{40}', intent[k]) for k in ('installed','source','merge'))
           and all(_matches('[0-9a-f]{64}', intent[k]) for k in ('review_sha256','record_sha256')))
    _check(len({intent['installed'], intent['source'], intent['merge']}) == 3
           and version.endswith('-' + _hash(owner['base'].encode())))
    pair = {k: owner[k] for k in OWNER if k != 'slot'}
    pair.update({k: intent[k] for k in ('merge', 'review_sha256', 'record_sha256')})
    if action == 'publish':
        stack.append(pair)
    elif action == 'restore':
        _check(stack.pop() == pair)
    else:
        # A current-base review may retire only the exact interface left
        # active by an earlier APP. Keep all earlier receipts and versions.
        retirements.append((previous, version))
        stack.clear()
    runs.add(run)
    return current, owner


def next_operation(snapshot, intent, publisher):
    """Build bytes for a single reservation from the approved decision and a locked snapshot."""
    _check(snapshot.ready and snapshot.sequence < 99999999
           and snapshot.installed == publisher['base'] and snapshot.active == intent['active']
           and all(intent[k] == publisher[k] for k in ('run_id', 'action', 'merge', 'record_sha256')))
    schema = 'anytour.manager3-ui-rotation.v2' if 'grant_at' in publisher['slot'] else 'anytour.manager3-ui-rotation.v1'
    server = publisher.get('server') is True
    if server:
        schema = 'anytour.manager3-server-rotation.v1'
    data = _wire(dict(schema=schema, sequence=snapshot.sequence + 1,
                      parent=snapshot.tip, owner={k: publisher[k] for k in OWNER},
                      intent=intent, intent_sha256=_hash(_wire(intent))))
    _transition(data, snapshot.sequence, snapshot.tip, list(snapshot.stack), snapshot.slot, set(snapshot.runs), [], server)
    return data


def observe(app, fd, *, installed, candidate=None, pending=None, switched=False, confirmed=None, server=False):
    """Read an idle chain, or one exact writer reservation during its transition."""
    _check(_matches('[0-9a-f]{40}', installed) and not (pending is not None and confirmed is not None)
           and (pending is not None or not switched))
    writer = candidate is None
    _check(writer or (pending is None and confirmed is None))
    private = app.parent / 'max-search-bot-private-logs'
    root, history = private / 'manager3-ui-releases', private / 'manager3-ui-operations'
    read = _Read()
    mode = 'WRITE' if writer else 'READ'
    read.check_lock(private / "manager3-ui-releases", fd, mode)
    if server:
        directory = private / 'manager3-server'
        _check(read.names(directory) == {'releases', 'operations'})
        root, history = directory / 'releases', directory / 'operations'
    entries, names = read.names(root), read.names(history)
    ready = pending is None and confirmed is None
    if ready:
        _check('available' in names and not read.names(history / 'available'))
        names.remove('available')
    elif pending is not None:
        _check('pending' in names and _record(read, history, 'pending') == pending)
        names.remove('pending')
    rotations = sorted(n for n in names if n.startswith(ROTATION))
    if server:
        _check(set(rotations) == names)
    versions, tip = _legacy(read, history, names - set(rotations))
    raw = None
    stack, slot, runs, retirements = [], None, set(), []
    for i, name in enumerate(rotations):
        _check(name == f'{ROTATION}{i + 1:08d}')
        raw = _record(read, history, name)
        slot, owner = _transition(raw, i, tip, stack, slot, runs, retirements, server)
        versions.add(owner['version'])
        tip = _hash(raw)
    if confirmed is not None:
        _check(rotations and raw == confirmed)
    active = stack[-1]['version'] if stack else BUNDLED
    needed = {active}
    if stack:
        needed.add(stack[-1]['previous'])
    if pending is not None:
        _, owner = _transition(pending, len(rotations), tip, list(stack), slot, runs.copy(), retirements, server)
        _check(owner['base'] == installed)
        versions.add(owner['version'])
        needed.update((owner['version'], owner['previous']))
        if switched:
            active = _mapping(pending)['intent']['target']
    expected = versions | (set() if server else {'operation.lock'})
    if active != BUNDLED:
        _check('current' in entries)
        read.inspect(root / 'current', stat.S_ISLNK)
        _check(os.readlink(root / 'current') == str(root / active))
        expected.add('current')
    _check(entries == expected)
    manifests = {v: _manifest(read, root, v, server) for v in sorted(versions)}
    for previous, version in retirements:
        original, rebuilt = manifests[previous], manifests[version]
        _check(original['base'] != rebuilt['base'] and original['core'] == rebuilt['core']
               and original['assets'] == rebuilt['assets'] and original.get('read') == rebuilt.get('read'))
    needed.discard(BUNDLED)
    if needed:
        files = {path: read.read(app / path, 1 << 20) for path in (SERVER_CORE if server else INTERFACE_CORE)}
        core = {name: _hash(data) for name, data in files.items()}
        _check(all(manifests[v]['core'] == core for v in needed))
        if not writer:
            require_compatible(app, installed, candidate)
            for base in {manifests[v]['base'] for v in needed}:
                _git(app, 'merge-base', '--is-ancestor', base, installed)
                _verify_tree(app, base, files)
            _verify_tree(app, installed, files)
            _verify_tree(app, candidate, files)
    identities = read.finish(private)
    read.check_lock(private / "manager3-ui-releases", fd, mode)
    return Snapshot(installed, len(rotations), tip, active, identities,
                    {v: m['assets'] for v, m in manifests.items()},
                    {v: m.get('read') for v, m in manifests.items()}, tuple(stack), slot, frozenset(runs), ready)
