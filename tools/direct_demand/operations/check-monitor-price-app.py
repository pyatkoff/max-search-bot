"""Offline comparison of the reviewed PRICE hook and a local APP commit.

Run from the MAX repository with the built hook file, its SHA-256 from collect,
and the full APP commit SHA. Only the expanded registry is supported. Exit 1
means mismatch, 2 means unknown. A match grants no release or write authority.
No candidate code is executed. Live locks, grants and worktree checks still apply.
Use only the reviewed builder format. The parser recognizes specific PHP guards. Run with the local APP history already fetched.
"""
import argparse
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess

WRITER = "services/PromotedHotelPriceWriter.php"
SHA = r"[a-f0-9]{40}"


def one(pattern, source):
    value, = re.findall(pattern, source, re.MULTILINE)
    return value


def constraints(source):
    def body(name):
        return one(r"^function " + name + r"\([^\n]*\{\n([\s\S]*?)^\}$", source)

    base = one(r'^const HOOK_ACCEPTED_BASE="(' + SHA + r')";$', source)
    encoded = one(r'^const HOOK_RUNTIME_PINS_B64="([A-Za-z0-9+/=]+)";$', source)
    pairs = json.loads(base64.b64decode(encoded, validate=True), object_pairs_hook=list)
    runtime = dict(pairs)
    if (len(runtime) != 23 or len(pairs) != 23 or WRITER in runtime
            or not all(isinstance(k, str) and re.fullmatch(SHA, v) for k, v in runtime.items())):
        raise ValueError

    writers = {}
    for label, name, var in (("route", "hook_route_provider_url", "reader"),
                             ("attempt", "hook_attempt_readback", "publicReader")):
        section = body(name)
        one(r"\$" + var + r"=(?:getcwd\(\)|\$root)\.'/" + re.escape(WRITER) + r"';", section)
        writers[label] = one(r"hook_need\(hook_git\(\['hash-object','--',\$" + var
                             + r"\],'hook_runtime_changed(?:_stop)?'\)==='(" + SHA + r")',", section)

    tail = body("hook_native_promoted")
    registry = one(r"\$registry = '([^']+)';", tail)
    if registry != "config/promoted_hotel_price_targets.json":
        raise ValueError
    target = one(r"hook_need\(\$targetBlob === '(" + SHA + r")',", tail)
    choices = one(r"in_array\(\$writer, \[([^\]]+)\], true\)", tail)
    if not re.fullmatch(r"(?:\s*'" + SHA + r"',)+\s*", choices):
        raise ValueError
    writers["promoted_writer"] = re.findall(SHA, choices)
    expanded = tail.split("hook_need($targetBlob ===", 1)[1]
    lookup = "$writer = hook_git(['rev-parse', $installed.':" + WRITER + "'], 'hook_promoted_app_not_installed');"
    if expanded.count(lookup) != 1 or expanded.count("$writer =") != 1:
        raise ValueError
    files = one(r"\$pins = \[([^\]]+)\];\s*\}\s*\$pins\[\$registry\] = \$targetBlob;", expanded)
    # Reject new dynamic entries or subsequent reassignment instead of ignoring them.
    # The only remaining references must be the iteration and two hash checks.
    references = [line.strip() for line in expanded.splitlines() if "$pins" in line]
    if references != [
        "$pins = [",
        "$pins[$registry] = $targetBlob;",
        "foreach ($pins as $file => $expected) {",
        "$actual = hook_git(array_merge(['hash-object','--'], array_keys($pins)), 'hook_promoted_app_changed');",
        r"""hook_need(explode("\n", $actual) === array_values($pins), 'hook_promoted_app_changed');""",
    ]:
        raise ValueError
    if not re.fullmatch(
            r"\s*'services/PromotedHotelPriceMaintenance\.php'=>'" + SHA + r"',"
            r"\s*'" + re.escape(WRITER) + r"'=>\$writer,"
            r"\s*'tools/prepare_promoted_hotel_prices\.py'=>'" + SHA + r"',\s*", files):
        raise ValueError
    promoted = dict(re.findall(r"'([^']+)'=>'(" + SHA + r")'", files))
    promoted[registry] = target
    recovery = body("hook_reconcile_telegram_button_hold")
    adapter = one(r"\$adapter='([^']+)';", recovery)
    if adapter != "integrations/ChannelPostIncomingAdapter.php":
        raise ValueError
    adapter_sha = one(r"hook_need\(hook_git\(\['hash-object','--',\$adapter\],"
                      r"'hook_runtime_changed'\)==='(" + SHA + r")',", recovery)
    return base, runtime, writers, promoted, {adapter: adapter_sha}


def mismatches(files, runtime, writers, promoted, recovery):
    failures = []
    if any(files.get(path) != sha for path, sha in runtime.items()):
        failures.append("runtime")
    for role in ("route", "attempt"):
        if files.get(WRITER) != writers[role]:
            failures.append(role)
    if files.get(WRITER) not in writers["promoted_writer"]:
        failures.append("promoted_writer")
    if any(files.get(path) != sha for path, sha in promoted.items()):
        failures.append("promoted_files")
    if any(files.get(path) != sha for path, sha in recovery.items()):
        failures.append("telegram_recovery")
    return failures


def git(*args):
    env = dict(os.environ, GIT_ALLOW_PROTOCOL="", GIT_NO_LAZY_FETCH="1")
    return subprocess.check_output(["git", "--no-replace-objects", *args], env=env, stderr=subprocess.DEVNULL)


def compare(bundle, digest, app):
    if hashlib.sha256(bundle).hexdigest() != digest or not re.fullmatch(SHA, app):
        raise ValueError
    base, runtime, writers, promoted, recovery = constraints(bundle.decode())
    if git("cat-file", "-t", app) != b"commit\n":
        raise ValueError
    git("merge-base", "--is-ancestor", base, app)
    files = {}
    for row in git("ls-tree", "-rz", app).split(b"\0"):
        if row:
            meta, path = row.split(b"\t", 1)
            mode, kind, sha = meta.split()
            if kind == b"blob" and mode in (b"100644", b"100755"):
                files[path.decode(errors="surrogateescape")] = sha.decode()
    return {"app": app, "hook_sha256": digest, "writer": files.get(WRITER),
            "mismatches": mismatches(files, runtime, writers, promoted, recovery)}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("bundle", type=Path)
    parser.add_argument("sha256")
    parser.add_argument("app")
    args = parser.parse_args()
    try:
        report = compare(args.bundle.read_bytes(), args.sha256, args.app)
    except (OSError, subprocess.CalledProcessError, ValueError, TypeError, RecursionError):
        parser.error("Cannot verify the hook format, digest or APP history")
    print(json.dumps(report))
    raise SystemExit(int(bool(report["mismatches"])))
