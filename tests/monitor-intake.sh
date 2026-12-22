#!/usr/bin/env bash
# Run only against a disposable copy with its own log and limits.
set -Eeuo pipefail
tmp=$(mktemp -d)
mkdir -p "$tmp"/{api,src/js,storage/logs}
cp src/js/app.js "$tmp/src/js/"
sed "s|/var/www/swapin/storage/logs/error.log|$tmp/storage/logs/error.log|" \
  api/monitor_client_error.php > "$tmp/api/monitor_client_error.php"
log="$tmp/storage/logs/error.log"
touch "$log"
php -d sys_temp_dir="$tmp" -S 127.0.0.1:18694 -t "$tmp" >"$tmp/server" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true; rm -rf "$tmp"' EXIT
url=http://127.0.0.1:18694/api/monitor_client_error.php
for i in {1..30}; do
    if curl -s -o /dev/null "$url"; then break; fi
    sleep 0.1
done
kill -0 "$server"
request() {
    local expected=$1
    shift
    test "$(curl -sS -o /dev/null -w '%{http_code}' "$@" "$url")" = "$expected"
}
origin='Origin: https://swaapin.ir'
request 405
request 403 -d '{}'
request 400 -H "$origin" -d '{"code":"unknown"}'
request 204 -H "$origin" -d '{"code":"RESOURCE_LOAD_FAILED","route":"/listings/view/private","file":"/src/js/app.js","kind":"js","status":503,"message":"private"}'
grep -Fxq 'SWAAPIN_CLIENT_ERROR code=RESOURCE_LOAD_FAILED route=/listings/view source=browser file=/src/js/app.js kind=js http=503' "$log"
request 204 -H "$origin" -d '{"code":"TEST_CLIENT_MONITOR","route":"/private","file":"private","kind":"private"}'
if grep -q private "$log"; then exit 1; fi
for i in {1..10}; do request 204 -H "$origin" -d '{"code":"TEST_CLIENT_MONITOR"}'; done
request 429 -H "$origin" -d '{"code":"TEST_CLIENT_MONITOR"}'
test "$(wc -l < "$log")" = 12
echo "PASS isolated intake, privacy and rate limit"
