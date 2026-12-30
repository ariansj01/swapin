<?php
// This entry point never bootstraps the web application or runs schema changes.
if (PHP_SAPI !== 'cli') exit(1);
function expiry_due(string $now): string {
    // مدت اعتبار آگهی (روز) از .env قابل تنظیم است؛ مقدار ≤ ۰ یعنی انقضای خودکار غیرفعال (آگهی‌ها دائمی).
    $raw = getenv('SWAPIN_LISTING_TTL_DAYS');
    $ttl = ($raw === false || trim((string) $raw) === '') ? 60 : (int) $raw;
    if ($ttl <= 0) {
        return '1 = 0';
    }
    return "status = 'active' AND COALESCE(published_at, created_at) < DATE_SUB($now, INTERVAL {$ttl} DAY)";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
$apply = $argv === [$argv[0], '--scheduled'];
if (!$apply && $argv !== [$argv[0], '--check']) exit(2);
if ($apply && (realpath(__DIR__.'/..') !== '/var/www/swapin' || defined('SWAAPIN_PREVIEW'))) exit(3);
try {
    require_once __DIR__.'/../includes/load_env.php';
    load_env(__DIR__.'/../.env');
    if (getenv('SWAPIN_ENV') !== 'production' || getenv('SWAPIN_DB_NAME') !== 'swapin') exit(4);
    $pdo = new PDO('mysql:host='.getenv('SWAPIN_DB_HOST').';dbname=swapin;charset=utf8mb4',
        getenv('SWAPIN_DB_USER'), getenv('SWAPIN_DB_PASS'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $where = expiry_due('NOW()');
    if (!$apply) {
        $pdo->exec('START TRANSACTION READ ONLY');
        $count = $pdo->query("SELECT COUNT(*) FROM listings WHERE $where")->fetchColumn();
        $pdo->rollBack();
        echo "Eligible listings: $count\n";
        exit(0);
    }
    $count = $pdo->exec("UPDATE listings SET status='expired', updated_at=NOW(), status_changed_at=NOW() WHERE $where");
    if ($count) echo "Expired listings: $count\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Listing expiry failed\n");
    exit(1);
}
