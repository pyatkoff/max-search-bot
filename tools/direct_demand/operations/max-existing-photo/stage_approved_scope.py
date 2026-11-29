"""Materialize exact MAX editor inputs from an approved scope and original receipts."""

import argparse
from datetime import datetime, timedelta
import hashlib
from io import BytesIO
import json
from pathlib import Path
import re
import sys
import zipfile

from run_batch import read_preparation


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def digest(data):
    return hashlib.sha256(data).hexdigest()


ORDERED_OPERATION = "max_ordered_100_existing_posts_read_only"
ORDERED_HEADING_OPERATION = "max_ordered_11_exact_source_headings_read_only"
ORDERED_OPERATIONS = {ORDERED_OPERATION, ORDERED_HEADING_OPERATION}
ORDERED_MODE = "ordered_source_copy"
ORDERED_ARCHIVE_RUN = "46195119335"
ORDERED_ARCHIVE_ZIP = "b0ee7bc45acf99f52386043bed3fe0bc6267c549a208260e50fd3d5cd713a76d"
ORDERED_ARCHIVE_JSON = "403d5a293079cf8b5949fdb514db5bfadf04a372576d9bb20eaebd9a4bcbaed0"
NATIVE_BINDING_KEYS = ("run_id", "job_id", "artifact_id", "workflow_head", "repository_sha",
                       "application_sha", "zip_sha256", "json_sha256")


def build_ordered_scope(pairs_file, pairs_sha, archive_zip, native_zip, binding_file):
    """Compile only rows actually observed by the authenticated reader, preserving source order."""
    pairs = json.loads(read_verified(pairs_file, pairs_sha, 256_000))
    require(isinstance(pairs, list) and 0 < len(pairs) <= 100, "expected 1 to 100 ordered rows")
    for field in ("hotel_id", "offer_id", "source_id", "source_url", "target_mid", "target_url"):
        require(len({row[field] for row in pairs}) == len(pairs), f"duplicate {field} in ordered batch")
    binding = json.loads(binding_file.read_bytes())
    require(set(binding) == set(NATIVE_BINDING_KEYS), "invalid ordered native binding")
    for key in ("run_id", "job_id", "artifact_id"):
        require(type(binding[key]) is int and binding[key] > 0, "invalid native identity")
    for key in ("workflow_head", "repository_sha", "application_sha"):
        require(isinstance(binding[key], str) and re.fullmatch("[0-9a-f]{40}", binding[key]), "invalid native head")
    archive = json.loads(registry_zip(archive_zip, ORDERED_ARCHIVE_ZIP, ORDERED_ARCHIVE_JSON))
    targets = {row["mid"]: row for row in archive["rows"]}
    receipt = json.loads(registry_zip(native_zip, binding["zip_sha256"], binding["json_sha256"]))
    require(receipt["ok"] is True and receipt["operation"] in ORDERED_OPERATIONS
            and str(receipt["native_run_id"]) == str(binding["run_id"])
            and str(receipt["archive_run"]) == ORDERED_ARCHIVE_RUN
            and receipt["scope_sha256"] == pairs_sha
            and all(receipt[key] == binding[key] for key in ("repository_sha", "application_sha"))
            and receipt["target_editor_rights"] is True
            and all(receipt[key] == 0 for key in ("db_writes", "production_writes", "provider_writes", "bot_starts", "ad_clicks"))
            and len(receipt["rows"]) == len(pairs), "invalid ordered read-only receipt")
    later = targets.get(receipt["later_post_mid"])
    require(later and later["published_ms"] == receipt["later_post_timestamp"], "invalid later channel post")
    rows, held = [], []
    for pair, actual in zip(pairs, receipt["rows"]):
        require(all(actual[key] == pair[key] for key in ("hotel_id", "offer_id", "target_mid"))
                and actual["write_admission"] is False, "ordered pair identity changed")
        if actual["state"] == "hold":
            require(isinstance(actual.get("reason"), str) and re.fullmatch("[A-Z_]{3,50}", actual["reason"]),
                    "ordered native hold lacks a reason")
            held.append({"hotel_id": actual["hotel_id"], "reason": actual["reason"]})
            continue
        require(actual["state"] == "observed_for_full_replacement", "unknown ordered preflight state")
        source, target = actual["source"], actual["target"]
        old = targets[pair["target_mid"]]
        require(old["registered"] is False and old["fingerprint"] == pair["target_fingerprint"]
                and old["media"] == pair["target_media"] and old["url"] == pair["target_url"]
                and old["published_ms"] == pair["target_ms"] < later["published_ms"]
                and old["mid"] != later["mid"], "old target differs from approved input")
        require(all(source[key] == pair[key] for key in ("hotel_id", "source_id", "source_url", "target_mid"))
                and all(target[key] == pair[key] for key in ("hotel_id", "target_mid", "target_url", "target_fingerprint", "target_media"))
                and target["registered"] is False and target["published_ms"] == pair["target_ms"]
                and target["provider_url_matches"] is True and source["existing_main_hotel_bindings"] == 0,
                "observed pair differs from approved input")
        row = {field: pair[field] for field in ("hotel_id", "name", "source_id", "source_url", "target_mid",
                                                 "target_url", "target_ms", "target_fingerprint", "target_media")}
        for field in ("source_mid", "source_version", "source_caption_sha256", "source_photo_sha256"):
            row[field] = source[field]
        if receipt["operation"] == ORDERED_HEADING_OPERATION:
            require(actual["source_name"] == pair["source_name"]
                    and re.fullmatch("[a-f0-9]{40}", actual["canonical_map_git_blob"])
                    and source["source_mid"] == pair["original_mid"]
                    and source["source_caption_sha256"] == pair["original_caption_sha256"],
                    "canonical source heading does not match the original post")
            row["source_name"] = actual["source_name"]
            row["canonical_map_git_blob"] = actual["canonical_map_git_blob"]
        if source["source_catalog_id"] == 0:
            row["original_legacy_identity_sha256"] = source["original_legacy_identity_sha256"]
        rows.append({**row, "mode": ORDERED_MODE, "later_post_mid": later["mid"],
                     "later_post_timestamp": later["published_ms"]})
    require(rows, "no observed pairs available to prepare")
    return {"version": 1, "archive_run_id": ORDERED_ARCHIVE_RUN, "archive_sha256": ORDERED_ARCHIVE_ZIP,
            "archive_registry_sha256": ORDERED_ARCHIVE_JSON, "ordered_pairs_sha256": pairs_sha,
            "ordered_input_count": len(pairs), "ordered_native_held": held,
            "rows": rows, "native_source": {**binding, "attempt": 1, "operation": receipt["operation"]},
            "route_readback": {"repository": "pyatkoff/tour-max", "write_calls": 0, "run_id": 0,
                               "job_id": 0, "observed_utc": ""}}


def verify_ordered_activation(scope, activation):
    prior = scope["native_source"]
    require(prior["operation"] in ORDERED_OPERATIONS and 0 < len(scope["rows"]) <= 100
            and all(row["mode"] == ORDERED_MODE for row in scope["rows"])
            and activation.get("native_source") == {key: prior[key] for key in NATIVE_BINDING_KEYS},
            "ordered activation differs from the verified receipt")
    require(activation.get("prepare_only") is True or "preparation_source" in activation,
            "ordered apply requires its saved preparation")

def verify_activation(commit, before, head, path):
    require(commit.get("sha") == head and [row["sha"] for row in commit.get("parents", [])] == [before],
            "activation requires a direct push of one commit")
    files = commit.get("files", [])
    require(len(files) == 1 and files[0]["filename"] == path and files[0]["status"] in {"added", "modified"},
            "activation must change only the MAX2 route evidence file")


def verify_adopted_publisher(comparison, reviewed, activation_path):
    require(comparison.get("status") == "ahead" and comparison.get("behind_by") == 0
            and comparison.get("merge_base_commit", {}).get("sha") == reviewed,
            "activation is outside the accepted publisher history")
    files = {row["filename"] for row in comparison.get("files", [])}
    allowed = {
        activation_path,
        "tools/direct_demand/operations/max-existing-photo/max-route-readback.json",
        "tools/direct_demand/operations/max-existing-photo/max-route-readback-fujairah-2559.json",
        "tools/direct_demand/operations/max-existing-photo/max-route-readback-sugar-119046.json",
        "tools/direct_demand/operations/max-existing-photo/max-route-readback-naithonburi-713.json",
        "tools/direct_demand/operations/max-existing-photo/max-route-readback-single-video-13.json",
        "tools/direct_demand/operations/max-existing-photo/max-route-readback-next-video.json",
        "tools/direct_demand/operations/max-existing-photo/fujairah-caption-correction.json",
        ".github/workflows/read-1566-old-ordinary-max-posts.yml",
        "tools/direct_demand/operations/max-existing-photo/max-native-read-request.json",
    }
    require(activation_path in files and files.issubset(allowed),
            "publisher code changed since the accepted PR")


def replace_route_read(scope, route):
    require(isinstance(route, dict), "invalid MAX2 route evidence")
    held = route.get("route_held")
    fields = set(route)
    if held is not None and scope.get("native_source", {}).get("operation") in ORDERED_OPERATIONS:
        legal = {row["hotel_id"] for row in scope["rows"]}
        require(isinstance(held, list) and all(type(value) is int and value in legal for value in held)
                and len(set(held)) == len(held), "unexpected held MAX target")
        fields.discard("route_held")
    require(fields == {"targets", "run_id", "job_id", "observed_utc"},
            "unexpected MAX2 route evidence fields")
    targets = [{"offer_id": "max_" + str(row["hotel_id"]), "target_mid": row["target_mid"]}
               for row in scope["rows"]]
    require(route["targets"] == targets, "MAX2 route evidence targets differ from the approved scope")
    require(all(type(route[key]) is int and route[key] > 0 for key in ("run_id", "job_id")),
            "invalid MAX2 route run or job")
    timestamp = route["observed_utc"]
    require(isinstance(timestamp, str) and "T" in timestamp
            and datetime.fromisoformat(timestamp).utcoffset() == timedelta(0), "invalid MAX2 route time")
    readback = scope["route_readback"]
    require(readback["repository"] == "pyatkoff/tour-max" and readback["write_calls"] == 0,
            "invalid approved MAX2 read policy")
    for key in ("run_id", "job_id", "observed_utc"):
        readback[key] = route[key]
    if scope.get("native_source", {}).get("operation") in ORDERED_OPERATIONS:
        readback["route_held"] = held or []


def verify_fujairah_activation(scope, activation):
    """Limit the independent scope to the reviewed native receipt and prepared apply."""
    require(isinstance(activation, dict), "invalid Fujairah activation")
    require([row["hotel_id"] for row in scope["rows"]] == [2559]
            and scope["rows"][0]["target_mid"] == "mid.ffffc1752b045fed019f272e99a915c3",
            "invalid approved Fujairah target")
    provided = activation.get("native_source")
    reviewed = scope["native_source"]
    require(isinstance(provided, dict) and all(reviewed.get(key) == value for key, value in provided.items()),
            "Fujairah native evidence differs from the reviewed receipt")
    require(activation.get("prepare_only") is True or "preparation_source" in activation,
            "Fujairah apply requires its saved preparation")


def verify_sugar_activation(scope, activation):
    require(isinstance(activation, dict), "invalid Sugar Marina activation")
    require([row["hotel_id"] for row in scope["rows"]] == [119046], "invalid approved Sugar Marina scope")
    row = scope["rows"][0]
    require(row["target_mid"] == "mid.ffffc1752b045fed019fdb57d2a637db"
            and row["target_photo_count"] == 9 and row["mode"] == "same_hotel_album_button",
            "invalid approved Sugar Marina album")
    provided = activation.get("native_source")
    reviewed = scope["native_source"]
    require(isinstance(provided, dict) and all(reviewed.get(key) == value for key, value in provided.items()),
            "Sugar Marina native evidence differs from the reviewed receipt")
    require(activation.get("prepare_only") is True or "preparation_source" in activation,
            "Sugar Marina apply requires its saved preparation")


def verify_naithonburi_activation(scope, activation):
    require(isinstance(activation, dict), "invalid Naithonburi activation")
    require([row["hotel_id"] for row in scope["rows"]] == [713], "invalid approved Naithonburi scope")
    row = scope["rows"][0]
    require(row["target_mid"] == "mid.ffffc1752b045fed019c660b5cdf2d44"
            and row["mode"] == "same_hotel_media_caption" and row["target_media"] == ["video"] + ["image"] * 8,
            "invalid approved Naithonburi target")
    prior = scope["native_source"]
    provided = activation.get("native_source")
    require(isinstance(provided, dict)
            and type(provided.get("run_id")) is int and provided["run_id"] > prior["run_id"]
            and type(provided.get("artifact_id")) is int and provided["artifact_id"] != prior["artifact_id"]
            and provided.get("application_sha") != prior["application_sha"],
            "Naithonburi requires fresh native evidence for the accepted application")
    require(activation.get("prepare_only") is True or "preparation_source" in activation,
            "Naithonburi apply requires its saved preparation")


def verify_single_video_activation(scope, activation):
    if scope["native_source"]["operation"] == "max_next_video_targets_read_only":
        ids = [82716, 81173, 386, 23283, 32577]
    else:
        ids = [1971, 150, 247, 996, 1124, 61159, 115918, 128087, 70030, 68907, 112914, 178, 120209]
    require([row["hotel_id"] for row in scope["rows"]] == ids
            and all(row["mode"] == "same_hotel_media_button" and row["target_media"] == ["video"]
                    for row in scope["rows"]), "activation differs from the reviewed single-video scope")
    keys = ("run_id", "job_id", "artifact_id", "workflow_head", "repository_sha",
            "application_sha", "zip_sha256", "json_sha256")
    original = {key: scope["native_source"][key] for key in keys}
    require(activation.get("native_source") == original, "single-video activation requires the reviewed native receipt")
    require(activation.get("prepare_only") is True or "preparation_source" in activation,
            "single-video apply requires its saved preparation")


def apply_activation(scope, activation):
    """Refresh evidence for the same editorial scope. Return whether native inputs changed."""
    require(isinstance(activation, dict), "invalid MAX activation")
    prepare_only = activation.get("prepare_only", False)
    require(type(prepare_only) is bool, "invalid MAX preparation mode")
    route = {key: value for key, value in activation.items()
             if key not in {"native_source", "prepare_only", "preparation_source"}}
    if prepare_only:
        require(set(activation) == {"native_source", "prepare_only"}, "prepare-only requires native evidence alone")
    elif "preparation_source" in activation:
        proof = activation["preparation_source"]
        ids = ("run_id", "job_id", "artifact_id")
        require("native_source" in activation and isinstance(proof, dict)
                and set(proof) == set(ids + ("workflow_head", "zip_sha256")), "invalid preparation evidence fields")
        require(all(type(proof[key]) is int and proof[key] > 0 for key in ids)
                and isinstance(proof["workflow_head"], str) and re.fullmatch("[a-f0-9]{40}", proof["workflow_head"])
                and isinstance(proof["zip_sha256"], str) and re.fullmatch("[a-f0-9]{64}", proof["zip_sha256"]),
                "invalid preparation evidence identity")
    previous = scope["native_source"]
    selected = previous
    if "native_source" in activation:
        fresh = activation["native_source"]
        ids = ("run_id", "job_id", "artifact_id")
        heads = ("workflow_head", "repository_sha", "application_sha")
        sums = ("zip_sha256", "json_sha256")
        require(isinstance(fresh, dict) and set(fresh) == set(ids + heads + sums),
                "unexpected native proof fields")
        require(all(type(fresh[key]) is int and fresh[key] > 0 for key in ids), "invalid native proof IDs")
        require(all(isinstance(fresh[key], str) and re.fullmatch("[a-f0-9]{40}", fresh[key]) for key in heads),
                "invalid native proof commit")
        require(all(isinstance(fresh[key], str) and re.fullmatch("[a-f0-9]{64}", fresh[key]) for key in sums),
                "invalid native proof digest")
        selected = {**previous, **fresh}

    if not prepare_only:
        replace_route_read(scope, route)
    scope["native_source"] = selected
    return selected != previous


def read_verified(file, expected, limit):
    with file.open("rb") as stream:
        data = stream.read(limit + 1)
    require(0 < len(data) <= limit and digest(data) == expected, f"{file.name}: invalid receipt bytes")
    return data


def registry_zip(file, expected_zip, expected_json):
    encoded = read_verified(file, expected_zip, 4_000_000)
    with zipfile.ZipFile(BytesIO(encoded)) as archive:
        require(archive.namelist() == ["registry.json"], f"{file.name}: unexpected ZIP members")
        member = archive.getinfo("registry.json")
        require(0 < member.file_size <= 2_000_000, f"{file.name}: invalid registry size")
        data = archive.read(member)
    require(digest(data) == expected_json, f"{file.name}: invalid registry digest")
    return data


def stage_scope(scope_file, approved_digest, archive_file, native_file, stage, route_file=None):
    encoded = read_verified(scope_file, approved_digest, 256_000)
    scope = json.loads(encoded)
    native = scope["native_source"]
    archive_bytes = registry_zip(archive_file, scope["archive_sha256"], scope["archive_registry_sha256"])
    native_bytes = registry_zip(native_file, native["zip_sha256"], native["json_sha256"])

    if route_file is not None:
        with route_file.open("rb") as stream:
            route_bytes = stream.read(16_001)
        require(len(route_bytes) <= 16_000, "MAX2 route evidence file is too large")
        replace_route_read(scope, json.loads(route_bytes))
        encoded = (json.dumps(scope, ensure_ascii=False, indent=2) + "\n").encode()
        approved_digest = digest(encoded)

    entry = stage / "batch_entry.php"
    code, count = re.subn(r"(const MAX_BATCH_SCOPE_SHA256 = ')[a-f0-9]{64}(')",
                          lambda match: match[1] + approved_digest + match[2], entry.read_text())
    require(count == 1, "editor scope constant missing or ambiguous")
    (stage / "scope.json").write_bytes(encoded)
    (stage / "native-targets.json").write_bytes(archive_bytes)
    (stage / "native-source.json").write_bytes(native_bytes)
    entry.write_text(code)


def stage_preparation(file, expected, stage):
    encoded = read_verified(file, expected, 1_000_000)
    with zipfile.ZipFile(BytesIO(encoded)) as archive:
        members = archive.namelist()
        require(len(members) == 3 and set(members) == {"manifest.json", "batch-plan.json", "preparation.json"},
                "unexpected preparation ZIP members")
        for name, target, limit in (("manifest.json", "preparation-scope.json", 256_000),
                                    ("preparation.json", "preparation.json", 128_000)):
            member = archive.getinfo(name)
            require(0 < member.file_size <= limit, f"{name}: invalid preparation member size")
            (stage / target).write_bytes(archive.read(member))
    receipt = stage / "preparation.json"
    rows = read_preparation(receipt, digest(receipt.read_bytes()), stage)
    print("MAX_REUSED_NATIVE_CHECKPOINTS=" + str(sum(row["state"] == "ready_read_only" for row in rows)))


if __name__ == "__main__":
    if sys.argv[1:2] == ["build-ordered"]:
        parser = argparse.ArgumentParser(description=build_ordered_scope.__doc__)
        parser.add_argument("pairs", type=Path)
        parser.add_argument("pairs_sha256")
        parser.add_argument("archive", type=Path)
        parser.add_argument("native", type=Path)
        parser.add_argument("binding", type=Path)
        parser.add_argument("output", type=Path)
        args = parser.parse_args(sys.argv[2:])
        compiled = build_ordered_scope(args.pairs, args.pairs_sha256, args.archive, args.native, args.binding)
        args.output.write_text(json.dumps(compiled, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
        sys.exit(0)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("scope", type=Path)
    parser.add_argument("digest")
    parser.add_argument("archive", type=Path)
    parser.add_argument("native", type=Path)
    parser.add_argument("stage", type=Path)
    parser.add_argument("--preparation", nargs=2, metavar=("ZIP", "SHA256"))
    parser.add_argument("--route-readback", type=Path)
    args = parser.parse_args()
    stage_scope(args.scope, args.digest, args.archive, args.native, args.stage, args.route_readback)
    if args.preparation is not None:
        file, expected = args.preparation
        stage_preparation(Path(file), expected, args.stage)
