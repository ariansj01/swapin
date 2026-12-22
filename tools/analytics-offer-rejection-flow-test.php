<?php
/** Real store-offer rejection on a schema-only, loopback-only QA database. */
$_SERVER['HTTP_USER_AGENT'] = 'SwaapinIsolatedQA/1.0';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/store_swap_offers.php';

$isolated = PHP_SAPI === 'cli' && DB_NAME === 'swapin_release_qa'
    && DB_HOST === '127.0.0.1;port=3307'
    && (string)DB::pdo()->query('SELECT DATABASE()')->fetchColumn() === 'swapin_release_qa'
    && (string)DB::pdo()->query('SELECT @@hostname')->fetchColumn() !== 'srv4721455669';
if (!$isolated) {
    fwrite(STDERR, "This test requires the isolated QA database.\n");
    exit(2);
}

$pdo = DB::pdo();
$pdo->beginTransaction();
$failed = false;
$check = static function (string $name, bool $ok) use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    $failed = $failed || !$ok;
};
try {
    $cat = (int)DB::insert('categories', db_filter_row('categories', [
        'name' => 'Isolated QA', 'slug' => 'isolated-qa-' . bin2hex(random_bytes(5)), 'is_active' => 1,
    ]));
    $makeUser = static function (string $sellerType): int {
        return (int)DB::insert('users', db_filter_row('users', [
            'name' => 'Isolated QA', 'email' => bin2hex(random_bytes(8)) . '@example.test',
            'phone' => '+989' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),
            'role' => 'user', 'seller_type' => $sellerType, 'city' => 'تهران', 'is_active' => 1,
            'phone_verified_at' => gmdate('Y-m-d H:i:s'), 'kyc_status' => 'approved', 'kyc_level' => 1,
        ]));
    };
    $store = $makeUser('store');
    $sender = $makeUser('personal');
    $other = $makeUser('personal');
    $makeListing = static function (int $owner) use ($cat): int {
        return (int)DB::insert('listings', db_filter_row('listings', [
            'user_id' => $owner, 'category_id' => $cat,
            'title' => 'Isolated QA listing', 'description' => 'Synthetic item in a rolled-back QA transaction.',
            'condition' => 'good', 'city' => 'تهران', 'estimated_value' => 100000,
            'want_in_return' => 'Synthetic swap', 'status' => 'active',
            'review_status' => 'approved', 'listing_mode' => 'swap', 'deal_type' => 'swap',
        ]));
    };
    $target = $makeListing($store);
    $source = $makeListing($sender);
    $offerId = (int)DB::insert('trade_offers', db_filter_row('trade_offers', [
        'listing_id' => $target, 'offer_listing_id' => $source,
        'from_user_id' => $sender, 'flow_type' => 'user_to_store',
        'offer_type' => 'swap', 'status' => 'pending', 'offer_credit' => 0,
    ]));
    $denied = store_swap_offer_reject($offerId, ['id' => $other], 'QA denied');
    $check('unrelated user cannot reject offer', isset($denied['error']));
    $before = DB::fetch("SELECT COUNT(*) AS n FROM user_events WHERE event_type='offer_reject' AND object_id=?", [$offerId]);
    $check('denied action emits no event', (int)($before['n'] ?? 0) === 0);

    $result = store_swap_offer_reject($offerId, ['id' => $store], 'QA rejection');
    $offer = DB::fetch('SELECT status FROM trade_offers WHERE id=?', [$offerId]);
    $event = DB::fetch("SELECT COUNT(*) AS n, COUNT(DISTINCT user_id) AS people FROM user_events WHERE event_type='offer_reject' AND object_type='offer' AND object_id=?", [$offerId]);
    $check('successful rejection records one identified event', !empty($result['ok'])
        && ($offer['status'] ?? '') === 'rejected' && (int)($event['n'] ?? 0) === 1
        && (int)($event['people'] ?? 0) === 1);
    $repeat = store_swap_offer_reject($offerId, ['id' => $store], 'QA duplicate');
    $repeatEvent = DB::fetch("SELECT COUNT(*) AS n FROM user_events WHERE event_type='offer_reject' AND object_id=?", [$offerId]);
    $check('duplicate rejection does not duplicate event', isset($repeat['error']) && (int)($repeatEvent['n'] ?? 0) === 1);
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
} finally {
    $pdo->rollBack();
    echo "ROLLBACK complete\n";
}
exit($failed ? 1 : 0);
