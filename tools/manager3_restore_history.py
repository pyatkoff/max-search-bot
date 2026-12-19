"""Private pre-merge UI package and Git history for Manager3 checkSource."""
from hashlib import sha256
from io import BytesIO
import json
import os
from pathlib import Path
import re
import subprocess
import sys

from manager3_ui_package import (
    INTERFACE, INTERFACE_CORE, INTERFACE_INPUTS, READ_PROFILE, _reader, git, prepare, read_blobs,
)

LIMIT = 16 << 20
MAX_COMMITS = 1024
HEADER = re.compile(rb'([a-f0-9]{40}) (commit|tree|blob) ([1-9][0-9]{0,7})\n')


def require(condition):
    if not condition:
        raise ValueError('invalid restore history')


def base_layers(repo, base, *, targets=None, present=None):
    # A side branch can join an older ancestor of base. Include complete
    # parent layers until every such intersection is proved from base.
    # On intake derive the frontier from verified objects, never a sender
    # supplied list of shallow commits. No source-only node can stop a walk.
    layer = seen = {base}
    while layer and (targets is None or not targets <= seen):
        rows = git(repo, 'rev-list', '--no-walk', '--parents', *sorted(layer)).decode().splitlines()
        require({row.split()[0] for row in rows} == layer)
        parents = {oid for row in rows for oid in row.split()[1:]} - seen
        if present is not None and not parents <= present:
            break
        seen = seen | parents
        require(len(seen) <= MAX_COMMITS)
        layer = parents
    require(targets is None or targets <= seen)
    return seen, layer


def collect(repo, base, source, *, server=False):
    # Keep the whole source graph down to the pinned base. Never infer
    # ancestry from depth, merge parents alone or the sender's object count.
    git(repo, 'merge-base', '--is-ancestor', base, source)
    graph = git(repo, 'rev-list', '--boundary', '--parents', '--max-count=' + str(MAX_COMMITS + 1),
                base + '..' + source).decode('ascii').splitlines()
    rows = [line.split() for line in graph if not line.startswith('-')]
    boundaries = {line.split()[0][1:] for line in graph if line.startswith('-')}
    commits = {row[0] for row in rows}
    require(base in boundaries and source in commits and 0 < len(rows) <= MAX_COMMITS
            and all(len(row) > 1 and set(row[1:]) <= commits | boundaries for row in rows))
    ancestors, _ = base_layers(repo, base, targets=boundaries)
    require(not commits & ancestors and len(commits) + len(ancestors) <= MAX_COMMITS + 1)
    ids = commits | ancestors
    if server:
        from manager3_ui_journal import SERVER_CORE
        inputs = ((base, SERVER_CORE), (source, SERVER_CORE))
    else:
        inputs = ((base, INTERFACE_CORE), (source, INTERFACE_INPUTS))
    for ref, paths in inputs:
        # Include both blobs when present. The receiver replays the exact
        # conditional -> full transition from Git, never a supplied flag.
        if not server:
            paths = (*paths, READ_PROFILE)
        ids.add(git(repo, 'rev-parse', ref + '^{tree}').decode().strip())
        # Include ancestor trees, but no blobs outside the package verifier's
        # allowlist. A changed unrelated subtree will fail the full Git diff.
        rows = git(repo, 'ls-tree', '-r', '-t', '-z', ref, '--', *paths)
        for row in rows.rstrip(b'\0').split(b'\0'):
            meta, name = row.split(b'\t', 1)
            mode, kind, oid = meta.decode('ascii').split()
            require((kind == 'tree' and mode == '040000') or
                    (kind == 'blob' and mode == '100644' and name.decode() in paths))
            ids.add(oid)
    request = ''.join(oid + '\n' for oid in sorted(ids)).encode('ascii')
    headers = git(repo, 'cat-file', '--batch-check', input=request).splitlines(keepends=True)
    require(len(headers) == len(ids) and all(HEADER.fullmatch(h) for h in headers))
    size = sum(len(h) + int(h.split()[2]) + 1 for h in headers)
    require(size <= LIMIT)
    wire = git(repo, 'cat-file', '--batch', input=request)
    require(len(wire) == size)
    return wire, len(commits), len(ids), len(boundaries), len(ancestors)


def build(repo, base, source, output):
    # Fixed order, no sender-provided paths or archive extraction. The receiver
    # runs the same trusted builder and compares every byte, including receipt.
    receipt = prepare(repo, base, source, output, interface=True)
    directory = output / receipt['version']
    members = [output / 'receipt.json', directory / 'manifest.json', *(directory / key for key in INTERFACE)]
    packet = bytearray()
    for member in members:
        data = member.read_bytes()
        packet.extend(len(data).to_bytes(4, 'big'))
        packet.extend(data)
    return bytes(packet), receipt


def send(repo, base, source, output):
    history = collect(repo, base, source)[0]
    package, _ = build(repo, base, source, output)
    require(4 + len(package) + len(history) <= LIMIT)
    return len(package).to_bytes(4, 'big') + package + history


def bundled_digests(repo, base):
    # Rebuild the old reader with all five modules from the old CORE. Never
    # infer rollback bytes from the candidate or its supplied manifest.
    core = read_blobs(repo, base, INTERFACE_CORE)
    bundled = {name: core[path] for name, path in INTERFACE.items()}
    bundled['reader.js'] = _reader(core, core)
    return {name: sha256(data).hexdigest() for name, data in bundled.items()}


def receive(repo, base, source, merge, checkout, *, packet=None, server=False):
    if packet is None:
        packet = sys.stdin.buffer.read(LIMIT + 1)
    end = 4 + int.from_bytes(packet[:4], 'big')
    require(4 < end < len(packet) <= LIMIT)
    package, wire = packet[4:end], packet[end:]
    repo.mkdir(mode=0o700)
    git(repo, 'init', '-q', '--bare', '--template=')
    stream = BytesIO(wire)
    previous = b''
    count = 0
    present = set()
    while stream.tell() < len(wire):
        header = HEADER.fullmatch(stream.readline(80))
        require(header and header[1] > previous)
        previous = header[1]
        count += 1
        require(count <= MAX_COMMITS + 64)
        body = stream.read(int(header[3]))
        require(len(body) == int(header[3]) and stream.read(1) == b'\n')
        require(git(repo, 'hash-object', '-w', '-t', header[2].decode(), '--stdin',
                    input=body) == header[1] + b'\n')
        if header[2] == b'commit':
            present.add(header[1].decode())
    require({base, source} <= present and merge not in present)
    _, frontier = base_layers(repo, base, present=present)
    if frontier:
        (repo / 'shallow').write_text(''.join(oid + '\n' for oid in sorted(frontier)))
    rebuilt, commits, objects, boundaries, ancestors = collect(repo, base, source, server=server)
    require(rebuilt == wire)

    # The merge does not exist when the UI is built. Take only that object
    # from the pinned depth-one checkout, then verify its actual parents in
    # our private repository (the shallow checkout conceals them).
    size = int(git(checkout, 'cat-file', '-s', merge))
    require(0 < size <= LIMIT - len(packet))
    body = git(checkout, 'cat-file', 'commit', merge)
    require(len(body) == size and git(repo, 'hash-object', '-w', '-t', 'commit', '--stdin',
                                     input=body) == merge.encode() + b'\n')
    tree = git(repo, 'rev-parse', source + '^{tree}').decode().strip()
    require(git(repo, 'show', '-s', '--no-notes', '--format=%P %T', merge).decode().strip()
            == ' '.join((base, source, tree)))
    if server:
        from manager3_server import project
        pin, expected, files = project(repo, base, source, wire)
        require(packet == expected)
        directory = repo.parent / 'package' / pin['version']
        directory.mkdir(mode=0o700, parents=True)
        for name, data in files.items():
            dest = directory / name
            with dest.open('xb') as stream:
                stream.write(data)
                os.fchmod(stream.fileno(), 0o400)
        return dict(pin, merge=merge)
    expected, receipt = build(repo, base, source, repo.parent / 'package')
    require(package == expected)
    directory = repo.parent / 'package' / receipt['version']
    assets = {name: sha256((directory / name).read_bytes()).hexdigest() for name in INTERFACE}
    return dict(base=base, source=source, merge=merge, commits=commits, objects=objects,
                assets=assets, bundled=bundled_digests(repo, base),
                boundaries=boundaries, base_commits=ancestors, bytes=len(wire), sha256=sha256(wire).hexdigest(),
                version=receipt['version'], package_bytes=len(package), package_sha256=sha256(package).hexdigest(),
                transfer_bytes=len(packet), transfer_sha256=sha256(packet).hexdigest())


if __name__ == '__main__':
    try:
        mode, path, extra, *pins = sys.argv[1:]
        os.umask(0o077)
        require(len(set(pins)) == len(pins) and all(re.fullmatch('[a-f0-9]{40}', v) for v in pins))
        if mode == 'prepare':
            require(len(pins) == 2)
            sys.stdout.buffer.write(send(Path(path), *pins, Path(extra)))
        else:
            require(mode == 'receive' and len(pins) == 3)
            print(json.dumps(receive(Path(path), *pins, Path(extra))))
    except (OSError, ValueError, subprocess.SubprocessError):
        sys.exit('invalid restore history')
