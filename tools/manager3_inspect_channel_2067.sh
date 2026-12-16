#!/usr/bin/env bash
# One observation only. The workflow admits this branch's exact reviewed commit.
set +x
exec 2>/dev/null
set -euo pipefail
umask 077
[[ $# == 0 && "$GITHUB_REF" == refs/heads/ops/recover-pr2067-terminal-20261216 ]]
[[ "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ ]]
[[ "$DEPLOY_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9._:-]*$ && "$DEPLOY_USER" =~ ^[a-zA-Z0-9_][a-zA-Z0-9._-]*$ ]]
[[ -n "$KEY_VALUE" && "$RUNNER_TEMP" == /* && -d "$RUNNER_TEMP" ]]
export -n KEY_VALUE
export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0
[[ "$(git rev-parse --verify HEAD)" == "$GITHUB_SHA" ]]
helper=tools/manager3_inspect_2067.py
for path in tools/manager3_inspect_channel_2067.sh "$helper"; do
  [[ -f "$path" && ! -L "$path" ]]
  git cat-file blob "$GITHUB_SHA:$path" | cmp -s - "$path"
done
program="$(cat "$helper")"
[[ "$(printf '%s\n' "$program" | sha256sum)" == 'f55f86809e1c679baf0848816f4748065273b117257704a2b7581c078a5eb202  -' ]]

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
installed=1ac8d1e730470dd1454a61ae138677706f82e75d
status=0
printf '%s\n' "$program" | timeout 180 ssh -T "${options[@]}" "$target" \
  "set -eu; cd '$app'; export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0; test \"\$(git rev-parse HEAD)\" = '$installed'; git diff --quiet HEAD -- tools; exec python3 -I -S -B -" \
  > "$work/response" || status=$?

# Both canonical replies are fixed by the incident pins. Never echo banners,
# partial receipts, diagnostics, unexpected fields or a mismatched exit status.
digest="$(sha256sum < "$work/response")"
case "$status:$digest" in
  '0:b170f24ecfeb9f000d5401770dbaeed7c3d3d96c25ffea45d6bee717c14ab604  -'|\
  '1:96fdf277da8caa45257fd724557967f966b1dc408edcfdf4789a98f9f1c1ed21  -')
    cat "$work/response"
    exit "$status" ;;
  *) exit 1 ;;
esac
