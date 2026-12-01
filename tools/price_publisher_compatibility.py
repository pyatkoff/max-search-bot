#!/usr/bin/env python3
"""Build and verify PRICE publisher evidence for an exact APP candidate.

This is a read-only preflight. It does not install APP, activate a hook, load
production configuration, open the PRICE journal or call providers.
"""

import argparse
import base64
import hashlib
import io
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

CONTRACT = "anytour-price-publisher/v1"
# Runtime dependencies and currently loaded transitive files. Keep conditional
# album/claim code until that shared path has a separate interface.
FILES = (
    "integrations/ChannelPostApiTransport.php",
    "integrations/ChannelPostIncomingAdapter.php",
    "migrations/003_projects_and_manager_access.sql",
    "migrations/004_sources_and_routing.sql",
    "migrations/022_source_handling_mode.sql",
    "migrations/033_channel_post_context.sql",
    "migrations/036_channel_post_member_delivery.sql",
    "migrations/040_channel_post_reconciliation.sql",
    "project.php",
    "services/ChannelPostAdminService.php",
    "services/ChannelPostAutomationService.php",
    "services/ChannelPostButtonTransport.php",
    "services/ChannelPostEntryService.php",
    "services/ChannelPostMemberDeliveryService.php",
    "services/ChannelPostReconciliationState.php",
    "services/ChannelPostRegistryService.php",
    "services/ChannelPostRuntime.php",
    "services/ChannelPostTelegramAlbum.php",
    "services/ChildAgeValueContract.php",
    "services/ConversationDb.php",
    "services/ConversationRecordClock.php",
    "services/DiagnosticLogger.php",
    "services/LegacyActionClassifier.php",
    "services/MaxTlsConfig.php",
    "services/MaxTransport.php",
    "services/ProjectConfig.php",
    "services/ProjectConfiguration.php",
    "services/TourSearchHandoffService.php",
)
ACCEPTED_ANCESTOR = "8164359eba9a633f3f25d743e534386ecffe622f"
FIXTURE_OK = b"PRICE_PUBLISHER_CONTRACT_OK\n"
LIMIT = 16384
SHA1 = re.compile(r"[0-9a-f]{40}")
SHA256 = re.compile(r"[0-9a-f]{64}")


def require(condition, reason):
    if not condition:
        raise ValueError(reason)


def run(args, **kwargs):
    return subprocess.run(
        args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True, **kwargs
    ).stdout


def git(root, *args, input_bytes=None):
    env = {key: val for key, val in os.environ.items() if not key.startswith("GIT_")}
    env["GIT_OPTIONAL_LOCKS"] = "0"
    return run(
        ["git", "-c", "core.fsmonitor=false", "-c", "core.untrackedCache=false",
         "-C", str(root), *args],
        env=env, input=input_bytes,
    )


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def canonical(data):
    return json.dumps(data, sort_keys=True, separators=(",", ":"), ensure_ascii=True).encode("ascii")


def commit(root, value):
    require(isinstance(value, str) and SHA1.fullmatch(value), "exact APP commit required")
    require(git(root, "rev-parse", "--verify", value + "^{commit}").strip().decode() == value,
            "APP candidate is not a commit")
    git(root, "merge-base", "--is-ancestor", ACCEPTED_ANCESTOR, value)
    return value


def status(root, value):
    require(git(root, "rev-parse", "HEAD").strip().decode() == value, "APP HEAD mismatch")
    require(not git(root, "status", "--porcelain", "--untracked-files=no"),
            "APP tracked working tree drift")


def tracked_blobs(root, value):
    blobs = {}
    for record in git(root, "ls-tree", "-r", "-z", value, "--", *FILES).split(b"\0"):
        if not record:
            continue
        header, path = record.decode("ascii").split("\t", 1)
        mode, kind, blob = header.split()
        require(mode == "100644" and kind == "blob" and SHA1.fullmatch(blob),
                "invalid PRICE contract file: " + path)
        blobs[path] = blob
    require(set(blobs) == set(FILES), "PRICE contract file inventory differs")
    objects = io.BytesIO(git(root, "cat-file", "--batch",
                            input_bytes=("\n".join(blobs.values()) + "\n").encode("ascii")))
    hashes = {}
    for path, blob in blobs.items():
        header = objects.readline().split()
        require(len(header) == 3 and header[:2] == [blob.encode("ascii"), b"blob"]
                and header[2].isdigit(), "invalid PRICE contract object: " + path)
        size = int(header[2])
        content = objects.read(size)
        require(len(content) == size and objects.read(1) == b"\n",
                "incomplete PRICE contract object: " + path)
        hashes[path] = sha256(content)
    require(not objects.read(1), "unexpected PRICE contract objects")
    return hashes


def working_files(root, files):
    for name, digest in files.items():
        path = root / name
        require(path.resolve(strict=True) == path and path.is_file()
                and sha256(path.read_bytes()) == digest, "PRICE working file differs: " + name)


def migration_delta(root, baseline, candidate):
    entries = git(root, "diff", "--no-renames", "--name-only", "-z",
                  baseline, candidate, "--", "migrations").split(b"\0")
    return [entry.decode("utf-8") for entry in entries if entry]


def contract_delta(before, after):
    changed = sorted(path for path in FILES if before[path] != after[path])
    require(not any(path.startswith("migrations/") for path in changed),
            "an applied PRICE migration changed")
    return changed


def prepare(root, baseline, candidate, fixture, publisher):
    require(isinstance(publisher, str) and SHA1.fullmatch(publisher),
            "exact PRICE publisher commit required")
    commit(root, baseline)
    commit(root, candidate)
    status(root, candidate)
    files = tracked_blobs(root, candidate)
    working_files(root, files)
    changed = contract_delta(tracked_blobs(root, baseline), files)
    # The fixture is supplied by the trusted consumer. Execute without secrets
    # on an isolated runner before handing the evidence to the signing job.
    fixture = fixture.resolve(strict=True)
    require(not fixture.is_relative_to(root), "fixture must be outside the candidate checkout")
    fixture_digest = sha256(fixture.read_bytes())
    env = {"PATH": os.defpath, "LC_ALL": "C", "TZ": "UTC"}
    php = shutil.which("php")
    require(php is not None, "PHP CLI required for PRICE preflight")
    disabled_functions = ",".join((
        "curl_exec", "curl_multi_exec", "exec", "fsockopen", "mail", "passthru",
        "pcntl_exec", "pfsockopen", "popen", "proc_open", "shell_exec",
        "socket_connect", "socket_create", "stream_socket_client", "system",
    ))
    result = subprocess.run(
        [str(Path(php).resolve()), "-d", "allow_url_fopen=0",
         "-d", "open_basedir=" + os.pathsep.join((str(root), str(fixture.parent))),
         "-d", "disable_functions=" + disabled_functions, str(fixture), str(root)],
        cwd=fixture.parent, env=env, timeout=45, capture_output=True,
    )
    require(result.returncode == 0 and result.stdout == FIXTURE_OK and not result.stderr,
            "PRICE contract fixture failed: " + result.stderr[:512].decode("utf-8", errors="replace").strip())
    require(sha256(fixture.read_bytes()) == fixture_digest, "PRICE fixture changed during preflight")
    status(root, candidate)
    working_files(root, files)
    return {
        "app_commit": candidate,
        "baseline_commit": baseline,
        "changed_contract_files": changed,
        "contract": CONTRACT,
        "files": files,
        "fixture_sha256": fixture_digest,
        "migration_delta": migration_delta(root, baseline, candidate),
        "publisher_commit": publisher,
    }


def openssl(action, key, payload, signature=None):
    with tempfile.TemporaryDirectory(prefix="price-evidence-") as temp:
        data = Path(temp) / "payload"
        data.write_bytes(payload)
        args = ["openssl", "pkeyutl", action, "-inkey", str(key), "-rawin", "-in", str(data)]
        if signature is not None:
            sig = Path(temp) / "signature"
            sig.write_bytes(signature)
            args += ["-pubin", "-sigfile", str(sig)]
        return run(args, timeout=10)


def check_admission(data):
    admission = data["admission"]
    require(isinstance(admission, dict) and set(admission) == {
        "ci", "publisher_package_sha256",
    }, "invalid admission record")
    digest = admission["publisher_package_sha256"]
    require(isinstance(digest, str) and SHA256.fullmatch(digest), "invalid publisher package digest")
    ci = admission["ci"]
    require(isinstance(ci, dict) and set(ci) == {
        "repository", "repository_id", "candidate_sha", "pr_number", "pr_base_sha",
        "pr_head_sha", "tested_merge_sha", "tree_sha", "regression_run_id",
        "regression_attempt", "guard_run_id", "guard_attempt",
    }, "invalid source CI record")
    require(ci["repository"] == "pyatkoff/max-search-bot" and ci["repository_id"] == 1342493152
            and ci["candidate_sha"] == data["app_commit"], "CI checked a different release")
    require(all(isinstance(ci[name], str) and SHA1.fullmatch(ci[name])
                for name in ("candidate_sha", "pr_base_sha", "pr_head_sha", "tested_merge_sha", "tree_sha")),
            "invalid CI revision")
    require(all(type(ci[name]) is int and ci[name] > 0 for name in
                ("pr_number", "regression_run_id", "guard_run_id", "regression_attempt", "guard_attempt"))
            and ci["regression_run_id"] != ci["guard_run_id"]
            and ci["regression_attempt"] == ci["guard_attempt"] == 1, "invalid CI run identity")
    require(data["changed_contract_files"] == [] and data["migration_delta"] == [],
            "automatic admission requires unchanged PRICE contracts")


def payload_from(raw, expected_fixture, expected_publisher):
    data = json.loads(raw)
    require(isinstance(data, dict) and canonical(data) == raw and (set(data) - {"admission"}) == {
        "app_commit", "baseline_commit", "changed_contract_files", "contract", "files",
        "fixture_sha256", "migration_delta", "publisher_commit",
    }, "invalid PRICE evidence payload")
    require(data["contract"] == CONTRACT and data["fixture_sha256"] == expected_fixture
            and SHA256.fullmatch(expected_fixture), "PRICE contract or fixture mismatch")
    require(data["publisher_commit"] == expected_publisher
            and SHA1.fullmatch(expected_publisher), "PRICE publisher commit mismatch")
    files = data["files"]
    require(isinstance(files, dict) and set(files) == set(FILES)
            and all(isinstance(val, str) and SHA256.fullmatch(val) for val in files.values()),
            "invalid PRICE evidence file inventory")
    if "admission" in data:
        check_admission(data)
    return data


def seal(raw, private_key, expected_fixture, expected_publisher):
    payload_from(raw, expected_fixture, expected_publisher)
    signature = openssl("-sign", private_key, raw)
    return canonical({
        "payload": base64.b64encode(raw).decode("ascii"),
        "signature": base64.b64encode(signature).decode("ascii"),
    })


def verify(root, candidate, raw, public_key, expected_fixture, expected_publisher,
           installed=False, against=None, package_file=None):
    require(len(raw) <= LIMIT, "PRICE evidence too large")
    envelope = json.loads(raw)
    require(isinstance(envelope, dict) and canonical(envelope) == raw
            and set(envelope) == {"payload", "signature"}, "invalid PRICE evidence envelope")
    payload = base64.b64decode(envelope["payload"], validate=True)
    signature = base64.b64decode(envelope["signature"], validate=True)
    require(len(signature) == 64, "invalid PRICE evidence signature")
    openssl("-verify", public_key, payload, signature)
    record = payload_from(payload, expected_fixture, expected_publisher)
    if "admission" in record or package_file is not None:
        require("admission" in record and package_file is not None, "bound publisher package required")
        require(package_file.is_absolute() and package_file.resolve(strict=True) == package_file
                and package_file.is_file(), "invalid publisher package path")
        require(sha256(package_file.read_bytes()) == record["admission"]["publisher_package_sha256"],
                "publisher package digest mismatch")
    require(record["app_commit"] == commit(root, candidate), "PRICE evidence commit mismatch")
    baseline = commit(root, record["baseline_commit"])
    if against is not None:
        require(baseline == against, "PRICE evidence predecessor mismatch")
        status(root, against)
    files = tracked_blobs(root, candidate)
    require(record["files"] == files, "PRICE candidate bytes differ from evidence")
    require(record["changed_contract_files"] == contract_delta(tracked_blobs(root, baseline), files)
            and record["migration_delta"] == migration_delta(root, baseline, candidate),
            "PRICE evidence delta differs")
    if against is not None:
        require(not record["migration_delta"], "APP migration needs separate PRICE schema admission")
    if installed:
        status(root, candidate)
        working_files(root, files)
    return record


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    probe = commands.add_parser("prepare")
    probe.add_argument("root", type=Path)
    probe.add_argument("baseline")
    probe.add_argument("candidate")
    probe.add_argument("fixture", type=Path)
    probe.add_argument("publisher_commit")
    sign = commands.add_parser("seal")
    check = commands.add_parser("verify")
    for command in (sign, check):
        command.add_argument("evidence", type=Path)
        command.add_argument("key", type=Path)
        command.add_argument("expected_fixture_sha256")
        command.add_argument("publisher_commit")
    check.add_argument("root", type=Path)
    check.add_argument("candidate")
    check.add_argument("--package-file", type=Path, help="actual publisher bundle to compare with signed CI admission")
    check.add_argument("--installed", action="store_true")
    check.add_argument("--against", help="current installed checkout expected before reset")
    args = parser.parse_args()
    if args.command == "prepare":
        output = canonical(prepare(args.root.resolve(strict=True), args.baseline, args.candidate,
                                   args.fixture, args.publisher_commit))
    else:
        with args.evidence.open("rb") as stream:
            raw = stream.read(LIMIT + 1)
        require(len(raw) <= LIMIT, "PRICE evidence too large")
        if args.command == "seal":
            output = seal(raw, args.key.resolve(strict=True), args.expected_fixture_sha256,
                          args.publisher_commit)
        else:
            result = verify(args.root.resolve(strict=True), args.candidate, raw,
                            args.key.resolve(strict=True), args.expected_fixture_sha256,
                            args.publisher_commit, args.installed, args.against, args.package_file)
            output = canonical({"status": "compatible", "app_commit": result["app_commit"], "evidence_sha256": sha256(raw)})
    # Without a trailing newline the file is already canonical for the next stage.
    sys.stdout.buffer.write(output)


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, TypeError, subprocess.SubprocessError) as error:
        raise SystemExit(f"PRICE compatibility refused: {error}") from None
