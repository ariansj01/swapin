# Remaining blockers and owners

| Area | Exact dependency | Action / owner |
|---|---|---|
| Current release | PR #24 and workflow 51409148565, backups, metadata update and Production query acceptance completed | Keep the 15 dashboards and 100/100 saved SQL baseline; continue unresolved analytical dependencies below. |
| Full visitor/trade funnel | No complete consented identity and ordered event chain or sufficient real observations | Product/privacy decision on identity linkage, then isolated instrumentation and forward-only acceptance. |
| Revenue, GMV, CAC/LTV | Missing approved accounting definitions and verified financial correlation/cost sources | Product/accounting owner defines recognition, trade value, refunds/tax and acquisition cost; engineering reconciles. |
| AI pricing | No accepted isolated provider-result test, provenance and real Production observations | AI owner supplies authorized non-production key/database, then test and deploy an independent package. |
| Historical privacy | 317 legacy free-text keyword values | Privacy owner decides retention or scoped cleanup; do not rewrite history without policy. |
| Geographic identity | 56 users and 6 listings lack an exact unique physical-city mapping; `want_location_id` is the desired location | Product/Data should persist a validated physical city ID for future entities. Do not infer city-based user conversion from separate counts. |
| Metabase OSS access | `All Users` has unrestricted source view and full download capability; the prior scoped non-admin test is not a full browser/export acceptance | Security owner should approve a curated reporting source or other enforced access design before expanding ordinary analyst accounts. Keep Public Sharing off. |
| Mobile dashboard view | The attached Chrome viewport override did not change browser width in PR #24 acceptance | Repeat the new wide-table checks at a real 390 px viewport; prior scoped mobile pass does not cover these cards. |
| Remaining matrix rows | 131 partial, 94 not implemented, 14 blocked; 14 implemented awaiting data | Assign each row's dependency and run row-specific Production acceptance before status changes. R013/R019/R020/R022 completed in the current evidence update; R228/R270/R294–R297 remain partial. |

No missing historical observation should be filled with a synthetic Production event or zero KPI. The deployed growth and geography reports do not close these dependencies.
