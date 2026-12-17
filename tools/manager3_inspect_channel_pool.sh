#!/usr/bin/env bash
# One private pool trial. The workflow admits this branch's exact reviewed commit.
set +x
exec 3>&2 2>/dev/null
set -euo pipefail
umask 077
[[ $# == 0 && "$GITHUB_REF" == refs/heads/ops/m3-fpm-trial-2122 ]]
[[ "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ ]]
[[ "$DEPLOY_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9._:-]*$ && "$DEPLOY_USER" =~ ^[a-zA-Z0-9_][a-zA-Z0-9._-]*$ ]]
[[ -n "$KEY_VALUE" && "$RUNNER_TEMP" == /* && -d "$RUNNER_TEMP" ]]
export -n KEY_VALUE
export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0
[[ "$(git rev-parse --verify HEAD)" == "$GITHUB_SHA" ]]
helper=tools/manager3_inspect_pool.py
for path in tools/manager3_inspect_channel_pool.sh "$helper" modules/manager3/Runtime.php modules/manager3/ReadStore.php modules/manager3/ViewerFile.php modules/manager3/Sync.php tools/manager3_pool_fixture.php; do
  [[ -f "$path" && ! -L "$path" ]]
  git cat-file blob "$GITHUB_SHA:$path" | cmp -s - "$path"
done
program="$(cat "$helper")"
[[ "$(printf '%s\n' "$program" | sha256sum)" == '40afed4fee75930e6ee44025daa90ca1c12d523af75a4affabc9aa3ee076b3b9  -' ]]

host="$(base64 -w0 modules/manager3/Runtime.php)"
store="$(base64 -w0 modules/manager3/ReadStore.php)"
viewer="$(base64 -w0 modules/manager3/ViewerFile.php)"
sync="$(base64 -w0 modules/manager3/Sync.php)"
fixture="$(base64 -w0 tools/manager3_pool_fixture.php)"
IFS=' ' read -r ui_run php_run extra < "$RUNNER_TEMP/pool-runs"
[[ "$ui_run" =~ ^[1-9][0-9]{0,15}$ && "$php_run" =~ ^[1-9][0-9]{0,15}$ && "$ui_run" != "$php_run" && -z "$extra" ]]
program="UI_RUN='$ui_run';PHP_RUN='$php_run'"$'\n'"HOST_FILES={'Runtime.php':'$host','ReadStore.php':'$store','ViewerFile.php':'$viewer','Sync.php':'$sync','fixture.php':'$fixture'}"$'\n'"$program"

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
installed=dbbf09fc91408d1b6be046743677cd0621c0cbac
status=0
printf '%s\n' "$program" | timeout 180 ssh -T "${options[@]}" "$target" \
  "set -eu; cd '$app'; export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0; test \"\$(git rev-parse HEAD)\" = '$installed'; git diff --quiet HEAD -- tools; exec python3 -I -S -B -" \
  3>&- > "$work/response" || status=$?

# Raw channel data never reaches Actions output or the archive.
if ((status != 0)); then
  printf 'Manager3 runtime check unavailable, stage %d\n' "$status" >&3
  exit 1
fi
test "$(wc -c < "$work/response")" -le 1500
node tools/manager3_inspect_evidence_pool.js sanitize < "$work/response"
