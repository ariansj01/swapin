<?php
/** Real offer and conversation services against an isolated, schema-only QA DB. */
$_SERVER['HTTP_USER_AGENT'] = 'SwaapinIsolatedQA/1.0';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/user_chat.php';
require_once __DIR__ . '/../includes/v2.php';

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
    $makeUser = static function () : int {
        return (int)DB::insert('users', db_filter_row('users', [
            'name' => 'Isolated QA',
            'email' => bin2hex(random_bytes(8)) . '@example.test',
            'phone' => '+989' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'password_hash' => password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),
            'role' => 'user', 'city' => 'تهران', 'is_active' => 1,
            'phone_verified_at' => gmdate('Y-m-d H:i:s'),
            'kyc_status' => 'approved', 'kyc_level' => 1,
        ]));
    };
    $sender = $makeUser();
    $recipient = $makeUser();
    $makeListing = static function (int $owner) use ($cat): int {
        return (int)DB::insert('listings', db_filter_row('listings', [
            'user_id' => $owner, 'category_id' => $cat,
            'title' => 'Isolated QA listing',
            'description' => 'Synthetic item in a rolled-back QA transaction.',
            'condition' => 'good', 'city' => 'تهران', 'estimated_value' => 100000,
            'want_in_return' => 'Synthetic swap', 'status' => 'active',
            'review_status' => 'approved', 'listing_mode' => 'swap', 'deal_type' => 'swap',
        ]));
    };
    $source = $makeListing($sender);
    $target = $makeListing($recipient);
    listing_swap_feedback_register_displayed($sender, $source, [['listing_id' => $target]], 'rules');

    $offer = listing_swap_offer_create($sender, $target, 'Synthetic QA offer');
    $offerId = (int)($offer['offer']['id'] ?? 0);
    $event = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='offer_create' AND user_id=? AND object_type='offer' AND object_id=?", [$sender, $offerId]);
    $check('offer service and identified event', !empty($offer['ok']) && $offerId > 0 && (int)($event['n'] ?? 0) === 1);

    $duplicate = listing_swap_offer_create($sender, $target, 'Duplicate synthetic QA offer');
    $eventAgain = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='offer_create' AND user_id=? AND object_id=?", [$sender, $offerId]);
    $check('duplicate offer action does not duplicate event', empty($duplicate['ok']) && (int)($eventAgain['n'] ?? 0) === 1);

    $conversation = user_chat_start($target, $sender, $recipient);
    $repeatConversation = user_chat_start($target, $sender, $recipient);
    $chatEvent = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='chat_start' AND user_id=? AND object_type='conversation' AND object_id=?", [$sender, (int)$conversation]);
    $check('conversation starts once with listing attribution', (int)$conversation > 0 && $repeatConversation === $conversation && (int)($chatEvent['n'] ?? 0) === 1);

    $message = user_chat_send((int)$conversation, $sender, 'Synthetic QA negotiation');
    $stored = DB::fetch('SELECT id FROM user_messages WHERE id=? AND conversation_id=? AND sender_id=?', [(int)($message['id'] ?? 0), (int)$conversation, $sender]);
    $check('negotiation message belongs to conversation', (bool)$stored);

    // The production acceptance service owns its own transaction. Persist only
    // inside this disposable QA container before exercising that real path.
    $pdo->commit();

    $accepted = accept_trade_offer($offerId, $recipient, 'Synthetic QA acceptance');
    $tradeId = (int)($accepted['trade_id'] ?? 0);
    $trade = DB::fetch('SELECT id,offer_id,user_a_id,user_b_id FROM trades WHERE id=?', [$tradeId]);
    $acceptEvent = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='offer_accept' AND user_id=? AND object_type='offer' AND object_id=?", [$recipient, $offerId]);
    $startEvents = DB::fetch("SELECT COUNT(*) n,COUNT(DISTINCT user_id) people FROM user_events WHERE event_type='transaction_start' AND object_type='trade' AND object_id=?", [$tradeId]);
    $check('acceptance creates linked trade and participant events', $tradeId > 0 && $trade
        && (int)$trade['offer_id'] === $offerId
        && (int)$trade['user_a_id'] === $recipient && (int)$trade['user_b_id'] === $sender
        && (int)($acceptEvent['n'] ?? 0) === 1
        && (int)($startEvents['n'] ?? 0) === 2 && (int)($startEvents['people'] ?? 0) === 2);

    $repeatedAcceptance = accept_trade_offer($offerId, $recipient, 'Repeated synthetic QA acceptance');
    $repeatEvents = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='offer_accept' AND object_id=?", [$offerId]);
    $tradeCount = DB::fetch('SELECT COUNT(*) n FROM trades WHERE offer_id=?', [$offerId]);
    $check('repeated acceptance does not duplicate trade or event',
        (isset($repeatedAcceptance['error']) || (int)($repeatedAcceptance['trade_id'] ?? 0) === $tradeId)
        && (int)($repeatEvents['n'] ?? 0) === 1 && (int)($tradeCount['n'] ?? 0) === 1);

    $contractId = create_trade_contract($tradeId);
    $firstSigned = sign_trade_contract($tradeId, $recipient);
    $beforeAgreement = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='agreement_reached' AND object_id=?", [$tradeId]);
    $secondSigned = sign_trade_contract($tradeId, $sender);
    $agreementEvents = DB::fetch("SELECT COUNT(*) n,COUNT(DISTINCT user_id) people FROM user_events WHERE event_type='agreement_reached' AND object_type='trade' AND object_id=?", [$tradeId]);
    $check('agreement event requires both contract signatures', (int)$contractId > 0 && $firstSigned && $secondSigned
        && (int)($beforeAgreement['n'] ?? 0) === 0
        && (int)($agreementEvents['n'] ?? 0) === 2 && (int)($agreementEvents['people'] ?? 0) === 2);

    $forged = behavior_log_events([['event_type' => 'transaction_complete', 'object_type' => 'trade', 'object_id' => 77]], $sender, bin2hex(random_bytes(16)));
    $check('browser event path cannot forge completion', $forged === 0);

    // All following rows live only in the disposable schema-only QA database.
    // The trade must stay confirmable when a participant cannot pay the fee.
    DB::query('UPDATE trades SET status="user_b_confirmed", escrow_status="held", escrow_amount=0 WHERE id=?', [$tradeId]);
    DB::query('UPDATE users SET credit_balance=0 WHERE id IN (?, ?)', [$recipient, $sender]);
    $insufficient = complete_trade($tradeId);
    $afterInsufficient = DB::fetch('SELECT status,completed_at,escrow_status FROM trades WHERE id=?', [$tradeId]);
    $beforeRewards = DB::fetch("SELECT COUNT(*) n FROM wallet_transactions WHERE trade_id=? AND type='trade_credit'", [$tradeId]);
    $beforeCompletedEvents = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='transaction_complete' AND object_id=?", [$tradeId]);
    $check('insufficient fee leaves trade, wallet and events unchanged',
        isset($insufficient['error']) && ($afterInsufficient['status'] ?? '') === 'user_b_confirmed'
        && empty($afterInsufficient['completed_at']) && ($afterInsufficient['escrow_status'] ?? '') === 'held'
        && (int)($beforeRewards['n'] ?? 0) === 0 && (int)($beforeCompletedEvents['n'] ?? 0) === 0);

    DB::query('UPDATE users SET credit_balance=10000 WHERE id IN (?, ?)', [$recipient, $sender]);
    $completed = complete_trade($tradeId);
    $afterCompleted = DB::fetch('SELECT status,completed_at,escrow_status FROM trades WHERE id=?', [$tradeId]);
    $fees = DB::fetch("SELECT COUNT(*) n FROM wallet_transactions WHERE trade_id=? AND type='fee'", [$tradeId]);
    $rewards = DB::fetch("SELECT COUNT(*) n,COUNT(DISTINCT user_id) people FROM wallet_transactions WHERE trade_id=? AND type='trade_credit' AND amount=10", [$tradeId]);
    $completedEvents = DB::fetch("SELECT COUNT(*) n,COUNT(DISTINCT user_id) people FROM user_events WHERE event_type='transaction_complete' AND object_type='trade' AND object_id=?", [$tradeId]);
    $check('successful completion commits fees, rewards and two participant events',
        !empty($completed['success']) && ($afterCompleted['status'] ?? '') === 'completed'
        && !empty($afterCompleted['completed_at']) && ($afterCompleted['escrow_status'] ?? '') === 'released'
        && (int)($fees['n'] ?? 0) === 2
        && (int)($rewards['n'] ?? 0) === 2 && (int)($rewards['people'] ?? 0) === 2
        && (int)($completedEvents['n'] ?? 0) === 2 && (int)($completedEvents['people'] ?? 0) === 2);

    $repeatCompletion = complete_trade($tradeId);
    $feesAgain = DB::fetch("SELECT COUNT(*) n FROM wallet_transactions WHERE trade_id=? AND type='fee'", [$tradeId]);
    $rewardsAgain = DB::fetch("SELECT COUNT(*) n FROM wallet_transactions WHERE trade_id=? AND type='trade_credit' AND amount=10", [$tradeId]);
    $eventsAgain = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='transaction_complete' AND object_id=?", [$tradeId]);
    $check('repeated completion cannot double-charge or double-reward',
        isset($repeatCompletion['error']) && (int)($feesAgain['n'] ?? 0) === 2
        && (int)($rewardsAgain['n'] ?? 0) === 2 && (int)($eventsAgain['n'] ?? 0) === 2);

    // Fail an escrow ledger insert after the first wallet fee debit. The
    // entire completion must roll back, including user balance and status.
    $failureSource = $makeListing($sender);
    $failureTarget = $makeListing($recipient);
    listing_swap_feedback_register_displayed($sender, $failureSource, [['listing_id' => $failureTarget]], 'rules');
    $failureOffer = listing_swap_offer_create($sender, $failureTarget, 'Synthetic rollback QA offer');
    $failureOfferId = (int)($failureOffer['offer']['id'] ?? 0);
    $failureAccepted = accept_trade_offer($failureOfferId, $recipient, 'Synthetic rollback QA acceptance');
    $failureTradeId = (int)($failureAccepted['trade_id'] ?? 0);
    create_trade_contract($failureTradeId);
    sign_trade_contract($failureTradeId, $recipient);
    sign_trade_contract($failureTradeId, $sender);
    DB::query('UPDATE trades SET status="user_b_confirmed", escrow_status="held", escrow_amount=0 WHERE id=?', [$failureTradeId]);
    DB::query('UPDATE users SET credit_balance=10000 WHERE id IN (?, ?)', [$recipient, $sender]);
    DB::query("CREATE TRIGGER qa_reject_fee BEFORE INSERT ON escrow_transactions FOR EACH ROW BEGIN IF NEW.type = 'fee_deduct' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'isolated rollback test'; END IF; END");
    $failedCompletion = complete_trade($failureTradeId);
    $failedTrade = DB::fetch('SELECT status,completed_at,escrow_status FROM trades WHERE id=?', [$failureTradeId]);
    $failedBalances = DB::fetch('SELECT COUNT(*) n FROM users WHERE id IN (?, ?) AND credit_balance=10000', [$recipient, $sender]);
    $failedLedger = DB::fetch('SELECT COUNT(*) n FROM wallet_transactions WHERE trade_id=?', [$failureTradeId]);
    $failedEvents = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE event_type='transaction_complete' AND object_id=?", [$failureTradeId]);
    $check('mid-escrow failure rolls back trade, wallet, balance and analytics',
        $failureTradeId > 0 && isset($failedCompletion['error'])
        && ($failedTrade['status'] ?? '') === 'user_b_confirmed' && empty($failedTrade['completed_at'])
        && ($failedTrade['escrow_status'] ?? '') === 'held' && (int)($failedBalances['n'] ?? 0) === 2
        && (int)($failedLedger['n'] ?? 0) === 0 && (int)($failedEvents['n'] ?? 0) === 0);
    DB::query('DROP TRIGGER qa_reject_fee');
    $recovered = complete_trade($failureTradeId);
    $check('trade remains retryable after rolled-back ledger failure', !empty($recovered['success']));
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
        echo "ROLLBACK complete\n";
    } else {
        echo "ISOLATED_QA_ONLY: remove disposable container after tests\n";
    }
}
exit($failed ? 1 : 0);
