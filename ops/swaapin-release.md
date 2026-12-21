# Swaapin release and recovery

Keep deployment serialized. Record the Actions run, main SHA, server HEAD,
web service state and the previous release archive before synchronization.
Check both SEO guards and the private probe before moving the working tree.
A failed guard blocks publication. If the running site already fails a guard,
keep the PR open until the remediation can be validated under the release policy.

## Monitoring

Keep the SQLite directory private (0700) and database private (0600).
The protected probe runs a reviewed, root-owned copy of tools/monitor-health.py
from /usr/local/lib/swaapin-health/probe.py with no capabilities or network.
It publishes only a short-lived root-owned health result. The public check
uses DynamicUser and a reviewed copy of tools/monitoring-deploy-gate.sh at
/usr/local/lib/swaapin-health/live.sh. Keep both copies synchronized after review.
The direct notification unit uses tools/monitor-notify.py as notify.py and
systemd credentials sourced from the existing PHP sender and a root-only
health-recipients file with one approved address per line. It bypasses SQLite.
If SMTP itself is unavailable the journal retains the failure.
Enable the timer only after one-shot checks and recipient acceptance succeed.
Check status freshness as deploy. Complete server outages need an external check.

## Recovery

1. Stop further publication and identify the first failing revision. Inspect
   later commits, the server diff, untracked paths and in-flight Actions runs.
2. On a branch from current main revert only the offending change, using the
   correct mainline parent for a merge. Review the diff for intervening work.
   Preserve runtime uploads, logs, local configuration, databases and WAL files.
3. Compare the saved release archive and Nginx file with their recorded revision.
   If a configuration change is implicated, restore the reviewed configuration
   through the revert, run nginx -t and reload only affected services.
4. Use reviewed CI and a fast-forward to the approved recovery SHA. If guards
   cannot pass, keep publication blocked and escalate the incident. Verify HEAD,
   public HTTP, both SEO guards, API, JS, services, queue and SMTP.
5. For a monitor-only regression restore verified previous code with the mail
   error-log isolation preserved. Restart only the monitor. Keep the current
   event database and delivery history to avoid resending accepted mail.
