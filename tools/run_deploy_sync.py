#!/usr/bin/env python3
"""Keep the existing remote checkout locks while the runner checks the public fence."""

import hashlib
import json
import os
import re
import signal
import subprocess
import sys
import time
from contextlib import contextmanager
from pathlib import Path


ADMISSION_TIMEOUT = 10


def checkout_timeout(_signum, _frame):
    raise TimeoutError("checkout and public containment deadline exceeded")


class _AdmissionExpired(BaseException):
    """Interrupt even a transport that handles ordinary timeout exceptions."""


def _interrupt_admission(_signum, _frame):
    raise _AdmissionExpired()


@contextmanager
def admission_window():
    """Borrow the checkout alarm for one issuer read and signature check."""
    started = time.monotonic()
    checkout, _ = signal.getitimer(signal.ITIMER_REAL)
    if checkout <= 0:
        raise TimeoutError('Manager3 checkout deadline unavailable')
    # Never replace an earlier deadline. On any error run() aborts the
    # exchange and cancels the alarm; no subsequent read or acknowledgement.
    shorter = ADMISSION_TIMEOUT < checkout
    previous = signal.signal(signal.SIGALRM, _interrupt_admission)
    try:
        if shorter:
            signal.setitimer(signal.ITIMER_REAL, ADMISSION_TIMEOUT)
        yield
        elapsed = time.monotonic() - started
        if elapsed >= min(checkout, ADMISSION_TIMEOUT) or signal.getitimer(signal.ITIMER_REAL)[0] <= 0:
            raise _AdmissionExpired()
        if shorter:
            signal.setitimer(signal.ITIMER_REAL, checkout - elapsed)
    except _AdmissionExpired:
        raise TimeoutError('Manager3 admission deadline exceeded') from None
    finally:
        signal.signal(signal.SIGALRM, previous)


def observe_manager3(line, sha, capability, read_admission, admission_key):
    match = re.fullmatch(rb'manager3_v3_probe=([a-f0-9]{40}):([a-f0-9]{40}):([a-f0-9]{40}):'
                         rb'([a-f0-9]{64}-[a-f0-9]{64}):[a-f0-9]{64}', line)
    if not match or match[1] != sha.encode() or not capability:
        raise RuntimeError('invalid Manager3 probe')
    env = {key: os.environ[key] for key in ('PATH', 'GITHUB_SHA', 'GITHUB_RUN_ID', 'GITHUB_RUN_ATTEMPT',
           'GITHUB_REF', 'GITHUB_REPOSITORY', 'GITHUB_WORKFLOW_REF', 'GITHUB_JOB', 'GITHUB_EVENT_NAME',
           'GITHUB_EVENT_PATH') if key in os.environ}
    env['MANAGER3_SLOT_READ'] = capability

    def read_publisher():
        result = subprocess.run(['node', str(Path(__file__).with_name('manager3_slot_observation.js')),
                                 *(part.decode('ascii') for part in match.groups())],
                                env=env, stdin=subprocess.DEVNULL, capture_output=True, timeout=40)
        if result.returncode:
            raise RuntimeError('Manager3 slot not confirmed')
        publisher = json.loads(result.stdout)
        if not isinstance(publisher, dict) or set(publisher) != {'pr', 'comment_id', 'owner_id', 'updated_at'}:
            raise RuntimeError('incomplete Manager3 observation')
        return publisher

    digest = hashlib.sha256(line).hexdigest()
    observed = f'manager3_v3_observed={digest}\n'.encode()
    publisher = read_publisher()
    if read_admission is None:
        return observed, None

    # Only an independent caller may supply the original operation and fresh
    # admission. Never construct that authority from the SSH request or #1122.
    _, base, source, version = (part.decode('ascii') for part in match.groups())

    def canonical(value):
        return json.dumps(value, sort_keys=True, allow_nan=False)

    publisher_digest = hashlib.sha256(canonical(publisher).encode()).hexdigest()
    # The pinned SPKI comes from the trusted caller, never the observed
    # publisher, signer response or SSH side. Neither proof is transferable
    # to another probe or final request, including retries of the same merge.
    if not isinstance(admission_key, str) or not re.fullmatch('[a-f0-9]{88}', admission_key):
        raise RuntimeError('Manager3 admission authority required')

    def signed_read(stage, request_digest=None, previous=None):
        query = dict(schema='anytour.manager3-prewrite.v1', repository=env['GITHUB_REPOSITORY'],
                     stage=stage, nonce=os.urandom(32).hex(), probe_digest=digest,
                     request_digest=request_digest, previous_signature=previous)
        with admission_window():
            response = json.loads(canonical(read_admission(query.copy())))
            if (not isinstance(response, dict) or set(response) != {'grant', 'signature'}
                    or not isinstance(response['signature'], str)
                    or not re.fullmatch('[a-f0-9]{128}', response['signature'])):
                raise RuntimeError('Manager3 admission missing')
            check = canonical(dict(authority=admission_key, query=query, **response))
            result = subprocess.run(['node', str(Path(__file__).with_name('manager3_admission.js'))],
                                    input=check.encode(), env={'PATH': env['PATH']},
                                    capture_output=True, timeout=ADMISSION_TIMEOUT)
            if result.returncode:
                raise RuntimeError('Manager3 admission unconfirmed')
            return canonical(response['grant']), response['signature']

    def expected_grant(action, writer):
        return canonical(dict(action=action, operation=hashlib.sha256((sha + '/' + action).encode()).hexdigest(),
                              repository_sha=sha, package=dict(base=base, source=source, version=version),
                              publisher=publisher, run_id=env['GITHUB_RUN_ID'], run_attempt=1,
                              writer_sha256=writer, admitted=True, price_clear=True))

    # Acknowledging the probe lets the server journal an intent. Refuse
    # known mismatches now, then also check the actual request and writer.
    original, first_signature = signed_read('probe')
    grant = json.loads(original)
    if (not isinstance(grant, dict) or grant.get('action') not in ('activate', 'restore')
            or not isinstance(grant.get('writer_sha256'), str)
            or not re.fullmatch('[a-f0-9]{64}', grant['writer_sha256'])
            or original != expected_grant(grant['action'], grant['writer_sha256'])):
        raise RuntimeError('Manager3 initial admission refused')

    def confirm(request):
        row = re.fullmatch(rb'manager3_v3_(activate|restore)=([a-f0-9]{64}):([a-f0-9]{64}):'
                           rb'([a-f0-9]{64}):([a-f0-9]{64}):[a-f0-9]{64}\n', request)
        if not row or row[2] != digest.encode():
            raise RuntimeError('unexpected Manager3 request')
        action = row[1].decode('ascii')
        if row[3] != grant['operation'].encode() or row[5] != publisher_digest.encode():
            raise RuntimeError('unexpected Manager3 operation')
        expected = expected_grant(action, row[4].decode())
        request_digest = hashlib.sha256(request[:-1]).hexdigest()
        if (original != expected or read_publisher() != publisher
                or signed_read('prewrite', request_digest, first_signature)[0] != original):
            raise RuntimeError('Manager3 operation refused')
        return b'manager3_v3_admitted=' + request_digest.encode() + b'\n'

    return observed, confirm


def run(script, receipt, sha, deadline, connection, *, read_admission=None, admission_key=None):
    """The CLI has no activation authority. Only the synthetic caller injects one."""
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
        confirm = None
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
                    answer, confirm = observe_manager3(raw[:-1], sha, capability, read_admission, admission_key)
                    remote.stdin.write(answer)
                    remote.stdin.flush()
                    if confirm is None:
                        remote.stdin.close()
                    continue
                if raw.startswith((b'manager3_v3_activate=', b'manager3_v3_restore=')):
                    if confirm is None:
                        raise RuntimeError('unexpected Manager3 operation')
                    remote.stdin.write(confirm(raw))
                    confirm = None
                    remote.stdin.close()
                    continue
                sys.stdout.buffer.write(raw)
                sys.stdout.buffer.flush()
                line = raw.rstrip(b"\n")
                if line == ready.encode():
                    if probed or acknowledged or verified or read_admission is not None:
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
