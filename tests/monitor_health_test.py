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
    db.execute("CREATE TABLE events (id INTEGER PRIMARY KEY, created REAL)")
    db.commit()
    reject(check, path)
    db.execute("CREATE TABLE offsets(inode INTEGER, offset INTEGER)")
    db.commit()
    check(path)
    db.close()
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
    run.return_value = b""
    health["check_capture_log"]()
    run.return_value = b"CAPTURE_LOOP_ERROR OperationalError"
    reject(health["check_capture_log"])
print("PASS capture journal checks")
