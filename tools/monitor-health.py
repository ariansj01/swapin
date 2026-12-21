"""Read-only checks for the installed Swaapin monitor. No event content is printed."""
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
        if not db.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'").fetchone():
            raise RuntimeError("SQLite schema missing")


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
        if b"smtp" in line and any(word in line for word in
                                   (b"fail", b"error", b"timeout", b"refused", b"exception")):
            raise RuntimeError("Recent SMTP failure")
        if b"queue" in line and re.search(
                rb"\b(?:stalled|full|error|backlog(?!\s*[:=]?\s*0\b))\b", line):
            raise RuntimeError("Recent queue warning")


def main():
    failed = False
    for name, check in (("systemd", check_service), ("delivery journal", check_delivery_log),
                        ("SQLite", lambda: check_database(DB))):
        try:
            check()
        except RuntimeError as error:
            print(error, file=sys.stderr)
            failed = True
        except (OSError, sqlite3.Error, subprocess.SubprocessError, KeyError, ValueError):
            print(name, "check unavailable", file=sys.stderr)
            failed = True
    return int(failed)


if __name__ == "__main__":
    sys.exit(main())
