"""Read-only Linux rehearsal for retaining a trusted active Manager3 v3 across a CORE update.

Prepare outside the writer section. Under the existing exclusive lock pass a fresh
trusted input reader. Only successful return is a match. This grants no authority
and cannot replace the publisher's own admission, revocation or checkout lock.
"""
from dataclasses import dataclass
import os
from pathlib import Path
import re

import manager3_ui_package as ui
from manager3_ui_snapshot import ExpectedStyles, _identity, _locked

# Conservative boundary pending review of indirect dependencies. Compare config
# only between committed trees. Never inspect the local runtime configuration.
CONTRACTS = ('manager', 'manager3', 'services', 'migrations', 'ai', 'tools/manager3_ui_package.py')
DIFF = ('diff', '--no-ext-diff', '--no-textconv', '--ignore-submodules=none', '--no-renames', '--name-only', '-z')


@dataclass(frozen=True)
class CoreInputs:
    installed: str
    candidate: str
    active: tuple[str, str, str]  # trusted base, source, version


def _checkout(app, installed):
    if ui.git(app, 'rev-parse', '--show-toplevel', 'HEAD') != os.fsencode(app) + b'\n' + installed.encode() + b'\n':
        raise ValueError('changed Manager3 checkout')
    # Include untracked inputs and reject hidden index entries such as skip-worktree.
    files = ui.git(app, 'ls-files', '-v', '--cached', '--others', '-z', '--', *CONTRACTS)
    if (not files.endswith(b'\0') or any(not e.startswith(b'H ') for e in files[:-1].split(b'\0'))
            or ui.git(app, *DIFF, '--cached', installed, '--', *CONTRACTS)
            or ui.git(app, *DIFF, installed, '--', *CONTRACTS)):
        raise ValueError('dirty Manager3 checkout')


def _registry(app, snapshot):
    root = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
    version = root / snapshot.receipt[2]
    if root.resolve(strict=True) != root or version.resolve(strict=True) != version:
        raise ValueError('invalid Manager3 registry')
    names = os.listdir(root)
    if 'pending.json' in names or 'current' not in names or os.readlink(root / 'current') != str(version):
        raise ValueError('unexpected Manager3 operation or pointer')
    paths = [root, root / 'operation.lock', root / 'current', version]
    paths.extend(version / name for name, _ in snapshot.files)
    return tuple(_identity(path) for path in paths)


@dataclass(frozen=True)
class PreparedCore:
    app: Path
    inputs: CoreInputs
    snapshot: ExpectedStyles
    registry: tuple

    @classmethod
    def prepare(cls, app, inputs):
        app = Path(app).absolute()
        if app.resolve(strict=True) != app:
            raise ValueError('expected canonical Manager3 checkout')
        if (type(inputs) is not CoreInputs or type(inputs.active) is not tuple or len(inputs.active) != 3
                or inputs.installed == inputs.candidate):
            raise ValueError('expected one Manager3 CORE successor and a v3 receipt')
        for sha in (inputs.installed, inputs.candidate):
            if not re.fullmatch('[0-9a-f]{40}', sha) or ui.git(app, 'cat-file', '-t', sha) != b'commit\n':
                raise ValueError('expected full CORE commit ID')
        ui.git(app, 'merge-base', '--is-ancestor', inputs.installed, inputs.candidate)
        snapshot = ExpectedStyles.prepare(app, inputs.installed, active=inputs.active, interface=True)
        # Check both legs. An earlier CORE must not have changed the server
        # contract behind a valid manifest, even if the candidate reverts it.
        for start, end in ((inputs.active[0], inputs.installed), (inputs.installed, inputs.candidate)):
            if start != end and ui.git(app, *DIFF, start, end, '--', *CONTRACTS, 'config.php'):
                raise ValueError('review changed Manager3 contracts')
        _checkout(app, inputs.installed)
        return cls(app, inputs, snapshot, _registry(app, snapshot))

    def verify_locked(self, fd, read_inputs):
        """Caller holds both the checkout stable and operation.lock. Never replay a mutation."""
        root = self.app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'

        def check_inputs():
            _locked(root, fd)
            fresh = read_inputs()
            if type(fresh) is not CoreInputs or fresh != self.inputs:
                raise ValueError('stale Manager3 CORE inputs')
            _checkout(self.app, self.inputs.installed)
            if _registry(self.app, self.snapshot) != self.registry:
                raise ValueError('stale Manager3 registry')

        check_inputs()
        self.snapshot.verify_locked(self.app, fd)
        check_inputs()
        _locked(root, fd)
