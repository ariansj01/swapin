<?php
/** Isolated staging only: exercise the real suggestion-offer service and roll back every row. */
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 SwaapinStagingAcceptance';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/user_chat.php';
require_once __DIR__ . '/../includes/v2.php';

$isolatedReleaseQa = DB_NAME === 'swapin_release_qa'
    && DB_HOST === '127.0.0.1;port=3307'
    && (int) DB::pdo()->query('SELECT @@port')->fetchColumn() === 3307;
if (PHP_SAPI !== 'cli' || (DB_NAME !== 'swapin_staging' && !$isolatedReleaseQa)) {
    fwrite(STDERR, "This test is restricted to isolated staging CLI databases.\n");
    exit(2);
}

$pdo = DB::pdo();
$pdo->beginTransaction();
$checks = [];
$check = static function (string $name, bool $ok) use (&$checks): void {
    $checks[$name] = $ok;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
};

try {
    $cat = DB::fetch('SELECT id FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1');
    if (!$cat) {
        throw new RuntimeException('No active staging category');
    }
    $makeUser = static function (string $role): int {
        return DB::insert('users', db_filter_row('users', [
            'name' => 'Staging Acceptance',
            'email' => 'match-' . bin2hex(random_bytes(8)) . '@example.test',
            'phone' => '+989' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),
            'role' => $role,
            'city' => 'تهران',
            'is_active' => 1,
            'phone_verified_at' => gmdate('Y-m-d H:i:s'),
            'kyc_status' => 'approved',
            'kyc_level' => 1,
        ]));
    };
    $sender = $makeUser('user');
    $recipient = $makeUser('user');
    $makeListing = static function (int $owner) use ($cat): int {
        return DB::insert('listings', db_filter_row('listings', [
            'user_id' => $owner,
            'category_id' => (int)$cat['id'],
            'title' => 'Staging match acceptance listing',
            'description' => 'Synthetic staging listing for a transaction rollback test.',
            'condition' => 'good',
            'city' => 'تهران',
            'estimated_value' => 100000,
            'want_in_return' => 'Synthetic staging swap request',
            'status' => 'active',
            'review_status' => 'approved',
            'listing_mode' => 'swap',
            'deal_type' => 'swap',
        ]));
    };
    $source = $makeListing($sender);
    $target = $makeListing($recipient);
    $otherTarget = $makeListing($recipient);
    listing_swap_feedback_register_displayed($sender, $source,
        [['listing_id' => $target], ['listing_id' => $otherTarget]], 'rules');

    $token = bin2hex(random_bytes(16));
    $meta = ['source_listing_id' => $source, 'engine' => 'rules', 'exposure_id' => $token];
    $observed = behavior_log_events([
        ['event_type' => 'match_impression', 'object_type' => 'listing', 'object_id' => $target, 'meta' => $meta],
        ['event_type' => 'match_click', 'object_type' => 'listing', 'object_id' => $target, 'meta' => $meta],
    ], $sender, bin2hex(random_bytes(16)));
    $check('impression and click recorded', $observed === 2);

    $offer = listing_swap_offer_create($sender, $target, 'Synthetic staging offer', $token);
    $check('real offer service completed', !empty($offer['ok']));
    $attributed = DB::fetch(
        "SELECT COUNT(*) AS n FROM user_events WHERE user_id = ? AND event_type = 'offer_create'
         AND JSON_UNQUOTE(JSON_EXTRACT(meta_json, '$.exposure_id')) = ?",
        [$sender, $token]
    );
    $check('offer linked to matching exposure token', (int)($attributed['n'] ?? 0) === 1);

    $forged = listing_swap_offer_create($sender, $otherTarget, 'Synthetic unmatched offer', bin2hex(random_bytes(16)));
    $check('unmatched offer business flow unaffected', !empty($forged['ok']));
    $unattributed = DB::fetch(
        "SELECT COUNT(*) AS n FROM user_events WHERE user_id = ? AND event_type = 'offer_create'
         AND object_id = ? AND JSON_EXTRACT(meta_json, '$.exposure_id') IS NULL",
        [$sender, (int)($forged['offer']['id'] ?? 0)]
    );
    $check('forged token not attached', (int)($unattributed['n'] ?? 0) === 1);

    $conversationId = user_chat_start($target, $sender, $recipient);
    $sameConversationId = user_chat_start($target, $sender, $recipient);
    $chatStart = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE user_id = ? AND event_type = 'chat_start'
                            AND object_id = ?", [$sender, (int)$conversationId]);
    $check('real conversation starts once with listing attribution',
        (int)$conversationId > 0 && $sameConversationId === $conversationId
        && (int)($chatStart['n'] ?? 0) === 1);
    $message = user_chat_send((int)$conversationId, $sender, 'Synthetic staging negotiation');
    $storedMessage = DB::fetch('SELECT id FROM user_messages WHERE id = ? AND conversation_id = ? AND sender_id = ?',
        [(int)($message['id'] ?? 0), (int)$conversationId, $sender]);
    $check('negotiation message belongs to conversation and sender', (bool)$storedMessage);

    $accepted = accept_trade_offer((int)($offer['offer']['id'] ?? 0), $recipient,
        'Synthetic staging acceptance');
    $tradeId = (int)($accepted['trade_id'] ?? 0);
    $trade = DB::fetch('SELECT offer_id,user_a_id,user_b_id,status,escrow_status FROM trades WHERE id = ?', [$tradeId]);
    $check('accepted offer creates directly linked trade',
        $tradeId > 0 && $trade && (int)$trade['offer_id'] === (int)$offer['offer']['id']
        && (int)$trade['user_a_id'] === $recipient && (int)$trade['user_b_id'] === $sender);
    $startEvents = DB::fetch("SELECT COUNT(*) n,COUNT(DISTINCT user_id) people FROM user_events
                             WHERE event_type = 'transaction_start' AND object_type = 'trade' AND object_id = ?",
        [$tradeId]);
    $acceptEvents = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type = 'offer_accept'
                              AND object_type = 'offer' AND object_id = ?", [(int)$offer['offer']['id']]);
    $check('acceptance and trade start events have correct entity and two participants',
        (int)($acceptEvents['n'] ?? 0) === 1 && (int)($startEvents['n'] ?? 0) === 2
        && (int)($startEvents['people'] ?? 0) === 2);

    $duplicateAcceptance = accept_trade_offer((int)$offer['offer']['id'], $recipient,
        'Duplicate staging acceptance');
    $acceptAfterRepeat = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type = 'offer_accept'
                                    AND object_id = ?", [(int)$offer['offer']['id']]);
    $check('repeated acceptance does not duplicate offer event',
        empty($duplicateAcceptance['trade_id']) && (int)($acceptAfterRepeat['n'] ?? 0) === 1);

    DB::query('UPDATE users SET credit_balance = 0 WHERE id IN (?, ?)', [$sender, $recipient]);
    DB::query('UPDATE trades SET escrow_status = "held" WHERE id = ?', [$tradeId]);
    $insufficient = complete_trade($tradeId);
    $afterInsufficient = DB::fetch('SELECT status FROM trades WHERE id = ?', [$tradeId]);
    $check('insufficient fee leaves trade open and wallet untouched',
        isset($insufficient['error']) && $afterInsufficient['status'] === $trade['status']
        && (int) DB::fetch('SELECT COUNT(*) n FROM wallet_transactions WHERE trade_id = ?', [$tradeId])['n'] === 0);

    DB::query('UPDATE trades SET escrow_status = ? WHERE id = ?', [$trade['escrow_status'], $tradeId]);
    $completed = complete_trade($tradeId);
    $afterComplete = DB::fetch('SELECT status, completed_at FROM trades WHERE id = ?', [$tradeId]);
    $completeEvents = DB::fetch("SELECT COUNT(*) n,COUNT(DISTINCT user_id) people FROM user_events
                                 WHERE event_type = 'transaction_complete' AND object_type = 'trade' AND object_id = ?", [$tradeId]);
    $rewardCount = DB::fetch("SELECT COUNT(*) n FROM wallet_transactions
                              WHERE trade_id = ? AND type = 'trade_credit' AND amount = 10", [$tradeId]);
    $check('real trade completion records two participants and two rewards',
        !empty($completed['success']) && $afterComplete['status'] === 'completed'
        && !empty($afterComplete['completed_at']) && (int)$completeEvents['n'] === 2
        && (int)$completeEvents['people'] === 2 && (int)$rewardCount['n'] === 2);

    $repeatComplete = complete_trade($tradeId);
    $rewardAfterRepeat = DB::fetch("SELECT COUNT(*) n FROM wallet_transactions
                                   WHERE trade_id = ? AND type = 'trade_credit' AND amount = 10", [$tradeId]);
    $check('repeated completion cannot issue duplicate wallet rewards',
        isset($repeatComplete['error']) && (int)$rewardAfterRepeat['n'] === 2);

    $valuationToken = bin2hex(random_bytes(16));
    $valuationAnon = bin2hex(random_bytes(16));
    behavior_log_events([
        ['event_type' => 'valuation_requested', 'object_type' => 'listing_draft',
         'meta' => ['valuation_request_id' => $valuationToken, 'engine' => 'browser_ai',
                    'title' => 'MUST_NOT_PERSIST']],
        ['event_type' => 'valuation_completed', 'object_type' => 'listing_draft',
         'value' => 100000, 'dedupe_key' => hash('sha256', 'valuation_completed|' . $valuationToken),
         'meta' => ['valuation_request_id' => $valuationToken, 'engine' => 'client_reported']],
    ], $sender, $valuationAnon);
    $valuationRows = DB::fetch(
        "SELECT COUNT(*) n,SUM(meta_json LIKE '%MUST_NOT_PERSIST%') leaked
         FROM user_events WHERE user_id = ? AND event_type IN ('valuation_requested','valuation_completed')
           AND JSON_UNQUOTE(JSON_EXTRACT(meta_json, '$.valuation_request_id')) = ?",
        [$sender, $valuationToken]
    );
    $check('valuation request and client result correlated without title leakage',
        (int)($valuationRows['n'] ?? 0) === 2 && (int)($valuationRows['leaked'] ?? 0) === 0);
} catch (Throwable $e) {
    $check('staging flow completed without exception', false);
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
} finally {
    $pdo->rollBack();
    echo "ROLLBACK complete\n";
}
exit(in_array(false, $checks, true) ? 1 : 0);
