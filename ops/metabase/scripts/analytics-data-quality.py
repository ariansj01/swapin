#!/usr/bin/env python3
"""Read-only aggregate checks for the live event contract; never emits user rows."""

import sys

sys.path.insert(0, '/opt/swaapin-metabase/scripts')
from metabase_api import MetabaseAPI

api = MetabaseAPI()
source_database_id = 2  # swapin, through metabase_ro
source_database = api.get(f'/api/database/{source_database_id}')
if source_database.get('name') != 'Swaapin Production (read-only)' or source_database.get('engine') != 'mysql':
    raise SystemExit('Expected Swaapin read-only source database is not configured at database ID 2')

checks = {
    'duplicate_dedupe_keys': """
        SELECT COUNT(*) FROM (
          SELECT dedupe_key FROM user_events WHERE dedupe_key IS NOT NULL
          GROUP BY dedupe_key HAVING COUNT(*) > 1
        ) duplicates
    """,
    'unsupported_event_version': "SELECT COUNT(*) FROM user_events WHERE event_version <> 1 OR event_version IS NULL",
    'missing_event_type': "SELECT COUNT(*) FROM user_events WHERE event_type IS NULL OR event_type = ''",
    'future_utc_timestamps': "SELECT COUNT(*) FROM user_events WHERE created_at > UTC_TIMESTAMP() + INTERVAL 5 MINUTE",
    'missing_business_identity': """
        SELECT COUNT(*) FROM user_events
        WHERE event_type IN ('signup','login','listing_create','listing_edit',
          'offer_create','offer_accept','offer_reject','chat_start',
          'agreement_reached','transaction_start','transaction_complete','transaction_cancel')
          AND (user_id IS NULL OR object_id IS NULL OR object_id <= 0)
    """,
    'new_free_text_keywords': """
        SELECT COUNT(*) FROM user_events
        WHERE keywords IS NOT NULL AND created_at >= '2026-12-22 20:24:00'
    """,
    'untrusted_observation_value': """
        SELECT COUNT(*) FROM user_events
        WHERE event_type IN ('view_page','view_listing','view_category','click_listing',
          'search','search_result_impression','search_result_click',
          'filter_apply','save_listing','unsave_listing')
          AND event_value IS NOT NULL
    """,
    'invalid_device_category': """
        SELECT COUNT(*) FROM user_events
        WHERE device_category IS NOT NULL
          AND device_category NOT IN ('desktop','mobile','tablet','unknown')
    """,
    'private_metadata_key': """
        SELECT COUNT(*) FROM user_events
        WHERE meta_json IS NOT NULL AND
          JSON_KEYS(meta_json) REGEXP 'password|token|phone|email|national|bank|otp|message|prompt|url'
    """,
}

failures = []
legacy_sql = """
    SELECT COUNT(*) FROM user_events
    WHERE keywords IS NOT NULL AND created_at < '2026-12-22 20:24:00'
"""
legacy = api.post('/api/dataset', {
    'database': source_database_id,
    'type': 'native',
    'native': {'query': legacy_sql},
})
if legacy.get('status') != 'completed':
    print('legacy_free_text_keywords=QUERY_ERROR')
    raise SystemExit(1)
legacy_count = int((legacy.get('data') or {}).get('rows', [[0]])[0][0] or 0)
print(f'legacy_free_text_keywords={legacy_count} (retained; privacy review required)')
for name, sql in checks.items():
    try:
        result = api.post('/api/dataset', {
            'database': source_database_id,
            'type': 'native',
            'native': {'query': sql},
        })
        if result.get('status') != 'completed':
            raise RuntimeError('query did not complete')
        rows = (result.get('data') or {}).get('rows') or []
        if len(rows) != 1 or len(rows[0]) != 1:
            raise RuntimeError('unexpected aggregate shape')
        count = int(rows[0][0] or 0)
        if count < 0:
            raise RuntimeError('negative count')
        print(f'{name}={count}')
        if count:
            failures.append(name)
    except Exception:
        print(f'{name}=QUERY_ERROR')
        failures.append(name)

print(f'CHECKS={len(checks)} FAILURES={len(failures)}')
if failures:
    raise SystemExit(1)
