"""Replay legacy and independent grants without opening any production paths."""
import pathlib
import sys
import unittest
from hashlib import sha256

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1] / 'tools'))
import manager3_ui_journal as journal


class Grant(unittest.TestCase):
    def setUp(self):
        self.base = 'a'*40
        self.version = 'b'*64 + '-' + sha256(self.base.encode()).hexdigest()
        self.stack = []
        self.runs = set()
        self.slot = None
        self.tip = '0'*64
        self.stamp = '2026-12-16T10:00:00Z'

    def transition(self, action, run, grant=None, owner_id=1, schema=None):
        slot = dict(comment_id=123, owner_id=owner_id, updated_at=self.stamp)
        if grant is not None:
            slot['grant_at'] = grant
        owner = dict(pr=10, slot=slot, base=self.base, source='c'*40, version=self.version, previous='bundled')
        active, target = ('bundled', self.version) if action == 'publish' else (self.version, 'bundled')
        intent = dict(operation='manager3_interface_rotation', action=action, run_id=str(run),
                      publisher_sha256=journal._hash(journal._wire(owner)), active=active, target=target,
                      installed=self.base, source=owner['source'], merge='d'*40, revoked=False,
                      review_sha256='e'*64, record_sha256='f'*64)
        sequence = len(self.runs)
        record = dict(schema=schema or 'anytour.manager3-ui-rotation.v'+('2' if grant else '1'),
                      sequence=sequence+1, parent=self.tip, owner=owner, intent=intent,
                      intent_sha256=journal._hash(journal._wire(intent)))
        data = journal._wire(record)
        self.slot, _ = journal._transition(data, sequence, self.tip, self.stack, self.slot, self.runs, [])
        self.tip = journal._hash(data)

    def test_same_app_terminal(self):
        grant = '2026-12-16T10:02:00Z'
        later = '2026-12-16T10:03:00Z'
        self.transition('publish', 1, grant)
        for bad in (grant, self.stamp, '2026-12-16T10:01:00Z', 'invalid', None):
            with self.assertRaises(ValueError):
                self.transition('restore', 2, bad)
        with self.assertRaises(ValueError):
            self.transition('restore', 1, later)
        with self.assertRaises(ValueError):
            self.transition('restore', 2, later, owner_id=3)
        with self.assertRaises(ValueError):
            self.transition('restore', 2, later, schema='anytour.manager3-ui-rotation.v1')
        self.transition('restore', 2, later)
        self.assertEqual(self.stack, [])
        self.assertEqual(self.slot['updated_at'], self.stamp)

    def test_rollback_does_not_reopen_legacy_writes(self):
        self.transition('publish', 11, '2026-12-16T10:02:00Z')
        self.transition('restore', 12, '2026-12-16T10:03:00Z')
        saved = self.tip, self.slot.copy(), self.runs.copy()
        self.stamp = '2026-12-16T10:05:00Z'
        with self.assertRaises(ValueError):
            self.transition('publish', 13)
        self.assertEqual((self.tip, self.slot, self.runs), saved)
        self.assertEqual(self.stack, [])
        self.transition('publish', 14, '2026-12-16T10:06:00Z')
        self.transition('restore', 15, '2026-12-16T10:07:00Z')
        self.assertEqual(self.runs, {'11', '12', '14', '15'})
        self.assertEqual(self.stack, [])

    def test_history(self):
        self.transition('publish', 4)
        self.stamp = '2026-12-16T10:05:00Z'
        self.transition('restore', 5, '2026-12-16T10:06:00Z')
        self.assertEqual(self.stack, [])


if __name__ == '__main__':
    unittest.main()
