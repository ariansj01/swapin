# Financial KPI definitions and recognition limits

Current saved SQL in `ops/metabase/scripts/analytics_questions.py` labels all values in **Toman**. It distinguishes successful payment volume, successful wallet top-ups, signed wallet ledger deposits/fees/refunds and escrow movements. `recognized_gross_revenue`, `net_revenue` and GMV remain NULL/unavailable; no financial definition is inferred from a successful SQL run.

| Metric | Present source and eligibility | Meaning and limit |
|---|---|---|
| Successful payment volume | `payments.amount`, `status='success'`; `processed_at` for settled-day chart | Gross processed volume, includes wallet top-ups; never label revenue. Rows without `processed_at` need reconciliation. |
| Wallet top-ups | Successful `payments` with `type='wallet_topup'` | Customer balance funding, not earned income. |
| Wallet movements | `wallet_transactions`, grouped by `type`; signed amount | Ledger activity, not gateway cash. Deposit rows with `payment_id` can be counted as linked, but additive totals are not assumed. |
| Fees | Signed `wallet_transactions` rows of `type='fee'`; `trades.fee_paid` is a flag | Signed debits are not automatically recognized platform revenue. Sign, settlement and reversal rules need an accounting contract. |
| Refunds and reversals | `wallet_transactions` refund rows and payment statuses | Ledger refund amount is not automatically a gateway refund; financial identities need reconciliation. |
| Escrow | `escrow_transactions` movements; `trades.escrow_amount` is recorded amount | Movement is not current held balance, revenue or GMV. |
| GMV | Unavailable | `trades.credit_diff` is a difference, not total traded value. Signed asset valuation and inclusion states need owner approval. |
| Recognized/net revenue | Unavailable | Requires product/order-to-payment-to-ledger correlation, settlement status, fee policy, tax/refund handling and recognition date. |
| CAC/LTV | Unavailable | Requires verified acquisition cost and revenue attribution. |

Decision needed from product/accounting owner: what constitutes trade value, fee earned date, refund/reversal treatment, tax basis and currency/rounding policy. Until approved and reconciled, revenue and GMV must remain NULL, never zero or a proxy. No Production payment, wallet or trade row was changed for analytics testing.
