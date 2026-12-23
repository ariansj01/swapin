<?php
declare(strict_types=1);

// Pure contract test: no application bootstrap and no database connection.
function db_has_table(string $table): bool { return $table === 'user_events'; }

final class DB {
    public static array $inserts = [];
    public static function query(string $sql, array $params = []): void {
        self::$inserts[] = [$sql, $params];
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
$searchClick = behavior_normalize_event(['event_type' => 'search_result_click', 'object_type' => 'listing', 'object_id' => 42, 'keywords' => 'private-phone'], 5, '');
check($searchClick !== null && $searchClick['object_id'] === 42 && $searchClick['keywords'] === null, 'search click observation excludes raw query');
$clientRow = behavior_normalize_event(['event_type' => 'view_page', 'value' => 999, 'object_type' => 'private-phone'], 5, '');
check($clientRow['event_value'] === null && $clientRow['object_type'] === null, 'browser cannot assert value or private object type');
check($row['acquisition_source'] === 'campaign_a', 'browser cannot forge acquisition source');
check($row['device_category'] === 'mobile', 'device category derived from user agent');
check($row['dedupe_key'] === hash('sha256', 'offer-42'), 'valid dedupe key retained');
check(!str_contains((string)$row['meta_json'], 'private-') && str_contains((string)$row['meta_json'], 'listing_id'), 'PII and messages excluded from event metadata');
check($row['keywords'] === null, 'free-text search data excluded from events');
check(abs(strtotime($row['created_at'] . ' UTC') - $before) <= 2, 'event timestamp is UTC');

behavior_record_business_event('signup', 5, 'user', 5);
check(count(DB::$inserts) === 1 && str_contains(DB::$inserts[0][0], 'ON DUPLICATE KEY UPDATE'), 'business event uses unique-key dedupe insert');
