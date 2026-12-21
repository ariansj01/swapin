import runpy
import sqlite3
from pathlib import Path
from tempfile import TemporaryDirectory
from unittest.mock import patch

health = runpy.run_path("tools/monitor-health.py")


def reject(check, *args):
    try:
        check(*args)
    except (RuntimeError, sqlite3.Error):
        return
    raise AssertionError("unhealthy state accepted")


with TemporaryDirectory() as folder:
    path = Path(folder) / "events.sqlite3"
    check = health["check_database"]
    reject(check, path)
    assert not path.exists()
    db = sqlite3.connect(path)
    db.execute("CREATE TABLE events (id INTEGER PRIMARY KEY)")
    db.close()
    check(path)
    path.write_bytes(b"invalid")
    reject(check, path)

with patch("subprocess.check_output") as run:
    run.return_value = "ActiveState=active\nNRestarts=0"
    health["check_service"]()
    run.return_value = "ActiveState=inactive\nNRestarts=0"
    reject(health["check_service"])
    run.side_effect = ["ActiveState=active\nNRestarts=3", b"Scheduled restart job\n" * 3]
    reject(health["check_service"])
print("PASS SQLite and service checks")

with patch("subprocess.check_output") as run:
    run.return_value = b"SMTP accepted\nqueue backlog=0"
    health["check_delivery_log"]()
    for msg in (b"SMTP connection refused", b"queue backlog"):
        run.return_value = msg
        reject(health["check_delivery_log"])
print("PASS simulated delivery journal failures")
