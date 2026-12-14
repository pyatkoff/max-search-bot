"""Read-only comparison for the first APP after a separate Manager3 v3 release.

The existing publisher supplies authenticated pins, checks fresh admission and
owns any transition. Neither result authorizes a reset or a pointer change.
"""
from dataclasses import dataclass
import json
import os
from pathlib import Path
import re
import subprocess

import manager3_ui_package as ui
from manager3_ui_snapshot import ExpectedStyles, _identity, _locked, _same


@dataclass(frozen=True)
class NextCore:
    active: tuple[str, str, str]
    repository_sha: str
    candidate_sha: str
    mode: str

    @property
    def application_sha(self):
        # The accepted repository merge did not replace the APP checkout.
        return self.active[0]

    def check_release(self, status, writer):
        """Cross-check SHA fields of already authenticated deployment and writer receipts."""
        release = status.get('repository_release') if isinstance(status, dict) else None
        if (not isinstance(release, dict) or not isinstance(writer, dict)
                or release.get('repository_sha') != self.repository_sha
                or release.get('application_sha') != self.application_sha
                or status.get('sha') != self.application_sha or writer.get('app_sha') != self.application_sha):
            raise ValueError('inconsistent Manager3 release and installed APP')


@dataclass(frozen=True)
class Prepared:
    plan: NextCore
    expected: ExpectedStyles

    def verify_locked(self, app, fd=6):
        """Repeat under the original exclusive lock immediately before a transition."""
        app = Path(app)
        root = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        base, source, version = self.plan.active
        receipt = root / 'receipt.json'
        data = json.dumps(dict(base=base, source=source, version=version), sort_keys=True).encode()

        def state():
            if (_locked(root, fd) != str(root / version)
                    or set(os.listdir(root)) != {'operation.lock', 'current', 'receipt.json', version}
                    or (root / version).is_symlink()
                    or set(os.listdir(root / version)) != {name for name, _ in self.expected.files}):
                raise ValueError('unexpected active Manager3 registry')
            if ui.git(app, 'rev-parse', '--verify', 'HEAD') != base.encode() + b'\n':
                raise ValueError('installed HEAD differs from the Manager3 base')
            return _identity(receipt)

        before = state()
        _same(receipt, data)
        observed = self.expected.first_switch(app, fd)
        self.expected.recheck_first_switch(app, fd, observed)
        if observed.state != 'v3' or state() != before:
            raise ValueError('changed Manager3 release')
        return self.plan


def prepare_next_core(repo, active, merge, candidate):
    """Rebuild the first v3 and compare immutable inputs before blocking PHP readers."""
    if not isinstance(active, tuple) or len(active) != 3:
        raise ValueError('expected Manager3 base, source and version')
    base, source, _ = active
    for sha in (base, source, merge, candidate):
        if (not isinstance(sha, str) or not re.fullmatch('[a-f0-9]{40}', sha)
                or ui.git(repo, 'cat-file', '-t', sha) != b'commit\n'):
            raise ValueError('expected full Manager3 commit ID')
    if (ui.git(repo, 'show', '-s', '--no-notes', '--format=%P %T', merge).split()
            != [base.encode(), source.encode(), ui.git(repo, 'rev-parse', source + '^{tree}').strip()]):
        raise ValueError('unexpected Manager3 merge')
    if candidate == merge:
        raise ValueError('expected a subsequent APP')
    try:
        ui.git(repo, 'merge-base', '--is-ancestor', merge, candidate)
    except subprocess.CalledProcessError as error:
        raise ValueError('APP does not descend from the Manager3 merge') from error
    expected = ExpectedStyles.prepare(repo, base, active=active, interface=True)
    proposed = ui.read_blobs(repo, candidate, ui.INTERFACE_CORE)
    if proposed == dict(expected.core):
        # Only the original twelve files satisfy the live manifest's CORE hashes.
        mode = 'retain'
    elif proposed == ui.read_blobs(repo, source, ui.INTERFACE_CORE):
        # The same template, loader and modules reproduce all four assets.
        # Adoption requires coordinated removal of current, retaining old URLs.
        mode = 'adopt'
    else:
        raise ValueError('incompatible Manager3 CORE or partial adoption')
    return Prepared(NextCore(active, merge, candidate, mode), expected)


def verify_next_core(app, active, merge, candidate, fd=6):
    """Convenience for offline checks. The publisher can prepare outside the lock."""
    return prepare_next_core(app, active, merge, candidate).verify_locked(app, fd)
