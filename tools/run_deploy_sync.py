#!/usr/bin/env python3
"""Keep the existing remote checkout locks while the runner checks the public fence."""

import re
import subprocess
import sys
from pathlib import Path


def run(script, receipt, sha, connection):
    payload = script.read_bytes()
    if not payload or len(payload) > 65536 or not re.fullmatch(r"[a-f0-9]{40}", sha):
        raise SystemExit("invalid locked deployment input")
    if not connection or receipt.exists() or receipt.is_symlink():
        raise SystemExit("invalid locked deployment receipt or connection")

    ready = f"app_migration_gate_ready={sha}"
    pending_zero = f"app_migration_pending_zero={sha}"
    # Read just the script first. The remaining SSH stdin carries exactly one
    # runner acknowledgement after the external public containment check.
    command = f'bash -c "$(head -c {len(payload)})"'
    with subprocess.Popen(
        ["ssh", "-T", *connection, command],
        stdin=subprocess.PIPE, stdout=subprocess.PIPE,
    ) as remote:
        acknowledged = False
        verified = False
        try:
            remote.stdin.write(payload)
            remote.stdin.flush()
            for raw in remote.stdout:
                sys.stdout.buffer.write(raw)
                sys.stdout.buffer.flush()
                line = raw.rstrip(b"\n")
                if line == ready.encode():
                    if acknowledged or verified:
                        raise RuntimeError("duplicate locked migration gate")
                    subprocess.run(
                        ["bash", "tools/check_public_runtime_log_fence.sh", "structured_events.log"],
                        check=True,
                    )
                    remote.stdin.write(f"public_log_fence_ok={sha}\n".encode())
                    remote.stdin.flush()
                    remote.stdin.close()
                    acknowledged = True
                elif line == pending_zero.encode():
                    if not acknowledged or verified:
                        raise RuntimeError("unexpected locked migration result")
                    verified = True
        finally:
            # EOF without the acknowledgement makes the remote stop before SQL.
            if not remote.stdin.closed:
                remote.stdin.close()
        if remote.wait() != 0 or not verified:
            raise RuntimeError("locked checkout/migration did not complete")
    with receipt.open("x", encoding="ascii") as output:
        output.write(pending_zero + "\n")


if __name__ == "__main__":
    if len(sys.argv) < 5:
        raise SystemExit("usage: run_deploy_sync.py SCRIPT RECEIPT SHA SSH_ARGS...")
    try:
        run(Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3], sys.argv[4:])
    except (OSError, RuntimeError, subprocess.SubprocessError) as error:
        print(f"locked_deployment_error: {error}", file=sys.stderr)
        sys.exit(1)
