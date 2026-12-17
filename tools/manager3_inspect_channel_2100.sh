#!/usr/bin/env bash
# One observation only. The workflow admits this branch's exact reviewed commit.
set +x
exec 3>&2 2>/dev/null
set -euo pipefail
umask 077
[[ $# == 0 && "$GITHUB_REF" == refs/heads/ops/trace-pr2100-20261217 ]]
[[ "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ ]]
[[ "$DEPLOY_HOST" =~ ^[a-zA-Z0-9][a-zA-Z0-9._:-]*$ && "$DEPLOY_USER" =~ ^[a-zA-Z0-9_][a-zA-Z0-9._-]*$ ]]
[[ -n "$KEY_VALUE" && "$RUNNER_TEMP" == /* && -d "$RUNNER_TEMP" ]]
export -n KEY_VALUE
export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0
[[ "$(git rev-parse --verify HEAD)" == "$GITHUB_SHA" ]]
helper=tools/manager3_inspect_2100.py
for path in tools/manager3_inspect_channel_2100.sh "$helper"; do
  [[ -f "$path" && ! -L "$path" ]]
  git cat-file blob "$GITHUB_SHA:$path" | cmp -s - "$path"
done
program="$(cat "$helper")"
[[ "$(printf '%s\n' "$program" | sha256sum)" == '78f9bb5754525e511c4057e8af1ebb52fc59ca99168b3e1586244baea7130391  -' ]]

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
installed=e2abef8d9692bd67f67c1ed0ac14a97c239db931
status=0
printf '%s\n' "$program" | timeout 180 ssh -T "${options[@]}" "$target" \
  "set -eu; cd '$app'; export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0; test \"\$(git rev-parse HEAD)\" = '$installed'; git diff --quiet HEAD -- tools; exec python3 -I -S -B -" \
  3>&- > "$work/response" || status=$?

# Both canonical replies are fixed by the incident pins. Never echo banners,
# partial receipts, diagnostics, unexpected fields or a mismatched exit status.
digest="$(sha256sum < "$work/response")"
if [[ $status == 0 && "$digest" == 'bf5899d88502d554dcdd7b4fe3621c4f46a2a339dac5eb7320d0c6bdcc8fa825  -' ]]; then
  cat "$work/response"
  exit 0
fi
# A response can only select a pre-declared refusal label. Never return
# arbitrary SSH output, trust a bare status, or turn a failure into success.
labels=(checkout lock_file monitor_busy catalogue_busy style_busy manager3_busy
        installed_tree journal chain writer active_files active_php retained_php relock final_state)
if ((status >= 20 && status <= 34)) && [[ "$digest" == 'f5ddabba60a4468e390b10057928976fa090c58850588b7c02e668d6896d983a  -' ]]; then
  printf 'Manager3 inspection stopped at %s\n' "${labels[status-20]}" >&3
elif [[ $status == 0 ]]; then
  printf 'Manager3 inspection stopped at response_digest\n' >&3
else
  printf 'Manager3 inspection stopped at channel\n' >&3
fi
exit 1
