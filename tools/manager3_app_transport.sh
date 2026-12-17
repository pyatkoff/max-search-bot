#!/usr/bin/env bash
# Exactly one full-duplex channel to the installed APP command. No capability
# from the UI package or PR is used to select the server, path or command.
set -euo pipefail
umask 077
[[ "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ ]]
# Authenticate the installed APP separately from the reviewed caller.
[[ "$INSTALLED_APP_SHA" == 'e2abef8d9692bd67f67c1ed0ac14a97c239db931' ]]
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
timeout 180 ssh -T "${options[@]}" "$target" \
  "set -eu; cd '$app'; test \"\$(git rev-parse HEAD)\" = '$INSTALLED_APP_SHA'; git diff --quiet HEAD -- tools; export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL=''; exec python3 -I -S -B -c 'import runpy,sys; sys.path.insert(0,\"$app/tools\"); runpy.run_module(\"manager3_app_delivery\",run_name=\"__main__\")' receive"
