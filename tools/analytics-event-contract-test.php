<?php
declare(strict_types=1);

// Pure contract test: no application bootstrap and no database connection.
function db_has_table(string $table): bool { return $table === 'user_events'; }

final class DB {
    public static array $inserts = [];
    public static function query(string $sql, array $params = []): object {
        self::$inserts[] = [$sql, $params];
        return new class {
            public function rowCount(): int { return 1; }
        };
    }
}

require_once __DIR__ . '/../includes/behavior.php';

function check(bool $ok, string $name): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL {$name}\n");
        exit(1);
    }
    echo "PASS {$name}\n";
}

$_SERVER['HTTP_USER_AGENT'] = 'SwaapinTest/1.0 mobile';
$_SESSION = ['acquisition_source' => 'campaign_a', 'acquisition_medium' => 'paid', 'acquisition_campaign' => 'winter'];
$before = time();
$row = behavior_normalize_event([
    'event_type' => 'offer_create',
    'object_type' => 'offer',
    'object_id' => 42,
    'source' => 'forged_browser_source',
    'keywords' => 'private-phone private-token',
    'dedupe_key' => hash('sha256', 'offer-42'),
    'meta' => [
        'listing_id' => 7,
        'exposure_id' => str_repeat('a', 32),
        'phone' => 'private-phone',
        'token' => 'private-token',
        'message' => 'private-message',
    ],
], 5, '', true);

check($row !== null, 'known event accepted');
check(behavior_normalize_event(['event_type' => 'unknown_event'], 5, '') === null, 'unknown event rejected');
check(behavior_normalize_event(['event_type' => 'offer_create'], 5, '') === null, 'browser cannot forge business event');
check(behavior_normalize_event(['event_type' => 'save_listing', 'object_type' => 'listing', 'object_id' => 42], 5, '') === null
    && behavior_normalize_event(['event_type' => 'unsave_listing', 'object_type' => 'listing', 'object_id' => 42], 5, '') === null,
    'browser cannot forge saved-listing transitions');
$searchClick = behavior_normalize_event(['event_type' => 'search_result_click', 'object_type' => 'listing', 'object_id' => 42, 'keywords' => 'private-phone'], 5, '');
check($searchClick !== null && $searchClick['object_id'] === 42 && $searchClick['keywords'] === null, 'search click observation excludes raw query');
$searchId = str_repeat('b', 32);
$search = behavior_normalize_event(['event_type' => 'search', 'meta' => ['search_request_id' => $searchId, 'query' => 'private-phone']], 5, '');
$verifiedSearch = behavior_normalize_event(['event_type' => 'search', 'meta' => ['search_request_id' => $searchId, 'result_count' => 0]], 5, '', true);
$forgedSearch = behavior_normalize_event(['event_type' => 'search', 'meta' => ['search_request_id' => $searchId, 'result_count' => 0]], 5, '');
$impression = behavior_normalize_event(['event_type' => 'search_result_impression', 'object_type' => 'listing', 'object_id' => 42, 'meta' => ['search_request_id' => $searchId, 'result_position' => 1]], 5, '');
$attributedClick = behavior_normalize_event(['event_type' => 'search_result_click', 'object_type' => 'listing', 'object_id' => 42, 'meta' => ['search_request_id' => $searchId, 'result_position' => 1]], 5, '');
$repeatedClick = behavior_normalize_event(['event_type' => 'search_result_click', 'object_type' => 'listing', 'object_id' => 42, 'meta' => ['search_request_id' => $searchId]], 5, '');
check($search !== null && $impression !== null && $attributedClick !== null, 'search journey observational events accepted');
check($search['meta_json'] === '{"search_request_id":"' . $searchId . '"}' && $search['keywords'] === null, 'opaque search identity excludes query text');
check(str_contains((string)$verifiedSearch['meta_json'], '"result_count":0'), 'server search retains actual zero-result count');
check(!str_contains((string)$forgedSearch['meta_json'], 'result_count'), 'browser cannot forge zero-result count');
check($impression['dedupe_key'] !== $attributedClick['dedupe_key'] && $attributedClick['dedupe_key'] === $repeatedClick['dedupe_key'], 'server derives per-request impression and click dedupe');
check(str_contains((string)$impression['meta_json'], '"result_position":1'), 'page-local search position retained');
check(!str_contains((string)behavior_normalize_event(['event_type' => 'search_result_click', 'meta' => ['result_position' => 101]], 5, '')['meta_json'], 'result_position'), 'out-of-range search position rejected');
$clientRow = behavior_normalize_event(['event_type' => 'view_page', 'value' => 999, 'object_type' => 'private-phone'], 5, '');
check($clientRow['event_value'] === null && $clientRow['object_type'] === null, 'browser cannot assert value or private object type');
$_SESSION['user_id'] = 5;
$authenticatedRow = behavior_normalize_event(['event_type' => 'view_page', 'source' => 'forged_browser_source'], 5, '');
check($authenticatedRow['acquisition_source'] === 'campaign_a', 'browser cannot forge acquisition source');
unset($_SESSION['user_id']);
check($row['device_category'] === 'mobile', 'device category derived from user agent');
check($row['dedupe_key'] === hash('sha256', 'offer-42'), 'valid dedupe key retained');
check($row['anon_id'] === null && $row['session_key'] === null
    && $row['acquisition_source'] === null, 'identified pre-auth event cannot directly join anonymous history');
check(!str_contains((string)$row['meta_json'], 'private-') && str_contains((string)$row['meta_json'], 'listing_id'), 'PII and messages excluded from event metadata');
check($row['keywords'] === null, 'free-text search data excluded from events');
check(abs(strtotime($row['created_at'] . ' UTC') - $before) <= 2, 'event timestamp is UTC');

check(behavior_link_anon(str_repeat('a', 32), 5) === 0 && DB::$inserts === [],
    'long-lived anonymous cookie cannot rewrite historical user identity');

$oldSessionKey = str_repeat('c', 64);
$proof = behavior_normalize_event([
    'event_type' => 'identity_link_consent', 'object_type' => 'user', 'object_id' => 5,
    'meta' => ['preauth_session_key' => $oldSessionKey, 'consent_version' => 'same_session_v1'],
], 5, str_repeat('d', 32), true);
check($proof !== null && $proof['anon_id'] === null
    && str_contains((string)$proof['meta_json'], $oldSessionKey),
    'server-only consent proof carries one pre-auth session hash without device cookie');
check(behavior_normalize_event([
    'event_type' => 'identity_link_consent',
    'meta' => ['preauth_session_key' => $oldSessionKey, 'consent_version' => 'same_session_v1'],
], 5, '', false) === null, 'browser cannot forge identity consent');

behavior_record_business_event('signup', 5, 'user', 5);
check(count(DB::$inserts) === 1 && str_contains(DB::$inserts[0][0], 'ON DUPLICATE KEY UPDATE'), 'business event uses unique-key dedupe insert');
