"""Materialize exact MAX editor inputs from an approved scope and original receipts."""

import argparse
from datetime import datetime, timedelta
import hashlib
from io import BytesIO
import json
from pathlib import Path
import re
import zipfile

from run_batch import read_preparation


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def digest(data):
    return hashlib.sha256(data).hexdigest()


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
    require(isinstance(route, dict) and set(route) == {"targets", "run_id", "job_id", "observed_utc"},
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
