# Swaapin event contracts

Source of truth inspected: `includes/behavior.php` at Production revision `15f0d21`. The code allows browser beacons only for page/listing/category views, listing click, search result impression/click, search, filter, save and unsave. Business events require the trusted server path. A listed event name is not proof that its producer ran or that Production has observations.

| Family | Current contract | Evidence and limit |
|---|---|---|
| Search | `search`, `search_result_impression`, `search_result_click`; shared 32-hex request ID; session/type/listing dedupe | Search query text discarded by normalizer. Impression needs 50% viewport exposure; click requires listing navigation. Browser observations can be manipulated and must not become business outcomes. |
| Registration and identity | `signup`, `login` | Server event types exist; previous isolated signup/login tests passed. Current live event count in prior read-only snapshot: login 3. Signup count was not confirmed in that snapshot. |
| Supply | `listing_create`, `listing_edit` | Server event types exist. Producer coverage across website/API/store needs row-specific acceptance. |
| Match and recommendation | `match_impression`, `match_view`, `match_click` | Match tests passed previously; actual impression-to-click-to-offer Production observations and valid attribution remain unproven. Recommendation is a distinct concept and must not be conflated with matching. |
| Offer and trade | `offer_view`, `offer_create`, `offer_accept`, `offer_reject`, `agreement_reached`, `transaction_start`, `transaction_complete`, `transaction_cancel` | Trusted types only. Isolated offer/trade tests passed previously; no financial/customer transaction is used as a Production test. |
| AI pricing | `valuation_requested`, `valuation_completed`, `valuation_accepted` | Event names are present; provider result provenance, chosen price and real Production observations require separate validation. |

Common stored fields: UTC `created_at`, event type, optional user and anonymous IDs, hashed session key, object/category IDs, server-session acquisition labels, server-derived device category, dedupe key and allowlisted metadata. The allowlist rejects URL, message, token, phone and free search text. The application stores `event_version=1`.

The staged package adds `meta.result_position` only to search result impression/click. It is an integer 1–100, representing position among primary results on one rendered page. The real search page now records the primary `result_count` from the server after the database query succeeds, including zero; a client beacon cannot assert that count. Server and browser observations share one request ID, and the browser suppresses a duplicate search beacon after a successful server write. Historical browser searches lack a trustworthy result count and are excluded from the zero-result denominator. This package is **not in Production** until the PR, CI and deploy complete.

Current isolated checks: Node search interaction 8 scenarios PASS; PHP normalizer 19 assertions PASS; schema-only MariaDB HTTP search with a result and with zero results PASS; forged zero count rejected, duplicate beacon ignored, anonymous event not reassigned to the signed-in user. The changed SQL executed against isolated data (3 server-counted searches, 1 zero result, 33.3% in that fixture) and against Production using `metabase_ro` (historical server-counted denominator 0 and rate NULL). Fixture values are not Production KPIs.

Required next checks: producer-by-producer HTTP acceptance in isolated data, Production aggregate counts by event name after release, and attribution quality checks with no synthetic Production events.
