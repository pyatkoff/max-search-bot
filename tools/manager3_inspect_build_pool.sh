#!/usr/bin/env bash
set -euo pipefail
umask 077
export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL='' GIT_NO_REPLACE_OBJECTS=1 GIT_OPTIONAL_LOCKS=0
[[ "$(git rev-parse --verify HEAD)" == "$GITHUB_SHA" ]]
python3 -B tools/manager3_runtime.py --repository . --host-source "$GITHUB_SHA" \
  --base 1a4b40cb3fc9ac1eb4b281afd5fedabb21345968 \
  --ui-source 92485990563f64ef553024035de2ee51ae2098cc \
  --ui-version dade204fc3be1c9586c5451d00eb93f5f6c2c6ef72c4d32bee7aceadb34ff516-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd \
  --server-source 9eb7473b0c942556fc2f7bb102f359d3415ec10d \
  --server-version 9304e34ccee2731dd1e4ff035297d3e783fe6d11e9a4900cc7b3e80fe34a603e-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd --output "$RUNNER_TEMP/kit.zip"
[[ "$(sha256sum < "$RUNNER_TEMP/kit.zip")" == "64440a435705c16ee2c3db747d249f88302029a9177fa3a4459daa38a9cb05d9  -" ]]
