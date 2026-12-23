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

The staged change at `212b29b` adds `meta.result_position` only to search result impression/click. It is an integer 1–100, representing position among primary results on one rendered page. It is not a verified rank across pages. Node interaction tests (7 scenarios) and isolated PHP normalizer tests (17 assertions) passed. This change is **not in Production** until the PR, CI and deploy complete.

Required next checks: producer-by-producer HTTP acceptance in isolated data, Production aggregate counts by event name after release, and attribution quality checks with no synthetic Production events.
