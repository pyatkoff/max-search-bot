"""Verify the approved v36 data branch against the two independent native artifacts."""
import hashlib
import json
import re
import sys
import zipfile
from pathlib import Path


PUBLISHERS = {"telegram_direct", "telegram_canonical", "max_canonical", "combined_canonical"}
SOURCE_KEYS = (
    "hotel_id", "source_message_id", "source_publication_id", "source_version_id", "source_content_hash",
    "source_caption_sha256", "source_file_id_sha256", "source_file_unique_id_sha256",
)
TARGET_KEYS = ("target_published_unixtime", "target_caption_sha256", "target_photo_marker_sha256")
EDIT_METHODS = {"photo", "video_caption", "button_only"}
PRESERVING_KEYS = ("target_video_preimage_sha256", "target_video_duration", "target_caption_markup_sha256")


def target_evidence(observed):
    method = observed.get("edit_method", "photo")
    require(method in EDIT_METHODS, "telegram_v36_native_preimage_changed")
    evidence = {key: observed[key] for key in (*TARGET_KEYS, "prior_keyboard", "next_caption", "next_caption_sha256")}
    if method != "photo":
        evidence["edit_method"] = method
    if method == "video_caption" or (method == "button_only" and "target_video_preimage_sha256" in observed):
        evidence.update({key: observed[key] for key in PRESERVING_KEYS[:2]})
        require(evidence["target_video_preimage_sha256"] == evidence["target_photo_marker_sha256"]
                and type(evidence["target_video_duration"]) is int and evidence["target_video_duration"] > 0,
                "telegram_v36_native_preimage_changed")
    if method == "button_only":
        evidence["target_caption_markup_sha256"] = observed["target_caption_markup_sha256"]
        require(evidence["target_caption_sha256"] == evidence["next_caption_sha256"],
                "telegram_v36_native_preimage_changed")
    return evidence


def require(ok, reason):
    if not ok:
        raise ValueError(reason)


def file_digest(path):
    with open(path, "rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def read_evidence(path, digest, member):
    require(file_digest(path) == digest, "telegram_v36_artifact_changed")
    with zipfile.ZipFile(path) as archive:
        require(archive.namelist() == [member], "telegram_v36_artifact_inventory_changed")
        require(0 < archive.getinfo(member).file_size <= 1000000, "telegram_v36_artifact_unbounded")
        return json.loads(archive.read(member))


def validate(plan, native, ads):
    require(native["application_sha"] == plan["application_sha"] and native["production_writes"] == 0
            and native["provider_writes"] == 0, "telegram_v36_native_scope_changed")
    require(native["scope"] == plan["scope"] == ads["wave"]
            and native["target_list_sha256"] == ads["target_list_sha256"],
            "telegram_v36_map_changed")
    require(ads["status"] == "COLLECTED" and ads["token_exported"] is False
            and ads["server_writes"] is False and ads["advertising_writes"] is False
            and ads["database_opened"] is False and ads["active_campaigns"] > 0
            and set(ads["publisher"]) == PUBLISHERS
            and all(isinstance(feed["offers"], int) and feed["offers"] > 0
                    and re.fullmatch(r"[a-f0-9]{64}", feed["sha256"] or "")
                    for feed in ads["publisher"].values()),
            "telegram_v36_advertising_scope_unconfirmed")

    targets = {row["position"]: row for row in native["rows"]}
    actual_order = [(row["position"], row["target_message_id"]) for row in plan["rows"]]
    require(actual_order == [(row["position"], row["mid"]) for row in native["rows"]]
            and 50 <= len(actual_order) <= 100 and len(targets) == len(actual_order)
            and ads["target_count"] == len(actual_order), "telegram_v36_wave_order_changed")

    protected = set(ads["direct_matching_mids"])
    for feed in ads["publisher"].values():
        protected.update(feed["matching_mids"])
    for feed in ads["source_states"].values():
        protected.update(feed.get("literal_matches", []))
        protected.update(feed.get("resolved_posts", []))

    ready = 0
    for row in plan["rows"]:
        observed = targets[row["position"]]
        mid = row["target_message_id"]
        if row["state"] == "held":
            continue
        ready += 1
        require(row["state"] == "ready" and mid not in protected and row["advertising"] == "clear_exact",
                "telegram_v36_active_advertising_target")
        evidence = target_evidence(observed)
        require(observed["state"] == "native_preimage_observed"
                and observed["tvid"] == row["hotel_id"]
                and observed["source_mid"] == row["source_message_id"]
                and all(observed["source"][key] == row[key] for key in SOURCE_KEYS)
                and all(row.get(key) == value for key, value in evidence.items())
                and row.get("edit_method", "photo") == evidence.get("edit_method", "photo")
                and all(key not in row or key in evidence for key in PRESERVING_KEYS),
                "telegram_v36_native_preimage_changed")
    return {"scope": plan["scope"], "input_rows": len(actual_order), "ready": ready, "protected": len(protected)}


def compose(native, ads, evidence):
    protected = set(ads["direct_matching_mids"])
    for feed in ads["publisher"].values():
        protected.update(feed["matching_mids"])
    for feed in ads["source_states"].values():
        protected.update(feed.get("literal_matches", []))
        protected.update(feed.get("resolved_posts", []))

    rows, hotels, destinations = [], set(), set()
    for observed in native["rows"]:
        mid = observed["mid"]
        row = {"position": observed["position"], "target_message_id": mid}
        if mid in protected:
            row.update(state="held", reason="active_advertising_target")
        elif observed["state"] != "native_preimage_observed":
            row.update(state="held", reason=observed["reason"])
        elif observed["tvid"] in hotels or mid in destinations:
            row.update(state="held", reason="duplicate_wave_assignment")
        else:
            row.update(state="ready", advertising="clear_exact")
            row.update({key: observed["source"][key] for key in SOURCE_KEYS})
            row.update(target_evidence(observed))
            hotels.add(observed["tvid"])
            destinations.add(mid)
        rows.append(row)

    packet = {
        "schema": 1,
        "operation": "hotel_publisher_v36_split",
        "map_version": "v36",
        "application_sha": native["application_sha"],
        "scope": native["scope"],
        "evidence": evidence,
        "rows": rows,
    }
    validate(packet, native, ads)
    return packet


def compile_packet(args):
    native, native_run, native_id, native_sha, ads, ads_run, ads_id, ads_sha, target = args
    evidence = {name: {"run_id": int(run), "artifact_id": int(artifact), "artifact_sha256": digest}
                for name, run, artifact, digest in (("native", native_run, native_id, native_sha), ("ads", ads_run, ads_id, ads_sha))}
    packet = compose(read_evidence(native, native_sha, "v36-native-preflight.json"),
                     read_evidence(ads, ads_sha, "telegram-v36-ads.json"), evidence)
    output = Path(target)
    raw = json.dumps(packet, ensure_ascii=False, sort_keys=True, separators=(",", ":"), allow_nan=False).encode() + b"\n"
    output.write_bytes(raw)
    print(hashlib.sha256(raw).hexdigest())

def main():
    if len(sys.argv) > 1 and sys.argv[1] == '--compose':
        compile_packet(sys.argv[2:])
        return
    packet, native, native_digest, ads, ads_digest = map(str, sys.argv[1:])
    plan = json.loads(Path(packet).read_bytes())
    summary = validate(plan, read_evidence(native, native_digest, "v36-native-preflight.json"),
                       read_evidence(ads, ads_digest, "telegram-v36-ads.json"))
    print(json.dumps(summary, ensure_ascii=False, sort_keys=True))


if __name__ == "__main__":
    try:
        main()
    except (ValueError, KeyError, TypeError, OSError, zipfile.BadZipFile) as error:
        print(str(error) if type(error) is ValueError and re.fullmatch(r"telegram_v36_[a-z_]+", str(error))
              else "telegram_v36_evidence_invalid", file=sys.stderr)
        sys.exit(2)
