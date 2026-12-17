# Swaapin analytics metric contract

## Time, currency and observations

Business reporting timezone: `Asia/Tehran`. The application database and PHP host store timestamps in UTC. The available 2026 records can be grouped by adding 210 minutes because Iran has not observed daylight saving time since 2022. MariaDB's named timezone tables are currently unavailable (`CONVERT_TZ(...,'UTC','Asia/Tehran')` returns NULL). Do not apply a fixed offset to pre-2023 history without loading IANA timezone data. “Today” means a Tehran calendar day. “Rolling 7 days” means the last 168 hours; it is not the current calendar week.

Reporting currency: **Toman**. `wallet_transactions.currency_code='IRT'`; the SEP gateway boundary converts Toman to Rial. Currency and decimal precision must be stated on every money card.

Zero observations, unavailable data, and an unreconciled amount are different states. A SQL `NULL` means unavailable in the corrected KPI questions. A source row count of zero means no observations in that source and window.

## Counts and conversion

- Registered users: `COUNT(*) FROM users`. New users: `users.created_at` in the stated time window.
- Approximate activity: `users.last_seen` is an approximation. Event-active registered users: `COUNT(DISTINCT user_events.user_id)` over an explicit event window; only instrumented history is covered.
- Listing supply: current `listings.status` and `review_status`. Views are a counter, not unique visitors. Price averages exclude zero/unvalued rows.
- Decided-offer acceptance share: accepted / (accepted + rejected). Pending, canceled and expired are excluded from this particular denominator. This is not a time-to-acceptance or mature cohort rate.
- Accepted-offer-to-trade: distinct accepted `trade_offers.id` with a directly linked `trades.offer_id` whose `created_at` is not earlier than the offer, divided by all accepted offers. Accepted offers still open may later convert.
- Completed share of all trades: `trades.status='completed'` / all trades. It is a current outcome share, not a fully matured cohort probability.
- Q48 reports independent operational populations. It has no conversion percentage. Full visitor conversion remains unavailable until each stage has linked identity, ordered exposure and attribution.

## Finance

| Metric | Definition / current state |
|---|---|
| Successful payment volume | `SUM(payments.amount WHERE status='success')`. Includes wallet top-ups; not revenue. |
| Successful top-up payments | Successful `payments.type='wallet_topup'`; customer wallet funding, not earned revenue. |
| Non-top-up successful payment volume | Successful payment amount excluding top-ups. Candidate cash receipt, **not automatically recognized revenue**. |
| Success share of success/failed rows | `COUNT(status='success') / COUNT(status IN ('success','failed'))`. This explicitly excludes expired/canceled. It is not a verified gateway authorization SLA because retry and gateway-attempt semantics remain incomplete. |
| Wallet deposits | Sum of ledger `type='deposit'`. Includes demo, discount-funded and external postings. It is neither gateway cash nor revenue. |
| Signed ledger fee debits | Sum of `wallet_transactions.type='fee'`; negative. Trade, external, subscription and other fee refs must be classified before an earned-fee amount is published. |
| Escrow movements | Type-specific `escrow_transactions` sums. Held balance needs per-trade state reconstruction; movements are not revenue. |
| GMV | **Unavailable**. Neither `trades.credit_diff` nor escrow nor payment amount is total trade consideration. |
| Recognized gross / net revenue | **Unavailable** pending payment–order–ledger settlement linkage, refund/reversal classification and accounting recognition policy. |
| Revenue per completed trade | **Unavailable** until recognized revenue is attributable to a trade. |

`payment_callback.php` already locks the payment row and passes `payment_id` to `credit_transact` for successful future gateway top-ups. Existing ledger rows with null `payment_id` remain unreconciled and must not be retroactively paired by amount or proximity. The callback also verifies SEP Rial amount against stored Toman amount. Demo and fully discount-funded wallet credits use `ref_type='external'`, so they are not gateway payments.

## AI and funnel boundaries

`listing_ai_reviews.ai_confidence` and `listings.ai_suggestion` are **moderation**, not AI price valuation. `recommendation_log` describes shown recommendations and possible clicks; `iso_matches` is a separate matching source. The authenticated browser pricing flow now gives each preparation an opaque session token. A result event is emitted only after the client-submitted result is stored in the separate AI memory database, and is labeled **client-reported**. It is not independently verified by the server; model version, user acceptance, and authoritative price remain unavailable. The AI Pricing dashboard never relabels moderation confidence as valuation confidence.

The full product funnel requires Visitor → Signup → Listing → Match → Offer View → Offer Create → Negotiation → Agreement → Successful Trade in one ordered, attributable cohort. Event coverage alone is not conversion. The current Executive operational population card remains separate from the complete product funnel dashboard.
