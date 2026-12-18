"""Supervisor observation using only synthetic account metadata and mocked commands."""
from contextlib import ExitStack
from types import SimpleNamespace
from unittest.mock import patch
import stat
import unittest

import manager3_inspect_supervisor as module


class SupervisorCases(unittest.TestCase):
    def observe(self, owner=7, mode=stat.S_IFDIR | 0o700, canonical=True, linger=b'yes', status=b'running'):
        seen = []

        def read(args, **kwargs):
            seen.append(args)
            self.assertEqual(kwargs['stdin'], module.subprocess.DEVNULL)
            self.assertEqual(kwargs['stderr'], module.subprocess.DEVNULL)
            self.assertEqual(kwargs['timeout'], 4)
            self.assertNotIn('DBUS_SESSION_BUS_ADDRESS', kwargs['env'])
            if args[0] == '/usr/bin/loginctl':
                self.assertEqual(args[1:], ['show-user', '7', '--property=Linger', '--value'])
                return SimpleNamespace(returncode=0, stdout=linger)
            self.assertEqual(args, ['/usr/bin/systemctl', '--user', 'is-system-running'])
            self.assertEqual(kwargs['env']['XDG_RUNTIME_DIR'], '/run/user/7')
            return SimpleNamespace(returncode=0, stdout=status)

        with ExitStack() as stack:
            for name in ('getuid', 'geteuid'):
                stack.enter_context(patch.object(module.os, name, return_value=7))
            stack.enter_context(patch.object(module.Path, 'lstat',
                return_value=SimpleNamespace(st_mode=mode, st_uid=owner)))
            stack.enter_context(patch.object(module.Path, 'resolve',
                return_value=module.Path('/run/user/7' if canonical else '/different')))
            stack.enter_context(patch.object(module.subprocess, 'run', side_effect=read))
            result = module.supervisor()
        self.assertEqual(len(seen), 2 if result['runtime_owned'] else 1)
        return result

    def test_only_own_runtime_and_explicit_linger(self):
        self.assertTrue(self.observe()['persistent_candidate'])
        for change in (dict(owner=8), dict(mode=stat.S_IFDIR | 0o755), dict(canonical=False),
                       dict(mode=stat.S_IFLNK | 0o700), dict(status=b'degraded'),
                       dict(linger=b'no'), dict(linger=b'unknown')):
            self.assertFalse(self.observe(**change)['persistent_candidate'])
