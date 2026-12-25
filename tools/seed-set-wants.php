<?php
/**
 * سواپین — پرکردن متن «در ازای این کالا به دنبال چه چیزی است؟» (listings.want_in_return)
 *
 * برای هر ۳۴ آگهیِ ساخته‌شده (۲۰ آگهی دسته‌ی اول + ۱۴ آگهی دسته‌ی دوم) یک متن
 * با لحن کاربر نوشته شده که بر اساس جفت‌معامله‌ی همان آگهی مشخص می‌کند دنبال چه کالایی است.
 *
 * شناسه‌ی واقعی آگهی‌ها از فایل‌های نگاشت هر دسته خوانده می‌شود:
 *   storage/swapin_seed_map.json          (دسته‌ی اول)
 *   storage/swapin_seed_batch2_map.json   (دسته‌ی دوم)
 *
 * اجرا (از ریشه‌ی پروژه):
 *   php tools/seed-set-wants.php --dry-run     # فقط پیش‌نمایش، بدون تغییر
 *   php tools/seed-set-wants.php               # اعمال روی دیتابیس
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$ROOT = dirname(__DIR__);

$apply = true;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo 'استفاده: php tools/seed-set-wants.php [--dry-run]' . PHP_EOL; exit(0);
    }
    if ($arg === '--dry-run') { $apply = false; continue; }
    if ($arg === '--apply')   { $apply = true;  continue; }
    fwrite(STDERR, "آرگومان ناشناخته: $arg" . PHP_EOL);
    exit(2);
}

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

// ── متن‌ها: دسته‌ی اول (۲۰ آگهی) ─────────────────────────────────────────────
$wants1 = [
    1  => 'دنبال گوشی سامسونگ در همین رده هستم؛ ترجیحاً سالم و بدون خط و خش.',
    2  => 'به دنبال گوشی شیائومی یا سامسونگ مشابه هستم؛ با گارانتی و سالم.',
    3  => 'دنبال پاور کامپیوتر با توان بالا یا قطعات سالم سیستم هستم.',
    4  => 'به دنبال پرینتر لیزری سالم یا قطعات کامپیوتری در همین رده هستم.',
    5  => 'دنبال اس‌اس‌دی پرسرعت یا تجهیزات ضبط تصویر مشابه هستم.',
    6  => 'به دنبال گیمبال یا تجهیزات ضبط تصویر در حد نو هستم.',
    7  => 'دنبال هندزفری بلوتوثی با کیفیت صدای خوب یا پاوربانک مشابه هستم.',
    8  => 'به دنبال پاوربانک پرظرفیت یا هندزفری مشابه هستم.',
    9  => 'دنبال تقویت‌کننده آنتن موبایل یا تجهیزات شبکه‌ی سالم هستم.',
    10 => 'به دنبال مودم یا تجهیزات شبکه‌ی مشابه هستم؛ مودم VDSL اوکی است.',
    11 => 'دنبال ماژول آمپلی‌فایر یا لوازم جانبی کامپیوتر هستم.',
    12 => 'به دنبال لوازم جانبی کامپیوتر یا قطعات صوتی مشابه هستم.',
    13 => 'دنبال لپ‌تاپ در همین رده هستم؛ ترجیحاً لنوو یا اچ‌پی با رم ۸ و اس‌اس‌دی.',
    14 => 'به دنبال لپ‌تاپ مشابه یا گوشی مناسب برنامه‌نویسی هستم.',
    15 => 'دنبال لپ‌تاپ سالم و تمیز در همین رده یا تلویزیون مشابه هستم.',
    16 => 'به دنبال تلویزیون فول‌اچ‌دی یا لپ‌تاپ مشابه هستم.',
    17 => 'دنبال هندزفری بلوتوثی سالم هستم؛ انکر یا اپل در همین رده.',
    18 => 'به دنبال ایرپاد یا هندزفری مشابه هستم.',
    19 => 'دنبال ساعت هوشمند در همین رده هستم؛ با بند و شارژر کامل.',
    20 => 'به دنبال ساعت هوشمند مشابه هستم.',
];

// ── متن‌ها: دسته‌ی دوم (۱۴ آگهی) ─────────────────────────────────────────────
$wants2 = [
    1  => 'دنبال لوازم جانبی کامپیوتر مثل موس یا کیبورد هستم؛ موس بی‌سیم سالم اوکی است.',
    2  => 'به دنبال هندزفری یا لوازم جانبی کامپیوتر مشابه هستم.',
    3  => 'دنبال گوشی شیائومی یا سامسونگ در همین رده هستم؛ سالم و بدون خط و خش.',
    4  => 'به دنبال کنسول بازی یا گوشی مشابه هستم؛ پلی‌استیشن یا ایکس‌باکس هم اوکی است.',
    5  => 'دنبال مودم یا قطعات کامپیوتری در همین رده هستم.',
    6  => 'به دنبال لپ‌تاپ یا تجهیزات شبکه‌ی سالم هستم.',
    7  => 'دنبال باتری گوشی یا قطعات کامپیوتری مشابه هستم.',
    8  => 'به دنبال قطعات کامپیوتری یا باتری گوشی مشابه هستم.',
    9  => 'دنبال کیس کامل یا قطعات کامپیوتری در همین رده هستم؛ مینی‌کیس هم مناسب است.',
    10 => 'به دنبال کیس کامل یا قطعات کامپیوتری مشابه هستم.',
    11 => 'دنبال کنسول بازی یا لوازم جانبی کامپیوتر در همین رده هستم.',
    12 => 'به دنبال لوازم جانبی کامپیوتر یا کنسول مشابه هستم.',
    13 => 'دنبال گوشی هم‌رده هستم؛ ترجیحاً شیائومی یا سامسونگ سالم.',
    14 => 'به دنبال گوشی شیائومی در همین رده یا هدفون هستم.',
];

$jobs = [
    ['file' => $ROOT . '/storage/swapin_seed_map.json',        'wants' => $wants1, 'label' => 'دسته‌ی اول'],
    ['file' => $ROOT . '/storage/swapin_seed_batch2_map.json', 'wants' => $wants2, 'label' => 'دسته‌ی دوم'],
];

echo 'محیط: ' . ($apply ? 'اجرای واقعی' : 'فقط پیش‌نمایش (dry-run)')
    . '   |   دیتابیس: ' . $dbName . PHP_EOL;
echo str_repeat('─', 72) . PHP_EOL;

$total = 0;
foreach ($jobs as $job) {
    echo "• {$job['label']}" . PHP_EOL;
    if (!is_file($job['file'])) {
        echo '  ✗ فایل نگاشت یافت نشد: ' . $job['file'] . PHP_EOL;
        continue;
    }
    $map = json_decode((string)file_get_contents($job['file']), true);
    $listings = is_array($map['listings'] ?? null) ? $map['listings'] : [];

    foreach ($job['wants'] as $idx => $text) {
        $lid = (int)($listings[$idx]['listing_id'] ?? 0);
        if ($lid <= 0) {
            echo "  ✗ آگهی $idx در نگاشت نیست (رد شد)." . PHP_EOL;
            continue;
        }
        if (!$apply) {
            echo "  • #$lid  →  $text" . PHP_EOL;
            $total++;
            continue;
        }
        $pdo->prepare('UPDATE listings SET want_in_return = ? WHERE id = ?')
            ->execute([$text, $lid]);
        echo "  ✓ #$lid  →  $text" . PHP_EOL;
        $total++;
    }
}

echo str_repeat('─', 72) . PHP_EOL;
printf("%s — %d آگهی\n", $apply ? 'اعمال شد' : 'پیش‌نمایش', $total);
