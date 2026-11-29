<?php
/**
 * seo-baseline.php — ثبت «مبنا» از وضعیت آدرس‌های سایت‌مپ روی سایت اصلی.
 *
 * هدف: پیش از دیپلوی یک اسنپ‌شات از وضعیت همهٔ آدرس‌های sitemap.php و سایت‌مپ وبلاگ
 * گرفته می‌شود تا بعد از انتشار با همان خروجی مقایسه شود.
 *
 * اجرا:
 *   php tools/seo-baseline.php --out=docs/audit/seo-baseline-YYYY-MM-DD.txt
 *
 * گزینه‌ها:
 *   --base=URL   پیش‌فرض https://swaapin.ir
 *   --out=PATH   مسیر فایل خروجی (پیش‌فرض docs/audit/seo-baseline-<date>.txt)
 *   --timeout=N  تایم‌اوت هر درخواست به ثانیه (پیش‌فرض 15)
 *
 * بدون هیچ وابستگی خارجی؛ فقط از توابع استاندارد PHP استفاده می‌کند.
 */

$opts = getopt('', ['base::', 'out::', 'timeout::']);
$base    = rtrim($opts['base'] ?? 'https://swaapin.ir', '/');
$timeout = max(3, (int)($opts['timeout'] ?? 15));
$out     = $opts['out'] ?? (__DIR__ . '/../docs/audit/seo-baseline-' . date('Y-m-d') . '.txt');

/** یک درخواست GET بدون دنبال‌کردن ریدایرکت؛ خروجی: [status, headers, body]. */
function baseline_get(string $url, int $timeout): array
{
    $ctx = stream_context_create([
        'http' => [
            'method'          => 'GET',
            'timeout'         => $timeout,
            'follow_location' => 0,
            'ignore_errors'   => true,
            'header'          => "User-Agent: SwaapinSEOBaseline/1.0\r\nAccept: */*\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    $headers = [];
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $i => $line) {
            if ($i === 0 && preg_match('#HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int)$m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
    }
    return [$status, $headers, (string)$body];
}

/** استخراج همهٔ <loc> یک سند XML. */
function baseline_locs(string $xml): array
{
    if (!preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#u', $xml, $m)) {
        return [];
    }
    return array_values(array_unique($m[1]));
}

$isSitemapIndex = static fn(string $xml): bool => str_contains($xml, '<sitemapindex');

// ۱) جمع‌آوری فرزند-سایت‌مپ‌ها از ایندکس اصلی و ایندکس وبلاگ (با بازگشت یک‌سطحی).
$seeds = [$base . '/sitemap.xml', $base . '/blog/sitemap_index.xml'];
$childSitemaps = [];
foreach ($seeds as $seed) {
    [$st, , $body] = baseline_get($seed, $timeout);
    fwrite(STDERR, sprintf("index %-45s -> %d\n", $seed, $st));
    if ($st === 200) {
        foreach (baseline_locs($body) as $loc) {
            $childSitemaps[$loc] = true;
        }
    }
}

// ۲) استخراج آدرس صفحات از هر فرزند-سایت‌مپ؛ اگر خودش ایندکس بود، یک‌سطح پایین‌تر می‌رویم.
$pages = [];
foreach (array_keys($childSitemaps) as $sm) {
    [$st, , $body] = baseline_get($sm, $timeout);
    fwrite(STDERR, sprintf("  sitemap %-45s -> %d\n", $sm, $st));
    if ($st !== 200) {
        $pages["[sitemap-error:$st] $sm"] = true;
        continue;
    }
    if ($isSitemapIndex($body)) {
        foreach (baseline_locs($body) as $nested) {
            [$st2, , $body2] = baseline_get($nested, $timeout);
            fwrite(STDERR, sprintf("    nested %-41s -> %d\n", $nested, $st2));
            foreach (baseline_locs($body2) as $u) {
                $pages[$u] = true;
            }
        }
    } else {
        foreach (baseline_locs($body) as $u) {
            $pages[$u] = true;
        }
    }
}

// ۳) ثبت وضعیت HTTP هر آدرس.
$lines   = [];
$summary = ['200' => 0, 'redirect' => 0, 'noindex?' => 0, 'error' => 0];
$seen200 = [];
foreach (array_keys($pages) as $url) {
    if (str_starts_with($url, '[sitemap-error')) {
        $lines[] = sprintf("%-10s\t%s", 'SITEMAP-ERR', substr($url, 15));
        $summary['error']++;
        continue;
    }
    [$st, $hdrs, $body] = baseline_get($url, $timeout);
    $tier = $st >= 300 && $st < 400 ? 'redirect' : ($st === 200 ? '200' : 'error');
    // آدرس‌های ۲۰۰ که noindex دارند نباید در سایت‌مپ باشند.
    if ($st === 200 && stripos($body, 'name="robots"') !== false && stripos($body, 'noindex') !== false) {
        $tier = 'noindex?';
    }
    $summary[$tier] = ($summary[$tier] ?? 0) + 1;
    $lines[] = sprintf("%-10d\t%s", $st, $url);
    if ($st === 200) {
        $seen200[$url] = true;
    }
}

sort($lines, SORT_STRING);

$header = [
    '# SEO baseline snapshot',
    '# generated: ' . date('c'),
    '# base: ' . $base,
    '# sitemaps scanned: ' . count($childSitemaps),
    '# urls: ' . count($pages),
    '# summary: 200=' . $summary['200']
        . ' redirect=' . $summary['redirect']
        . ' noindex200=' . $summary['noindex?']
        . ' error=' . $summary['error'],
    '# format: <http_status>\t<url>',
    '',
];

$dir = dirname($out);
if (!is_dir($dir)) {
    @mkdir($dir, 0775, true);
}
file_put_contents($out, implode("\n", array_merge($header, $lines, [''])) );
fwrite(STDERR, "\nBaseline written: $out\n" . implode(' ', $header[4] ? [$header[4]] : []) . "\n");
echo $out . PHP_EOL;
