#!/usr/bin/env bash
# Source in the checkout-sync shell. FD 8 holds the catalogue publishers'
# operation lock through the checkout switch. Shell exit also releases it.
deploy_appleservice39_catalogue_guard() (
  set -o pipefail
  local releases="$1" candidate="$2" pointer="$1/current"
  if [[ -e "$releases/pending.json" || -L "$releases/pending.json" ]]; then
    printf '%s\n' appleservice39_catalogue_guard=release_pending >&2
    return 1
  fi
  [[ -e "$pointer" || -L "$pointer" ]] || return 0
  local target version data_pin reader_pin actual_data incoming_reader incoming_catalogue bundled
  target="$(readlink -- "$pointer")" || return
  version="${target##*/}"
  [[ "$version" =~ ^([a-f0-9]{64})-([a-f0-9]{64})$ ]] || return 1
  data_pin="${BASH_REMATCH[1]}" reader_pin="${BASH_REMATCH[2]}"
  [[ "$target" == "$releases/$version" && "$(realpath -e -- "$target")" == "$target" &&
     -f "$target/catalogue.json" && ! -L "$target/catalogue.json" ]] || return 1
  actual_data="$(sha256sum -- "$target/catalogue.json")" || return
  incoming_reader="$(git show "$candidate:services/AppleService39PilotCatalog.php" | sha256sum)" || return
  incoming_catalogue="$(git show "$candidate:resources/appleservice39-pilot-entries.json" | sha256sum)" || return
  bundled="$(sha256sum -- resources/appleservice39-pilot-entries.json)" || return
  if [[ "${actual_data%% *}" != "$data_pin" || "${incoming_reader%% *}" != "$reader_pin" ||
        "${incoming_catalogue%% *}" != "${bundled%% *}" ]]; then
    printf '%s\n' appleservice39_catalogue_guard=incompatible_release >&2
    return 1
  fi
  printf '%s\n' appleservice39_catalogue_guard=compatible
)

deploy_manager2_style_guard() (
  set -o pipefail
  local releases="$1" candidate="$2" pointer="$1/current"
  if [[ -e "$releases/pending.json" || -L "$releases/pending.json" ]]; then
    printf '%s\n' manager2_style_guard=release_pending >&2
    return 1
  fi
  [[ -e "$pointer" || -L "$pointer" ]] || return 0
  local target version expected_css expected_contract actual_css incoming_contract paths file pin
  target="$(readlink -- "$pointer")" || return
  version="${target##*/}"
  [[ "$version" =~ ^([a-f0-9]{64})-([a-f0-9]{64})$ ]] || return 1
  expected_css="${BASH_REMATCH[1]}" expected_contract="${BASH_REMATCH[2]}"
  [[ "$target" == "$releases/$version" && "$(realpath -e -- "$target")" == "$target" &&
     -f "$target/style.css" && ! -L "$target/style.css" ]] || return 1
  actual_css="$(sha256sum -- "$target/style.css")" || return
  paths="$(php -r 'require "services/Manager2WorkspaceStyle.php"; echo implode("\n", Manager2WorkspaceStyle::CONTRACT_FILES);')" || return
  [[ -n "$paths" ]] || return 1
  incoming_contract="$(
    while IFS= read -r file; do
      pin="$(git show "$candidate:$file" | sha256sum)" || exit 1
      printf '%s:%s\n' "$file" "${pin%% *}"
    done <<< "$paths" | sha256sum
  )" || return
  if [[ "${actual_css%% *}" != "$expected_css" || "${incoming_contract%% *}" != "$expected_contract" ]]; then
    printf '%s\n' manager2_style_guard=incompatible_release >&2
    return 1
  fi
  printf '%s\n' manager2_style_guard=compatible
)

# FD 7 shares only the Manager2 activation lock. CORE holds both locks while
# switching the checkout; Manager2 activations never take the catalogue lock.
deploy_lock_manager2_release() {
  local releases="$1" lock="$1/operation.lock" named_inode open_inode
  mkdir -p -m 0700 -- "$releases" || return
  [[ "$(realpath -e -- "$releases")" == "$releases" ]] || return 1
  if [[ ! -e "$lock" && ! -L "$lock" ]]; then
    (umask 077; set -C; : > "$lock") 2>/dev/null || true
  fi
  [[ -f "$lock" && ! -L "$lock" ]] || return 1
  exec 7< "$lock" || return
  flock --exclusive --timeout 15 --conflict-exit-code 75 7 || return
  named_inode="$(stat -Lc '%d:%i' -- "$lock")" || return
  open_inode="$(stat -Lc '%d:%i' -- "/proc/$$/fd/7")" || return
  [[ -f "$lock" && ! -L "$lock" && "$named_inode" == "$open_inode" ]]
}

# APP shares the existing Manager3 reader lock. Keep the descriptor in the
# checkout shell through migrations. Never queue behind an active UI switch.
deploy_check_manager3_lock() {
  local root="$1" lock="$1/operation.lock" named opened
  # An unchanged inode also survives unlock. Confirm the lock on this
  # open file description, without taking it again or converting it.
  awk '$1 == "lock:" && $3 == "FLOCK" && $4 == "ADVISORY" && $5 == "READ" &&
       $8 == "0" && $9 == "EOF" { held=1 } END { exit !held }' "/proc/$$/fdinfo/6" || return 1
  if [[ "$deploy_manager3_bundled" == 1 ]]; then
    [[ ! -e "$root" && ! -L "$root" ]] || return 1
    named="$(stat -Lc '%d:%i' -- "${root%/*}")" || return 1
    opened="$(stat -Lc '%d:%i' -- "/proc/$$/fd/6")" || return 1
    [[ "$named" == "$opened" ]]
    return
  fi
  [[ "$(realpath -e -- "$root")" == "$root" && -f "$lock" && ! -L "$lock" ]] || return 1
  named="$(stat -Lc '%d:%i:%h' -- "$lock")" || return 1
  opened="$(stat -Lc '%d:%i' -- "/proc/$$/fd/6")" || return 1
  [[ "$named" == "$opened:1" && ! -e "$root/pending.json" && ! -L "$root/pending.json" ]] || return 1
  if [[ -n "$deploy_manager3_target" ]]; then
    [[ -L "$root/current" && "$(readlink -- "$root/current")" == "$deploy_manager3_target" ]]
  else
    [[ ! -e "$root/current" && ! -L "$root/current" ]]
  fi
}

deploy_lock_manager3_release() {
  local root="$1" lock="$1/operation.lock"
  # APP never initializes a PHP-visible registry. The first provisioning
  # must take the exclusive parent lock under the sole publisher and verify
  # PHP reader access before exposing a complete registry.
  deploy_manager3_target=
  deploy_manager3_bundled=0
  if [[ ! -e "$root" && ! -L "$root" ]]; then
    deploy_manager3_bundled=1
    exec 6< "${root%/*}" || return 1
    flock --shared --nonblock 6 || return 1
    deploy_check_manager3_lock "$root"
    return
  fi
  [[ "$(realpath -e -- "$root")" == "$root" ]] || return 1
  [[ -f "$lock" && ! -L "$lock" ]] || return 1
  exec 6< "$lock" || return 1
  flock --shared --nonblock 6 || return 1
  # Persist in the lock-owning shell for the checks before reset and through migrations.
  if [[ -e "$root/current" || -L "$root/current" ]]; then
    deploy_manager3_target="$(readlink -- "$root/current")" || return 1
  fi
  deploy_check_manager3_lock "$root"
}

# Read-only check of the active package base, installed APP and proposed APP.
# Use the approved copy independently of the candidate's checkout script.
deploy_manager3_compatible_app() {
  local base="$1" installed="$2" candidate="$3" revision
  [[ "$base" =~ ^[0-9a-f]{40}$ ]] || return 1
  # A retained overlay must not mask a new bundled UI or outlive its
  # Manager3 read endpoints. Adoption needs a separate coordinated switch.
  # startJson(), its session/ACL boundary and the shared readers are not
  # Manager3-prefixed. Without independent evidence for these exact commits
  # require unchanged Git objects and modes. Do not run proposed PHP.
  [[ "$installed" =~ ^[0-9a-f]{40}$ && "$candidate" =~ ^[0-9a-f]{40}$ ]] || return 1
  for revision in "$base" "$installed" "$candidate"; do
    [[ "$(git --no-replace-objects cat-file -t "$revision")" == commit ]] || return 1
  done
  # The publisher must run this function from a trusted checkout, before merging
  # even a rollback. A candidate cannot prove that its own guard still runs.
  local path
  for path in .github/workflows/deploy.yml tools/deploy_hotel_catalogue_guard.sh tools/deploy_locked_migrations.sh; do
    [[ "$(git --no-replace-objects cat-file -t "$base:$path")" == blob ]] || return 1
  done
  for revision in "$installed" "$candidate"; do
    git --no-replace-objects merge-base --is-ancestor "$base" "$revision" || return 1
    git --no-replace-objects diff --quiet --no-ext-diff --no-renames --ignore-submodules=none \
      "$base" "$revision" -- .github/workflows/deploy.yml tools/deploy_hotel_catalogue_guard.sh \
      tools/deploy_locked_migrations.sh manager3 ':(exclude)manager3/README.md' \
      'manager/manager3-*' 'services/Manager3*' manager/lib/ManagerHttp.php \
      integrations/MaxCredentialProvider.php integrations/MaxInboundMediaDownloadAdapter.php \
      services/DiagnosticLogger.php services/ManagerMediaConversation.php \
      services/ProjectClientCredentialStore.php services/ProjectClientRegistry.php \
      services/ProjectMaxConnection.php services/MaxTlsConfig.php \
      services/ManagerMaxMediaService.php services/ManagerTelegramMediaService.php services/MaxInboundMediaArchiveService.php \
      services/ManagerRequestContext.php services/ManagerAuthService.php \
      services/ManagerConversationAccessPolicy.php services/ManagerSupervisorAccessService.php \
      services/RoutingAccessService.php services/RegionalRoutingScopeService.php services/ManagerAvailabilityService.php \
      services/RegionalTerritoryCatalog.php services/ConversationEntryRegionService.php services/ProjectConfiguration.php \
      services/ProjectAccessService.php services/ProjectConfig.php \
      services/ConversationDb.php services/ConversationRecordClock.php \
      services/ManagerConversationService.php services/ManagerCustomerAvatarService.php \
      services/ManagerCallbackPresentationService.php services/ManagerAiDraftContextService.php \
      services/ManagerAutomaticDraftService.php services/ManagerPreparationEligibility.php \
      services/ManagerPreparedReplyService.php || return 1
  done
}

deploy_manager3_ui_guard() {
  local root="$1" candidate="$2" base installed
  [[ -n "$deploy_manager3_target" ]] || return 0
  # Ask the installed reader to validate the pointer, manifest, bound CORE
  # and every asset. Do not load code from the proposed checkout.
  base="$(php -n -d allow_url_fopen=0 -r '
    require "services/Manager3WorkspaceAssets.php";
    $version = Manager3WorkspaceAssets::active(getcwd());
    if ($version === null || $argv[1]."/".$version !== $argv[2]) exit(1);
    $raw = file_get_contents($argv[1]."/".$version."/manifest.json", false, null, 0, 8193);
    if (!$raw || hash("sha256", $raw) !== substr($version, 0, 64)) exit(1);
    echo json_decode($raw, true, 8, JSON_THROW_ON_ERROR)["base"];
  ' "$root" "$deploy_manager3_target" 2>/dev/null)" || return 1
  installed="$(git --no-replace-objects rev-parse --verify HEAD)" || return 1
  deploy_manager3_compatible_app "$base" "$installed" "$candidate" || return 1
  [[ "$(git --no-replace-objects rev-parse --verify HEAD)" == "$installed" ]] || return 1
  deploy_check_manager3_lock "$root" || return 1
  printf '%s\n' manager3_ui_guard=compatible
}

deploy_hotel_catalogue_guard() {
  local app="$1" candidate="$2"
  local private_root="${app%/*}/max-search-bot-private-logs"
  local releases="$private_root/hotel-catalogue-releases"
  local lock="$releases/operation.lock"

  [[ "$candidate" =~ ^[0-9a-f]{40}$ && "$(pwd -P)" == "$app" ]] ||
    { printf '%s\n' 'hotel_catalogue_guard=invalid_checkout' >&2; return 1; }
  [[ -d "$private_root" && "$(realpath -e -- "$private_root")" == "$private_root" ]] ||
    { printf '%s\n' 'hotel_catalogue_guard=invalid_private_directory' >&2; return 1; }
  mkdir -p -m 0700 -- "$releases" || return
  [[ "$(realpath -e -- "$releases")" == "$releases" ]] ||
    { printf '%s\n' 'hotel_catalogue_guard=invalid_release_directory' >&2; return 1; }

  if [[ ! -e "$lock" && ! -L "$lock" ]]; then
    (umask 077; set -C; : > "$lock") 2>/dev/null || true
  fi
  [[ -f "$lock" && ! -L "$lock" ]] ||
    { printf '%s\n' 'hotel_catalogue_guard=invalid_lock' >&2; return 1; }
  exec 8< "$lock" || return
  flock --exclusive --timeout 15 --conflict-exit-code 75 8 ||
    { printf '%s\n' 'hotel_catalogue_guard=lock_unavailable' >&2; return 1; }
  local named_inode open_inode
  named_inode="$(stat -Lc '%d:%i' -- "$lock")" || return
  open_inode="$(stat -Lc '%d:%i' -- "/proc/$$/fd/8")" || return
  [[ -f "$lock" && ! -L "$lock" && "$named_inode" == "$open_inode" ]] ||
    { printf '%s\n' 'hotel_catalogue_guard=lock_replaced' >&2; return 1; }

  deploy_appleservice39_catalogue_guard "$private_root/appleservice39-catalogue-releases" "$candidate" ||
    { printf '%s\n' 'appleservice39_catalogue_guard=refused' >&2; return 1; }
  deploy_lock_manager2_release "$private_root/manager2-style-releases" ||
    { printf '%s\n' 'manager2_style_guard=lock_unavailable' >&2; return 1; }
  deploy_lock_manager3_release "$private_root/manager3-ui-releases" ||
    { printf '%s\n' 'manager3_ui_guard=lock_unavailable' >&2; return 1; }
  deploy_manager3_ui_guard "$private_root/manager3-ui-releases" "$candidate" ||
    { printf '%s\n' 'manager3_ui_guard=refused' >&2; return 1; }
  deploy_manager2_style_guard "$private_root/manager2-style-releases" "$candidate" ||
    { printf '%s\n' 'manager2_style_guard=refused' >&2; return 1; }
  if [[ -e "$releases/pending.json" || -L "$releases/pending.json" ]]; then
    printf '%s\n' 'hotel_catalogue_guard=release_pending' >&2
    return 1
  fi
  if [[ ! -e "$releases/current" && ! -L "$releases/current" ]]; then
    printf '%s\n' 'hotel_catalogue_guard=bundled'
    return
  fi

  (
    local incoming
    incoming="$(mktemp)" || exit
    trap 'rm -f -- "$incoming"' EXIT
    git show "$candidate:services/ManagerHotelKnowledge.php" > "$incoming" || exit
    php tools/hotel_catalogue_compatibility.php "$app" "$incoming"
  )
}
