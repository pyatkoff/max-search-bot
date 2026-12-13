"""Read-only checks for one v3 successor and its exact predecessor on the same CORE.

The caller supplies trusted receipts and the existing exclusive lock. There is
no activation, persistence of decisions or release authority in this module.
"""
from dataclasses import dataclass
import json
import subprocess

import manager3_ui_package as ui
from manager3_ui_snapshot import ExpectedStyles, FirstSwitch, _identity, _same

Receipt = tuple[str, str, str]


@dataclass(frozen=True)
class Change:
    action: str
    current: Receipt
    target: Receipt

    @classmethod
    def from_receipts(cls, action, current, target):
        # Exact output of ui.prepare. Deserializing alone accepts shadowed keys.
        def parse(raw):
            if type(raw) is not bytes or not 0 < len(raw) <= 512:
                raise ValueError('invalid Manager3 receipt')
            record = json.loads(raw)
            if (not isinstance(record, dict) or set(record) != {'base', 'source', 'version'}
                    or not all(isinstance(value, str) for value in record.values())
                    or json.dumps(record, sort_keys=True).encode() != raw):
                raise ValueError('invalid Manager3 receipt')
            return record['base'], record['source'], record['version']

        return cls(action, parse(current), parse(target))


@dataclass(frozen=True)
class Observation:
    change: Change
    current: FirstSwitch
    staged: tuple


@dataclass(frozen=True)
class PreparedSuccessor:
    previous: ExpectedStyles
    successor: ExpectedStyles

    @classmethod
    def prepare(cls, repo, installed, previous, successor):
        """Resolve immutable Git objects and rebuild both packages before locking."""
        for receipt in (previous, successor):
            if type(receipt) is not tuple or len(receipt) != 3 or receipt[0] != installed:
                raise ValueError('expected two v3 receipts for the installed base')
        old = ExpectedStyles.prepare(repo, installed, active=previous, interface=True)
        new = ExpectedStyles.prepare(repo, installed, active=successor, interface=True)
        if previous[2] == successor[2]:
            raise ValueError('unchanged Manager3 interface')
        try:
            ui.git(repo, 'merge-base', '--is-ancestor', previous[1], successor[1])
        except subprocess.CalledProcessError as error:
            raise ValueError('stale Manager3 interface branch') from error

        # Check the editable module and its served bundle independently.
        # Import normalization can hide a source change in the resulting JS.
        paths = tuple(ui.INTERFACE.values())
        baseline = dict(old.core)
        current = ui.read_blobs(repo, previous[1], paths)
        proposed = ui.read_blobs(repo, successor[1], paths)
        for path in paths:
            if current[path] != baseline[path] and proposed[path] == baseline[path]:
                raise ValueError('implicit Manager3 interface rollback')
        bundled = ui._reader(baseline, baseline[ui.INTERFACE['reader.js']])
        if dict(old.files)['reader.js'] != bundled and dict(new.files)['reader.js'] == bundled:
            raise ValueError('implicit Manager3 reader rollback')
        return cls(old, new)

    def observe_locked(self, app, fd, *, action):
        """Bind a direction to both staged packages and the exact active pointer."""
        if action == 'advance':
            current, target = self.previous, self.successor
        elif action == 'restore':
            current, target = self.successor, self.previous
        else:
            raise ValueError('unknown Manager3 operation')
        now = current.first_switch(app, fd)
        if now.state != 'v3':
            raise ValueError('expected active Manager3 v3')
        directory = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases' / target.receipt[2]
        if directory.resolve(strict=True) != directory:
            raise ValueError('invalid staged Manager3 directory')
        members = [(directory / name, data) for name, data in target.files]

        def identity():
            return (_identity(directory), *(_identity(path) for path, _ in members))

        staged = identity()
        for path, data in members:
            _same(path, data)
        current.recheck_first_switch(app, fd, now)
        if identity() != staged:
            raise ValueError('changed staged Manager3 package')
        return Observation(Change(action, current.receipt, target.receipt), now, staged)

    def recheck_locked(self, app, fd, observed, read_change):
        """Read the exact current decision afresh. Any exception or mismatch stops the trial."""
        fresh = read_change()
        if type(fresh) is not Change or fresh != observed.change:
            raise ValueError('revoked or superseded Manager3 change')
        if self.observe_locked(app, fd, action=fresh.action) != observed:
            raise ValueError('stale Manager3 change')
        return fresh.target
