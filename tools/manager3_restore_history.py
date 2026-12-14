"""Offline transfer of the Git objects needed by Manager3 checkSource."""
from hashlib import sha256
from io import BytesIO
import json
import os
from pathlib import Path
import re
import subprocess
import sys

from manager3_ui_package import INTERFACE, INTERFACE_CORE, git

LIMIT = 16 << 20
MAX_COMMITS = 1024
HEADER = re.compile(rb'([a-f0-9]{40}) (commit|tree|blob) ([1-9][0-9]{0,7})\n')


def require(condition):
    if not condition:
        raise ValueError('invalid restore history')


def collect(repo, base, source, merge):
    # Keep the whole source graph down to the pinned base. Never infer
    # ancestry from depth, merge parents alone or the sender's object count.
    git(repo, 'merge-base', '--is-ancestor', base, source)
    graph = git(repo, 'rev-list', '--boundary', '--max-count=' + str(MAX_COMMITS + 1),
                base + '..' + source).decode('ascii').splitlines()
    require(1 < len(graph) <= MAX_COMMITS + 1 and graph[-1] == '-' + base
            and all(re.fullmatch('[a-f0-9]{40}', oid) for oid in graph[:-1]))
    tree = git(repo, 'rev-parse', source + '^{tree}').decode().strip()
    require(git(repo, 'show', '-s', '--no-notes', '--format=%P %T', merge).decode().strip()
            == ' '.join((base, source, tree)))
    ids = {base, merge, *graph[:-1]}
    for ref, paths in ((base, INTERFACE_CORE), (source, INTERFACE.values())):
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
    return wire, len(graph) - 1, len(ids)


def receive(repo, base, source, merge):
    wire = sys.stdin.buffer.read(LIMIT + 1)
    require(0 < len(wire) <= LIMIT)
    repo.mkdir(mode=0o700)
    git(repo, 'init', '-q', '--bare', '--template=')
    stream = BytesIO(wire)
    previous = b''
    count = 0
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
    # Only this trusted boundary may stop the graph walk.
    (repo / 'shallow').write_text(base + '\n')
    rebuilt, commits, objects = collect(repo, base, source, merge)
    require(rebuilt == wire)
    return dict(base=base, source=source, merge=merge, commits=commits, objects=objects,
                bytes=len(wire), sha256=sha256(wire).hexdigest())


if __name__ == '__main__':
    try:
        mode, path, *pins = sys.argv[1:]
        os.umask(0o077)
        require(len(set(pins)) == len(pins) == 3 and all(re.fullmatch('[a-f0-9]{40}', v) for v in pins))
        if mode == 'export':
            sys.stdout.buffer.write(collect(Path(path), *pins)[0])
        else:
            require(mode == 'receive')
            print(json.dumps(receive(Path(path), *pins)))
    except (OSError, ValueError, subprocess.SubprocessError):
        sys.exit('invalid restore history')
