<?php
/**
 * سواپین — ویرایش مشخصاتِ فنیِ آگهی (listing_attrs) — پیش‌فرض dry-run
 *
 * هدف: اصلاح مقادیرِ اتربیوت‌های یک آگهی، بدون دست‌زدن به قیمتِ اصلی
 * (sell_price / estimated_value با ابزار listing-price-fix اصلاح می‌شوند).
 *
 * دو حالت:
 *   --set=کلید=مقدار    مقدارِ یک اتربیوت مشخص را تنظیم می‌کند (تکرارشدنی).
 *   --nightly=مبلغ      هر اتربیوتی که مقدارش الگوی «… تومان / شب» دارد، عددش
 *                       با این مبلغ (ارقام و جداکنندهٔ فارسی) بازنویسی می‌شود.
 *
 * گزینه‌ها:
 *   --id=1348           شناسهٔ آگهی (تکرارشدنی).
 *   --apply             اعمال واقعی (بدون آن فقط پیش‌نمایش).
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/listing-attrs-fix.php --id=1348 --nightly=5700000
 *   php tools/listing-attrs-fix.php --id=1348 --nightly=5700000 --apply
 *   php tools/listing-attrs-fix.php --id=1348 --set="طبقه=دوم" --apply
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
$sets    = [];   // کلید => مقدار (تنظیم دستی)
$nightly = null; // مبلغ شبانه

foreach ($args as $a) {
    if (str_starts_with($a, '--id=')) {
        $n = (int) trim(substr($a, 5));
        if ($n > 0) {
            $ids[] = $n;
        }
    } elseif (str_starts_with($a, '--set=')) {
        $pair = substr($a, 6);
        $pos  = mb_strpos($pair, '=');
        if ($pos !== false) {
            $k = trim(mb_substr($pair, 0, $pos));
            $v = trim(mb_substr($pair, $pos + 1));
            if ($k !== '') {
                $sets[$k] = $v;
            }
        }
    } elseif (str_starts_with($a, '--nightly=')) {
        $nightly = (float) preg_replace('/[^\d.]/', '', substr($a, 10));
    }
}
$ids = array_values(array_unique($ids));

if ($ids === []) {
    fwrite(STDERR, "خطا: حداقل یک «--id=» لازم است.\n");
    exit(1);
}
if ($sets === [] && $nightly === null) {
    fwrite(STDERR, "خطا: یکی از «--set=» یا «--nightly=» لازم است.\n");
    exit(1);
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

/** ارقام لاتین → فارسی */
function la_fa_digits(string $s): string
{
    return str_replace(
        ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
        $s
    );
}

/** مبلغ با جداکنندهٔ هزارگان و ارقام فارسی، مثل «۵,۷۰۰,۰۰۰» */
function la_money(float $n): string
{
    return la_fa_digits(number_format($n, 0, '.', ','));
}

echo $apply
    ? "حالت اعمال (--apply)\n"
    : "حالت آزمایشی (dry-run) — برای اعمال «--apply» بزنید\n";
echo 'DB: ' . $dbName . "\n\n";

$select = $pdo->prepare('SELECT id, title, listing_attrs FROM listings WHERE id = ?');
$update = $pdo->prepare('UPDATE listings SET listing_attrs = ? WHERE id = ?');

$total = 0;

foreach ($ids as $id) {
    $select->execute([$id]);
    $row = $select->fetch();
    if (!$row) {
        echo "[#{$id}] یافت نشد.\n\n";
        continue;
    }

    $attrs = json_decode((string) ($row['listing_attrs'] ?? ''), true);
    if (!is_array($attrs)) {
        $attrs = [];
    }

    $title = mb_substr((string) ($row['title'] ?? ''), 0, 42);
    echo "[#{$id}] «{$title}»\n";

    $changed = [];

    // ۱) تنظیم دستیِ کلید=مقدار
    foreach ($sets as $k => $v) {
        if (!array_key_exists($k, $attrs)) {
            echo "    ⚠ کلید «{$k}» در این آگهی نیست (رد شد).\n";
            continue;
        }
        $old = (string) $attrs[$k];
        if ($old === $v) {
            continue;
        }
        $attrs[$k]         = $v;
        $changed[(string) $k] = [$old, $v];
    }

    // ۲) قاعدهٔ شبانه: هر مقدارِ «… تومان / شب» با مبلغ داده‌شده بازنویسی شود
    if ($nightly !== null) {
        $newVal = la_money($nightly) . ' تومان / شب';
        foreach ($attrs as $k => $v) {
            $vs = (string) $v;
            if (!preg_match('/^[۰-۹0-9٬,]+\s*تومان\s*\/\s*شب/u', $vs)) {
                continue;
            }
            if ($vs === $newVal) {
                continue;
            }
            $attrs[$k]            = $newVal;
            $changed[(string) $k] = [$vs, $newVal];
        }
    }

    if ($changed === []) {
        echo "    چیزی برای تغییر نیست.\n\n";
        continue;
    }

    foreach ($changed as $k => [$old, $new]) {
        echo "    «{$k}»: «{$old}» → «{$new}»\n";
    }

    if ($apply) {
        $update->execute([json_encode($attrs, JSON_UNESCAPED_UNICODE), $id]);
        $total += count($changed);
        echo "    ✓ اعمال شد (" . count($changed) . " مورد).\n";
    }
    echo "\n";
}

echo $apply
    ? "اعمال‌شده: {$total} مقدار.\n"
    : "این فقط پیش‌نمایش است؛ برای اعمال «--apply» را اضافه کنید.\n";
