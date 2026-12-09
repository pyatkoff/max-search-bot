#!/usr/bin/env python3
"""Check an original Manager2 artifact before any activation transport."""
import argparse
from hashlib import sha256
import io
import json
from pathlib import Path
import re
import stat
import zipfile

from manager2_ui_package import ASSETS, MAX_ASSET_BYTES, SHA

REPOSITORY = "pyatkoff/max-search-bot"
WORKFLOW = ".github/workflows/manager2-ui-package.yml"
ROUTE_WORKFLOW = ".github/workflows/manager2-ui-route.yml"
OWNER = 226193297
ARTIFACT_NAME = re.compile(r"manager2-ui-([a-f0-9]{64})")
DIGEST = re.compile(r"[a-f0-9]{64}")
MAX_ZIP_BYTES = len(ASSETS) * (MAX_ASSET_BYTES + 65536) + 65536
MAX_MANIFEST_BYTES = 8192


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def original_receipt(run, jobs, artifact, run_id, artifact_id, current_run, core, *, source=None, pr_number=None):
    require(0 < run_id < current_run and artifact_id > 0 and SHA.fullmatch(core),
            "invalid_retained_reference")
    if run.get("path") == ROUTE_WORKFLOW:
        require(isinstance(source, str) and SHA.fullmatch(source) and source != core
                and type(pr_number) is int and 0 < pr_number <= 999999999, "invalid_routed_reference")
        head, event, branch = source, "push", f"manager2-release/pr-{pr_number}"
        required_jobs = ("manager2-source", "manager2-package / package")
    else:
        require(run.get("path") == WORKFLOW, "retained_run_unconfirmed")
        head, event, branch = core, "workflow_dispatch", "main"
        required_jobs = ("package",)
    require(run.get("id") == run_id and run.get("event") == event and run.get("head_branch") == branch
            and run.get("head_sha") == head and run.get("run_attempt") == 1
            and run.get("status") == "completed" and run.get("conclusion") == "success"
            and run.get("actor", {}).get("id") == OWNER
            and run.get("triggering_actor", {}).get("id") == OWNER
            and all(run.get(key, {}).get("full_name") == REPOSITORY
                    for key in ("repository", "head_repository")), "retained_run_unconfirmed")

    rows = jobs["jobs"]
    require(jobs.get("total_count") == len(rows), "retained_package_job_unconfirmed")
    for name in required_jobs:
        matches = [job for job in rows if job.get("name") == name]
        require(len(matches) == 1 and matches[0].get("run_id") == run_id
                and matches[0].get("head_sha") == head and matches[0].get("run_attempt") == 1
                and matches[0].get("status") == "completed"
                and matches[0].get("conclusion") == "success", "retained_package_job_unconfirmed")

    name = ARTIFACT_NAME.fullmatch(artifact.get("name") or "")
    bound_run = artifact.get("workflow_run") or {}
    digest = artifact.get("digest") or ""
    require(artifact.get("id") == artifact_id and artifact.get("expired") is False
            and bound_run.get("id") == run_id and bound_run.get("head_sha") == head
            and name and digest.startswith("sha256:") and DIGEST.fullmatch(digest[7:])
            and type(artifact.get("size_in_bytes")) is int
            and 0 < artifact["size_in_bytes"] <= MAX_ZIP_BYTES, "retained_artifact_unconfirmed")
    return {"artifact_id": artifact_id, "archive_sha256": digest[7:], "manifest_sha256": name[1]}


def extract_verified(zip_bytes, archive_hash, version, base, source, output):
    require(DIGEST.fullmatch(archive_hash) and DIGEST.fullmatch(version)
            and SHA.fullmatch(base) and SHA.fullmatch(source) and base != source,
            "invalid_retained_package_identity")
    require(0 < len(zip_bytes) <= MAX_ZIP_BYTES
            and sha256(zip_bytes).hexdigest() == archive_hash, "retained_archive_digest_changed")
    assets = {path.rsplit("/", 1)[1] for path in ASSETS}
    names = assets | {"manifest.json"}
    with zipfile.ZipFile(io.BytesIO(zip_bytes)) as archive:
        entries = archive.infolist()
        require(len(entries) == len(names) and {entry.filename for entry in entries} == names,
                "retained_archive_inventory")
        require(all(stat.S_IFMT(entry.external_attr >> 16) in (0, stat.S_IFREG)
                    and 0 < entry.file_size <= (MAX_MANIFEST_BYTES if entry.filename == "manifest.json"
                                                 else MAX_ASSET_BYTES) for entry in entries),
                "retained_archive_types_or_sizes")
        data = {entry.filename: archive.read(entry) for entry in entries}

    manifest_bytes = data["manifest.json"]
    require(sha256(manifest_bytes).hexdigest() == version, "retained_manifest_digest_changed")
    manifest = json.loads(manifest_bytes)
    require(manifest == {
        "schema": "anytour.manager2-ui.v1", "base": base, "source": source,
        "assets": {name: sha256(data[name]).hexdigest() for name in assets},
    }, "retained_manifest_or_assets_changed")
    for name in assets:
        data[name].decode("utf-8")
    output.mkdir(mode=0o700)
    for name, body in data.items():
        (output / name).write_bytes(body)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    modes = parser.add_subparsers(dest="mode", required=True)
    metadata = modes.add_parser("receipt")
    for key in ("run", "jobs", "artifact"):
        metadata.add_argument("--" + key, type=Path, required=True)
    for key in ("run-id", "artifact-id", "current-run"):
        metadata.add_argument("--" + key, type=int, required=True)
    metadata.add_argument("--core", required=True)
    metadata.add_argument("--source", required=True)
    metadata.add_argument("--pr-number", type=int, required=True)
    extract = modes.add_parser("extract")
    extract.add_argument("--archive", type=Path, required=True)
    extract.add_argument("--output", type=Path, required=True)
    for key in ("archive-sha256", "version", "core", "source"):
        extract.add_argument("--" + key, required=True)
    args = parser.parse_args()
    try:
        if args.mode == "receipt":
            run, jobs, artifact = (json.loads(item.read_bytes()) for item in (args.run, args.jobs, args.artifact))
            print(json.dumps(original_receipt(run, jobs, artifact, args.run_id, args.artifact_id,
                                              args.current_run, args.core, source=args.source,
                                              pr_number=args.pr_number)))
        else:
            with args.archive.open("rb") as file:
                archive_bytes = file.read(MAX_ZIP_BYTES + 1)
            extract_verified(archive_bytes, args.archive_sha256, args.version, args.core,
                             args.source, args.output)
    except (ValueError, KeyError, TypeError, AttributeError, OSError, zipfile.BadZipFile, RuntimeError) as error:
        parser.exit(1, f"Manager2 retained package refused ({type(error).__name__})\n")


if __name__ == "__main__":
    main()
