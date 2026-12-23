"""Versioned SQL corrections and additional aggregate Swaapin questions.

All 2026 source timestamps are UTC. Tehran has UTC+03:30 throughout 2026;
MariaDB on this host has no named timezone tables. Never apply the offset to
pre-2023 history without loading IANA timezone data first.
"""

TEHRAN_DATE = 'DATE(DATE_ADD({column}, INTERVAL 210 MINUTE))'

# An identified product action, excluding passive page, impression and login events.
# This contract is forward-only because user_events was introduced after launch.
MEANINGFUL_ACTIVITY_EVENTS = (
    'search', 'search_result_click', 'view_listing', 'click_listing',
    'save_listing', 'unsave_listing', 'listing_create', 'listing_edit',
    'offer_view', 'offer_create', 'offer_accept', 'offer_reject',
    'match_click', 'recommendation_click', 'chat_start',
    'agreement_reached', 'transaction_start', 'transaction_complete',
)
MEANINGFUL_ACTIVITY_SQL = ','.join("'" + name + "'" for name in MEANINGFUL_ACTIVITY_EVENTS)
TEHRAN_TODAY_START_UTC = 'DATE_SUB(DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 210 MINUTE)), INTERVAL 210 MINUTE)'


def _retention_columns(day):
    today = 'DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 210 MINUTE))'
    eligible = f's.signup_tehran_day <= {today} - INTERVAL {day + 1} DAY'
    returned = (f"EXISTS (SELECT 1 FROM user_events e WHERE e.user_id=s.user_id "
                f"AND e.event_type IN ({MEANINGFUL_ACTIVITY_SQL}) "
                f"AND e.created_at >= DATE_SUB(s.signup_tehran_day + INTERVAL {day} DAY, INTERVAL 210 MINUTE) "
                f"AND e.created_at < DATE_SUB(s.signup_tehran_day + INTERVAL {day + 1} DAY, INTERVAL 210 MINUTE))")
    return (f'COALESCE(SUM({eligible}),0) eligible_d{day}, '
            f'ROUND(100*SUM(({eligible}) AND {returned})/NULLIF(SUM({eligible}),0),1) '
            f'd{day}_tehran_calendar_retention_pct')


COHORT_RETENTION_SQL = (
    'SELECT COUNT(*) signup_users, ' + ', '.join(_retention_columns(day) for day in (1, 7, 30)) +
    ' FROM (SELECT user_id, DATE(DATE_ADD(MIN(created_at), INTERVAL 210 MINUTE)) signup_tehran_day '
    "FROM user_events WHERE event_type='signup' AND user_id IS NOT NULL GROUP BY user_id) s"
)

GROWTH_CARD = {
    'name': 'Registered user growth versus prior rolling windows',
    'sql': """SELECT current_7d,previous_7d,
      ROUND(100*(current_7d-previous_7d)/NULLIF(previous_7d,0),1) growth_7d_vs_previous_7d_pct,
      current_30d,previous_30d,
      ROUND(100*(current_30d-previous_30d)/NULLIF(previous_30d,0),1) growth_30d_vs_previous_30d_pct
      FROM (SELECT
        COALESCE(SUM(created_at>=UTC_TIMESTAMP()-INTERVAL 7 DAY),0) current_7d,
        COALESCE(SUM(created_at>=UTC_TIMESTAMP()-INTERVAL 14 DAY AND created_at<UTC_TIMESTAMP()-INTERVAL 7 DAY),0) previous_7d,
        COALESCE(SUM(created_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY),0) current_30d,
        COALESCE(SUM(created_at>=UTC_TIMESTAMP()-INTERVAL 60 DAY AND created_at<UTC_TIMESTAMP()-INTERVAL 30 DAY),0) previous_30d
        FROM users) periods""",
    'display': 'table',
    'description': 'Distinct registered user rows by UTC creation timestamp in consecutive rolling 7-day and 30-day windows. Zero previous-period users yields NULL growth, never a fabricated percentage. These are not Tehran calendar weeks or months.',
}

NEW_EXISTING_USERS_SQL = f"""SELECT
  COUNT(DISTINCT CASE WHEN u.created_at >= {TEHRAN_TODAY_START_UTC}-INTERVAL 29 DAY THEN u.id END) new_registered_users_30_tehran_days,
  COUNT(DISTINCT CASE WHEN u.created_at < {TEHRAN_TODAY_START_UTC}-INTERVAL 29 DAY THEN u.id END) preexisting_registered_users,
  COUNT(DISTINCT CASE WHEN u.created_at >= {TEHRAN_TODAY_START_UTC}-INTERVAL 29 DAY AND e.id IS NOT NULL THEN u.id END) new_registered_meaningfully_active,
  COUNT(DISTINCT CASE WHEN u.created_at < {TEHRAN_TODAY_START_UTC}-INTERVAL 29 DAY AND e.id IS NOT NULL THEN u.id END) preexisting_registered_meaningfully_active
  FROM users u LEFT JOIN user_events e ON e.user_id=u.id
    AND e.created_at >= {TEHRAN_TODAY_START_UTC}-INTERVAL 29 DAY
    AND e.created_at < UTC_TIMESTAMP()
    AND e.event_type IN ({MEANINGFUL_ACTIVITY_SQL})"""

# Only exact, unique active city names can be mapped to a location ID. This is
# a supply-side location report, not a population conversion funnel.
CANONICAL_CITY_ACTIVITY_SQL = """WITH unique_city AS (
  SELECT MIN(id) location_id,name FROM locations WHERE level='city' AND is_active=1
  GROUP BY name HAVING COUNT(*)=1
), listing_city AS (
  SELECT l.id listing_id,l.user_id owner_id,loc.location_id,loc.name canonical_city,
    CASE WHEN l.city IS NULL OR l.city='' THEN 'Missing recorded city'
         WHEN loc.location_id IS NULL THEN 'Unmapped or ambiguous city'
         ELSE 'Mapped unique city' END mapping_status
  FROM listings l LEFT JOIN unique_city loc ON loc.name=l.city
)
SELECT b.mapping_status,b.location_id,b.canonical_city,
  COUNT(DISTINCT b.listing_id) listings,
  COUNT(DISTINCT b.owner_id) listing_owners,
  COUNT(DISTINCT o.id) offers_on_target_listing,
  COUNT(DISTINCT CASE WHEN t.status='completed' THEN t.id END) completed_trades_listing_a
FROM listing_city b
LEFT JOIN trade_offers o ON o.listing_id=b.listing_id
LEFT JOIN trades t ON t.listing_a_id=b.listing_id
GROUP BY b.mapping_status,b.location_id,b.canonical_city
ORDER BY listings DESC"""

CANONICAL_USER_CITY_SQL = """WITH unique_city AS (
  SELECT MIN(id) location_id,name FROM locations WHERE level='city' AND is_active=1
  GROUP BY name HAVING COUNT(*)=1
)
SELECT CASE WHEN u.city IS NULL OR u.city='' THEN 'Missing recorded city'
            WHEN loc.location_id IS NULL THEN 'Unmapped or ambiguous city'
            ELSE 'Mapped unique city' END mapping_status,
  loc.location_id,loc.name canonical_city,COUNT(*) registered_users
FROM users u LEFT JOIN unique_city loc ON loc.name=u.city
GROUP BY mapping_status,loc.location_id,loc.name
ORDER BY registered_users DESC"""

OVERRIDES = {
    'Search instrumentation gaps': {
        'name': 'Observed search impression to click',
        'sql': """SELECT COUNT(*) observed_viewport_impressions,
          COALESCE(SUM(EXISTS(
            SELECT 1 FROM user_events c
            WHERE c.event_type='search_result_click' AND c.object_type='listing'
              AND c.object_id=i.object_id AND c.session_key=i.session_key AND c.id>i.id
              AND JSON_UNQUOTE(JSON_EXTRACT(c.meta_json,'$.search_request_id'))=
                  JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.search_request_id'))
          )),0) clicks_after_impression,
          ROUND(100*SUM(EXISTS(
            SELECT 1 FROM user_events c
            WHERE c.event_type='search_result_click' AND c.object_type='listing'
              AND c.object_id=i.object_id AND c.session_key=i.session_key AND c.id>i.id
              AND JSON_UNQUOTE(JSON_EXTRACT(c.meta_json,'$.search_request_id'))=
                  JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.search_request_id'))
          ))/NULLIF(COUNT(*),0),1) observed_impression_to_click_pct
          FROM user_events i
          WHERE i.event_type='search_result_impression' AND i.object_type='listing'
            AND i.object_id IS NOT NULL AND i.session_key IS NOT NULL
            AND JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.search_request_id')) REGEXP '^[a-f0-9]{32}$'""",
        'description': 'Forward-only viewport observations, paired to a later click on the same listing, search request and session. A missing observation yields NULL CTR. Search terms are withheld; this is not search-to-offer conversion.',
    },
    'Recommendation impressions by Tehran day': {
        'name': 'Recommendation render rows by Tehran day',
    },
    'Identified event activity rolling windows': {
        'name': 'Meaningful identified activity by Tehran day',
    },
    'Executive KPIs': {
        'name': 'Executive KPIs with explicit denominators',
        'sql': """SELECT
          (SELECT COUNT(*) FROM users) AS total_users,
          (SELECT COUNT(*) FROM users WHERE DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE))=DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL 210 MINUTE))) AS new_users_tehran_today,
          (SELECT COUNT(*) FROM users WHERE created_at >= UTC_TIMESTAMP()-INTERVAL 7 DAY) AS new_users_rolling_7d,
          (SELECT COUNT(*) FROM users WHERE created_at >= UTC_TIMESTAMP()-INTERVAL 30 DAY) AS new_users_rolling_30d,
          (SELECT COUNT(*) FROM users WHERE last_seen >= UTC_TIMESTAMP()-INTERVAL 30 DAY) AS active_users_30d_last_seen_approx,
          (SELECT COUNT(DISTINCT user_id) FROM listings WHERE status='active') AS owners_of_active_listings,
          (SELECT COUNT(*) FROM listings) AS total_listings,
          (SELECT COUNT(*) FROM listings WHERE status='active') AS active_listings,
          (SELECT COUNT(*) FROM trade_offers) AS total_offers,
          (SELECT COUNT(*) FROM trade_offers WHERE status='accepted') AS accepted_offers,
          ROUND(100*(SELECT COUNT(*) FROM trade_offers WHERE status='accepted') /
            NULLIF((SELECT COUNT(*) FROM trade_offers WHERE status IN ('accepted','rejected')),0),1) AS accepted_share_decided_offers_pct,
          (SELECT COUNT(*) FROM trades) AS total_trades,
          (SELECT COUNT(*) FROM trades WHERE status='completed') AS completed_trades,
          ROUND(100*(SELECT COUNT(*) FROM trades WHERE status='completed') /
            NULLIF((SELECT COUNT(*) FROM trades),0),1) AS completed_share_all_trades_pct,
          (SELECT COUNT(*) FROM payments WHERE status='success') AS successful_payment_rows,
          ROUND(100*(SELECT COUNT(*) FROM payments WHERE status='success') /
            NULLIF((SELECT COUNT(*) FROM payments WHERE status IN ('success','failed')),0),1) AS success_share_success_or_failed_payment_rows_pct,
          (SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='success') AS successful_payment_volume_toman_not_revenue,
          (SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='success' AND type='wallet_topup') AS successful_wallet_topups_toman,
          CAST(NULL AS DECIMAL(20,2)) AS recognized_revenue_unavailable_toman""",
        'description': 'Tehran calendar day; rolling 7/30 days; last_seen is approximate. Offer denominator=accepted+rejected. Payment denominator=success+failed records, not a gateway authorization SLA. Payment volume includes wallet top-ups and is not revenue. Recognized revenue is unavailable pending reconciliation.',
    },
    'User growth by day': {'sql': 'SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) AS tehran_day,COUNT(*) AS users FROM users GROUP BY tehran_day ORDER BY tehran_day'},
    'Listing growth by day': {'sql': 'SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) AS tehran_day,COUNT(*) AS listings FROM listings GROUP BY tehran_day ORDER BY tehran_day'},
    'Offer trend by day': {'sql': 'SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) AS tehran_day,COUNT(*) AS offers FROM trade_offers GROUP BY tehran_day ORDER BY tehran_day'},
    'Trade trend by day': {'sql': 'SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) AS tehran_day,COUNT(*) AS trade_starts FROM trades GROUP BY tehran_day ORDER BY tehran_day'},
    'Successful payment volume by day': {
        'name': 'Settled payment volume by Tehran day (not revenue)',
        'sql': """SELECT DATE(DATE_ADD(processed_at, INTERVAL 210 MINUTE)) AS tehran_settlement_day,
          COUNT(*) AS payments,COALESCE(SUM(amount),0) AS payment_volume_toman_not_revenue
          FROM payments WHERE status='success' AND processed_at IS NOT NULL
          GROUP BY tehran_settlement_day ORDER BY tehran_settlement_day""",
        'description': 'Only successful rows with recorded processed_at; successful rows without settlement timestamp are excluded and must appear in reconciliation. Includes wallet top-ups; not revenue.',
    },
    'Operational funnel — distinct people': {
        'name': 'Operational stage populations (no conversion)',
        'sql': """SELECT stage,people FROM (
          SELECT 1 ord,'Registered users' stage,COUNT(*) people FROM users
          UNION ALL SELECT 2,'Listing creators',COUNT(DISTINCT user_id) FROM listings
          UNION ALL SELECT 3,'Offer participants',COUNT(DISTINCT person_id) FROM
            (SELECT from_user_id person_id FROM trade_offers UNION SELECT l.user_id FROM trade_offers o JOIN listings l ON l.id=o.listing_id) p
          UNION ALL SELECT 4,'Conversation participants',COUNT(DISTINCT person_id) FROM
            (SELECT user_a_id person_id FROM user_conversations UNION SELECT user_b_id FROM user_conversations) q
          UNION ALL SELECT 5,'Trade participants',COUNT(DISTINCT person_id) FROM
            (SELECT user_a_id person_id FROM trades UNION SELECT user_b_id FROM trades) r
          UNION ALL SELECT 6,'Completed trade participants',COUNT(DISTINCT person_id) FROM
            (SELECT user_a_id person_id FROM trades WHERE status='completed' UNION SELECT user_b_id FROM trades WHERE status='completed') s
          ) x ORDER BY ord""",
        'description': 'Independent operational population counts. No cohort, identity path, time ordering, or conversion denominator is implied.',
    },
    'Operational stage timing': {
        'description': 'Four observed pairwise timestamp comparisons. They are not a complete or causal visitor funnel. The paired people and entities differ between transitions.',
    },
    'Full product funnel — instrumentation required': {
        'name': 'Product funnel event coverage (not conversion)',
        'sql': """SELECT s.ord,s.stage,s.event_type,COUNT(e.id) AS observed_events,
          COUNT(DISTINCT e.user_id) AS identified_users,
          COUNT(DISTINCT e.anon_id) AS anonymous_ids,
          MIN(e.created_at) AS first_observed_utc,
          CASE WHEN COUNT(e.id)=0 THEN 'NO_OBSERVATIONS' ELSE 'OBSERVED' END AS observation_status
          FROM (
            SELECT 1 ord,'Visitor' stage,'view_page' event_type
            UNION ALL SELECT 2,'Signup','signup'
            UNION ALL SELECT 3,'Listing','listing_create'
            UNION ALL SELECT 4,'Match','match_impression'
            UNION ALL SELECT 5,'Offer View','offer_view'
            UNION ALL SELECT 6,'Offer Create','offer_create'
            UNION ALL SELECT 7,'Negotiation','chat_start'
            UNION ALL SELECT 8,'Agreement','agreement_reached'
            UNION ALL SELECT 9,'Successful Trade','transaction_complete'
          ) s LEFT JOIN user_events e ON e.event_type=s.event_type
          GROUP BY s.ord,s.stage,s.event_type ORDER BY s.ord""",
        'description': 'Actual event coverage, not a conversion funnel. Zero means no observed rows for that event; it does not prove a producer is absent. Historical visitor attribution is incomplete.',
    },
    'Users, activity and onboarding': {
        'sql': """SELECT COUNT(*) total_users,
          SUM(created_at>=UTC_TIMESTAMP()-INTERVAL 1 DAY) new_rolling_24h,
          SUM(created_at>=UTC_TIMESTAMP()-INTERVAL 7 DAY) new_rolling_7d,
          SUM(created_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY) new_rolling_30d,
          SUM(last_seen>=UTC_TIMESTAMP()-INTERVAL 1 DAY) active_rolling_24h_last_seen_approx,
          SUM(last_seen>=UTC_TIMESTAMP()-INTERVAL 7 DAY) active_rolling_7d_last_seen_approx,
          SUM(last_seen>=UTC_TIMESTAMP()-INTERVAL 30 DAY) active_rolling_30d_last_seen_approx,
          SUM(last_seen IS NULL OR last_seen<UTC_TIMESTAMP()-INTERVAL 30 DAY) inactive_30d_last_seen_approx,
          SUM(onboarding_completed=1) onboarding_complete,
          ROUND(100*SUM(onboarding_completed=1)/NULLIF(COUNT(*),0),1) onboarding_share_all_users_pct,
          SUM(kyc_manual_review=1) kyc_manual_review
          FROM users""",
        'description':'last_seen activity is approximate. Exact event-active identified users are shown separately in Acquisition & Retention and cover instrumented history only.',
    },
    'New users by week': {'sql': 'SELECT DATE(DATE_SUB(DATE_ADD(created_at, INTERVAL 210 MINUTE), INTERVAL WEEKDAY(DATE_ADD(created_at, INTERVAL 210 MINUTE)) DAY)) AS tehran_week_start,COUNT(*) AS users FROM users GROUP BY tehran_week_start ORDER BY tehran_week_start'},
    'New users by month': {'sql': "SELECT DATE_FORMAT(DATE_ADD(created_at, INTERVAL 210 MINUTE),'%Y-%m-01') AS tehran_month_start,COUNT(*) AS users FROM users GROUP BY tehran_month_start ORDER BY tehran_month_start"},
    'Listing supply KPIs': {
        'sql': """SELECT COUNT(*) total_listings,SUM(status='active') active_listings,
          SUM(status='traded') traded_listings,SUM(status='expired') expired_listings,
          SUM(status='deleted') deleted_listings,SUM(review_status='approved') approved,
          SUM(review_status='pending') pending_review,SUM(review_status='rejected') rejected,
          ROUND(AVG(NULLIF(estimated_value,0)),2) avg_nonzero_estimated_value_toman,
          ROUND(AVG(NULLIF(sell_price,0)),2) avg_nonzero_sell_price_toman,
          SUM(views) total_view_counter,ROUND(AVG(views),1) avg_view_counter_per_listing,
          SUM(ai_reviewed=1) ai_moderated_listings,
          ROUND(100*SUM(ai_reviewed=1)/NULLIF(COUNT(*),0),1) ai_moderation_coverage_pct,
          ROUND(AVG(ai_confidence),2) avg_moderation_confidence,
          (SELECT COUNT(*) FROM user_events WHERE event_type='listing_edit') recorded_listing_edits_since_instrumentation
          FROM listings""",
        'description': 'Price averages exclude zero; neither estimated_value nor moderation confidence is a persisted AI price valuation. Views are counters, not unique visitors. Listing edits are forward-only recorded events.',
    },
    'AI suggestions for listings': {'name':'AI moderation decisions for listings','description':'approve/reject/escalate is moderation, not AI price suggestion.'},
    'Listing creation trend': {'sql':'SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) tehran_day,COUNT(*) listings FROM listings GROUP BY tehran_day ORDER BY tehran_day'},
    'Offer conversion KPIs': {
        'sql': """SELECT COUNT(*) AS total_offers,
          SUM(o.status='accepted') AS accepted_offers,
          SUM(o.status='pending') AS pending_offers,
          SUM(o.status='rejected') AS rejected_offers,
          COUNT(DISTINCT CASE WHEN o.status='accepted' AND t.id IS NOT NULL AND t.created_at>=o.created_at THEN o.id END) AS accepted_offers_with_trade,
          COUNT(DISTINCT CASE WHEN o.status='accepted' AND t.status='completed' AND t.created_at>=o.created_at THEN o.id END) AS accepted_offers_with_completed_trade,
          ROUND(100*COUNT(DISTINCT CASE WHEN o.status='accepted' AND t.id IS NOT NULL AND t.created_at>=o.created_at THEN o.id END)/NULLIF(SUM(o.status='accepted'),0),1) AS accepted_offer_to_trade_pct,
          ROUND(100*COUNT(DISTINCT CASE WHEN o.status='accepted' AND t.status='completed' AND t.created_at>=o.created_at THEN o.id END)/NULLIF(SUM(o.status='accepted'),0),1) AS accepted_offer_to_completed_trade_pct,
          ROUND(AVG(CASE WHEN t.created_at>=o.created_at THEN TIMESTAMPDIFF(MINUTE,o.created_at,t.created_at)/60.0 END),2) AS avg_offer_to_trade_hours
          FROM trade_offers o LEFT JOIN trades t ON t.offer_id=o.id""",
        'description':'All-time accepted-offer cohort. Denominator is accepted offers; direct trades.offer_id link and order are required. Open accepted offers may later convert.',
    },
    'Offer trend': {'sql':'SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) tehran_day,COUNT(*) offers FROM trade_offers GROUP BY tehran_day ORDER BY tehran_day'},
    'Linked offers and trades': {
        'sql':"""SELECT o.status offer_status,t.status trade_status,COUNT(*) directly_linked_trades,
          ROUND(AVG(CASE WHEN t.created_at>=o.created_at THEN TIMESTAMPDIFF(MINUTE,o.created_at,t.created_at)/60.0 END),2) avg_offer_to_trade_hours,
          ROUND(AVG(CASE WHEN t.status='completed' AND t.completed_at>=t.created_at THEN TIMESTAMPDIFF(MINUTE,t.created_at,t.completed_at)/60.0 END),2) avg_completed_trade_hours
          FROM trade_offers o JOIN trades t ON t.offer_id=o.id GROUP BY o.status,t.status""",
        'description':'Only directly linked offers and trades. Durations use minutes/60 rather than truncating to whole hours.',
    },
    'Trade KPIs': {
        'sql': """SELECT COUNT(*) trades,SUM(status='completed') completed,
          SUM(status='in_progress') in_progress,SUM(status='disputed') disputed,
          SUM(status IN ('cancelled','canceled')) cancelled,
          ROUND(100*SUM(status='completed')/NULLIF(COUNT(*),0),1) completed_share_all_trades_pct,
          ROUND(AVG(CASE WHEN status='completed' AND completed_at>=created_at THEN TIMESTAMPDIFF(MINUTE,created_at,completed_at)/60.0 END),2) avg_completed_trade_hours,
          SUM(credit_diff) sum_credit_difference_toman_not_gmv,
          SUM(escrow_amount) sum_recorded_escrow_amount_toman_not_balance,
          SUM(bnpl_active=1) bnpl_trades,
          SUM(fee_paid=1) fee_paid_flagged_trades_not_fee_amount,
          SUM(contract_signed_at IS NOT NULL) contracts_signed,
          SUM(user_a_delivered=1 AND user_b_delivered=1) both_delivered,
          CAST(NULL AS DECIMAL(20,2)) gmv_unavailable_toman
          FROM trades""",
        'description':'credit_diff is not GMV; fee_paid is boolean; escrow amount is not held balance. GMV unavailable without a signed business valuation rule.',
    },
    'Trade starts and completions by day': {
        'sql': """SELECT tehran_day,SUM(started) AS trade_starts,SUM(completed) AS trade_completions FROM (
          SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) tehran_day,COUNT(*) started,0 completed FROM trades GROUP BY tehran_day
          UNION ALL
          SELECT DATE(DATE_ADD(completed_at, INTERVAL 210 MINUTE)),0,COUNT(*) FROM trades
          WHERE status='completed' AND completed_at IS NOT NULL GROUP BY DATE(DATE_ADD(completed_at, INTERVAL 210 MINUTE))
          ) x GROUP BY tehran_day ORDER BY tehran_day""",
        'description':'Starts use created_at; completions use completed_at; both grouped by Tehran business day.',
    },
    'Payment and wallet KPIs': {
        'name': 'Payment and wallet reconciliation (Toman)',
        'sql': """SELECT
          (SELECT COUNT(*) FROM payments) payment_rows,
          (SELECT COUNT(*) FROM payments WHERE status='success') successful_payment_rows,
          (SELECT COUNT(*) FROM payments WHERE status='failed') failed_payment_rows,
          (SELECT COUNT(*) FROM payments WHERE status='canceled') canceled_payment_rows,
          (SELECT COUNT(*) FROM payments WHERE status='expired') expired_payment_rows,
          ROUND(100*(SELECT COUNT(*) FROM payments WHERE status='success') / NULLIF((SELECT COUNT(*) FROM payments WHERE status IN ('success','failed')),0),1) success_share_success_or_failed_rows_pct,
          (SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='success') successful_payment_volume_toman_not_revenue,
          (SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='success' AND type='wallet_topup') successful_topup_payment_toman_not_revenue,
          (SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='success' AND type<>'wallet_topup') non_topup_successful_payment_toman_not_recognized_revenue,
          (SELECT COALESCE(SUM(amount),0) FROM wallet_transactions WHERE type='deposit') ledger_deposit_toman_not_gateway_cash,
          (SELECT COUNT(*) FROM wallet_transactions WHERE type='deposit' AND payment_id IS NOT NULL) deposits_linked_to_payment_id,
          (SELECT COALESCE(SUM(amount),0) FROM wallet_transactions WHERE type='fee') signed_ledger_fee_debit_toman_not_earned_revenue,
          (SELECT COALESCE(SUM(amount),0) FROM wallet_transactions WHERE type='refund') ledger_refund_toman,
          (SELECT COUNT(*) FROM payments WHERE status='success' AND processed_at IS NULL) successful_payments_without_settlement_timestamp,
          CAST(NULL AS DECIMAL(20,2)) recognized_gross_revenue_unavailable_toman,
          CAST(NULL AS DECIMAL(20,2)) net_revenue_unavailable_toman
          """,
        'description':'Toman. Payment volume includes top-ups. Ledger deposits are not gateway cash. Signed fees are not necessarily earned. Gross/net recognized revenue remain unavailable pending identity and settlement reconciliation.',
    },
    'Payments by status': {'description':'Status counts and attempted amounts in Toman. Failed/canceled/expired amounts were not collected.'},
    'Payments by business type': {
        'sql':"SELECT type payment_type,COUNT(*) successful_payments,SUM(amount) successful_payment_volume_toman_not_revenue FROM payments WHERE status='success' GROUP BY type ORDER BY successful_payment_volume_toman_not_revenue DESC",
        'description':'Successful payment volume by product type, including top-ups. Not recognized revenue.',
    },
    'Gateway performance': {
        'sql':"SELECT COALESCE(gateway,'Unknown') gateway,COUNT(*) eligible_success_or_failed_rows,SUM(status='success') successful,ROUND(100*SUM(status='success')/NULLIF(COUNT(*),0),1) success_share_pct FROM payments WHERE status IN ('success','failed') GROUP BY gateway ORDER BY eligible_success_or_failed_rows DESC",
        'description':'Only success and failed records are included; excludes expired/canceled. This is a status share, not a verified gateway authorization SLA.',
    },
    'Successful payment volume by day': {
        'sql':"SELECT DATE(DATE_ADD(processed_at, INTERVAL 210 MINUTE)) tehran_settlement_day,COUNT(*) payments,SUM(amount) payment_volume_toman_not_revenue FROM payments WHERE status='success' AND processed_at IS NOT NULL GROUP BY tehran_settlement_day ORDER BY tehran_settlement_day",
        'description':'Successful settled rows only. Rows with null processed_at are separately counted by Payment and wallet KPIs; includes top-ups.',
    },
    'Wallet transaction types': {'sql':'SELECT type wallet_type,COUNT(*) ledger_rows,SUM(amount) signed_ledger_amount_toman FROM wallet_transactions GROUP BY type ORDER BY ledger_rows DESC','description':'Signed wallet ledger amounts in Toman; deposits/fees are not automatically gateway cash or recognized revenue.'},
    'Escrow transaction types': {'sql':'SELECT type escrow_movement,COUNT(*) ledger_rows,SUM(amount) movement_amount_toman FROM escrow_transactions GROUP BY type ORDER BY ledger_rows DESC','description':'Escrow movements, not revenue or a reconciled current held balance.'},
    'Subscriptions, promotions and bumps': {'name':'Unreconciled order and promotion amounts','description':'Source-row amount_paid totals are not additive with gateway payments and are not recognized revenue without settlement links.'},
    'AI and ISO matching KPIs': {'name':'AI moderation and ISO match totals','description':'listing_ai_reviews and ai_confidence are moderation data. ISO matches are a separate matching subsystem; no AI price valuation is claimed.'},
    'AI decisions': {'name':'AI moderation decisions','description':'approve/reject/escalate are listing moderation outcomes, not pricing recommendations.'},
    'AI confidence distribution': {'name':'AI moderation confidence distribution','description':'Moderation confidence, not AI pricing confidence.'},
    'AI reviews by category': {'name':'AI moderation reviews by category','description':'Category distribution of moderation reviews, not valuation usage.'},
    'AI reviews by day': {'name':'AI moderation reviews by day','sql':'SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) tehran_day,COUNT(*) moderation_reviews FROM listing_ai_reviews GROUP BY tehran_day ORDER BY tehran_day','description':'Listing AI moderation reviews by Tehran day, not pricing model usage.'},
    'Conversations linked to offers': {
        'name':'Conversations preceding an offer by a participant',
        'sql':"""SELECT COUNT(DISTINCT c.id) conversations_preceding_offer_same_listing_and_people
          FROM user_conversations c JOIN listings l ON l.id=c.listing_id
          JOIN trade_offers o ON o.listing_id=c.listing_id
          WHERE l.user_id IN (c.user_a_id,c.user_b_id)
            AND o.from_user_id IN (c.user_a_id,c.user_b_id)
            AND o.from_user_id<>l.user_id AND o.created_at>=c.created_at""",
        'description':'Temporal association with same listing and both relevant people. No causal claim; direct conversation_id on offer is absent.',
    },
    'Conversations linked to trades': {
        'name':'Conversations preceding an offer-linked trade',
        'sql':"""SELECT COUNT(DISTINCT c.id) conversations_preceding_offer_linked_trade
          FROM user_conversations c JOIN listings l ON l.id=c.listing_id
          JOIN trade_offers o ON o.listing_id=c.listing_id
          JOIN trades t ON t.offer_id=o.id
          WHERE l.user_id IN (c.user_a_id,c.user_b_id)
            AND o.from_user_id IN (c.user_a_id,c.user_b_id)
            AND o.from_user_id<>l.user_id AND o.created_at>=c.created_at AND t.created_at>=o.created_at""",
        'description':'Ordered same-listing, same-people, offer-linked association. Direct causal conversation_id is absent.',
    },
    'Category performance': {'description':'Listing-side category counts, views, offers and completed trades. Offer-to-completed ratio uses all offers; it is not person-level conversion.'},
    'Completed trades by listing city': {'name':'Completed trades by listing A city','description':'Attributes only listing A city; barter can involve two cities. Free-text cities are not canonical location IDs.'},
    'Recommendation impressions by Tehran day': {'name':'Recommendation renders by Tehran day'},
}

def q(name, sql, display='table', description=''):
    return {'name':name,'sql':sql.strip(),'display':display,'description':description or None}

EXTRA_DASHBOARDS = [
    ('Swaapin — AI Pricing & Valuations', 'Only observed valuation events. Browser-completed results are client-reported; authoritative price and model-version reports remain unavailable.', [
        q('AI pricing event coverage', "SELECT event_type,COUNT(*) observed_events,COUNT(DISTINCT user_id) identified_users,MIN(created_at) first_observed_utc FROM user_events WHERE event_type IN ('valuation_requested','valuation_completed','valuation_accepted','valuation_request') GROUP BY event_type ORDER BY event_type", description='Events are distinct from listing moderation. Completed results are client-reported, not independently verified AI valuations.'),
        q('Client-reported valuation request to result', """SELECT COUNT(*) prepared_requests,
          SUM(EXISTS(SELECT 1 FROM user_events c WHERE c.user_id=r.user_id
            AND c.event_type='valuation_completed' AND c.created_at>=r.created_at
            AND JSON_UNQUOTE(JSON_EXTRACT(c.meta_json,'$.valuation_request_id'))=
                JSON_UNQUOTE(JSON_EXTRACT(r.meta_json,'$.valuation_request_id')))) logged_client_results
          FROM user_events r WHERE r.event_type='valuation_requested' AND r.user_id IS NOT NULL
            AND JSON_UNQUOTE(JSON_EXTRACT(r.meta_json,'$.valuation_request_id')) REGEXP '^[a-f0-9]{32}$'""",
          description='Future-only authenticated request-to-client-report linkage by opaque session token. No model verification, user acceptance, or authoritative price claim.'),
        q('AI pricing data availability', "SELECT 'UNAVAILABLE' status,'No persisted authoritative AI price, user price, model version, or price range' reason,CAST(NULL AS DECIMAL(20,2)) ai_price_toman", description='Explicit unavailable state; zero would falsely imply no valuations occurred.'),
    ]),
    ('Swaapin — AI Matching & Recommendations', 'ISO matches and recommendations are separate systems. Historical clicked flags include unattributed listing engagement; reliable viewport impression and click observations begin only after instrumentation release.', [
        q('Recommendations by surface', "SELECT surface,COUNT(*) logged_render_rows FROM recommendation_log GROUP BY surface ORDER BY logged_render_rows DESC", description='Server-rendered rows only, not verified viewport impressions. Historical clicked flags are excluded because they included generic listing engagement.'),
        q('Recommendation impressions by Tehran day', "SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) tehran_day,COUNT(*) logged_render_rows FROM recommendation_log GROUP BY tehran_day ORDER BY tehran_day", 'line', description='Server-rendered rows by Tehran day, not verified viewport impressions. Historical clicked flags are excluded.'),
        q('Observed recommendation impression to click', """WITH impressions AS (
            SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.recommendation_log_id')) AS UNSIGNED) recommendation_log_id,
              user_id,object_id listing_id,MIN(created_at) first_seen
            FROM user_events
            WHERE event_type='recommendation_impression' AND object_type='listing' AND user_id IS NOT NULL
              AND JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.recommendation_log_id')) REGEXP '^[1-9][0-9]*$'
            GROUP BY recommendation_log_id,user_id,listing_id
          ), clicks AS (
            SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.recommendation_log_id')) AS UNSIGNED) recommendation_log_id,
              user_id,object_id listing_id,MIN(created_at) first_click
            FROM user_events
            WHERE event_type='recommendation_click' AND object_type='listing' AND user_id IS NOT NULL
              AND JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.recommendation_log_id')) REGEXP '^[1-9][0-9]*$'
            GROUP BY recommendation_log_id,user_id,listing_id
          )
          SELECT rl.surface,COUNT(*) logged_render_rows,
            SUM(i.recommendation_log_id IS NOT NULL) observed_viewport_rows,
            SUM(i.recommendation_log_id IS NOT NULL AND c.first_click>=i.first_seen) attributed_click_rows,
            ROUND(100*SUM(i.recommendation_log_id IS NOT NULL AND c.first_click>=i.first_seen)
              /NULLIF(SUM(i.recommendation_log_id IS NOT NULL),0),1) observed_impression_to_click_pct
          FROM recommendation_log rl
          LEFT JOIN impressions i ON i.recommendation_log_id=rl.id AND i.user_id=rl.user_id AND i.listing_id=rl.listing_id
          LEFT JOIN clicks c ON c.recommendation_log_id=rl.id AND c.user_id=rl.user_id AND c.listing_id=rl.listing_id
          GROUP BY rl.surface ORDER BY logged_render_rows DESC""",
          description='Forward-only: real 50% viewport impression, then navigation click on the same server-issued recommendation row and user. NULL CTR when no eligible impressions. Historical clicked flags are excluded.'),
        q('ISO match score and status', "SELECT status,COUNT(*) matches,ROUND(AVG(score),2) avg_score,ROUND(AVG(distance_km),2) avg_distance_km FROM iso_matches GROUP BY status", description='No observed shown/clicked/offer-created identity on ISO matches.'),
        q('Attributed suggestion exposure to offer', """SELECT COUNT(*) identified_impressions,
          SUM(click_id IS NOT NULL) clicked_impressions,
          SUM(offer_id IS NOT NULL) offer_attributed_impressions,
          ROUND(100*SUM(click_id IS NOT NULL)/NULLIF(COUNT(*),0),1) click_share_pct,
          ROUND(100*SUM(offer_id IS NOT NULL)/NULLIF(COUNT(*),0),1) offer_share_pct
          FROM (SELECT i.id,
            (SELECT MIN(c.id) FROM user_events c WHERE c.user_id=i.user_id
             AND c.event_type='match_click' AND c.object_type='listing' AND c.object_id=i.object_id
             AND JSON_UNQUOTE(JSON_EXTRACT(c.meta_json,'$.source_listing_id'))=JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.source_listing_id'))
             AND JSON_UNQUOTE(JSON_EXTRACT(c.meta_json,'$.exposure_id'))=JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.exposure_id'))
             AND c.created_at>=i.created_at) click_id,
            (SELECT MIN(e.id) FROM user_events e JOIN trade_offers o ON o.id=e.object_id
             WHERE e.user_id=i.user_id AND e.event_type='offer_create' AND e.object_type='offer'
             AND o.listing_id=i.object_id
             AND o.offer_listing_id=CAST(JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.source_listing_id')) AS UNSIGNED)
             AND JSON_UNQUOTE(JSON_EXTRACT(e.meta_json,'$.exposure_id'))=JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.exposure_id'))
             AND e.created_at>=i.created_at) offer_id
          FROM user_events i WHERE i.event_type='match_impression' AND i.user_id IS NOT NULL
            AND JSON_UNQUOTE(JSON_EXTRACT(i.meta_json,'$.exposure_id')) REGEXP '^[a-f0-9]{32}$') s""",
          description='Future-only, identified listing-suggestion exposures. Client-reported impression and click share an opaque token with a server-validated offer on the same listing pair. No historical or ISO match attribution; zero rows means no observed eligible exposures.'),
    ]),
    ('Swaapin — Search & Demand', 'Actual search events and future-only viewport result observations. Raw search terms are withheld; impression-to-click uses an opaque search request and session identity.', [
        q('Search events by Tehran day', """SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) tehran_day,
          COUNT(*) searches,
          COUNT(DISTINCT user_id) identified_searchers,
          SUM(JSON_EXTRACT(meta_json,'$.result_count') IS NOT NULL) server_counted_searches,
          SUM(JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.result_count'))='0') zero_result_searches,
          ROUND(100*SUM(JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.result_count'))='0')
            / NULLIF(SUM(JSON_EXTRACT(meta_json,'$.result_count') IS NOT NULL),0),1) observed_zero_result_pct
          FROM user_events WHERE event_type='search'
          GROUP BY tehran_day ORDER BY tehran_day""", 'table',
          'Zero-result share uses only forward-looking server-counted searches. Historical browser searches lack a trustworthy result count and are excluded from this denominator.'),
        q('Search events by category', "SELECT COALESCE(c.name,'Unmapped') category,COUNT(*) searches FROM user_events e LEFT JOIN categories c ON c.id=e.category_id WHERE e.event_type='search' GROUP BY c.id,c.name ORDER BY searches DESC", 'bar'),
        q('Search instrumentation gaps', "SELECT COUNT(*) total_search_events,SUM(event_type='search_result_click') result_click_events,SUM(event_type='search' AND object_id IS NULL) searches_without_result_identity FROM user_events WHERE event_type IN ('search','search_result_click')", description='Zero-result and search-to-offer require result IDs and attribution not yet available.'),
    ]),
    ('Swaapin — Acquisition & Retention', 'First observed session touch uses valid UTM or a coarse external referrer channel. Missing referrer is Unattributed, not proven Direct. Prior acquisition cannot be reconstructed.', [
        q('New versus pre-existing registered users', NEW_EXISTING_USERS_SQL,
          description='Registration age is split at the start of the 30th Tehran calendar day including today. Activity requires an identified meaningful product event in the same window. Registration totals are historical; activity coverage begins with instrumentation.'),
        q('Identified event activity rolling windows', f"SELECT COUNT(DISTINCT CASE WHEN created_at>={TEHRAN_TODAY_START_UTC} THEN user_id END) dau_meaningful_tehran_today,COUNT(DISTINCT CASE WHEN created_at>={TEHRAN_TODAY_START_UTC}-INTERVAL 6 DAY THEN user_id END) wau_meaningful_tehran_7_calendar_days,COUNT(DISTINCT CASE WHEN created_at>={TEHRAN_TODAY_START_UTC}-INTERVAL 29 DAY THEN user_id END) mau_meaningful_tehran_30_calendar_days FROM user_events WHERE user_id IS NOT NULL AND event_type IN ({MEANINGFUL_ACTIVITY_SQL})", description='Identified users with a product action (search, listing interaction, offer, chat or trade). Passive page views, impressions and login are excluded. DAU is current partial Tehran day; WAU/MAU include today and preceding 6/29 Tehran calendar days. Coverage begins with event instrumentation.'),
        q('Recorded acquisition source', "SELECT COALESCE(acquisition_source,'Unattributed') source,COUNT(DISTINCT CASE WHEN event_type='signup' THEN user_id END) signups,COUNT(DISTINCT CASE WHEN event_type='listing_create' THEN user_id END) listing_creators FROM user_events WHERE event_type IN ('signup','listing_create') GROUP BY acquisition_source ORDER BY signups DESC", description='Observed first session touch from valid UTM or coarse external referrer. Missing referrer is unattributed, not proven Direct. Future-only; no historical source backfill.'),
        q('Signup cohort availability', "SELECT DATE(DATE_ADD(created_at, INTERVAL 210 MINUTE)) tehran_signup_day,COUNT(DISTINCT user_id) signups FROM user_events WHERE event_type='signup' AND user_id IS NOT NULL GROUP BY tehran_signup_day ORDER BY tehran_signup_day", 'line', 'Only instrumented signup events, not a historical backfill.'),
        q('Matured signup cohort retention', COHORT_RETENTION_SQL,
          description='Observed signup cohorts by Tehran calendar day. D1/D7/D30 require the full target calendar day to have elapsed; only meaningful identified product actions count as returns. No historical signup backfill. NULL rate when no mature cohort exists.'),
    ]),
    ('Swaapin — Complete Product Funnel', 'Event coverage first; stage conversion stays unavailable until match and offer exposure and identity links are complete.', [
        q('Product funnel event coverage', OVERRIDES['Full product funnel — instrumentation required']['sql'], description=OVERRIDES['Full product funnel — instrumentation required']['description']),
        q('Full funnel availability', "SELECT 'UNAVAILABLE' status,'Match exposure, offer view, anonymous-to-user cohort and ordered attribution are incomplete' blocker,CAST(NULL AS DECIMAL(8,2)) visitor_to_trade_conversion_pct", description='No fabricated conversion. The Executive operational population card remains separate.'),
    ]),
]
