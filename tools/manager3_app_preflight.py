"""Read-only APP compatibility check for an active Manager3 UI or PHP package."""
import argparse
import json
from pathlib import Path
import re
import sys

import manager3_ui_journal as journal


def review(repo, installed, head, merge):
    if not all(re.fullmatch('[a-f0-9]{40}', ref) for ref in (installed, head, merge)):
        raise ValueError('full commit IDs required')
    if (len({installed, head, merge}) != 3 or
            journal._git(repo, 'rev-list', '--parents', '-1', merge).decode().split() != [merge, installed, head]):
        raise ValueError('tested merge does not match installed APP and reviewed head')
    # Never load the proposed PR's validator. Require the trusted local module
    # to match the one pinned by the authenticated installation.
    path = 'tools/manager3_ui_journal.py'
    if Path(journal.__file__).read_bytes() != journal._git(repo, 'cat-file', 'blob', installed + ':' + path):
        raise ValueError('installed Manager3 validator required')
    try:
        journal.require_compatible(repo, installed, merge)
    except ValueError as exc:
        if exc.__cause__ is not None:
            raise
        # Diagnostic paths only. A missing object or failed Git call must not
        # be interpreted as an empty diff or a verified incompatibility.
        paths = journal._git(repo, 'diff', '--no-ext-diff', '--no-textconv', '--ignore-submodules=none',
                             '--no-renames', '--name-only', '-z', installed, merge, '--', *journal.CONTRACT_PATHS)
        if not paths:
            raise
        return [p.decode(errors='replace') for p in paths.rstrip(b'\0').split(b'\0')]
    return []


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('installed', 'head', 'merge'):
        parser.add_argument(name)
    args = parser.parse_args()
    try:
        paths = review(Path.cwd(), args.installed, args.head, args.merge)
    except (OSError, ValueError) as error:
        parser.error(str(error))
    print(json.dumps({**vars(args), 'contract': 'blocked' if paths else 'compatible',
                      'changed_contract_paths': paths, 'release_authorized': False}))
    return int(bool(paths))


if __name__ == '__main__':
    sys.exit(main())
