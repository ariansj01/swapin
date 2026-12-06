<?php
/**
 * سواپین — انتساب آگهی‌های دیجیتال ایمپورت‌شده به فروشگاه‌ها + غیرفعال‌سازی فروشگاه‌های مشخص
 *
 * این ابزار:
 *   ۱) آگهی‌های گروه «mobile-phones» را از database/seed/market-import/ads.json می‌خواند.
 *   ۲) با کمک نگاشت storage/listings_import_map.json شناسهٔ آگهی‌های درج‌شده را پیدا می‌کند.
 *   ۳) آن‌ها را به‌صورت تصادفی و یکنواخت بین فروشگاه‌های هدف پخش می‌کند (update listings.user_id).
 *   ۴) فروشگاه‌های مشخص را غیرفعال می‌کند (users.is_active = 0).
 *
 * پیش‌فرض «dry-run» است و چیزی تغییر نمی‌کند. برای اعمال واقعی «--apply».
 *
 * اجرا (روی سرور، از ریشه‌ی پروژه):
 *   php tools/assign-store-listings.php                 # پیش‌نمایش
 *   php tools/assign-store-listings.php --apply         # اعمال
 *   php tools/assign-store-listings.php --seed=123      # توزیع تصادفی تکرارپذیر
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$ROOT     = dirname(__DIR__);
$SEED_DIR = $ROOT . '/database/seed/market-import';
$MAP_FILE = $ROOT . '/storage/listings_import_map.json';

// فروشگاه‌های هدف — آگهی‌های دیجیتال بین این‌ها پخش می‌شود.
$TARGET_STORES = [
    'دیجیتال یاسر',
    'گجت‌خانه کامران',
    'بلوکالا',
    'کالا مارکت',
];

// فروشگاه‌هایی که باید کلاً برداشته شوند (غیرفعال).
$DEACTIVATE_STORES = [
    'گجت نگر',
    'شیراز دجیتال',
    'شرکت صباکاربردلتا',
];

$apply = false;
$seed  = null;
$dir   = $SEED_DIR;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') { print_help(); exit(0); }
    if ($arg === '--apply') { $apply = true; continue; }
    if (preg_match('/^--([a-zA-Z-]+)(?:=(.*))?$/s', $arg, $m)) {
        $val = $m[2] ?? '';
        switch ($m[1]) {
            case 'dir':  $dir = rtrim($val, "/\\"); break;
            case 'seed': $seed = (int)$val; break;
            default:
                fwrite(STDERR, "گزینه‌ی ناشناخته: --{$m[1]}" . PHP_EOL);
                exit(2);
        }
        continue;
    }
    fwrite(STDERR, "آرگومان نامعتبر: $arg" . PHP_EOL);
    exit(2);
}

if ($seed !== null) {
    mt_srand($seed);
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
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'اتصال به دیتابیس ناموفق بود: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

/** نرمال‌سازی نام فروشگاه: حذف نیم‌فاصله/علائم کنترلی و یکسان‌سازی فاصله‌ها */
function norm_store_name(string $s): string {
    $s = str_replace(["\xE2\x80\x8C", "\xE2\x80\x8E", "\xE2\x80\x8F", "\u{200C}", "\u{200E}", "\u{200F}"], '', $s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s);
}

echo 'محیط: ' . ($apply ? 'اعمال واقعی' : 'فقط پیش‌نمایش (dry-run)') . '   |   دیتابیس: ' . $dbName . PHP_EOL;
echo str_repeat('─', 68) . PHP_EOL;

// ── ۱) شناسایی آگهی‌های دیجیتال (mobile-phones) از ads.json ───────────────────
$adsFile = $dir . '/ads.json';
if (!is_file($adsFile)) {
    fwrite(STDERR, "ads.json یافت نشد: $adsFile" . PHP_EOL);
    exit(1);
}
$adsData = json_decode((string)file_get_contents($adsFile), true);
$ads     = is_array($adsData['ads'] ?? null) ? $adsData['ads'] : [];

$digitalAdIds = [];
foreach ($ads as $a) {
    if ((string)($a['group'] ?? '') === 'mobile-phones') {
        $digitalAdIds[] = (string)($a['ad_id'] ?? '');
    }
}
$digitalAdIds = array_values(array_filter($digitalAdIds));
echo 'آگهی‌های دیجیتال در ads.json: ' . count($digitalAdIds) . PHP_EOL;

// ── ۲) نگاشت ad_id → listing_id ──────────────────────────────────────────────
$map = [];
if (is_file($MAP_FILE)) {
    $j = json_decode((string)file_get_contents($MAP_FILE), true);
    if (is_array($j)) $map = $j;
} else {
    fwrite(STDERR, 'نگاشت یافت نشد: ' . $MAP_FILE . PHP_EOL);
    fwrite(STDERR, 'ابتدا «php tools/listings-import.php --apply» را روی همین سرور اجرا کنید.' . PHP_EOL);
    exit(1);
}
$mapListings = is_array($map['listings'] ?? null) ? $map['listings'] : [];

$listingIds   = [];
$missingInMap = [];
foreach ($digitalAdIds as $adId) {
    $lid = (int)($mapListings[$adId]['listing_id'] ?? 0);
    if ($lid > 0) {
        $listingIds[] = $lid;
    } else {
        $missingInMap[] = $adId;
    }
}
$listingIds = array_values(array_unique($listingIds));
echo 'شناسه‌های آگهی یافت‌شده در نگاشت: ' . count($listingIds) . PHP_EOL;
if ($missingInMap !== []) {
    echo '⚠ در نگاشت نیستند (' . count($missingInMap) . '): ' . implode(', ', $missingInMap) . PHP_EOL;
}

// بررسی وجود واقعی آگهی‌ها در دیتابیس
$validListings = [];
if ($listingIds !== []) {
    $in  = implode(',', array_map('intval', $listingIds));
    $rows = $pdo->query("SELECT id FROM listings WHERE id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
    $validListings = array_map('intval', $rows);
}
$validListings = array_values(array_unique($validListings));
echo 'آگهی موجود در دیتابیس: ' . count($validListings) . PHP_EOL;
echo str_repeat('─', 68) . PHP_EOL;

// ── ۳) یافتن فروشگاه‌ها ──────────────────────────────────────────────────────
$storeRows = $pdo->query(
    "SELECT id, name, store_name, is_active FROM users
     WHERE seller_type = 'store' OR (store_name IS NOT NULL AND store_name <> '')"
)->fetchAll();

$byName = [];
foreach ($storeRows as $r) {
    $k = norm_store_name((string)($r['store_name'] ?? ''));
    if ($k !== '' && !isset($byName[$k])) $byName[$k] = $r;
}

$targetIds = [];
$targetMissing = [];
foreach ($TARGET_STORES as $name) {
    $k = norm_store_name($name);
    if (isset($byName[$k])) {
        $targetIds[$name] = (int)$byName[$k]['id'];
    } else {
        $targetMissing[] = $name;
    }
}

$deactivateIds = [];
$deactivateMissing = [];
foreach ($DEACTIVATE_STORES as $name) {
    $k = norm_store_name($name);
    if (isset($byName[$k])) {
        $deactivateIds[$name] = (int)$byName[$k]['id'];
    } else {
        $deactivateMissing[] = $name;
    }
}

echo 'فروشگاه‌های هدف:' . PHP_EOL;
foreach ($TARGET_STORES as $name) {
    if (isset($targetIds[$name])) {
        echo "  ✓ {$name}  (#{$targetIds[$name]})" . PHP_EOL;
    } else {
        echo "  ✗ {$name}  (یافت نشد)" . PHP_EOL;
    }
}
echo 'فروشگاه‌های برای غیرفعال‌سازی:' . PHP_EOL;
foreach ($DEACTIVATE_STORES as $name) {
    if (isset($deactivateIds[$name])) {
        echo "  ✓ {$name}  (#{$deactivateIds[$name]})" . PHP_EOL;
    } else {
        echo "  ⚠ {$name}  (یافت نشد — رد می‌شود)" . PHP_EOL;
    }
}
echo str_repeat('─', 68) . PHP_EOL;

// ── ۴) توزیع تصادفی یکنواخت آگهی‌ها بین فروشگاه‌های هدف ──────────────────────
$assign = []; // listing_id => store_owner_id
$storeList = array_values($targetIds);
$sc = count($storeList);

if ($validListings !== [] && $sc > 0) {
    $pool = [];
    $n = count($validListings);
    for ($i = 0; $i < $n; $i++) {
        $pool[] = $storeList[$i % $sc];
    }
    shuffle($pool);
    shuffle($validListings);
    foreach ($validListings as $i => $lid) {
        $assign[$lid] = $pool[$i];
    }
}

// شمارش سهم هر فروشگاه
$countByStore = [];
foreach ($assign as $sid) {
    $countByStore[$sid] = ($countByStore[$sid] ?? 0) + 1;
}
echo 'توزیع آگهی‌ها (' . count($assign) . ' آگهی):' . PHP_EOL;
foreach ($targetIds as $name => $sid) {
    echo "  • {$name}: " . ($countByStore[$sid] ?? 0) . ' آگهی' . PHP_EOL;
}
if ($deactivateIds !== []) {
    echo 'غیرفعال‌سازی: ' . count($deactivateIds) . ' فروشگاه' . PHP_EOL;
}
echo str_repeat('─', 68) . PHP_EOL;

// ── ۵) اعمال ─────────────────────────────────────────────────────────────────
if (!$apply) {
    echo 'پیش‌نمایش انجام شد. برای اعمال واقعی «--apply» را اضافه کنید.' . PHP_EOL;
    exit(0);
}

if ($targetMissing !== []) {
    fwrite(STDERR, 'عملیات متوقف شد: فروشگاه‌های هدف زیر یافت نشدند → ' . implode(', ', $targetMissing) . PHP_EOL);
    exit(1);
}
if (count($validListings) === 0) {
    fwrite(STDERR, 'عملیات متوقف شد: هیچ آگهی دیجیتالی برای انتساب یافت نشد.' . PHP_EOL);
    exit(1);
}

try {
    $pdo->beginTransaction();

    $updated = 0;
    $upd = $pdo->prepare('UPDATE listings SET user_id = ? WHERE id = ?');
    foreach ($assign as $lid => $sid) {
        $upd->execute([$sid, $lid]);
        $updated += $upd->rowCount();
    }

    $deactivated = 0;
    $deact = $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ? AND is_active <> 0');
    foreach ($deactivateIds as $sid) {
        $deact->execute([$sid]);
        $deactivated += $deact->rowCount();
    }

    $pdo->commit();

    echo "✓ آگهی‌های منتسب‌شده: {$updated}" . PHP_EOL;
    echo "✓ فروشگاه‌های غیرفعال‌شده: {$deactivated}" . PHP_EOL;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'خطا: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// ── توابع ────────────────────────────────────────────────────────────────────
function print_help(): void
{
    echo <<<TXT
انتساب آگهی‌های دیجیتال ایمپورت‌شده به فروشگاه‌ها و غیرفعال‌سازی فروشگاه‌های مشخص

استفاده:
  php tools/assign-store-listings.php [گزینه‌ها]

گزینه‌ها:
  --apply        اعمال واقعی (پیش‌فرض: فقط پیش‌نمایش)
  --seed=N       بذر توزیع تصادفی (برای نتیجه‌ی تکرارپذیر)
  --dir=مسیر     مسیر پوشه‌ی seed (پیش‌فرض: database/seed/market-import)
  --help         همین راهنما

فروشگاه‌های هدف (مقصد):
  دیجیتال یاسر | گجت‌خانه کامران | بلوکالا | کالا مارکت

فروشگاه‌های غیرفعال‌شونده:
  گجت نگر | شیراز دجیتال | شرکت صباکاربردلتا

تنظیمات اتصال از .env خوانده می‌شود: SWAPIN_DB_HOST / SWAPIN_DB_NAME / SWAPIN_DB_USER / SWAPIN_DB_PASS

TXT;
}
