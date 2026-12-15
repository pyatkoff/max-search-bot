"""Offline Linux proof for a trusted Manager3 v2/v3 receipt. No activation or release authority."""
from dataclasses import dataclass, replace
import os
from pathlib import Path
import re
import stat

import manager3_ui_package as ui


def _exclusive(path, fd, owner):
    # Never reopen, convert or acquire the publisher's lock. The same inode
    # opened twice is insufficient: the inherited description must own it.
    named = path.lstat()
    if (path.resolve(strict=True) != path or not stat.S_ISREG(named.st_mode)
            or named.st_nlink != 1 or not os.path.samestat(named, os.fstat(fd))):
        raise ValueError(f'invalid {owner} lock')
    info = Path(f'/proc/self/fdinfo/{fd}').read_text()
    if not any(parts[:1] == ['lock:'] and parts[2:5] == ['FLOCK', 'ADVISORY', 'WRITE']
               and parts[7:] == ['0', 'EOF'] for parts in map(str.split, info.splitlines())):
        raise ValueError(f'exclusive {owner} lock required')


def _locked(root, fd):
    _exclusive(root / 'operation.lock', fd, 'Manager3')
    names = os.listdir(root)
    if 'pending.json' in names:
        raise ValueError('pending Manager3 operation')
    return os.readlink(root / 'current') if 'current' in names else None


def _same(path, data):
    member = path.lstat()
    if not stat.S_ISREG(member.st_mode) or member.st_nlink != 1 or path.resolve(strict=True) != path:
        raise ValueError('invalid Manager3 file')
    with path.open('rb') as stream:
        if stream.read(len(data) + 1) != data:
            raise ValueError('different Manager3 bytes')


@dataclass(frozen=True)
class ExpectedStyles:
    installed: str
    receipt: tuple[str, str, str] | None
    files: tuple
    core: tuple

    @classmethod
    def prepare(cls, repo, installed, *, active, interface=False):
        """Resolve Git objects outside the lock. Pass explicit None for bundled."""
        if not re.fullmatch('[0-9a-f]{40}', installed) or ui.git(repo, 'cat-file', '-t', installed) != b'commit\n':
            raise ValueError('expected full installed commit ID')
        core = ui.read_blobs(repo, installed, ui.INTERFACE_CORE)
        if active is None:
            return cls(installed, None, (), tuple(core.items()))
        base, source, version = active
        receipt, files = ui.package(repo, base, source, styles=not interface, interface=interface)
        if interface:
            ui.git(repo, 'merge-base', '--is-ancestor', base, installed)
            if ui.read_blobs(repo, base, ui.INTERFACE_CORE) != core:
                raise ValueError('incompatible Manager3 CORE')
        else:
            ui.check_transition(repo, base, source, version, next_core=installed)
        if version != receipt['version']:
            raise ValueError('unexpected Manager3 receipt')
        return cls(installed, (base, source, version), tuple(files.items()), tuple(core.items()))

    def verify_locked(self, app, fd):
        """Check only local bytes and the existing lock. Repeat before any transition."""
        root = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        version = self.receipt[2] if self.receipt else None
        expected = None if version is None else str(root / version)
        if _locked(root, fd) != expected:
            raise ValueError('unexpected Manager3 pointer')
        for path, data in self.core:
            _same(app / path, data)
        for name, data in self.files:
            _same(root / version / name, data)
        if _locked(root, fd) != expected:
            raise ValueError('changed Manager3 pointer')

    def first_switch(self, app, fd):
        """Inspect an already staged first v2/v3 under the writer lock. Never retry a write."""
        if self.receipt is None or self.receipt[0] != self.installed:
            raise ValueError('first switch requires the installed base')
        return self._observe_staged(app, fd)

    def active_v3(self, app, fd):
        """An installed pair retains its original receipt across compatible APP updates."""
        if self.receipt is None:
            raise ValueError('expected active Manager3 v3')
        state = self._observe_staged(app, fd)
        if state.state != 'v3':
            raise ValueError('expected active Manager3 v3')
        return state

    def _observe_staged(self, app, fd):
        root = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
        version = root / self.receipt[2]

        def observe():
            target = _locked(root, fd)
            if target not in (None, str(version)):
                raise ValueError('unexpected Manager3 pointer')
            paths = [root, root / 'operation.lock', version]
            if target is not None:
                paths.append(root / 'current')
            paths.extend(version / name for name, _ in self.files)
            paths.extend(app / path for path, _ in self.core)
            version_state = 'v3' if 'reader.js' in dict(self.files) else 'v2'
            return FirstSwitch(self.receipt, 'bundled' if target is None else version_state,
                               tuple(_identity(path) for path in paths))

        before = observe()
        if before.state == 'bundled':
            replace(self, receipt=None, files=()).verify_locked(app, fd)
            # An absent pointer alone says nothing about the staged package.
            for name, data in self.files:
                _same(version / name, data)
        else:
            self.verify_locked(app, fd)
        if observe() != before:
            raise ValueError('changed Manager3 first switch')
        return before

    def recheck_first_switch(self, app, fd, observed):
        if self.first_switch(app, fd) != observed:
            raise ValueError('stale Manager3 first switch')


def _identity(path):
    info = path.lstat()
    return info.st_dev, info.st_ino, info.st_ctime_ns


@dataclass(frozen=True)
class FirstSwitch:
    """Short-lived comparison only. Filesystem metadata cannot establish release ownership."""
    receipt: tuple[str, str, str]
    state: str
    identity: tuple

    def retained_identity(self):
        # _observe_staged puts the optional pointer immediately after the
        # version directory. Only that entry and root ctime may change.
        root, lock, version, *files = self.identity
        return self.receipt, root[:2], lock, version, tuple(files if self.state == 'bundled' else files[1:])
