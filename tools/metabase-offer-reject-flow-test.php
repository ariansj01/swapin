<?php
/** Exercise the real trades.php rejection route on an isolated clone; roll back all rows. */
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 SwaapinStagingAcceptance';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/trades?tab=received';
$_GET['tab'] = 'received';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/v2.php';
require_once __DIR__ . '/../includes/multi_trade.php';

if (PHP_SAPI !== 'cli' || DB_NAME !== 'swapin_release_qa'
    || DB_HOST !== '127.0.0.1;port=3307'
    || (int)DB::pdo()->query('SELECT @@port')->fetchColumn() !== 3307) {
    fwrite(STDERR, "This test requires the isolated release QA database.\n");
    exit(2);
}

multi_trade_ensure_tables();
$pdo = DB::pdo();
$pdo->beginTransaction();
$failed = false;
try {
    $cat = DB::fetch('SELECT id FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1');
    $makeUser = static function (): int {
        return DB::insert('users', db_filter_row('users', [
            'name' => 'Staging Acceptance',
            'email' => 'reject-' . bin2hex(random_bytes(8)) . '@example.test',
            'phone' => '+989' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),
            'role' => 'user', 'city' => 'تهران', 'is_active' => 1,
            'phone_verified_at' => gmdate('Y-m-d H:i:s'),
            'kyc_status' => 'approved', 'kyc_level' => 1,
        ]));
    };
    $sender = $makeUser();
    $owner = $makeUser();
    $makeListing = static function (int $userId) use ($cat): int {
        return DB::insert('listings', db_filter_row('listings', [
        'user_id' => $userId, 'category_id' => (int)$cat['id'],
        'title' => 'Staging rejection acceptance listing',
        'description' => 'Synthetic listing for a rollback test.',
        'condition' => 'good', 'city' => 'تهران', 'estimated_value' => 100000,
        'want_in_return' => 'Synthetic swap', 'status' => 'active',
        'review_status' => 'approved', 'listing_mode' => 'swap', 'deal_type' => 'swap',
        ]));
    };
    $sourceId = $makeListing($sender);
    $listingId = $makeListing($owner);
    listing_swap_feedback_register_displayed($sender, $sourceId,
        [['listing_id' => $listingId]], 'rules');
    $created = listing_swap_offer_create($sender, $listingId, 'Synthetic rejection test');
    $offerId = (int)($created['offer']['id'] ?? 0);
    if ($offerId <= 0) throw new RuntimeException('Offer creation failed');

    $_SESSION['user_id'] = $owner;
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    $_POST = [
        'offer_id' => (string)$offerId, 'action' => 'reject',
        'message' => 'Synthetic staging rejection', '_csrf' => $_SESSION['_csrf'],
    ];
    ob_start();
    try {
        require __DIR__ . '/../trades.php';
    } finally {
        ob_end_clean();
    }

    $offer = DB::fetch('SELECT status FROM trade_offers WHERE id = ?', [$offerId]);
    $event = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE user_id = ? AND event_type = 'offer_reject'
                        AND object_type = 'offer' AND object_id = ?", [$owner, $offerId]);
    $message = DB::fetch('SELECT COUNT(*) n FROM messages WHERE offer_id = ? AND from_user_id = ?', [$offerId, $owner]);
    $ok = $offer['status'] === 'rejected' && (int)$event['n'] === 1 && (int)$message['n'] === 1;
    echo ($ok ? 'PASS' : 'FAIL') . " real rejection route records one linked event and message\n";
    $failed = !$ok;
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
} finally {
    $pdo->rollBack();
    echo "ROLLBACK complete\n";
}
exit($failed ? 1 : 0);
