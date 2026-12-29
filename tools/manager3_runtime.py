"""Reconstruct a private Manager3 runtime from two separately verified releases.

The caller supplies trusted Git and version pins. This offline assembler has no
deployment, registry selection, login or data migration authority.
"""
import argparse
from hashlib import sha256
from io import BytesIO
import json
from pathlib import Path
import re
from zipfile import ZipFile, ZipInfo, ZIP_STORED


def assemble(repo, base, ui_source, ui_version, server_source, server_version):
    import manager3_ui_package as ui
    from manager3_server import project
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


# The host and the content are pinned independently. There are no configuration
# files, session state, test accounts, signatures or APP credentials in a kit.
HOST = ('Runtime.php', 'ReadStore.php', 'ViewerFile.php', 'Sync.php', 'Receiver.php')
CONTENT = ('manager3.css', 'manager3.js', 'reader.js', 'reader.css', 'workspace.php',
           'Manager3ReadHttp.php', 'Manager3ReadV1.php', 'Manager3ReadPortV1.php', 'runtime.json')
INVENTORY = {'reader/' + n for n in HOST if n not in ('Sync.php', 'Receiver.php')} | {
    'reader/bundle/' + n for n in CONTENT} | {
    'reader/index.php', 'writer/Sync.php', 'writer/Receiver.php', 'writer/ViewerFile.php', 'writer/Manager3ReadV1.php'}


def entry(digest):
    # A directly accessible script in the APP checkout must never be a fallback.
    return ("""<?php
declare(strict_types=1);
if (PHP_SAPI !== 'fpm-fcgi' || ini_get('open_basedir') !== __DIR__
    || ini_get('allow_url_fopen') || ini_get('display_errors') || session_status() === PHP_SESSION_ACTIVE) {
    http_response_code(503);
    exit;
}
require __DIR__.'/Runtime.php';
Manager3Runtime::servePrivate(__DIR__.'/bundle','""" + digest + """',__DIR__.'/state');
""").encode()


def pack(repo, host, *pins):
    import manager3_ui_package as ui
    if not re.fullmatch('[a-f0-9]{40}', host) or ui.git(repo, 'cat-file', '-t', host) != b'commit\n':
        raise ValueError('full private host commit required')
    digest, content = assemble(repo, *pins)
    sources = ui.read_blobs(repo, host, ['modules/manager3/' + n for n in HOST]
                            + ['services/Manager3ReadPortV1.php'])
    if sources['services/Manager3ReadPortV1.php'] != content['Manager3ReadPortV1.php']:
        raise ValueError('incompatible private host port')
    files = {'reader/bundle/' + name: data for name, data in content.items()}
    files['reader/index.php'] = entry(digest)
    files['writer/Manager3ReadV1.php'] = content['Manager3ReadV1.php']
    for name in HOST:
        data = sources['modules/manager3/' + name]
        if name not in ('Sync.php', 'Receiver.php'):
            files['reader/' + name] = data
        if name in ('Sync.php', 'Receiver.php', 'ViewerFile.php'):
            files['writer/' + name] = data
    if set(files) != INVENTORY:
        raise ValueError('incomplete private host')
    output = BytesIO()
    with ZipFile(output, 'w', compression=ZIP_STORED, allowZip64=False) as archive:
        for name, data in sorted(files.items()):
            info = ZipInfo(name)
            info.create_system = 3
            info.external_attr = 0o100400 << 16
            archive.writestr(info, data)
    wire = output.getvalue()
    return sha256(wire).hexdigest(), wire


def unpack(wire, expected, output):
    """Prepare a fresh private directory without Git, APP or a running server."""
    if len(wire) > 18 << 20 or sha256(wire).hexdigest() != expected:
        raise ValueError('private kit digest mismatch')
    with ZipFile(BytesIO(wire)) as archive:
        if archive.namelist() != sorted(INVENTORY) or archive.comment:
            raise ValueError('private kit inventory')
        files = {}
        for info in archive.infolist():
            if (info.filename != info.orig_filename or info.compress_type != ZIP_STORED
                    or info.file_size != info.compress_size or not 0 < info.file_size <= 1 << 20
                    or info.flag_bits or info.extra or info.comment or info.external_attr != 0o100400 << 16):
                raise ValueError('private kit member')
            files[info.filename] = archive.read(info)
    manifest = files['reader/bundle/runtime.json']
    parsed = json.loads(manifest)
    pins = parsed.get('files') if isinstance(parsed, dict) else None
    if (not isinstance(pins,dict) or files['reader/index.php'] != entry(sha256(manifest).hexdigest())
            or files['reader/ViewerFile.php'] != files['writer/ViewerFile.php']
            or files['reader/bundle/Manager3ReadV1.php'] != files['writer/Manager3ReadV1.php']
            or pins != {name: sha256(files['reader/bundle/' + name]).hexdigest()
                        for name in CONTENT if name != 'runtime.json'}):
        raise ValueError('private kit changed')
    if output.parent.resolve(strict=True) != output.absolute().parent:
        raise ValueError('private output parent must be canonical')
    output.mkdir(mode=0o700)
    for name in ('reader', 'writer', 'reader/bundle'):
        (output / name).mkdir(mode=0o700)
    for name, data in files.items():
        path = output / name
        with path.open('xb') as stream:
            stream.write(data)
        path.chmod(0o400)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--unpack', type=Path)
    parser.add_argument('--sha256')
    parser.add_argument('--repository', type=Path)
    parser.add_argument('--host-source')
    for key in ('base', 'ui-source', 'ui-version', 'server-source', 'server-version'):
        parser.add_argument('--' + key)
    args = parser.parse_args()
    sources = args.repository, args.base, args.ui_source, args.ui_version, args.server_source, args.server_version
    if args.unpack or args.sha256:
        if not (args.unpack and args.sha256) or any(sources) or args.host_source:
            parser.error('unpack takes only --unpack, --sha256 and --output')
        with args.unpack.open('rb') as stream:
            unpack(stream.read((18 << 20) + 1), args.sha256, args.output)
    elif not all(sources):
        parser.error('build requires a repository, base, both sources and both versions')
    elif args.host_source:
        digest, wire = pack(args.repository, args.host_source, *sources[1:])
        with args.output.open('xb') as stream:
            stream.write(wire)
        args.output.chmod(0o400)
        print(digest)
    else:
        print(prepare(args.output, *sources))
