#!/usr/bin/env python3
"""Read-only SQL fixtures and Production aggregate reconciliation."""

from analytics_questions import (
    CANONICAL_CITY_ACTIVITY_SQL, CANONICAL_USER_CITY_SQL,
    NEW_EXISTING_USERS_SQL,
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


user_fixture = """WITH users AS (
 SELECT 1 id, UTC_TIMESTAMP()-INTERVAL 2 DAY created_at
 UNION ALL SELECT 2, UTC_TIMESTAMP()-INTERVAL 40 DAY
 UNION ALL SELECT 3, UTC_TIMESTAMP()-INTERVAL 60 DAY
), user_events AS (
 SELECT 1 id, 1 user_id, 'search' event_type, UTC_TIMESTAMP()-INTERVAL 1 HOUR created_at
 UNION ALL SELECT 2, 1, 'search', UTC_TIMESTAMP()-INTERVAL 1 HOUR
 UNION ALL SELECT 3, 2, 'view_page', UTC_TIMESTAMP()-INTERVAL 1 HOUR
 UNION ALL SELECT 4, 3, 'listing_create', UTC_TIMESTAMP()-INTERVAL 1 HOUR
) """ + NEW_EXISTING_USERS_SQL
fixture_users = rows(user_fixture)
assert fixture_users == [[1, 2, 1, 1]], fixture_users
actual_users = rows(NEW_EXISTING_USERS_SQL)[0]
assert actual_users[0] + actual_users[1] == rows('SELECT COUNT(*) FROM users')[0][0]
assert actual_users[2] <= actual_users[0] and actual_users[3] <= actual_users[1]
print('USER_AGE_AND_ACTIVITY=PASS')


geo_fixture = """WITH locations AS (
 SELECT 1 id, 'city' level, 1 is_active, 'Unique' name
 UNION ALL SELECT 2, 'city', 1, 'Duplicate'
 UNION ALL SELECT 3, 'city', 1, 'Duplicate'
), listings AS (
 SELECT 10 id, 100 user_id, 'Unique' city
 UNION ALL SELECT 11, 100, 'Duplicate'
 UNION ALL SELECT 12, 101, ''
), trade_offers AS (
 SELECT 20 id, 10 listing_id
 UNION ALL SELECT 21, 10
), trades AS (
 SELECT 30 id, 10 listing_a_id, 'completed' status
 UNION ALL SELECT 31, 10, 'cancelled'
), """ + CANONICAL_CITY_ACTIVITY_SQL.removeprefix('WITH ')
geo = rows(geo_fixture)
mapped = [r for r in geo if r[0] == 'Mapped unique city']
assert len(mapped) == 1 and mapped[0][1:] == [1, 'Unique', 1, 1, 2, 1], geo
assert sum(int(r[3]) for r in geo) == 3
assert len([r for r in geo if r[0] == 'Unmapped or ambiguous city']) == 1
print('UNIQUE_CITY_AND_DISTINCT_JOIN=PASS')


actual_geo = rows(CANONICAL_CITY_ACTIVITY_SQL)
actual_user_geo = rows(CANONICAL_USER_CITY_SQL)
assert sum(int(r[3]) for r in actual_geo) == rows('SELECT COUNT(*) FROM listings')[0][0]
assert sum(int(r[3]) for r in actual_user_geo) == rows('SELECT COUNT(*) FROM users')[0][0]
assert sum(int(r[5]) for r in actual_geo) == rows(
    'SELECT COUNT(*) FROM trade_offers o JOIN listings l ON l.id=o.listing_id')[0][0]
assert sum(int(r[6]) for r in actual_geo) == rows(
    "SELECT COUNT(*) FROM trades t JOIN listings l ON l.id=t.listing_a_id WHERE t.status='completed'")[0][0]
print('PRODUCTION_CITY_TOTALS=PASS')
