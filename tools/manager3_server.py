"""A separate PHP release from one reviewed server commit. No UI package or PR code execution."""
from hashlib import sha256
import json
from pathlib import Path
import subprocess
import tempfile

from manager3_build_source import _changed, _digest, ReceivedSwitch, READ_API
from manager3_restore_history import collect, LIMIT, receive, require
from manager3_ui_journal import SERVER_CORE, SERVER_FILES
from manager3_ui_package import git, read_blobs, INTERFACE_CORE, read_profile_base
from manager3_ui_snapshot import ExpectedStyles


def hashes(files):
    return {name: sha256(data).hexdigest() for name, data in files.items()}


def project(repo, base, source, history=None):
    """Both ends reconstruct the manifest from the exact same Git objects."""
    require(git(repo, 'show', '-s', '--no-notes', '--format=%P', source).decode().strip() == base)
    paths = ['services/' + name for name in SERVER_FILES]
    changed = sorted(_changed(repo, base, source, paths))
    require(changed)
    core = read_blobs(repo, base, SERVER_CORE)
    files = {Path(path).name: data for path, data in read_blobs(repo, source, paths).items()}
    old = {Path(path).name: core[path] for path in paths}
    require(all(data.startswith(b'<?php\ndeclare(strict_types=1);') for data in files.values()))
    assets, bundled = hashes(files), hashes(old)
    manifest = dict(schema='anytour.manager3-server.v1', base=base, core=hashes(core), assets=assets)
    wire = json.dumps(manifest, separators=(',', ':')).encode()
    version = sha256(wire).hexdigest() + '-' + sha256(base.encode()).hexdigest()
    if history is None:
        history = collect(repo, base, source, server=True)[0]
    packet = len(wire).to_bytes(4, 'big') + wire + history
    require(len(packet) <= LIMIT)
    review = dict(schema='anytour.manager3-reviewed-server.v1', base=base, source=source,
                  version=version, reviewed=source, assets=assets, bundled=bundled,
                  transfer_sha256=sha256(packet).hexdigest())
    return dict(review, changed=changed, review_sha256=_digest(review),
                server_manifest=wire.decode()), packet, {'manifest.json': wire, **files}


def prepare(repo, publisher, rehearse):
    base, source, merge = [publisher[k] for k in ('base', 'source', 'merge')]
    require('grant_at' in publisher['slot'] and publisher['branch'].startswith('server/m3-')
            and publisher['action'] in ('publish', 'restore', 'retire'))
    pin, packet, files = project(repo, base, source)
    require(pin['version'] == publisher['version'])
    if rehearse:
        # Lint with no php.ini or PHP execution. Never load PR files on the issuer.
        with tempfile.TemporaryDirectory() as work:
            rebuilt = receive(Path(work) / 'repo', base, source, merge, repo, packet=packet, server=True)
            require(rebuilt == dict(pin, merge=merge))
            for name in SERVER_FILES:
                for data in (files[name], git(repo, 'cat-file', 'blob', base + ':services/' + name)):
                    subprocess.run(['php', '-n', '-l'], input=data, timeout=10, check=True,
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    return dict(pin, merge=merge)


def switch(app, repo, pin, publisher, record):
    base, source = pin['base'], pin['source']
    require(prepare(repo, publisher, False) == pin)
    _, _, files = project(repo, base, source)
    core = read_blobs(app, base, (*INTERFACE_CORE, *READ_API))
    require(all(core[k] == data for k, data in read_blobs(repo, base, SERVER_CORE).items()))
    core.update(read_profile_base(app, base))
    expected = ExpectedStyles(base, (base, source, pin['version']), tuple(files.items()), tuple(core.items()))
    return ReceivedSwitch(expected, publisher['record_sha256'], pin['review_sha256'], pin['merge'], lambda: record)
