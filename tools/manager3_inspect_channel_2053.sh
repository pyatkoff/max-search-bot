#!/usr/bin/env bash
# One observation only. The workflow admits this branch's exact reviewed commit.
set +x
exec 2>/dev/null
set -euo pipefail
umask 077
[[ $# == 0 && "$GITHUB_REF" == refs/heads/ops/recover-pr2053-terminal-20261215 ]]
[[ "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ ]]
[[ "$DEPLOY_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9._:-]*$ && "$DEPLOY_USER" =~ ^[a-zA-Z0-9_][a-zA-Z0-9._-]*$ ]]
[[ -n "$KEY_VALUE" && "$RUNNER_TEMP" == /* && -d "$RUNNER_TEMP" ]]
export -n KEY_VALUE
export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0
[[ "$(git rev-parse --verify HEAD)" == "$GITHUB_SHA" ]]
helper=tools/manager3_inspect_49540655324.py
for path in tools/manager3_inspect_channel_2053.sh "$helper"; do
  [[ -f "$path" && ! -L "$path" ]]
  git cat-file blob "$GITHUB_SHA:$path" | cmp -s - "$path"
done
program="$(cat "$helper")"
[[ "$(printf '%s\n' "$program" | sha256sum)" == '9db492fde776ecdb8cbb6b9276155c5127a3efa1937d13b7fb9bbbb5dfc67cc2  -' ]]

# Kept byte-identical to the installed transport's connection setup.
work="$(mktemp -d "$RUNNER_TEMP/manager3-transport.XXXXXXXX")"
trap 'rm -rf -- "$work"' EXIT
if [[ "$KEY_VALUE" == *'PRIVATE KEY'* ]]; then
  if [[ "$KEY_VALUE" == *'\n'* ]]; then printf '%b\n' "$KEY_VALUE"; else printf '%s\n' "$KEY_VALUE"; fi | tr -d '\r' > "$work/key"
else
  printf '%s' "$KEY_VALUE" | base64 --decode > "$work/key"
fi
unset KEY_VALUE
chmod 600 "$work/key"
ssh-keygen -y -f "$work/key" >/dev/null
ssh-keyscan -T 8 -t ed25519,ecdsa,rsa "$DEPLOY_HOST" 2>/dev/null |
  while IFS= read -r line; do
    fingerprint="$(printf '%s\n' "$line" | ssh-keygen -lf - 2>/dev/null | awk '{print $2}' || true)"
    if [[ "$fingerprint" == 'SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0' ]]; then printf '%s\n' "$line"; fi
  done > "$work/known_hosts"
test -s "$work/known_hosts"
options=(-i "$work/key" -o BatchMode=yes -o IdentitiesOnly=yes -o ConnectTimeout=10
  -o StrictHostKeyChecking=yes -o GlobalKnownHostsFile=/dev/null -o "UserKnownHostsFile=$work/known_hosts")
target="$DEPLOY_USER@$DEPLOY_HOST"
app='/var/www/anytoour/data/www/app.anytoour.ru'
installed=99302834933c9154587458ab3c2a6c2fb0d43657
status=0
printf '%s\n' "$program" | timeout 180 ssh -T "${options[@]}" "$target" \
  "set -eu; cd '$app'; export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0; test \"\$(git rev-parse HEAD)\" = '$installed'; git diff --quiet HEAD -- tools; exec python3 -I -S -B -" \
  > "$work/response" || status=$?

# Both canonical replies are fixed by the incident pins. Never echo banners,
# partial receipts, diagnostics, unexpected fields or a mismatched exit status.
digest="$(sha256sum < "$work/response")"
case "$status:$digest" in
  '0:1a6e69364aa778cfa22448f560b87b75954e315cffd2747e4668c3ce52ece4a8  -'|\
  '1:6710af73437839bd9acb20b5d0ab64ce7f4941ca45926cf96bb62f0a360adf5d  -')
    cat "$work/response"
    exit "$status" ;;
  *) exit 1 ;;
esac
