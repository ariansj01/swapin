"""Direct, rate-limited by systemd. Independent of SQLite and the main service."""
from datetime import datetime
import json
import os
from pathlib import Path
import subprocess
from zoneinfo import ZoneInfo

root = Path(os.environ["CREDENTIALS_DIRECTORY"])
now = datetime.now(ZoneInfo("Asia/Tehran"))
failed = False
for recipient in (root / "recipients").read_text().splitlines():
    payload = dict(id=int(now.timestamp()), when=now.strftime("%Y-%m-%d %H:%M:%S"),
                   to=recipient, code="MONITOR_FAILURE", kind="watchdog", route="systemd")
    try:
        result = subprocess.run(["/usr/bin/php", str(root / "sender.php")],
                                text=True, input=json.dumps(payload),
                                capture_output=True, timeout=22)
        failed |= bool(result.returncode)
    except (OSError, subprocess.TimeoutExpired):
        failed = True
if failed:
    raise SystemExit("Direct SMTP notification failed")
