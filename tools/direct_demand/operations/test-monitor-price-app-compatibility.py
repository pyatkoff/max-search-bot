"""Exercise a signed APP receipt at the same boundary used by the PRICE hook.

Pass an exact, clean APP checkout and the reviewed predecessor commit.
All keys, receipts, fixture files and generated bundles live in a temp directory.
"""

import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile


def run(*args, succeeds=True):
    result = subprocess.run(args, capture_output=True, check=False)
    if succeeds and (result.returncode or result.stderr):
        raise RuntimeError(result.stderr.decode(errors="replace"))
    if not succeeds and result.returncode == 0:
        raise RuntimeError("Unexpected success: " + str(args[0]))
    return result.stdout


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def main(app, baseline, trusted):
    operations = Path(__file__).resolve().parent
    head = run("git", "-C", str(app), "rev-parse", "HEAD").strip().decode()
    publisher = run("git", "-C", str(operations), "rev-parse", "HEAD").strip().decode()
    with tempfile.TemporaryDirectory(prefix="price-app-contract-test-") as tmp:
        root = Path(tmp)
        verifier = root / "verify.py"
        fixture = root / "verify_publisher_contract.php"
        public = root / "public.pem"
        private = root / "private.pem"
        shutil.copyfile(trusted / "tools/price_publisher_compatibility.py", verifier)
        shutil.copyfile(trusted / "tests/price/verify_publisher_contract.php", fixture)
        run("openssl", "genpkey", "-algorithm", "ED25519", "-out", str(private))
        run("openssl", "pkey", "-in", str(private), "-pubout", "-out", str(public))
        trust = {"VERIFIER_SHA256": digest(verifier), "KEY_SHA256": digest(public),
                 "FIXTURE_SHA256": digest(fixture), "PUBLISHER_SHA": publisher}
        trust_file = root / "trust.json"
        trust_file.write_text(json.dumps(trust))

        legacy = root / "legacy.php"
        bundle = root / "manifest.php"
        build = operations / "build-monitor-price-hook.py"
        run(sys.executable, str(build), str(legacy))
        run(sys.executable, str(build), str(bundle), "--app-compatibility-trust", str(trust_file))
        for path in (legacy, bundle):
            run("php", "-l", str(path))
        old, new = legacy.read_text(), bundle.read_text()
        for name in ("HOOK_ROSTER_GZIP_B64", "HOOK_RUNTIME_PINS_B64", "HOOK_WRITER_B64", "HOOK_CONTRACT_B64"):
            pattern = r"^const " + name + r"=(.+);$"
            if re.search(pattern, old, re.M).group(1) != re.search(pattern, new, re.M).group(1):
                raise RuntimeError("Unchanged payload differed: " + name)
        if "const HOOK_EDITOR_COMPAT_B64=" in old or "const HOOK_EDITOR_COMPAT_B64=" not in new:
            raise RuntimeError("APP compatibility must be opt-in")

        unsigned = root / "unsigned.json"
        unsigned.write_bytes(run(sys.executable, str(verifier), "prepare", str(app), baseline, head, str(fixture), publisher))
        record = json.loads(unsigned.read_bytes())
        if record["migration_delta"]:
            raise RuntimeError("Test requires a candidate with no migration delta")
        envelope = run(sys.executable, str(verifier), "seal", str(unsigned), str(private), digest(fixture), publisher)
        book = root / "evidence"
        book.mkdir()
        evidence = book / (head + ".json")
        test = (
            "foreach(array_slice($argv, 6) as $pair) {[$k,$v]=explode('=', $pair, 2); define('PRICE_COMPAT_'.$k,$v);}"
            "define('PRICE_COMPAT_DIRECTORY',$argv[5]);require $argv[1];require $argv[2];"
            "try {monitor_price_verify_app_compatibility($argv[3],$argv[4]);echo \"PRICE_APP_RECEIPT_OK\\n\";}"
            "catch(Throwable $e){echo $e->getMessage();exit(1);}"
        )
        verify = (
            "php", "-r", test, "--", str(operations / "monitor-price-contract.php"),
            str(operations / "monitor-price-app-compatibility.php"), str(app), head, str(root),
            *(name + "=" + sha for name, sha in trust.items()),
        )
        if run(*verify, succeeds=False) != b"hook_compatibility_missing":
            raise RuntimeError("Missing proof must refuse")
        evidence.write_bytes(envelope)
        if run(*verify) != b"PRICE_APP_RECEIPT_OK\n":
            raise RuntimeError("Approved proof was refused")
        value = json.loads(envelope)
        signature = value["signature"]
        value["signature"] = ("B" if signature[0] == "A" else "A") + signature[1:]
        evidence.write_text(json.dumps(value, sort_keys=True, separators=(",", ":")))
        if run(*verify, succeeds=False) != b"hook_publishing_surface_changed":
            raise RuntimeError("Tampered proof must refuse")
        evidence.write_bytes(envelope)
        verifier.write_bytes(verifier.read_bytes() + b"# tamper\n")
        if run(*verify, succeeds=False) != b"hook_compatibility_trust_changed":
            raise RuntimeError("Tampered verifier must refuse")
        print("PRICE_APP_COMPATIBILITY_INTEGRATION_OK verified=1 refused=3 provider_calls=0 production_writes=0")


if __name__ == "__main__":
    if len(sys.argv) not in (3, 4):
        raise SystemExit(f"Usage: {sys.argv[0]} APP_CHECKOUT BASELINE_COMMIT [TRUSTED_TOOL_CHECKOUT]")
    checkout = Path(sys.argv[1]).resolve(strict=True)
    trusted = Path(sys.argv[3]).resolve(strict=True) if len(sys.argv) == 4 else checkout
    main(checkout, sys.argv[2], trusted)
