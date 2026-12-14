"""Read-only evidence for the first Manager3 v3 switch or its explicit restoration."""
from dataclasses import dataclass, field
from hashlib import sha256
import json
import os
from pathlib import Path
import re

import manager3_ui_package as ui
from manager3_ui_snapshot import PreparedInterface, _identity, _locked, _same


@dataclass
class Observer:
    app: Path
    merge: str
    prepared: PreparedInterface
    action: str
    operation: str
    bodies: tuple
    publisher_digest: str | None = None
    _first: tuple | None = field(default=None, init=False)

    @property
    def expected(self):
        return self.prepared.expected

    def result(self, responses):
        """Compare four independently read responses. Never trust a reported digest alone."""
        if responses != dict(self.bodies):
            raise ValueError('different Manager3 responses')
        base, source, version = self.expected.receipt
        return {'schema': 'anytour.manager3-ui-switch.v1', 'action': self.action, 'operation': self.operation,
                'application_sha': base, 'repository_sha': self.merge, 'source': source, 'version': version,
                'assets': {name: sha256(value).hexdigest() for name, value in self.bodies}}

    def snapshot_digest(self):
        """Short-lived link between locked observations across processes."""
        if self._first is None:
            raise ValueError('missing Manager3 observation')
        receipt, observed = self._first
        data = (receipt, observed.receipt, observed.state, observed.identity)
        return sha256(json.dumps(data, separators=(',', ':')).encode()).hexdigest()

    def observe_locked(self, fd=6):
        """Call before and after the GETs on the same observer. Caller owns the existing locks."""
        base, source, version = self.expected.receipt
        root = self.app.parent / 'max-search-bot-private-logs/manager3-ui-releases'
        active = self.action == 'activate'
        names = {'operation.lock', 'receipt.json', version} | ({'current'} if active else set())

        def inspect():
            _locked(root, fd)
            if (set(os.listdir(root)) != names or set(os.listdir(root / version)) != dict(self.expected.files).keys()
                    or ui.git(self.app, 'rev-parse', 'HEAD').decode().strip() != base):
                raise ValueError('changed Manager3 installation')
            return _identity(root / 'receipt.json')

        before = inspect()
        wire = json.dumps(dict(base=base, source=source, version=version), sort_keys=True).encode()
        _same(root / 'receipt.json', wire)
        observed = self.expected.first_switch(self.app, fd)
        state = (before, observed)
        if (observed.state != ('v3' if active else 'bundled') or inspect() != before
                or (self._first is not None and self._first != state)):
            raise ValueError('changed Manager3 switch')
        self._first = state
        return self.result(dict(self.bodies))


def prepare_observer(app, merge, package, action, operation, *, prepared=None, publisher_digest=None):
    """Prepare outside the reader-critical section. Pass the original trusted package receipt."""
    app = Path(app).absolute()
    if (app.resolve(strict=True) != app or action not in ('activate', 'restore')
            or not re.fullmatch('[a-f0-9]{64}', operation) or not re.fullmatch('[a-f0-9]{40}', merge)):
        raise ValueError('invalid Manager3 operation')
    base = ui.git(app, 'rev-parse', 'HEAD').decode().strip()
    first, source, tree = ui.git(app, 'show', '-s', '--no-notes', '--format=%P %T', merge).decode().split()
    if first != base or tree != ui.git(app, 'rev-parse', source + '^{tree}').decode().strip():
        raise ValueError('different Manager3 merge')
    if prepared is None:
        prepared = PreparedInterface(app, base, source)
    if (type(prepared) is not PreparedInterface or prepared.bundled_reader is None
            or package != prepared.receipt_for(base, source)):
        raise ValueError('different Manager3 package')
    files = dict(prepared.expected.files)
    if action == 'restore':
        core = dict(prepared.expected.core)
        files = {name: core[path] for name, path in ui.INTERFACE.items()}
        files['reader.js'] = prepared.bundled_reader
    return Observer(app, merge, prepared, action, operation,
                    tuple((name, files[name]) for name in ui.INTERFACE), publisher_digest)
