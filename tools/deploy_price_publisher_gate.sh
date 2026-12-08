#!/usr/bin/env bash
# Source in the existing remote checkout process after deploy_monitor_lock.sh.
# The trust digests come from the approved publisher release, not the candidate.
deploy_price_publisher_gate() {
  local root="$1" candidate="$2" receipt="$3"
  local verifier_sha="$4" public_key_sha="$5" fixture_sha="$6" publisher="$7" package="${8:?actual PRICE package path required}"
  local private=/var/www/anytoour/data/price-publisher-compatibility-v1
  local verifier="$private/verify.py" public_key="$private/public.pem"
  local before observed path
  deploy_monitor_check_inode || return
  [[ "$verifier_sha" =~ ^[a-f0-9]{64}$ && "$public_key_sha" =~ ^[a-f0-9]{64}$ &&
     "$fixture_sha" =~ ^[a-f0-9]{64}$ && "$publisher" =~ ^[a-f0-9]{40}$ ]] || return 1
  for path in "$verifier" "$public_key" "$receipt" "$package"; do
    [[ -f "$path" && "$(realpath -e -- "$path")" == "$path" ]] || return 1
  done
  observed="$(sha256sum -- "$verifier")" || return
  [[ "${observed%% *}" == "$verifier_sha" ]] || return 1
  observed="$(sha256sum -- "$public_key")" || return
  [[ "${observed%% *}" == "$public_key_sha" ]] || return 1
  before="$(git -C "$root" rev-parse HEAD)" || return
  /usr/bin/env -i PATH=/usr/bin:/bin LC_ALL=C /usr/bin/python3 -I "$verifier" verify \
    "$receipt" "$public_key" "$fixture_sha" "$publisher" "$root" "$candidate" --against "$before" --package-file "$package" || return
  printf '\n'
  deploy_monitor_check_inode
}
