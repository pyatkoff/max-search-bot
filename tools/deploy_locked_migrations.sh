#!/usr/bin/env bash
# Appended to the existing checkout script and executed by its lock-owning shell.

deploy_check_locked_migration_inodes() {
  deploy_monitor_check_inode
  local catalogue_lock="$(dirname -- "$(pwd -P)")/max-search-bot-private-logs/hotel-catalogue-releases/operation.lock"
  local named opened
  [[ -f "$catalogue_lock" && ! -L "$catalogue_lock" ]] || return 1
  named="$(stat -Lc '%d:%i' -- "$catalogue_lock")" || return 1
  opened="$(stat -Lc '%d:%i' -- "/proc/$$/fd/8")" || return 1
  [[ "$named" == "$opened" ]]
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
  php tools/conversation_db.php migration-status --require-clean
  test "$(git rev-parse HEAD)" = "$expected_sha"
  deploy_check_locked_migration_inodes
  printf 'app_migration_pending_zero=%s\n' "$expected_sha"
}
