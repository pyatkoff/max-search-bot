"""First Manager3 precheck on a disposable Git checkout and private lock files."""
import fcntl
from hashlib import sha256
import json
import multiprocessing
import os
import unittest

import run_manager3_deploy_prewrite_regression as fixture
import manager3_ui_package as ui
import manager3_deploy_prewrite as prewrite
import manager3_ui_switch as switch
from manager3_ui_snapshot import PreparedInterface
from manager3_ui_switch_result import prepare_observer


class Precheck(unittest.TestCase):
    git = fixture.Prewrite.git
    commit = fixture.Prewrite.commit
    merged = fixture.Prewrite.merged

    def setUp(self):
        fixture.Prewrite.setUp(self)
        fixture.Prewrite.stage(self)
        self.package = json.loads((self.registry / 'receipt.json').read_bytes())
        self.op = sha256((self.merge + '/activate').encode()).hexdigest()
        self.prepared = PreparedInterface(self.app, self.base, self.source)

    def exercise(self, mode, reads=()):
        # Numbered descriptors and mock responses exist only in a disposable child.
        child = multiprocessing.get_context('fork').Process(target=self.locked_test, args=(mode, reads))
        child.start()
        child.join(10)
        if child.is_alive():
            child.kill()
            child.join()
        self.assertEqual(child.exitcode, 0)
        self.assertEqual((self.registry / 'current').is_symlink(), mode == 'ok')
        self.assertEqual(len(list(self.private.glob('*.attempt'))), int('admitted' in reads))
        self.assertEqual(len(list(self.private.glob('*.confirmed'))), int(mode == 'ok'))
        self.assertEqual(self.writer.read_bytes(), b'original')

    def locked_test(self, mode, reads):
        def forbidden(*args, **kwargs):
            raise AssertionError('rebuilding Manager3 after precheck')

        ui.package = ui._reader = ui.read_blobs = forbidden
        observer = prepare_observer(self.app, self.merge, self.package, 'activate', self.op,
                                    prepared=self.prepared, publisher_digest='1' * 64)
        monitor = self.app.parent / 'monitor'
        locks = (monitor, self.private / 'hotel-catalogue-releases/operation.lock',
                 self.private / 'manager2-style-releases/operation.lock', self.registry / 'operation.lock')
        for fd, path in zip((9, 8, 7, 6), locks, strict=True):
            original = os.open(path, os.O_RDONLY)
            if original != fd:
                os.dup2(original, fd)
                os.close(original)
            fcntl.flock(fd, (fcntl.LOCK_SH if fd == 6 else fcntl.LOCK_EX) | fcntl.LOCK_NB)

        actual = []

        def exchange(request, response):
            actual.append(response)
            if response == 'admitted' and mode == 'revoke':
                raise ValueError('revoked')
            if response == 'observed' and mode == 'late_core':
                (self.app / ui.LOADER[0]).write_bytes(b'changed')
            return sha256(request.encode()).hexdigest()

        prewrite.exchange = switch.exchange = exchange
        if mode == 'stale_core':
            (self.app / ui.LOADER[0]).write_bytes(b'changed')
        if mode == 'stale_stage':
            (self.registry / self.package['version'] / 'reader.js').write_bytes(b'changed')
        if mode == 'stale_receipt':
            (self.registry / 'receipt.json').write_bytes(b'{}')
        if mode == 'stale_merge':
            sibling = self.git('commit-tree', self.tree, '-p', self.base, '-m', 'sibling')
            observer.merge = self.merged(self.tree, sibling)
            observer.operation = sha256((observer.merge + '/activate').encode()).hexdigest()
        if mode == 'stale_head':
            ui.git(self.app, 'update-ref', 'HEAD', self.source)
        if mode == 'ok':
            self.assertEqual(switch.activate_locked(observer, monitor, b'original'), 'v3')
        else:
            with self.assertRaises(ValueError):
                switch.activate_locked(observer, monitor, b'original')
        self.assertEqual(tuple(actual), reads)

    def test_no_build_under_any_lock(self):
        self.exercise('ok', ('observed', 'admitted'))

    def test_stale_core(self):
        self.exercise('stale_core')

    def test_stale_stage(self):
        self.exercise('stale_stage')

    def test_stale_head(self):
        self.exercise('stale_head')

    def test_stale_receipt(self):
        self.exercise('stale_receipt')

    def test_changed_merge_same_tree_at_lock(self):
        self.exercise('stale_merge')

    def test_late_core(self):
        self.exercise('late_core', ('observed',))

    def test_revoke(self):
        self.exercise('revoke', ('observed', 'admitted'))

    def test_same_bytes_different_source(self):
        sibling = self.git('commit-tree', self.tree, '-p', self.base, '-m', 'same bytes')
        merge = self.merged(self.tree, sibling)
        with self.assertRaisesRegex(ValueError, 'different Manager3 precheck'):
            prepare_observer(self.app, merge, dict(self.package, source=sibling), 'activate',
                             sha256((merge + '/activate').encode()).hexdigest(), prepared=self.prepared)

    def test_observation_only_cannot_prepare_a_switch(self):
        observed = PreparedInterface(self.app, self.base, self.source, observation_only=True)
        self.assertIsNone(observed.bundled_reader)
        for action in ('activate', 'restore'):
            op = sha256((self.merge + '/' + action).encode()).hexdigest()
            with self.assertRaisesRegex(ValueError, 'different Manager3 package'):
                prepare_observer(self.app, self.merge, self.package, action, op, prepared=observed)

    def test_changed_receipt_or_supplied_file_list(self):
        for package, prepared in ((dict(self.package, version='other'), self.prepared),
                                  (self.package, self.prepared.expected)):
            with self.assertRaisesRegex(ValueError, 'different Manager3 package'):
                prepare_observer(self.app, self.merge, package, 'activate', self.op, prepared=prepared)


if __name__ == '__main__':
    unittest.main()
