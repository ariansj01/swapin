<?php
/** Staging-only synthetic signup/login service acceptance, fully rolled back. */
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 SwaapinStagingAcceptance';
ob_start();
require_once __DIR__ . '/../includes/config.php';

$isolatedReleaseQa = DB_NAME === 'swapin_release_qa'
    && DB_HOST === '127.0.0.1;port=3307'
    && (string) DB::pdo()->query('SELECT DATABASE()')->fetchColumn() === 'swapin_release_qa'
    && (string) DB::pdo()->query('SELECT @@hostname')->fetchColumn() !== 'srv4721455669';
if (PHP_SAPI !== 'cli' || (DB_NAME !== 'swapin_staging' && !$isolatedReleaseQa)) {
    fwrite(STDERR, "This test is restricted to isolated staging CLI databases.\n");
    exit(2);
}

$pdo = DB::pdo();
$pdo->beginTransaction();
$failed = false;
try {
    $phone = '+989' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    $_COOKIE['swapin_anon'] = bin2hex(random_bytes(16));
    $userId = register_phone_user($phone);
    $repeatId = register_phone_user($phone);
    $signup = DB::fetch("SELECT COUNT(*) n,MIN(created_at) first_at FROM user_events
                         WHERE user_id = ? AND event_type = 'signup'", [$userId]);
    $signupOk = $userId > 0 && $repeatId === $userId && (int)($signup['n'] ?? 0) === 1;
    echo ($signupOk ? 'PASS' : 'FAIL') . " signup creates one identified event\n";
    $failed = $failed || !$signupOk;

    login_user($userId);
    $login = DB::fetch("SELECT COUNT(*) n,MIN(created_at) first_at FROM user_events
                        WHERE user_id = ? AND event_type = 'login'", [$userId]);
    $lastSeen = DB::fetch('SELECT last_seen FROM users WHERE id = ?', [$userId]);
    $loginOk = (int)($login['n'] ?? 0) === 1 && !empty($lastSeen['last_seen']);
    echo ($loginOk ? 'PASS' : 'FAIL') . " login updates activity and emits one event\n";
    $failed = $failed || !$loginOk;

    $now = time();
    $asUtc = static fn($stamp) => (new DateTimeImmutable((string)$stamp, new DateTimeZone('UTC')))->getTimestamp();
    $timesOk = abs($asUtc($signup['first_at']) - $now) < 120
        && abs($asUtc($login['first_at']) - $now) < 120;
    echo ($timesOk ? 'PASS' : 'FAIL') . " UTC event timestamps within two minutes\n";
    $failed = $failed || !$timesOk;

    $pii = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE user_id = ? AND event_type IN ('signup','login')
                      AND (keywords IS NOT NULL OR event_value IS NOT NULL OR meta_json IS NOT NULL)", [$userId]);
    $piiOk = (int)($pii['n'] ?? 0) === 0;
    echo ($piiOk ? 'PASS' : 'FAIL') . " no PII payload in signup/login events\n";
    $failed = $failed || !$piiOk;
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
} finally {
    $pdo->rollBack();
    echo "ROLLBACK complete\n";
}
exit($failed ? 1 : 0);
