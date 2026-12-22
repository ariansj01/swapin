#!/usr/bin/env bash
set -Eeuo pipefail
unit=swaapin-error-monitor.service
systemctl is-active --quiet "$unit"
systemctl is-enabled --quiet "$unit"
systemctl is-active --quiet swaapin-monitor-health.timer
systemctl is-enabled --quiet swaapin-monitor-health.timer
[[ $(systemctl show -p RestrictAddressFamilies --value "$unit") == AF_UNIX ]]
[[ $(systemctl show -p LoadState --value swaapin-monitor-notify.service) == not-found ]]
for service in "$unit" swaapin-monitor-probe.service swaapin-monitor-health.service; do
    [[ -z $(systemctl show -p OnFailure --value "$service") ]]
done
for retired in /opt/swaapin-error-monitor/{send-alert.php,health-recipients} /usr/local/lib/swaapin-health/notify.py; do
    [[ ! -e $retired ]]
done
test -s /opt/swaapin-error-monitor/monitor.py
if grep -Ei 'smtp|sendmail|send-alert|mailx|notify\.py' /opt/swaapin-error-monitor/monitor.py -q; then
    exit 1
fi
python3 - <<'PY'
import sqlite3
db = sqlite3.connect("file:/opt/swaapin-error-monitor/events.sqlite3?mode=ro", uri=True)
if db.execute("SELECT COUNT(*) FROM deliveries WHERE state IS NULL OR state NOT IN ('cancelled','sent','suppressed_loop')").fetchone()[0]:
    raise SystemExit('Non-terminal error deliveries detected')
PY
echo LOCAL_ONLY_MONITOR_PASS
