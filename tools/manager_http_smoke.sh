#!/usr/bin/env bash
set -euo pipefail

BASE_URL="${MANAGER_BASE_URL:-https://app.anytoour.ru/manager}"
MANAGER2_BASE_URL="${MANAGER2_BASE_URL:-https://app.anytoour.ru/manager2}"
CONSULTANT_BASE_URL="${CONSULTANT_BASE_URL:-https://app.anytoour.ru/web-consultant}"
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

request() {
  local name="$1"
  local url="$2"
  local method="${3:-GET}"
  local body_file="$TMP_DIR/${name}.body"
  local headers_file="$TMP_DIR/${name}.headers"
  local status

  if [[ "$method" == "POST" ]]; then
    status="$(curl -sS --connect-timeout 10 --max-time 20 --max-redirs 0 \
      -X POST -H 'Content-Type: application/json' --data '{"action":"me"}' \
      -D "$headers_file" -o "$body_file" -w '%{http_code}' "$url")"
  else
    status="$(curl -sS --connect-timeout 10 --max-time 20 --max-redirs 0 \
      -D "$headers_file" -o "$body_file" -w '%{http_code}' "$url")"
  fi

  printf '%s\t%s\t%s\n' "$name" "$status" "$url"
  printf '%s' "$status" > "$TMP_DIR/${name}.status"
}

assert_status() {
  local name="$1" expected="$2"
  local actual
  actual="$(cat "$TMP_DIR/${name}.status")"
  if [[ "$actual" != "$expected" ]]; then
    echo "FAIL $name: expected HTTP $expected, got $actual"
    cat "$TMP_DIR/${name}.headers" || true
    exit 1
  fi
}

assert_body_contains() {
  local name="$1" needle="$2"
  if ! grep -Fq "$needle" "$TMP_DIR/${name}.body"; then
    echo "FAIL $name: response body does not contain expected marker: $needle"
    head -c 1000 "$TMP_DIR/${name}.body" || true
    echo
    exit 1
  fi
}

request manager_root "$BASE_URL/"
request manager_index "$BASE_URL/index.php"
request manager_api_me "$BASE_URL/api.php" POST
request manager_pipeline_api "$BASE_URL/pipeline-api.php" POST
request manager_operational_snapshot "$BASE_URL/purchase-study-api.php?view=operational"

assert_status manager_root 302
assert_status manager_index 302
for name in manager_root manager_index; do
  location="$(awk 'tolower($1)=="location:" {sub(/^[^:]*:[[:space:]]*/, ""); sub(/\r$/, ""); print}' "$TMP_DIR/$name.headers")"
  if [[ "$location" != "/manager2/" ]] || grep -iq '^Set-Cookie:' "$TMP_DIR/$name.headers"; then
    echo "FAIL $name: expected a direct redirect to /manager2/ without a session cookie"
    exit 1
  fi
done
assert_status manager_api_me 401
assert_status manager_pipeline_api 401
assert_status manager_operational_snapshot 401

assert_body_contains manager_api_me '"error":"unauthorized"'
assert_body_contains manager_pipeline_api '"error":"unauthorized"'
assert_body_contains manager_operational_snapshot '"error":"unauthorized"'

request manager2_root "$MANAGER2_BASE_URL/"
request manager2_index "$MANAGER2_BASE_URL/index.php"
request manager2_style "$MANAGER2_BASE_URL/assets/manager2.css"
request manager2_script "$MANAGER2_BASE_URL/assets/manager2.js"
assert_status manager2_root 200
assert_status manager2_index 200
assert_status manager2_style 200
assert_status manager2_script 200
assert_body_contains manager2_root 'id="workspaceRoot"'
assert_body_contains manager2_index 'id="workspaceRoot"'
assert_body_contains manager2_root 'class="manager2"'
assert_body_contains manager2_index '<base href="/manager/">'
assert_body_contains manager2_style 'body.manager2'
assert_body_contains manager2_script 'window.Manager2Presentation'

request manager2_admin "$MANAGER2_BASE_URL/admin.php"
request manager2_admin_style "$MANAGER2_BASE_URL/assets/admin.css"
assert_status manager2_admin 200
assert_status manager2_admin_style 200
assert_body_contains manager2_admin '<base href="/manager/">'
assert_body_contains manager2_admin 'class="manager2Admin"'
assert_body_contains manager2_admin 'id="adminSection-managers"'
assert_body_contains manager2_admin 'assets/admin-edit-safety.js?v='
assert_body_contains manager2_admin_style '.manager2Admin'
if grep -iq '^Set-Cookie:' "$TMP_DIR/manager2_admin.headers"; then
  echo 'FAIL manager2_admin: identity-free HTML must not issue a session cookie'
  exit 1
fi

request consultant_root "$CONSULTANT_BASE_URL/"
request consultant_index "$CONSULTANT_BASE_URL/index.php"
request consultant_widget "$CONSULTANT_BASE_URL/widget.js"
request consultant_a11y "$CONSULTANT_BASE_URL/widget-a11y.js"
request consultant_context "$CONSULTANT_BASE_URL/widget-context.js"

assert_status consultant_root 200
assert_status consultant_index 200
assert_status consultant_widget 200
assert_status consultant_a11y 200
assert_status consultant_context 200
assert_body_contains consultant_root 'AnyTour'
assert_body_contains consultant_index 'widget.js'
assert_body_contains consultant_index 'widget-a11y.js'
assert_body_contains consultant_widget 'anytour-consultant-host'
assert_body_contains consultant_a11y 'anytour-consultant-dialog'
assert_body_contains consultant_a11y 'prefers-reduced-motion:reduce'
assert_body_contains consultant_context "action:'context'"
assert_body_contains consultant_context 'page_context'

echo 'MANAGER + MANAGER2 + WEB CONSULTANT HTTP SMOKE: OK'
