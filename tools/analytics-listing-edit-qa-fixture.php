<?php
/** Synthetic HTTP fixture for the isolated listing edit flow; never run on Production. */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/geo.php';
require_once __DIR__ . '/../includes/i18n.php';

$isolated = PHP_SAPI === 'cli' && DB_NAME === 'swapin_release_qa'
    && DB_HOST === '127.0.0.1;port=3307'
    && (string)DB::pdo()->query('SELECT DATABASE()')->fetchColumn() === 'swapin_release_qa'
    && (string)DB::pdo()->query('SELECT @@hostname')->fetchColumn() !== 'srv4721455669';
if (!$isolated) {
    fwrite(STDERR, "Isolated QA database required.\n");
    exit(2);
}

$statePath = '/tmp/swaapin-analytics-qa3/edit-fixture.tsv';
if ($argc === 2 && $argv[1] === 'prepare') {
    $city = 'تهران';
    $neighborhoods = iran_city_neighborhood_names($city);
    $neighborhood = $neighborhoods[0] ?? 'مرکز شهر';
    swaapin_ensure_category_tree();
    $cat = (int)(DB::fetch('SELECT id FROM categories WHERE is_active=1 AND parent_id IS NOT NULL ORDER BY id LIMIT 1')['id'] ?? 0);
    if ($cat <= 0) {
        throw new RuntimeException('No approved QA category');
    }
    $user = (int)DB::insert('users', db_filter_row('users', [
        'name' => 'Isolated QA', 'email' => bin2hex(random_bytes(8)) . '@example.test',
        'phone' => '+989' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
        'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),
        'role' => 'user', 'seller_type' => 'personal', 'city' => $city, 'is_active' => 1,
    ]));
    $listing = (int)DB::insert('listings', db_filter_row('listings', [
        'user_id' => $user, 'category_id' => $cat,
        'title' => 'Initial QA listing', 'description' => 'Synthetic item for isolated listing edit acceptance.',
        'condition' => 'good', 'city' => $city, 'estimated_value' => 100000,
        'want_in_return' => 'Another synthetic item', 'want_type' => 'item',
        'status' => 'active', 'review_status' => 'approved',
        'listing_mode' => 'swap', 'deal_type' => 'swap',
        'latitude' => 35.6892, 'longitude' => 51.3890, 'neighborhood' => $neighborhood,
    ]));
    $_SESSION['user_id'] = $user;
    $sid = session_id();
    $csrf = csrf_token();
    session_write_close();
    file_put_contents($statePath, implode("\t", [$listing, $cat, $user, $sid, $csrf, $neighborhood]) . "\n");
    chmod($statePath, 0600);
    echo "PASS isolated fixture created\n";
    exit;
}

if ($argc === 2 && $argv[1] === 'assert') {
    $parts = explode("\t", trim((string)file_get_contents($statePath)));
    $listing = (int)($parts[0] ?? 0);
    $user = (int)($parts[2] ?? 0);
    $item = DB::fetch('SELECT title,category_id FROM listings WHERE id=? AND user_id=?', [$listing, $user]);
    $events = DB::fetch("SELECT COUNT(*) n,MAX(created_at) at_time FROM user_events
                         WHERE event_type='listing_edit' AND user_id=? AND object_type='listing' AND object_id=?",
                        [$user, $listing]);
    $noPrivate = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='listing_edit' AND user_id=?
                            AND (keywords IS NOT NULL OR event_value IS NOT NULL OR meta_json IS NOT NULL)", [$user]);
    $ok = ($item['title'] ?? '') === 'Edited QA listing'
        && (int)($events['n'] ?? 0) === 1
        && (int)($noPrivate['n'] ?? 0) === 0
        && abs(strtotime((string)($events['at_time'] ?? '') . ' UTC') - time()) < 120;
    echo ($ok ? 'PASS' : 'FAIL') . " successful HTTP listing edit emits one UTC, PII-free event\n";
    exit($ok ? 0 : 1);
}

if ($argc === 2 && $argv[1] === 'prepare-search') {
    $searchStatePath = '/tmp/swaapin-analytics-qa3/search-fixture-id';
    $parts = explode("\t", trim((string)file_get_contents($statePath)));
    $cat = (int)($parts[1] ?? 0);
    $user = (int)($parts[2] ?? 0);
    if ($cat <= 0 || $user <= 0) {
        throw new RuntimeException('Listing fixture required before search fixture');
    }
    if (!is_file($searchStatePath)) {
        $searchListing = (int)DB::insert('listings', db_filter_row('listings', [
        'user_id' => $user, 'category_id' => $cat,
        'title' => 'Search QA listing', 'description' => 'Synthetic item for isolated search acceptance.',
        'condition' => 'good', 'city' => 'تهران', 'estimated_value' => 100000,
        'want_in_return' => 'Another synthetic item', 'want_type' => 'item',
        'status' => 'active', 'review_status' => 'approved',
        'listing_mode' => 'swap', 'deal_type' => 'swap',
        'latitude' => 35.6892, 'longitude' => 51.3890,
        ]));
        file_put_contents($searchStatePath, $searchListing . "\n");
        chmod($searchStatePath, 0600);
    }
    $_SESSION['user_id'] = $user;
    unset($_SESSION['acquisition_source'], $_SESSION['acquisition_medium'],
        $_SESSION['acquisition_campaign'], $_SESSION['acquisition_first_touch_v1']);
    session_regenerate_id(true);
    $searchSession = session_id();
    $searchCsrf = csrf_token();
    session_write_close();
    $searchSessionPath = '/tmp/swaapin-analytics-qa3/search-session.tsv';
    file_put_contents($searchSessionPath, $searchSession . "\t" . $searchCsrf . "\n");
    chmod($searchSessionPath, 0600);
    $guestAnon = bin2hex(random_bytes(16));
    $guestEventId = (int)DB::insert('user_events', [
        'anon_id' => $guestAnon, 'event_type' => 'view_page', 'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $guestPath = '/tmp/swaapin-analytics-qa3/guest-identity.tsv';
    file_put_contents($guestPath, $guestAnon . "\t" . $guestEventId . "\n");
    chmod($guestPath, 0600);
    echo "PASS isolated public search fixture and fresh first-touch session created\n";
    exit;
}

if ($argc === 2 && $argv[1] === 'assert-search') {
    $parts = explode("\t", trim((string)file_get_contents($statePath)));
    $listing = (int)trim((string)file_get_contents('/tmp/swaapin-analytics-qa3/search-fixture-id'));
    $user = (int)($parts[2] ?? 0);
    $searchSessionParts = explode("\t", trim((string)file_get_contents('/tmp/swaapin-analytics-qa3/search-session.tsv')));
    $sid = (string)($searchSessionParts[0] ?? '');
    $requestId = trim((string)file_get_contents('/tmp/swaapin-analytics-qa3/search-request-id'));
    $stats = DB::fetch("SELECT COUNT(*) events,COUNT(DISTINCT dedupe_key) unique_keys,
        SUM(keywords IS NOT NULL OR event_value IS NOT NULL) private_values,
        SUM(user_id <> ?) wrong_user,
        SUM(session_key <> ?) wrong_session,
        SUM(acquisition_source='google' AND acquisition_medium='organic') organic_events,
        MAX(created_at) latest_utc
        FROM user_events WHERE JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.search_request_id'))=?",
        [$user, hash('sha256', $sid), $requestId]);
    $byType = DB::fetchAll("SELECT event_type,COUNT(*) n FROM user_events
        WHERE JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.search_request_id'))=? GROUP BY event_type",
        [$requestId]);
    $types = [];
    foreach ($byType as $row) {
        $types[$row['event_type']] = (int)$row['n'];
    }
    $forged = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='offer_create' AND user_id=?", [$user]);
    $zeroRequestId = trim((string)file_get_contents('/tmp/swaapin-analytics-qa3/search-zero-request-id'));
    $zeroSearch = DB::fetch("SELECT COUNT(*) n FROM user_events
        WHERE event_type='search' AND JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.search_request_id'))=?
          AND JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.result_count'))='0'", [$zeroRequestId]);
    $positiveSearch = DB::fetch("SELECT COUNT(*) n FROM user_events
        WHERE event_type='search' AND JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.search_request_id'))=?
          AND JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.result_count'))='1'", [$requestId]);
    $guestParts = explode("\t", trim((string)file_get_contents('/tmp/swaapin-analytics-qa3/guest-identity.tsv')));
    $guestEvent = DB::fetch('SELECT user_id FROM user_events WHERE id=? AND anon_id=?',
        [(int)($guestParts[1] ?? 0), (string)($guestParts[0] ?? '')]);
    $ok = (int)($stats['events'] ?? 0) === 3
        && (int)($stats['unique_keys'] ?? 0) === 3
        && (int)($stats['private_values'] ?? 0) === 0
        && (int)($stats['wrong_user'] ?? 0) === 0
        && (int)($stats['wrong_session'] ?? 0) === 0
        && (int)($stats['organic_events'] ?? 0) === 3
        && (int)($forged['n'] ?? 0) === 0
        && (int)($zeroSearch['n'] ?? 0) === 1
        && (int)($positiveSearch['n'] ?? 0) === 1
        && $guestEvent !== null && $guestEvent['user_id'] === null
        && ($types['search'] ?? 0) === 1
        && ($types['search_result_impression'] ?? 0) === 1
        && ($types['search_result_click'] ?? 0) === 1
        && abs(strtotime((string)($stats['latest_utc'] ?? '') . ' UTC') - time()) < 120;
    echo ($ok ? 'PASS' : 'FAIL') . " isolated HTTP search attribution, dedupe, privacy and cross-user identity\n";
    exit($ok ? 0 : 1);
}

fwrite(STDERR, "Use prepare or assert.\n");
exit(2);
