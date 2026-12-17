<?php
/**
 * seo-seed-mark.php — علامت‌گذاری آگهی‌های seed/ایمپورتی با ستون source='import'
 *
 * «موجودی واقعی» صفحات، آستانهٔ ایندکس و سایت‌مپ، آگهی‌های source IN ('import','seed')
 * را شمرده نمی‌کنند. این ابزار آگهی‌های ایمپورت‌شده را (بر اساس نگاشت اجرای
 * tools/listings-import.php در storage/listings_import_map.json) علامت می‌زند.
 *
 * پیش‌فرض «dry-run» است و چیزی تغییر نمی‌کند؛ برای اعمال واقعی «--apply».
 *
 * اجرا روی سرور (از ریشه پروژه):
 *   php tools/seo-seed-mark.php                 # پیش‌نمایش
 *   php tools/seo-seed-mark.php --apply          # علامت‌گذاری واقعی
 *   php tools/seo-seed-mark.php --ids=12,34,56 --apply
 *   php tools/seo-seed-mark.php --map=storage/listings_import_map.json --apply
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$ROOT     = dirname(__DIR__);
$mapFile  = $ROOT . '/storage/listings_import_map.json';
$apply    = false;
$idsArg   = '';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "علامت‌گذاری آگهی‌های seed با source='import'\n"
            . "  --apply            اعمال واقعی (پیش‌فرض: dry-run)\n"
            . "  --ids=1,2,3        شناسه‌های صریح آگهی\n"
            . "  --map=پATH         مسیر فایل نگاشت ایمپورت\n";
        exit(0);
    }
    if ($arg === '--apply') { $apply = true; continue; }
    if (preg_match('/^--ids=(.*)$/s', $arg, $m)) { $idsArg = $m[1]; continue; }
    if (preg_match('/^--map=(.*)$/s', $arg, $m)) { $mapFile = $m[1]; continue; }
    fwrite(STDERR, "آرگومان ناشناخته: {$arg}" . PHP_EOL);
    exit(2);
}

// ── اتصال دیتابیس ────────────────────────────────────────────────────────────
$dbHost = getenv('SWAPIN_DB_HOST');
$dbName = getenv('SWAPIN_DB_NAME');
$dbUser = getenv('SWAPIN_DB_USER');
$dbPass = getenv('SWAPIN_DB_PASS');
$dbHost = ($dbHost !== false && $dbHost !== '') ? $dbHost : 'localhost';
$dbName = ($dbName !== false && $dbName !== '') ? $dbName : 'kala_b_kala';
$dbUser = ($dbUser !== false && $dbUser !== '') ? $dbUser : 'root';
$dbPass = ($dbPass === false) ? '' : $dbPass;

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'اتصال به دیتابیس ناموفق بود: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$cols = array_column($pdo->query('SHOW COLUMNS FROM `listings`')->fetchAll(), 'Field');
if (!in_array('source', $cols, true)) {
    fwrite(STDERR, "ستون `source` روی جدول listings وجود ندارد؛ ابتدا مایگریشن را اعمال کنید." . PHP_EOL);
    exit(1);
}

// ── جمع‌آوری شناسه‌های seed ──────────────────────────────────────────────────
$ids = [];
if ($idsArg !== '') {
    foreach (explode(',', $idsArg) as $v) {
        $v = (int) trim($v);
        if ($v > 0) { $ids[$v] = true; }
    }
}

if (is_file($mapFile)) {
    $map = json_decode((string) file_get_contents($mapFile), true);
    if (is_array($map) && isset($map['listings']) && is_array($map['listings'])) {
        foreach ($map['listings'] as $listingId) {
            $listingId = (int) $listingId;
            if ($listingId > 0) { $ids[$listingId] = true; }
        }
    }
} else {
    echo '⚠ فایل نگاشت یافت نشد: ' . $mapFile . ' (فقط از --ids استفاده می‌شود)' . PHP_EOL;
}

$ids = array_keys($ids);
if ($ids === []) {
    echo 'هیچ شناسه‌ای برای علامت‌گذاری پیدا نشد. (نگاشت ایمپورت خالی است یا --ids داده نشده)' . PHP_EOL;
    exit(0);
}

echo 'محیط: ' . ($apply ? 'اعمال واقعی' : 'فقط پیش‌نمایش (dry-run)')
    . '   |   دیتابیس: ' . $dbName . '   |   کاندید: ' . count($ids) . PHP_EOL;
echo str_repeat('─', 68) . PHP_EOL;

// ── اعمال ────────────────────────────────────────────────────────────────────
$toUpdate = [];
$ph = implode(',', array_fill(0, count($ids), '?'));
$st = $pdo->prepare("SELECT id, source FROM listings WHERE id IN ({$ph})");
$st->execute($ids);
foreach ($st->fetchAll() as $row) {
    $src = (string) ($row['source'] ?? 'user');
    if (!in_array($src, ['import', 'seed'], true)) {
        $toUpdate[] = (int) $row['id'];
    }
}

echo 'آگهی‌های نیازمند علامت‌گذاری: ' . count($toUpdate) . PHP_EOL;
if ($apply && $toUpdate !== []) {
    $uph = implode(',', array_fill(0, count($toUpdate), '?'));
    $up  = $pdo->prepare("UPDATE listings SET source = 'import' WHERE id IN ({$uph})");
    $up->execute($toUpdate);
    echo '✔ علامت‌گذاری شد: ' . $up->rowCount() . ' ردیف' . PHP_EOL;
} elseif (!$apply) {
    echo '(برای اعمال واقعی --apply اضافه کنید)' . PHP_EOL;
}

exit(0);
