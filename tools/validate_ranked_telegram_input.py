"""Compare a release-approved Telegram plan to the original read-only registry artifact."""
import argparse
import hashlib
import json
import re
import subprocess
import zipfile
from collections import Counter
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
APPROVALS = ROOT / "config/anytour_ranked_approved_indexes.json"


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def sha(raw):
    return hashlib.sha256(raw).hexdigest()


def document(item, limit, root=ROOT):
    path = item["path"]
    require(re.fullmatch(r"config/anytour_[a-z0-9_]+\.json", path), "invalid plan path")
    f = root / path
    require(f.resolve(strict=True) == f and f.is_file() and f.stat().st_size <= limit, "invalid plan file")
    raw = f.read_bytes()
    require(sha(raw) == item["sha256"], "approved bytes changed")
    return json.loads(raw), raw


def registry(zip_path, index, *, allow_read_only_snapshot=False):
    proof = index["native_preflight"]
    require(zip_path.stat().st_size == index["native_zip_bytes"] <= 4_000_000, "native ZIP size changed")
    require(sha(zip_path.read_bytes()) == proof["artifact_zip_sha256"], "native ZIP digest changed")
    with zipfile.ZipFile(zip_path) as z:
        require(z.namelist() == ["registry.json"] and 0 < z.infolist()[0].file_size <= 8_000_000, "native ZIP contents changed")
        raw = z.read("registry.json")
    require(sha(raw) == proof["registry_sha256"], "native registry bytes changed")
    d = json.loads(raw)
    snapshot = (allow_read_only_snapshot
                and d.get("registry_read_contract") == "read_only_snapshot_v1"
                and d.get("price_editor_shared_read_lease") is False
                and d.get("write_admission") is False)
    require(d["schema"] == 1 and d["issue"] == 1566 and d["ok"] is True
            and d["operation"] in {"hotel_archive_telegram_46_registry", "hotel_archive_telegram_ranked_registry"}
            and d["native_run_id"] == proof["run_id"] and d["native_run_attempt"] == proof["run_attempt"] == 1
            and d["repository_sha"] == proof["repository_sha"] and d["application_sha"] == proof["application_sha"]
            and d["checkpoint_sha256"] == proof["checkpoint_sha256"]
            and all(d[k] == 0 for k in ("production_writes", "provider_writes", "bot_starts"))
            and (d.get("price_editor_shared_read_lease") is True or snapshot), "native read identity changed")
    require(d["target_channel"]["chat_id"] == "-1001845835645" and d["target_channel"]["url"] == "https://t.me/anytour"
            and d["native_channel_rights"]["state"] == "ready" and d["native_channel_rights"]["receipt"]["write_attempts"] == 0
            and d["native_public_channel_binding"] == {"anytour": True, "any_toour": True}, "channel rights unverified")
    by_hotel = {}
    for row in d["rows"]:
        require(type(row["hotel_id"]) is int and row["hotel_id"] > 0 and row["hotel_id"] not in by_hotel, "duplicate native hotel")
        by_hotel[row["hotel_id"]] = row
    return by_hotel, d["target_channel"]


def target_keyboard_matches(plan, public):
    # Read the publisher's checked-out policy. The detached data packet cannot supply its own pins.
    config = json.loads((ROOT / "config/anytour_ranked_prior_keyboards.json").read_bytes())
    require(config["schema"] == 1 and isinstance(config["rows"], list), "invalid prior keyboard policy")
    pins = [pin for pin in config["rows"] if pin["target_message_id"] == plan["target_message_id"]]
    if not pins:
        return public["buttons"] == []
    if len(pins) != 1:
        return False
    pin = pins[0]
    if (plan["hotel_id"], plan["source_message_id"]) != (pin["hotel_id"], pin["source_message_id"]):
        return False
    keyboard = pin["inline_keyboard"]
    if len(keyboard) != 1 or len(keyboard[0]) != 1 or public.get("target_keyboard_archive_verified") is not True:
        return False
    button = keyboard[0][0]
    return public["buttons"] == [{"text": button["text"], "hotel_url": None,
                                  "url_sha256": sha(button["url"].encode())}]


def prior_keyboard_review_matches(plan, row, channel):
    review = row.get("prior_keyboard_review")
    if not isinstance(review, dict):
        return False
    config = json.loads((ROOT / "config/anytour_ranked_prior_keyboards.json").read_bytes())
    matches = [approved for approved in config["reviews"] if approved["target_message_id"] == plan["target_message_id"]]
    if matches != [review]:
        return False
    expected = {k: plan[k] for k in ("hotel_id", "source_message_id", "target_message_id", "source_version_id",
                                      "source_content_hash", "target_caption_sha256", "target_photo_marker_sha256",
                                      "target_published_unixtime")}
    pins = [pin for pin in config["rows"] if pin["target_message_id"] == plan["target_message_id"]]
    video = review.get("target_media_kind") == "video"
    if len(pins) != 1 and (not video or pins):
        return False
    if video:
        target = row["target_public"]
        video_id = review.get("target_video_unique_id_sha256")
        if (type(review.get("target_video_duration")) is not int
                or review["target_video_duration"] <= 0
                or target.get("video_duration") != review["target_video_duration"]
                or not isinstance(video_id, str) or not re.fullmatch(r"[a-f0-9]{64}", video_id)):
            return False
    expected.update(next_caption_sha256=sha(plan["next_caption"].encode()), button_text=channel["button_text"],
                    bot_url=channel["bot_url"], inline_keyboard=pins[0]["inline_keyboard"] if pins else [],
                    editor_bot_id=row.get("observed_editor_bot_id"))
    if not isinstance(expected["editor_bot_id"], str) or not re.fullmatch(r"[1-9][0-9]{0,19}", expected["editor_bot_id"]):
        return False
    if any(type(review.get(k)) is not type(v) or review[k] != v for k, v in expected.items()):
        return False
    receipts = [review.get(name) for name in ("method_receipt_sha256", "attribution_receipt_sha256")]
    if any(not isinstance(h, str) or not re.fullmatch(r"[0-9a-f]{64}", h) for h in receipts) or receipts[0] == receipts[1]:
        return False
    # The installed publisher authenticates the two original receipts before the reader emits this record.
    for h in receipts:
        path = ROOT / "config/anytour_ranked_keyboard_evidence" / (h + ".json")
        if path.resolve() != path or not path.is_file() or path.stat().st_size > 65536 or sha(path.read_bytes()) != h:
            return False
    return True


def target_preimage_marker(row):
    target = row["target_public"]
    if "video_preimage_sha256" in target:
        marker = target["video_preimage_sha256"]
        require(target.get("single_photo") is False and target.get("photo_marker_sha256") is None
                and target.get("plain_text_preimage_sha256") is None
                and target.get("target_keyboard_archive_verified") is True
                and isinstance(marker, str) and re.fullmatch(r"[a-f0-9]{64}", marker),
                "single video target was not verified")
        return marker
    if target["single_photo"] is True:
        marker = target["photo_marker_sha256"]
        require(isinstance(marker, str) and re.fullmatch(r"[0-9a-f]{64}", marker)
                and target.get("plain_text_preimage_sha256") is None, "conflicting target photo preimage")
        return marker
    views = target.get("plain_text_views_sha256")
    require(isinstance(views, dict) and set(views) == {"embed", "archive"}
            and all(isinstance(h, str) and re.fullmatch(r"[0-9a-f]{64}", h) for h in views.values())
            and target.get("html_sha256") == views["embed"], "missing plain text archive or embed evidence")
    marker = target.get("plain_text_preimage_sha256")
    require(target.get("single_photo") is False and target.get("photo_marker_sha256") is None
            and target.get("target_keyboard_archive_verified") is True and target.get("buttons") == []
            and target.get("photo_count") == 0 and target.get("other_media_count") == 0 and target.get("caption_links") == []
            and type(target.get("published_unixtime")) is int and target["published_unixtime"] > 0
            and isinstance(target.get("caption_sha256"), str) and re.fullmatch(r"[0-9a-f]{64}", target["caption_sha256"])
            and isinstance(row.get("target_message_id"), str) and re.fullmatch(r"[1-9][0-9]{0,9}", row["target_message_id"]),
            "plain text target was not verified")
    policy = json.loads((ROOT / "config/anytour_ranked_prior_keyboards.json").read_bytes())
    approved = [pin for pin in policy.get("plain_text_targets", []) if pin["target_message_id"] == row["target_message_id"]]
    scope = {k: row[k] for k in ("hotel_id", "source_message_id", "target_message_id")}
    scope.update(target_published_unixtime=target["published_unixtime"], target_caption_sha256=target["caption_sha256"])
    require(policy["schema"] == 1 and len(approved) == 1
            and all(type(approved[0].get(k)) is type(v) and approved[0][k] == v for k, v in scope.items()),
            "plain text pair outside the reviewed scope")
    expected = sha(("\n".join(["telegram-plain-text-preimage-v1", row["target_message_id"],
                              str(target["published_unixtime"]), target["caption_sha256"]])).encode())
    require(marker == expected, "plain text target proof changed")
    return expected


def compare(plan, row, channel):
    require(isinstance(plan["next_caption"], str) and not re.search(r"₽|💰\s*От\s+\d|Цена найдена мониторингом",
            plan["next_caption"], re.IGNORECASE), "historical monitor price in destination caption")
    require(row["preview_ready"] is True and row["preview_blockers"] == [] and row["source_matches"] is True
            and row["historical_target_matches"] is True and row["target_media_lock_free"] is True
            and row["prior_media_operation_directory_exists"] is False and row["target_current_pin_matches"] is False
            and row["existing_large_channel_hotel_registry_matches"] == [] and row["target_native"] is None, "native pair not eligible")
    s, t, n = row["source_public"], row["target_public"], row["source_native"]
    require(s["ok"] is True and t["ok"] is True and s["single_photo"] is True
            and target_keyboard_matches(plan, t) and s["url"] == n["post_url"] == "https://t.me/any_toour/" + row["source_message_id"]
            and t["url"] == "https://t.me/anytour/" + row["target_message_id"] and n["state"] == "sent"
            and n["current_token_resolves"] is True
            and n["native_claim_held_or_unknown"] is False and n["hotel_id"] == row["hotel_id"]
            and n["caption_sha256"] == s["caption_sha256"] and len(n["attachments"]) == 1, "source or target changed")
    # A matching public button establishes the preimage only. Video always needs both receipts.
    video = "video_preimage_sha256" in t
    review = row.get("prior_keyboard_review")
    if t["buttons"] or video:
        require(prior_keyboard_review_matches(plan, row, channel)
                and isinstance(review, dict) and (review.get("target_media_kind") == "video") == video,
                "original method and attribution review unconfirmed")
    # The editor creates its own destination button. The original token must resolve to this source.
    photo = n["attachments"][0]
    require(photo["type"] == "image" and photo["provider"] == "telegram" and photo["reusable_telegram_photo"] is True,
            "native image unavailable")
    fields = {
        "source_message_id": row["source_message_id"], "source_publication_id": n["publication_id"],
        "source_version_id": n["version_id"], "source_content_hash": n["content_hash"],
        "source_caption_sha256": s["caption_sha256"], "source_file_id_sha256": photo["file_id_sha256"],
        "source_file_unique_id_sha256": photo["file_unique_id_sha256"], "source_photo_marker_sha256": s["photo_marker_sha256"],
        "target_message_id": row["target_message_id"], "target_published_unixtime": t["published_unixtime"],
        "target_caption_sha256": t["caption_sha256"], "target_photo_marker_sha256": target_preimage_marker(row),
        "target_config_version": channel["config_version"], "button_text": channel["button_text"], "bot_url": channel["bot_url"],
    }
    for key, original in fields.items():
        require(type(plan[key]) is type(original) and plan[key] == original, "native pair mismatch: " + key)


def approved_input(index_sha, archive):
    approvals = [p for p in json.loads(APPROVALS.read_bytes()) if p["sha256"] == index_sha]
    require(len(approvals) == 1, "missing or ambiguous release approval")
    index, _ = document(approvals[0], 64000)
    return checked_index(index, archive, ROOT)


ROW_IDENTITY = ("hotel_id", "source_message_id", "target_message_id")
MAX_CHUNK_ROWS = 40
MAX_INSPECTION_ROWS = 100


def checked_index(index, archive, root, *, inspection=False, allow_read_only_snapshot=False):
    plans = index["plans"]
    if inspection:
        require(index["schema"] == 1 and 0 < len(plans) <= MAX_INSPECTION_ROWS, "invalid inspection index")
    else:
        require(index["schema"] == 1 and len(plans) == 1, "expected one independently executable chunk")
    by_hotel, channel = registry(archive, index, allow_read_only_snapshot=allow_read_only_snapshot)
    identities = {key: set() for key in ROW_IDENTITY}
    operations = set()
    chunks = []
    for item in plans:
        plan, raw = document(item, 64000, root)
        rows = plan["rows"]
        require(len(raw) == item["bytes"]
                and git_blob(raw) == item["git_blob"]
                and plan["native_preflight"] == index["native_preflight"]
                and 0 < len(rows) <= MAX_CHUNK_ROWS, "approved chunk changed")
        require(len(identities["hotel_id"]) + len(rows) <= MAX_INSPECTION_ROWS, "inspection row limit exceeded")
        operation = plan["operation"]
        if inspection:
            require(isinstance(operation, str) and bool(operation) and operation not in operations,
                    "invalid or duplicate inspection operation")
            operations.add(operation)
        for key, seen in identities.items():
            values = {row[key] for row in rows}
            require(len(values) == len(rows) and seen.isdisjoint(values), "duplicate approved " + key)
            seen.update(values)
        for row in rows:
            compare(row, by_hotel[row["hotel_id"]], channel)
        chunks.append(dict(sha256=item["sha256"], operation=operation,
                           hotels=[r["hotel_id"] for r in rows], messages=[r["target_message_id"] for r in rows]))
    return chunks


def git_output(repo, *args):
    result = subprocess.run(["git", "--no-replace-objects", "-C", str(repo), *args],
                            capture_output=True, timeout=15, check=False)
    require(result.returncode == 0, "Git source or application could not be verified")
    return result.stdout


def git_blob(raw):
    return hashlib.sha1(b"blob " + str(len(raw)).encode() + b"\0" + raw).hexdigest()


def verify_git_scope(repo, application_sha, data_sha, index_path, index_blob, index_sha, plans,
                     *, allow_ranked_approval_append=True):
    """Compare immutable Git objects; callers still need authenticated revisions."""
    for commit in (application_sha, data_sha):
        require(re.fullmatch(r"[a-f0-9]{40}", commit) is not None
                and git_output(repo, "rev-parse", commit + "^{commit}").decode().strip() == commit,
                "invalid Git commit identity")
    require(application_sha != data_sha, "data commit equals application")
    git_output(repo, "merge-base", "--is-ancestor", application_sha, data_sha)

    blobs = {index_path: index_blob}
    for plan in plans:
        require(plan["path"] not in blobs, "duplicate Git data path")
        blobs[plan["path"]] = plan["git_blob"]

    raw_changes = git_output(repo, "diff-tree", "-r", "--raw", "-z", "--no-renames",
                             "--no-commit-id", "--no-abbrev", application_sha, data_sha)
    fields = raw_changes.rstrip(b"\0").split(b"\0")
    require(len(fields) % 2 == 0, "invalid Git data diff")
    changes = {}
    for metadata, path in zip(fields[::2], fields[1::2]):
        old_mode, new_mode, old_blob, new_blob, status = metadata.decode("ascii").lstrip(":").split()
        require(new_mode == "100644", "Git data file must be regular")
        changes[path.decode("utf-8")] = (old_mode, old_blob, new_blob, status)

    approval_path = "config/anytour_ranked_approved_indexes.json"
    approval_change = changes.pop(approval_path, None)
    if approval_change is not None:
        require(allow_ranked_approval_append, "Git approval list change outside the transfer data")
        require(approval_path not in blobs and approval_change[0] == "100644"
                and approval_change[3] == "M", "invalid Git approval list change")
        previous = json.loads(git_output(repo, "cat-file", "blob", approval_change[1]))
        revised = json.loads(git_output(repo, "cat-file", "blob", approval_change[2]))
        entry = {"path": index_path, "sha256": index_sha}
        require(isinstance(previous, list) and all(
                    entry["path"] != old["path"] and entry["sha256"] != old["sha256"] for old in previous)
                and revised == [*previous, entry], "Git approval list is not a single append")

    require(set(changes) == set(blobs), "Git changes outside the transfer data")
    for path, blob in blobs.items():
        require(changes[path] == ("000000", "0" * 40, blob, "A"), "Git data blob changed: " + path)


def inspect_input(index_sha, archive, root, index_path, git_source=None, *, allow_read_only_snapshot=False):
    """Check unapproved input bytes; this result never grants execution permission."""
    require(re.fullmatch(r"[a-f0-9]{64}", index_sha) is not None, "invalid index digest")
    require(root.is_absolute() and root.resolve(strict=True) == root and root.is_dir(),
            "invalid inspection root")
    index, raw = document({"path": index_path, "sha256": index_sha}, 64000, root)
    chunks = checked_index(index, archive, root, inspection=True,
                           allow_read_only_snapshot=allow_read_only_snapshot)
    result = {"evidence_only": True, "approval_verified": False, "write_admission": False,
              "index_sha256": index_sha, "chunks": chunks}
    if git_source is not None:
        repo, application_sha, data_sha = git_source
        verify_git_scope(repo, application_sha, data_sha, index_path, git_blob(raw), index_sha, index["plans"])
        result["git_scope"] = {"application_sha": application_sha, "data_source_sha": data_sha}
    return result


def inspect_split_preimages(expected_sha, receipt_path, application_sha):
    """Extract current row preimages for a split wave. Never authorize a write."""
    require(re.fullmatch(r"[a-f0-9]{40}", application_sha or "") is not None,
            "exact installed application SHA required")
    with receipt_path.open("rb") as stream:
        raw = stream.read(256001)
    require(len(raw) <= 256000 and sha(raw) == expected_sha, "native receipt bytes changed")
    value = json.loads(raw)
    require(isinstance(value, dict) and value.get("schema") == 1
            and value.get("application_sha") == application_sha
            and all(type(value.get(k)) is int and value[k] == 0
                    for k in ("production_writes", "provider_writes")),
            "native read-only receipt required")
    rows = value.get("rows")
    match = re.fullmatch(r"v36-([1-9][0-9]*)-([1-9][0-9]*)", value.get("scope", ""))
    require(match is not None and isinstance(rows, list) and 50 <= len(rows) <= 100,
            "expected 50–100 v36 rows")
    start, stop = map(int, match.groups())
    require(stop - start + 1 == len(rows) and all(
        isinstance(row, dict) and row.get("position") == position
        for position, row in enumerate(rows, start)), "native receipt positions changed")

    def positive(item):
        return type(item) is int and item > 0

    def mid(item):
        return isinstance(item, str) and re.fullmatch(r"[1-9][0-9]{0,9}", item) is not None

    def digest(item):
        return isinstance(item, str) and re.fullmatch(r"[a-f0-9]{64}", item) is not None

    require(all(mid(row.get("mid")) and
                ((positive(row.get("tvid")) and mid(row.get("source_mid"))) or
                 (row.get("state") == "held_before_provider" and
                  row.get("reason") == "pair_missing_from_current_cards" and
                  row.get("tvid") is None and row.get("source_mid") is None))
                for row in rows), "invalid native row identity")
    targets = Counter(row["mid"] for row in rows)
    hotels = Counter(row["tvid"] for row in rows)
    eligible, held = [], []
    for row in rows:
        identity = {k: row[k] for k in ("position", "tvid", "mid", "source_mid")}
        state = row.get("state")
        if state == "held_before_provider":
            reason = row.get("reason")
            require(isinstance(reason, str) and re.fullmatch(r"[a-z0-9_]{1,100}", reason),
                    "invalid native hold")
        elif state == "native_preimage_observed":
            source = row.get("source")
            require(isinstance(source, dict)
                    and source.get("hotel_id") == row["tvid"]
                    and source.get("source_message_id") == row["source_mid"]
                    and all(positive(source.get(k)) for k in ("source_publication_id", "source_version_id"))
                    and all(digest(source.get(k)) for k in ("source_content_hash", "source_caption_sha256",
                            "source_file_id_sha256", "source_file_unique_id_sha256"))
                    and positive(row.get("target_published_unixtime"))
                    and type(row.get("target_keyboard_rows")) is int and row["target_keyboard_rows"] >= 0
                    and all(digest(row.get(k)) for k in ("target_caption_sha256",
                            "target_photo_marker_sha256", "target_keyboard_sha256")),
                    "native row preimage incomplete")
            if targets[row["mid"]] == 1 and hotels[row["tvid"]] == 1:
                eligible.append(row)
                continue
            reason = "duplicate_mid_or_tvid_in_wave"
        else:
            raise ValueError("invalid native row state")
        held.append(identity | {"reason": reason})
    return {"evidence_only": True, "write_admission": False, "receipt_sha256": expected_sha,
            "application_sha": application_sha, "scope": value["scope"],
            "preimages": eligible, "held": held}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("approved_index_sha256")
    parser.add_argument("original_zip", type=Path)
    parser.add_argument("--inspect-root", type=Path,
                        help="Read-only preparation root; never an approval or APPLY input")
    parser.add_argument("--inspect-index", help="Relative config index inside the preparation root")
    parser.add_argument("--git-root", type=Path, help="Git repository for the read-only scope comparison")
    parser.add_argument("--application-sha", help="Exact baseline application commit")
    parser.add_argument("--data-source-sha", help="Exact candidate data commit")
    parser.add_argument("--allow-read-only-snapshot", action="store_true",
                        help="Inspect an authenticated detached reader snapshot; never grants APPLY")
    parser.add_argument("--inspect-split-preimages", action="store_true",
                        help="Inspect native v36 JSON preimages without granting write access")
    args = parser.parse_args()
    if args.inspect_split_preimages:
        if args.inspect_root or args.inspect_index or args.git_root or args.data_source_sha or args.allow_read_only_snapshot:
            parser.error("Split inspection needs only the native receipt digest, path and application SHA")
        print(json.dumps(inspect_split_preimages(args.approved_index_sha256, args.original_zip,
                                                args.application_sha), ensure_ascii=False))
        raise SystemExit(0)
    if (args.inspect_root is None) != (args.inspect_index is None):
        parser.error("--inspect-root and --inspect-index must be supplied together")
    git_source = (args.git_root, args.application_sha, args.data_source_sha)
    if any(value is not None for value in git_source):
        if args.inspect_root is None or any(value is None for value in git_source):
            parser.error("Git scope comparison requires all three Git options and inspection mode")
    else:
        git_source = None
    if args.allow_read_only_snapshot and git_source is None:
        parser.error("Snapshot inspection requires the exact Git scope")
    result = (approved_input(args.approved_index_sha256, args.original_zip)
              if args.inspect_root is None else
              inspect_input(args.approved_index_sha256, args.original_zip,
                            args.inspect_root, args.inspect_index, git_source,
                            allow_read_only_snapshot=args.allow_read_only_snapshot))
    print(json.dumps(result, ensure_ascii=False))

