<?php
/** Staging-only synthetic signup/login service acceptance, fully rolled back. */
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 SwaapinStagingAcceptance';
ob_start();
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/behavior.php';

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
    $firstGuestSession = hash('sha256', session_id());
    $_SESSION['acquisition_source'] = 'google';
    $_SESSION['acquisition_medium'] = 'organic';
    behavior_log_events([['event_type' => 'view_page', 'object_type' => 'page']], null, $_COOKIE['swapin_anon'], true);
    $userId = register_phone_user($phone);
    $repeatId = register_phone_user($phone);
    $signup = DB::fetch("SELECT COUNT(*) n,MIN(created_at) first_at FROM user_events
                         WHERE user_id = ? AND event_type = 'signup'", [$userId]);
    $signupOk = $userId > 0 && $repeatId === $userId && (int)($signup['n'] ?? 0) === 1;
    echo ($signupOk ? 'PASS' : 'FAIL') . " signup creates one identified event\n";
    $failed = $failed || !$signupOk;
    $signupIdentity = DB::fetch("SELECT anon_id, session_key, acquisition_source FROM user_events WHERE user_id = ? AND event_type = 'signup' LIMIT 1", [$userId]);
    $signupPrivacyOk = ($signupIdentity['anon_id'] ?? null) === null
        && ($signupIdentity['session_key'] ?? null) === null
        && ($signupIdentity['acquisition_source'] ?? null) === null;
    echo ($signupPrivacyOk ? 'PASS' : 'FAIL') . " pre-auth signup cannot directly join guest history\n";
    $failed = $failed || !$signupPrivacyOk;

    login_user($userId);
    $login = DB::fetch("SELECT COUNT(*) n,MIN(created_at) first_at FROM user_events
                        WHERE user_id = ? AND event_type = 'login'", [$userId]);
    $lastSeen = DB::fetch('SELECT last_seen FROM users WHERE id = ?', [$userId]);
    $loginOk = (int)($login['n'] ?? 0) === 1 && !empty($lastSeen['last_seen']);
    echo ($loginOk ? 'PASS' : 'FAIL') . " login updates activity and emits one event\n";
    $failed = $failed || !$loginOk;
    $plainLogin = DB::fetch("SELECT anon_id, session_key FROM user_events WHERE user_id = ? AND event_type = 'login' LIMIT 1", [$userId]);
    $noConsent = DB::fetch("SELECT COUNT(*) n FROM user_events WHERE user_id = ? AND event_type = 'identity_link_consent'", [$userId]);
    $noLinkOk = ($plainLogin['anon_id'] ?? null) === null
        && ($plainLogin['session_key'] ?? null) !== $firstGuestSession
        && (int)($noConsent['n'] ?? 0) === 0
        && !isset($_SESSION['acquisition_source']);
    echo ($noLinkOk ? 'PASS' : 'FAIL') . " ordinary login preserves anonymous separation\n";
    $failed = $failed || !$noLinkOk;

    logout_user();
    $consentedSession = hash('sha256', session_id());
    $_SESSION['acquisition_source'] = 'instagram';
    $_SESSION['acquisition_medium'] = 'paid';
    behavior_log_events([['event_type' => 'view_page', 'object_type' => 'page']], null, $_COOKIE['swapin_anon'], true);
    login_user($userId, true);
    $proof = DB::fetch("SELECT session_key, anon_id, meta_json FROM user_events
                         WHERE user_id = ? AND event_type = 'identity_link_consent' LIMIT 1", [$userId]);
    $proofMeta = json_decode((string)($proof['meta_json'] ?? ''), true);
    $consentOk = ($proofMeta['preauth_session_key'] ?? null) === $consentedSession
        && ($proofMeta['consent_version'] ?? null) === 'same_session_v1'
        && ($proof['anon_id'] ?? null) === null
        && ($proof['session_key'] ?? null) !== $consentedSession
        && ($_SESSION['acquisition_source'] ?? null) === 'instagram';
    echo ($consentOk ? 'PASS' : 'FAIL') . " consent proves only the current pre-auth session\n";
    $failed = $failed || !$consentOk;
    $attributionSql = (string)file_get_contents(__DIR__ . '/../ops/metabase/sql/consented-session-acquisition.sql');
    $sources = DB::fetchAll($attributionSql);
    $attributionOk = count($sources) === 1
        && ($sources[0]['observed_source'] ?? null) === 'instagram'
        && (int)($sources[0]['consented_sessions'] ?? 0) === 1
        && (int)($sources[0]['consented_users'] ?? 0) === 1;
    echo ($attributionOk ? 'PASS' : 'FAIL') . " attribution query excludes the earlier non-consented session\n";
    $failed = $failed || !$attributionOk;
    $pdo->exec('SAVEPOINT shared_session_check');
    DB::query("INSERT INTO user_events (anon_id,event_type,session_key,created_at)
               VALUES (?,'view_page',?,UTC_TIMESTAMP())", [bin2hex(random_bytes(16)), $consentedSession]);
    $ambiguousOk = DB::fetchAll($attributionSql) === [];
    echo ($ambiguousOk ? 'PASS' : 'FAIL') . " ambiguous multi-person guest session is excluded\n";
    $failed = $failed || !$ambiguousOk;
    $pdo->exec('ROLLBACK TO SAVEPOINT shared_session_check');

    $pdo->exec('SAVEPOINT identified_session_check');
    DB::query("INSERT INTO user_events (user_id,event_type,session_key,created_at)
               VALUES (?,'login',?,UTC_TIMESTAMP())", [$userId, $consentedSession]);
    $identifiedOk = DB::fetchAll($attributionSql) === [];
    echo ($identifiedOk ? 'PASS' : 'FAIL') . " pre-auth session with an identified event is excluded\n";
    $failed = $failed || !$identifiedOk;
    $pdo->exec('ROLLBACK TO SAVEPOINT identified_session_check');

    logout_user();
    $_COOKIE['swapin_optout'] = '1';
    $otherPhone = '+989' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
    $otherUser = register_phone_user($otherPhone);
    login_user($otherUser, true);
    $otherProof = DB::fetch("SELECT COUNT(*) n FROM user_events
                             WHERE user_id = ? AND event_type = 'identity_link_consent'", [$otherUser]);
    $optoutOk = (int)($otherProof['n'] ?? 0) === 0 && count(DB::fetchAll($attributionSql)) === 1;
    echo ($optoutOk ? 'PASS' : 'FAIL') . " opt-out prevents cross-user proof on a shared anonymous cookie\n";
    $failed = $failed || !$optoutOk;
    unset($_COOKIE['swapin_optout']);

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
