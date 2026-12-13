#!/usr/bin/env python3
"""Rehearse bundled → v2/v3 → bundled on a disposable Linux fixture. No release authority."""
import argparse
import fcntl
from hashlib import sha256
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import subprocess
import tempfile

import manager3_ui_package as ui
from manager3_ui_snapshot import ExpectedStyles

# Run this tool from a trusted checkout. Never execute PHP supplied only by the input repository.
ROOT = Path(__file__).resolve().parents[1]
ENDPOINT = '/manager3/assets/release.php'
PREVIEW_CONTEXT = r"""
final class ManagerHttp {
    public static function managerId(): int { return 7; }
    public static function manager(): array {
        return ['id'=>7, 'is_active'=>1, 'projects'=>[['project_key'=>'anytour']]];
    }
    public static function isAdmin(array $manager): bool { return true; }
}
final class ProjectAccessService { public static function initializeReadOnly(): void {} }
require 'services/Manager3PreviewAccess.php';
"""
REQUEST = r"""
$_SERVER['REQUEST_METHOD'] = 'GET';
http_response_code(200);
register_shutdown_function(static function() {
    if (http_response_code() !== 200) exit(1);
});
if (isset($argv[1])) {
    parse_str(parse_url($argv[1], PHP_URL_QUERY), $_GET);
    require 'manager3/assets/release.php';
} else {
""" + PREVIEW_CONTEXT + r"""
    Manager3PreviewAccess::serve(getcwd());
}
"""


def _php(app, url=None):
    command = ['php', '-n', '-d', 'allow_url_fopen=0', '-d', f'open_basedir={app.parent}', '-r', REQUEST]
    if url is not None:
        command.append(url)
    return subprocess.check_output(command, cwd=app, env={'PATH': os.environ['PATH']}, timeout=10)


class _Page(HTMLParser):
    def __init__(self):
        super().__init__()
        self.styles = []
        self.scripts = []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'link' and attrs.get('rel') == 'stylesheet':
            self.styles.append(attrs.get('href'))
        if tag == 'script':
            self.scripts.append(attrs.get('src'))


def _observe(app, styles, version=None):
    page = _Page()
    page.feed(_php(app).decode())
    page.close()
    if len(page.styles) != 2 or len(page.scripts) != 2:
        raise ValueError('incomplete Manager3 asset links')
    bodies = {}
    names = (*ui.STYLES, 'manager3.js', 'reader.js')
    for name, url in zip(names, page.styles + page.scripts, strict=True):
        if not url or not url.startswith(f'{ENDPOINT}?asset={name}&release='):
            raise ValueError('unexpected Manager3 asset link')
        data = _php(app, url)
        release = 'bundled&sha=' + sha256(data).hexdigest()
        if name in styles:
            if data != styles[name]:
                raise ValueError('unexpected Manager3 style bytes' if name in ui.STYLES else 'unexpected Manager3 script bytes')
            if version is not None:
                release = version
        if not data or url != f'{ENDPOINT}?asset={name}&release={release}':
            raise ValueError('unexpected Manager3 release')
        bodies[name] = data
    return bodies


def preflight(repo, base, source, *, interface=False):
    state = 'v3' if interface else 'v2'
    bundled = ExpectedStyles.prepare(repo, base, active=None)
    installed = dict(bundled.core)
    for path in (*ui.LOADER, 'manager3/workspace.php'):
        if installed[path] != (ROOT / path).read_bytes():
            raise ValueError('unreviewed Manager3 PHP')
    original = {name: installed[path] for name, path in ui.STYLES.items()}
    with tempfile.TemporaryDirectory() as tmp:
        top = Path(tmp).resolve()
        app, build = top / 'app', top / 'build'
        for path, data in installed.items():
            dest = app / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(data)

        ui.prepare(repo, base, source, build, styles=not interface, interface=interface)
        receipt = ui.verify(repo, base, source, build, styles=not interface, interface=interface)
        version = receipt['version']
        active = ExpectedStyles.prepare(repo, base, active=(base, source, version), interface=interface)
        registry = top / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.mkdir(parents=True)
        current = registry / 'current'
        with (registry / 'operation.lock').open('xb') as lock:
            fd = lock.fileno()
            # A fresh CLI reader takes its own shared lock. Only run it outside the writer section.
            fcntl.flock(fd, fcntl.LOCK_EX)
            bundled.verify_locked(app, fd)
            (build / version).rename(registry / version)
            staged = active.first_switch(app, fd)
            if staged.state != 'bundled':
                raise ValueError('unexpected Manager3 first switch')
            fcntl.flock(fd, fcntl.LOCK_UN)
            before = _observe(app, original)
            if before['manager3.js'] != installed[ui.SHELL_FILES['manager3.js']]:
                raise ValueError('unexpected bundled Manager3 script')

            fcntl.flock(fd, fcntl.LOCK_EX)
            active.recheck_first_switch(app, fd, staged)
            current.symlink_to(registry / version)
            switched = active.first_switch(app, fd)
            if switched.state != state:
                raise ValueError('missing Manager3 first switch')
            fcntl.flock(fd, fcntl.LOCK_UN)
            overlay = _observe(app, dict(active.files), version)
            if not interface and any(before[name] != overlay[name] for name in ('manager3.js', 'reader.js')):
                raise ValueError('changed Manager3 scripts')

            fcntl.flock(fd, fcntl.LOCK_EX)
            active.recheck_first_switch(app, fd, switched)
            current.unlink()
            bundled.verify_locked(app, fd)
            fcntl.flock(fd, fcntl.LOCK_UN)
            restored = _observe(app, original)
            if restored != before:
                raise ValueError('incomplete Manager3 rollback')
            if interface:
                # A page already delivered before rollback must still load one complete version.
                retained = {name: _php(app, f'{ENDPOINT}?asset={name}&release={version}') for name in overlay}
                if retained != overlay:
                    raise ValueError('lost Manager3 version after rollback')
            fcntl.flock(fd, fcntl.LOCK_EX)
            bundled.verify_locked(app, fd)

        def digests(files):
            return {name: sha256(data).hexdigest() for name, data in files.items()}

        return {'fixture': receipt, 'installed_files': digests(installed), 'before': digests(before),
                state: digests(overlay), 'restored': digests(restored),
                **({'retained': digests(retained)} if interface else {})}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument('--repository', type=Path, required=True)
    parser.add_argument('--base', required=True)
    parser.add_argument('--source', required=True)
    parser.add_argument('--interface', action='store_true')
    args = parser.parse_args()
    os.environ.update(GIT_ALLOW_PROTOCOL='', GIT_NO_LAZY_FETCH='1')
    try:
        print(json.dumps(preflight(args.repository, args.base, args.source, interface=args.interface)))
    except (ValueError, OSError, subprocess.SubprocessError):
        parser.exit(1, 'Manager3 offline preflight refused\n')
