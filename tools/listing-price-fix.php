<?php
/**
 * سواپین — اصلاح دستیِ قیمتِ آگهی (sell_price / estimated_value)
 *
 * عددی که در «مشخصات کالا» و دکمهٔ خریدِ صفحهٔ آگهی نمایش داده می‌شود از این دو
 * ستون می‌آید (قاعدهٔ نمایش در includes/category_fields.php):
 *   • اگر listing_mode = 'sell' و sell_price مقدار داشته باشد → sell_price
 *   • وگرنه اگر estimated_value > 0 → estimated_value
 *
 * این ابزار فقط برای اصلاح دستیِ موارد مشخص است؛ هیچ منطق قیمت‌گذاری/تخمینی
 * اجرا نمی‌کند؛ فقط همان عددی را که شما می‌دهید روی ستونِ انتخابی می‌نویسد.
 *
 * پیش‌فرض «dry-run» است و چیزی تغییر نمی‌کند. برای اعمال واقعی «--apply».
 *
 * گزینه‌ها:
 *   --id=1334               شناسهٔ آگهی (می‌شود چند بار تکرار کرد).
 *   --sell-price=85000000   مقدار جدید ستون sell_price.
 *   --estimated-value=...   مقدار جدید ستون estimated_value.
 *   --apply                 اعمال واقعی (بدون آن فقط پیش‌نمایش).
 *   حداقل یکی از دو گزینهٔ قیمت الزامی است.
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/listing-price-fix.php --id=1334 --sell-price=85000000
 *   php tools/listing-price-fix.php --id=1334 --sell-price=85000000 --apply
 *   php tools/listing-price-fix.php --id=1348 --estimated-value=500000000 --apply
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$args    = array_slice($argv, 1);
$apply   = in_array('--apply', $args, true);
$ids     = [];
$newSell = null; // null یعنی دست‌نزن
$newVal  = null;

foreach ($args as $a) {
    if (str_starts_with($a, '--id=')) {
        $piece = (int) trim(substr($a, 5));
        if ($piece > 0) {
            $ids[] = $piece;
        }
    } elseif (str_starts_with($a, '--sell-price=')) {
        $newSell = (int) preg_replace('/\D/', '', substr($a, 13));
    } elseif (str_starts_with($a, '--estimated-value=')) {
        $newVal = (int) preg_replace('/\D/', '', substr($a, 18));
    }
}
$ids = array_values(array_unique($ids));

if ($ids === []) {
    fwrite(STDERR, "خطا: حداقل یک «--id=» لازم است.\n");
    exit(1);
}
if ($newSell === null && $newVal === null) {
    fwrite(STDERR, "خطا: یکی از «--sell-price=» یا «--estimated-value=» لازم است.\n");
    exit(1);
}
foreach (['sell_price' => $newSell, 'estimated_value' => $newVal] as $field => $val) {
    if ($val !== null && $val < 0) {
        fwrite(STDERR, "خطا: مقدار «{$field}» نمی‌تواند منفی باشد.\n");
        exit(1);
    }
}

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
    fwrite(STDERR, "اتصال به دیتابیس ناموفق بود: " . $e->getMessage() . "\n");
    exit(1);
}

$fmt = static function ($n): string {
    return number_format((float) $n, 0, '.', ',');
};

echo $apply
    ? "حالت اعمال (--apply)\n"
    : "حالت آزمایشی (dry-run) — برای اعمال «--apply» بزنید\n";
echo "\n";

// ستون‌هایی که قرار است به‌روزرسانی شوند
$setFields = [];
if ($newSell !== null) { $setFields['sell_price'] = $newSell; }
if ($newVal  !== null) { $setFields['estimated_value'] = $newVal; }

$select = $pdo->prepare(
    'SELECT id, title, listing_mode, sell_price, estimated_value FROM listings WHERE id = ?'
);
$update = $pdo->prepare(
    'UPDATE listings SET ' . implode(', ', array_map(fn($f) => "{$f} = ?", array_keys($setFields))) . ' WHERE id = ?'
);

$planned = 0;
$appliedCount = 0;
$missing = [];

foreach ($ids as $id) {
    $select->execute([$id]);
    $row = $select->fetch();
    if (!$row) {
        $missing[] = $id;
        continue;
    }

    $mode = (string) ($row['listing_mode'] ?? 'swap');
    $displayedField = ($mode === 'sell' && (float) $row['sell_price'] > 0) ? 'sell_price' : 'estimated_value';

    $title = mb_substr((string) ($row['title'] ?? ''), 0, 48);
    echo "[#{$id}] «{$title}» | mode={$mode} | ستونِ نمایش: {$displayedField}\n";
    echo '    قبل: sell_price=' . $fmt($row['sell_price']) . ' | estimated_value=' . $fmt($row['estimated_value']) . "\n";
    echo '    بعد: ';
    $afterParts = [];
    foreach ($setFields as $f => $v) {
        $afterParts[] = "{$f}=" . $fmt($v);
    }
    echo implode(' | ', $afterParts) . "\n";

    $planned++;
    if ($apply) {
        $update->execute([...array_values($setFields), $id]);
        $appliedCount++;
    }
    echo "\n";
}

if ($missing !== []) {
    echo 'آگهی‌های یافت‌نشده: ' . implode('، ', $missing) . "\n\n";
}

echo $apply
    ? "اعمال‌شده: {$appliedCount} | یافت‌نشده: " . count($missing) . "\n"
    : "پیشنهاد تغییر: {$planned} | یافت‌نشده: " . count($missing) . "\n";

if (!$apply) {
    echo "\nاین فقط پیش‌نمایش است؛ برای اعمال واقعی «--apply» را اضافه کنید.\n";
}
