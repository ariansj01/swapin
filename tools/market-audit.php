<?php
/**
 * سواپین — ممیزی ویژگی‌های آگهی‌های جمع‌آوری‌شده (پیش از دیپلوی)
 *
 * فایل market_data.json را می‌خواند و برای هر دسته نشان می‌دهد:
 *   - تعداد آگهی‌ها
 *   - فراوانی کلیدهای ویژگی (چند آگهی هر ویژگی را دارند)
 *   - نمونه‌ی مقادیر
 *
 * اجرا:
 *   php tools/market-audit.php
 *   php tools/market-audit.php --in=storage/crawl-20261227
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

$in = dirname(__DIR__) . '/market_deploy/market_data.json';
$srcFilter = '';
$dump = 0;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--in=(.+)$/u', $arg, $m)) {
        $p = $m[1];
        $in = is_file($p) ? $p : rtrim($p, '/\\') . '/market_data.json';
    } elseif (preg_match('/^--source=(.+)$/u', $arg, $m)) {
        $srcFilter = trim($m[1]);
    } elseif (preg_match('/^--dump=(\d+)$/u', $arg, $m)) {
        $dump = (int) $m[1];
    }
}

if (!is_file($in)) {
    fwrite(STDERR, "فایل پیدا نشد: $in" . PHP_EOL);
    exit(1);
}

$data = json_decode((string) file_get_contents($in), true);
$records = is_array($data['records'] ?? null) ? $data['records'] : [];

$groups = [];
foreach ($records as $r) {
    if ($srcFilter !== '' && (string) ($r['source'] ?? '') !== $srcFilter) { continue; }
    $g = (string) ($r['category_group'] ?? '?');
    $groups[$g][] = $r;
}
ksort($groups);

echo 'فایل: ' . $in . PHP_EOL;
echo 'کل آگهی: ' . count($records) . ($srcFilter !== '' ? "   (فیلتر منبع: $srcFilter)" : '') . PHP_EOL;

foreach ($groups as $g => $rows) {
    $n = count($rows);
    $keyCount = [];
    $keySamples = [];
    foreach ($rows as $r) {
        $attrs = $r['attributes'] ?? [];
        if ($attrs instanceof stdClass) { $attrs = (array) $attrs; }
        if (!is_array($attrs)) { continue; }
        foreach ($attrs as $k => $v) {
            $k = (string) $k;
            $keyCount[$k] = ($keyCount[$k] ?? 0) + 1;
            $vv = is_scalar($v) ? trim((string) $v) : json_encode($v, JSON_UNESCAPED_UNICODE);
            if ($vv !== '' && !isset($keySamples[$k])) { $keySamples[$k] = mb_substr($vv, 0, 40); }
        }
    }
    arsort($keyCount);

    echo PHP_EOL . str_repeat('─', 70) . PHP_EOL;
    echo "▶ $g   ($n آگهی)" . PHP_EOL;
    foreach ($keyCount as $k => $c) {
        $pct = (int) round($c * 100 / max(1, $n));
        printf("   %-24s %3d/%d  (%d%%)   %s\n", $k, $c, $n, $pct, $keySamples[$k] ?? '');
    }
    if ($keyCount === []) {
        echo '   (هیچ ویژگی‌ای ثبت نشده)' . PHP_EOL;
    }

    if ($dump > 0) {
        echo '   ── نمونه‌ها ──' . PHP_EOL;
        foreach (array_slice($rows, 0, $dump) as $r) {
            $attrs = $r['attributes'] ?? [];
            if ($attrs instanceof stdClass) { $attrs = (array) $attrs; }
            echo '   • title: ' . mb_substr((string) ($r['title'] ?? ''), 0, 60) . PHP_EOL;
            echo '     path : ' . mb_substr((string) ($r['category_path'] ?? ''), 0, 80) . PHP_EOL;
            echo '     name : ' . (string) ($r['category_name'] ?? '') . PHP_EOL;
            echo '     attrs: ' . mb_substr(json_encode($attrs, JSON_UNESCAPED_UNICODE), 0, 160) . PHP_EOL;
        }
    }
}
echo PHP_EOL;
