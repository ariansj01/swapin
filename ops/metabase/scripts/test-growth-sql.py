#!/usr/bin/env python3
"""Read-only SQL acceptance using synthetic CTEs and aggregate Production checks."""

from analytics_questions import (
    COHORT_RETENTION_SQL, EXTRA_DASHBOARDS, GROWTH_CARD, OVERRIDES,
)
from metabase_api import MetabaseAPI

api = MetabaseAPI()


def rows(sql):
    result = api.post('/api/dataset', {
        'database': 2, 'type': 'native', 'native': {'query': sql},
    })
    if result.get('status') != 'completed' or result.get('error'):
        raise AssertionError('SQL query did not complete')
    return result['data']['rows']


growth_fixture = """WITH users AS (
  SELECT UTC_TIMESTAMP()-INTERVAL 3 DAY created_at
  UNION ALL SELECT UTC_TIMESTAMP()-INTERVAL 10 DAY
  UNION ALL SELECT UTC_TIMESTAMP()-INTERVAL 20 DAY
  UNION ALL SELECT UTC_TIMESTAMP()-INTERVAL 40 DAY
) """ + GROWTH_CARD['sql']
growth = rows(growth_fixture)
assert len(growth) == 1 and growth[0] == [1, 1, 0.0, 3, 1, 200.0], growth
zero_base = rows('WITH users AS (SELECT UTC_TIMESTAMP() created_at) ' + GROWTH_CARD['sql'])
assert zero_base == [[1, 0, None, 1, 0, None]], zero_base
assert len(rows(GROWTH_CARD['sql'])[0]) == 6
print('GROWTH_PERIOD_FIXTURE=PASS')

activity_sql = next(item['sql'] for name, _, cards in EXTRA_DASHBOARDS
                    for item in cards if item['name'] == 'Identified event activity rolling windows')
activity_fixture = """WITH user_events AS (
  SELECT 1 id,1 user_id,'view_page' event_type,UTC_TIMESTAMP() created_at
  UNION ALL SELECT 2,2,'search',UTC_TIMESTAMP()
  UNION ALL SELECT 3,2,'search',UTC_TIMESTAMP()
  UNION ALL SELECT 4,3,'listing_create',UTC_TIMESTAMP()
) """ + activity_sql
assert rows(activity_fixture) == [[2, 2, 2]]
actual_activity = rows(activity_sql)
assert len(actual_activity) == 1 and 0 <= actual_activity[0][0] <= actual_activity[0][1] <= actual_activity[0][2]
print('MEANINGFUL_ACTIVITY_FIXTURE=PASS')

retention_fixture = """WITH user_events AS (
  SELECT 1 id,101 user_id,'signup' event_type,UTC_TIMESTAMP()-INTERVAL 40 DAY created_at
  UNION ALL SELECT 2,101,'search',UTC_TIMESTAMP()-INTERVAL 39 DAY
  UNION ALL SELECT 3,101,'view_page',UTC_TIMESTAMP()-INTERVAL 33 DAY
  UNION ALL SELECT 4,101,'view_listing',UTC_TIMESTAMP()-INTERVAL 10 DAY
  UNION ALL SELECT 5,102,'signup',UTC_TIMESTAMP()-INTERVAL 1 DAY
) """ + COHORT_RETENTION_SQL
retention = rows(retention_fixture)
assert len(retention) == 1 and retention[0] == [2, 1, 100.0, 1, 0.0, 1, 100.0], retention
actual_retention = rows(COHORT_RETENTION_SQL)
assert len(actual_retention) == 1
if actual_retention[0][0] == 0:
    assert actual_retention[0] == [0, 0, None, 0, None, 0, None]
print('MATURED_COHORT_FIXTURE=PASS')

total_users = int(rows('SELECT COUNT(*) FROM users')[0][0])
for name in ('User growth by day', 'New users by week', 'New users by month'):
    grouped = rows(OVERRIDES[name]['sql'])
    assert sum(int(row[1]) for row in grouped) == total_users, name
print('TEHRAN_GROWTH_GROUPING=PASS')
