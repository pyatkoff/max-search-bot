"""Offline continuity check for the installed APP, a compatible successor and its revert.
Only disposable Git objects and temporary registry files. No live APP or UI operations.
"""
from hashlib import sha256
import json
from pathlib import Path
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_journal as journal
import manager3_ui_package as ui
import manager3_ui_preflight as page

BASE = '5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4'
CANDIDATE = 'a983f1f258e0cd5aee1b875efa0ef24da7abcb82'
PRIOR = '6a66a4c2cb1b54d37cb259e719966fbc2c296d63'
PROFILE = 'fd6f2c23af802bee41bf74140090f9e09ba48466'
VERSION = '5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b'
FULL = '1d56767cb24820d0661bd737706352e7b251c423af9915db0e3f61f0704b604b-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b'


def main(repo, data):
    def git(*args):
        return ui.git(repo, *args).decode().strip()

    assert git('rev-parse', 'HEAD') == CANDIDATE
    assert git('rev-parse', 'HEAD^') == BASE
    assert git('rev-parse', 'HEAD^{tree}') == 'a28b4b2e7e3b6fabaa4b4244e41168ca0e964518'
    assert ui.git(data, 'rev-parse', 'HEAD', 'HEAD^', 'HEAD^^').decode().split() == [PROFILE, PRIOR, BASE]
    # The return is a fresh descendant of the proposed application.
    back = git('commit-tree', BASE+'^{tree}', '-p', CANDIDATE, '-m', 'fixture revert')
    journal.require_compatible(repo, BASE, CANDIDATE)
    journal.require_compatible(repo, CANDIDATE, back)
    assert git('rev-parse', back+'^{tree}') == git('rev-parse', BASE+'^{tree}')
    seen = {}
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp).resolve()
        app = root / 'app'
        registry = root / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.mkdir(parents=True)
        (registry / 'operation.lock').touch()
        pointer = registry / 'current'

        def install(sha):
            files = ui.read_blobs(repo, sha, ui.INTERFACE_CORE)
            for path, body in files.items():
                assert body == (ROOT / path).read_bytes()
                dest = app / path
                dest.parent.mkdir(parents=True, exist_ok=True)
                dest.write_bytes(body)

        def retain(db, sha, source):
            receipt, files = ui.package(db, sha, source, interface=True)
            version = receipt['version']
            folder = registry / version
            folder.mkdir()
            for name, body in files.items():
                (folder / name).write_bytes(body)
            manifest = json.loads(files.pop('manifest.json'))
            assert manifest['base'] == sha and len(manifest['core']) == 12
            assert manifest['assets'] == {n: sha256(v).hexdigest() for n, v in files.items()}
            assert not seen or files == seen[VERSION]
            seen[version] = files
            return version

        def verify_all():
            for old, files in seen.items():
                for name, body in files.items():
                    url = f'{page.ENDPOINT}?asset={name}&release={old}'
                    assert page._php(app, url) == body

        install(BASE)
        bundled = page._observe(app, {})
        assert retain(data, BASE, PRIOR) == VERSION
        assert retain(data, BASE, PROFILE) == FULL
        for first in (VERSION, FULL):
            pointer.symlink_to(registry / first)
            stat = pointer.lstat()
            for sha in (BASE, CANDIDATE, back):
                install(sha)
                assert page._observe(app, seen[first], first) == seen[first]
                verify_all()
                assert pointer.readlink() == registry / first
                assert pointer.lstat().st_ino == stat.st_ino and pointer.lstat().st_ctime_ns == stat.st_ctime_ns
            pointer.unlink()
            assert page._observe(app, {}) == bundled
            verify_all()

        # Rebuild from the exact profile and UI input bytes on each new APP.
        for sha in (CANDIDATE, back):
            install(sha)
            for source in (PRIOR, PROFILE):
                paths = ['manager3/manager3-inbox.css', 'manager3/manager3-inbox.mjs']
                if source == PROFILE:
                    paths.append(ui.READ_PROFILE)
                git('read-tree', sha)
                for path, body in ui.read_blobs(data, source, paths).items():
                    blob = ui.git(repo, 'hash-object', '-w', '--stdin', input=body).decode().strip()
                    git('update-index', '--add', '--cacheinfo', '100644', blob, path)
                head = git('commit-tree', git('write-tree'), '-p', sha, '-m', 'fixture source')
                version = retain(repo, sha, head)
                pointer.symlink_to(registry / version)
                assert page._observe(app, seen[version], version) == seen[version]
                pointer.unlink()
                assert page._observe(app, {}) == bundled
                verify_all()
        assert len(seen) == 6
        print('PASS two profiles x three APP revisions, unchanged pointers, six retained URL sets plus bundled')


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Assertions required')
    main(Path(sys.argv[1]).resolve(), Path(sys.argv[2]).resolve())
