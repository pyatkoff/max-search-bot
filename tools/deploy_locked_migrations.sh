#!/usr/bin/env bash
# Defined in the existing checkout script and executed by its lock-owning shell.

deploy_check_outer_migration_inodes() {
  deploy_monitor_check_inode
  local private_root="$(dirname -- "$(pwd -P)")/max-search-bot-private-logs"
  local lock fd named opened
  for fd in 8 7; do
    if [[ "$fd" == 8 ]]; then
      lock="$private_root/hotel-catalogue-releases/operation.lock"
    else
      lock="$private_root/manager2-style-releases/operation.lock"
    fi
    [[ -f "$lock" && ! -L "$lock" ]] || return 1
    named="$(stat -Lc '%d:%i' -- "$lock")" || return 1
    opened="$(stat -Lc '%d:%i' -- "/proc/$$/fd/$fd")" || return 1
    [[ "$named" == "$opened" ]] || return 1
  done
}

# The ordinary APP path has no independently rebound Manager3 pair.
# Never infer compatibility from a pointer or manufacture a registry.
# FD 9 excludes the first provisioner even when neither directory exists.
deploy_manager3_registered=0
deploy_manager3_observation=''
deploy_manager3_candidate=''

deploy_manager3_snapshot() {
  # This source travels with the lock-owning script: neither checkout may
  # substitute a different observer halfway through the migration window.
  python3 -I -S -B - "$deploy_monitor_journal" "$deploy_manager3_registered" <<'M3_OBSERVE'
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import sys

private = Path.cwd().parent / 'max-search-bot-private-logs'
root = private / 'manager3-ui-releases'
history = private / 'manager3-ui-operations'
state = []
version = r'[a-f0-9]{64}-[a-f0-9]{64}'

def require(ok, reason='invalid_state'):
    if not ok:
        raise SystemExit('manager3_core_guard=' + reason)

def identify(path, directory=True):
    info = path.lstat()
    require(path.resolve(strict=True) == path)
    if directory:
        require(stat.S_ISDIR(info.st_mode))
    else:
        require(stat.S_ISREG(info.st_mode) and info.st_nlink == 1)
    state.append((path.name, info.st_dev, info.st_ino, info.st_ctime_ns))
    return info

def held(path, fd, mode='WRITE'):
    require(os.path.samestat(identify(path, False), os.fstat(fd)), 'lock_replaced')
    rows = Path('/proc/self/fdinfo/' + str(fd)).read_text().splitlines()
    require(any(p[:1] == ['lock:'] and p[2:5] == ['FLOCK', 'ADVISORY', mode]
                and p[7:] == ['0', 'EOF'] for p in map(str.split, rows)), 'lock_lost')

def bundled():
    held(Path(sys.argv[1]), 9)
    held(private / 'hotel-catalogue-releases/operation.lock', 8)
    held(private / 'manager2-style-releases/operation.lock', 7)
    names = os.listdir(private)
    if sys.argv[2] == '0':
        require(root.name not in names and history.name not in names, 'unpaired_registry')
        return
    held(root / 'operation.lock', 6, 'READ')
    identify(root)
    entries = set(os.listdir(root))
    require('current' not in entries, 'active_requires_compatible_core')
    require('pending.json' not in entries, 'pending')
    versions = entries - {'operation.lock'}
    for name in sorted(versions):
        require(re.fullmatch(version, name))
        identify(root / name)
    identify(history)
    journal = set(os.listdir(history))
    require('pending' not in journal and 'available' in journal, 'unconfirmed')
    identify(history / 'available')
    require(not os.listdir(history / 'available'), 'unconfirmed')
    journal.remove('available')
    if not journal:
        return
    # In the first-switch protocol, loss of current alone is not rollback.
    # Require both directions of the same completed attempt and a fresh slot.
    require('confirmed-bundled' in journal and len(journal) == 2, 'rollback_unconfirmed')
    kind, _, target = next(iter(journal - {'confirmed-bundled'})).partition('-')
    require(kind == 'confirmed' and target in versions)
    for source, dest in (('bundled', target), (target, 'bundled')):
        slot = history / ('confirmed-' + dest)
        identify(slot)
        require(os.listdir(slot) == ['operation.json'])
        record = slot / 'operation.json'
        info = identify(record, False)
        require(info.st_size <= 1024 and stat.S_IMODE(info.st_mode) == 0o600)
        with open(record, 'rb', opener=lambda p, f: os.open(p, f | os.O_NOFOLLOW | os.O_NONBLOCK)) as stream:
            raw = stream.read(1025)
        digest = json.loads(raw)['intent_sha256']
        require(re.fullmatch(r'[a-f0-9]{64}', digest))
        expected = dict(schema='anytour.manager3-ui-attempt.v1', active=source, target=dest, intent_sha256=digest)
        require(raw == (json.dumps(expected, sort_keys=True, separators=(',', ':')) + '\n').encode())
        require(identify(record, False).st_ctime_ns == info.st_ctime_ns)

try:
    bundled()
except (OSError, ValueError, TypeError, KeyError, RuntimeError):
    raise SystemExit('manager3_core_guard=unconfirmed')
print(hashlib.sha256(json.dumps(state).encode()).hexdigest())
M3_OBSERVE
}

deploy_manager3_core_guard() {
  local app="$1" candidate="$2" root="${1%/*}/max-search-bot-private-logs/manager3-ui-releases"
  [[ -z "$deploy_manager3_candidate" && "$candidate" =~ ^[0-9a-f]{40}$ && "$app" == "$(pwd -P)" ]] || return 1
  deploy_check_outer_migration_inodes || return 1
  if [[ -e "$root" || -L "$root" ]]; then
    [[ -d "$root" && "$(realpath -e -- "$root")" == "$root" &&
       -f "$root/operation.lock" && ! -L "$root/operation.lock" ]] || return 1
    exec 6< "$root/operation.lock" || return 1
    # APP never writes this registry. Allow PHP readers throughout migrations
    # while excluding every pointer change, which requires an exclusive flock.
    flock --shared --timeout 15 --conflict-exit-code 75 6 || return 1
    deploy_manager3_registered=1
  fi
  deploy_manager3_observation="$(deploy_manager3_snapshot)" || return 1
  [[ "$deploy_manager3_observation" =~ ^[0-9a-f]{64}$ ]] || return 1
  deploy_manager3_candidate="$candidate"
  printf '%s\n' manager3_core_guard=bundled
}

deploy_check_locked_migration_inodes() {
  local observed
  [[ -n "$deploy_manager3_candidate" ]] || return 1
  deploy_check_outer_migration_inodes || return 1
  observed="$(deploy_manager3_snapshot)" || return 1
  [[ "$observed" == "$deploy_manager3_observation" ]] ||
    { echo 'manager3_core_guard=changed' >&2; return 1; }
}

deploy_invalidate_writer_state() {
  deploy_check_locked_migration_inodes || return 1
  local private_root="$(dirname -- "$(pwd -P)")/max-search-bot-private-logs"
  local receipt="$private_root/app-writer-state.json"
  [[ -d "$private_root" && "$(realpath -e -- "$private_root")" == "$private_root" ]] || return 1
  [[ ! -L "$receipt" && ( ! -e "$receipt" || -f "$receipt" ) ]] || return 1
  rm -f -- "$receipt"
}

deploy_locked_hotel_op() {
  local rc=0
  /usr/bin/php tools/hotel_retirement_ops.php "$1" || rc=$?
  if [[ "$rc" -eq 3 && "$(id -u)" -ne 0 ]] && command -v sudo >/dev/null 2>&1; then
    sudo -n -- /usr/bin/php tools/hotel_retirement_ops.php "$1"
  else
    return "$rc"
  fi
}

deploy_locked_migrations() {
  local expected_sha="$1" gate
  [[ "$expected_sha" =~ ^[0-9a-f]{40}$ && "$expected_sha" == "$deploy_manager3_candidate" ]] || return 1
  deploy_check_locked_migration_inodes || return 1
  printf 'app_migration_gate_ready=%s\n' "$expected_sha"
  IFS= read -r -t 60 gate && [[ "$gate" == "public_log_fence_ok=$expected_sha" ]] ||
    { echo 'Missing verified runner public log fence' >&2; return 1; }
  deploy_check_locked_migration_inodes || return 1
  deploy_locked_hotel_op migrate083
  php tools/conversation_db.php migrate
  deploy_locked_hotel_op retire-old
  local schema_status
  if ! schema_status="$(php tools/conversation_db.php migration-status --require-clean)"; then
    printf '%s\n' "$schema_status" >&2
    return 1
  fi
  printf '%s\n' "$schema_status"
  test "$(git rev-parse HEAD)" = "$expected_sha"
  deploy_check_locked_migration_inodes || return 1
  printf '%s\n' "$schema_status" | python3 -B tools/deploy_app_writer_state.py "$expected_sha"
  deploy_check_locked_migration_inodes || return 1
  printf 'app_migration_pending_zero=%s\n' "$expected_sha"
}
