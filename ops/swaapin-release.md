# Swaapin release and recovery

Keep deployment serialized. Record the Actions run, main SHA, server HEAD,
web service state and the previous release archive before synchronization.
Check both SEO guards and the private probe before moving the working tree.
Before synchronization, the SEO guard renders category and location XML with
the release code and current inventory. For each removed URL it requires a live
200 response, a self-canonical URL, noindex, a zero count and the empty state.
The post-release guard reads the published XML directly. Both checks block
on failure. A new customer listing during validation requires a fresh check.

## Monitoring

Keep the SQLite directory private (0700) and database private (0600).
The protected probe runs a reviewed, root-owned copy of tools/monitor-health.py
from /usr/local/lib/swaapin-health/probe.py with no capabilities or network.
It publishes only a short-lived root-owned health result. The public check
uses DynamicUser and a reviewed copy of tools/monitoring-deploy-gate.sh at
/usr/local/lib/swaapin-health/live.sh. Keep both copies synchronized after review.
Keep failure reporting in the system journal. Check the probe as deploy and
verify the live health unit before enabling the timer. The local collector must
only record events in SQLite. Retain historical data during upgrades.
The local-only gate rejects pending deliveries, network-capable collectors,
failure hooks and the retired sender. Keep ordinary site mail independent.
The blog step checks the reviewed widget digest and backs up the old file
before patching. Review changed plugin versions before release.
Complete server outages need an external check.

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
   public HTTP, both SEO guards, API, JS, services and local SQLite capture.
5. For a monitor-only regression restore verified local-only code and restart
   only the collector. Keep the current database, event history and log offsets.
