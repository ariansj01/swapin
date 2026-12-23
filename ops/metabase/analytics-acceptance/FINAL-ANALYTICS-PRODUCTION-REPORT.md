# Swaapin Business Analytics — Production status, 2026-12-23

## Executive summary

Production application HEAD is `3e235aeac402c1ab49743aed0c08053739d288e1` with a clean tracked tree. [PR #24](https://github.com/ariansj01/swapin/pull/24) and [workflow 51409148565](https://github.com/ariansj01/swapin/actions/runs/51409148565) passed Verify and Deploy. The same release preserved the concurrent site-card change already on `main`. Metabase and PostgreSQL are healthy; the homepage and `/meta/base/` return HTTP 200. The versioned builder reports **15 Swaapin dashboards, 100 saved questions and zero failures**; all 100 saved card queries executed successfully through the real Production API. No new schema migration or MariaDB account, grant or credential change was made in this package.

The preceding growth package [PR #22](https://github.com/ariansj01/swapin/pull/22) introduced meaningful event-based activity, matured signup retention and registration growth; [PR #23](https://github.com/ariansj01/swapin/pull/23) recorded row-specific acceptance. This package added age-based registered user segmentation and unique-city mapped supply, user, offer and completed trade counts. It does not claim a city conversion funnel. The three new cards are 137, 138 and 139. Exact unique active city-name mapping leaves **6 listings and 56 users** unresolved instead of guessing location IDs. The 30 Tehran-calendar-day population split was 49 new and 189 pre-existing registered users; 37 and 4 respectively had identified meaningful activity. These are aggregate Production observations, not synthetic history.

## 311 requirements

`REQUIREMENTS-311-FINAL.csv` retains 311 unique IDs and row-specific evidence for changed classifications. Counts use the actual Git baseline at the start of this work:

| Status | Start | Current | Delta |
|---|---:|---:|---:|
| COMPLETE & VERIFIED | 49 | 57 | +8 |
| IMPLEMENTED_AWAITING_DATA | 13 | 14 | +1 |
| PARTIAL | 132 | 131 | -1 |
| BLOCKED | 14 | 14 | 0 |
| NOT IMPLEMENTED | 102 | 94 | -8 |
| NOT APPLICABLE | 1 | 1 | 0 |
| **Total** | **311** | **311** | **0** |

R012, R192, R193 and R194 were accepted with the preceding growth evidence. This release's row-specific Production acceptance completes R013, R019, R020 and R022. R228, R270 and R294–R297 move from missing to partial because geographically segmented counts now exist, while canonical physical location IDs and an ordered same-person city funnel do not. R021 and R195 gained coverage evidence but remain partial. Other rows retain their prior classifications; passing SQL alone did not promote them.

## QA, backup and security

The read-only SQL fixture passed user-age/activity distinctness, unique city mapping, distinct offer/trade joins and Production source-total reconciliation. The mapped listing-segment dashboard endpoint returned 206 baseline rows, zero for an impossible city, 4 for category 1, 12 for active Tehran and zero for an impossible combined filter. Chrome opened dashboard 15 and 10 by direct URL/reload and displayed all three new cards. Browser viewport emulation did not change the attached tab size, so this release has **no new mobile acceptance**; retain the earlier scoped 390 px check. An extension-style asynchronous listener console error appeared without a card/API query failure.

The isolated candidate SEO Guard passed 426 checks with zero failures and the analytics SEO check passed. The deployment workflow passed its full Production SEO, monitoring and site gates. `security-acceptance.sh` passed anonymous route/API checks. The read-only data-quality check had nine checks and zero failures: the 317 older free-text keyword values remain intact and no new free text was recorded after the privacy cutoff. The pre-change Metabase metadata dump restored to 202 tables, 97 cards and 16 total dashboards; the post-change dump restored to 202 tables, 100 cards and 16 total dashboards. A dashboard-state backup exists separately. These local backups do not replace off-host recovery.

Metabase Public Sharing is off, and the `metabase_ro` source remains read-only. General `All Users` source permission still reports `view-data: unrestricted` and `download: full`; Metabase OSS PII flags are descriptive, not column security. The earlier scoped non-admin API check denied native SQL and raw table queries while allowing aggregate dashboards. Non-admin browser/export access was **not re-tested** in this package, so broader analyst access must not be declared fully accepted.

## Open decisions and limits

The complete ordered visitor-to-trade funnel lacks sufficient consented identity and real stage observations. AI Pricing lacks server-verified provider-result evidence. Recognized Revenue, GMV, CAC and LTV remain **UNAVAILABLE** pending approved accounting definitions and auditable sources; wallet top-ups and payment throughput are not revenue. Historical privacy disposition for the 317 legacy keyword rows requires an owner policy. No synthetic Production events, payments or financial mutations were made.

**METABASE PLATFORM & SECURITY: OPERATIONAL, with broader non-admin access acceptance outstanding.**

**METABASE DATA MODEL & REPORTING: 15 dashboards and 100/100 questions operational; canonical location coverage partial.**

**SWAAPIN BUSINESS ANALYTICS COMPLETENESS: PARTIAL; 57/311 complete with evidence, 253 incomplete or awaiting data, 1 not applicable.**
