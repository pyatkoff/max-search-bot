#!/usr/bin/env python3
"""Prepare data files for the existing #1566 Telegram reader, entirely offline."""

import argparse
from collections import Counter
import csv
from datetime import datetime, timedelta, timezone
import hashlib
from io import BytesIO
import json
from pathlib import Path
import re
import shutil
import tempfile
import zipfile

OPERATION = "telegram_main_hotel_missing_tvid_observation_v1"
CHANNEL = {"registry_id": 6, "chat_id": "-1001845835645", "source_key": "tg_anytour_msk",
           "bot_key": "anyru_bot", "handle": "anytour"}
EXCLUDED = ["1763", "1784", "1787", "1788", "1790"]
BATCH_SIZE = 25
PUBLIC_TTL = timedelta(minutes=30)
BUTTON_LABEL = "✈️ Рассчитать на мои даты"


def require(condition, message):
    if not condition:
        raise ValueError(message)


def sha(data):
    return hashlib.sha256(data).hexdigest()


def load_json(data):
    def unique(pairs):
        out = dict(pairs)
        require(len(out) == len(pairs), "duplicate JSON key")
        return out
    return json.loads(data, object_pairs_hook=unique)


def packed(value):
    return (json.dumps(value, separators=(",", ":"), ensure_ascii=False) + "\n").encode()


def utc(value):
    dt = datetime.fromisoformat(value.replace("Z", "+00:00"))
    require(dt.tzinfo is not None, "timestamp needs a timezone")
    return dt.astimezone(timezone.utc)


def mid(value):
    require(type(value) in (int, str) and re.fullmatch(r"[1-9][0-9]{0,9}", str(value)),
            "input must contain positive Telegram message IDs of up to ten digits")
    return str(value)


def worklist(path):
    if path.suffix.lower() == ".csv":
        with path.open(encoding="utf-8-sig", newline="") as file:
            rows = csv.DictReader(file)
            header = rows.fieldnames or []
            columns = [c for c in header if c in ("MID", "mid")]
            require(len(columns) == 1 and len(header) == len(set(header)), "expected one MID column")
            return [mid(row[columns[0]]) for row in rows]
    data = load_json(path.read_bytes())
    require(type(data) is list, "expected a JSON list of MIDs")
    return [mid(v) for v in data]


def packet(mids, hotel_hints=None):
    hints = {m: hotel_hints[m] for m in mids if hotel_hints and m in hotel_hints}
    request = {"schema": 2, "operation": OPERATION, "issue": 1566, "channel": CHANNEL, "mids": mids,
               "excluded_pr1790_mids": EXCLUDED, "historical_hotel_hints": hints, "include_keyboard_diagnostics": True}
    if hints:
        request["duplicate_hotel_ids"] = sorted(set(hints.values()))
    return request


def original_receipt(pin):
    run_id, digest, request_file, archive_file = pin
    digest = digest.removeprefix("sha256:")
    require(re.fullmatch(r"[1-9][0-9]*", run_id) and re.fullmatch(r"[a-f0-9]{64}", digest),
            "expected original run ID and independently obtained artifact SHA-256")
    archive = Path(archive_file)
    with archive.open("rb") as source:
        original = source.read(2_000_001)
    require(len(original) <= 2_000_000 and sha(original) == digest,
            "original ZIP does not match the supplied GitHub artifact digest")
    with zipfile.ZipFile(BytesIO(original)) as zipped:
        require(zipped.namelist() == ["registry.json"] and zipped.infolist()[0].file_size <= 2_000_000,
                "expected a bounded registry.json in the original ZIP")
        receipt = load_json(zipped.read("registry.json"))
    with Path(request_file).open("rb") as source:
        raw = source.read(10_001)
    require(len(raw) <= 10_000 and receipt["request_sha256"] == sha(raw), "original request SHA mismatch")
    request = load_json(raw)
    require(request["schema"] == 2 and request["channel"] == CHANNEL and request["operation"] == OPERATION
            and request["issue"] == 1566 and request["excluded_pr1790_mids"] == EXCLUDED, "wrong request scope")
    mids = request["mids"]
    require(type(mids) is list and 1 <= len(mids) <= BATCH_SIZE and all(type(m) is str and mid(m) == m for m in mids)
            and len(set(mids)) == len(mids) and not set(mids).intersection(EXCLUDED), "bad request MID scope")
    channel = receipt["channel"]
    require(receipt["schema"] == 1 and receipt["operation"] == OPERATION and receipt["issue"] == 1566
            and all(channel[k] == v for k, v in CHANNEL.items()) and type(channel["config_version"]) is int
            and channel["config_version"] > 0 and receipt["excluded_pr1790_mids"] == EXCLUDED
            and str(receipt["native_run_id"]) == run_id and type(receipt["native_run_attempt"]) is int
            and receipt["native_run_attempt"] == 1, "wrong receipt scope, run, or attempt")
    require(receipt["read_only"] is True and receipt["write_admission"] is False and receipt["route_status"] == "not_checked"
            and all(type(receipt[k]) is int and receipt[k] == 0 for k in
                    ("production_writes", "provider_writes", "provider_requests", "bot_starts")), "receipt is not read-only")
    rows = receipt["rows"]
    counts = Counter(row["status"] for row in rows)
    require(receipt["ok"] is True and receipt["scope_read_complete"] is True and receipt["rows_observed"] == len(mids)
            and receipt["rows_with_unavailable_native_observation"] == 0 and "native_observation_unavailable" not in counts
            and [r["mid"] for r in rows] == mids and dict(counts) == receipt["counts"], "incomplete read or mismatched rows")
    require(all(row[k] is False for row in rows for k in
                ("route_verified", "fresh_public_and_hotel_identity_verified", "write_admission")), "admitting receipt")
    return receipt, request


def completed_duplicate_check(hotel, row, receipt, request):
    requested = request.get("historical_hotel_hints")
    ids = request.get("duplicate_hotel_ids")
    observed = receipt.get("hotel_duplicate_observations")
    if (not isinstance(requested, dict) or type(requested.get(row["mid"])) is not int or requested[row["mid"]] != hotel
            or type(row.get("historical_hotel_hint")) is not int or row["historical_hotel_hint"] != hotel
            or not isinstance(ids, list) or not any(type(value) is int and value == hotel for value in ids)
            or not isinstance(observed, list)):
        return None
    matches = [entry for entry in observed if isinstance(entry, dict) and type(entry.get("hotel_id")) is int
               and entry["hotel_id"] == hotel]
    if len(matches) != 1:
        return None
    entry = matches[0]
    count = entry.get("match_count")
    if (type(count) is not int or not 0 <= count <= 10 or entry.get("matches_truncated") is not False
            or type(entry.get("ambiguous_count")) is not int or entry["ambiguous_count"] != 0
            or not isinstance(entry.get("matches"), list) or len(entry["matches"]) != count
            or entry.get("status") != ("occupied" if count else "clear")):
        return None
    for match in entry["matches"]:
        if (not isinstance(match, dict) or not isinstance(match.get("mid"), str)
                or not re.fullmatch(r"[1-9][0-9]{0,9}", match["mid"])
                or any(type(match.get(k)) is not int or match[k] <= 0 for k in ("publication_id", "current_version_id"))):
            return None
    return entry


def sufficiently_checked(row):
    # An ambiguous native state or missing keyboard proof still needs inspection.
    keyboard = row.get("keyboard_diagnostic") or {}
    identity = (row["status"] == "hotel_already_recorded" and row["hotel_id_state"] == "recorded"
                and type(row["hotel_id"]) is int and row["hotel_id"] > 0
                or row["status"] == "native_structure_matches_missing_hotel_id"
                and row["hotel_id_state"] == "missing" and row["hotel_id"] is None)
    return (identity and row["native_state"] == "sent"
            and all(type(row[k]) is int and row[k] > 0 for k in ("publication_id", "current_version_id"))
            and row["canonical_url_matches"] is row["one_expected_button"] is row["self_token_current"] is True
            and row["native_claim_held_or_unknown"] is False and keyboard.get("status") == "matches"
            and keyboard.get("row_count") == keyboard.get("button_count") == 1
            and all(keyboard.get(k) is True for k in ("label_matches", "type_matches", "url_matches"))
            and all(isinstance(row[k], str) and re.fullmatch("[a-f0-9]{64}", row[k])
                    for k in ("content_sha256", "button_sha256")))


def public_priority(row, as_of):
    """A visible conflicting control or unsupported medium can defer a read for one short interval."""
    stamp = row.get("public_window", {})
    if not isinstance(stamp, dict):
        return "unknown"
    mid_value = mid(row["mid"])
    url = stamp.get("url", "")
    cursor = re.fullmatch(r"https://(?:t\.me|telegram\.me)/s/anytour\?before=([1-9][0-9]{0,9})", url) if isinstance(url, str) else None
    if (row.get("url") != "https://t.me/anytour/" + mid_value or not cursor or int(cursor[1]) <= int(mid_value)
            or not re.fullmatch(r"[a-f0-9]{64}", str(stamp.get("sha256", "")))):
        return "unknown"
    try:
        start, end = utc(stamp["started_at"]), utc(stamp["finished_at"])
    except (KeyError, AttributeError, TypeError, ValueError, OverflowError):
        return "unknown"
    if not start <= end <= as_of or as_of - start >= PUBLIC_TTL:
        return "unknown"
    media, photos, videos = row.get("media"), row.get("photos"), row.get("videos")
    if type(photos) is not int or type(videos) is not int or min(photos, videos) < 0:
        return "unknown"
    if (media == "video" and videos > 0) or media == "album":
        return "visible_video_or_album"
    buttons = row.get("buttons")
    if not isinstance(buttons, list) or not all(isinstance(b, dict) and isinstance(b.get("label"), str)
            and b["label"].strip() and type(b.get("expected")) is bool
            and re.fullmatch(r"[a-f0-9]{64}", str(b.get("url_sha256", ""))) for b in buttons):
        return "unknown"
    if len(buttons) > 1 or any(b["label"] != BUTTON_LABEL for b in buttons):
        return "visible_conflicting_button"
    if (len(buttons) == 1 and buttons[0]["expected"] is True and row.get("expected_single_cta") is True
            and media == "photo" and (photos, videos) == (1, 0)):
        return "single_hotel_button"
    return "unknown"


def public_read_order(pending, pin, as_of):
    digest, path = pin
    with Path(path).open("rb") as file:
        raw = file.read(32_000_001)
    require(len(raw) <= 32_000_000 and sha(raw) == digest, "public archive digest or size mismatch")
    archive = load_json(raw)
    require(archive.get("schema") == "anytour_public_archive_comparison_v1" and archive.get("write_admission") is False
            and archive.get("target") == "https://t.me/s/anytour" and isinstance(archive.get("rows"), list),
            "unexpected public archive scope")
    states = {}
    refresh_at = {}
    conflicts = archive.get("cross_window_conflicts")
    if isinstance(conflicts, list) and all(isinstance(entry, list) and entry and
            type(entry[0]) in (str, int) and re.fullmatch(r"[1-9][0-9]{0,9}", str(entry[0])) for entry in conflicts):
        uncertain_mids = {str(entry[0]) for entry in conflicts}
        for row in archive["rows"]:
            require(isinstance(row, dict), "invalid public archive row")
            value = mid(row.get("mid"))
            states[value] = public_priority(row, as_of) if value not in states and value not in uncertain_mids else "unknown"
            if states[value] in ("visible_video_or_album", "visible_conflicting_button"):
                refresh_at[value] = utc(row["public_window"]["started_at"]) + PUBLIC_TTL
    priority, uncertain, deferred = [], [], {}
    for value in pending:
        state = states.get(value, "unknown")
        if state == "single_hotel_button":
            priority.append(value)
        elif state == "unknown":
            uncertain.append(value)
        else:
            deferred[value] = state
    due = min((refresh_at[value] for value in deferred), default=None)
    return priority + uncertain, {"sha256": digest, "max_age_minutes": 30, "next_refresh_at": due.isoformat() if due else None, "priority": priority,
                                  "unknown_or_unobserved": uncertain, "deferred_until_public_refresh": deferred}


def plan(mids, application, config_version, as_of, max_age, pins, public_archive=None, hotel_hints=None):
    require(re.fullmatch(r"[0-9a-f]{40}", application), "expected exact installed APP SHA")
    require(not pins or type(config_version) is int and config_version > 0,
            "cache reuse needs the current channel --config-version")
    require(max_age > 0, "max age must be positive")
    ordered = sorted(set(mids), key=int)
    if hotel_hints is None:
        hotel_hints = {}
    require(isinstance(hotel_hints, dict) and set(hotel_hints) <= set(ordered) - set(EXCLUDED)
            and all(type(hotel) is int and 0 < hotel < 2**53 for hotel in hotel_hints.values()),
            "hotel hints must map worklist MIDs outside PR1790 to positive safe integers")
    observations = {}
    sources = []
    runs = {}
    for pin in sorted(pins):
        run_id, digest = pin[:2]
        digest = digest.removeprefix("sha256:")
        receipt, request = original_receipt(pin)
        require(run_id not in runs or runs[run_id] == digest, "different ZIPs claim the same original run")
        if run_id in runs:
            continue
        runs[run_id] = digest
        finished = utc(receipt["finished_at_utc"])
        if finished > as_of:
            reason = "future"
        elif as_of - finished > timedelta(minutes=max_age):
            reason = "expired"
        else:
            current_config = receipt["channel"]["config_version"] == config_version
            reason = "in_window" if current_config else "different_channel_config"
            if receipt["application_sha"] != application:
                reason = "different_application"
            for row in receipt["rows"]:
                hotel = hotel_hints.get(row["mid"])
                duplicate = completed_duplicate_check(hotel, row, receipt, request) if hotel else None
                eligible = (reason == "in_window" and request.get("include_keyboard_diagnostics") is True
                            and sufficiently_checked(row) and (hotel is None or duplicate is not None))
                # Conflicting readings in the same second cannot be ordered by run ID.
                signature = tuple(row[k] for k in ("publication_id", "current_version_id", "hotel_id",
                                                    "content_sha256", "button_sha256"))
                if hotel is not None:
                    signature += (packed(duplicate),)
                existing = observations.get(row["mid"])
                if existing is None or finished > existing[0]:
                    observations[row["mid"]] = (finished, eligible, signature, run_id)
                elif finished == existing[0] and (not eligible or signature != existing[2]):
                    observations[row["mid"]] = (finished, False, signature, run_id)
        sources.append({"run_id": run_id, "artifact_sha256": digest, "status": reason})
    cached = {m: observations[m][3] for m in ordered if m in observations and observations[m][1]}
    pending = [m for m in ordered if m not in EXCLUDED and m not in cached]
    if public_archive:
        pending, public_result = public_read_order(pending, public_archive, as_of)
    packets = [packed(packet(sorted(pending[pos:pos+BATCH_SIZE], key=int), hotel_hints)) for pos in range(0, len(pending), BATCH_SIZE)]
    manifest = {"operation": "plan_existing_telegram_reader", "application_sha": application,
                "channel_config_version": config_version, "as_of": as_of.isoformat(), "max_age_minutes": max_age, "input_rows": len(mids),
                "unique_mids": len(ordered), "excluded_pr1790": [m for m in ordered if m in EXCLUDED],
                "recent_complete_observations": cached, "evidence": sources, "pending": len(pending),
                "packets": [{"file": f"packet-{i:04}.json", "sha256": sha(data), "rows": len(load_json(data)["mids"])}
                            for i, data in enumerate(packets, 1)]}
    if public_archive:
        manifest["public_prefilter"] = public_result
    return manifest, packets


def write_plan(destination, manifest, packets):
    require(not destination.exists(), "choose a new output directory")
    temp = Path(tempfile.mkdtemp(prefix=".telegram-read-", dir=destination.parent))
    try:
        for item, data in zip(manifest["packets"], packets, strict=True):
            (temp / item["file"]).write_bytes(data)
        (temp / "manifest.json").write_text(json.dumps(manifest, indent=2, ensure_ascii=False) + "\n", encoding="utf8")
        temp.rename(destination)
    finally:
        if temp.exists():
            shutil.rmtree(temp)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("worklist", type=Path, help="JSON list or CSV with one MID column")
    parser.add_argument("output", type=Path, help="new local output directory")
    parser.add_argument("--app-sha", required=True, help="exact installed application SHA")
    parser.add_argument("--config-version", type=int, help="current channel config version, required for receipt reuse")
    parser.add_argument("--as-of", required=True, help="observation cutoff (ISO timestamp with timezone)")
    parser.add_argument("--max-age-minutes", required=True, type=int)
    parser.add_argument("--public-archive", nargs=2, metavar=("SHA256", "PUBLIC_ARCHIVE"),
                        help="prioritize observed single buttons and defer visible incompatible posts for 30 minutes from each window request start")
    parser.add_argument("--hotel-hints", type=Path, help="JSON mapping of requested MIDs to possible hotel IDs for duplicate checks")
    parser.add_argument("--receipt", nargs=4, action="append", default=[],
                        metavar=("RUN_ID", "GITHUB_ZIP_SHA256", "ORIGINAL_REQUEST", "ORIGINAL_ZIP"),
                        help="use only a successful original #1566 run and the independently obtained GitHub artifact digest")
    args = parser.parse_args()
    try:
        hints = load_json(args.hotel_hints.read_bytes()) if args.hotel_hints else {}
        manifest, packets = plan(worklist(args.worklist), args.app_sha, args.config_version, utc(args.as_of),
                                 args.max_age_minutes, args.receipt, args.public_archive, hints)
        write_plan(args.output, manifest, packets)
        print(f"{manifest['pending']} MIDs in {len(packets)} read-only packets")
    except (KeyError, TypeError, ValueError, OSError, zipfile.BadZipFile, OverflowError) as exc:
        parser.exit(2, f"Cannot plan native reads: {exc}\n")


if __name__ == "__main__":
    main()
