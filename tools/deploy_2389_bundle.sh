#!/usr/bin/env bash
# Sourced only for the direct successor of #2389. Never fall back to a full upload.
deploy_2389_candidate() {
  export GIT_NO_REPLACE_OBJECTS=1
  test "$EXPECTED_CHECKOUT_SHA" = 7a940b2191567b1af2de146730dda169aa3cc231
  test "$PREVIOUS_MAIN_SHA" = e4beb607975d2e49330b20fd5e108d0395e3e006
  test "$(git rev-parse HEAD)" = "$EXPECTED_SHA"
  test "$(git rev-parse HEAD^1)" = "$PREVIOUS_MAIN_SHA"
  test "$(git rev-parse HEAD^1^1)" = "$EXPECTED_CHECKOUT_SHA"
  git merge-base --is-ancestor "$EXPECTED_CHECKOUT_SHA" HEAD
  # Cap uncompressed objects as well as compressed bytes. A small pack alone
  # need not imply a small checkout, e.g. a large blob reused at many paths.
  git rev-list --objects --no-object-names "$EXPECTED_CHECKOUT_SHA..HEAD" |
    git cat-file --batch-check='%(objectsize)' |
    awk '!/^[0-9]+$/ {bad=1} {n+=$1} END {exit (bad || !NR || NR>1024 || n>16777216)}'
  git diff-tree -r --no-commit-id --no-abbrev --no-renames --diff-filter=d "$EXPECTED_CHECKOUT_SHA" HEAD |
    awk '{print $4}' | git cat-file --batch-check='%(objectsize)' |
    awk '!/^[0-9]+$/ {bad=1} {n+=$1} END {exit (bad || !NR || NR>256 || n>16777216)}'
}

# Sent over the existing SSH transport both before SCP and inside the locked
# script. Use the same conservative floor even after the upload and fetch.
deploy_2389_check() {
  local phase="$1" base="$2" failed="$3" candidate="$4" file="$5" bytes="$6" digest="$7"
  local objects path available need
  cd /var/www/anytoour/data/www/app.anytoour.ru
  export GIT_NO_REPLACE_OBJECTS=1
  test "$(git rev-parse HEAD)" = "$base"
  objects="$(git rev-parse --git-path objects)"
  need=$(( 128 * 1024 + (2 * bytes + 1023) / 1024 ))
  for path in /tmp . "$objects"; do
    available="$(LC_ALL=C df -Pk -- "$path" | awk 'NR==2 {print $4}')"
    if ! [[ "$available" =~ ^[0-9]+$ ]] || (( available < need )); then
      echo "pr2389_space=refused phase=$phase required_kib=$need" >&2
      exit 1
    fi
    available="$(LC_ALL=C df -Pi -- "$path" | awk 'NR==2 {print $4}')"
    [[ "$available" =~ ^[0-9]+$ ]] && (( available >= 2048 )) || exit 1
  done
  case "$phase" in
    before_transfer)
      [[ ! -e "$file" && ! -L "$file" ]]
      ;;
    locked)
      [[ -f "$file" && ! -L "$file" && -O "$file" ]]
      test "$(stat -c %s -- "$file")" = "$bytes"
      test "$(sha256sum -- "$file")" = "$digest  $file"
      test "$(git bundle list-heads "$file")" = "$candidate HEAD"
      git bundle verify "$file"
      # No automatic maintenance or loose-object expansion during this fetch.
      export GIT_CONFIG_COUNT=3 GIT_CONFIG_KEY_0=gc.auto GIT_CONFIG_VALUE_0=0
      export GIT_CONFIG_KEY_1=maintenance.auto GIT_CONFIG_VALUE_1=false
      export GIT_CONFIG_KEY_2=fetch.unpackLimit GIT_CONFIG_VALUE_2=1
      ;;
    ready)
      test "$(git rev-parse FETCH_HEAD)" = "$candidate"
      test "$(git rev-parse "$candidate^1")" = "$failed"
      test "$(git rev-parse "$failed^1")" = "$base"
      git merge-base --is-ancestor "$base" "$candidate"
      ;;
    *) exit 1 ;;
  esac
}

deploy_2389_script() {
  local file="$1" remote="$2" bytes digest prerequisite
  bytes="$(stat -c %s -- "$file")"
  (( bytes > 0 && bytes <= 8 * 1024 * 1024 ))
  # Reject a full bundle even if it is small. The build fixes the v2 format.
  prerequisite="$(head -n 2 -- "$file" | tail -n 1 | cut -c 1-41)"
  test "$prerequisite" = "-$EXPECTED_CHECKOUT_SHA"
  test "$(git bundle list-heads "$file")" = "$EXPECTED_SHA HEAD"
  digest="$(sha256sum -- "$file")"
  digest="${digest%% *}"
  [[ "$digest" =~ ^[0-9a-f]{64}$ ]]
  printf 'set -euo pipefail\n'
  declare -f deploy_2389_check
  printf 'pr2389_args=(%q %q %q %q %q %q)\n' "$EXPECTED_CHECKOUT_SHA" "$PREVIOUS_MAIN_SHA" "$EXPECTED_SHA" "$remote" "$bytes" "$digest"
}
