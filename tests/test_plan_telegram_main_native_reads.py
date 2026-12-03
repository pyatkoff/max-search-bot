import json
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
import unittest
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
import plan_telegram_main_native_reads as reader

APP = "a" * 40
AT = reader.utc("2026-12-03T20:00:00Z")


class NativeReadPlan(unittest.TestCase):
    def setUp(self):
        temp = TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)

    def proof(self, run="21", fields=None, row_fields=None, keyboard=True, request_fields=None):
        request = dict(reader.packet(["123"]), **(request_fields or {}))
        if not keyboard:
            del request["include_keyboard_diagnostics"]
        payload = reader.packed(request)
        path = self.root / (run + ".json")
        path.write_bytes(payload)
        row = {"mid": "123", "native_state": "sent", "status": "hotel_already_recorded",
               "publication_id": 12, "current_version_id": 34, "hotel_id_state": "recorded", "hotel_id": 56,
               "one_expected_button": True, "self_token_current": True, "canonical_url_matches": True,
               "content_sha256": "a" * 64, "button_sha256": "b" * 64, "native_claim_held_or_unknown": False,
               "historical_hotel_hint": None, "fresh_public_and_hotel_identity_verified": False,
               "route_verified": False, "write_admission": False}
        if keyboard:
            row["keyboard_diagnostic"] = {"status": "matches", "row_count": 1, "button_count": 1,
                                        "label_matches": True, "type_matches": True, "url_matches": True}
        row.update(row_fields or {})
        receipt = {"operation": reader.OPERATION, "schema": 1, "issue": 1566, "channel": dict(reader.CHANNEL, config_version=2),
                   "native_run_id": run, "native_run_attempt": 1, "read_only": True, "ok": True, "write_admission": False,
                   "route_status": "not_checked", "rows": [row], "rows_observed": 1, "rows_with_unavailable_native_observation": 0,
                   "scope_read_complete": True, "counts": {row["status"]: 1}, "request_sha256": reader.sha(payload),
                   "application_sha": APP, "finished_at_utc": "2026-12-03T19:59:00Z", "excluded_pr1790_mids": reader.EXCLUDED,
                   "production_writes": 0, "provider_requests": 0, "provider_writes": 0, "bot_starts": 0}
        receipt.update(fields or {})
        path_zip = self.root / (run + ".zip")
        with zipfile.ZipFile(path_zip, "w") as zipped:
            zipped.writestr("registry.json", reader.packed(receipt))
        return [run, reader.sha(path_zip.read_bytes()), str(path), str(path_zip)]

    def summary(self, *proofs):
        return reader.plan(["123"], APP, 2, AT, 60, list(proofs))[0]

    def test_packets_are_deterministic_safe_data(self):
        mids = list(map(str, range(1, 64))) + reader.EXCLUDED + ["1"]
        summary, packets = reader.plan(mids, APP, None, AT, 60, [])
        self.assertEqual(packets, reader.plan(mids[::-1], APP, None, AT, 60, [])[1])
        self.assertEqual([p["rows"] for p in summary["packets"]], [25, 25, 13])
        self.assertEqual(summary["excluded_pr1790"], reader.EXCLUDED)
        self.assertEqual(summary["input_rows"], 69)
        for data, item in zip(packets, summary["packets"]):
            packet = json.loads(data)
            self.assertEqual(data, reader.packed(reader.packet(packet["mids"])))
            self.assertEqual(item["sha256"], reader.sha(data))
        dest = self.root / "result"
        reader.write_plan(dest, summary, packets)
        self.assertEqual((dest / "packet-0001.json").read_bytes(), packets[0])
        with self.assertRaises(ValueError):
            reader.write_plan(dest, summary, packets)

    def test_original_zip_and_request_are_independently_bound(self):
        pin = self.proof()
        self.assertEqual(self.summary(pin)["recent_complete_observations"], {"123": "21"})
        for column, value in [(0, "78"), (1, "b" * 64)]:
            changed = pin[:]
            changed[column] = value
            with self.subTest(column=column), self.assertRaises(ValueError):
                self.summary(changed)
        Path(pin[2]).write_text("{}")
        with self.assertRaises(ValueError):
            self.summary(pin)

    def test_incomplete_unsafe_or_wrong_scope_rejected(self):
        for field in [{"scope_read_complete": False}, {"native_run_attempt": 2}, {"provider_requests": 1},
                      {"channel": dict(reader.CHANNEL, config_version=2, handle="other")}, {"rows": []},
                      {"excluded_pr1790_mids": []}, {"counts": {"other": 1}}]:
            with self.subTest(field=field), self.assertRaises(ValueError):
                self.summary(self.proof(fields=field))

    def test_no_cache_reuse_across_age_sha_or_configuration(self):
        cases = [{"finished_at_utc": "2026-12-03T18:59:59Z"}, {"finished_at_utc": "2026-12-03T20:00:01Z"},
                 {"application_sha": "b" * 40}, {"channel": dict(reader.CHANNEL, config_version=7)}]
        for field in cases:
            with self.subTest(field=field):
                self.assertEqual(self.summary(self.proof(fields=field))["pending"], 1)
        with self.assertRaises(ValueError):
            reader.plan(["123"], APP, None, AT, 60, [self.proof()])

    def test_uncertain_or_insufficient_observation_is_requeried(self):
        for fields in [{"native_state": "unknown"}, {"self_token_current": False}, {"button_sha256": None},
                       {"native_claim_held_or_unknown": True}, {"site": "unused", "hotel_id": None},
                       {"keyboard_diagnostic": {"status": "matches"}}]:
            with self.subTest(fields=fields):
                self.assertEqual(self.summary(self.proof(row_fields=fields))["pending"], 1)
        self.assertEqual(self.summary(self.proof(keyboard=False))["pending"], 1)

    def test_later_and_simultaneous_conflicts_require_read(self):
        old = self.proof()
        for change in [{"channel": dict(reader.CHANNEL, config_version=3)}, {"application_sha": "c" * 40}]:
            newer = self.proof("22", dict(change, finished_at_utc="2026-12-03T19:59:40Z"))
            self.assertEqual(self.summary(old, newer)["pending"], 1)
        simultaneous = self.proof("23", row_fields={"current_version_id": 97})
        self.assertEqual(self.summary(old, simultaneous)["pending"], 1)
        self.assertEqual(self.summary(simultaneous, old)["pending"], 1)

    def test_csv_json_and_strict_mid_values(self):
        path = self.root / "approved.csv"
        path.write_text("MID,label\n27,Hotel\n3,Resort\n", encoding="utf-8-sig")
        self.assertEqual(reader.worklist(path), ["27", "3"])
        path.write_text("MID,mid\n4,8")
        with self.assertRaises(ValueError):
            reader.worklist(path)
        path = self.root / "approved.json"
        for invalid in [True, None, 1.5, "001", "1\n", "1,2", "10000000000"]:
            path.write_text(json.dumps([invalid]))
            with self.subTest(invalid=invalid), self.assertRaises(ValueError):
                reader.worklist(path)

    def public_row(self, value, **changes):
        row = {"mid": value, "url": "https://t.me/anytour/" + value, "media": "photo", "photos": 1, "videos": 0,
               "expected_single_cta": True, "buttons": [{"label": reader.BUTTON_LABEL, "expected": True, "url_sha256": "a"*64}],
               "public_window": {"url": "https://t.me/s/anytour?before=3000", "sha256": "c"*64,
                                 "started_at": "2026-12-03T19:35:00Z", "finished_at": "2026-12-03T19:59:00Z"}}
        return dict(row, **changes)

    def public_archive(self, rows, **changes):
        doc = {"schema": "anytour_public_archive_comparison_v1", "target": "https://t.me/s/anytour",
               "write_admission": False, "cross_window_conflicts": [], "rows": rows}
        data = reader.packed(dict(doc, **changes))
        path = self.root / "public.json"
        path.write_bytes(data)
        return [reader.sha(data), path]

    def test_public_first_wave_keeps_ambiguous_and_never_changes_native_packet_format(self):
        other = [{"label": "Manager", "expected": False, "url_sha256": "b"*64}]
        rows = [self.public_row("2", buttons=[]), self.public_row("8", buttons=other),
                self.public_row("9", media="video", photos=0, videos=1), self.public_row("11"),
                self.public_row("12", media="album"), self.public_row("1784"), self.public_row("24", buttons="unread")]
        scopes = ["2", "8", "9", "11", "12", "21", "24", "1784"]
        summary, packets = reader.plan(scopes, APP, 2, AT, 60, [], self.public_archive(rows))
        report = summary["public_prefilter"]
        self.assertEqual(report["priority"], ["11"])
        self.assertEqual(report["unknown_or_unobserved"], ["2", "21", "24"])
        self.assertEqual(report["next_refresh_at"], "2026-12-03T20:05:00+00:00")
        self.assertEqual(report["deferred_until_public_refresh"], {"8":"visible_conflicting_button",
                         "9":"visible_video_or_album", "12":"visible_video_or_album"})
        self.assertEqual(packets, [reader.packed(reader.packet(["2","11","21","24"]))])
        self.assertEqual(summary["excluded_pr1790"], ["1784"])
        self.assertEqual(reader.plan(scopes, APP, 2, AT, 60, [])[0]["pending"], 7)

    def test_public_age_uses_each_original_window_start(self):
        old = self.public_row("7", media="video", videos=1)
        for changes in [{"started_at":"2026-12-03T19:30:00Z"}, {"started_at":"2026-12-03T20:01:00Z"},
                        {"finished_at":"2026-12-03T20:01:00Z"}, {"started_at":"unavailable"}, {"sha256":None},
                        {"url":"https://t.me/s/anytour?before=7"}]:
            with self.subTest(changes=changes):
                invalid = dict(old, public_window=dict(old["public_window"], **changes))
                result = reader.public_read_order(["7"], self.public_archive([invalid], finished_at=AT.isoformat()), AT)
                self.assertEqual(result[0], ["7"])
                self.assertEqual(result[1]["unknown_or_unobserved"], ["7"])
        legacy = dict(old)
        del legacy["public_window"]
        self.assertEqual(reader.public_read_order(["7"], self.public_archive([legacy], finished_at=AT.isoformat()), AT)[0], ["7"])

    def test_public_conflicts_and_duplicate_observations_only_affect_their_mid(self):
        rows = [self.public_row(v, media="video", photos=0, videos=1) for v in ["30", "40", "40", "50"]]
        pin = self.public_archive(rows, cross_window_conflicts=[[30, 82, ["buttons"]]])
        pending, report = reader.public_read_order(["30", "40", "50"], pin, AT)
        self.assertEqual(pending, ["30", "40"])
        self.assertEqual(report["deferred_until_public_refresh"], {"50":"visible_video_or_album"})
        with self.assertRaises(ValueError):
            reader.public_read_order(["30"], ["f"*64, pin[1]], AT)
        with self.assertRaises(ValueError):
            reader.public_read_order(["30"], self.public_archive(rows, target="https://t.me/s/any_toour"), AT)

    def test_hints_check_duplicates_only_in_their_own_native_packet(self):
        mids = [str(v) for v in range(1,29)]
        hints = {"1":8, "23":3, "24":8, "28":5}
        _, packets = reader.plan(mids, APP, None, AT, 30, [], hotel_hints=hints)
        first, second = map(json.loads, packets)
        self.assertEqual(first["historical_hotel_hints"], {"1":8, "23":3, "24":8})
        self.assertEqual(first["duplicate_hotel_ids"], [3, 8])
        self.assertEqual(second["historical_hotel_hints"], {"28":5})
        self.assertEqual(second["duplicate_hotel_ids"], [5])
        for bad in ({"3":True}, {"3":2**53}, {"100":1}, {"3":0}, {"1763":415}):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                reader.plan(mids + ["1763"], APP, None, AT, 30, [], hotel_hints=bad)

    def test_cache_covers_the_exact_requested_hotel_and_complete_duplicate_answer(self):
        fields = {"historical_hotel_hint":42}
        observation = {"hotel_id":42, "matches":[], "match_count":0, "ambiguous_count":0,
                       "matches_truncated":False, "status":"clear"}
        request = {"historical_hotel_hints":{"123":42}, "duplicate_hotel_ids":[42]}
        def remaining(req, duplicates, hotel=42):
            proof = self.proof(fields={"hotel_duplicate_observations":duplicates}, row_fields=fields, request_fields=req)
            return reader.plan(["123"], APP, 2, AT, 30, [proof], hotel_hints={"123":hotel})[0]["pending"]
        self.assertEqual(remaining(request, [observation]), 0)
        self.assertEqual(remaining(request, [observation], 84), 1)
        self.assertEqual(remaining(dict(request, duplicate_hotel_ids=[]), [observation]), 1)
        self.assertEqual(remaining(request, []), 1)
        self.assertEqual(remaining(request, [dict(observation, matches_truncated=True)]), 1)
        self.assertEqual(remaining(request, [dict(observation, status="ambiguous", ambiguous_count=1)]), 1)


if __name__ == "__main__":
    unittest.main()
