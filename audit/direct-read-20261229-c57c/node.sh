#!/bin/bash
set -euo pipefail
umask 077
out=$1
mkdir -p "$out"
url=https://registry.npmjs.org/node-linux-x64/-/node-linux-x64-24.19.0.tgz
curl -q --proto '=https' -fsS --retry 2 --max-time 120 "$url" -o "$out/node.tgz"
test "$(openssl dgst -sha512 -binary "$out/node.tgz" | openssl base64 -A)" = "vRk8mXc3mi3oveQf8wNrLKMuJWK7mBEi2ASQ8+Tv/0QjebLcsdodqVzE0xvCKPZ3575pG2jfWsKnfCVkoeIKTw=="
tar -xzf "$out/node.tgz" --strip-components=2 -C "$out" package/bin/node
tar -xzf "$out/node.tgz" --to-stdout package/LICENSE > "$out/LICENSE"
chmod 700 "$out/node"
test "$("$out/node" -v)" = v24.19.0
