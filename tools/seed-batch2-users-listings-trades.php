<?php
/**
 * سواپین — فایل واحد «پرکردن نمونه» (دسته‌ی دوم): ۱۴ کاربر + ۱۴ آگهی + ۷ معامله
 *
 * این اسکریپت مستقل از اسکریپت دسته‌ی اول کار می‌کند و روی همان دیتابیس اجرا می‌شود:
 *   ۱) چهارده کاربر عادی واقعی‌نما را می‌سازد (هر کاربر ۱ آگهی).
 *   ۲) چهارده آگهی را با تصاویرشان در جدول listings / listing_images درج می‌کند
 *      و هر آگهی را به یکی از این ۱۴ کاربر تخصیص می‌دهد.
 *   ۳) هفت معامله‌ی دوبه‌دو را ثبت می‌کند (trade_offers + trades + trade_contracts).
 *      در هر معامله، هر دو کاربر متفاوت‌اند و هر کاربر دقیقاً در ۱ معامله است.
 *
 * پیش‌فرض: اجرای واقعی (apply). برای پیش‌نمایش بدون تغییر، «--dry-run» بدهید.
 * اجرای دوباره بی‌خطر است (کاربر/آگهی/معامله‌ی تکراری ساخته نمی‌شود).
 *
 * تصاویر: زیرپوشه‌های list1 ... list14 باید داخل مسیر تصاویر باشند. مسیر پیش‌فرض:
 *     database/seed/swapin-seed-batch2        (یا  .../images/listN)
 * و در صورت نیاز با «--images=/مسیر/دلخواه» عوض کنید.
 *
 * اجرا (از ریشه‌ی پروژه):
 *   php tools/seed-batch2-users-listings-trades.php --completed
 *   php tools/seed-batch2-users-listings-trades.php --dry-run
 *   php tools/seed-batch2-users-listings-trades.php --reset --completed
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$ROOT       = dirname(__DIR__);
$UPLOAD_DIR = $ROOT . '/uploads';
$MAP_FILE   = $ROOT . '/storage/swapin_seed_batch2_map.json';

$apply     = true;
$completed = false;
$reset     = false;
$imagesDir = $ROOT . '/database/seed/swapin-seed-batch2';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') { print_help(); exit(0); }
    if ($arg === '--dry-run')    { $apply = false;    continue; }
    if ($arg === '--apply')      { $apply = true;     continue; }
    if ($arg === '--completed')  { $completed = true; continue; }
    if ($arg === '--reset')      { $reset = true;     continue; }
    if (preg_match('/^--images=(.+)$/s', $arg, $m)) { $imagesDir = rtrim(trim($m[1]), "/\\"); continue; }
    fwrite(STDERR, "آرگومان ناشناخته: $arg" . PHP_EOL);
    exit(2);
}

// اگر زیرپوشه‌های listN یک سطح پایین‌تر باشند، همان را استفاده کن.
if (!is_dir($imagesDir . '/list1')) {
    if (is_dir($imagesDir . '/images/list1')) {
        $imagesDir .= '/images';
    } elseif (is_dir($imagesDir . '/عکس اگهی ها/list1')) {
        $imagesDir .= '/عکس اگهی ها';
    }
}

// ── اتصال دیتابیس ────────────────────────────────────────────────────────────
$dbHost = getenv('SWAPIN_DB_HOST'); $dbName = getenv('SWAPIN_DB_NAME');
$dbUser = getenv('SWAPIN_DB_USER'); $dbPass = getenv('SWAPIN_DB_PASS');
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

function t_cols(PDO $pdo, string $table): array {
    static $cache = [];
    if (!isset($cache[$table])) {
        $cache[$table] = array_column($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(), 'Field');
    }
    return $cache[$table];
}
function has_col(PDO $pdo, string $table, string $col): bool {
    return in_array($col, t_cols($pdo, $table), true);
}

// ── داده‌ها: ۱۴ کاربر عادی ───────────────────────────────────────────────────
// هر کاربر یک آگهی دارد و دقیقاً در یک معامله شرکت می‌کند.
// برخی کاربران با «ایمیل/گوگل» ثبت‌نام کرده‌اند (بدون شماره موبایل): auth = google
$users = [
    'u1'  => ['name' => 'امیرحسین کریمی', 'email' => 'amirhosseinkarimi@gmail.com', 'phone' => '+989124687093', 'city' => 'تهران',     'rating' => 4.6, 'rating_count' => 12, 'created_at' => '2025-11-14 09:20:00'],
    'u2'  => ['name' => 'زهرا موسوی',     'email' => 'zahramousvi321d@gmail.com',      'phone' => null, 'auth' => 'google', 'city' => 'کرج',       'rating' => 4.8, 'rating_count' => 9,  'created_at' => '2026-01-03 14:05:00'],
    'u3'  => ['name' => 'محمد رضایی',     'email' => 'mohammad1990@gmail.com',    'phone' => '+989351284607', 'city' => 'مشهد',      'rating' => 4.2, 'rating_count' => 5,  'created_at' => '2026-02-19 18:40:00'],
    'u4'  => ['name' => 'سارا حسینی',     'email' => 'hosseiniM@gmail.com',      'phone' => '+989013375918', 'city' => 'اصفهان',    'rating' => 4.9, 'rating_count' => 21, 'created_at' => '2025-12-27 11:15:00'],
    'u5'  => ['name' => 'رضا قاسمی',      'email' => 'ghasemireza2004@gmail.com',       'phone' => null, 'auth' => 'google', 'city' => 'شیراز',     'rating' => 4.4, 'rating_count' => 7,  'created_at' => '2026-03-08 16:30:00'],
    'u6'  => ['name' => 'نگار احمدی',     'email' => 'negarahmadi@gmail.com',     'phone' => '+989142760385', 'city' => 'تبریز',     'rating' => 4.7, 'rating_count' => 14, 'created_at' => '2026-04-22 10:50:00'],
    'u7'  => ['name' => 'علی صادقی',      'email' => 'ali1234rew3@gmail.com',        'phone' => '+989914258063', 'city' => 'تهران',     'rating' => 4.1, 'rating_count' => 3,  'created_at' => '2026-05-30 20:10:00'],
    'u8'  => ['name' => 'مریم نوری',      'email' => 'nouri1213weds@gmail.com',       'phone' => null, 'auth' => 'google', 'city' => 'قم',        'rating' => 4.5, 'rating_count' => 6,  'created_at' => '2026-06-11 13:25:00'],
    'u9'  => ['name' => 'حسین طاهری',     'email' => 'hossein1221@gmail.com',     'phone' => '+989165382914', 'city' => 'اهواز',     'rating' => 4.3, 'rating_count' => 4,  'created_at' => '2026-07-07 09:45:00'],
    'u10' => ['name' => 'فاطمه اکبری',    'email' => 'ftm1sa12@gmail.com',     'phone' => '+989117829064', 'city' => 'رشت',       'rating' => 4.8, 'rating_count' => 11, 'created_at' => '2026-08-25 17:55:00'],
    'u11' => ['name' => 'بهنام یوسفی',    'email' => 'yousefi_bhnm@gmail.com',   'phone' => null, 'auth' => 'google', 'city' => 'کرمان',     'rating' => 4.0, 'rating_count' => 2,  'created_at' => '2026-09-14 12:10:00'],
    'u12' => ['name' => 'الهام شریفی',    'email' => 'elhammamd@gmail.com',      'phone' => '+989336047519', 'city' => 'یزد',       'rating' => 4.6, 'rating_count' => 8,  'created_at' => '2026-10-02 15:35:00'],
    'u13' => ['name' => 'کاوه مرادی',     'email' => 'moradi091349@gmail.com',       'phone' => '+989392817460', 'city' => 'ارومیه',    'rating' => 4.2, 'rating_count' => 3,  'created_at' => '2026-10-28 11:05:00'],
    'u14' => ['name' => 'نرگس جعفری',     'email' => 'nargesamcv@gmail.com',      'phone' => null, 'auth' => 'google', 'city' => 'بندرعباس',  'rating' => 4.9, 'rating_count' => 16, 'created_at' => '2026-11-16 19:20:00'],
];

// ── داده‌ها: ۱۴ آگهی ─────────────────────────────────────────────────────────
// owner = کلید کاربر مالک (هر کاربر یک آگهی)، folder = پوشه‌ی تصاویر، cats = اسلاگ دسته
$listings = [
    1  => ['title' => 'هندفری سیمی نو آکبند قابل مکالمه', 'desc' => 'هندفری قابل مکالمه، سالم و استفاده‌نشده؛ مناسب آهنگ و مکالمه.', 'condition' => 'new', 'price' => 200000, 'cats' => ['audio-video'], 'attrs' => ['av_type' => 'هدفون / هدست', 'brand' => 'سایر']],
    2  => ['title' => '۳ عدد موس بیسیم', 'desc' => 'سه عدد موس بیسیم؛ اسکرول‌ها خراب هستند ولی دکمه‌های کلیک سالم‌اند. هر سه بیسیم و دانگل دارند و اسکرول‌ها نیاز به تعمیر دارند. هر سه باهم ۵۰۰ هزار تومان.', 'condition' => 'poor', 'price' => 500000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'لوازم جانبی', 'part' => 'موس بیسیم']],
    3  => ['title' => 'کنسول بازی PlayStation 4', 'desc' => 'در حد نو، سالم، ۵۰۰ گیگ، دارای ۳ دسته، فلش‌خور و بدون جعبه.', 'condition' => 'like_new', 'price' => 35000000, 'cats' => ['game-consoles', 'computer'], 'attrs' => ['console_type' => 'پلی‌استیشن ۴', 'storage' => '۵۰۰ گیگابایت', 'controllers' => '3', 'hacked' => 'اورجینال']],
    4  => ['title' => 'شیائومی ردمی نوت ۱۱ حافظه ۱۲۸ گیگ', 'desc' => 'گوشی کم‌کارکرده، بسیار تمیز و بدون کوچک‌ترین خط و خش، باتری قوی؛ تا کنون باز نشده و به شرط کارشناسی.', 'condition' => 'like_new', 'price' => 35000000, 'cats' => ['mobile-phones'], 'attrs' => ['color' => 'مشکی', 'storage' => '۱۲۸ گیگابایت', 'ram' => '۶ گیگابایت']],
    5  => ['title' => 'لپ‌تاپ ایسر Acer', 'desc' => 'لپ‌تاپ ایسر سالم و بدون تعمیرشدگی؛ هارد ۲۵۰ گیگابایت، رم ۴ گیگابایت و باتری سالم. فقط یکی از کلیدهایش افتاده است.', 'condition' => 'good', 'price' => 11000000, 'cats' => ['laptop'], 'attrs' => ['cpu' => 'Pentium', 'ram' => '۴ گیگابایت', 'storage' => '۲۵۰ گیگابایت', 'screen_size' => '۱۴ اینچ']],
    6  => ['title' => 'مودم TP-LINK W8961N', 'desc' => 'مودم ADSL2+ تی‌پی‌لینک مدل W8961N، در حد نو، همراه با کارتن و متعلقات.', 'condition' => 'like_new', 'price' => 5700000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'لوازم جانبی', 'part' => 'مودم TP-LINK W8961N']],
    7  => ['title' => 'رم DDR3 کینگستون ۴ گیگابایت', 'desc' => 'رم دسکتاپ DDR3 تک‌کاناله ۱۶۰۰ مگاهرتز CL11 کینگستون مدل KVR16N11/4 با ظرفیت ۴ گیگابایت.', 'condition' => 'new', 'price' => 2500000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'قطعه جداگانه', 'part' => 'رم DDR3 کینگستون KVR16N11/4']],
    8  => ['title' => 'باتری فابریک گوشی پوکو POCO X4 Pro', 'desc' => 'باتری فابریک خود گوشی، سالم، به شرط.', 'condition' => 'like_new', 'price' => 3300000, 'cats' => ['mobile-accessories'], 'attrs' => ['accessory_type' => 'باتری', 'brand' => 'Xiaomi']],
    9  => ['title' => 'کامپیوتر گیمینگ', 'desc' => 'سیستم کاملاً سالم؛ GTX 1050 2GB، پردازنده i3 8100، مادربرد H310، رم ۸ گیگ DDR4 و SSD 256. جعبه‌ی همه‌ی قطعات موجود است.', 'condition' => 'good', 'price' => 55000000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'کیس کامل', 'part' => 'سیستم گیمینگ i3 8100 / GTX 1050']],
    10 => ['title' => 'مینی کیس HP ProDesk 600 G1', 'desc' => 'ProDesk 600 G1، پردازنده i5 نسل ۴، رم ۸ گیگ DDR3، SSD 256 لکسار، هارد ۵۰۰ گیگ و پاور ۲۴۰ وات HP.', 'condition' => 'good', 'price' => 30000000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'کیس کامل', 'part' => 'مینی کیس HP ProDesk 600 G1']],
    11 => ['title' => 'مجیک موس اپل', 'desc' => 'مجیک موس اپل مشکی، تمیز و نو، همراه با جعبه.', 'condition' => 'like_new', 'price' => 15000000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'لوازم جانبی', 'part' => 'مجیک موس اپل']],
    12 => ['title' => 'کنسول Xbox 360 Slim با دو دسته و کینکت', 'desc' => 'Xbox 360 Slim به همراه دو دسته، فرمان و کینکت.', 'condition' => 'like_new', 'price' => 28000000, 'cats' => ['game-consoles', 'computer'], 'attrs' => ['console_type' => 'ایکس‌باکس', 'controllers' => '2', 'hacked' => 'اورجینال']],
    13 => ['title' => 'موبایل شیائومی نوت ۱۳ پرو ۴.۵G', 'desc' => 'گوشی شیائومی نوت ۱۳ پرو، سالم و بدون هیچ مشکل فنی؛ همراه با شارژر و سیم فابریک، دارای جعبه و CPU فابریک.', 'condition' => 'good', 'price' => 60000000, 'cats' => ['mobile-phones'], 'attrs' => ['color' => 'مشکی', 'storage' => '۲۵۶ گیگابایت', 'ram' => '۸ گیگابایت']],
    14 => ['title' => 'گوشی شیائومی Redmi 14C', 'desc' => 'گوشی شیائومی Redmi 14C، در حد نو، دو سیم‌کارت و اصل برند؛ با حافظه‌ی ۲۵۶ گیگابایت و رم ۸ گیگابایت.', 'condition' => 'like_new', 'price' => 77000000, 'cats' => ['mobile-phones'], 'attrs' => ['color' => 'مشکی', 'storage' => '۲۵۶ گیگابایت', 'ram' => '۸ گیگابایت']],
];

// مالک هر آگهی: آگهی i → کاربر ui
$owners = [];
foreach (array_keys($listings) as $idx) {
    $owners[$idx] = 'u' . $idx;
}

// ۷ معامله‌ی دوبه‌دو (هر جفت دو آگهی از دو کاربر متفاوت؛ هر کاربر دقیقاً ۱ معامله)
$tradePairs = [[1, 2], [3, 4], [5, 6], [7, 8], [9, 10], [11, 12], [13, 14]];

echo 'محیط: ' . ($apply ? 'اجرای واقعی' : 'فقط پیش‌نمایش (dry-run)')
    . '   |   دیتابیس: ' . $dbName . '   |   تصاویر: ' . $imagesDir . PHP_EOL;
echo str_repeat('─', 72) . PHP_EOL;

// بررسی وجود تصاویر
$imgMissing = [];
foreach (array_keys($listings) as $idx) {
    if (!is_dir($imagesDir . '/list' . $idx)) {
        $imgMissing[] = 'list' . $idx;
    }
}
if ($imgMissing !== []) {
    echo '⚠ پوشه‌های تصویر یافت نشد: ' . implode(', ', $imgMissing) . PHP_EOL;
    echo '  مطمئن شوید پوشه‌ی تصاویر با زیرپوشه‌های list1..list14 در مسیر بالا قرار دارد.' . PHP_EOL;
}

// بارگذاری نگاشت اجرای قبلی
$map = ['users' => [], 'listings' => [], 'trades' => []];
if (is_file($MAP_FILE)) {
    $j = json_decode((string)file_get_contents($MAP_FILE), true);
    if (is_array($j)) $map = array_merge($map, $j);
}

// ── ۰) ریست (اختیاری) ────────────────────────────────────────────────────────
if ($reset && !empty($map['listings'])) {
    echo '• ریست: حذف آگهی‌ها و معامله‌های ساخت‌شده‌ی قبلی' . PHP_EOL;
    if ($apply) {
        foreach ($map['trades'] ?? [] as $tid) {
            $tid = (int)$tid;
            foreach (['trade_contracts', 'secure_room_messages', 'escrow_transactions'] as $t) {
                try { $pdo->prepare("DELETE FROM `$t` WHERE trade_id = ?")->execute([$tid]); } catch (Throwable $e) {}
            }
            $pdo->prepare('DELETE FROM trades WHERE id = ?')->execute([$tid]);
        }
        foreach ($map['listings'] as $rec) {
            $lid = (int)($rec['listing_id'] ?? 0);
            if ($lid <= 0) continue;
            $st = $pdo->prepare('SELECT filename FROM listing_images WHERE listing_id = ?');
            $st->execute([$lid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $fn) {
                $p = $UPLOAD_DIR . '/' . $fn;
                if (is_file($p)) @unlink($p);
            }
            $pdo->prepare('DELETE FROM listing_images WHERE listing_id = ?')->execute([$lid]);
            $pdo->prepare('DELETE FROM listings WHERE id = ?')->execute([$lid]);
        }
        $map = ['users' => $map['users'] ?? [], 'listings' => [], 'trades' => []];
        save_map($MAP_FILE, $map);
    }
    echo '  ✓ انجام شد' . PHP_EOL . str_repeat('─', 72) . PHP_EOL;
}

// ── ۱) کاربران ───────────────────────────────────────────────────────────────
echo '۱) کاربران (' . count($users) . ' مورد):' . PHP_EOL;
$userIds = [];
foreach ($users as $key => $u) {
    if (!empty($map['users'][$key])) {
        $userIds[$key] = (int)$map['users'][$key];
        echo "  ↺ موجود: {$u['name']} (#{$userIds[$key]})" . PHP_EOL;
        continue;
    }
    $st = $pdo->prepare('SELECT id FROM users WHERE phone = ? OR email = ? LIMIT 1');
    $st->execute([$u['phone'], $u['email']]);
    $existing = $st->fetchColumn();
    if ($existing) {
        $userIds[$key] = (int)$existing;
        echo "  ↺ موجود (بر اساس موبایل/ایمیل): {$u['name']} (#$existing)" . PHP_EOL;
    } elseif (!$apply) {
        $userIds[$key] = -1;
        echo "  + ساخته می‌شود: {$u['name']} — " . ($u['phone'] ?? $u['email']) . PHP_EOL;
    } else {
        $uid = insert_normal_user($pdo, $u);
        $userIds[$key] = $uid;
        $login = $u['phone'] ?? $u['email'];
        $pass  = ($u['phone'] ?? null)
            ? 'رمز: ' . store_password($u['phone'])
            : 'ورود با ایمیل/گوگل';
        echo "  ✓ ساخته شد: {$u['name']} (#$uid) — {$login} — {$pass}" . PHP_EOL;
    }
    if ($apply && $userIds[$key] > 0) {
        $map['users'][$key] = $userIds[$key];
        save_map($MAP_FILE, $map);
    }
}
echo str_repeat('─', 72) . PHP_EOL;

// ── ۲) آگهی‌ها ───────────────────────────────────────────────────────────────
echo '۲) آگهی‌ها (' . count($listings) . ' مورد):' . PHP_EOL;
if (!is_dir($UPLOAD_DIR)) @mkdir($UPLOAD_DIR, 0775, true);

$catCache = [];
foreach ($listings as $idx => $ad) {
    $ownerKey = $owners[$idx] ?? '';
    $ownerId  = (int)($userIds[$ownerKey] ?? 0);

    if (!empty($map['listings'][$idx]) && !$reset) {
        echo "  ↷ رد (قبلاً درج‌شده): {$ad['title']}" . PHP_EOL;
        continue;
    }

    [$catId, $subCatId] = resolve_category($pdo, $ad['cats'], $catCache);
    if ($catId <= 0) {
        echo "  ✗ دسته یافت نشد ({$ad['cats'][0]}): {$ad['title']}" . PHP_EOL;
        continue;
    }

    $imgFiles = list_images($imagesDir . '/list' . $idx);

    if (!$apply) {
        printf("  • %s  | دسته #%d  | مالک %s  | تصویر: %d\n", $ad['title'], $subCatId ?: $catId, $ownerKey, count($imgFiles));
        continue;
    }
    if ($ownerId <= 0) {
        echo "  ✗ مالک نامعتبر برای: {$ad['title']}" . PHP_EOL;
        continue;
    }

    try {
        $pdo->beginTransaction();
        $ad['created_at'] = listing_date_after($users[$ownerKey]['created_at'] ?? '2026-08-01 10:00:00', $idx);
        $lid = insert_listing($pdo, $ad, $catId, $subCatId, $ownerId, (string)($users[$ownerKey]['city'] ?? 'تهران'));
        $copied = [];
        $primary = true;
        $sort = 0;
        foreach ($imgFiles as $src) {
            $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION)) ?: 'webp';
            $fname = 'listing_' . uniqid('', true) . '_' . time() . '_' . $sort . '.' . $ext;
            if (!@copy($src, $UPLOAD_DIR . '/' . $fname)) continue;
            @chmod($UPLOAD_DIR . '/' . $fname, 0644);
            $pdo->prepare('INSERT INTO listing_images (listing_id, filename, is_primary, sort_order) VALUES (?, ?, ?, ?)')
                ->execute([$lid, $fname, $primary ? 1 : 0, $sort]);
            $primary = false;
            $copied[] = $fname;
            $sort++;
        }
        $pdo->commit();
        $map['listings'][$idx] = ['listing_id' => $lid, 'owner' => $ownerKey, 'images' => $copied];
        save_map($MAP_FILE, $map);
        printf("  ✓ %s  →  #%d  (مالک %s، تصویر: %d)\n", $ad['title'], $lid, $ownerKey, count($copied));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo "  ✗ خطا در «{$ad['title']}»: " . $e->getMessage() . PHP_EOL;
    }
}
echo str_repeat('─', 72) . PHP_EOL;

// ── ۳) معامله‌ها ─────────────────────────────────────────────────────────────
echo '۳) معامله‌های دوبه‌دو (' . count($tradePairs) . ' مورد):' . PHP_EOL;

if (!$apply) {
    foreach ($tradePairs as $i => [$a, $b]) {
        printf("  • معامله %d: آگهی %d (%s) ⇄ آگهی %d (%s)\n",
            $i + 1, $a, $owners[$a] ?? '?', $b, $owners[$b] ?? '?');
    }
    echo str_repeat('─', 72) . PHP_EOL;
    echo 'پیش‌نمایش تمام شد. برای اجرای واقعی بدون «--dry-run» اجرا کنید.' . PHP_EOL;
    exit(0);
}

$tradeCount = 0;
foreach ($tradePairs as $i => [$a, $b]) {
    $lidA = (int)($map['listings'][$a]['listing_id'] ?? 0);
    $lidB = (int)($map['listings'][$b]['listing_id'] ?? 0);
    $uA   = (int)($userIds[$owners[$a] ?? ''] ?? 0);
    $uB   = (int)($userIds[$owners[$b] ?? ''] ?? 0);
    if ($lidA <= 0 || $lidB <= 0 || $uA <= 0 || $uB <= 0) {
        echo "  ✗ معامله " . ($i + 1) . " رد شد (آگهی/کاربر نامعتبر)." . PHP_EOL;
        continue;
    }

    // جلوگیری از تکرار: اگر معامله‌ای برای این جفت آگهی وجود دارد، رد کن.
    $st = $pdo->prepare('SELECT id FROM trades WHERE (listing_a_id=? AND listing_b_id=?) OR (listing_a_id=? AND listing_b_id=?) LIMIT 1');
    $st->execute([$lidA, $lidB, $lidB, $lidA]);
    if ($dup = $st->fetchColumn()) {
        echo "  ↷ معامله {$i} موجود (#$dup)" . PHP_EOL;
        continue;
    }

    try {
        $pdo->beginTransaction();

        $priceA = (int)($listings[$a]['price'] ?? 0);
        $priceB = (int)($listings[$b]['price'] ?? 0);
        $diff   = $priceA - $priceB;
        $createdAt = trade_date($i);

        // ۱) پیشنهاد معامله (offer) که معامله از آن ساخته می‌شود
        $pdo->prepare(
            'INSERT INTO trade_offers (listing_id, from_user_id, offer_listing_id, offer_credit, message, status, created_at, updated_at)
             VALUES (?, ?, ?, 0, ?, ?, ?, ?)'
        )->execute([
            $lidA, $uB, $lidB,
            'پیشنهاد معاوضه کالا',
            'accepted',
            $createdAt, $createdAt,
        ]);
        $offerId = (int)$pdo->lastInsertId();

        // ۲) معامله — اگر «--completed» باشد همه‌ی فیلدهای مرحله‌ای پر می‌شوند
        $tradeData = [
            'offer_id'     => $offerId,
            'user_a_id'    => $uA,
            'user_b_id'    => $uB,
            'listing_a_id' => $lidA,
            'listing_b_id' => $lidB,
            'credit_diff'  => $diff,
            'status'       => $completed ? 'completed' : 'in_progress',
            'escrow_status' => $completed ? 'released' : 'none',
            'created_at'   => $createdAt,
        ];
        if (has_col($pdo, 'trades', 'escrow_amount')) {
            $tradeData['escrow_amount'] = $completed ? abs($diff) : 0;
        }
        if (has_col($pdo, 'trades', 'fee_paid')) {
            $tradeData['fee_paid'] = $completed ? 1 : 0;
        }
        if ($completed) {
            $shipDate  = date('Y-m-d', strtotime($createdAt . ' +2 days'));
            $shipTime  = '14:00:00';
            $receiveAt = date('Y-m-d H:i:s', strtotime($createdAt . ' +6 days'));

            if (has_col($pdo, 'trades', 'shipping_method'))          $tradeData['shipping_method']          = 'courier';
            if (has_col($pdo, 'trades', 'selected_shipping_method')) $tradeData['selected_shipping_method'] = 'courier';
            if (has_col($pdo, 'trades', 'selected_payment_method'))  $tradeData['selected_payment_method']  = 'in_person';

            if (has_col($pdo, 'trades', 'user_a_fee_paid')) $tradeData['user_a_fee_paid'] = 1;
            if (has_col($pdo, 'trades', 'user_b_fee_paid')) $tradeData['user_b_fee_paid'] = 1;

            if (has_col($pdo, 'trades', 'diff_paid')) $tradeData['diff_paid'] = 1;

            if (has_col($pdo, 'trades', 'user_a_shipping_date')) {
                $tradeData['user_a_shipping_date'] = $shipDate;
                $tradeData['user_a_shipping_time'] = $shipTime;
            }
            if (has_col($pdo, 'trades', 'user_b_shipping_date')) {
                $tradeData['user_b_shipping_date'] = $shipDate;
                $tradeData['user_b_shipping_time'] = $shipTime;
            }

            if (has_col($pdo, 'trades', 'user_a_delivered')) $tradeData['user_a_delivered'] = 1;
            if (has_col($pdo, 'trades', 'user_b_delivered')) $tradeData['user_b_delivered'] = 1;
            if (has_col($pdo, 'trades', 'user_a_received'))  $tradeData['user_a_received']  = 1;
            if (has_col($pdo, 'trades', 'user_b_received'))  $tradeData['user_b_received']  = 1;

            // کد رهگیری ۲۴ رقمی هر دو طرف (با seed متفاوت از دسته‌ی اول)
            if (has_col($pdo, 'trades', 'tracking_code_a')) $tradeData['tracking_code_a'] = seed_tracking_code(5000 + $i);
            if (has_col($pdo, 'trades', 'tracking_code_b')) $tradeData['tracking_code_b'] = seed_tracking_code(6000 + $i);

            $tradeData['contract_signed_at'] = $createdAt;
            $tradeData['completed_at']       = $receiveAt;
        }
        if (has_col($pdo, 'trades', 'step')) {
            $tradeData['step'] = $completed ? 6 : 1;
        }
        $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($tradeData)));
        $ph   = implode(', ', array_fill(0, count($tradeData), '?'));
        $pdo->prepare("INSERT INTO trades ($cols) VALUES ($ph)")->execute(array_values($tradeData));
        $tradeId = (int)$pdo->lastInsertId();

        // ۳) قرارداد
        $contractData = [
            'trade_id'        => $tradeId,
            'user_a_id'       => $uA,
            'user_b_id'       => $uB,
            'listing_a_title' => (string)$listings[$a]['title'],
            'listing_b_title' => (string)$listings[$b]['title'],
            'diff_amount'     => $diff,
            'bnpl_months'     => 0,
            'terms'           => "قرارداد دیجیتال معامله #{$tradeId}\nطرف اول: {$listings[$a]['title']}\nطرف دوم: {$listings[$b]['title']}",
            'user_a_signed'   => $completed ? 1 : 0,
            'user_b_signed'   => $completed ? 1 : 0,
            'created_at'      => $createdAt,
        ];
        if ($completed) {
            if (has_col($pdo, 'trade_contracts', 'user_a_signed_at')) $contractData['user_a_signed_at'] = $createdAt;
            if (has_col($pdo, 'trade_contracts', 'user_b_signed_at')) $contractData['user_b_signed_at'] = $createdAt;
        }
        $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($contractData)));
        $ph   = implode(', ', array_fill(0, count($contractData), '?'));
        $pdo->prepare("INSERT INTO trade_contracts ($cols) VALUES ($ph)")->execute(array_values($contractData));

        // ۴) آگهی‌های معامله‌شده
        if ($completed) {
            $pdo->prepare('UPDATE listings SET status = ? WHERE id IN (?, ?)')->execute(['traded', $lidA, $lidB]);
        }

        $pdo->commit();
        $map['trades'][] = $tradeId;
        save_map($MAP_FILE, $map);
        $tradeCount++;
        printf("  ✓ معامله #%d: آگهی %d ⇄ آگهی %d  (users %d/%d)\n", $tradeId, $lidA, $lidB, $uA, $uB);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo "  ✗ خطا در معامله " . ($i + 1) . ": " . $e->getMessage() . PHP_EOL;
    }
}

echo str_repeat('─', 72) . PHP_EOL;
printf("پایان. کاربران: %d   آگهی‌ها: %d   معامله‌های جدید: %d\n",
    count($users), count($map['listings']), $tradeCount);
echo 'نگاشت: ' . $MAP_FILE . PHP_EOL;

// ── توابع ────────────────────────────────────────────────────────────────────
function store_password(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone);
    $last4  = substr($digits, -4);
    return $last4 . $last4;
}

function insert_normal_user(PDO $pdo, array $u): int
{
    $phone    = $u['phone'] ?? null;
    $viaEmail = ($u['auth'] ?? '') === 'google';

    $password = $phone
        ? store_password($phone)
        : bin2hex(random_bytes(16));

    $data = [
        'name'               => $u['name'],
        'email'              => $u['email'],
        'phone'              => $phone,
        'password_hash'      => password_hash($password, PASSWORD_BCRYPT),
        'role'               => 'user',
        'seller_type'        => 'personal',
        'kyc_status'         => 'approved',
        'subscription_plan'  => 'none',
        'city'               => $u['city'],
        'verification_level' => 3,
        'rating'             => $u['rating'],
        'rating_count'       => $u['rating_count'],
        'is_active'          => 1,
        'created_at'         => $u['created_at'],
    ];
    if ($viaEmail) {
        // کاربر ثبت‌شده با ایمیل/گوگل: بدون شماره، با شناسه گوگل و ایمیل تأییدشده
        $data['google_id']         = 'seed-google-' . substr(sha1($u['email']), 0, 24);
        $data['email_verified_at'] = $u['created_at'];
    }
    $data = array_filter($data, fn($k) => has_col($pdo, 'users', $k), ARRAY_FILTER_USE_KEY);
    $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($data)));
    $ph   = implode(', ', array_fill(0, count($data), '?'));
    $pdo->prepare("INSERT INTO users ($cols) VALUES ($ph)")->execute(array_values($data));
    return (int)$pdo->lastInsertId();
}

function resolve_category(PDO $pdo, array $slugs, array &$cache): array
{
    foreach ($slugs as $slug) {
        if (!isset($cache[$slug])) {
            $st = $pdo->prepare('SELECT id, parent_id FROM categories WHERE slug = ? LIMIT 1');
            $st->execute([$slug]);
            $cache[$slug] = $st->fetch() ?: null;
        }
        $row = $cache[$slug];
        if (!$row) continue;

        $leafId = (int)$row['id'];
        $rootId = $leafId;
        $parent = (int)$row['parent_id'];
        $guard  = 0;
        while ($parent > 0 && $guard < 10) {
            $st = $pdo->prepare('SELECT id, parent_id FROM categories WHERE id = ? LIMIT 1');
            $st->execute([$parent]);
            $p = $st->fetch();
            if (!$p) break;
            $rootId = (int)$p['id'];
            $parent = (int)$p['parent_id'];
            $guard++;
        }
        $subCatId = ($leafId === $rootId) ? null : $leafId;
        return [$rootId, $subCatId];
    }
    return [0, null];
}

function list_images(string $dir): array
{
    if (!is_dir($dir)) return [];
    $files = [];
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . '/' . $f;
        if (is_file($p) && preg_match('/\.(jpe?g|png|webp|gif)$/i', $f)) {
            $files[] = $p;
        }
    }
    sort($files, SORT_NATURAL);
    return $files;
}

function insert_listing(PDO $pdo, array $ad, int $catId, ?int $subCatId, int $ownerId, string $city): int
{
    $price = (int)$ad['price'];
    $data = [
        'user_id'         => $ownerId,
        'category_id'     => $catId,
        'title'           => mb_substr((string)$ad['title'], 0, 200),
        'description'     => (string)$ad['desc'],
        'condition'       => (string)$ad['condition'],
        'estimated_value' => $price,
        'want_in_return'  => 'معاوضه با کالای مشابه یا فروش نقدی',
        'want_type'       => 'any',
        'city'            => $city,
        'status'          => 'active',
        'review_status'   => 'approved',
        'is_featured'     => 0,
        'views'           => random_int(5, 160),
        'created_at'      => (string)($ad['created_at'] ?? date('Y-m-d H:i:s')),
    ];
    if (has_col($pdo, 'listings', 'subcategory_id')) {
        $data['subcategory_id'] = $subCatId;
    }
    if (has_col($pdo, 'listings', 'listing_mode')) {
        $data['listing_mode'] = 'both';
    }
    if (has_col($pdo, 'listings', 'sell_price')) {
        $data['sell_price'] = $price;
    }
    if (has_col($pdo, 'listings', 'published_at')) {
        $data['published_at'] = $data['created_at'];
    }
    if (has_col($pdo, 'listings', 'source')) {
        $data['source'] = 'import';
    }
    if (has_col($pdo, 'listings', 'listing_attrs') && !empty($ad['attrs'])) {
        $data['listing_attrs'] = json_encode($ad['attrs'], JSON_UNESCAPED_UNICODE);
    }

    $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($data)));
    $ph   = implode(', ', array_fill(0, count($data), '?'));
    $pdo->prepare("INSERT INTO listings ($cols) VALUES ($ph)")->execute(array_values($data));
    return (int)$pdo->lastInsertId();
}

/** تاریخ انتشار آگهی: چند روز پس از عضویت مالک (پایدار بر اساس seed). */
function listing_date_after(string $joinedAt, int $seed): string
{
    $base = strtotime($joinedAt) ?: strtotime('2026-08-01 10:00:00');
    $off  = 3 * 86400 + (($seed * 977) % (40 * 86400));
    return date('Y-m-d H:i:s', $base + $off + 3600 * (($seed % 8) + 1));
}

/** تاریخ معامله: به‌ترتیب از مهر رو به جلو. */
function trade_date(int $i): string
{
    return date('Y-m-d H:i:s', strtotime('2026-10-05 12:00:00') + $i * 5 * 86400 + 3600 * ($i % 6));
}

/** کد رهگیری پستی ۲۴ رقمی (پایدار بر اساس seed). */
function seed_tracking_code(int $seed): string
{
    mt_srand($seed * 7919 + 13);
    $code = '';
    for ($k = 0; $k < 24; $k++) {
        $code .= (string)mt_rand(0, 9);
    }
    return $code;
}

function save_map(string $file, array $map): void
{
    @mkdir(dirname($file), 0775, true);
    @file_put_contents($file, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function print_help(): void
{
    echo <<<TXT
سواپین — فایل واحد پرکردن نمونه (دسته‌ی دوم: ۱۴ کاربر + ۱۴ آگهی + ۷ معامله)

استفاده:
  php tools/seed-batch2-users-listings-trades.php [گزینه‌ها]

گزینه‌ها:
  --dry-run          فقط پیش‌نمایش، بدون تغییر دیتابیس
  --completed        معامله‌ها در وضعیت «انجام‌شده» ثبت شوند (آگهی‌ها traded می‌شوند)
  --reset            حذف آگهی‌ها/معامله‌های ساخت‌شده‌ی قبلی این دسته و ساخت مجدد
  --images=مسیر       مسیر پوشه‌ی تصاویر (پیش‌فرض: database/seed/swapin-seed-batch2)
  --help             همین راهنما

تصاویر: زیرپوشه‌های list1..list14 باید در مسیر تصاویر باشند.

TXT;
}
