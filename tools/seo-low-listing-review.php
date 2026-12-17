<?php
/**
 * seo-low-listing-review.php — فهرست بازبینی صفحات ایندکس‌پذیرِ کم‌آگهی (سند — تغییر ۳)
 *
 * برای هر صفحهٔ ایندکس‌پذیری که «موجودی واقعی» آن زیر آستانه افت کرده، یک ردیف
 * بازبینی می‌سازد: URL، تعداد آگهی واقعی، مدت افت (روزهای متوالی زیر آستانه) و
 * دادهٔ سرچ کنسول (در صورت ایمپورت). ستون `decision` خالی است تا تیم سئو برای هر
 * URL تصمیم «noindex / canonical به والد / حفظ صفحه» را ثبت کند.
 *
 * تصمیم پیشنهادی فقط بر پایهٔ شمارش واقعی و نبود ترافیک است؛ هرگز از روی آگهی
 * تکمیلی (fallback) یا شمارش خام گرفته نمی‌شود.
 *
 * اجرا:
 *   php tools/seo-low-listing-review.php
 *   php tools/seo-low-listing-review.php --gsc=storage/gsc-pages.csv
 *   php tools/seo-low-listing-review.php --out=docs/audit/seo-low-listing-review-2026-12-15.csv
 *   php tools/seo-low-listing-review.php --min-days=60 --max-days=90
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/sitemap_lib.php';
require_once __DIR__ . '/../includes/seo_inventory.php';

$gscFile  = '';
$outFile  = dirname(__DIR__) . '/docs/audit/seo-low-listing-review-' . date('Y-m-d') . '.csv';
$minDays  = function_exists('swaapin_low_listing_review_min_days') ? swaapin_low_listing_review_min_days() : 60;
$maxDays  = function_exists('swaapin_low_listing_review_max_days') ? swaapin_low_listing_review_max_days() : 90;
$override = [];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo "فهرست بازبینی صفحات ایندکس‌پذیر کم‌آگهی\n"
            . "  --gsc=FILE        ایمپورت CSV سرچ کنسول (url,clicks,impressions)\n"
            . "  --out=FILE        مسیر خروجی CSV\n"
            . "  --min-days=N      کف بازهٔ بازبینی (روز)\n"
            . "  --max-days=N      سقف بازهٔ بازبینی (روز)\n";
        exit(0);
    }
    if (preg_match('/^--gsc=(.*)$/s', $arg, $m)) { $gscFile = $m[1]; continue; }
    if (preg_match('/^--out=(.*)$/s', $arg, $m)) { $outFile = $m[1]; continue; }
    if (preg_match('/^--min-days=(\d+)$/', $arg, $m)) { $override['min'] = (int) $m[1]; continue; }
    if (preg_match('/^--max-days=(\d+)$/', $arg, $m)) { $override['max'] = (int) $m[1]; continue; }
    fwrite(STDERR, "آرگومان ناشناخته: {$arg}" . PHP_EOL);
    exit(2);
}

$threshold = function_exists('swaapin_low_listing_real_threshold') ? swaapin_low_listing_real_threshold() : 2;
$indexed   = function_exists('seo_indexed_paths') ? seo_indexed_paths() : [];
$latest    = swaapin_inventory_latest();

// ── ایمپورت دادهٔ سرچ کنسول (اختیاری) ────────────────────────────────────────
$gsc = [];
if ($gscFile !== '') {
    if (!is_file($gscFile)) {
        fwrite(STDERR, "فایل سرچ کنسول یافت نشد: {$gscFile}" . PHP_EOL);
        exit(1);
    }
    $fh = fopen($gscFile, 'r');
    if ($fh) {
        $urlIdx = $clkIdx = $impIdx = null;
        $first  = true;
        while (($row = fgetcsv($fh)) !== false) {
            if ($first) {
                $first = false;
                $lower = array_map(static fn($c) => mb_strtolower(trim((string) $c)), $row);
                foreach ($lower as $i => $c) {
                    if ($urlIdx === null && preg_match('/page|url|آدرس|صفحه/u', $c)) { $urlIdx = $i; }
                    if ($clkIdx === null && preg_match('/click|کلیک/u', $c)) { $clkIdx = $i; }
                    if ($impIdx === null && preg_match('/impression|نمایش|ایمپرشن/u', $c)) { $impIdx = $i; }
                }
                if ($urlIdx !== null) {
                    continue; // سطر سرصفحه
                }
                // بدون سرصفحه: فرض [url, clicks, impressions]
                $urlIdx = 0; $clkIdx = 1; $impIdx = 2;
            }
            $urlRaw = (string) ($row[$urlIdx] ?? '');
            $path   = (string) parse_url($urlRaw, PHP_URL_PATH);
            if ($path === '') { continue; }
            $gsc[$path] = [
                'clicks'      => (int) ($row[$clkIdx] ?? 0),
                'impressions' => (int) ($row[$impIdx] ?? 0),
            ];
        }
        fclose($fh);
    }
    echo 'سرچ کنسول: ' . count($gsc) . ' آدرس ایمپورت شد.' . PHP_EOL;
}

// ── ساخت فهرست بازبینی ───────────────────────────────────────────────────────
$rows = [];
foreach ($latest as $path => $info) {
    $real = (int) ($info['real_count'] ?? 0);
    if ($real >= $threshold) {
        continue;
    }
    $isIndexable = isset($indexed[$path])
        || (function_exists('seo_is_legacy_destination_path') && seo_is_legacy_destination_path($path));
    if (!$isIndexable) {
        continue;
    }
    $lowDays = swaapin_inventory_low_streak($path, $threshold);
    $imp     = (int) ($gsc[$path]['impressions'] ?? 0);
    $clk     = (int) ($gsc[$path]['clicks'] ?? 0);
    $inWindow = ($lowDays >= $minDays && $lowDays <= $maxDays);
    $suggested = '';
    if ($inWindow && $imp === 0) {
        $suggested = 'noindex یا canonical به والد (نبود ترافیک + افت متوالی)';
    } elseif ($inWindow) {
        $suggested = 'بررسی دستی (افت موجودی در بازه اما ترافیک دارد)';
    } else {
        $suggested = 'در انتظار تکمیل بازهٔ بازبینی';
    }
    $rows[] = [
        'url'         => rtrim(APP_URL, '/') . $path,
        'path'        => $path,
        'real_count'  => $real,
        'low_days'    => $lowDays,
        'impressions' => $imp,
        'clicks'      => $clk,
        'in_window'   => $inWindow ? 'yes' : 'no',
        'suggested'   => $suggested,
        'decision'    => '',
    ];
}

usort($rows, static fn($a, $b) => $b['low_days'] <=> $a['low_days']);

// ── نوشتن CSV ────────────────────────────────────────────────────────────────
$dir = dirname($outFile);
if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
$fh = fopen($outFile, 'w');
fwrite($fh, "\xEF\xBB\xBF"); // BOM برای اکسل فارسی
fputcsv($fh, ['url', 'path', 'real_count', 'low_days', 'gsc_impressions', 'gsc_clicks', 'in_window(' . $minDays . '-' . $maxDays . 'd)', 'suggested', 'decision(noindex|canonical-to-parent|keep)']);
foreach ($rows as $r) {
    fputcsv($fh, [$r['url'], $r['path'], $r['real_count'], $r['low_days'], $r['impressions'], $r['clicks'], $r['in_window'], $r['suggested'], $r['decision']]);
}
fclose($fh);

echo 'آستانهٔ موجودی واقعی: ' . $threshold . '   |   بازهٔ بازبینی: ' . $minDays . ' تا ' . $maxDays . ' روز' . PHP_EOL;
echo 'ردیف‌های بازبینی: ' . count($rows) . '   |   در بازه: '
    . count(array_filter($rows, static fn($r) => $r['in_window'] === 'yes')) . PHP_EOL;
echo '✔ خروجی: ' . $outFile . PHP_EOL;

exit(0);
