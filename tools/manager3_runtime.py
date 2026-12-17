"""Reconstruct a private Manager3 runtime from two separately verified releases.

The caller supplies trusted Git and version pins. This offline assembler has no
deployment, registry selection, login or data migration authority.
"""
import argparse
from hashlib import sha256
import json
from pathlib import Path
import re

import manager3_ui_package as ui
from manager3_server import project


def assemble(repo, base, ui_source, ui_version, server_source, server_version):
    for source in (ui_source, server_source):
        if not re.fullmatch('[a-f0-9]{40}', source) or not re.fullmatch('[a-f0-9]{40}', base):
            raise ValueError('full Git commit required')
        if ui.git(repo, 'show', '-s', '--no-notes', '--format=%P', source).decode().strip() != base:
            raise ValueError('different Manager3 release base')
    interface, files = ui.package(repo, base, ui_source, interface=True)
    server, _, php = project(repo, base, server_source)
    if interface['version'] != ui_version or server['version'] != server_version:
        raise ValueError('different Manager3 version')
    view = json.loads(files.pop('manifest.json'))
    php.pop('manifest.json')
    host = ui.read_blobs(repo, base, ('manager3/workspace.php', 'services/Manager3ReadPortV1.php'))
    payload = {**files, **php, **{Path(k).name: v for k, v in host.items()}}
    if set(payload) != {'manager3.css', 'manager3.js', 'reader.js', 'reader.css', 'workspace.php',
                        'Manager3ReadHttp.php', 'Manager3ReadV1.php', 'Manager3ReadPortV1.php'}:
        raise ValueError('unexpected runtime inventory')
    manifest = dict(schema='anytour.manager3-runtime.v1', base=base, ui=ui_version, server=server_version,
                    profile=view.get('read', {}).get('transcript', 'conditional'),
                    files={k: sha256(v).hexdigest() for k, v in sorted(payload.items())})
    wire = json.dumps(manifest, separators=(',', ':')).encode()
    return sha256(wire).hexdigest(), {**payload, 'runtime.json': wire}


def prepare(output, *pins):
    digest, files = assemble(*pins)
    output.mkdir(mode=0o700)
    for name, data in files.items():
        path = output / name
        with path.open('xb') as stream:
            stream.write(data)
        path.chmod(0o400)
    return digest


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repository', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    for key in ('base', 'ui-source', 'ui-version', 'server-source', 'server-version'):
        parser.add_argument('--' + key, required=True)
    args = parser.parse_args()
    print(prepare(args.output, args.repository, args.base, args.ui_source, args.ui_version,
                  args.server_source, args.server_version))
