#!/usr/bin/env bash
set -euo pipefail
umask 077

# Established APP host pin, shared with the archive pilot and main hotel registry reader.
expected_fingerprint='SHA256:/5mPWmGBQ6UPnNQDEHLOCy7dCpxdz+FxQ4zVOjqE0F0'
[[ "${DEPLOY_HOST:-}" =~ ^[A-Za-z0-9][A-Za-z0-9_.:-]+$ ]] || {
    echo 'Canonical deploy SSH host is invalid or missing' >&2
    exit 1
}
: "${RUNNER_TEMP:?RUNNER_TEMP is required}"

pin_file="$RUNNER_TEMP/deploy_known_hosts"
config_file="$RUNNER_TEMP/deploy_ssh_config"
rm -f -- "$config_file" "$pin_file"
stage="$(mktemp -d "$RUNNER_TEMP/deploy-ssh.XXXXXX")"
trap 'rm -rf -- "$stage"' EXIT

# Discovery alone is untrusted. Only the exact pinned key may enter known_hosts.
if ! ssh-keyscan -T 10 -t ed25519,ecdsa,rsa "$DEPLOY_HOST" 2>/dev/null > "$stage/scan"; then
    echo 'Canonical deploy SSH host key discovery failed' >&2
    exit 1
fi

while read -r host algorithm key _; do
    [[ "$host" == "$DEPLOY_HOST" && -n "$algorithm" && -n "$key" ]] || continue
    fingerprint="$(printf '%s %s\n' "$algorithm" "$key" | ssh-keygen -lf - 2>/dev/null | awk '{print $2}' || true)"
    if [[ "$fingerprint" == "$expected_fingerprint" ]]; then
        printf '%s %s %s\n' "$host" "$algorithm" "$key"
    fi
done < "$stage/scan" > "$stage/known_hosts"

if ! ssh-keygen -F "$DEPLOY_HOST" -f "$stage/known_hosts" >/dev/null; then
    echo 'Canonical deploy SSH host key does not match the APP pin' >&2
    exit 1
fi

cat > "$stage/config" <<EOF
Host *
    BatchMode yes
    IdentityFile "$RUNNER_TEMP/deploy_key"
    IdentitiesOnly yes
    StrictHostKeyChecking yes
    UserKnownHostsFile "$pin_file"
    GlobalKnownHostsFile /dev/null
    UpdateHostKeys no
    VerifyHostKeyDNS no
EOF
mv -- "$stage/known_hosts" "$pin_file"
mv -- "$stage/config" "$config_file"
