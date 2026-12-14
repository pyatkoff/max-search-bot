#!/usr/bin/env python3
"""Keep the existing remote checkout locks while the runner checks the public fence."""

import hashlib
import os
import re
import signal
import subprocess
import sys
import time
from pathlib import Path


def checkout_timeout(_signum, _frame):
    raise TimeoutError("checkout and public containment deadline exceeded")


def observe_manager3(line, sha, capability):
    match = re.fullmatch(rb'manager3_v3_probe=([a-f0-9]{40}):([a-f0-9]{40}):([a-f0-9]{40}):'
                         rb'([a-f0-9]{64}-[a-f0-9]{64}):[a-f0-9]{64}', line)
    if not match or match[1] != sha.encode() or not capability:
        raise RuntimeError('invalid Manager3 probe')
    env = {key: os.environ[key] for key in ('PATH', 'GITHUB_SHA', 'GITHUB_RUN_ID', 'GITHUB_RUN_ATTEMPT',
           'GITHUB_REF', 'GITHUB_REPOSITORY', 'GITHUB_WORKFLOW_REF', 'GITHUB_JOB', 'GITHUB_EVENT_NAME',
           'GITHUB_EVENT_PATH') if key in os.environ}
    env['MANAGER3_SLOT_READ'] = capability
    result = subprocess.run(['node', str(Path(__file__).with_name('manager3_slot_observation.js')),
                             *(part.decode('ascii') for part in match.groups())],
                            env=env, stdin=subprocess.DEVNULL, capture_output=True, timeout=40)
    if result.returncode or result.stdout != b'observed\n':
        raise RuntimeError('Manager3 slot not confirmed')
    return b'manager3_v3_observed=' + hashlib.sha256(line).hexdigest().encode() + b'\n'


def run(script, receipt, sha, deadline, connection):
    capability = os.environ.pop('MANAGER3_SLOT_READ', None)
    payload = script.read_bytes()
    if not payload or len(payload) > 65536 or not re.fullmatch(r"[a-f0-9]{40}", sha):
        raise SystemExit("invalid locked deployment input")
    if not connection or receipt.exists() or receipt.is_symlink():
        raise SystemExit("invalid locked deployment receipt or connection")

    remaining = deadline - int(time.time())
    if not 0 < remaining <= 45 * 60:
        raise TimeoutError("checkout deadline unavailable or already elapsed")

    ready = f"app_migration_gate_ready={sha}"
    pending_zero = f"app_migration_pending_zero={sha}"
    # A Manager3 observation and the ordinary migration acknowledgement
    # are mutually exclusive. Neither can stand in for the other.
    command = f'bash -c "$(head -c {len(payload)})"'
    with subprocess.Popen(
        ["ssh", "-T", *connection, command],
        stdin=subprocess.PIPE, stdout=subprocess.PIPE,
    ) as remote:
        acknowledged = False
        verified = False
        probed = False
        # Migrations retain the enclosing Deploy job's budget. Only the original
        # checkout and public gate share the 45-minute sync limit.
        signal.signal(signal.SIGALRM, checkout_timeout)
        signal.alarm(remaining)
        try:
            remote.stdin.write(payload)
            remote.stdin.flush()
            for raw in remote.stdout:
                if raw.startswith(b'manager3_v3_probe='):
                    if probed or acknowledged or not raw.endswith(b'\n'):
                        raise RuntimeError('unexpected Manager3 probe')
                    probed = True
                    answer = observe_manager3(raw[:-1], sha, capability)
                    remote.stdin.write(answer)
                    remote.stdin.close()
                    continue
                sys.stdout.buffer.write(raw)
                sys.stdout.buffer.flush()
                line = raw.rstrip(b"\n")
                if line == ready.encode():
                    if probed or acknowledged or verified:
                        raise RuntimeError("duplicate locked migration gate")
                    subprocess.run(
                        ["bash", "tools/check_public_runtime_log_fence.sh", "structured_events.log"],
                        check=True,
                    )
                    signal.alarm(0)
                    remote.stdin.write(f"public_log_fence_ok={sha}\n".encode())
                    remote.stdin.flush()
                    remote.stdin.close()
                    acknowledged = True
                elif line == pending_zero.encode():
                    if not acknowledged or verified:
                        raise RuntimeError("unexpected locked migration result")
                    verified = True
        except TimeoutError:
            remote.terminate()
            raise
        finally:
            signal.alarm(0)
            # EOF without the acknowledgement makes the remote stop before SQL.
            if not remote.stdin.closed:
                remote.stdin.close()
        if remote.wait() != 0 or not verified:
            raise RuntimeError("locked checkout/migration did not complete")
    with receipt.open("x", encoding="ascii") as output:
        output.write(pending_zero + "\n")


if __name__ == "__main__":
    if len(sys.argv) < 6:
        raise SystemExit("usage: run_deploy_sync.py SCRIPT RECEIPT SHA CHECKOUT_DEADLINE SSH_ARGS...")
    try:
        run(Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3], int(sys.argv[4]), sys.argv[5:])
    except (OSError, RuntimeError, ValueError, subprocess.SubprocessError) as error:
        print(f"locked_deployment_error: {error}", file=sys.stderr)
        sys.exit(1)
