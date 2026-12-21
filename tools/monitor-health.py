"""Read-only checks for the installed Swaapin monitor. No event content is printed."""
import time
import re
import sqlite3
import subprocess
import sys
from contextlib import closing
from pathlib import Path

DB = Path("/opt/swaapin-error-monitor/events.sqlite3")


def check_database(path):
    if not path.is_file() or path.stat().st_size == 0:
        raise RuntimeError("SQLite missing or empty")
    with closing(sqlite3.connect(path.as_uri() + "?mode=ro", uri=True, timeout=3)) as db:
        if db.execute("PRAGMA quick_check(1)").fetchone() != ("ok",):
            raise RuntimeError("SQLite quick_check failed")
        pending, oldest, attempts, failed = db.execute("""
            SELECT count(*) FILTER(WHERE state='pending'),
                   min(e.created) FILTER(WHERE state='pending'),
                   max(attempts) FILTER(WHERE state='pending'),
                   count(*) FILTER(WHERE state NOT IN ('sent','pending','suppressed_loop') OR e.id IS NULL)
            FROM deliveries d LEFT JOIN events e ON d.event_id=e.id
            WHERE state!='sent'""").fetchone()
        problems = []
        if failed or (attempts or 0) >= 3:
            problems.append("Delivery failures")
        if pending > 100 or (oldest is not None and time.time()-oldest > 300):
            problems.append("Queue backlog")
        if problems:
            raise RuntimeError(", ".join(problems))


def verify_snapshot(path):
    stat = path.stat()
    if stat.st_uid != 0 or stat.st_mode & 0o022 or not 0 <= time.time()-stat.st_mtime < 210:
        raise RuntimeError("Untrusted or stale database probe")
    if path.read_text().strip() != "healthy":
        raise RuntimeError("Unhealthy monitor database or worker")


def check_service():
    state = subprocess.check_output(
        ["systemctl", "show", "swaapin-error-monitor", "-p", "ActiveState,NRestarts"],
        text=True, timeout=8)
    fields = dict(line.split("=", 1) for line in state.splitlines())
    if fields.get("ActiveState") != "active":
        raise RuntimeError("Monitor inactive")
    if int(fields["NRestarts"]) >= 3:
        # Count recent automatic restarts only, not lifetime restarts.
        journal = subprocess.check_output(
            ["journalctl", "--quiet", "-u", "swaapin-error-monitor", "--since=-10min",
             "-g", "Scheduled restart job", "-o", "cat"], timeout=8)
        if journal.count(b"Scheduled restart job") >= 3:
            raise RuntimeError("Repeated restarts")


def check_delivery_log():
    # A fallback for transport and queue faults logged by the existing worker.
    # Limit the read and never echo journal content or SMTP replies.
    recent = subprocess.check_output(
        ["journalctl", "--quiet", "-u", "swaapin-error-monitor", "--since=-10min",
         "-n", "500", "-o", "cat"], timeout=8)
    for line in recent.lower().splitlines():
        if b"mail_retry_scheduled" in line or b"capture_loop_error" in line or b"delivery_loop_error" in line:
            raise RuntimeError("Recent monitor worker failure")
        if b"smtp" in line and any(word in line for word in
                                   (b"fail", b"error", b"timeout", b"refused", b"exception")):
            raise RuntimeError("Recent SMTP failure")
        if b"queue" in line and re.search(
                rb"\b(?:stalled|full|error|backlog(?!\s*[:=]?\s*0\b))\b", line):
            raise RuntimeError("Recent queue warning")


def check_stack():
    for unit in ("nginx", "php8.4-fpm", "mariadb"):
        subprocess.run(["systemctl", "is-active", "--quiet", unit], check=True, timeout=5)


def main():
    if sys.argv[1:] != ["--probe"]:
        try:
            verify_snapshot(Path("/run/swaapin-health/status"))
            return 0
        except (RuntimeError, OSError, subprocess.SubprocessError, KeyError, ValueError):
            print("Monitor snapshot or service unavailable", file=sys.stderr)
            return 1
    failed = False
    for name, check in (("systemd", check_service), ("web services", check_stack), ("delivery journal", check_delivery_log),
                        ("SQLite", lambda: check_database(DB))):
        try:
            check()
        except RuntimeError as error:
            print(error, file=sys.stderr)
            failed = True
        except (OSError, sqlite3.Error, subprocess.SubprocessError, KeyError, ValueError):
            print(name, "check unavailable", file=sys.stderr)
            failed = True
    path = Path("/run/swaapin-health/status")
    tmp = path.with_suffix(".tmp")
    tmp.write_text("failed" if failed else "healthy")
    tmp.chmod(0o644)
    tmp.replace(path)
    return int(failed)


if __name__ == "__main__":
    sys.exit(main())
