#!/usr/bin/env python3
"""Issue a PRICE receipt from independently resolved CI and immutable Git objects."""
import argparse
import base64
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile

TOOLS = Path(__file__).resolve().parent
sys.path.insert(0, str(TOOLS))
import price_admission_ci as ci
import price_admission_closure as closure
import price_publisher_compatibility as compat


def build_package(repo, public_key_sha256):
    compat.require(compat.SHA256.fullmatch(public_key_sha256), "expected public key fingerprint")
    # The builder and its inputs come solely from the reviewed publisher commit.
    # The candidate APP is never checked out or executed by the authority.
    prefix = "tools/direct_demand/operations/"
    builder = "build-monitor-price-hook.py"
    inputs = (
        builder, "monitor-price-contract.php", "monitor-price-hook-contract.php",
        "update-commercial-price-20261104-remaining1.php",
        "publish-commercial-channel-hotel-feeds-20261103-1.php",
        "monitor-price-after-collection.php", "monitor-price-app-compatibility.php",
        "monitor-price-expanded-roster-20261111.json.gz", "monitor-price-telegram-ads19.php",
    )
    trust = {
        "KEY_SHA256": public_key_sha256,
        "FIXTURE_SHA256": closure.FIXTURE_SHA256,
        "VERIFIER_SHA256": compat.sha256((TOOLS / "price_publisher_compatibility.py").read_bytes()),
        "PUBLISHER_SHA": closure.PUBLISHER_COMMIT,
    }
    with tempfile.TemporaryDirectory(prefix="price-reviewed-carrier-") as directory:
        work = Path(directory)
        for filename in inputs:
            (work / filename).write_bytes(compat.git(repo, "cat-file", "blob",
                                          closure.PUBLISHER_COMMIT + ":" + prefix + filename))
        bundle = work / "publisher.php"
        config = work / "trust.json"
        config.write_bytes(compat.canonical(trust))
        result = json.loads(compat.run([sys.executable, "-I", str(work / builder), str(bundle),
                            "--app-compatibility-trust", str(config)], cwd=work, timeout=30,
                            env={"PATH": os.defpath, "LC_ALL": "C"}))
        content = bundle.read_bytes()
        digest = compat.sha256(content)
        compat.require(result == {"bytes": len(content), "sha256": digest, "pairs": 1000, "supplier_calls": 0},
                       "publisher build receipt mismatch")
        return digest


def collect(repo, installed, candidate, pr, regression, guard, fingerprint):
    ci_receipt = ci.resolve(repo, candidate, pr, regression, guard)
    record = closure.evidence(repo, installed, candidate)
    record["admission"] = {"ci": ci_receipt, "publisher_package_sha256": build_package(repo, fingerprint)}
    payload = compat.canonical(record)
    compat.payload_from(payload, closure.FIXTURE_SHA256, closure.PUBLISHER_COMMIT)
    return payload


def sign_checked(raw, key, fingerprint):
    record = compat.payload_from(raw, closure.FIXTURE_SHA256, closure.PUBLISHER_COMMIT)
    compat.require("admission" in record and len(raw) <= compat.LIMIT, "independent CI evidence required")
    public = compat.run(["openssl", "pkey", "-in", str(key), "-pubout"], timeout=10)
    compat.require(compat.sha256(public) == fingerprint, "signing key differs from external public key fingerprint")
    # RFC 8410 SubjectPublicKeyInfo for Ed25519, followed by the 32-byte public key.
    der = compat.run(["openssl", "pkey", "-pubin", "-outform", "DER"], input=public, timeout=10)
    compat.require(len(der) == 44 and der.startswith(bytes.fromhex("302a300506032b6570032100")),
                   "Ed25519 signing key required")
    return compat.seal(raw, key, closure.FIXTURE_SHA256, closure.PUBLISHER_COMMIT)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("publisher", help="print the reviewed publisher revision to fetch")
    make = commands.add_parser("collect")
    make.add_argument("repo", type=Path)
    for name in ("installed", "candidate"):
        make.add_argument(name)
    for name in ("pr", "regression", "guard"):
        make.add_argument(name, type=int)
    make.add_argument("public_key_sha256")
    sign = commands.add_parser("sign-checked")
    sign.add_argument("private_key", type=Path)
    sign.add_argument("public_key_sha256")
    args = parser.parse_args()
    if args.command == "publisher":
        print(closure.PUBLISHER_COMMIT)
        return
    if args.command == "collect":
        output = collect(args.repo.resolve(strict=True), args.installed, args.candidate,
                         args.pr, args.regression, args.guard, args.public_key_sha256)
        sys.stdout.buffer.write(base64.b64encode(output))
    else:
        encoded = sys.stdin.buffer.read(compat.LIMIT + 1)
        compat.require(len(encoded) <= compat.LIMIT, "oversize proof")
        raw = base64.b64decode(encoded, validate=True)
        sys.stdout.buffer.write(sign_checked(raw, args.private_key, args.public_key_sha256))


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError) as error:
        reason = str(error) if type(error) is ValueError else type(error).__name__
        raise SystemExit(f"PRICE admission refused: {reason}") from None
