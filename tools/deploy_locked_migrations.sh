#!/usr/bin/env bash
# Defined in the existing checkout script and executed by its lock-owning shell.

deploy_check_locked_migration_inodes() {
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

deploy_invalidate_writer_state() {
  deploy_check_locked_migration_inodes
  local private_root="$(dirname -- "$(pwd -P)")/max-search-bot-private-logs"
  local receipt="$private_root/app-writer-state.json"
  [[ -d "$private_root" && "$(realpath -e -- "$private_root")" == "$private_root" ]] || return 1
  [[ ! -L "$receipt" && ( ! -e "$receipt" || -f "$receipt" ) ]] || return 1
  # No registry creation. When present, keep FD 6 in the existing writer
  # shell after monitor (9), catalogue (8) and Manager2 (7). Shared access
  # allows PHP readers while preventing an independent switch during CORE.
  local registry="$private_root/manager3-ui-releases"
  if [[ -e "$registry" || -L "$registry" ]]; then
    [[ -d "$registry" && "$(realpath -e -- "$registry")" == "$registry" &&
       -f "$registry/operation.lock" && ! -L "$registry/operation.lock" ]] || return 1
    exec 6< "$registry/operation.lock" || return 1
    flock --shared --nonblock 6 || return 1
    # Only use helpers already installed by an earlier reviewed CORE.
    local helper blob
    for helper in tools/manager3_{deploy_prewrite,ui_package,ui_snapshot}.py; do
      [[ -f "$helper" && ! -L "$helper" ]] || return 1
      blob="$(git --no-replace-objects rev-parse --verify "HEAD:$helper")" || return 1
      [[ "$(git hash-object --no-filters -- "$helper")" == "$blob" ]] || return 1
    done
    python3 -ISB tools/manager3_deploy_prewrite.py "$1" "$deploy_monitor_journal" || return 1
    deploy_check_locked_migration_inodes || return 1
  fi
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
  [[ "$expected_sha" =~ ^[0-9a-f]{40}$ ]]
  deploy_check_locked_migration_inodes
  printf 'app_migration_gate_ready=%s\n' "$expected_sha"
  IFS= read -r -t 60 gate && [[ "$gate" == "public_log_fence_ok=$expected_sha" ]] ||
    { echo 'Missing verified runner public log fence' >&2; return 1; }
  deploy_check_locked_migration_inodes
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
  deploy_check_locked_migration_inodes
  printf '%s\n' "$schema_status" | python3 -B tools/deploy_app_writer_state.py "$expected_sha"
  printf 'app_migration_pending_zero=%s\n' "$expected_sha"
}
