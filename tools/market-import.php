<?php
/**
 * سواپین — ایمپورت آگهی‌های مرجع قیمت به دیتابیس بازار
 *
 * فایل‌های خام جمع‌آوری‌شده در storage/market_raw/{source}/{category}/*.json را
 * می‌خواند، نرمال‌سازی می‌کند و با حذف تکراری (کلید یکتا: source + ad_id) در
 * جدول market_comps دیتابیس بازار (پیش‌فرض swaapin_market) درج/به‌روزرسانی می‌کند.
 *
 * پیش‌فرض «dry-run» است و چیزی در دیتابیس تغییر نمی‌کند. برای اعمال واقعی «--apply».
 *
 * اجرا (از ریشه‌ی پروژه):
 *   php tools/market-import.php                       # برآورد (dry-run)
 *   php tools/market-import.php --apply               # ساخت دیتابیس/جدول + ایمپورت
 *   php tools/market-import.php --apply --source=divar
 *   php tools/market-import.php --apply --category=mobile-phones
 *   php tools/market-import.php --schema-only          # فقط ساخت دیتابیس و جدول
 *
 * عمداً includes/config.php لود نمی‌شود تا مایگریشن‌های خودکار CLI اجرا نشوند؛
 * فقط .env خوانده می‌شود و اتصال از طریق includes/market/db.php انجام می‌گیرد.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');
require_once __DIR__ . '/../includes/market/db.php';

$ROOT = dirname(__DIR__);

$apply      = false;
$schemaOnly = false;
$source     = 'divar';
$category   = '';
$dir        = '';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        print_help();
        exit(0);
    }
    if ($arg === '--apply')       { $apply = true;       continue; }
    if ($arg === '--schema-only') { $schemaOnly = true;  continue; }

    if (preg_match('/^--([a-zA-Z-]+)(?:=(.*))?$/s', $arg, $m)) {
        $val = $m[2] ?? '';
        switch ($m[1]) {
            case 'source':   $source = trim($val); break;
            case 'category': $category = trim($val); break;
            case 'dir':      $dir = rtrim($val, "/\\"); break;
            default:
                fwrite(STDERR, "گزینه‌ی ناشناخته: --{$m[1]}" . PHP_EOL);
                exit(2);
        }
        continue;
    }

    fwrite(STDERR, "آرگومان نامعتبر: $arg" . PHP_EOL);
    exit(2);
}

$baseDir = $dir !== '' ? $dir : $ROOT . '/storage/market_raw';

if (!$schemaOnly) {
    echo 'منبع: ' . $source . '   |   دیتابیس: ' . market_db_name() . '   |   مسیر: ' . $baseDir . PHP_EOL;
    echo $apply
        ? 'حالت: اعمال واقعی (درج/به‌روزرسانی در دیتابیس)' . PHP_EOL
        : 'حالت: فقط برآورد (بدون تغییر دیتابیس) — برای اعمال «--apply» را اضافه کنید' . PHP_EOL;
    echo str_repeat('─', 64) . PHP_EOL;
}

if ($schemaOnly) {
    if (!$apply) {
        echo 'برای ساخت دیتابیس و جدول، «--apply --schema-only» را اجرا کنید.' . PHP_EOL;
        exit(0);
    }
    market_db_ensure_schema();
    echo '✓ دیتابیس «' . market_db_name() . '» و جدول market_comps آماده است.' . PHP_EOL;
    exit(0);
}

$pattern = $baseDir . '/' . $source . '/' . ($category !== '' ? $category : '*') . '/*.json';
$files   = glob($pattern) ?: [];

if ($files === []) {
    fwrite(STDERR, 'فایلی یافت نشد: ' . $pattern . PHP_EOL);
    exit(1);
}

$rows    = [];   // کلید: source|ad_id → ردیف نرمال‌شده
$dup     = 0;
$badFile = 0;
$badItem = 0;
$aggSkip = 0;    // آگهی‌های «چند-مدلی» فروشگاهی که رد می‌شوند
$okFiles = 0;

foreach ($files as $file) {
    $json = json_decode((string) @file_get_contents($file), true);
    if (!is_array($json) || !isset($json['dataset']) || !is_array($json['dataset'])) {
        $badFile++;
        continue;
    }
    $okFiles++;
    foreach ($json['dataset'] as $it) {
        if (!is_array($it)) {
            $badItem++;
            continue;
        }
        // رد کردن آگهی‌های «چند-مدلی» فروشگاهی (مثل «انواع سری‌های آیفون ۱۱ تا ۱۷»)
        // که یک قیمت برای ده‌ها مدل می‌گذارند و میانگین مرجع را باد می‌کنند.
        if (market_is_aggregator_title((string) ($it['title'] ?? ''))) {
            $aggSkip++;
            continue;
        }
        $row = market_normalize_item($it, (string) ($json['source'] ?? $source), (string) ($json['category'] ?? $source));
        if ($row === null) {
            $badItem++;
            continue;
        }
        $key = $row['source'] . '|' . $row['ad_id'];
        if (isset($rows[$key])) {
            $dup++;
        }
        $rows[$key] = $row;
    }
}

// شمارش یکتا به تفکیک دسته‌ی اصلی
$perCat = [];
foreach ($rows as $row) {
    $c = $row['category_group'] !== '' ? $row['category_group'] : '(نامشخص)';
    $perCat[$c] = ($perCat[$c] ?? 0) + 1;
}
ksort($perCat);

echo 'فایل‌ها: ' . count($files) . ' (سالم: ' . $okFiles . ($badFile ? '، نامعتبر: ' . $badFile : '') . ')' . PHP_EOL;
echo 'ردیف یکتا: ' . count($rows) . '   |   تکراری‌های حذف‌شده: ' . $dup
    . ($aggSkip ? '   |   آگهی چند-مدلی رد‌شده: ' . $aggSkip : '')
    . ($badItem ? '   |   ردیف نامعتبر: ' . $badItem : '') . PHP_EOL;
foreach ($perCat as $c => $n) {
    echo '  - ' . $c . ': ' . $n . PHP_EOL;
}

if (!$apply) {
    echo str_repeat('─', 64) . PHP_EOL;
    echo 'برآورد انجام شد. برای اعمال در دیتابیس «--apply» را اضافه کنید.' . PHP_EOL;
    exit(0);
}

market_db_ensure_schema();
$pdo = market_db_pdo();

$pdo->beginTransaction();
try {
    $stats = market_upsert_comps($pdo, $rows);
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, '✗ ایمپورت شکست خورد: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

echo str_repeat('─', 64) . PHP_EOL;
printf(
    '✓ ایمپورت انجام شد → درج: %d   به‌روزرسانی: %d   بی‌تغییر: %d%s',
    $stats['inserted'],
    $stats['updated'],
    $stats['unchanged'],
    PHP_EOL
);

$total = (int) ($pdo->query('SELECT COUNT(*) FROM market_comps')->fetchColumn() ?: 0);
echo 'مجموع ردیف‌های جدول market_comps: ' . $total . PHP_EOL;
exit(0);

function print_help(): void
{
    echo <<<TXT
ابزار ایمپورت آگهی‌های مرجع قیمت (دیتابیس بازار)

استفاده:
  php tools/market-import.php [گزینه‌ها]

گزینه‌ها:
  --apply            اعمال واقعی در دیتابیس (پیش‌فرض: فقط برآورد)
  --schema-only      فقط ساخت دیتابیس و جدول (نیازمند --apply)
  --source=divar     منبع آگهی‌ها (پیش‌فرض: divar)
  --category=اسلاگ   فقط یک دسته (مثلاً mobile-phones؛ پیش‌فرض: همه)
  --dir=مسیر         مسیر پایه‌ی فایل‌های خام (پیش‌فرض: storage/market_raw)
  --help             همین راهنما

تنظیمات اتصال (اختیاری، در .env):
  MARKET_DB_HOST / MARKET_DB_NAME / MARKET_DB_USER / MARKET_DB_PASS
  در نبود آن‌ها از اعتبار دیتابیس اصلی (SWAPIN_DB_*) استفاده می‌شود.

TXT;
}
