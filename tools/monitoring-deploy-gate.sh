#!/usr/bin/env bash
set -Eeuo pipefail

cd /var/www/swapin

echo "===== SWAAPIN MONITORING DEPLOY GATE ====="

fail() {
  echo "MONITORING_GATE_FAILED: $1" >&2
  exit 1
}

test -f api/monitor_client_error.php ||
  fail "Browser error endpoint missing"

test -f src/js/app.js ||
  fail "Application JavaScript missing"

grep -Fq 'SWAAPIN_ERROR_MONITOR_V3' src/js/app.js ||
  fail "Frontend monitor integration missing"

grep -Fq 'SWAAPIN_CLIENT_ERROR' api/monitor_client_error.php ||
  fail "Client error intake contract missing"

php -l api/monitor_client_error.php >/dev/null ||
  fail "Endpoint PHP syntax invalid"

systemctl is-active --quiet swaapin-error-monitor ||
  fail "Monitoring service inactive"

HTTP=$(curl --max-time 12 -sS -o /dev/null \
  -w '%{http_code}' \
  https://swaapin.ir/api/monitor_client_error.php) ||
  fail "Endpoint unreachable"

test "$HTTP" = "405" ||
  fail "Unexpected endpoint HTTP status: $HTTP"

REV=$(git rev-parse --short HEAD)

curl --max-time 15 -fsS \
  -H 'Cache-Control: no-cache' \
  "https://swaapin.ir/src/js/app.js?monitor_gate=$REV" \
  | grep -F 'SWAAPIN_ERROR_MONITOR_V3' >/dev/null ||
  fail "Live JavaScript monitor missing"

echo "MONITORING_DEPLOY_GATE_PASS"
