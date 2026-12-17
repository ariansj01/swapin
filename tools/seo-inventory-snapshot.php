<?php
/**
 * seo-inventory-snapshot.php — ثبت روزانهٔ «موجودی واقعی» همهٔ صفحات لیستی
 *
 * برای هر مسیر لیستی (مکان، مکان×دسته، برند/مدل، فروشگاه، لندینگ معاوضه) موجودی
 * واقعی محاسبه و در جدول `seo_inventory_snapshots` ذخیره می‌شود. این تاریخچه مبنای
 * محاسبهٔ «مدت افت موجودی» در فهرست بازبینی کم‌آگهی است.
 *
 * اجرا (پیشنهاد: یک بار در روز با cron):
 *   php tools/seo-inventory-snapshot.php              # پیش‌نمایش (خلاصه)
 *   php tools/seo-inventory-snapshot.php --apply       # ثبت واقعی
 *   php tools/seo-inventory-snapshot.php --apply --date=2026-12-15
 *   php tools/seo-inventory-snapshot.php --apply --quiet
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/sitemap_lib.php';
require_once __DIR__ . '/../includes/seo_inventory.php';

$apply = false;
$quiet = false;
$date  = date('Y-m-d');

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "ثبت اسنپ‌شات روزانهٔ موجودی واقعی صفحات لیستی\n"
            . "  --apply            ثبت واقعی (پیش‌فرض: dry-run)\n"
            . "  --date=YYYY-MM-DD  تاریخ اسنپ‌شات (پیش‌فرض امروز)\n"
            . "  --quiet            خروجی کم\n";
        exit(0);
    }
    if ($arg === '--apply') { $apply = true; continue; }
    if ($arg === '--quiet') { $quiet = true; continue; }
    if (preg_match('/^--date=(\d{4}-\d{2}-\d{2})$/', $arg, $m)) { $date = $m[1]; continue; }
    fwrite(STDERR, "آرگومان ناشناخته: {$arg}" . PHP_EOL);
    exit(2);
}

$paths = swaapin_inventory_list_paths();
$total = count($paths);
$low   = 0;
$min   = function_exists('swaapin_min_listings_for_index') ? swaapin_min_listings_for_index() : 6;
foreach ($paths as $c) {
    if ((int) $c < $min) { $low++; }
}

echo 'تاریخ اسنپ‌شات: ' . $date . '   |   محیط: ' . ($apply ? 'اعمال واقعی' : 'dry-run') . PHP_EOL;
echo 'مسیرهای لیستی: ' . $total . '   |   زیر آستانه (' . $min . '): ' . $low . PHP_EOL;

if (!$apply) {
    echo '(برای ثبت واقعی --apply اضافه کنید)' . PHP_EOL;
    if (!$quiet) {
        $i = 0;
        foreach ($paths as $p => $c) {
            echo '  ' . $p . ' => ' . $c . PHP_EOL;
            if (++$i >= 40) { echo '  … (' . ($total - 40) . ' مورد دیگر)' . PHP_EOL; break; }
        }
    }
    exit(0);
}

$written = swaapin_inventory_record($paths, $date);
echo '✔ ثبت شد: ' . $written . ' ردیف در seo_inventory_snapshots' . PHP_EOL;
exit(0);
