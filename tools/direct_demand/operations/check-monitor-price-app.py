"""Offline comparison of the reviewed PRICE hook and a local APP commit.

Run from the MAX repository with the built hook file, its SHA-256 from collect,
and the full APP commit SHA. Only the ordinary, non-legacy registry is compared.
Transfer and alternate maintenance routes are out of scope. Exit 1 means mismatch,
2 means unknown. A match grants no release or write authority.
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


REGISTRY = "config/promoted_hotel_price_targets.json"
TRANSFER = "config/promoted_hotel_price_transfers_204.json"
MAINTENANCE = "services/PromotedHotelPriceMaintenance.php"


def reader_versions(section, var, error):
    # Match the entire check up to the require, including strict membership.
    ref = "$" + var
    read = "hook_git(['hash-object','--'," + ref + "],'" + error + "')"
    guard = one(r"^ +hook_need\(([^\n]+(?:\n +[^\n]+){0,2}?)\);\n +require_once "
                + re.escape(ref) + r";$", section)
    if section.count(ref) != 3:
        raise ValueError
    single = re.fullmatch(re.escape(read) + r"==='(" + SHA + r")',\s*'" + error + "'", guard)
    if single:
        return (single[1],)
    pair = re.fullmatch(r"in_array\(" + re.escape(read) + r",\s*\['(" + SHA + r")','(" + SHA
                        + r")'\],true\),\s*'" + error + "'", guard)
    if not pair or pair[1] == pair[2]:
        raise ValueError
    return pair.groups()


def ordinary_registry(tail, paired):
    # Only compare the ordinary registry and the final (non-legacy) branch.
    # A live permit is neither read nor inferred from this offline comparison.
    registry = one(r"^    \$registry = ([^;]+);$", tail)
    if not paired:
        if registry != "'" + REGISTRY + "'" or "$expandedApp" in tail:
            raise ValueError
        return None
    if registry != "$transferred\n        ? '" + TRANSFER + "' : '" + REGISTRY + "'":
        raise ValueError
    one(r"^    \$transferred = \(\$permit\['promoted_targets_blob'\] \?\? null\) === \$transferBlob;$", tail)
    lookup = "$maintenance = hook_git(['rev-parse', $installed.':" + MAINTENANCE + "'], 'hook_promoted_app_not_installed');"
    if tail.count(lookup) != 1 or tail.count("$maintenance = ") != 1:
        raise ValueError
    return one(r"^    \$expandedApp = \$maintenance === '(" + SHA + r")';\n"
               r"    \$legacy = \$targetBlob === '" + SHA + r"';\n    if \(\$expandedApp\) \{$", tail)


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
        error = "hook_runtime_changed_stop" if label == "route" else "hook_runtime_changed"
        writers[label] = reader_versions(section, var, error)
    if writers["route"] != writers["attempt"]:
        raise ValueError

    tail = body("hook_native_promoted")
    alternate = ordinary_registry(tail, len(writers["route"]) == 2)
    target = one(r"hook_need\(\$targetBlob === '(" + SHA + r")',", tail)
    choices = one(r"in_array\(\$writer, \[([^\]]+)\], true\)", tail)
    if not re.fullmatch(r"(?:\s*'" + SHA + r"',)+\s*", choices):
        raise ValueError
    writers["promoted_writer"] = re.findall(SHA, choices)
    expanded = tail.split("hook_need($targetBlob === '" + target + "'", 1)[1]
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
    legacy = one(r"^    \$legacy = \$targetBlob === '(" + SHA + r")';$", tail)
    if promoted[MAINTENANCE] == alternate or target == legacy:
        raise ValueError
    promoted[REGISTRY] = target
    recovery = body("hook_reconcile_telegram_button_hold")
    adapter = one(r"\$adapter='([^']+)';", recovery)
    if adapter != "integrations/ChannelPostIncomingAdapter.php":
        raise ValueError
    adapter_sha = one(r"hook_need\(hook_git\(\['hash-object','--',\$adapter\],"
                      r"'hook_runtime_changed'\)==='(" + SHA + r")',", recovery)
    return base, runtime, writers, promoted, {adapter: adapter_sha}, (alternate, legacy)


def mismatches(files, runtime, writers, promoted, recovery):
    failures = []
    if any(files.get(path) != sha for path, sha in runtime.items()):
        failures.append("runtime")
    for role in ("route", "attempt"):
        if files.get(WRITER) not in writers[role]:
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
    base, runtime, writers, promoted, recovery, (alternate, legacy) = constraints(bundle.decode())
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
    if files.get(REGISTRY) == legacy or (alternate and files.get(MAINTENANCE) == alternate):
        raise ValueError
    return {"scope": "ordinary_registry_only", "app": app, "hook_sha256": digest, "writer": files.get(WRITER),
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
