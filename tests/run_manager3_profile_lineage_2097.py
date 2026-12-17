"""Isolated history check. No release grant, checkout switch or external I/O."""
import json
import os
from pathlib import Path
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import manager3_ui_package as ui
import manager3_ui_preflight as page
from manager3_build_source import observe_source
from manager3_ui_journal import require_compatible
from manager3_ui_pair import _lineage

APP = '9e48bd98ab02d90254e7eda15c5d337016fc5052'
REVIEW = '9b597a6de96585edc18dba4c1315b0bb1563b2c3'
PRIOR = '468e3dbf621a0b8af781c129f8432ff9ab9fda04'
ACTIVE = '6a66a4c2cb1b54d37cb259e719966fbc2c296d63'
ORIGIN = '5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4'
VERSION = '5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b'
PATHS = ('manager3/manager3-inbox.css', 'manager3/manager3-inbox.mjs', ui.READ_PROFILE)


def run(repo, prior, active):
    def git(*args):
        return ui.git(repo, *args).decode().strip()

    def fixture(tree, *parents):
        edges = [arg for parent in parents for arg in ('-p', parent)]
        return git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                   'commit-tree', tree, *edges, '-m', 'disposable history only')

    assert git('rev-parse', 'HEAD', 'HEAD^', 'HEAD^2').split() == [REVIEW, APP, 'e69314159966c211f36450fca97f5eff84dd4dc2']
    assert git('rev-parse', 'HEAD^{tree}') == '790ff0109142fca35747f570afa16ff09d412fd1'
    assert git('diff', '--name-only', APP, REVIEW) == 'tests/run_manager3_build_source.py'
    assert ui.git(prior, 'rev-parse', 'HEAD', 'HEAD^').decode().split() == [PRIOR, APP]
    assert ui.git(active, 'rev-parse', 'HEAD', 'HEAD^').decode().split() == [ACTIVE, ORIGIN]
    original, files = ui.package(active, ORIGIN, ACTIVE, interface=True)
    assert original['version'] == VERSION
    manifest = json.loads(files.pop('manifest.json'))
    assert 'read' not in manifest and len(manifest['core']) == 12 and len(files) == 4
    # The previous UI commit is read directly from a separate pinned local Git database.
    os.environ['GIT_ALTERNATE_OBJECT_DIRECTORIES'] = str(prior / '.git/objects')
    assert git('merge-base', REVIEW, PRIOR) == APP
    assert git('diff', '--name-only', APP, PRIOR).splitlines() == sorted(PATHS)
    rollback = fixture(APP+'^{tree}', REVIEW)
    require_compatible(repo, APP, REVIEW)
    require_compatible(repo, REVIEW, rollback)
    for base in (REVIEW, rollback):
        # Build the clean projection and two intentionally invalid graphs.
        # None of the simulated commits is assigned to a branch or published.
        git('read-tree', base)
        for path in PATHS:
            git('update-index', '--cacheinfo', '100644', git('rev-parse', PRIOR+':'+path), path)
        tree = git('write-tree')
        clean = fixture(tree, base)
        proof = observe_source(repo, base, clean, clean)
        assert proof['changed'] == sorted(PATHS) and proof['kind'] == 'css+js+read'
        _lineage(repo, base, clean, proof['changed'])
        before = json.loads(proof['read_manifest'])
        assert before['core'] == manifest['core'] and before['assets'] == manifest['assets']
        assert before['read'] == {'schema': 'anytour.manager3-read.v1', 'transcript': 'full'}
        assert proof['version'] != VERSION
        for parents in ((base, PRIOR), (PRIOR, base)):
            # A revert intentionally returns to APP's original tree. In that case
            # the side edge is empty, so it is a positive control, not a refusal.
            mixed = fixture(tree, *parents)
            assert git('rev-parse', mixed+'^{tree}') == git('rev-parse', clean+'^{tree}')
            other = observe_source(repo, base, mixed, mixed)
            assert other['version'] == proof['version'] and other['assets'] == proof['assets']
            assert other['review_sha256'] != proof['review_sha256']
            if base == rollback:
                assert not git('diff', '--name-only', PRIOR, mixed)
                _lineage(repo, base, mixed, other['changed'])
                continue
            assert git('diff', '--name-only', PRIOR, mixed) == 'tests/run_manager3_build_source.py'
            try:
                _lineage(repo, base, mixed, other['changed'])
            except ValueError as exc:
                assert str(exc) == 'unverified Manager3 scope', str(exc)
            else:
                raise AssertionError('APP test leaked into UI lineage')
        git('read-tree', REVIEW)
    assert git('status', '--porcelain') == ''
    print('PASS equal packages on reviewed APP, two out-of-scope histories rejected and two clean controls after revert')
    with tempfile.TemporaryDirectory() as work:
        root = Path(work).resolve()
        app = root / 'app'
        registry = root / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        registry.mkdir(parents=True)
        (registry / 'operation.lock').touch()
        ui.prepare(active, ORIGIN, ACTIVE, root / 'package', interface=True)
        (root / 'package' / VERSION).rename(registry / VERSION)
        pointer = registry / 'current'
        pointer.symlink_to(registry / VERSION)
        stamp = pointer.lstat()
        for base in (APP, REVIEW, rollback):
            for path, data in ui.read_blobs(repo, base, ui.INTERFACE_CORE).items():
                target = app / path
                target.parent.mkdir(exist_ok=True, parents=True)
                target.write_bytes(data)
            assert page._observe(app, files, VERSION) == files
            assert pointer.readlink() == registry / VERSION
            assert (stamp.st_ino, stamp.st_ctime_ns) == (pointer.lstat().st_ino, pointer.lstat().st_ctime_ns)
        print('PASS four original PHP URLs and unchanged symlink on APP, #2097 review tree and simulated revert')


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Assertions required')
    run(*(Path(arg).resolve() for arg in sys.argv[1:]))
