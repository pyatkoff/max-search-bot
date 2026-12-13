#!/usr/bin/env python3
"""Prepare or recheck a local Manager3 v1 package. No activation or deployment."""
import argparse
from hashlib import sha256
import json
from pathlib import Path
import re
import subprocess

SHELL = 'manager3/assets/'
FILES = ('manager3.css', 'manager3.js')
MAX_BYTES = 1 << 20


def git(repo, *args):
    return subprocess.check_output(
        ['git', '--no-replace-objects', '-C', str(repo), *args],
        stderr=subprocess.DEVNULL, timeout=30,
    )


def package(repo, base, source):
    for sha in (base, source):
        if not re.fullmatch('[0-9a-f]{40}', sha) or git(repo, 'cat-file', '-t', sha) != b'commit\n':
            raise ValueError('expected full commit ID')
    git(repo, 'merge-base', '--is-ancestor', base, source)
    # The v1 reader cannot switch inbox CSS. Even the pair of stylesheets
    # eligible for scoped PR checks needs CORE when shipped together.
    diff = git(repo, 'diff', '--no-ext-diff', '--ignore-submodules=none', '--no-renames',
               '--name-status', '-z', base, source, '--')
    if diff != b'M\0' + (SHELL + FILES[0]).encode() + b'\0':
        raise ValueError('manager3_requires_core')

    files = {}
    for name in FILES:
        path = SHELL + name
        for ref in (base, source):
            entry = git(repo, 'ls-tree', ref, '--', path)
            if not re.fullmatch(rb'100644 blob [0-9a-f]{40}\t' + re.escape(path.encode()) + rb'\n', entry):
                raise ValueError('invalid Manager3 asset mode')
        obj = source + ':' + path
        if not 0 < int(git(repo, 'cat-file', '-s', obj)) <= MAX_BYTES:
            raise ValueError('invalid Manager3 asset size')
        files[name] = git(repo, 'cat-file', 'blob', obj)
        files[name].decode('utf-8')

    # v1 requires this exact key sequence. Keep source in the separate receipt.
    manifest = {'schema': 'anytour.manager3-ui.v1', 'base': base,
                'assets': {name: sha256(data).hexdigest() for name, data in files.items()}}
    wire = json.dumps(manifest, separators=(',', ':')).encode()
    version = sha256(wire).hexdigest() + '-' + sha256(base.encode()).hexdigest()
    files['manifest.json'] = wire
    return {'base': base, 'source': source, 'version': version}, files


def prepare(repo, base, source, output):
    receipt, files = package(repo, base, source)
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


def verify(repo, base, source, output):
    receipt, files = package(repo, base, source)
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


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('prepare', 'verify'))
    parser.add_argument('--repository', type=Path, required=True)
    parser.add_argument('--base', required=True)
    parser.add_argument('--source', required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    action = prepare if args.action == 'prepare' else verify
    try:
        print(json.dumps(action(args.repository, args.base, args.source, args.output)))
    except (ValueError, OSError, subprocess.SubprocessError):
        parser.exit(1, 'Manager3 package refused\n')


if __name__ == '__main__':
    main()
