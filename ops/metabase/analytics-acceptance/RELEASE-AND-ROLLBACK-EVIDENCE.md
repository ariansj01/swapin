# Release and rollback evidence

As checked on 2026-12-23, GitHub `main` and Production tracked HEAD were `15f0d21ebf835abb6dc0440e0bf86e9f27cbceaf`; the Production tracked tree was clean. The independent branch `codex/analytics-finalization` was cut from that revision. Commit `212b29b` contains only search result position handling and its Node/PHP tests. It was pushed to GitHub. It has **not** been merged or deployed.

Pre-release tests: Node search interaction 7 scenarios PASS; isolated server PHP event contract 17 assertions PASS; `git diff --check` PASS. Existing Production SEO Guard 424 checks, zero failures; `scripts/check-seo-analytics.sh` zero failures. These SEO checks cover the currently deployed commit. Candidate CI and post-deployment checks have not run.

PR creation via the connected GitHub App returned HTTP 403 (`Resource not accessible by integration`); local `gh auth status` reported an invalid token. The authorized Chrome GitHub page required sign-in. No alternate permission route or direct push to `main` was used. This is the current release gate.

Previous backup/restore evidence is recorded in the local report `output/analytics-release-2026-12-22/ANALYTICS-PRODUCTION-2026-12-23.md`: root-only SQL backup, Metabase metadata dump and restore test (196 metadata tables, 95 cards, 16 total Metabase dashboards including 15 Swaapin). A **fresh** backup and restore validation are still required immediately before a new deployment. The staged change has no migration. Rollback would revert the application commit through the existing deployment workflow; Metabase metadata and operational MariaDB are unchanged by this package.

Do not treat this document as deployment evidence for `212b29b`. After PR/CI, record the merged SHA, workflow run, backups, active Production SHA, health, SEO Guard and observed event results here.
