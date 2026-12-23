<?php
/** Synthetic saved-listing fixture. Only the disposable QA database is accepted. */
declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../api/v1/_bootstrap.php';

$isolated = PHP_SAPI === 'cli' && DB_NAME === 'swapin_release_qa'
    && DB_HOST === '127.0.0.1;port=3307'
    && (string)DB::pdo()->query('SELECT DATABASE()')->fetchColumn() === 'swapin_release_qa'
    && (string)DB::pdo()->query('SELECT @@hostname')->fetchColumn() !== 'srv4721455669';
if (!$isolated) {
    fwrite(STDERR, "Disposable QA database required.\n");
    exit(2);
}

$path = '/tmp/swaapin-analytics-qa3/save-fixture.tsv';
if (($argv[1] ?? '') === 'prepare') {
    $category = (int)DB::insert('categories', db_filter_row('categories', [
        'name' => 'Isolated Save QA', 'slug' => 'save-qa-' . bin2hex(random_bytes(5)), 'is_active' => 1,
    ]));
    $user = (int)DB::insert('users', db_filter_row('users', [
        'name' => 'Isolated Save QA', 'email' => bin2hex(random_bytes(8)) . '@example.test',
        'phone' => '+989' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
        'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),
        'role' => 'user', 'city' => 'تهران', 'is_active' => 1,
    ]));
    $listing = (int)DB::insert('listings', db_filter_row('listings', [
        'user_id' => $user, 'category_id' => $category,
        'title' => 'Synthetic saved listing', 'description' => 'Disposable QA item.',
        'condition' => 'good', 'city' => 'تهران', 'estimated_value' => 100000,
        'want_in_return' => 'Synthetic swap', 'status' => 'active',
        'review_status' => 'approved', 'listing_mode' => 'swap', 'deal_type' => 'swap',
    ]));
    $_SESSION['user_id'] = $user;
    $sid = session_id();
    $csrf = csrf_token();
    session_write_close();
    $token = api_issue_token($user, 'isolated-qa');
    file_put_contents($path, implode("\t", [$listing, $user, $sid, $csrf, $token]) . "\n");
    chmod($path, 0600);
    echo "PASS isolated saved-listing fixture created\n";
    exit;
}

if (($argv[1] ?? '') === 'assert') {
    [$listing, $user] = array_map('intval', array_slice(explode("\t", trim((string)file_get_contents($path))), 0, 2));
    $saved = DB::fetch('SELECT COUNT(*) n FROM saved_listings WHERE user_id=? AND listing_id=?', [$user, $listing]);
    $events = DB::fetch("SELECT SUM(event_type='save_listing') saves,
        SUM(event_type='unsave_listing') unsaves,
        SUM(keywords IS NOT NULL OR event_value IS NOT NULL OR meta_json IS NOT NULL) private_values,
        SUM(ABS(TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP())) > 120) bad_time
        FROM user_events WHERE user_id=? AND object_type='listing' AND object_id=?
        AND event_type IN ('save_listing','unsave_listing')", [$user, $listing]);
    $ok = (int)($saved['n'] ?? 0) === 1 && (int)($events['saves'] ?? 0) === 3
        && (int)($events['unsaves'] ?? 0) === 2
        && (int)($events['private_values'] ?? 0) === 0 && (int)($events['bad_time'] ?? 0) === 0;
    echo ($ok ? 'PASS' : 'FAIL') . " real save transitions, identity, UTC and privacy\n";
    exit($ok ? 0 : 1);
}

fwrite(STDERR, "Use prepare or assert.\n");
exit(2);
