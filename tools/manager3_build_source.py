"""Recompute the transferable UI identity from two pinned trees. No signing or activation."""
from hashlib import sha256
import json
from pathlib import Path
import re
import tempfile

import manager3_ui_package as ui
from manager3_restore_history import bundled_digests, send
from manager3_ui_snapshot import ExpectedStyles

REVIEW_ONLY = ('manager3/README.md', 'tests/visual/manager3-shell.spec.js')


def _changed(repo, base, head, allowed):
    # Compare complete trees. A path filter here would silently drop a server change.
    result = ui.git(repo, 'diff', '--no-ext-diff', '--ignore-submodules=none',
                    '--no-renames', '--name-status', '-z', base, head, '--')
    entries = result.removesuffix(b'\0').split(b'\0')
    files = {path.decode('utf-8') for path in entries[1::2]}
    if (not result.endswith(b'\0') or entries[::2] != [b'M'] * len(files)
            or not files <= set(allowed)):
        raise ValueError('unverified Manager3 scope')
    ui.read_blobs(repo, base, (), mode_only=files)
    ui.read_blobs(repo, head, (), mode_only=files)
    return files


def _digest(binding):
    wire = json.dumps(binding, sort_keys=True, separators=(',', ':')) + '\n'
    return sha256(wire.encode()).hexdigest()


def observe_source(repo: Path, base: str, reviewed: str, source: str):
    """The observer owns all three pins. Never accept a sender's list of changed files."""
    for ref in (base, reviewed, source):
        if not re.fullmatch('[a-f0-9]{40}', ref) or ui.git(repo, 'cat-file', '-t', ref) != b'commit\n':
            raise ValueError('invalid revision')
    ui.git(repo, 'merge-base', '--is-ancestor', base, reviewed)
    reviewed_files = _changed(repo, base, reviewed, (*ui.INTERFACE.values(), *REVIEW_ONLY))
    changed = _changed(repo, base, source, ui.INTERFACE.values())
    if changed != reviewed_files.difference(REVIEW_ONLY):
        raise ValueError('incomplete Manager3 source')
    # Identical labels or a matching manifest cannot stand in for Git blob equality.
    if ui.read_blobs(repo, reviewed, changed) != ui.read_blobs(repo, source, changed):
        raise ValueError('different Manager3 source')
    with tempfile.TemporaryDirectory() as work:
        output = Path(work) / 'build'
        packet = send(repo, base, source, output)
        receipt = ui.verify(repo, base, source, output, interface=True)
        manifest = json.loads((output / receipt['version'] / 'manifest.json').read_bytes())
    css = bool(changed.intersection(ui.STYLES.values()))
    js = bool(changed.difference(ui.STYLES.values()))
    # The receiver independently recomputes this exact wire format using
    # deployment_release.digest and the bytes it actually recovered.
    binding = dict(schema='anytour.manager3-reviewed-ui.v1', reviewed=reviewed, **receipt,
                   assets=manifest['assets'], bundled=bundled_digests(repo, base),
                   transfer_sha256=sha256(packet).hexdigest())
    return dict(phase='source_observation_only', **binding,
                kind='css+js' if css and js else 'css' if css else 'js',
                changed=sorted(changed), review_only=sorted(reviewed_files - changed),
                review_sha256=_digest(binding),
                manager3_admitted=False, perform_actions=False)


def prepare_received_switch(repo, pin, *, installed):
    """After withReviewedBuild, outside the lock, on its reconstructed repository.

    The caller supplies the independently verified review pins and installed APP
    revision. No approval, lock ownership or switch is implied by this snapshot.
    """
    base, source, merge, reviewed = (pin.get(k) for k in ('base', 'source', 'merge', 'reviewed'))
    if installed != base or not all(isinstance(v, str) and re.fullmatch('[a-f0-9]{40}', v)
                                    for v in (base, source, merge, reviewed)):
        raise ValueError('unexpected installed Manager3 base')
    transfer = pin.get('transfer_sha256')
    if not isinstance(transfer, str) or not re.fullmatch('[a-f0-9]{64}', transfer):
        raise ValueError('missing Manager3 transfer')
    tree = ui.git(repo, 'rev-parse', source + '^{tree}').decode().strip()
    actual = ui.git(repo, 'show', '-s', '--no-notes', '--format=%P %T', merge).decode().strip()
    if actual != ' '.join((base, source, tree)):
        raise ValueError('unexpected Manager3 merge')
    version = pin.get('version')
    snapshot = ExpectedStyles.prepare(repo, installed, active=(base, source, version), interface=True)
    files = dict(snapshot.files)
    binding = dict(schema='anytour.manager3-reviewed-ui.v1', reviewed=reviewed, base=base,
                   source=source, version=version, transfer_sha256=transfer,
                   assets={name: sha256(files[name]).hexdigest() for name in ui.INTERFACE},
                   bundled=bundled_digests(repo, base))
    if _digest(binding) != pin.get('review_sha256'):
        raise ValueError('different Manager3 review')
    return snapshot
