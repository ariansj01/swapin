# Swaapin Business Analytics — Production status, 2026-12-23

## Executive summary

Metabase Production remains operational at `https://swaapin.ir/meta/base/` on application commit `295ecd08304d0407f9328b8e7b437f9c1c4026d7`. PR #13 / workflow #739 and PR #14 / workflow #741 deployed successfully. The Metabase builder retained 15 Swaapin dashboards and 95 saved questions with zero failures. All 95 saved questions executed through the Production API after both releases; three returned valid empty results. The direct SEO Guard after PR #13 passed 424 checks with zero failures, and the SEO Analytics check passed with zero failures. Workflow #741 passed the deploy SEO gates.

The deployed search and identity integrity package includes page-local search result position; authoritative server result counts after a successful query; a shared opaque request ID; duplicate-beacon suppression; a zero-result share with a valid forward-only denominator; and removal of blanket reassignment of old anonymous-cookie events to the current signed-in user. PR #14 changed the existing daily-search chart to a table, keeping counts and percentages in separately labeled columns; Chrome displayed the table on Production. No schema, password, grant, payment or customer record was changed by these packages. The browser showed a valid empty result for an impossible Source filter and a successful direct URL refresh. A 390 px viewport had no page-level horizontal overflow before PR #14; a repeated viewport measurement after PR #14 was inconclusive and is not claimed as a new mobile pass.

## 311 requirements

`REQUIREMENTS-311-FINAL.csv` retains all 311 unique IDs and baseline statuses. It explicitly marks the absence of row-specific revalidation and does not upgrade any row from successful SQL alone. Counts remain:

| Status | Baseline | Current supported count | Delta |
|---|---:|---:|---:|
| COMPLETE & VERIFIED (prior evidence retained) | 49 | 49 | 0 |
| IMPLEMENTED_AWAITING_DATA | 13 | 13 | 0 |
| PARTIAL | 130 | 131 | +1 |
| BLOCKED | 15 | 15 | 0 |
| NOT IMPLEMENTED | 103 | 102 | -1 |
| NOT APPLICABLE | 1 | 1 | 0 |
| **Total** | **311** | **311** | **0** |

The 49 complete classifications come from earlier row-level evidence and were not individually rechecked in this work. R170 advanced from NOT IMPLEMENTED to PARTIAL because server-derived result counts now exist in forward-looking search events; historical saved-search result counts remain unavailable. R159 and R269 received new Production evidence but remain incomplete. The CSV is a traceability continuation, not a claim that the other 308 items received new Production tests.

## Code and QA

- PR #13 comprised commits `212b29b`, `7c7507e` and `377c9f8` (rebased by GitHub); PR #14 corrected the mixed-unit chart. The final deployed HEAD before this evidence-only update is `295ecd0`.
- Search position is restricted to primary result cards and is 1-based within the rendered page; fallback cards are excluded.
- Browser event normalizer accepts only integer positions 1–100 for impression/click. Server-only result count is derived from the query; the browser cannot forge it. Free search text is discarded and browser-forged business events remain rejected.
- Node interaction: 8 scenarios PASS. Isolated PHP contract: 19 assertions PASS. Schema-only HTTP positive/empty search, dedupe, privacy and cross-user isolation PASS. Updated SQL ran on QA and Production through SELECT-only access; the Production historical zero-result rate correctly returned NULL. No schema migration.
- Fresh pre-release application and Metabase metadata backups were verified. A restore test of the metadata dump passed with 196 tables, 95 cards and 16 total dashboards (15 Swaapin dashboards). Production Metabase and PostgreSQL are healthy; the public route and homepage returned HTTP 200; ports 3000, 3306 and 5432 listened on loopback only.

## Remaining work

The full product funnel, mature retention, AI pricing, recognized revenue, GMV, CAC/LTV and several entity relationships remain incomplete or unavailable. The 317 older free-text keyword rows await an approved privacy disposition; current event code does not write new free text. No historical value is fabricated. See the accompanying event, identity, financial, AI, funnel, Metabase, privacy and blocker documents for the exact technical limits.

**METABASE TECHNICAL PRODUCTION STATUS: OPERATIONAL on `295ecd0`; 15 dashboards and 95/95 saved questions executed.**

**SWAAPIN BUSINESS ANALYTICS COMPLETENESS: PARTIAL; 49/311 retain prior complete evidence, 261 are incomplete or awaiting data, 1 is not applicable.**
