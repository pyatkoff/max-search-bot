#!/usr/bin/env bash
set -euo pipefail
umask 077

root=/var/www/anytoour/data/www/app.anytoour.ru
private=/var/www/anytoour/data/private
directory="$private/manager-qwen-shadow"
identity="$directory/bridge_ed25519"
known_hosts="$directory/bridge_known_hosts"
epyc=45.67.128.147
pin="$epyc ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIJlDSLISgwyCJ10lw7ELc1W0uUKjOJrBXMKL61kfgpFt"

[[ "$(cd -- "$(dirname -- "$0")/.." && pwd -P)" == "$root" ]]
[[ "$(id -u)" -ne 0 ]]
[[ ! -L "$private" && ! -L "$directory" ]]
[[ -d "$private" ]] || mkdir -m 700 -- "$private"
[[ "$(realpath -e -- "$private")" == "$private" ]]
[[ -d "$directory" ]] || mkdir -m 700 -- "$directory"
[[ "$(stat -c '%u:%a' -- "$directory")" == "$(id -u):700" ]]
[[ ! -L "$identity" && ! -L "$known_hosts" ]]

stage="$(mktemp -d "$directory/.bridge-prep.XXXXXXXX")"
trap 'rm -rf -- "$stage"' EXIT

if [[ ! -e "$known_hosts" ]]; then
    printf '%s\n' "$pin" >"$stage/known_hosts"
    ln -- "$stage/known_hosts" "$known_hosts"
fi
[[ -f "$known_hosts" && "$(stat -c '%u:%a' -- "$known_hosts")" == "$(id -u):600" ]]
cmp -s -- "$known_hosts" <(printf '%s\n' "$pin")

if [[ ! -e "$identity" ]]; then
    /usr/bin/ssh-keygen -q -t ed25519 -N '' -C anytour-app-qwen-model-v1 -f "$stage/identity"
    # Publish a complete new key without replacing a possibly concurrent writer.
    ln -- "$stage/identity" "$identity"
fi
[[ -f "$identity" && "$(stat -c '%u:%a' -- "$identity")" == "$(id -u):600" ]]
public_key="$(/usr/bin/ssh-keygen -y -P '' -f "$identity")"
public_key="${public_key% anytour-app-qwen-model-v1}"
[[ "$public_key" =~ ^ssh-ed25519\ [A-Za-z0-9+/]{68}$ ]]
printf 'MANAGER_QWEN_SSH_KEY=prepared\nMANAGER_QWEN_APP_PUBLIC_KEY=%s\n' "$public_key"

observed="$(/usr/bin/ssh-keyscan -T 3 -t ed25519 "$epyc" 2>/dev/null || true)"
if [[ "$observed" == "$pin" ]]; then
    echo 'MANAGER_QWEN_EPYC_ROUTE=host_verified'
else
    echo 'MANAGER_QWEN_EPYC_ROUTE=unverified'
fi
