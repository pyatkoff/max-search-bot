"""Offline A -> B -> A regression and optional synthetic receipt. No live registry."""
import fcntl
from functools import partial
from hashlib import sha256
from pathlib import Path
import json
import multiprocessing
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

import run_deploy_monitor_lock_regression as monitor
import run_manager3_build_source as fixtures
import manager3_ui_pair as pair
import manager3_ui_package as ui


def fixture_record(base, run_id='11'):
    record = dict.fromkeys(('provenance', 'key', 'bundle', 'sync', 'migration', 'max_webhook',
                            'metrika_cron', 'install_checks', 'smoke', 'diagnostics'), 'success')
    record.update(schema=2, sha=base, run_id=run_id, install_attempt=1, repository_release={
        'kind': 'installed', 'phase': 'pending_terminal', 'repository_sha': base,
        'application_sha': base, 'release': {'run_id': run_id}})
    return record


class Pair(unittest.TestCase):
    def setUp(self):
        self.local = fixtures.Source()
        self.addCleanup(self.local.doCleanups)
        self.local.setUp()
        self.repo = self.local.repo
        self.composer = 'manager/assets/workspace-v2-conversation.js'
        (self.repo / self.composer).parent.mkdir(exist_ok=True)
        self.base = self.local.commit(self.composer, 'manager/assets/workspace-v2.js')
        self.module = 'manager3/manager3-reader.mjs'
        changes_a = (ui.STYLES['reader.css'], self.module)
        changes_b = (ui.SHELL_FILES['manager3.js'], ui.INTERFACE['reader.js'], ui.STYLES['reader.css'])
        self.first = self.pin(self.local.commit(*changes_a))
        self.second = self.pin(self.local.commit(*changes_b))
        # Independently reviewed commits include the visual regression. The
        # static branch deliberately contains no test files in its diff.
        self.spec = 'tests/visual/manager3-shell.spec.js'
        self.local.git('checkout', '-q', '--detach', self.base)
        self.review_a = self.local.commit(*changes_a, self.spec)
        self.review_b = self.local.commit(*changes_b, self.spec)
        self.local.git('checkout', '-q', '--detach', self.second[0])

    def pin(self, source):
        receipt, _ = ui.package(self.repo, self.base, source, interface=True)
        return source, receipt['version']

    def rehearse(self, first, second):
        return pair.rehearse(self.repo, self.base, first, second,
                             current_reviewed=self.review_a, next_reviewed=self.review_b)

    def run_pair(self):
        return self.rehearse(self.first, self.second)

    def test_exact_return_and_old_links(self):
        proof = self.run_pair()
        self.assertEqual(proof['base'], self.base)
        self.assertEqual(proof['schema'], 'anytour.manager3-pair-fixture.v2')
        self.assertEqual(len(proof['reviews']), 2)
        for pin, head, review in zip((self.first, self.second), (self.review_a, self.review_b), proof['reviews']):
            self.assertEqual((review['source'], review['version']), pin)
            self.assertEqual(review['reviewed'], head)
            self.assertEqual(review['review_only'], [self.spec])
            original = pair.observe_source(self.repo, self.base, head, pin[0])
            self.assertEqual(review, {key: original[key] for key in review})
            self.assertEqual(review['review_sha256'], original['review_sha256'])
            self.assertEqual(review['transfer_sha256'], original['transfer_sha256'])
        self.assertEqual(proof['before'], proof['restored'])
        self.assertFalse(proof['manager3_admitted'] or proof['perform_actions'])
        self.assertEqual(proof['current_source'], self.first[0])
        self.assertEqual(proof['next_source'], self.second[0])
        for phase, visible, other in (('before', self.first, self.second), ('switched', self.second, self.first),
                                      ('restored', self.first, self.second)):
            reading = proof[phase]
            for pin, label, assets in ((visible, 'version', 'assets'), (other, 'retained', 'retained_assets')):
                self.assertEqual(reading[label], pin[1])
                _, files = ui.package(self.repo, self.base, pin[0], interface=True)
                self.assertEqual(reading[assets], {name: sha256(files[name]).hexdigest() for name in ui.INTERFACE})
        fields = {k: v for k, v in proof.items() if k not in ('fixture_sha256', 'manager3_admitted', 'perform_actions')}
        self.assertEqual(proof['fixture_sha256'], pair._digest(fields))
        self.assertEqual(self.local.git('rev-parse', 'HEAD'), self.second[0])
        self.assertFalse(self.local.git('status', '--porcelain'))

    def test_received_pair_before_any_pointer_change(self):
        forward, rollback = self.received_receipts()
        self.assertEqual(forward['intent']['active'], rollback['intent']['target'])
        self.assertEqual(forward['intent']['target'], rollback['intent']['active'])
        self.assertNotEqual(forward['intent_sha256'], rollback['intent_sha256'])

    def received_receipts(self, *, switch=False):
        ready, receipts, proof = self.received_inputs()
        return self.switch_receipt(ready, receipts, proof) if switch else receipts

    def received_inputs(self):
        proof = self.run_pair()
        receipts = []

        def pin(review):
            source = review['source']
            merge = self.local.git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                                   'commit-tree', source + '^{tree}', '-p', self.base, '-p', source, '-m', 'local')
            keys = ('source', 'version', 'reviewed', 'review_sha256', 'transfer_sha256')
            return dict(base=self.base, merge=merge, **{k: review[k] for k in keys})

        a, b = map(pin, proof['reviews'])
        record = fixture_record(self.base)
        evidence = dict(installed_repo=self.repo, installed=self.base,
                        record_digest=pair._digest(record), read_record=lambda: record)
        current = pair.prepare_received_switch(self.repo, a, **evidence)
        digest = proof['fixture_sha256']
        binding = dict(fixture_sha256=digest, core_sha256=proof['core_sha256'],
                       rollback_version=a['version'], rollback_review_sha256=a['review_sha256'],
                       next_version=b['version'], next_review_sha256=b['review_sha256'])
        prepared = dict(pin=b, pair=binding, manager3_admitted=False, perform_actions=False)

        def prepare(plan, prior=current):
            return pair.prepare_received_pair(self.repo, plan, current=prior, fixture_sha256=digest, **evidence)

        with self.assertRaisesRegex(ValueError, 'invalid received'):
            prepare(prepared, None)
        with self.assertRaisesRegex(ValueError, 'invalid received'):
            prepare(dict(prepared, pin=dict(b, extra=True)))
        for flag in ('manager3_admitted', 'perform_actions'):
            with self.subTest(flag=flag), self.assertRaisesRegex(ValueError, 'invalid received'):
                prepare({**prepared, flag: True})
        for field in binding:
            with self.subTest(field=field), self.assertRaisesRegex(ValueError, 'different received'):
                prepare(dict(prepared, pair={**binding, field: 'wrong'}))
        # The same interface bytes can have another valid review. That
        # review was not the B rehearsed with A, even if the version matches.
        other = pair.observe_source(self.repo, self.base, b['source'], b['source'])
        self.assertEqual(other['version'], b['version'])
        self.assertNotEqual(other['review_sha256'], b['review_sha256'])
        with self.assertRaisesRegex(ValueError, 'different received'):
            prepare(dict(prepared, pin=pin(other)))
        def rebuild_reviewed_pair():
            prior = pair.prepare_received_switch(self.repo, a, **evidence)
            return prepare(prepared, prior)

        self.review_inputs = dict(prior=record, current=a, preparation=prepared, fixture_sha256=digest)
        self.rebuild_reviewed_pair = rebuild_reviewed_pair
        ready = prepare(prepared)
        # A second valid merge of A has the same tree and a different identity.
        another = self.local.git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                                 'commit-tree', a['source'] + '^{tree}', '-p', self.base, '-p', a['source'],
                                 '-m', 'another retained merge')
        replacement = prepare(prepared, pair.prepare_received_switch(self.repo, dict(a, merge=another), **evidence))
        # Keep staged registries outside the Git source. A subsequent APP
        # commit must not include temporary symlinks or generated files.
        fixtures_dir = tempfile.TemporaryDirectory()
        self.addCleanup(fixtures_dir.cleanup)
        for active, other in ((a, b), (b, a)):
            app = Path(fixtures_dir.name).resolve() / active['version'][:16] / 'app'
            registry = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
            self.install_pair(ready, app, registry)
            pointer = registry / 'current'
            with (registry / 'operation.lock').open('xb') as lock, patch.object(
                    ui, 'git', side_effect=AssertionError('Git inside lock')):
                fd = lock.fileno()
                fcntl.flock(fd, fcntl.LOCK_EX)
                version = active['version']
                with self.assertRaisesRegex(ValueError, 'expected active'):
                    ready.observe(app, fd, active_version=version)
                pointer.symlink_to(registry / version)
                state = ready.observe(app, fd, active_version=version)
                ready.recheck(app, fd, state, active_version=version)
                with self.assertRaisesRegex(ValueError, 'stale received'):
                    replacement.recheck(app, fd, state, active_version=version)
                with self.assertRaisesRegex(ValueError, 'pointer'):
                    ready.observe(app, fd, active_version=other['version'])
                standby = registry / other['version'] / 'reader.js'
                copy = app.parent / 'copy'
                copy.write_bytes(standby.read_bytes())
                standby.write_bytes(b'changed')
                with self.assertRaisesRegex(ValueError, 'different'):
                    ready.recheck(app, fd, state, active_version=version)
                copy.replace(standby)
                with self.assertRaisesRegex(ValueError, 'stale'):
                    ready.recheck(app, fd, state, active_version=version)
                fresh = ready.observe(app, fd, active_version=version)
                with patch.dict(record, smoke='failure'), self.assertRaisesRegex(ValueError, 'receipt'):
                    ready.recheck(app, fd, fresh, active_version=version)
                receipts.append(self.check_publisher(ready, app, fd, fresh, active, other, record, digest, registry))
                self.assertEqual(pointer.readlink(), registry / version)
        return ready, receipts, proof

    def install_pair(self, ready, app, registry):
        current = ready.current
        (app / '.git').mkdir(parents=True)
        (app / '.git/HEAD').write_text(self.base + '\n')
        for path, data in current.expected.core:
            (app / path).parent.mkdir(parents=True, exist_ok=True)
            (app / path).write_bytes(data)
        self.stage_pair(ready, registry)

    def stage_pair(self, ready, registry):
        for snap in (ready.current.expected, ready.successor.expected):
            dest = registry / snap.receipt[2]
            dest.mkdir(parents=True)
            for name, data in snap.files:
                (dest / name).write_bytes(data)

    def test_reviewed_workspace_delta_and_return(self):
        # Restricted part of #2029, 5cd428cf -> 59fff613. No PR checkout required.
        def edit(name, old, new):
            return (':100644 100644 '+old+' '+new+' M\0manager/assets/workspace-v2-'+name+'.js\0').encode()

        draft = ('6183d609501d27c6bd56b2df6ff702f7405d93ee', 'e81527d543af8ce2539ec79cee1efe8c400d1a2a')
        personal = ('a73eaebaa8ee59bb8c6112b3c7e475a2070765f8', 'cec85d13325ad917811b94f8d867c1b0a4ed23e6')
        composer = ('b540da8c9fd5d97d0a36327cb4f772f412da6d95', 'f90474587792af7e6664dfa9f58596f5b5126de0')
        for direction in (1, -1):
            a = edit('ai-draft', *draft[::direction])
            b = edit('personal-workspace', *personal[::direction])
            c = edit('conversation', *composer[::direction])
            delta = a + c + b
            pair.check_contract_diff(delta)
            pair.check_contract_diff(a + b)
            pair.check_contract_diff(c)
            for protected in (b'tools/manager3_observed_2079.js', b'tools/manager3_ui_journal.py'):
                with self.subTest(protected=protected, direction=direction), self.assertRaises(ValueError):
                    pair.check_contract_diff(a + b + c.split(b'\0')[0] + b'\0' + protected + b'\0')
            for bad in (a, b, a + c, b + c, delta + a, delta + c, delta[:-1],
                        a + edit('personal-workspace', *personal[::-direction]),
                        a.replace(draft[0].encode(), b'f'*40) + b,
                        a + b.replace(personal[1].encode(), b'0'*40),
                        a.replace(b'100644', b'120000', 1) + b,
                        a + b.replace(b' M\0', b' A\0'),
                        a + b.replace(b'personal-workspace', b'other'),
                        delta + c.replace(b'-conversation.js', b'.js'),
                        delta + c.split(b'\0')[0] + b'\0services/Manager3ConversationSnapshot.php\0',
                        delta + c.split(b'\0')[0] + b'\0services/ManagerAuthService.php\0',
                        delta + c.split(b'\0')[0] + b'\0manager/api.php\0'):
                with self.subTest(change=bad), self.assertRaises(ValueError):
                    pair.check_contract_diff(bad)

    def test_core_preserves_pair_only_for_unrelated_composer_edits(self):
        ready, _, _ = self.received_inputs()
        self.local.git('checkout', '-q', '--detach', self.base)
        candidate = self.local.commit(self.composer)
        ready.prepare_next_core(self.repo, candidate)
        for path in ('manager/assets/workspace-v2.js', 'manager/assets/unknown.js',
                     'manager/manager3-read.php', 'tools/manager3_ui_journal.py'):
            self.local.git('checkout', '-q', '--detach', candidate)
            (self.repo / path).parent.mkdir(exist_ok=True)
            mixed = self.local.commit(path)
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'incompatible|contracts'):
                ready.prepare_next_core(self.repo, mixed)
        self.local.git('checkout', '-q', '--detach', candidate)
        (self.repo / self.composer).chmod(0o755)
        with self.assertRaises(ValueError):
            ready.prepare_next_core(self.repo, self.local.commit())
        (self.repo / self.composer).unlink()
        with self.assertRaises(ValueError):
            ready.prepare_next_core(self.repo, self.local.commit())

    def test_core_preserves_active_and_retained(self):
        proof = self.core_receipt()
        self.assertEqual(len(proof['checkouts']), 2)

    def test_rebind_after_core_and_switch_again(self):
        proof = self.core_receipt(rebind=True)
        self.assertEqual(len(proof['checkouts']), 2)
        for case in proof['checkouts']:
            self.assertEqual(case['rebind']['restored_sha256'], case['before_sha256'])

    def test_resume_after_publisher_exit(self):
        with patch.object(multiprocessing, 'Pipe', side_effect=AssertionError('surviving publisher channel')):
            proof = self.core_receipt(resume=True)
        self.assertEqual(len(proof['checkouts']), 2)
        for case in proof['checkouts']:
            self.assertEqual(case['publisher_exit'], 75)
            self.assertEqual(case['rebind']['restored_sha256'], case['before_sha256'])

    def publisher_process(self, target, status):
        process = multiprocessing.get_context('fork').Process(target=target)
        process.start()
        process.join(30)
        if process.is_alive():
            process.kill()
            process.join()
        self.assertEqual(process.exitcode, status)
        return process

    def installation_seal(self, app):
        files = os.listdir(app.parent)
        if 'installation' not in files or 'installation.pending' in files:
            return None
        return pair._private_digest(app.parent / 'installation')[0]

    def test_private_checkpoint_stops_before_replay(self):
        ready, receipts, _ = self.received_inputs()
        self.local.git('checkout', '-q', '--detach', self.base)
        candidate = self.local.commit('unrelated.txt')
        prepared = ready.prepare_next_core(self.repo, candidate)
        prior = dict(receipts[0]['intent'], operation='retain_manager3_pair', candidate=candidate)
        prior['retained'] = prior.pop('target')
        active = prior['active']['version']
        context = dict(active_version=active, publisher_sha256=prior['publisher_sha256'])
        record = fixture_record(candidate, '12')
        intent = dict(prior, installed=candidate, record_sha256=pair._digest(record),
                      operation='resume_manager3_pair', checkout_sha256=pair._digest(prior))
        del intent['candidate']
        for case in ('slot_sync', 'short', 'file_sync', 'directory_sync', 'revoked', 'loss', 'copy',
                     'symbolic', 'hardlink', 'mode', 'directory_mode', 'truncated', 'extra', 'malformed',
                     'app_unlock', 'ui_unlock', 'ack_file_sync', 'ack_directory_sync', 'ack_short',
                     'ack_loss', 'ack_copy', 'ack_symbolic', 'ack_hardlink', 'ack_mode', 'ack_directory_mode',
                     'ack_truncated', 'ack_extra', 'ack_malformed', 'ack_revoked', 'ack_app_unlock',
                     'ack_ui_unlock', 'both_lost', 'ack_swapped', 'crash_ack', 'crash_saved',
                     'crash_checkout', 'crash_installation', 'crash_linked'):
            with self.subTest(case=case), pair._disposable_publisher() as (app, registry, writer, _, save, resume):
                self.install_pair(ready, app, registry)
                pointer = registry / 'current'
                pointer.symlink_to(registry / active)
                history = registry.parent / 'manager3-ui-operations'
                private = app.parent / 'publisher'
                path = private / 'spent/checkpoint'
                receipt = app.parent / 'publisher-receipts/ack'
                head = app / '.git/HEAD'
                unchanged = tuple(map(pair._identity, (pointer, history)))
                if case.startswith('crash_'):
                    def interrupt():
                        fsync = os.fsync

                        def uncertain(fd):
                            fsync(fd)
                            if case == 'crash_ack' and receipt.exists():
                                os._exit(75)

                        with writer() as (outer, inner), patch.object(os, 'fsync', uncertain):
                            _, completed = save(prepared, outer, inner, read_intent=lambda: prior, **context)
                            if case == 'crash_saved':
                                os._exit(75)
                            head.write_text(candidate + '\n')
                            if case in ('crash_installation', 'crash_linked'):
                                value = pair._digest(dict(record_sha256=pair._digest(record),
                                                          completion_sha256=completed))
                                pending = app.parent / 'installation.pending'
                                pending.write_text(value)
                                if case == 'crash_linked':
                                    os.link(pending, app.parent / 'installation')
                            os._exit(75)

                    def restart():
                        with writer() as (outer, inner), patch.object(os, 'write', side_effect=AssertionError('replay')):
                            if case in ('crash_ack', 'crash_saved'):
                                with self.assertRaisesRegex(FileExistsError, 'already attempted'):
                                    save(prepared, outer, inner, read_intent=lambda: prior, **context)
                            else:
                                with self.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                                    resume(prepared, outer, inner, read_seal=lambda: self.installation_seal(app),
                                           read_intent=lambda: intent, record_digest=pair._digest(record),
                                           read_record=lambda: record, **context)

                    self.publisher_process(interrupt, 75)
                    self.assertEqual(receipt.stat().st_size, 64)
                    evidence = tuple(map(pair._identity, (path, receipt, head)))
                    self.publisher_process(restart, 0)
                    self.assertEqual(tuple(map(pair._identity, (path, receipt, head))), evidence)
                    self.assertEqual(tuple(map(pair._identity, (pointer, history))), unchanged)
                    continue

                with writer() as (outer, inner), patch.object(ui, 'git', side_effect=AssertionError('Git in guard')):
                    def attempt(read=lambda: prior):
                        return save(prepared, outer, inner, read_intent=read, **context)

                    # No reservation before both locks and a current decision.
                    if case == 'slot_sync':
                        for lock in (outer, inner):
                            fcntl.flock(lock, fcntl.LOCK_UN)
                            with self.assertRaisesRegex(ValueError, 'exclusive'):
                                attempt()
                            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                        with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                            attempt(lambda: dict(prior, revoked=True))
                        self.assertEqual(os.listdir(private), ['available'])

                    ack = None
                    if case.endswith('_sync'):
                        index = ('slot_sync', 'file_sync', 'directory_sync',
                                 'ack_file_sync', 'ack_directory_sync').index(case)
                        fsync = os.fsync
                        syncs = iter(range(index + 1))

                        def uncertain(fd):
                            fsync(fd)
                            if next(syncs) == index:
                                raise OSError('uncertain')

                        with patch.object(os, 'fsync', uncertain), \
                                self.assertRaisesRegex(OSError, 'uncertain'):
                            attempt()
                        if index:
                            self.assertEqual(path.stat().st_size, 64)
                        if index >= 3:
                            self.assertEqual(receipt.stat().st_size, 64)
                    elif case in ('short', 'ack_short'):
                        write = os.write

                        def short(fd, data):
                            return write(fd, data[:10] if case == 'short' or receipt.exists() else data)

                        with patch.object(os, 'write', short), self.assertRaisesRegex(OSError, 'short Manager3'):
                            attempt()
                    elif case in ('revoked', 'ack_revoked'):
                        trigger = receipt if case == 'ack_revoked' else path
                        with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                            attempt(lambda: dict(prior, revoked=trigger.exists()))
                        self.assertEqual(trigger.stat().st_size, 64)
                    elif case.endswith('_unlock'):
                        lock = outer if case.endswith('app_unlock') else inner
                        trigger = path if case.startswith('ack_') else private / 'spent'

                        def drop_lock():
                            if trigger.exists():
                                fcntl.flock(lock, fcntl.LOCK_UN)
                            return prior

                        with self.assertRaisesRegex(ValueError, 'exclusive'):
                            attempt(drop_lock)
                        self.assertFalse((receipt if case.startswith('ack_') else path).exists())
                        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    else:
                        _, confirmed = attempt()
                        ack = pair._digest(dict(record_sha256=pair._digest(record), completion_sha256=confirmed))
                    self.assertEqual(head.read_text(), self.base + '\n')
                    self.assertEqual(os.listdir(private), ['spent'])
                    damage = case.removeprefix('ack_')
                    if case == 'both_lost':
                        receipt.unlink()
                        path.unlink()
                    elif case == 'ack_swapped':
                        receipt.write_bytes(path.read_bytes())
                    if case.startswith('ack_'):
                        path = receipt
                    if damage == 'loss':
                        path.unlink()
                    elif damage == 'copy':
                        replacement = app.parent / 'duplicate'
                        shutil.copy(path, replacement)
                        replacement.replace(path)
                    elif damage == 'symbolic':
                        duplicate = app.parent / 'linked'
                        path.rename(duplicate)
                        path.symlink_to(duplicate)
                    elif damage == 'hardlink':
                        os.link(path, app.parent / 'extra-link')
                    elif damage == 'mode':
                        path.chmod(0o644)
                    elif damage == 'directory_mode':
                        path.parent.chmod(0o755)
                    elif damage == 'truncated':
                        path.write_bytes(path.read_bytes()[:60])
                    elif damage == 'extra':
                        path.write_bytes(path.read_bytes() + b'\n')
                    elif damage == 'malformed':
                        path.write_bytes(b'\xff' * 64)
                    with self.assertRaisesRegex(FileExistsError, 'already attempted'):
                        attempt()
                    # Even a subsequently observed candidate cannot mint missing evidence.
                    head.write_text(candidate + '\n')
                with writer() as (outer, inner), patch.object(ui, 'git', side_effect=AssertionError('Git on resume')):
                    with self.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                        resume(prepared, outer, inner, read_seal=lambda: ack, read_intent=lambda: intent,
                               record_digest=pair._digest(record), read_record=lambda: record, **context)
                    self.assertEqual(head.read_text(), candidate + '\n')
                    self.assertEqual(tuple(map(pair._identity, (pointer, history))), unchanged)
                    self.assertFalse((history / 'pending').exists())

    def test_resume_rejects_replacements_with_identical_bytes(self):
        ready, receipts, _ = self.received_inputs()
        self.local.git('checkout', '-q', '--detach', self.base)
        candidate = self.local.commit('unrelated.txt')
        prepared = ready.prepare_next_core(self.repo, candidate)
        prior = dict(receipts[0]['intent'], operation='retain_manager3_pair', candidate=candidate)
        prior['retained'] = prior.pop('target')
        active = prior['active']['version']
        record = fixture_record(candidate, '12')
        intent = dict(prior, installed=candidate, record_sha256=pair._digest(record),
                      operation='resume_manager3_pair', checkout_sha256=pair._digest(prior))
        del intent['candidate']
        for changed in ('active', 'retained', 'confirmation', 'pointer'):
            with self.subTest(changed=changed), pair._disposable_registry() as (app, registry, writer, _, _):
                self.install_pair(ready, app, registry)
                pointer = registry / 'current'
                pointer.symlink_to(registry / active)
                history = registry.parent / 'manager3-ui-operations'
                journal = history / ('confirmed-' + active) / 'operation.json'
                journal.parent.mkdir()
                journal.write_bytes(pair._operation(prior['retained']['version'], active, receipts[1]['intent_sha256']))
                context = dict(monitor=app.parent / 'monitor.jsonl', active_version=active,
                               publisher_sha256=prior['publisher_sha256'])
                with writer() as (outer, inner):
                    _, capture = prepared.capture_for_rebind(
                        app, inner, app_fd=outer, read_intent=lambda: prior, **context)
                    checkpoint = capture.private_checkpoint_sha256()
                    (app / '.git/HEAD').write_text(candidate + '\n')
                copy = app.parent / 'copy'
                if changed == 'pointer':
                    original = pointer
                    copy.symlink_to(pointer.readlink())
                else:
                    original = journal if changed == 'confirmation' else registry / prior[changed]['version'] / 'reader.js'
                    copy.write_bytes(original.read_bytes())
                copy.replace(original)
                with writer() as (outer, inner), self.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                    prepared.resume_after_checkout(
                        app, inner, app_fd=outer, read_intent=lambda: intent, read_checkpoint=lambda: checkpoint,
                        record_digest=pair._digest(record), read_record=lambda: record, **context)
                self.assertEqual(pointer.readlink(), registry / active)
                self.assertFalse((history / 'pending').exists())

    def core_receipt(self, rebind=False, resume=False, *, stop_phase=None, handoff=None):
        ready, receipts, proof = self.received_inputs()
        self.local.git('checkout', '-q', '--detach', self.base)
        candidate = self.local.commit('unrelated.txt')
        self.assertEqual(self.local.git('diff', '--name-only', self.base, candidate), 'unrelated.txt')
        # Only the APP's own history arrives. Neither UI branch nor its
        # synthetic merge exists in the checkout used for this check.
        pack = ui.git(self.repo, 'pack-objects', '--stdout', '--revs', input=(candidate + '\n').encode())
        refused = []
        for path in (ui.CORE[0], self.module, ui.INTERFACE['reader.css'], 'services/Manager3ReadHttp.php',
                     'services/ManagerRequestContext.php', 'services/indirect.php'):
            self.local.git('checkout', '-q', '--detach', candidate)
            changed = self.local.commit(path)
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'incompatible|contracts'):
                ready.prepare_next_core(self.repo, changed)
            refused.append(path)
        with self.assertRaisesRegex(ValueError, 'full CORE'):
            ready.prepare_next_core(self.repo, self.base)
        with self.assertRaisesRegex(ValueError, 'full CORE'):
            ready.prepare_next_core(self.repo, candidate[:12])
        unrelated = self.local.git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                                   'commit-tree', candidate + '^{tree}', '-m', 'no parent')
        with self.assertRaises(subprocess.CalledProcessError):
            ready.prepare_next_core(self.repo, unrelated)
        checkouts = []
        a, b = ready.current.expected, ready.successor.expected
        for receipt, active, retained, phase in zip(receipts, (a, b), (b, a), ('before', 'switched')):
            if stop_phase is not None and phase != stop_phase:
                continue
            with pair._disposable_publisher() as (app, registry, writer, switch, save, recover):
                app.mkdir()
                ui.git(app, 'init', '-q', '--template=')
                ui.git(app, 'unpack-objects', '-q', input=pack)
                ui.git(app, 'checkout', '-q', '--detach', self.base)
                with self.assertRaises(subprocess.CalledProcessError):
                    ui.git(app, 'cat-file', '-e', active.receipt[1])
                self.stage_pair(ready, registry)
                version = active.receipt[2]
                (registry / 'current').symlink_to(registry / version)
                prepared = ready.prepare_next_core(app, candidate)
                monitor_path = app.parent / 'monitor.jsonl'
                intent = dict(receipt['intent'], operation='retain_manager3_pair', candidate=candidate)
                intent['retained'] = intent.pop('target')
                ordered = receipts if phase == 'before' else receipts[::-1]
                if resume:
                    checkouts.append(self.restart_after_checkout(
                        prepared, ordered, app, registry, writer, switch, intent, proof, phase, save, recover, handoff))
                    continue
                with writer() as (app_fd, fd):
                    def check(read, outer=app_fd, journal=monitor_path):
                        return prepared.check_before_checkout(
                            app, fd, monitor=journal, app_fd=outer, active_version=version,
                            publisher_sha256=intent['publisher_sha256'], read_intent=read)

                    with patch.object(ui, 'git', side_effect=AssertionError('Git in compatibility check')):
                        self.challenge_core(check, intent, receipt['intent'], registry, app_fd, fd)
                        if rebind:
                            # Both directions were already acknowledged on this APP.
                            self.roundtrip(ready, ordered, app, registry, app_fd, fd, switch, proof)
                        state = pair._pair_state(app, fd, registry, active, retained)
                        before = pair._read_versions(app, fd, registry, active, retained)
                        checked, captured = prepared.capture_for_rebind(
                            app, fd, monitor=monitor_path, app_fd=app_fd, active_version=version,
                            publisher_sha256=intent['publisher_sha256'], read_intent=iter((intent, intent)).__next__)
                    self.assertEqual(checked['intent_sha256'], pair._digest(intent))
                    self.assertFalse(checked['manager3_admitted'] or checked['perform_actions'])
                    self.assertEqual(ui.git(app, 'rev-parse', 'HEAD').decode().strip(), self.base)
                    ui.git(app, 'checkout', '-q', '--detach', candidate)
                    self.assertEqual(ui.git(app, 'rev-parse', 'HEAD').decode().strip(), candidate)
                    self.assertTrue((app / 'unrelated.txt').is_file())
                    after = pair._read_versions(app, fd, registry, active, retained)
                    self.assertEqual(state, pair._pair_state(app, fd, registry, active, retained))
                    self.assertEqual(before, proof[phase])
                    self.assertEqual(after, before)
                    # The old APP receipt cannot authorize another operation.
                    with self.assertRaisesRegex(ValueError, 'changed Manager3 checkout'):
                        check(lambda: intent)
                    checkouts.append(dict(active=version, retained=retained.receipt[2],
                                          intent_sha256=checked['intent_sha256'],
                                          before_sha256=pair._digest(before), after_sha256=pair._digest(after)))
                    if rebind:
                        with patch.object(ui, 'git', side_effect=AssertionError('Git during rebind')):
                            checkouts[-1]['rebind'] = self.rebind(
                                prepared, ordered, app, registry, app_fd, fd, switch, proof, captured=captured)
        return dict(synthetic=True, installed=self.base, candidate=candidate, refused=refused,
                    core_sha256=proof['core_sha256'], checkouts=checkouts,
                    manager3_admitted=False, perform_actions=False)

    def roundtrip(self, ready, receipts, app, registry, app_fd, fd, switch, proof):
        versions = {v.expected.receipt[2]: v.expected for v in (ready.current, ready.successor)}
        readings = {proof[k]['version']: proof[k] for k in ('before', 'switched')}
        history = registry.parent / 'manager3-ui-operations'
        rebound = ready if ready.rebind_sha256 else None
        for receipt in receipts:
            src, dst = (receipt['intent'][key]['version'] for key in ('active', 'target'))
            check, verify, decision = self.transition(ready, receipt, app, registry, fd,
                                                      versions[src], versions[dst], 'success')
            args = dict(intent_sha256=receipt['intent_sha256'], read_intent=decision, rebound=rebound)
            with switch(app_fd, fd, dst, check, verify, **args) as (checked, reading):
                self.assertEqual(checked, receipt)
                self.assertEqual(reading, readings[dst])
            scope = receipt['intent']['installed'] + '-' if rebound else ''
            journal = history / ('confirmed-' + scope + dst) / 'operation.json'
            self.assertEqual(journal.read_bytes(), pair._operation(src, dst, receipt['intent_sha256']))
        # After rollback the original direction is possible again, but the
        # confirmed attempt on this APP must still fence a duplicate.
        dst = receipts[0]['intent']['target']['version']
        with self.assertRaises(FileExistsError), switch(app_fd, fd, dst, self.fail, self.fail,
                rebound=rebound, intent_sha256=receipts[0]['intent_sha256']):
            self.fail('repeated confirmed switch')
        return pair._digest(reading)

    def restart_after_checkout(self, prepared, receipts, app, registry, writer, switch, intent, proof, phase,
                               save, recover, handoff=None):
        ready, candidate = prepared.pair, prepared.candidate
        version = intent['active']['version']
        active, retained = ready.current.expected, ready.successor.expected
        if version != active.receipt[2]:
            active, retained = retained, active
        # The harness predates both processes. No private digest, descriptor,
        # captured state or acknowledgement travels from one process to the next.
        context = dict(active_version=version, publisher_sha256=intent['publisher_sha256'], read_intent=lambda: intent)
        installation = app.parent / 'installation'
        pending = app.parent / 'installation.pending'
        result = app.parent / 'public-result.json'

        def interrupt():
            with writer() as (app_fd, fd):
                self.assertEqual(self.roundtrip(ready, receipts, app, registry, app_fd, fd, switch, proof),
                                 pair._digest(proof[phase]))
                observed, confirmed = save(prepared, app_fd, fd, **context)
                self.assertNotIn(confirmed, json.dumps(observed))
                self.assertNotIn((app.parent / 'publisher/spent/checkpoint').read_text(), json.dumps(observed))
                ui.git(app, 'checkout', '-q', '--detach', candidate)
                # Stand-in for the original installer's independent trusted
                # result. A completed checkpoint alone cannot attest a checkout.
                record = fixture_record(candidate, '12')
                seal = pair._digest(dict(record_sha256=pair._digest(record), completion_sha256=confirmed))
                with open(pending, 'xb', opener=lambda name, flags: os.open(name, flags, 0o600)) as stream:
                    self.assertEqual(stream.write(seal.encode('ascii')), 64)
                    stream.flush()
                    os.fsync(stream.fileno())
                pair._sync_dir(app.parent)
                # Never replace an existing result. Both names are refused
                # until the original pending entry has gone away.
                os.link(pending, installation)
                pair._sync_dir(app.parent)
                pending.unlink()
                pair._sync_dir(app.parent)
                if handoff:
                    handoff(dict(**self.review_inputs, source=self.repo.name, tree=app.parent.name,
                                 intent=intent, record=record, seal=seal, reading=pair._digest(proof[phase])))
                os._exit(75)

        def restart():
            self.assertEqual(ui.git(app, 'rev-parse', 'HEAD').decode().strip(), candidate)
            rebuilt = self.rebuild_reviewed_pair().prepare_next_core(app, candidate)
            with writer() as (app_fd, fd), patch.object(ui, 'git', side_effect=AssertionError('Git on resume')):
                with self.assertRaisesRegex(ValueError, 'changed Manager3 checkout'):
                    save(rebuilt, app_fd, fd, **context)
                after = pair._read_versions(app, fd, registry, active, retained)
                self.assertEqual(after, proof[phase])
                rebound = self.rebind(rebuilt, receipts, app, registry, app_fd, fd, switch, proof,
                                      checkpoint=(recover, lambda: self.installation_seal(app)))
            wire = json.dumps(dict(after_sha256=pair._digest(after), rebind=rebound))
            for path in (installation, app.parent / 'publisher/spent/checkpoint', app.parent / 'publisher-receipts/ack'):
                self.assertNotIn(path.read_text(), wire)
            result.write_text(wire)

        if handoff:
            interrupt()  # The entire test interpreter exits, including its fixture owner.
        owner = self.publisher_process(interrupt, 75)
        continuation = self.publisher_process(restart, 0)
        self.assertNotEqual(owner.pid, continuation.pid)
        return dict(active=version, retained=retained.receipt[2], publisher_exit=owner.exitcode,
                    intent_sha256=pair._digest(intent), before_sha256=pair._digest(proof[phase]),
                    **json.loads(result.read_text()))

    def rebind(self, prepared, receipts, app, registry, app_fd, fd, switch, proof, *, captured=None, checkpoint=None):
        candidate, old = prepared.candidate, prepared.pair
        record = fixture_record(candidate, '12')
        previous = dict(receipts[0]['intent'], operation='retain_manager3_pair', candidate=candidate)
        previous['retained'] = previous.pop('target')
        active = previous['active']['version']
        target = receipts[0]['intent']['target']['version']
        history = registry.parent / 'manager3-ui-operations'
        originals = {f: (pair._identity(f), f.read_bytes()) for f in history.glob('confirmed-*/operation.json')}
        self.assertEqual(len(originals), 2)
        if captured:
            self.assertEqual(captured.checkout_sha256, pair._digest(previous))
            publisher = pair._digest(['new APP', candidate, active])
            operation = 'rebind_manager3_pair'
        else:
            publisher = previous['publisher_sha256']
            operation = 'resume_manager3_pair'
        intent = dict(receipts[0]['intent'], installed=candidate, record_sha256=pair._digest(record),
                      publisher_sha256=publisher, operation=operation, checkout_sha256=pair._digest(previous))
        intent['retained'] = intent.pop('target')

        def bind(inner=fd, **changes):
            args = dict(monitor=app.parent / 'monitor.jsonl', app_fd=app_fd,
                        record_digest=pair._digest(record), read_record=lambda: record,
                        publisher_sha256=publisher, read_intent=lambda: intent)
            if captured:
                return captured.rebind(app, inner, **{**args, **changes})
            args.update(active_version=active)
            if 'read_checkpoint' in changes:
                return prepared.resume_after_checkout(app, inner, **{**args, **changes})
            recover, read_seal = checkpoint
            del args['monitor']
            args['read_seal'] = read_seal
            return recover(prepared, fd=inner, **{**args, **changes})

        if checkpoint:
            private = (app.parent / 'publisher/spent/checkpoint').read_text()
            _, read_seal = checkpoint
            ack = read_seal()
            receipt = (app.parent / 'publisher-receipts/ack').read_text()
            for bad in (None, private, receipt, pair._digest(previous), pair._digest(intent), '0' * 64):
                with self.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                    bind(read_seal=iter((ack, bad)).__next__)
            # A different successful run at the same SHA with an updated
            # intent still lacks this installer's original completion proof.
            another = fixture_record(candidate, '13')
            other_digest = pair._digest(another)
            with self.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                bind(read_intent=lambda: dict(intent, record_sha256=other_digest),
                     read_record=lambda: another, record_digest=other_digest)
            with self.assertRaisesRegex(ValueError, 'missing private'):
                bind(read_checkpoint=None)
            for bad in (None, pair._digest(previous), pair._digest(intent), '0' * 64):
                with self.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                    bind(read_checkpoint=iter((private, bad)).__next__)
            with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                bind(read_intent=lambda: dict(intent, operation='rebind_manager3_pair'))
            # A replacement publisher cannot substitute even matching decisions.
            changed = '1' * 64
            other = dict(intent, publisher_sha256=changed,
                         checkout_sha256=pair._digest(dict(previous, publisher_sha256=changed)))
            with self.assertRaisesRegex(ValueError, 'private Manager3 checkpoint'):
                bind(publisher_sha256=changed, read_intent=lambda: other)
            self.assertFalse((history / 'pending').exists())
        for stale in (previous, receipts[0]['intent'], dict(intent, revoked=True),
                      dict(intent, checkout_sha256='0' * 64), dict(intent, retained=intent['active'])):
            with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                bind(read_intent=iter((intent, stale)).__next__)
        for invalid in (fixture_record(self.base), dict(record, smoke='failure')):
            with self.assertRaisesRegex(ValueError, 'installation receipt'):
                bind(read_record=lambda: invalid, record_digest=pair._digest(invalid))
        with self.assertRaisesRegex(ValueError, 'installation receipt'):
            bind(read_record=lambda: fixture_record(candidate, '13'))
        # Opening the same inodes again cannot inherit the publisher's locks.
        with (app.parent / 'monitor.jsonl').open('rb') as other, self.assertRaisesRegex(ValueError, 'exclusive'):
            bind(app_fd=other.fileno())
        with (registry / 'operation.lock').open('rb') as other, self.assertRaisesRegex(ValueError, 'exclusive'):
            bind(inner=other.fileno())
        rebound = bind()
        self.assertEqual(rebound.rebind_sha256, pair._digest(intent))
        for a, b in ((old.current, rebound.current), (old.successor, rebound.successor)):
            self.assertEqual(b.expected, pair.replace(a.expected, installed=candidate))
            self.assertEqual(b.record_digest, pair._digest(record))
            with self.assertRaisesRegex(ValueError, 'installed base'):
                b.first_switch(app, fd)
        with self.assertRaisesRegex(ValueError, 'missing Manager3 pair rebind'):
            pair.replace(rebound, rebind_sha256=None).observe(app, fd, active_version=active)
        observed = rebound.observe(app, fd, active_version=active)
        fresh = []
        for receipt in receipts:
            prior = receipt['intent']
            updated = dict(prior, installed=candidate, record_sha256=pair._digest(record),
                           publisher_sha256=pair._digest(['switch', candidate, prior['active']]),
                           rebind_sha256=pair._digest(intent))
            fresh.append(dict(receipt, intent=updated, intent_sha256=pair._digest(updated)))
        for stale in (receipts[0]['intent'], previous, intent,
                      dict(fresh[0]['intent'], rebind_sha256='0' * 64)):
            with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                rebound.check_before_write(app, fd, observed, active_version=active, target_version=target,
                    publisher_sha256=stale['publisher_sha256'], read_intent=lambda: stale)
        restored = self.roundtrip(rebound, fresh, app, registry, app_fd, fd, switch, proof)
        for f, evidence in originals.items():
            self.assertEqual((pair._identity(f), f.read_bytes()), evidence)
        self.assertEqual(len(list(history.glob('confirmed-*/operation.json'))), 4)
        # Even an exact rollback restores bytes, not checkout continuity.
        with self.assertRaisesRegex(ValueError, 'across checkout'):
            bind()
        (history / 'available').rename(history / 'pending')
        with self.assertRaisesRegex(ValueError, 'pending Manager3 attempt'):
            bind()
        return dict(intent=intent, rebind_sha256=rebound.rebind_sha256, restored_sha256=restored,
                    switches=[r['intent_sha256'] for r in fresh], preserved_confirmations=len(originals))

    def challenge_core(self, check, intent, switch, registry, app_fd, fd):
        for changed in (switch, dict(intent, revoked=True), dict(intent, candidate=self.base),
                        dict(intent, retained=intent['active'])):
            with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                check(iter((intent, changed)).__next__)
        for locked in (fd, app_fd):
            fcntl.flock(locked, fcntl.LOCK_UN)
            with self.assertRaisesRegex(ValueError, 'exclusive'):
                check(lambda: intent)
            fcntl.flock(locked, fcntl.LOCK_EX | fcntl.LOCK_NB)
        with self.assertRaisesRegex(ValueError, 'distinct APP'):
            check(lambda: intent, fd, registry / 'operation.lock')
        history = registry.parent / 'manager3-ui-operations'
        pending = history / 'pending'
        available = history / 'available'
        available.rename(pending)
        with self.assertRaisesRegex(ValueError, 'pending'):
            check(lambda: intent)
        pending.rename(available)

        def interrupt():
            yield intent
            pending.mkdir()
            yield intent

        with self.assertRaisesRegex(ValueError, 'pending'):
            check(interrupt().__next__)
        pending.rmdir()

        def replace_available():
            yield intent
            available.rename(history / 'old')
            available.mkdir()
            yield intent

        with self.assertRaisesRegex(ValueError, 'changed Manager3 operation history'):
            check(replace_available().__next__)

        def replace_retained():
            yield intent
            standby = registry / intent['retained']['version'] / 'reader.js'
            copy = registry.parent / 'copy'
            copy.write_bytes(standby.read_bytes())
            copy.replace(standby)
            yield intent

        with self.assertRaisesRegex(ValueError, 'stale received'):
            check(replace_retained().__next__)

    def test_received_switch_roundtrip(self):
        result = self.received_receipts(switch=True)
        self.assertEqual(result['readings'][0], result['readings'][2])
        self.assertEqual(set(result['unknown']), {'before', 'after', 'readback'})
        self.assertEqual(set(result['restarts']), {'switch', 'rollback'})
        for cases in result['restarts'].values():
            self.assertEqual(set(cases), {'before', 'after', 'readback', 'ack'})

    def transition(self, ready, receipt, app, registry, fd, active, target, case):
        src, dst = active.receipt[2], target.receipt[2]
        observed = ready.observe(app, fd, active_version=src)
        intent = receipt['intent']
        calls = []

        def decision():
            calls.append(1)
            if (case, len(calls)) in (('late_revocation', 3), ('ack_revocation', 4)):
                return dict(intent, revoked=True)
            if len(calls) == 2:
                if case == 'revoked':
                    return dict(intent, revoked=True)
                if case == 'core':
                    (app / 'services/Manager3ReadHttp.php').write_bytes(b'changed')
            return intent

        def check(version):
            checked = ready.check_before_write(
                app, fd, observed, active_version=src, target_version=version,
                publisher_sha256=intent['publisher_sha256'], read_intent=decision)
            self.assertEqual(checked, receipt)
            return checked

        def verify():
            state = ready.observe(app, fd, active_version=dst)
            result = pair._read_versions(app, fd, registry, target, active)
            ready.recheck(app, fd, state, active_version=dst)
            return result

        return check, verify, decision

    def restart(self, ready, receipt, active, target, case, before, after):
        # Only the fixture owner survives. Sibling processes inherit no open
        # lock, observed state or result from the other process.
        with pair._disposable_registry() as (app, registry, writer, switch, reconcile):
            self.install_pair(ready, app, registry)
            src, dst = active.receipt[2], target.receipt[2]
            pointer = registry / 'current'
            pointer.symlink_to(registry / src)
            lock = registry / 'operation.lock'
            original_lock = pair._identity(lock)
            expected = before if case == 'before' else after

            def interrupt(app_fd, fd):
                check, verify, decision = self.transition(ready, receipt, app, registry, fd, active, target, case)
                replace, observe = Path.replace, pair.page._observe

                def write(path, dest):
                    self.assertEqual(dest, pointer)
                    if case == 'before':
                        os._exit(75)
                    replace(path, dest)
                    if case == 'after':
                        os._exit(75)

                def read(*args):
                    visible = observe(*args)
                    if case == 'readback':
                        os._exit(75)
                    return visible

                with patch.object(Path, 'replace', write), patch.object(pair.page, '_observe', read):
                    with switch(app_fd, fd, dst, check, verify, intent_sha256=receipt['intent_sha256'],
                                read_intent=decision) as (checked, result):
                        self.assertEqual(checked, receipt)
                        self.assertEqual(result, after)
                        self.assertEqual(case, 'ack')
                        os._exit(75)

            def inspect(app_fd, fd):
                self.assertFalse((app.parent / 'unconfirmed').exists())
                identity = pair._identity(pointer)
                journal = registry.parent / 'manager3-ui-operations/pending/operation.json'
                attempt = pair._identity(journal)
                intent = receipt['intent']
                self.assertEqual(json.loads(journal.read_bytes()), dict(schema='anytour.manager3-ui-attempt.v1',
                    active=src, target=dst, intent_sha256=pair._digest(intent)))
                evidence = dict(active_version=src, target_version=dst, publisher_sha256=intent['publisher_sha256'])

                def blocked():
                    for version in (dst, src):
                        with self.assertRaises(FileExistsError), switch(app_fd, fd, version, self.fail, self.fail):
                            self.fail('unconfirmed switch accepted')
                    self.assertEqual(pair._identity(pointer), identity)

                blocked()
                decisions = iter((intent, intent))
                result = reconcile(app_fd, fd, ready, read_intent=decisions.__next__, **evidence)
                self.assertIsNone(next(decisions, None))
                self.assertEqual(result, dict(phase='unconfirmed_observation_only',
                    observed=expected['version'], readings_sha256=pair._digest(expected),
                    intent_sha256=receipt['intent_sha256'], journal_sha256=sha256(journal.read_bytes()).hexdigest(),
                    manager3_admitted=False, perform_actions=False))
                self.assertEqual(pair._identity(journal), attempt)
                blocked()
                if case == 'ack':
                    self.challenge_recovery(app, app_fd, fd, ready, reconcile, journal, intent, evidence, blocked)
                sender.send(dict(**result, staging_discarded=True, retry_blocked=True, reverse_blocked=True))

            def run(worker):
                with writer() as locks, patch.object(ui, 'git', side_effect=AssertionError('Git inside lock')):
                    worker(*locks)

            context = multiprocessing.get_context('fork')
            receiver, sender = context.Pipe(duplex=False)
            with receiver, sender:
                for worker, status in ((interrupt, 75), (inspect, 0)):
                    process = context.Process(target=run, args=(worker,))
                    process.start()
                    process.join(30)
                    if process.is_alive():
                        process.kill()
                        process.join()
                        self.fail('fixture process timed out')
                    self.assertEqual(process.exitcode, status, (case, worker.__name__))
                    self.assertEqual(pair._identity(lock), original_lock)
                    if worker == interrupt:
                        # Drop all staging evidence. Keep only the installed
                        # pair, private journal and publisher's independent pins.
                        shutil.rmtree(app.parent / 'unconfirmed')
                self.assertTrue(receiver.poll())
                return receiver.recv()

    def challenge_recovery(self, app, app_fd, fd, ready, reconcile, journal, intent, evidence, blocked):
        def inspect(read=lambda: intent, **changes):
            return reconcile(app_fd, fd, ready, read_intent=read, **{**evidence, **changes})

        # Neither another publisher nor the exact opposite authorized intent
        # can explain the unknown outcome, even with both versions installed.
        changed = dict(intent, publisher_sha256='0' * 64)
        reversed_intent = dict(intent, active=intent['target'], target=intent['active'])
        with self.assertRaisesRegex(ValueError, 'different Manager3 bytes'):
            inspect(lambda: changed, publisher_sha256=changed['publisher_sha256'])
        with self.assertRaisesRegex(ValueError, 'different Manager3 bytes'):
            inspect(lambda: reversed_intent, active_version=evidence['target_version'],
                    target_version=evidence['active_version'])
        for stale in (None, dict(intent, revoked=True)):
            with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                inspect(iter((intent, stale)).__next__)

        def during_readback(action):
            def decide():
                yield intent
                action()
                yield intent
            inspect(decide().__next__)

        for locked in (fd, app_fd):
            with self.assertRaisesRegex(ValueError, 'exclusive'):
                during_readback(lambda: fcntl.flock(locked, fcntl.LOCK_UN))
            fcntl.flock(locked, fcntl.LOCK_EX | fcntl.LOCK_NB)
        core = app / 'services/Manager3ReadHttp.php'
        original = core.read_bytes()
        with self.assertRaisesRegex(ValueError, 'different Manager3 bytes'):
            during_readback(lambda: core.write_bytes(b'changed'))
        core.write_bytes(original)
        wire = journal.read_bytes()
        replacement = journal.with_name('replacement')
        replacement.write_bytes(wire)
        with self.assertRaisesRegex(ValueError, 'changed Manager3 journal'):
            during_readback(lambda: replacement.replace(journal))
        journal.write_bytes(wire[:-1])
        with self.assertRaisesRegex(ValueError, 'different Manager3 bytes'):
            inspect()
        blocked()
        shutil.rmtree(journal.parent)
        with self.assertRaises(FileNotFoundError):
            inspect()
        blocked()

    def test_app_checkout_owns_window_first(self):
        with pair._disposable_registry() as (app, registry, writer, _, _):
            journal = app.parent / 'monitor.jsonl'
            guard = monitor.DeployMonitorLockRegression().guard(journal, wait=0)
            with subprocess.Popen(['bash', '-c', guard + '\nread -r -t 5 release'],
                                  stdin=subprocess.PIPE, stdout=subprocess.PIPE) as owner:
                try:
                    self.assertIn(b'lock=waiting', owner.stdout.readline())
                    self.assertIn(b'lock=acquired', owner.stdout.readline())
                    with self.assertRaises(BlockingIOError), writer():
                        self.fail('entered during APP checkout')
                    self.assertFalse((registry.parent / 'manager3-ui-operations/pending').exists())
                finally:
                    owner.communicate(b'release\n', timeout=6)
                self.assertEqual(owner.returncode, 0)
            with writer():
                self.assertEqual(journal.read_bytes(), b'')

    def contend(self, app, registry, writer, operation, receipt, readings):
        # Run the real checkout mutex in a separate process. The existing
        # regression substitutes only the synthetic journal path and timeout.
        journal = app.parent / 'monitor.jsonl'
        guard = monitor.DeployMonitorLockRegression().guard(journal, wait=0)
        phases = []
        replace, observe = Path.replace, pair.page._observe

        def blocked(phase):
            competing = subprocess.run(['bash', '-c', guard], capture_output=True, timeout=5)
            self.assertEqual(competing.returncode, 75, competing.stderr)
            with self.assertRaises(BlockingIOError), writer():
                self.fail('second Manager3 writer entered')
            phases.append(dict(phase=phase, app_exit=competing.returncode, second_manager3_blocked=True))

        def write(path, dest):
            self.assertEqual(dest, registry / 'current')
            blocked('replace')
            return replace(path, dest)

        def read(*args):
            # Prove the inner lock is actually free here.
            with (registry / 'operation.lock').open('rb') as other:
                fcntl.flock(other, fcntl.LOCK_EX | fcntl.LOCK_NB)
            blocked('php')
            return observe(*args)

        with patch.object(Path, 'replace', write), patch.object(pair.page, '_observe', read):
            with operation as (checked, result):
                self.assertEqual(checked, receipt)
                readings.append(result)
                blocked('ack')
        self.assertEqual([event['phase'] for event in phases], ['replace', 'php', 'ack'])
        return phases

    def switch_receipt(self, ready, receipts, proof):
        readings, unknown, refused = [], {}, []
        conflicts, unconfirmed = [], []
        first, second = ready.current.expected, ready.successor.expected
        for case in ('success', 'revoked', 'core', 'before', 'after', 'readback', 'lock', 'sync', 'intent',
                     'late_revocation', 'ack_revocation', 'app_lock', 'app_replaced', 'app_ack'):
            with pair._disposable_registry() as (app, registry, writer, switch, _):
                self.install_pair(ready, app, registry)
                pointer = registry / 'current'
                pointer.symlink_to(registry / first.receipt[2])
                with writer() as (app_fd, fd), patch.object(ui, 'git', side_effect=AssertionError('Git inside lock')):
                    if case == 'lock':
                        for locked in (fd, app_fd):
                            fcntl.flock(locked, fcntl.LOCK_UN)
                            with self.assertRaisesRegex(ValueError, 'exclusive'), switch(
                                    app_fd, fd, second.receipt[2], self.fail, self.fail):
                                self.fail('unlocked switch accepted')
                            self.assertFalse((app.parent / 'unconfirmed').exists())
                            fcntl.flock(locked, fcntl.LOCK_EX | fcntl.LOCK_NB)
                    if case == 'success':
                        readings.append(pair._read_versions(app, fd, registry, first, second))
                    for receipt, active, target in zip(receipts, (first, second), (second, first)):
                        src, dst = active.receipt[2], target.receipt[2]
                        check, verify, decision = self.transition(ready, receipt, app, registry, fd, active, target, case)
                        digest = '0' * 64 if case == 'intent' else receipt['intent_sha256']
                        operation = switch(app_fd, fd, dst, check, verify, intent_sha256=digest, read_intent=decision)
                        if case in ('sync', 'intent'):
                            if case == 'sync':
                                with patch.object(os, 'fsync', side_effect=OSError('journal sync')), \
                                        self.assertRaisesRegex(OSError, 'journal sync'), operation:
                                    self.fail('unsynced journal accepted')
                            else:
                                with self.assertRaisesRegex(ValueError, 'different Manager3 journal intent'), operation:
                                    self.fail('unbound journal accepted')
                            self.assertEqual(pointer.readlink(), registry / src)
                            for version in (dst, src):
                                with self.assertRaises(FileExistsError), switch(app_fd, fd, version, self.fail, self.fail):
                                    self.fail('failed journal accepted')
                            break
                        if case == 'success':
                            phases = self.contend(app, registry, writer, operation, receipt, readings)
                            conflicts.append(phases)
                            with self.assertRaises(FileExistsError), switch(app_fd, fd, dst, self.fail, self.fail):
                                self.fail('duplicate switch accepted')
                            continue
                        if case in ('app_lock', 'app_replaced'):
                            def lose_app(*args):
                                observation = check(*args)
                                if case == 'app_lock':
                                    fcntl.flock(app_fd, fcntl.LOCK_UN)
                                else:
                                    path = app.parent / 'monitor.jsonl'
                                    path.rename(path.with_suffix('.old'))
                                    path.touch()
                                return observation

                            with self.assertRaisesRegex(ValueError, 'APP lock'), switch(
                                    app_fd, fd, dst, lose_app, verify, intent_sha256=digest, read_intent=decision):
                                self.fail('APP lock lost before replacement')
                            self.assertEqual(pointer.readlink(), registry / src)
                            refused.append(case)
                            break
                        if case in ('revoked', 'core', 'late_revocation'):
                            reason = 'different' if case == 'core' else 'stale Manager3 publisher'
                            with self.assertRaisesRegex(ValueError, reason), operation:
                                self.fail('stale switch accepted')
                            self.assertEqual(pointer.readlink(), registry / src)
                            refused.append(case)
                            break
                        if case in ('lock', 'app_ack', 'ack_revocation'):
                            lost = fd if case == 'lock' else app_fd
                            reason = 'stale Manager3 publisher' if case == 'ack_revocation' else 'exclusive'
                            with self.assertRaisesRegex(ValueError, reason), operation:
                                if case != 'ack_revocation':
                                    fcntl.flock(lost, fcntl.LOCK_UN)
                            fcntl.flock(lost, fcntl.LOCK_EX | fcntl.LOCK_NB)
                            for version in (src, dst):
                                with self.assertRaises(FileExistsError), switch(app_fd, fd, version, self.fail, self.fail):
                                    self.fail('lost lock accepted')
                            self.assertEqual(pointer.readlink(), registry / dst)
                            unconfirmed.append(case)
                            break
                        replace = Path.replace

                        def interrupted(path, dest):
                            if case == 'after':
                                replace(path, dest)
                            raise OSError('unknown result')

                        if case == 'readback':
                            fault = patch.object(pair.page, '_observe', side_effect=OSError('unknown readback'))
                        else:
                            fault = patch.object(Path, 'replace', interrupted)
                        with fault, self.assertRaisesRegex(OSError, 'unknown'), operation:
                            self.fail('fault ignored')
                        for version in (dst, src):
                            with self.assertRaises(FileExistsError), switch(app_fd, fd, version, self.fail, self.fail):
                                self.fail('unconfirmed switch accepted')
                        version = src if case == 'before' else dst
                        ready.observe(app, fd, active_version=version)
                        unknown[case] = dict(observed=version, retry_blocked=True, rollback_blocked=True)
                        break
        self.assertEqual(readings, [proof[key] for key in ('before', 'switched', 'restored')])
        for asset in ('reader.css', 'reader.js', 'manager3.js'):
            self.assertNotEqual(readings[0]['assets'][asset], readings[1]['assets'][asset])
        restarts = {}
        for direction, receipt, active, target, before, after in (
                ('switch', receipts[0], first, second, readings[0], readings[1]),
                ('rollback', receipts[1], second, first, readings[1], readings[2])):
            restarts[direction] = {case: self.restart(ready, receipt, active, target, case, before, after)
                                   for case in ('before', 'after', 'readback', 'ack')}
        return dict(synthetic=True, manager3_admitted=False, perform_actions=False, readings=readings, restarts=restarts,
                    unknown=unknown, refused=refused, checks=receipts, core_sha256=proof['core_sha256'],
                    app_conflicts=conflicts, unconfirmed_at_ack=unconfirmed)

    def check_publisher(self, ready, app, fd, fresh, active, target, record, digest, registry):
        def side(pin):
            return {key: pin[key] for key in ('source', 'version', 'merge', 'review_sha256')}

        publisher = sha256(('local publisher fixture ' + active['version']).encode()).hexdigest()
        intent = dict(publisher_sha256=publisher, fixture_sha256=digest, installed=self.base,
                      record_sha256=pair._digest(record), active=side(active), target=side(target), revoked=False)

        def check(read, **change):
            args = dict(active_version=active['version'], target_version=target['version'],
                        publisher_sha256=publisher, read_intent=read)
            return ready.check_before_write(app, fd, fresh, **{**args, **change})

        with self.assertRaisesRegex(ValueError, 'invalid Manager3 publisher'):
            check(None)
        with self.assertRaisesRegex(ValueError, 'invalid Manager3 transition'):
            check(lambda: intent, target_version=active['version'])
        with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
            check(lambda: intent, publisher_sha256='0' * 64)
        changes = dict(missing=None, revoked=dict(intent, revoked=True), malformed=dict(intent, revoked=0),
                       owner=dict(intent, publisher_sha256='0' * 64), install=dict(intent, record_sha256='0' * 64),
                       reversed=dict(intent, active=side(target), target=side(active)),
                       review=dict(intent, target=dict(side(target), review_sha256='0' * 64)),
                       unknown=dict(intent, extra=True))
        for reason, changed in changes.items():
            with self.subTest(reason=reason), self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                check(iter((intent, changed)).__next__)
        decisions = iter((intent, intent))
        receipt = check(decisions.__next__)
        self.assertIsNone(next(decisions, None))
        self.assertEqual(receipt, dict(phase='before_write_observation_only', intent=intent,
                                       intent_sha256=pair._digest(intent), manager3_admitted=False,
                                       perform_actions=False))
        # A last-minute pending operation must stop the check even if the
        # same publisher still returns its original decision.
        pending = registry / 'pending.json'
        calls = []

        def interrupted():
            calls.append(1)
            if len(calls) == 2:
                pending.write_text('{}')
            return intent

        self.assertFalse(pending.exists())
        with self.assertRaisesRegex(ValueError, 'pending'):
            check(interrupted)
        self.assertEqual(pending.read_text(), '{}')
        return receipt

    def test_other_diff_refused_before_staging(self):
        with patch.object(pair.page, '_observe', side_effect=AssertionError('unexpected rehearsal')):
            for name, reason in ((self.module, 'different Manager3 source'),
                                 (ui.STYLES['manager3.css'], 'incomplete Manager3 source'),
                                 ('services/Manager3ReadHttp.php', 'unverified Manager3 scope')):
                self.local.git('checkout', '-q', '--detach', self.review_b)
                wrong = self.local.commit(name)
                with self.subTest(name=name), self.assertRaisesRegex(ValueError, reason):
                    pair.rehearse(self.repo, self.base, self.first, self.second,
                                  current_reviewed=self.review_a, next_reviewed=wrong)
            with self.assertRaisesRegex(ValueError, 'incomplete Manager3 source'):
                pair.rehearse(self.repo, self.base, self.first, self.second,
                              current_reviewed=self.review_b, next_reviewed=self.review_b)

    def test_review_cannot_supply_a_different_asset_snapshot(self):
        observe = pair.observe_source

        def changed(*args):
            result = observe(*args)
            if result['reviewed'] == self.review_b:
                result['assets']['reader.js'] = '0' * 64
            return result

        with patch.object(pair, 'observe_source', changed), self.assertRaisesRegex(ValueError, 'review snapshot'):
            self.run_pair()

    def test_reverted_hidden_php_is_not_a_reviewed_static_history(self):
        for branch in ('reviewed', 'source'):
            initial = self.review_b if branch == 'reviewed' else self.second[0]
            self.local.git('checkout', '-q', '--detach', initial)
            endpoint = 'services/Manager3ReadHttp.php'
            self.local.commit(endpoint)
            self.local.git('restore', '--source', initial, '--', endpoint)
            masked = self.local.commit()
            self.assertEqual(self.local.git('diff', '--name-only', initial, masked), '')
            second = self.second if branch == 'reviewed' else (masked, self.second[1])
            review = masked if branch == 'reviewed' else self.review_b
            with self.subTest(branch=branch), self.assertRaisesRegex(ValueError, 'unverified Manager3 scope'):
                pair.rehearse(self.repo, self.base, self.first, second,
                              current_reviewed=self.review_a, next_reviewed=review)

    def test_unrelated_review_chain_with_identical_bytes(self):
        self.local.git('checkout', '-q', '--detach', self.second[0])
        independent = self.local.commit(self.spec, body=b'\n/* fixture */\n' * 2)
        self.assertEqual(self.local.git('diff', '--name-only', self.review_b, independent), '')
        self.review_b = independent
        with self.assertRaisesRegex(ValueError, 'stale Manager3 review'):
            self.run_pair()

    def test_stale_or_unverified_source(self):
        wrong = (self.second[0], self.first[1])
        with self.assertRaisesRegex(ValueError, 'unexpected Manager3 receipt'):
            self.rehearse(self.first, wrong)
        with self.assertRaisesRegex(ValueError, 'unchanged'):
            self.rehearse(self.first, self.first)
        with self.assertRaisesRegex(ValueError, 'stale'):
            self.rehearse(self.second, self.first)
        mixed = self.local.commit('services/Manager3ReadHttp.php')
        with self.assertRaisesRegex(ValueError, 'manager3_requires_core'):
            self.rehearse(self.first, (mixed, self.second[1]))
        self.local.git('checkout', '-q', '--detach', self.base)
        branch = self.pin(self.local.commit(ui.STYLES['manager3.css']))
        with self.assertRaisesRegex(ValueError, 'stale'):
            self.rehearse(self.first, branch)

    def test_reader_cannot_hide_a_reverted_module(self):
        self.local.git('restore', '--source', self.base, '--', self.module)
        dropped = self.pin(self.local.commit())
        with self.assertRaisesRegex(ValueError, 'implicit Manager3 input rollback'):
            self.rehearse(self.first, dropped)

    def test_import_format_cannot_hide_bundled_reader_rollback(self):
        self.local.git('checkout', '-q', '--detach', self.base)
        inbox = ui.INTERFACE['reader.js']
        path = self.repo / inbox
        bundled = path.read_bytes()
        first = self.pin(self.local.commit(inbox))
        active = path.read_bytes()
        for restore in (True, False):
            self.local.git('checkout', '-q', '--detach', first[0])
            raw = bundled if restore else active
            edited = raw.replace(b'import {', b'import { ', 1)
            self.assertNotEqual(raw, edited)
            path.write_bytes(edited)
            second = self.pin(self.local.commit(ui.STYLES['reader.css']))
            self.review_a, self.review_b = first[0], second[0]
            if restore:
                with self.assertRaisesRegex(ValueError, 'implicit Manager3 asset rollback'):
                    self.rehearse(first, second)
            else:
                proof = self.rehearse(first, second)
                self.assertEqual(proof['before'], proof['restored'])
                self.assertEqual(proof['before']['assets']['reader.js'],
                                 proof['switched']['assets']['reader.js'])

    def test_recheck_both_directories_and_installed_api_before_rollback(self):
        observe = pair.page._observe
        for target in ('api', 'services/ManagerRequestContext.php',
                       'services/ManagerConversationAccessPolicy.php', 'standby', 'current'):
            seen = []

            def drift(app, files, version):
                seen.append(version)
                result = observe(app, files, version)
                if version == self.second[1]:
                    registry = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
                    if target == 'api':
                        path = app / 'services/Manager3ReadHttp.php'
                        path.write_bytes(path.read_bytes() + b' ')
                    elif target.startswith('services/'):
                        (app / target).write_bytes((fixtures.ROOT / target).read_bytes() + b' ')
                    elif target == 'standby':
                        path = registry / self.first[1] / 'reader.js'
                        copy = app.parent / 'copy'
                        copy.write_bytes(path.read_bytes())
                        copy.replace(path)
                    else:
                        replacement = app.parent / 'replacement'
                        replacement.symlink_to(registry / version)
                        replacement.replace(registry / 'current')
                return result

            with self.subTest(target=target), patch.object(pair.page, '_observe', drift):
                with self.assertRaisesRegex(ValueError, 'different|stale'):
                    self.run_pair()
                self.assertEqual(seen, [self.first[1], self.second[1]])

    def test_wrong_bytes_on_previously_open_page(self):
        read = pair.page._php

        def corrupt(app, url=None):
            data = read(app, url)
            if url and 'asset=reader.js' in url and url.endswith(self.first[1]):
                root = app.parent / 'max-search-bot-private-logs' / 'manager3-ui-releases'
                if (root / 'current').readlink().name == self.second[1]:
                    return data + b' '
            return data

        with patch.object(pair.page, '_php', corrupt), self.assertRaisesRegex(ValueError, 'lost retained'):
            self.run_pair()


class Restart(unittest.TestCase):
    def test_recovery_decision_requires_fresh_independent_confirmation(self):
        intent = dict(operation='resume_manager3_pair', revoked=False)
        cache = dict(nonce='test', installation='fixture', intent=intent)
        replies = []
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        root = Path(directory.name).resolve()
        verify = partial(pair._verified_resume_intent, root=root, identity=pair._private_directory(root))

        def confirm(challenge):
            reply = dict(challenge=challenge, decision_sha256=pair._digest(cache), revoked=False)
            replies.append(reply)
            return reply

        self.assertEqual(verify(cache, confirm), intent)
        with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
            verify(cache, lambda _: replies[0])
        for status in (None, True, 0, 'false'):
            with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                verify(cache, lambda token: dict(confirm(token), revoked=status))
        for operation in ('retain_manager3_pair', 'rebind_manager3_pair', None):
            cache['intent'] = dict(intent, operation=operation)
            with self.assertRaisesRegex(ValueError, 'stale Manager3 publisher'):
                verify(cache, confirm)

    def test_prior_reader_cannot_use_a_replaced_root(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve() / 'volume'
            root.mkdir(mode=0o700)
            old = pair._private_directory(root)
            root.rename(root.parent / 'saved')
            root.mkdir(mode=0o700)
            with self.assertRaisesRegex(ValueError, 'changed Manager3 recovery root'):
                pair._verified_resume_intent({}, self.fail, root=root, identity=old)

    def test_owner_never_reissues_or_recovers_an_unfinished_grant(self):
        import manager3_pair_restart as restart
        digest = 'a' * 64
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve()
            sync = pair._sync_dir

            def interrupt(path):
                if path.name == 'issued':
                    raise OSError('unknown binding sync')
                sync(path)

            with patch.object(pair, '_sync_dir', interrupt), self.assertRaisesRegex(OSError, 'unknown binding sync'):
                restart.issue_owner(root, digest)
            self.assertTrue((root / 'issued/binding').is_file())
            with self.assertRaisesRegex(ValueError, 'incomplete owner decision'):
                restart.owner_reply(root, 'test')
            with patch.object(restart, 'write_once', side_effect=self.fail), self.assertRaises(FileExistsError):
                restart.issue_owner(root, digest)

    def test_owner_stop_survives_lost_marker(self):
        import manager3_pair_restart as restart
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve()
            completion = restart.issue_owner(root, 'a' * 64)
            self.assertIs(restart.owner_reply(root, 'first', completion)['revoked'], False)
            restart.owner_process(root, 'revoke')
            (root / 'issued/revoked').rmdir()
            self.assertIs(restart.owner_reply(root, 'again', completion)['revoked'], True)

    def test_visible_owner_receipt_needs_private_completion_after_restart(self):
        import manager3_pair_restart as restart
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve()
            completion = restart.owner_process(root, 'issue', 'a' * 64)
            seal = restart.read_private(root / 'receipt')
            self.assertNotIn(completion, restart.wire(seal).decode('ascii'))
            for missing in (None, False, '', 'a' * 64, seal['completion_sha256']):
                reply = restart.owner_process(root, 'read', 'first', completion=missing)
                self.assertIs(reply['revoked'], True)
            reply = restart.owner_process(root, 'read', 'again', completion=completion)
            self.assertIs(reply['revoked'], False)

    def test_supervisor_never_reissues_or_trusts_an_unrelated_witness(self):
        import manager3_pair_supervisor as fixture
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve()
            first, second = root / 'first', root / 'second'
            for history in (first, second):
                history.mkdir(mode=0o700)
                fixture.supervisor(history, 'confirmed', 'a' * 64)
                self.assertIs(fixture.supervisor(history, 'read', 'initial')['revoked'], False)
                with (patch.object(Path, 'mkdir', side_effect=self.fail),
                      patch.object(fixture.restart, 'owner_process', side_effect=self.fail),
                      self.assertRaisesRegex(FileExistsError, 'already attempted')):
                    fixture.record(history, 'confirmed', 'a' * 64)
            # Both observations are genuine and cover the identical digest.
            # Only the one for this particular issuance may be used.
            (first / 'witness').rename(root / 'saved')
            self.assertIs(fixture.supervisor(first, 'read', 'missing')['revoked'], True)
            self.assertFalse((first / 'witness').exists())
            (second / 'witness').rename(first / 'witness')
            self.assertIs(fixture.supervisor(first, 'read', 'foreign')['revoked'], True)

    def test_resume_without_original_interpreter(self):
        from manager3_pair_restart import restart_receipt
        proof = restart_receipt(with_volume=True, with_supervisor=True)
        self.assertEqual(len(proof['supervisor_restarts']), 2)
        self.assertEqual(len(proof['receipt_sync']), 2)
        self.assertEqual(len(proof['owner_restarts']), 2)
        self.assertEqual(len(proof['checkouts']), 2)
        self.assertEqual(len(proof['volume']), 2)


if __name__ == '__main__':
    if sys.argv[1:] == ['--supervisor-receipt']:
        from manager3_pair_restart import restart_receipt
        print(json.dumps(restart_receipt(with_recovery=True, with_volume=True, with_supervisor=True), sort_keys=True))
    elif sys.argv[1:] == ['--sync-receipt']:
        from manager3_pair_restart import restart_receipt
        print(json.dumps(restart_receipt(with_recovery=True, with_volume=True, with_sync=True), sort_keys=True))
    elif sys.argv[1:] == ['--owner-receipt']:
        from manager3_pair_restart import restart_receipt
        print(json.dumps(restart_receipt(with_recovery=True, with_volume=True, with_owner=True), sort_keys=True))
    elif sys.argv[1:] == ['--volume-receipt']:
        from manager3_pair_restart import restart_receipt
        print(json.dumps(restart_receipt(with_recovery=True, with_volume=True), sort_keys=True))
    elif sys.argv[1:] == ['--recovery-receipt']:
        from manager3_pair_restart import restart_receipt
        print(json.dumps(restart_receipt(with_recovery=True), sort_keys=True))
    elif sys.argv[1:] == ['--restart-receipt']:
        from manager3_pair_restart import restart_receipt
        print(json.dumps(restart_receipt(), sort_keys=True))
    elif sys.argv[1:] in (['--receipt'], ['--before-write-receipt'], ['--switch-receipt'], ['--core-receipt'],
                        ['--rebind-receipt'], ['--resume-receipt']):
        fixture = Pair()
        try:
            fixture.setUp()
            if sys.argv[1] == '--receipt':
                result = fixture.run_pair()
            elif sys.argv[1] == '--resume-receipt':
                result = fixture.core_receipt(resume=True)
            elif sys.argv[1] in ('--core-receipt', '--rebind-receipt'):
                result = fixture.core_receipt(rebind=sys.argv[1] == '--rebind-receipt')
            elif sys.argv[1] == '--switch-receipt':
                result = fixture.received_receipts(switch=True)
            else:
                forward, rollback = fixture.received_receipts()
                result = dict(synthetic=True, forward=forward, rollback=rollback)
            print(json.dumps(result, sort_keys=True))
        finally:
            fixture.doCleanups()
    else:
        unittest.main()
