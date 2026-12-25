<?php
/**
 * سواپین — فایل واحد «پرکردن نمونه»: ۳ فروشگاه + ۲۰ آگهی + ۱۰ معامله
 *
 * این اسکریپت با یک اجرا همه‌ی کارهای زیر را روی سرور انجام می‌دهد:
 *   ۱) سه کاربر فروشگاهی واقعی‌نما را می‌سازد (اگر از قبل نباشند).
 *   ۲) بیست آگهی را با تصاویرشان در جدول listings / listing_images درج می‌کند
 *      و هر آگهی را به یکی از ۱۰ کاربر تخصیص می‌دهد (هر کاربر ۲ آگهی).
 *   ۳) ده معامله‌ی دوبه‌دو را ثبت می‌کند (trade_offers + trades + trade_contracts).
 *
 * پیش‌فرض: اجرای واقعی (apply). برای پیش‌نمایش بدون تغییر، «--dry-run» بدهید.
 * اجرای دوباره بی‌خطر است (کاربر/آگهی/معامله‌ی تکراری ساخته نمی‌شود).
 *
 * تصاویر: پوشه‌ی «عکس اگهی ها» را روی سرور کنار همین پروژه قرار دهید، طوری که
 * زیرپوشه‌های list1 ... list20 داخل مسیر تصاویر باشند. مسیر پیش‌فرض:
 *     database/seed/swapin-seed          (یا  .../images/listN)
 * و در صورت نیاز با «--images=/مسیر/دلخواه» عوض کنید.
 *
 * اجرا (از ریشه‌ی پروژه):
 *   php tools/seed-users-listings-trades.php                 # اجرای کامل
 *   php tools/seed-users-listings-trades.php --dry-run       # فقط پیش‌نمایش
 *   php tools/seed-users-listings-trades.php --images=/var/www/swapin/عکس\ اگهی\ ها
 *   php tools/seed-users-listings-trades.php --completed     # معامله‌ها «انجام‌شده» ثبت شوند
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
$MAP_FILE   = $ROOT . '/storage/swapin_seed_map.json';

$apply         = true;
$completed     = false;
$reset         = false;
$imagesDir     = $ROOT . '/database/seed/swapin-seed';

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

// اگر زیرپوشه‌های listN داخل «images/» باشند، همان را استفاده کن.
if (!is_dir($imagesDir . '/list1') && is_dir($imagesDir . '/images/list1')) {
    $imagesDir .= '/images';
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

// ── داده‌ها: ۳ فروشگاه ───────────────────────────────────────────────────────
$stores = [
    [
        'key'           => 'store1',
        'name'          => 'رضا امینی',
        'phone'         => '+989124831652',
        'email'         => 'info@computer01.com',
        'store_name'    => 'کامپیوتر ۰۱',
        'store_slug'    => 'kampyvtr-01',
        'store_desc'    => 'فروش تخصصی لپ‌تاپ استوک و کارکرده با ضمانت اصالت و تست کامل پیش از ارسال.',
        'store_address' => 'تهران، خیابان ولیعصر، پاساژ امیرکبیر، طبقه دوم، پلاک ۲۱۴',
        'store_phone'   => '02188974456',
        'store_website' => 'https://computer01.com',
        'store_instagram' => 'computer01',
        'store_hours'   => 'شنبه تا پنجشنبه ۱۰:۰۰ تا ۲۰:۰۰',
        'lat'           => 35.7150, 'lng' => 51.4050,
        'created_at'    => '2026-04-12 11:20:00',
    ],
    [
        'key'           => 'store2',
        'name'          => 'سعید نجفی',
        'phone'         => '+989123621148',
        'email'         => 'info@payarayaneh.ir',
        'store_name'    => 'پایا رایانه',
        'store_slug'    => 'paya-rayanh',
        'store_desc'    => 'عرضه‌ی انواع سیستم‌های کامپیوتری، قطعات و لوازم الکترونیکی با گارانتی.',
        'store_address' => 'تهران، میدان حسن‌آباد، پاساژ علاءالدین، طبقه اول، پلاک ۱۱۲',
        'store_phone'   => '02166723210',
        'store_website' => '',
        'store_instagram' => 'paya.rayaneh',
        'store_hours'   => 'شنبه تا پنجشنبه ۰۹:۳۰ تا ۱۹:۳۰',
        'lat'           => 35.6892, 'lng' => 51.3890,
        'created_at'    => '2026-06-27 09:05:00',
    ],
    [
        'key'           => 'store3',
        'name'          => 'مهدی رحیمی',
        'phone'         => '+989127014820',
        'email'         => 'info@atmosfererayaneh.ir',
        'store_name'    => 'اتمسفر رایانه',
        'store_slug'    => 'atmsfr-rayanh',
        'store_desc'    => 'خدمات تعمیرات تخصصی لپ‌تاپ و کامپیوتر و فروش لوازم جانبی.',
        'store_address' => 'تهران، خیابان جمهوری، پاساژ علاءالدین، واحد ۳۰۵',
        'store_phone'   => '02133951140',
        'store_website' => '',
        'store_instagram' => 'atmosphere.rayaneh',
        'store_hours'   => 'شنبه تا چهارشنبه ۱۰:۰۰ تا ۲۰:۰۰، پنجشنبه ۱۰:۰۰ تا ۱۵:۰۰',
        'lat'           => 35.6930, 'lng' => 51.3920,
        'created_at'    => '2026-09-15 14:40:00',
    ],
];

// ── داده‌ها: ۱۰ کاربر (۷ کاربر موجود + ۳ فروشگاه بالا) ──────────────────────
// کلیدهای store1..3 در زمان اجرا با شناسه‌ی واقعی فروشگاه‌های ساخته‌شده پر می‌شوند.
$userIds = [
    'u1' => 138,   // مهناز باشتن
    'u2' => 139,   // آروین سیدی
    'u3' => 232,   // مهدی سیدی
    'u4' => 280,   // آرش محمدی
    'u5' => 308,   // ایلیا یزدی
    'u6' => 309,   // متین حجی زاده
    'u7' => 310,   // امیر مهدی خسروآبادی
    'u8' => 0,     // فروشگاه کامپیوتر ۰۱
    'u9' => 0,     // فروشگاه پایا رایانه
    'u10' => 0,    // فروشگاه اتمسفر رایانه
];

// ── داده‌ها: ۲۰ آگهی ─────────────────────────────────────────────────────────
// owner = کلید کاربر مالک، folder = پوشه‌ی تصاویر، cats = اسلاگ‌های دسته (به ترتیب)
$listings = [
    1  => ['title' => 'گوشی سامسونگ Galaxy A17 4G', 'desc' => 'گوشی در حد نو بدون کوچک‌ترین خط و خش، دارای گارانتی، همراه با گلس و جلد و انتقال مالکیت.', 'condition' => 'like_new', 'price' => 58000000, 'cats' => ['mobile-phones'], 'attrs' => ['color' => 'خاکستری', 'storage' => '۱۲۸ گیگابایت', 'ram' => '۴ گیگابایت', 'warranty' => 'دارد']],
    2  => ['title' => 'گوشی سامسونگ Galaxy A07 4G', 'desc' => 'گوشی آکبند و نو، دو سیم‌کارت، اصل برند، همراه با گارانتی رسمی.', 'condition' => 'new', 'price' => 39500000, 'cats' => ['mobile-phones'], 'attrs' => ['color' => 'مشکی', 'storage' => '۶۴ گیگابایت', 'ram' => '۴ گیگابایت', 'warranty' => 'دارد']],
    3  => ['title' => 'پرینتر HP 2035', 'desc' => 'پرینتر استوک تک‌کاره در حد نو، کاملاً سالم و تمیز؛ مناسب ادارات و مصارف با حجم متوسط به بالا. کنتور پایین.', 'condition' => 'good', 'price' => 34000000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'سایر', 'part' => 'پرینتر HP LaserJet 2035']],
    4  => ['title' => 'پاور کامپیوتر ترمالتیک TOUGHPOWER PF1 850W', 'desc' => 'پاور تمام ماژولار ترمالتیک مدل TOUGHPOWER PF1 با توان ۸۵۰ وات، گواهی 80PLUS PLATINUM و فن ۱۴۰ میلی‌متری ARGB.', 'condition' => 'good', 'price' => 23000000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'قطعه جداگانه', 'part' => 'پاور ترمالتیک TOUGHPOWER PF1 850W']],
    5  => ['title' => 'گیمبال Zhiyun Smooth 5S', 'desc' => 'گیمبال با پایه، ماژول هوش مصنوعی و نور پرکننده؛ جعبه و پک کامل و بسیار کم‌کارکرد.', 'condition' => 'new', 'price' => 34000000, 'cats' => ['camera', 'mobile-accessories'], 'attrs' => ['camera_type' => 'سایر', 'brand' => 'Zhiyun']],
    6  => ['title' => 'اس اس دی 1TB SanDisk Extreme', 'desc' => 'SSD سندیسک Extreme PCIe 4.0، آکبند با گارانتی اصلی ۳۶ ماهه؛ عملکردی مشابه WD SN770.', 'condition' => 'new', 'price' => 31000000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'قطعه جداگانه', 'part' => 'SSD SanDisk Extreme 1TB']],
    7  => ['title' => 'پاوربانک آنکر', 'desc' => 'پاوربانک آنکر با ظرفیت ۲۰۰۰۰ میلی‌آمپر، توان ۲۲.۵ و ۳۰ وات؛ مناسب سفر و استفاده‌ی روزمره.', 'condition' => 'new', 'price' => 3000000, 'cats' => ['mobile-accessories'], 'attrs' => ['accessory_type' => 'پاوربانک', 'brand' => 'Anker']],
    8  => ['title' => 'ایرپاد QCY T13 ANC2', 'desc' => 'هندزفری بلوتوثی QCY T13 ANC2 با قابلیت نویزکنسلینگ، کیفیت صدای بالا و گارانتی شرکتی.', 'condition' => 'new', 'price' => 2200000, 'cats' => ['audio-video'], 'attrs' => ['av_type' => 'هدفون / هدست', 'brand' => 'QCY']],
    9  => ['title' => 'مودم روتر TP-Link Archer VR300', 'desc' => 'مودم روتر VDSL/ADSL تی‌پی‌لینک مدل Archer VR300، در حد نو و کم‌کارکرد.', 'condition' => 'like_new', 'price' => 7000000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'لوازم جانبی', 'part' => 'مودم روتر TP-Link Archer VR300']],
    10 => ['title' => 'تقویت‌کننده آنتن موبایل', 'desc' => 'دستگاه تقویت آنتن موبایل خانگی و صنعتی برای همراه اول، ایرانسل و رایتل؛ مشاوره و بازدید رایگان.', 'condition' => 'new', 'price' => 12000000, 'cats' => ['mobile-accessories'], 'attrs' => ['accessory_type' => 'تقویت‌کننده آنتن', 'brand' => 'سایر']],
    11 => ['title' => 'موس پد وسترن ۷۰×۴۰', 'desc' => 'موس پد چهار لایه و ضدآب طرح وسترن با ابعاد ۷۰×۴۰، قابل شست‌وشو و مقاوم.', 'condition' => 'new', 'price' => 2500000, 'cats' => ['computer'], 'attrs' => ['computer_type' => 'لوازم جانبی', 'part' => 'موس پد وسترن ۷۰×۴۰']],
    12 => ['title' => 'ماژول آمپلی فایر', 'desc' => 'ماژول آمپلی‌فایر صوتی در توان‌های ۵۰ تا ۴۰۰ وات، مناسب پروژه‌های صوتی و تعمیرات؛ فروش تکی و عمده.', 'condition' => 'new', 'price' => 2500000, 'cats' => ['audio-video'], 'attrs' => ['av_type' => 'آمپلی‌فایر / تقویت‌کننده', 'brand' => 'سایر']],
    13 => ['title' => 'لپ‌تاپ لنوو ThinkPad T480', 'desc' => 'لپ‌تاپ لنوو T480 با پردازنده Core i5 نسل ۸، رم ۸ و هارد 256SSD؛ مشابه نو، درجه ۱ و تمیز.', 'condition' => 'like_new', 'price' => 65000000, 'cats' => ['laptop'], 'attrs' => ['cpu' => 'Core i5 نسل ۸', 'ram' => '۸ گیگابایت', 'storage' => '۲۵۶ گیگابایت', 'screen_size' => '۱۴ اینچ']],
    14 => ['title' => 'لپ‌تاپ HP Ryzen 5', 'desc' => 'لپ‌تاپ اچ‌پی نو و پرسرعت با پردازنده Ryzen 5 3500، رم ۸ و هارد 256SSD و گرافیک Radeon؛ مناسب برنامه‌نویسی.', 'condition' => 'new', 'price' => 69800000, 'cats' => ['laptop'], 'attrs' => ['cpu' => 'Ryzen 5 3500', 'ram' => '۸ گیگابایت', 'storage' => '۲۵۶ گیگابایت', 'gpu' => 'Radeon', 'screen_size' => '۱۴ اینچ']],
    15 => ['title' => 'تلویزیون G+ (طلافروشی)', 'desc' => 'تلویزیون جی‌پلاس Full HD با ریموت؛ کمتر از یک سال استفاده، در حد نو و مشابه آکبند.', 'condition' => 'like_new', 'price' => 60000000, 'cats' => ['audio-video'], 'attrs' => ['av_type' => 'تلویزیون', 'brand' => 'جی‌پلاس (G+)']],
    16 => ['title' => 'لپ‌تاپ HP EliteBook', 'desc' => 'لپ‌تاپ اچ‌پی الایت‌بوک استوک، کم‌کار و تمیز، بدون هیچ تعمیری؛ همراه با شارژر و کابل پاور اورجینال.', 'condition' => 'like_new', 'price' => 89000000, 'cats' => ['laptop'], 'attrs' => ['cpu' => 'Ryzen 5', 'ram' => '۸ گیگابایت', 'storage' => '۲۵۶ گیگابایت', 'screen_size' => '۱۴ اینچ']],
    17 => ['title' => 'ایرپادس پرو', 'desc' => 'ایرپاد پرو کپی، در حد نو و تنها دو بار استفاده شده.', 'condition' => 'like_new', 'price' => 3500000, 'cats' => ['audio-video'], 'attrs' => ['av_type' => 'هدفون / هدست', 'brand' => 'Apple']],
    18 => ['title' => 'ایرپاد انکر R50i NC', 'desc' => 'هندزفری انکر مدل R50i NC، در حد نو، همراه جعبه و شارژر؛ درب پشتِ لولای آن کامل نیست.', 'condition' => 'like_new', 'price' => 3750000, 'cats' => ['audio-video'], 'attrs' => ['av_type' => 'هدفون / هدست', 'brand' => 'Anker']],
    19 => ['title' => 'ساعت هوشمند HK9 Ultra', 'desc' => 'ساعت هوشمند HK9 Ultra کارکرده و تمیز، با دو بند و شارژر؛ سازگار با iOS و اندروید.', 'condition' => 'good', 'price' => 4000000, 'cats' => ['watches', 'mobile-accessories'], 'attrs' => ['watch_type' => 'هوشمند', 'brand' => 'HK9', 'band' => 'سیلیکون']],
    20 => ['title' => 'ساعت هوشمند تسکو TSW8ULTRAMAX', 'desc' => 'ساعت هوشمند تسکو مدل TSW8ULTRAMAX با بدنه‌ی فلزی و بند سیلیکونی ضدآب، کاملاً نو و استفاده‌نشده.', 'condition' => 'new', 'price' => 3900000, 'cats' => ['watches', 'mobile-accessories'], 'attrs' => ['watch_type' => 'هوشمند', 'brand' => 'تسکو (Tesco)', 'band' => 'سیلیکون']],
];

// تخصیص مالک: هر کاربر دقیقاً ۲ آگهی
$owners = [
    1 => 'u1', 5 => 'u1', 2 => 'u2', 7 => 'u2', 8 => 'u3', 11 => 'u3',
    9 => 'u4', 17 => 'u4', 10 => 'u5', 19 => 'u5', 14 => 'u6', 18 => 'u6',
    15 => 'u7', 20 => 'u7', 13 => 'u8', 16 => 'u8', 3 => 'u9', 6 => 'u9',
    4 => 'u10', 12 => 'u10',
];

// ۱۰ معامله‌ی دوبه‌دو (هر جفت دو آگهی از دو کاربر متفاوت)
$tradePairs = [[1, 2], [3, 4], [5, 6], [7, 8], [9, 10], [11, 12], [13, 14], [15, 16], [17, 18], [19, 20]];

$CITY = 'تهران';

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
    echo '  مطمئن شوید پوشه‌ی «عکس اگهی ها» با زیرپوشه‌های list1..list20 در مسیر بالا قرار دارد.' . PHP_EOL;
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

// ── ۱) کاربران فروشگاهی ──────────────────────────────────────────────────────
echo '۱) کاربران فروشگاهی:' . PHP_EOL;
foreach ($stores as $s) {
    if (!empty($map['users'][$s['key']])) {
        $userIds[$s['key']] = (int)$map['users'][$s['key']];
        echo "  ↺ موجود: {$s['store_name']} (#{$userIds[$s['key']]})" . PHP_EOL;
        continue;
    }
    $st = $pdo->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
    $st->execute([$s['phone']]);
    $existing = $st->fetchColumn();
    if ($existing) {
        $userIds[$s['key']] = (int)$existing;
        echo "  ↺ موجود (بر اساس موبایل): {$s['store_name']} (#$existing)" . PHP_EOL;
    } elseif (!$apply) {
        $userIds[$s['key']] = -1;
        echo "  + ساخته می‌شود: {$s['store_name']} — {$s['name']} {$s['phone']}" . PHP_EOL;
    } else {
        $uid = insert_store_user($pdo, $s);
        $userIds[$s['key']] = $uid;
        echo "  ✓ ساخته شد: {$s['store_name']} (#$uid) — رمز: " . store_password($s['phone']) . PHP_EOL;
    }
    if ($apply && $userIds[$s['key']] > 0) {
        $map['users'][$s['key']] = $userIds[$s['key']];
        save_map($MAP_FILE, $map);
    }
}
// نگاشت u1..u10
$userIds['u8']  = $userIds['store1'];
$userIds['u9']  = $userIds['store2'];
$userIds['u10'] = $userIds['store3'];

// بررسی وجود ۷ کاربر قبلی
$missing = [];
foreach (['u1' => 138, 'u2' => 139, 'u3' => 232, 'u4' => 280, 'u5' => 308, 'u6' => 309, 'u7' => 310] as $k => $uid) {
    $st = $pdo->prepare('SELECT id FROM users WHERE id = ?');
    $st->execute([$uid]);
    if (!$st->fetchColumn()) $missing[] = $uid;
}
if ($missing !== []) {
    echo '  ⚠ کاربران با این شناسه‌ها یافت نشدند: ' . implode(', ', $missing) . PHP_EOL;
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
        $lid = insert_listing($pdo, $ad, $catId, $subCatId, $ownerId, $CITY);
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

            // انتخاب روش ارسال/پرداخت (برای trade_shipping_fully_scheduled لازم است)
            if (has_col($pdo, 'trades', 'shipping_method'))          $tradeData['shipping_method']          = 'courier';
            if (has_col($pdo, 'trades', 'selected_shipping_method')) $tradeData['selected_shipping_method'] = 'courier';
            if (has_col($pdo, 'trades', 'selected_payment_method'))  $tradeData['selected_payment_method']  = 'in_person';

            // کارمزد هر دو طرف پرداخت‌شده
            if (has_col($pdo, 'trades', 'user_a_fee_paid')) $tradeData['user_a_fee_paid'] = 1;
            if (has_col($pdo, 'trades', 'user_b_fee_paid')) $tradeData['user_b_fee_paid'] = 1;

            // مابه‌التفاوت پرداخت‌شده
            if (has_col($pdo, 'trades', 'diff_paid')) $tradeData['diff_paid'] = 1;

            // زمان‌بندی ارسال هر دو طرف
            if (has_col($pdo, 'trades', 'user_a_shipping_date')) {
                $tradeData['user_a_shipping_date'] = $shipDate;
                $tradeData['user_a_shipping_time'] = $shipTime;
            }
            if (has_col($pdo, 'trades', 'user_b_shipping_date')) {
                $tradeData['user_b_shipping_date'] = $shipDate;
                $tradeData['user_b_shipping_time'] = $shipTime;
            }

            // تحویل و دریافت هر دو طرف
            if (has_col($pdo, 'trades', 'user_a_delivered')) $tradeData['user_a_delivered'] = 1;
            if (has_col($pdo, 'trades', 'user_b_delivered')) $tradeData['user_b_delivered'] = 1;
            if (has_col($pdo, 'trades', 'user_a_received'))  $tradeData['user_a_received']  = 1;
            if (has_col($pdo, 'trades', 'user_b_received'))  $tradeData['user_b_received']  = 1;

            // کد رهگیری ۲۴ رقمی هر دو طرف
            if (has_col($pdo, 'trades', 'tracking_code_a')) $tradeData['tracking_code_a'] = seed_tracking_code($i + 1);
            if (has_col($pdo, 'trades', 'tracking_code_b')) $tradeData['tracking_code_b'] = seed_tracking_code($i + 101);

            // امضای قرارداد و تکمیل معامله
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
        $newStatus = $completed ? 'traded' : 'active';
        if ($completed) {
            $pdo->prepare('UPDATE listings SET status = ? WHERE id IN (?, ?)')->execute([$newStatus, $lidA, $lidB]);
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
printf("پایان. کاربران فروشگاهی: %d   آگهی‌ها: %d   معامله‌های جدید: %d\n",
    count($stores), count($map['listings']), $tradeCount);
echo 'نگاشت: ' . $MAP_FILE . PHP_EOL;

// ── توابع ────────────────────────────────────────────────────────────────────
function store_password(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone);
    $last4  = substr($digits, -4);
    return $last4 . $last4;
}

function insert_store_user(PDO $pdo, array $s): int
{
    $data = [
        'name'               => $s['name'],
        'email'              => $s['email'],
        'phone'              => $s['phone'],
        'password_hash'      => password_hash(store_password($s['phone']), PASSWORD_BCRYPT),
        'role'               => 'user',
        'seller_type'        => 'store',
        'provider_type'      => 'normal_store',
        'store_name'         => $s['store_name'],
        'store_slug'         => $s['store_slug'],
        'store_login'        => $s['store_slug'],
        'store_description'  => $s['store_desc'],
        'store_address'      => $s['store_address'],
        'store_phone'        => $s['store_phone'],
        'store_website'      => $s['store_website'] !== '' ? $s['store_website'] : null,
        'store_instagram'    => $s['store_instagram'],
        'store_opening_hours' => $s['store_hours'],
        'store_lat'          => $s['lat'],
        'store_lng'          => $s['lng'],
        'kyc_status'         => 'approved',
        'subscription_plan'  => 'none',
        'city'               => 'تهران',
        'verification_level' => 3,
        'rating'             => 0,
        'rating_count'       => 0,
        'is_active'          => 1,
        'created_at'         => $s['created_at'],
    ];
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
        'created_at'      => listing_date($ownerId),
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

/** تاریخ انتشار آگهی: یک روز تصادفی در بازه‌ی چند ماه گذشته (پایدار بر اساس مالک). */
function listing_date(int $seed): string
{
    $base = strtotime('2026-08-01 10:00:00');
    $off  = ($seed * 137) % (75 * 86400);
    return date('Y-m-d H:i:s', $base + $off + 3600 * (($seed % 9) + 1));
}

/** تاریخ معامله: به‌ترتیب از شهریور رو به جلو. */
function trade_date(int $i): string
{
    return date('Y-m-d H:i:s', strtotime('2026-09-05 12:00:00') + $i * 6 * 86400 + 3600 * ($i % 6));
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
سواپین — فایل واحد پرکردن نمونه (۳ فروشگاه + ۲۰ آگهی + ۱۰ معامله)

استفاده:
  php tools/seed-users-listings-trades.php [گزینه‌ها]

گزینه‌ها:
  --dry-run          فقط پیش‌نمایش، بدون تغییر دیتابیس
  --completed        معامله‌ها در وضعیت «انجام‌شده» ثبت شوند (آگهی‌ها traded می‌شوند)
  --reset            حذف آگهی‌ها/معامله‌های ساخته‌شده‌ی قبلی و ساخت مجدد
  --images=مسیر       مسیر پوشه‌ی تصاویر (پیش‌فرض: database/seed/swapin-seed)
  --help             همین راهنما

تصاویر: زیرپوشه‌های list1..list20 باید در مسیر تصاویر باشند.

TXT;
}
