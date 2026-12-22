#!/usr/bin/env bash
set -Eeuo pipefail

if [[ "$0" == /usr/local/lib/swaapin-health/live.sh ]]; then
  cd /var/www/swapin
  probe=/usr/local/lib/swaapin-health/probe.py
else
  cd "$(dirname "$0")/.."
  probe=tools/monitor-health.py
fi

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

grep -Fq '/api/monitor_client_error.php' src/js/app.js || fail "Browser endpoint disconnected"
grep -Fq "report('RESOURCE_LOAD_FAILED'" src/js/app.js || fail "Resource reporting missing"
grep -Fq '/src/js/app.js' includes/layout.php || fail "Layout script missing"
test -s "$probe" || fail "Independent health check missing"
case "${1:-post}" in
  pre)
    php tests/error-report-local.php || fail "Error reporting must remain local"
    for old in tools/monitor-notify.py ops/systemd/swaapin-monitor-notify.service; do
      [[ ! -e "$old" ]] || fail "Retired notifier in release"
    done
    if grep -Ei 'OnFailure=|send[-_]?mail|send-alert|smtp|swaapin-monitor-notify|mail[[:space:]]*\(' \
        api/monitor_client_error.php tools/monitor-health.py ops/systemd/swaapin-monitor-*; then
      fail "Outbound alert in local monitoring"
    fi
    echo MONITORING_PRE_DEPLOY_PASS
    exit 0 ;;
  post) ;;
  *) fail "Unknown monitoring gate mode" ;;
esac

# The DynamicUser unit also starts the private probe, which also checks the stack.
if [[ "$probe" == tools/monitor-health.py ]]; then
  for unit in swaapin-error-monitor nginx php8.4-fpm mariadb; do
    systemctl is-active --quiet "$unit" || fail "Service inactive: $unit"
  done
fi
HTTP=$(curl --max-time 12 -sS -o /dev/null \
  -w '%{http_code}' \
  https://swaapin.ir/api/monitor_client_error.php) ||
  fail "Endpoint unreachable"

test "$HTTP" = "405" ||
  fail "Unexpected endpoint HTTP status: $HTTP"

curl --max-time 15 -fsS https://swaapin.ir/ | grep -F '/src/js/app.js' >/dev/null ||
  fail "Live layout missing app.js"

REV=$(sha256sum src/js/app.js | cut -c1-16)

live=$(mktemp)
trap 'rm -f "$live"' EXIT
curl --max-time 15 -fsS -H 'Cache-Control: no-cache' \
  "https://swaapin.ir/src/js/app.js?monitor_gate=$REV" -o "$live" ||
  fail "Live JavaScript unavailable"
cmp -s "$live" src/js/app.js || fail "Live JavaScript differs from release"

echo "LIVE_BROWSER_MONITOR_PASS"
python3 "$probe" || fail "Service or event database unhealthy"
echo "MONITORING_DEPLOY_GATE_PASS"
