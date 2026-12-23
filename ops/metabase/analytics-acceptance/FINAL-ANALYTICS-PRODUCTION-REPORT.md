# Swaapin Business Analytics — Production status, 2026-12-23

## Executive summary

Metabase Production remains operational at `https://swaapin.ir/meta/base/` on application commit `15f0d21ebf835abb6dc0440e0bf86e9f27cbceaf`, with the previously verified 15 Swaapin dashboards and 95 saved questions. The previous release verified 95/95 question executions and 54 dashboard filter endpoint checks; these results were not repeated as new evidence today. SEO Guard on the current deployment passed 424 checks with zero failures, and the SEO Analytics check passed with zero failures.

A comprehensive search and identity integrity package is staged on branch `codex/analytics-finalization`. It includes page-local search result position; authoritative server result counts after a successful query; a shared opaque request ID; duplicate-beacon suppression; a zero-result share with a valid forward-only denominator; and removal of blanket reassignment of old anonymous-cookie events to the current signed-in user. It is not in Production. The owner signed into the official GitHub browser after the connected App returned 403; PR, CI and deploy remain. No Production application, database, Metabase metadata, password, grant, payment or customer data was changed in this work.

## 311 requirements

`REQUIREMENTS-311-FINAL.csv` retains all 311 unique IDs and baseline statuses. It explicitly marks the absence of row-specific revalidation and does not upgrade any row from successful SQL alone. Counts remain:

| Status | Baseline | Current supported count | Delta |
|---|---:|---:|---:|
| COMPLETE & VERIFIED (prior evidence retained) | 49 | 49 | 0 |
| IMPLEMENTED_AWAITING_DATA | 13 | 13 | 0 |
| PARTIAL | 130 | 130 | 0 |
| BLOCKED | 15 | 15 | 0 |
| NOT IMPLEMENTED | 103 | 103 | 0 |
| NOT APPLICABLE | 1 | 1 | 0 |
| **Total** | **311** | **311** | **0** |

The 49 complete classifications come from earlier row-level evidence and were not individually rechecked in this work. The search/identity package contributes to R269 and related attribution work but remains staged, so statuses stay unchanged. The CSV is a traceability continuation, not a claim that the 311 items received new Production tests.

## Code and QA

- Initial commit `212b29b`: search position handling. Follow-up staged changes affect `api/track.php`, `listings/all.php`, the event normalizer, one existing Search & Demand question and isolated QA tests.
- Search position is restricted to primary result cards and is 1-based within the rendered page; fallback cards are excluded.
- Browser event normalizer accepts only integer positions 1–100 for impression/click. Server-only result count is derived from the query; the browser cannot forge it. Free search text is discarded and browser-forged business events remain rejected.
- Node interaction: 8 scenarios PASS. Isolated PHP contract: 19 assertions PASS. Schema-only HTTP positive/empty search, dedupe, privacy and cross-user isolation PASS. Updated SQL ran on QA and Production through SELECT-only access; the Production historical zero-result rate correctly returned NULL. No schema migration.
- No fresh Production backup/restore was taken because this package was not deployed. Previous release backup/restore evidence remains linked in `RELEASE-AND-ROLLBACK-EVIDENCE.md`.

## Remaining work

The full product funnel, mature retention, AI pricing, recognized revenue, GMV, CAC/LTV and several entity relationships remain incomplete or unavailable. The 317 older free-text keyword rows await an approved privacy disposition; current event code does not write new free text. No historical value is fabricated. See the accompanying event, identity, financial, AI, funnel, Metabase, privacy and blocker documents for the exact technical limits.

**METABASE TECHNICAL PRODUCTION STATUS: OPERATIONAL at the previous accepted release; this new package is NOT DEPLOYED.**

**SWAAPIN BUSINESS ANALYTICS COMPLETENESS: PARTIAL; 49/311 retain prior complete evidence, 261 are incomplete or awaiting data, 1 is not applicable.**
