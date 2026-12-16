"""Cross-base v3 to v4 proof with disposable journal and exact verified input packages."""
from copy import deepcopy
from pathlib import Path
import os
import sys
import json

sys.path.insert(0,str(Path.cwd() / 'tools'))
import manager3_ui_journal as j
import manager3_ui_package as ui


def check():
    root = Path(os.environ['M3_TEST_PROFILE_PAIR'])
    old = Path(os.environ['GITHUB_WORKSPACE']) / 'old'
    new = Path(os.environ['GITHUB_WORKSPACE']) / 'new'
    root.mkdir()
    specs = [(old, '5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4', '6a66a4c2cb1b54d37cb259e719966fbc2c296d63', 'conditional'),
             (new, '9e48bd98ab02d90254e7eda15c5d337016fc5052', '468e3dbf621a0b8af781c129f8432ff9ab9fda04', 'full')]
    versions = []
    for repo, base, source, mode in specs:
        if repo == old:
            assert ui.git(repo, 'rev-parse', 'HEAD', 'HEAD^').decode().split() == [source, base]
        else:
            assert ui.git(repo, 'rev-parse', 'HEAD', 'HEAD^', 'HEAD^2', 'HEAD^2^').decode().split() == [
                'b04cacde2fb7f444886a4eb3c3f1327f9b204a0d', base, source, base]
        receipt = ui.prepare(repo, base, source, root / mode, interface=True)
        assert ui.verify(repo, base, source, root / mode, interface=True) == receipt
        versions.append(receipt['version'])
        print(mode, versions[-1])
    assert versions[0] == '5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b'
    import manager3_app_delivery as delivery
    proofs = []
    for action in ('publish', 'restore'):
        pin = delivery.prepare(new, dict(action=action, version=versions[1], previous=versions[0],
                               base=specs[1][1], source=specs[1][2], merge='b04cacde2fb7f444886a4eb3c3f1327f9b204a0d'),
                               rehearse=(action == 'publish'))
        assert pin['kind'] == 'css+js+read' and pin['version'] == versions[1]
        assert pin['perform_actions'] is False and pin['manager3_admitted'] is False
        proofs.append(pin)
    assert proofs[0] == proofs[1]
    print('PASS GitHub test merge and exact source lineage for both directions', proofs[0]['review_sha256'])
    stack = []
    label = None
    ids = set()
    tip = '0' * 64

    def transition(i, action, idx, *, previous=None, run=None, source=None, grant=None):
        nonlocal tip, label
        _, base, head, _ = specs[idx]
        grant = grant or f'2026-01-02T00:00:0{i}Z'
        slot = dict(comment_id=10, owner_id=20, updated_at=f'2026-01-01T00:00:0{idx}Z', grant_at=grant)
        before = previous or (versions[0] if idx else 'bundled')
        owner = dict(slot=slot, pr=100+idx, base=base, source=source or head, version=versions[idx], previous=before)
        active, target = (before, versions[idx]) if action == 'publish' else (versions[idx], before)
        intent = dict(operation='manager3_interface_rotation', action=action, run_id=str(run or i),
                      publisher_sha256=j._hash(j._wire(owner)), active=active, target=target,
                      installed=base, source=owner['source'], merge='d'*40,
                      review_sha256='e'*64, record_sha256=str(idx)*64, revoked=False)
        data = j._wire(dict(schema='anytour.manager3-ui-rotation.v2', sequence=i, parent=tip, owner=owner,
                            intent=intent, intent_sha256=j._hash(j._wire(intent))))
        trial = deepcopy(stack)
        next_ids = ids.copy()
        new_label, _ = j._transition(data, i-1, tip, trial, label, next_ids, [])
        stack[:] = trial
        ids.update(next_ids)
        label = new_label
        tip = j._hash(data)

    transition(1, 'publish', 0)
    saved = deepcopy(stack)
    transition(2, 'publish', 1)
    assert len(stack) == 2 and stack[-1]['version'] == versions[1]
    for invalid in [dict(previous='bundled'), dict(run=2), dict(source='b'*40),
                    dict(grant='2026-01-02T00:00:02Z')]:
        try:
            transition(3, 'restore', 1, **invalid)
        except ValueError:
            continue
        raise AssertionError(invalid)
    transition(3, 'restore', 1)
    assert stack == saved and len(ids) == 3
    print('PASS synthetic v2 history, returned to original version, four invalid restores refused')


if __name__ == '__main__':
    if not __debug__:
        raise RuntimeError('Assertions required')
    check()
