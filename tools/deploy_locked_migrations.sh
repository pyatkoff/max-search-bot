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

# Never infer compatibility from a pointer or manufacture a registry.
# FD 9 excludes the first provisioner even when neither directory exists.
deploy_manager3_registered=0
deploy_manager3_observation=''
deploy_manager3_candidate=''
deploy_manager3_checkout=''

deploy_manager3_snapshot() {
  python3 -I -S -B - "$deploy_monitor_journal" "$deploy_manager3_registered" \
    "$deploy_manager3_candidate" "$deploy_manager3_checkout" <<'M3_OBSERVE'
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import types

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

def git(*args):
    return subprocess.check_output(
        ['git', '--no-replace-objects', *args], timeout=15, stderr=subprocess.DEVNULL,
        env={**os.environ, 'GIT_ALLOW_PROTOCOL': '', 'GIT_NO_LAZY_FETCH': '1', 'GIT_OPTIONAL_LOCKS': '0'})

def rotations(ui_active, server):
    active = ui_active or (server and 'current' in os.listdir(private / 'manager3-server/releases'))
    # The bundle was fetched before acquiring fd 6. Read only the pinned Git
    # blob, never a module imported from either mutable checkout. While active
    # even a proposed change to the validator must be rejected before it runs.
    candidate, expected = sys.argv[3:5]
    installed = git('rev-parse', '--verify', 'HEAD^{commit}').decode().strip()
    require(re.fullmatch('[a-f0-9]{40}', installed))
    path = 'tools/manager3_ui_journal.py'
    if active:
        require(installed == expected, 'checkout_changed')
        git('diff', '--quiet', '--no-ext-diff', '--no-textconv', '--ignore-submodules=none',
            installed, candidate, '--', path, 'tools/deploy_locked_migrations.sh')
    entry = git('ls-tree', '-lz', candidate, '--', path)
    match = re.fullmatch(rb'100644 blob ([a-f0-9]{40}) +([0-9]+)\t' + re.escape(path.encode()) + rb'\0', entry)
    require(match and 0 < int(match[2]) <= 65536, 'observer_missing')
    source = git('cat-file', 'blob', match[1].decode())
    require(len(source) == int(match[2]) and
            hashlib.sha1(b'blob ' + match[2] + b'\0' + source).hexdigest().encode() == match[1], 'observer_changed')
    module = types.ModuleType('manager3_ui_journal')
    sys.modules[module.__name__] = module
    exec(compile(source, path, 'exec'), vars(module))
    snapshot = module.observe(Path.cwd(), 6, installed=installed, candidate=candidate)
    require(snapshot.sequence > 0 and (snapshot.active != 'bundled') == ui_active, 'rotation_unconfirmed')
    if server:
        service = module.observe(Path.cwd(), 6, installed=installed, candidate=candidate, server=True)
        require(not snapshot.runs.intersection(service.runs), 'duplicated_command')
        state.append((service.sequence, service.tip, service.active, service.identities))
    if active:
        git('diff', '--quiet', '--no-ext-diff', '--no-textconv', '--ignore-submodules=none',
            installed, '--', *module.CONTRACT_PATHS)
    require(git('rev-parse', '--verify', 'HEAD^{commit}') == (installed + '\n').encode(), 'checkout_changed')
    state.append((match[1].decode(), snapshot.sequence, snapshot.tip, snapshot.active, snapshot.identities))

def observe():
    held(Path(sys.argv[1]), 9)
    held(private / 'hotel-catalogue-releases/operation.lock', 8)
    held(private / 'manager2-style-releases/operation.lock', 7)
    names = os.listdir(private)
    if sys.argv[2] == '0':
        require(root.name not in names and history.name not in names and 'manager3-server' not in names, 'unpaired_registry')
        return
    held(root / 'operation.lock', 6, 'READ')
    identify(root)
    entries = set(os.listdir(root))
    identify(history)
    journal = set(os.listdir(history))
    if 'manager3-server' in names or 'current' in entries or any(name.startswith('confirmed-rotation-') for name in journal):
        return rotations('current' in entries, 'manager3-server' in names)
    require('pending.json' not in entries, 'pending')
    versions = entries - {'operation.lock'}
    for name in sorted(versions):
        require(re.fullmatch(version, name))
        identify(root / name)
    require('pending' not in journal and 'available' in journal, 'unconfirmed')
    identify(history / 'available')
    require(not os.listdir(history / 'available'), 'unconfirmed')
    journal.remove('available')
    if not journal:
        require(not versions, 'unconfirmed')
        return
    # In the first-switch protocol, loss of current alone is not rollback.
    # Require both directions of the same completed attempt and a fresh slot.
    require('confirmed-bundled' in journal and len(journal) == 2, 'rollback_unconfirmed')
    kind, _, target = next(iter(journal - {'confirmed-bundled'})).partition('-')
    require(kind == 'confirmed' and versions == {target})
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
    observe()
except (OSError, ValueError, TypeError, KeyError, RuntimeError, subprocess.SubprocessError):
    raise SystemExit('manager3_core_guard=unconfirmed')
print(hashlib.sha256(json.dumps(state, sort_keys=True).encode()).hexdigest())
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
    if [[ -L "$root/current" || -L "${root%/*}/manager3-server/releases/current" ]]; then
      deploy_manager3_checkout="$(git --no-replace-objects rev-parse --verify 'HEAD^{commit}')" || return 1
    fi
  fi
  deploy_manager3_candidate="$candidate"
  deploy_manager3_observation="$(deploy_manager3_snapshot)" || return 1
  [[ "$deploy_manager3_observation" =~ ^[0-9a-f]{64}$ ]] || return 1
  if [[ -n "$deploy_manager3_checkout" ]]; then
    printf '%s\n' manager3_core_guard=compatible
  else
    printf '%s\n' manager3_core_guard=bundled
  fi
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
  deploy_manager3_checkout="$expected_sha"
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
