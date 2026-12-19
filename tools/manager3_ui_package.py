#!/usr/bin/env python3
"""Prepare or recheck a local Manager3 v1, CSS-only v2 or interface v3/v4 package. No activation or deployment."""
import argparse
from hashlib import sha256
from io import BytesIO
import json
import os
import tempfile
from pathlib import Path
import re
import subprocess

SHELL = 'manager3/assets/'
SHELL_FILES = {'manager3.css': SHELL + 'manager3.css', 'manager3.js': SHELL + 'manager3.js'}
STYLES = {'manager3.css': SHELL_FILES['manager3.css'], 'reader.css': 'manager3/manager3-inbox.css'}
CORE = (
    'manager3/workspace.php',
    SHELL_FILES['manager3.js'],
    'manager3/manager3-reader.mjs',
    'manager3/manager3-session.mjs',
    'manager3/manager3-transport.mjs',
    'manager3/manager3-inbox.mjs',
    'manager3/manager3-start.mjs',
)
LOADER = ('services/Manager3WorkspaceAssets.php', 'services/Manager3PreviewAccess.php',
          'manager3/assets/release.php')
INTERFACE = {**STYLES, 'manager3.js': SHELL_FILES['manager3.js'], 'reader.js': 'manager3/manager3-inbox.mjs'}
# V3 still publishes just four assets. Its reader is compiled from the
# entire fixed module graph, never a mixture of installed and incoming JS.
READER_MODULES = tuple(path for path in CORE if path.endswith('.mjs'))
INTERFACE_INPUTS = (*STYLES.values(), SHELL_FILES['manager3.js'], *READER_MODULES)
# Only the presentation and response parser may change with the inbox.
# Session lifecycle, transport and startup remain pinned to the installed CORE.
INTERFACE_CHANGES = (*INTERFACE.values(), 'manager3/manager3-reader.mjs')
# A reviewed profile is data in the manifest, never a downloadable asset.
READ_PROFILE = 'manager3/read-profile.json'
RELEASE_CHANGES = (*INTERFACE_CHANGES, READ_PROFILE)
DEFAULT_READ = b'{"schema":"anytour.manager3-read.v1","transcript":"conditional"}\n'
FULL_READ = b'{"schema":"anytour.manager3-read.v1","transcript":"full"}\n'
INTERFACE_CORE = (*CORE, *LOADER, *STYLES.values())
ROOT = Path(__file__).resolve().parents[1]
MAX_BYTES = 1 << 20


def git(repo, *args, input=None):
    return subprocess.check_output(
        ['git', '--no-replace-objects', '-C', str(repo), *args],
        stderr=subprocess.DEVNULL, timeout=30, input=input,
    )


def read_blobs(repo, ref, paths, *, mode_only=()):
    # Resolve a fixed set of paths once. The base CSS needs a mode check
    # even when the payload is read only from the successor.
    expected = set(paths) | set(mode_only)
    entries = {}
    tree = git(repo, 'ls-tree', '-l', '-z', ref, '--', *sorted(expected))
    if not tree.endswith(b'\0'):
        raise ValueError('incomplete Manager3 tree')
    for row in tree[:-1].split(b'\0'):
        match = re.fullmatch(rb'100644 blob ([0-9a-f]{40}) +([0-9]+)\t(.+)', row)
        if not match:
            raise ValueError('invalid Manager3 asset mode')
        path = match[3].decode('utf-8')
        if path not in expected or path in entries:
            raise ValueError('unexpected Manager3 asset')
        entries[path] = (match[1], int(match[2]))
    if entries.keys() != expected:
        raise ValueError('incomplete Manager3 tree')
    if not paths:
        return {}
    if any(not 0 < entries[p][1] <= MAX_BYTES for p in paths):
        raise ValueError('invalid Manager3 asset size')

    # Use immutable object IDs and byte lengths. A blob can contain newlines
    # or share an ID with another path. Do not split the payload into lines.
    request = b''.join(entries[p][0] + b'\n' for p in paths)
    stream = BytesIO(git(repo, 'cat-file', '--batch', input=request))
    blobs = {}
    for path in paths:
        oid, size = entries[path]
        if stream.readline() != oid + b' blob %d\n' % size:
            raise ValueError('unexpected Manager3 object header')
        data = stream.read(size)
        if len(data) != size or stream.read(1) != b'\n':
            raise ValueError('incomplete Manager3 object')
        data.decode('utf-8')
        blobs[path] = data
    if stream.read(1):
        raise ValueError('unexpected Manager3 object data')
    return blobs


def read_profile_base(repo, base):
    # Older APP trees and their transfers contain no profile at all.
    if not git(repo, 'ls-tree', '-z', base, '--', READ_PROFILE):
        return {}
    profile = read_blobs(repo, base, (READ_PROFILE,))
    if profile[READ_PROFILE] != DEFAULT_READ:
        raise ValueError('incompatible Manager3 base read profile')
    return profile


def style_pair(repo, ref):
    blobs = read_blobs(repo, ref, STYLES.values())
    return {name: blobs[path] for name, path in STYLES.items()}


def _reader(core, modules):
    # Reuse the trusted CORE bundler. Only module bytes come from the input Git tree.
    loader = ROOT / 'services/Manager3WorkspaceAssets.php'
    if core['services/Manager3WorkspaceAssets.php'] != loader.read_bytes():
        raise ValueError('unreviewed Manager3 loader')
    script = r'''
        require $argv[1];
        $url = Manager3WorkspaceAssets::href($argv[2], 'reader.js', null);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        echo Manager3WorkspaceAssets::asset($argv[2], 'bundled', 'reader.js', $query['sha']);
    '''
    with tempfile.TemporaryDirectory() as tmp:
        app = Path(tmp)
        (app / 'manager3').mkdir()
        for path in READER_MODULES:
            (app / path).write_bytes(modules[path])
        result = subprocess.run(
            ['php', '-n', '-d', 'allow_url_fopen=0', '-r', script, str(loader), str(app)],
            env={'PATH': os.environ['PATH']}, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=10,
        )
        if result.returncode or not 0 < len(result.stdout) <= MAX_BYTES:
            raise ValueError('invalid Manager3 reader')
        return result.stdout


def package(repo, base, source, *, styles=False, interface=False):
    if styles and interface:
        raise ValueError('ambiguous Manager3 format')
    for sha in (base, source):
        if not re.fullmatch('[0-9a-f]{40}', sha) or git(repo, 'cat-file', '-t', sha) != b'commit\n':
            raise ValueError('expected full commit ID')
    git(repo, 'merge-base', '--is-ancestor', base, source)
    diff = git(repo, 'diff', '--no-ext-diff', '--ignore-submodules=none', '--no-renames',
               '--name-status', '-z', base, source, '--')
    shell, inbox = (b'M\0' + path.encode() + b'\0' for path in STYLES.values())
    allowed = (shell, inbox, shell + inbox, inbox + shell) if styles else (shell,)
    read = None
    if interface:
        changes = diff.removesuffix(b'\0').split(b'\0')
        paths = changes[1::2]
        if (not diff.endswith(b'\0') or changes[::2] != [b'M'] * len(paths)
                or len(paths) != len(set(paths)) or not set(paths) <= {p.encode() for p in RELEASE_CHANGES}):
            raise ValueError('manager3_requires_core')
        baseline = read_profile_base(repo, base)
        if READ_PROFILE.encode() in paths:
            if not baseline or read_blobs(repo, source, (READ_PROFILE,))[READ_PROFILE] != FULL_READ:
                raise ValueError('invalid Manager3 read profile')
            read = json.loads(FULL_READ)
    elif diff not in allowed:
        raise ValueError('manager3_requires_core')

    assets = INTERFACE if interface else STYLES if styles else SHELL_FILES
    bound = INTERFACE_CORE if interface else CORE if styles else ()
    core = read_blobs(repo, base, bound, mode_only=assets.values())
    payload = read_blobs(repo, source, INTERFACE_INPUTS if interface else assets.values())
    files = {name: payload[path] for name, path in assets.items()}
    # Both readers require exact key order. Keep source in the separate receipt.
    schema = 'anytour.manager3-ui.v2' if styles else 'anytour.manager3-ui.v1'
    if interface:
        schema = 'anytour.manager3-ui.v4' if read else 'anytour.manager3-ui.v3'
        files['reader.js'] = _reader(core, payload)
    manifest = {'schema': schema, 'base': base}
    if bound:
        manifest['core'] = {path: sha256(core[path]).hexdigest() for path in bound}
    manifest['assets'] = {name: sha256(data).hexdigest() for name, data in files.items()}
    if read:
        manifest['read'] = read
    wire = json.dumps(manifest, separators=(',', ':')).encode()
    version = sha256(wire).hexdigest() + '-' + sha256(base.encode()).hexdigest()
    files['manifest.json'] = wire
    return {'base': base, 'source': source, 'version': version}, files


def prepare(repo, base, source, output, *, styles=False, interface=False):
    receipt, files = package(repo, base, source, styles=styles, interface=interface)
    output.mkdir(mode=0o700)
    directory = output / receipt['version']
    directory.mkdir(mode=0o700)
    for name, data in files.items():
        with (directory / name).open('xb') as stream:
            stream.write(data)
    # Written last. A partial build cannot be mistaken for a complete one.
    with (output / 'receipt.json').open('xb') as stream:
        stream.write(json.dumps(receipt, sort_keys=True).encode())
    return receipt


def verify(repo, base, source, output, *, styles=False, interface=False):
    receipt, files = package(repo, base, source, styles=styles, interface=interface)
    version = receipt['version']
    directory = output / version
    for path, names in ((output, {version, 'receipt.json'}), (directory, set(files))):
        if path.is_symlink() or not path.is_dir() or {p.name for p in path.iterdir()} != names:
            raise ValueError('unexpected Manager3 package layout')
    expected = {directory / name: data for name, data in files.items()}
    expected[output / 'receipt.json'] = json.dumps(receipt, sort_keys=True).encode()
    for path, data in expected.items():
        if path.is_symlink() or not path.is_file() or path.stat().st_nlink != 1:
            raise ValueError('invalid Manager3 package member')
        with path.open('rb') as stream:
            if stream.read(len(data) + 1) != data:
                raise ValueError('unexpected Manager3 package bytes')
    return receipt


def _reject_rollback(original, current, proposed):
    for name in STYLES:
        if current[name] != original[name] and proposed[name] == original[name]:
            raise ValueError('implicit Manager3 style rollback')


def check_transition(repo, base, source, version, *, next_styles=None, next_core=None, after_core_styles=None):
    """Compare a trusted active v2 receipt against one proposed change, offline."""
    if after_core_styles is not None and next_core is None:
        raise ValueError('missing intermediate CORE')
    if (next_styles is None) == (next_core is None):
        raise ValueError('expected one target')
    active, files = package(repo, base, source, styles=True)
    if active['version'] != version:
        raise ValueError('active Manager3 version mismatch')
    original = style_pair(repo, base)
    current = {name: files[name] for name in STYLES}
    if next_styles is not None:
        proposed, assets = package(repo, base, next_styles, styles=True)
        if proposed['version'] == version:
            raise ValueError('unchanged Manager3 styles')
        try:
            git(repo, 'merge-base', '--is-ancestor', source, next_styles)
        except subprocess.CalledProcessError as error:
            raise ValueError('stale Manager3 style branch') from error
        _reject_rollback(original, current, assets)
    else:
        if not re.fullmatch('[0-9a-f]{40}', next_core) or git(repo, 'cat-file', '-t', next_core) != b'commit\n':
            raise ValueError('expected a full CORE commit ID')
        git(repo, 'merge-base', '--is-ancestor', base, next_core)
        # No loader or script change may ride on a style package. A new
        # runtime requires an explicit compatibility review before the reset.
        if git(repo, 'diff', '--no-ext-diff', '--ignore-submodules=none', '--no-renames',
               '--name-only', '-z', base, next_core, '--', *CORE, *LOADER):
            raise ValueError('incompatible Manager3 CORE')
        candidate = style_pair(repo, next_core)
        if candidate not in (original, current):
            raise ValueError('active Manager3 styles would mask a CORE change')

        if after_core_styles is not None:
            # Keeping the overlay permits the original pair. Retiring it
            # requires proof of adoption, including the untouched sheet.
            try:
                git(repo, 'merge-base', '--is-ancestor', source, next_core)
            except subprocess.CalledProcessError as error:
                raise ValueError('stale Manager3 CORE branch') from error
            if candidate != current:
                raise ValueError('Manager3 CORE did not adopt the active styles')
            receipt, assets = package(repo, next_core, after_core_styles, styles=True)
            _reject_rollback(original, current, assets)
            return receipt


def main():
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument('action', choices=('prepare', 'verify'))
    parser.add_argument('--repository', type=Path, required=True)
    parser.add_argument('--base', required=True)
    parser.add_argument('--source', required=True)
    parser.add_argument('--output', type=Path, required=True)
    fmt = parser.add_mutually_exclusive_group()
    fmt.add_argument('--interface', action='store_true', help='use the four-asset v3/v4 format')
    fmt.add_argument('--styles', action='store_true', help='use the CSS-only v2 format')
    parser.add_argument('--current-version', help='trusted active v2 version for a transition check')
    target = parser.add_mutually_exclusive_group()
    target.add_argument('--next-styles', help='proposed successor CSS commit')
    target.add_argument('--next-core', help='proposed CORE commit')
    parser.add_argument('--after-core-styles', help='check a CSS successor based on the proposed CORE')
    args = parser.parse_args()
    if args.after_core_styles is not None and args.next_core is None:
        parser.error('--after-core-styles requires --next-core')
    action = prepare if args.action == 'prepare' else verify
    try:
        if any(v is not None for v in (args.current_version, args.next_styles, args.next_core)):
            if args.action != 'verify' or not args.styles or not args.current_version:
                parser.error('a transition requires verify --styles with --current-version')
            successor = check_transition(
                args.repository, args.base, args.source, args.current_version,
                next_styles=args.next_styles, next_core=args.next_core, after_core_styles=args.after_core_styles,
            )
        result = action(args.repository, args.base, args.source, args.output, styles=args.styles, interface=args.interface)
        if args.current_version:
            result['next_styles' if args.next_styles else 'next_core'] = args.next_styles or args.next_core
            if successor is not None:
                result['proposed_styles'] = successor
        print(json.dumps(result))
    except (ValueError, OSError, subprocess.SubprocessError):
        parser.exit(1, 'Manager3 package refused\n')


if __name__ == '__main__':
    main()
