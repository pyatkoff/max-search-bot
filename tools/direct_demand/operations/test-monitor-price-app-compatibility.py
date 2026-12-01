"""Exercise a signed APP receipt at the same boundary used by the PRICE hook.

Pass an exact, clean APP checkout and the reviewed predecessor commit.
All keys, receipts, fixture files and generated bundles live in a temp directory.
"""

import base64
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile


def run(*args, succeeds=True, stdin=None):
    result = subprocess.run(args, input=stdin, capture_output=True, check=False)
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
        root = Path(tmp) / 'trust'
        root.mkdir()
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
        bundle = root.parent / "releases" / "stage.php"
        bundle.parent.mkdir(parents=True)
        build = operations / "build-monitor-price-hook.py"
        run(sys.executable, str(build), str(legacy))
        run(sys.executable, str(build), str(bundle), "--app-compatibility-trust", str(trust_file))
        bundle = bundle.rename(bundle.with_name(digest(bundle) + ".php"))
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
        # Synthetic CI metadata for the PHP boundary test. The production signer
        # independently obtains the run identity and revisions from GitHub.
        ci = {"repository": "pyatkoff/max-search-bot", "repository_id": 1342493152,
              "candidate_sha": head, "pr_number": 1, "pr_base_sha": baseline, "pr_head_sha": head,
              "tested_merge_sha": head, "tree_sha": run("git", "-C", str(app), "rev-parse", "HEAD^{tree}").strip().decode(),
              "regression_run_id": 1, "regression_attempt": 1, "guard_run_id": 2, "guard_attempt": 1}

        def sign_current_package():
            record["admission"] = {"ci": ci, "publisher_package_sha256": digest(bundle)}
            unsigned.write_text(json.dumps(record, separators=(",", ":"), sort_keys=True))
            return run(sys.executable, str(verifier), "seal", str(unsigned), str(private), digest(fixture), publisher)

        envelope = sign_current_package()
        book = root / "evidence"
        book.mkdir()
        evidence = book / (head + ".json")
        # Exercise the embedded editor exactly as the collector launches it:
        # trusted header, inlined compatibility function, PHP on stdin.
        encoded = re.search(r'^const HOOK_EDITOR_COMPAT_B64="([A-Za-z0-9+/=]+)";$', new, re.M).group(1)
        compat = base64.b64decode(encoded, validate=True).decode()
        # Relocate the fixed deployment directory only within the disposable PHP probe.
        compat = compat.replace("/var/lib/anytour-price-publisher/releases", str(bundle.parent))
        header = "<?php\ndeclare(strict_types=1);\n"
        for name, val in {**trust, "DIRECTORY": str(root)}.items():
            header += "const PRICE_COMPAT_" + name + "=" + json.dumps(val) + ";\n"
        header += "require " + json.dumps(str(operations / "monitor-price-contract.php")) + ";\n"
        invoke = (
            "try {monitor_price_verify_app_compatibility(" + json.dumps(str(app)) + "," + json.dumps(head) + ");"
            'echo "PRICE_APP_RECEIPT_OK\\n";} catch(Throwable $e){echo $e->getMessage();exit(1);}'
        )
        # Run the bundled parent helper itself and inspect its real stdin header.
        child_helper = new[new.index("function hook_child("):new.index("/** The child has exited.")]
        launch_probe = root / "launch-probe.php"
        launch_probe.write_text(
            header + "const HOOK_CONTRACT_B64=''; const HOOK_EDITOR_COMPAT_B64='';\n"
            "function hook_need(bool $ok,string $why):void {monitor_price_require($ok,$why); }\n"
            + child_helper + """$probe='echo json_encode(["ok"=>true,"path"=>PRICE_COMPAT_PARENT_PACKAGE_FILE]);';
echo hook_child($probe, ["APPROVED_UPDATE_TOURVISOR_ID"=>1])["path"];""")
        if run("php", str(launch_probe)).decode() != str(launch_probe):
            raise RuntimeError("Bundled editor did not inherit its parent filename")
        parent = (header + compat + invoke).encode()

        def verify_editor(succeeds=True):
            child_header = ("const APPROVED_UPDATE_TOURVISOR_ID=1;\nconst PRICE_COMPAT_PARENT_PACKAGE_FILE="
                            + json.dumps(str(bundle)) + ";\n")
            return run("php", stdin=(header + child_header + compat + invoke).encode(), succeeds=succeeds)

        unbound = (header + "const APPROVED_UPDATE_TOURVISOR_ID=1;\n" + compat + invoke).encode()
        if run("php", stdin=unbound, succeeds=False) != b"hook_compatibility_entry_changed":
            raise RuntimeError("Editor without a parent generation must refuse")
        if verify_editor(False) != b"hook_compatibility_missing":
            raise RuntimeError("Missing proof must refuse")
        evidence.write_bytes(envelope)
        if verify_editor() != b"PRICE_APP_RECEIPT_OK\n":
            raise RuntimeError("Approved proof was refused")
        original = bundle.read_bytes()
        bundle.write_bytes(original + b"// different package\n")
        if verify_editor(False) != b"hook_publishing_surface_changed":
            raise RuntimeError("Signed receipt for a different package must refuse")
        original_path = bundle
        bundle = bundle.with_name(hashlib.sha256(parent).hexdigest() + ".php")
        bundle.write_bytes(parent)
        evidence.write_bytes(sign_current_package())
        if run("php", str(bundle)) != b"PRICE_APP_RECEIPT_OK\n" or verify_editor() != b"PRICE_APP_RECEIPT_OK\n":
            raise RuntimeError("Parent and stdin editor must verify the same signed file")
        moved = root / "moved.php"
        moved.write_bytes(parent)
        if run("php", str(moved), succeeds=False) != b"hook_compatibility_entry_changed":
            raise RuntimeError("Copied parent must not validate a different running file")
        bundle = original_path
        bundle.write_bytes(original)
        value = json.loads(envelope)
        signature = value["signature"]
        value["signature"] = ("B" if signature[0] == "A" else "A") + signature[1:]
        evidence.write_text(json.dumps(value, sort_keys=True, separators=(",", ":")))
        if verify_editor(False) != b"hook_publishing_surface_changed":
            raise RuntimeError("Tampered proof must refuse")
        evidence.write_bytes(envelope)
        verifier.write_bytes(verifier.read_bytes() + b"# tamper\n")
        if verify_editor(False) != b"hook_compatibility_trust_changed":
            raise RuntimeError("Tampered verifier must refuse")
        print("PRICE_APP_COMPATIBILITY_INTEGRATION_OK verified=3 refused=6 provider_calls=0 production_writes=0")


if __name__ == "__main__":
    if len(sys.argv) not in (3, 4):
        raise SystemExit(f"Usage: {sys.argv[0]} APP_CHECKOUT BASELINE_COMMIT [TRUSTED_TOOL_CHECKOUT]")
    checkout = Path(sys.argv[1]).resolve(strict=True)
    trusted = Path(sys.argv[3]).resolve(strict=True) if len(sys.argv) == 4 else checkout
    main(checkout, sys.argv[2], trusted)
