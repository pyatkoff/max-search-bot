"""Offline packet fixtures: no provider, database, server, or approval mutations."""
from copy import deepcopy
import hashlib
import importlib.util
import json
import os
import subprocess
from pathlib import Path
from unittest.mock import patch
import tempfile
import unittest
import zipfile

SPEC = importlib.util.spec_from_file_location('ranked_input', Path(__file__).resolve().parents[1] / 'tools/validate_ranked_telegram_input.py')
M = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(M)


def digest(b):
    return hashlib.sha256(b).hexdigest()


def wire(x):
    return json.dumps(x, ensure_ascii=False).encode()


class PacketInspection(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        (self.root / 'config').mkdir()
        self.archive = self.root / 'native.zip'
        self.plan_path = 'config/anytour_packet_plan.json'
        self.index_path = 'config/anytour_packet_index.json'
        self.channel = {'chat_id': '-1001845835645', 'url': 'https://t.me/anytour',
                        'config_version': 2, 'button_text': 'Calculate', 'bot_url': 'https://t.me/anyru_bot'}
        self.photo = {'type': 'image', 'provider': 'telegram', 'reusable_telegram_photo': True,
                      'file_id_sha256': '1' * 64, 'file_unique_id_sha256': '2' * 64}
        source = {'publication_id': 3, 'version_id': 4, 'content_hash': '3' * 64,
                  'state': 'sent', 'post_url': 'https://t.me/any_toour/1', 'hotel_id': 1,
                  'current_token_resolves': True, 'native_claim_held_or_unknown': False, 'attachments': [self.photo]}
        public_source = {'ok': True, 'single_photo': True, 'url': source['post_url'],
                         'caption_sha256': '4' * 64, 'photo_marker_sha256': '5' * 64}
        source['caption_sha256'] = public_source['caption_sha256']
        target = {'ok': True, 'single_photo': True, 'buttons': [], 'url': 'https://t.me/anytour/2',
                  'published_unixtime': 1, 'caption_sha256': '6' * 64, 'photo_marker_sha256': '7' * 64}
        self.row = {'hotel_id': 1, 'source_message_id': '1', 'target_message_id': '2',
                    'preview_ready': True, 'preview_blockers': [], 'source_matches': True,
                    'historical_target_matches': True, 'target_media_lock_free': True,
                    'prior_media_operation_directory_exists': False, 'target_current_pin_matches': False,
                    'existing_large_channel_hotel_registry_matches': [], 'target_native': None,
                    'source_native': source, 'source_public': public_source, 'target_public': target}
        self.native = {'schema': 1, 'issue': 1566, 'ok': True, 'operation': 'hotel_archive_telegram_ranked_registry',
                       'native_run_id': '1', 'native_run_attempt': 1, 'repository_sha': 'a' * 40,
                       'application_sha': 'a' * 40, 'checkpoint_sha256': 'b' * 64,
                       'production_writes': 0, 'provider_writes': 0, 'bot_starts': 0,
                       'price_editor_shared_read_lease': True, 'target_channel': self.channel,
                       'native_channel_rights': {'state': 'ready', 'receipt': {'write_attempts': 0}},
                       'native_public_channel_binding': {'anytour': True, 'any_toour': True}, 'rows': [self.row]}
        self.plan_row = {'hotel_id': 1, 'source_message_id': '1', 'source_publication_id': 3,
                         'source_version_id': 4, 'source_content_hash': '3' * 64,
                         'source_caption_sha256': '4' * 64, 'source_file_id_sha256': '1' * 64,
                         'source_file_unique_id_sha256': '2' * 64, 'source_photo_marker_sha256': '5' * 64,
                         'target_message_id': '2', 'target_published_unixtime': 1,
                         'target_caption_sha256': '6' * 64, 'target_photo_marker_sha256': '7' * 64,
                         'target_config_version': 2, 'button_text': 'Calculate', 'bot_url': 'https://t.me/anyru_bot',
                         'next_caption': 'Offline fixture'}
        self.write_packet()

    def write_packet(self):
        self.write_plans([("offline_fixture", self.plan_path, [self.plan_row])])

    def write_plans(self, plans):
        raw = wire(self.native)
        with zipfile.ZipFile(self.archive, 'w') as z:
            z.writestr('registry.json', raw)
        proof = {k: self.native[k] for k in ('repository_sha', 'application_sha', 'checkpoint_sha256')}
        proof.update(run_id='1', run_attempt=1, artifact_zip_sha256=digest(self.archive.read_bytes()), registry_sha256=digest(raw))
        entries = []
        for operation, path, rows in plans:
            plan = wire({'operation': operation, 'native_preflight': proof, 'rows': rows})
            (self.root / path).write_bytes(plan)
            git_blob = hashlib.sha1(b'blob ' + str(len(plan)).encode() + b'\0' + plan).hexdigest()
            entries.append({'path': path, 'sha256': digest(plan), 'bytes': len(plan), 'git_blob': git_blob})
        index = wire({'schema': 1, 'native_preflight': proof, 'native_zip_bytes': self.archive.stat().st_size,
                      'plans': entries})
        (self.root / self.index_path).write_bytes(index)
        self.index_sha = digest(index)

    def wave(self, sizes):
        registry_rows = []
        plans = []
        for number, size in enumerate(sizes, 1):
            rows = []
            for _ in range(size):
                hotel = len(registry_rows) + 1
                source, target = str(2 * hotel - 1), str(2 * hotel)
                source_url = 'https://t.me/any_toour/' + source
                target_url = 'https://t.me/anytour/' + target
                registry_row = deepcopy(self.row)
                registry_row.update(hotel_id=hotel, source_message_id=source, target_message_id=target)
                registry_row['source_native'].update(hotel_id=hotel, post_url=source_url)
                registry_row['source_public']['url'] = source_url
                registry_row['target_public']['url'] = target_url
                registry_rows.append(registry_row)
                rows.append(dict(self.plan_row, hotel_id=hotel, source_message_id=source, target_message_id=target))
            plans.append((f'offline_chunk_{number}', f'config/anytour_packet_plan_{number}.json', rows))
        self.native['rows'] = registry_rows
        return plans

    def inspect(self):
        return M.inspect_input(self.index_sha, self.archive, self.root, self.index_path)

    def test_observed_plain_text_preimage_binds_pair_without_weakening_source_or_photo_checks(self):
        target = self.row["target_public"]
        source, destination = "361", "647"
        target.update(caption_sha256="2d431a35a8dcaaa267fce9237ebd71276b7a52d0349cc9902b2d45671752d1c8",
                      published_unixtime=1716984319, url="https://t.me/anytour/" + destination)
        self.row.update(hotel_id=1494, source_message_id=source, target_message_id=destination)
        source_url = "https://t.me/any_toour/" + source
        self.row["source_public"]["url"] = source_url
        self.row["source_native"].update(hotel_id=1494, post_url=source_url)
        self.plan_row.update(hotel_id=1494, source_message_id=source, target_message_id=destination,
                             target_caption_sha256=target["caption_sha256"], target_published_unixtime=target["published_unixtime"])
        marker = digest(f'telegram-plain-text-preimage-v1\n{destination}\n{target["published_unixtime"]}\n{target["caption_sha256"]}'.encode())
        target.update(single_photo=False, photo_marker_sha256=None, target_keyboard_archive_verified=True,
                      plain_text_preimage_sha256=marker, photo_count=0, other_media_count=0, caption_links=[],
                      html_sha256="8" * 64, plain_text_views_sha256={"embed": "8" * 64, "archive": "9" * 64})
        self.plan_row["target_photo_marker_sha256"] = marker
        M.compare(self.plan_row, self.row, self.channel)
        for change in ({"hotel_id": 50261}, {"source_message_id": "713"}, {"target_message_id": "693"}):
            with self.subTest(change=change), self.assertRaisesRegex(ValueError, "outside the reviewed scope"):
                M.target_preimage_marker(dict(self.row, **change))
        for change in ({"single_photo": True}, {"target_keyboard_archive_verified": False}, {"photo_count": 1},
                       {"other_media_count": 1}, {"caption_links": ["link"]}, {"published_unixtime": 2},
                       {"plain_text_views_sha256": {"embed": "8" * 64}}, {"html_sha256": "3" * 64},
                       {"buttons": [{}]}, {"plain_text_preimage_sha256": "0" * 64}, {"photo_marker_sha256": "5" * 64}):
            with self.subTest(change=change), self.assertRaises(ValueError):
                M.compare(self.plan_row, dict(self.row, target_public=dict(target, **change)), self.channel)
        with self.assertRaises(ValueError):
            M.compare(self.plan_row, dict(self.row, source_public=dict(self.row["source_public"], single_photo=False)), self.channel)

    def test_video_target_requires_exact_installed_review_even_without_prior_buttons(self):
        target = self.row["target_public"]
        marker = "9" * 64
        target.update(single_photo=False, photo_marker_sha256=None, video_preimage_sha256=marker,
                      video_duration=28, target_keyboard_archive_verified=True)
        self.plan_row["target_photo_marker_sha256"] = marker
        self.row["observed_editor_bot_id"] = "123456"
        evidence = self.root / "config/anytour_ranked_keyboard_evidence"
        evidence.mkdir()
        receipts = {}
        for role in ("method", "attribution"):
            raw = wire({"role": role})  # PHP authenticates the original receipt content.
            receipts[role + "_receipt_sha256"] = digest(raw)
            (evidence / (digest(raw) + ".json")).write_bytes(raw)
        fields = ("hotel_id", "source_message_id", "target_message_id", "source_version_id", "source_content_hash",
                  "target_caption_sha256", "target_photo_marker_sha256", "target_published_unixtime", "button_text", "bot_url")
        review = {k: self.plan_row[k] for k in fields}
        review.update(receipts, next_caption_sha256=digest(self.plan_row["next_caption"].encode()),
                      inline_keyboard=[], editor_bot_id="123456", target_media_kind="video",
                      target_video_duration=28, target_video_unique_id_sha256="b" * 64)
        self.row["prior_keyboard_review"] = review
        policy = self.root / "config/anytour_ranked_prior_keyboards.json"
        with patch.object(M, "ROOT", self.root):
            policy.write_bytes(wire({"schema": 1, "rows": [], "reviews": [review]}))
            M.compare(self.plan_row, self.row, self.channel)
            for change in ({"video_duration": 27}, {"video_preimage_sha256": "a" * 64},
                           {"target_keyboard_archive_verified": False}, {"single_photo": True}):
                with self.subTest(change=change), self.assertRaises(ValueError):
                    M.compare(self.plan_row, dict(self.row, target_public=dict(target, **change)), self.channel)
            policy.write_bytes(wire({"schema": 1, "rows": [], "reviews": []}))
            with self.assertRaisesRegex(ValueError, "original method and attribution review unconfirmed"):
                M.compare(self.plan_row, self.row, self.channel)

    def test_exact_prior_keyboard_requires_corroboration_identity_and_digest(self):
        prior = {"text": "Old call to action", "url": "https://t.me/Fixture"}
        pin = {"hotel_id": 1, "source_message_id": "1", "target_message_id": "2", "inline_keyboard": [[prior]]}
        (self.root / "config/anytour_ranked_prior_keyboards.json").write_bytes(wire({"schema": 1, "rows": [pin], "reviews": []}))
        public = self.row["target_public"]
        button = {"text": prior["text"], "url_sha256": digest(prior["url"].encode()), "hotel_url": None}
        public.update(buttons=[button], target_keyboard_archive_verified=True)
        with patch.object(M, 'ROOT', self.root):
            with self.assertRaisesRegex(ValueError, "method and attribution"):
                M.compare(self.plan_row, self.row, self.channel)
            evidence = self.root / "config/anytour_ranked_keyboard_evidence"
            evidence.mkdir()
            hashes = []
            for kind in ("method", "attribution"):
                raw = wire({"fixture_receipt": kind})
                h = digest(raw)
                (evidence / (h + ".json")).write_bytes(raw)
                hashes.append(h)
            review = {k: self.plan_row[k] for k in ("hotel_id", "source_message_id", "target_message_id", "source_version_id",
                      "source_content_hash", "target_caption_sha256", "target_photo_marker_sha256", "target_published_unixtime")}
            review.update(next_caption_sha256=digest(self.plan_row["next_caption"].encode()), button_text=self.channel["button_text"],
                          bot_url=self.channel["bot_url"], inline_keyboard=pin["inline_keyboard"], editor_bot_id="42",
                          method_receipt_sha256=hashes[0], attribution_receipt_sha256=hashes[1])
            self.row.update(prior_keyboard_review=review, observed_editor_bot_id="42")
            policy = self.root / "config/anytour_ranked_prior_keyboards.json"
            policy.write_bytes(wire({"schema": 1, "rows": [pin], "reviews": [review]}))
            M.compare(self.plan_row, self.row, self.channel)
            self.assertFalse(M.prior_keyboard_review_matches(dict(self.plan_row, next_caption="Changed"), self.row, self.channel))
            self.assertFalse(M.prior_keyboard_review_matches(self.plan_row, dict(self.row, observed_editor_bot_id="41"), self.channel))
            (evidence / (hashes[1] + ".json")).write_bytes(b"changed")
            self.assertFalse(M.prior_keyboard_review_matches(self.plan_row, self.row, self.channel))
            for update in ({"buttons": []}, {"buttons": [button, button]}, {"target_keyboard_archive_verified": False},
                           {"buttons": [dict(button, text="Changed")]}, {"buttons": [dict(button, url_sha256="0" * 64)]},
                           {"buttons": [dict(button, hotel_url="https://t.me/anyru_bot?start=p_test")]}):
                self.assertFalse(M.target_keyboard_matches(self.plan_row, dict(public, **update)))
            for update in ({"hotel_id": 2}, {"source_message_id": "3"}, {"target_message_id": "4"}):
                self.assertFalse(M.target_keyboard_matches(dict(self.plan_row, **update), public))

    def test_inspection_has_no_approval(self):
        result = self.inspect()
        self.assertTrue(result['evidence_only'])
        self.assertFalse(result['approval_verified'])
        self.assertFalse(result['write_admission'])
        self.assertEqual(result['chunks'][0]['hotels'], [1])
        self.assertFalse((self.root / 'config/anytour_ranked_approved_indexes.json').exists())

    def test_existing_approval_path_still_requires_allowlist(self):
        old_root, old_approvals = M.ROOT, M.APPROVALS
        (self.root / "config/anytour_ranked_prior_keyboards.json").write_bytes(wire({"schema": 1, "rows": []}))
        M.ROOT = self.root
        M.APPROVALS = self.root / 'config/anytour_ranked_approved_indexes.json'
        self.addCleanup(lambda: setattr(M, 'ROOT', old_root))
        self.addCleanup(lambda: setattr(M, 'APPROVALS', old_approvals))
        M.APPROVALS.write_text('[]')
        with self.assertRaisesRegex(ValueError, 'release approval'):
            M.approved_input(self.index_sha, self.archive)
        M.APPROVALS.write_bytes(wire([{'path': self.index_path, 'sha256': self.index_sha}]))
        # document's default is the real release root, so pin an explicit wrapper for the legacy fixture.
        original = M.document
        M.document = lambda item, limit, root=None: original(item, limit, self.root if root is None else root)
        self.addCleanup(lambda: setattr(M, 'document', original))
        self.assertEqual(M.approved_input(self.index_sha, self.archive), self.inspect()['chunks'])

    def test_16_50_and_100_row_inspection_remains_read_only(self):
        for sizes in ([16], [40, 10], [40, 40, 20]):
            with self.subTest(sizes=sizes):
                self.write_plans(self.wave(sizes))
                result = self.inspect()
                self.assertTrue(result['evidence_only'])
                self.assertFalse(result['approval_verified'])
                self.assertFalse(result['write_admission'])
                self.assertEqual([len(chunk['hotels']) for chunk in result['chunks']], sizes)
                self.assertEqual([hotel for chunk in result['chunks'] for hotel in chunk['hotels']],
                                 list(range(1, sum(sizes) + 1)))

    def test_cross_chunk_conflicting_identities_are_rejected(self):
        for key in ('hotel_id', 'source_message_id', 'target_message_id'):
            with self.subTest(key=key):
                plans = self.wave([1, 1])
                plans[1][2][0][key] = plans[0][2][0][key]
                self.write_plans(plans)
                with self.assertRaisesRegex(ValueError, 'duplicate approved ' + key):
                    self.inspect()

    def test_repeated_operation_is_rejected(self):
        first, second = self.wave([1, 1])
        self.write_plans([first, (first[0], second[1], second[2])])
        with self.assertRaisesRegex(ValueError, 'duplicate inspection operation'):
            self.inspect()

    def test_inspection_rejects_oversized_wave_or_chunk(self):
        self.write_plans(self.wave([40, 40, 21]))
        with self.assertRaisesRegex(ValueError, 'inspection row limit exceeded'):
            self.inspect()
        self.write_plans(self.wave([41]))
        with self.assertRaisesRegex(ValueError, 'approved chunk changed'):
            self.inspect()

    def test_execution_index_still_requires_one_chunk(self):
        self.write_plans(self.wave([1, 1]))
        index = json.loads((self.root / self.index_path).read_bytes())
        with self.assertRaisesRegex(ValueError, 'one independently executable chunk'):
            M.checked_index(index, self.archive, self.root)

    def git(self, *args):
        return subprocess.check_output(
            ['git', '-C', str(self.repo), '-c', 'user.name=Offline fixture',
             '-c', 'user.email=fixture@example.com', '-c', 'commit.gpgsign=false', *args]
        ).decode().strip()

    def git_baseline(self):
        self.repo = self.root / 'repo'
        self.repo.mkdir()
        self.git('init', '-q')
        (self.repo / 'config').mkdir()
        self.approvals = 'config/anytour_ranked_approved_indexes.json'
        self.previous = [{'path': 'config/anytour_prior_index.json', 'sha256': 'a' * 64}]
        (self.repo / self.approvals).write_bytes(wire(self.previous))
        (self.repo / 'editor.php').write_text('original editor')
        self.git('add', '.')
        self.git('commit', '-qm', 'Install original editor')
        return self.git('rev-parse', 'HEAD')

    def git_candidate(self, approvals=None):
        index = json.loads((self.root / self.index_path).read_bytes())
        for path in [self.index_path, *(item['path'] for item in index['plans'])]:
            (self.repo / path).write_bytes((self.root / path).read_bytes())
        if approvals is not None:
            (self.repo / self.approvals).write_bytes(wire(approvals))
        self.git('add', '.')
        self.git('commit', '-qm', 'Prepare ranked Telegram data')
        return self.git('rev-parse', 'HEAD')

    def inspect_git(self, baseline, candidate):
        return M.inspect_input(self.index_sha, self.archive, self.root, self.index_path,
                               (self.repo, baseline, candidate))

    def test_exact_git_scope_is_still_evidence_only(self):
        baseline = self.git_baseline()
        candidate = self.git_candidate(self.previous + [{'path': self.index_path, 'sha256': self.index_sha}])
        result = self.inspect_git(baseline, candidate)
        self.assertEqual(result['git_scope'], {'application_sha': baseline, 'data_source_sha': candidate})
        self.assertFalse(result['approval_verified'])
        self.assertFalse(result['write_admission'])

    def test_git_scope_rejects_editor_change(self):
        baseline = self.git_baseline()
        (self.repo / 'editor.php').write_text('changed editor')
        candidate = self.git_candidate()
        with self.assertRaisesRegex(ValueError, 'outside the transfer data'):
            self.inspect_git(baseline, candidate)

    def test_git_scope_rejects_replaced_approval_history(self):
        baseline = self.git_baseline()
        candidate = self.git_candidate([{'path': self.index_path, 'sha256': self.index_sha}])
        with self.assertRaisesRegex(ValueError, 'not a single append'):
            self.inspect_git(baseline, candidate)

    def test_git_scope_rejects_changed_packet_with_new_digests(self):
        baseline = self.git_baseline()
        candidate = self.git_candidate()
        self.assertFalse(self.inspect_git(baseline, candidate)['write_admission'])
        self.plan_row['next_caption'] = 'Different prepared caption'
        self.write_packet()
        with self.assertRaisesRegex(ValueError, 'Git data blob changed'):
            self.inspect_git(baseline, candidate)

    def test_git_scope_rejects_application_that_is_not_an_ancestor(self):
        baseline = self.git_baseline()
        candidate = self.git_candidate()
        self.git('checkout', '--detach', baseline)
        (self.repo / 'editor.php').write_text('different deployment')
        self.git('add', '.')
        self.git('commit', '-qm', 'Deploy unrelated changes')
        with self.assertRaisesRegex(ValueError, 'Git source or application could not be verified'):
            self.inspect_git(self.git('rev-parse', 'HEAD'), candidate)

    def test_native_hold_is_not_turned_into_permission(self):
        self.row['preview_ready'] = False
        self.row['preview_blockers'] = ['source_not_confirmed']
        self.write_packet()
        with self.assertRaisesRegex(ValueError, 'native pair not eligible'):
            self.inspect()

    def test_price_lease_is_required(self):
        self.native['price_editor_shared_read_lease'] = False
        self.write_packet()
        with self.assertRaisesRegex(ValueError, 'native read identity changed'):
            self.inspect()

    def test_only_detached_snapshot_can_supply_unlocked_evidence(self):
        self.native.update(price_editor_shared_read_lease=False, write_admission=False,
                           registry_read_contract='read_only_snapshot_v1')
        self.write_packet()
        with self.assertRaisesRegex(ValueError, 'native read identity changed'):
            self.inspect()
        options = (self.index_sha, self.archive, self.root, self.index_path)
        self.assertFalse(M.inspect_input(*options, allow_read_only_snapshot=True)['write_admission'])
        self.native['write_admission'] = True
        self.write_packet()
        with self.assertRaisesRegex(ValueError, 'native read identity changed'):
            M.inspect_input(self.index_sha, self.archive, self.root, self.index_path,
                            allow_read_only_snapshot=True)

    def test_changed_plan_and_archive_are_rejected(self):
        (self.root / self.plan_path).write_text('{}')
        with self.assertRaisesRegex(ValueError, 'approved bytes changed'):
            self.inspect()
        self.write_packet()
        self.archive.write_bytes(b'changed')
        with self.assertRaisesRegex(ValueError, 'native ZIP size changed'):
            self.inspect()

    def test_nonregular_input_is_rejected_without_opening_it(self):
        fifo = self.root / 'config/anytour_fifo.json'
        os.mkfifo(fifo)
        with self.assertRaisesRegex(ValueError, 'invalid plan file'):
            M.inspect_input(self.index_sha, self.archive, self.root, 'config/anytour_fifo.json')

    def test_paths_and_symlinks_are_rejected(self):
        with self.assertRaisesRegex(ValueError, 'invalid plan path'):
            M.inspect_input(self.index_sha, self.archive, self.root, '../outside.json')
        link = self.root / 'alias'
        link.symlink_to(self.root, target_is_directory=True)
        with self.assertRaisesRegex(ValueError, 'invalid inspection root'):
            M.inspect_input(self.index_sha, self.archive, link, self.index_path)
        plan = self.root / self.plan_path
        moved = self.root / 'moved.json'
        plan.rename(moved)
        plan.symlink_to(moved)
        with self.assertRaisesRegex(ValueError, 'invalid plan file'):
            self.inspect()


if __name__ == '__main__':
    unittest.main()
