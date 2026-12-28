<?php
/**
 * سواپین — خروجی‌گیری «داده‌ی مرجع قیمت» برای دیپلوی روی سرور
 *
 * فایل‌های خام جمع‌آوری‌شده در storage/market_raw/{source}/{category}/*.json را می‌خواند و:
 *   ۱) یک فایل JSON یکجا (market_data.json) با همه‌ی آگهی‌ها می‌سازد
 *      (هر رکورد شامل منبع، دسته، قیمت، مشخصات و مسیر تصاویر لوکال).
 *   ۲) تصاویر آگهی‌ها را دانلود می‌کند در images/{source}/{category}/{ad_id}/NN.ext
 *   ۳) یک کپی «آماده‌ی ایمپورت» از فایل‌های خام می‌سازد در raw/{source}/{category}/*.json
 *      تا روی سرور با market-import.php مستقیماً ایمپورت شود.
 *
 * اجرا (از ریشه‌ی پروژه):
 *   php tools/market-export.php
 *   php tools/market-export.php --in=storage/crawl-20261227 --out=market_deploy
 *   php tools/market-export.php --no-images       # فقط JSON و کپی خام
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

$ROOT = dirname(__DIR__);

$in          = $ROOT . '/storage/market_raw';
$out         = $ROOT . '/market_deploy';
$sources     = ['divar', 'sheypoor'];
$wantImages  = true;
$imgLimit    = 0;      // 0 = همه‌ی تصاویر هر آگهی
$concurrency = 8;
$copyRaw     = true;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') { print_help(); exit(0); }
    if ($arg === '--no-images')   { $wantImages = false; continue; }
    if ($arg === '--no-raw-copy') { $copyRaw   = false; continue; }
    if (preg_match('/^--([a-zA-Z-]+)(?:=(.*))?$/s', $arg, $m)) {
        $v = $m[2] ?? '';
        switch ($m[1]) {
            case 'in':          $in = rtrim($v, "/\\"); break;
            case 'out':         $out = rtrim($v, "/\\"); break;
            case 'sources':     $sources = array_values(array_filter(array_map('trim', explode(',', $v)))); break;
            case 'img-limit':   $imgLimit = max(0, (int) $v); break;
            case 'concurrency': $concurrency = max(1, min(16, (int) $v)); break;
            default:
                fwrite(STDERR, "گزینه‌ی ناشناخته: --{$m[1]}" . PHP_EOL);
                exit(2);
        }
        continue;
    }
    fwrite(STDERR, "آرگومان نامعتبر: $arg" . PHP_EOL);
    exit(2);
}

if (!is_dir($in)) {
    fwrite(STDERR, "پوشه‌ی ورودی یافت نشد: {$in}" . PHP_EOL);
    exit(1);
}

@mkdir($out, 0775, true);
@mkdir($out . '/images', 0775, true);

$records  = [];   // key: source|ad_id
$imgJobs  = [];   // list of [url, absDest, relPath]
$filesOk  = 0;
$filesBad = 0;

foreach ($sources as $source) {
    $base = $in . '/' . $source;
    if (!is_dir($base)) { continue; }
    foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $catDir) {
        $group = basename($catDir);
        foreach (glob($catDir . '/*.json') ?: [] as $file) {
            $json = json_decode((string) @file_get_contents($file), true);
            if (!is_array($json) || !isset($json['dataset']) || !is_array($json['dataset'])) {
                $filesBad++;
                continue;
            }
            $filesOk++;
            foreach ($json['dataset'] as $it) {
                if (!is_array($it)) { continue; }
                $rec = build_record($it, $source, $group);
                if ($rec === null) { continue; }
                $key = $rec['source'] . '|' . $rec['ad_id'];
                $records[$key] = $rec;
            }
        }
    }
}

// ساخت کارهای دانلود تصویر (با احترام به imgLimit)
if ($wantImages) {
    foreach ($records as $key => $rec) {
        $urls = $rec['images'];
        if ($imgLimit > 0) { $urls = array_slice($urls, 0, $imgLimit); }
        foreach ($urls as $i => $u) {
            $ext  = guess_ext($u);
            $rel  = 'images/' . $rec['source'] . '/' . $rec['category_group'] . '/' . $rec['ad_id'] . '/' . $i . '.' . $ext;
            $dest = $out . '/' . $rel;
            $records[$key]['local_images'][] = $rel;
            $imgJobs[] = [$u, $dest, $rel];
        }
        if (!isset($records[$key]['local_images'])) {
            $records[$key]['local_images'] = [];
        }
    }
}

echo 'فایل‌های خوانده‌شده: ' . $filesOk . ($filesBad ? ' (نامعتبر: ' . $filesBad . ')' : '') . PHP_EOL;
echo 'آگهی یکتا: ' . count($records) . PHP_EOL;
echo 'تصاویر برای دانلود: ' . count($imgJobs) . PHP_EOL;

// کپی خام آماده‌ی ایمپورت
if ($copyRaw) {
    $rawOut = $out . '/raw';
    if (is_dir($rawOut)) { rrmdir($rawOut); }
    @mkdir($rawOut, 0775, true);
    foreach ($sources as $source) {
        $base = $in . '/' . $source;
        if (!is_dir($base)) { continue; }
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $catDir) {
            $destDir = $rawOut . '/' . $source . '/' . basename($catDir);
            @mkdir($destDir, 0775, true);
            foreach (glob($catDir . '/*.json') ?: [] as $f) {
                @copy($f, $destDir . '/' . basename($f));
            }
        }
    }
    echo 'کپی خام آماده‌ی ایمپورت: ' . $rawOut . PHP_EOL;
}

// نوشتن فایل JSON یکجا
$outRecords = array_values($records);

$payload = [
    'exported_at' => date('c'),
    'sources'     => $sources,
    'total'       => count($outRecords),
    'counts'      => count_by_group($outRecords),
    'records'     => $outRecords,
];
$dataFile = $out . '/market_data.json';
if (file_put_contents($dataFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
    fwrite(STDERR, 'نوشتن market_data.json ناموفق بود.' . PHP_EOL);
    exit(1);
}
echo '✓ JSON یکجا: ' . $dataFile . '   (' . round(filesize($dataFile) / 1048576, 2) . ' MB)' . PHP_EOL;

// دانلود تصاویر
if ($wantImages && $imgJobs !== []) {
    echo 'در حال دانلود تصاویر (concurrency=' . $concurrency . ') ...' . PHP_EOL;
    $stat = download_images($imgJobs, $concurrency, $out);
    echo '✓ تصاویر → دانلود‌شده: ' . $stat['ok'] . ' | ناموفق: ' . $stat['fail'] . ' | از قبل موجود: ' . $stat['skip'] . PHP_EOL;
    echo '✓ پوشه‌ی تصاویر: ' . $out . '/images' . PHP_EOL;
}

echo '✓ پایان.' . PHP_EOL;
exit(0);

/** ساخت یک رکورد خروجی از آیتم خام اکتور. */
function build_record(array $it, string $source, string $group): ?array
{
    $adId = trim((string) ($it['adId'] ?? $it['listingId'] ?? $it['productSku'] ?? $it['productId'] ?? $it['offerId'] ?? ''));
    if ($adId === '') { return null; }

    $catRaw = $it['category'] ?? null;
    if ($catRaw === null && isset($it['categoryPath']) && is_array($it['categoryPath'])) {
        $catRaw = implode(' > ', array_map('strval', $it['categoryPath']));
    }
    $slug = '';
    $name = '';
    $path = '';
    if (is_string($catRaw) && trim($catRaw) !== '') {
        $path = trim($catRaw);
        $seg  = array_values(array_filter(array_map('trim', preg_split('/[>|\\/]+/u', $path) ?: []), static fn($s) => $s !== ''));
        $name = $seg !== [] ? (string) end($seg) : '';
    } elseif (is_array($catRaw)) {
        $path = is_array($catRaw['path'] ?? null) ? implode(' / ', array_map('strval', $catRaw['path'])) : '';
        $slug = (string) ($catRaw['slug'] ?? '');
        $name = (string) ($catRaw['nameFa'] ?? '');
    }

    $loc = is_array($it['location'] ?? null) ? $it['location'] : [];
    $imgs = (isset($it['images']) && is_array($it['images']))
        ? array_values(array_filter(array_map('strval', $it['images'])))
        : [];

    return [
        'source'         => $source,
        'category_group' => $group,
        'category_slug'  => $slug,
        'category_name'  => $name,
        'category_path'  => $path,
        'ad_id'          => $adId,
        'url'            => (string) ($it['url'] ?? $it['sourceUrl'] ?? $it['productUrl'] ?? ''),
        'title'          => (string) ($it['title'] ?? ''),
        'price'          => $it['price'] ?? null,
        'price_type'     => (string) ($it['priceType'] ?? $it['listingType'] ?? ''),
        'currency'       => (string) ($it['currency'] ?? ''),
        'deposit'        => $it['deposit'] ?? null,
        'rent'           => $it['rent'] ?? null,
        'city'           => (string) ($it['city'] ?? $it['vendorCity'] ?? $loc['city'] ?? ''),
        'district'       => (string) ($it['district'] ?? ''),
        'lat'            => isset($loc['lat']) ? (float) $loc['lat'] : null,
        'lng'            => isset($loc['lng']) ? (float) $loc['lng'] : null,
        'seller_type'    => (string) ($it['seller']['type'] ?? ''),
        'image_count'    => (int) ($it['imageCount'] ?? count($imgs)),
        'attributes'     => (isset($it['attributes']) && is_array($it['attributes'])) ? $it['attributes'] : new stdClass(),
        'description'    => isset($it['description']) ? (string) $it['description'] : null,
        'posted_at'      => (string) ($it['postedAt'] ?? ''),
        'listed_at'      => (string) ($it['listedAt'] ?? ''),
        'images'         => $imgs,
        'local_images'   => [],
    ];
}

/** شمارش رکوردها به تفکیک دسته‌ی اصلی. */
function count_by_group(array $records): array
{
    $c = [];
    foreach ($records as $r) {
        $g = $r['category_group'] !== '' ? $r['category_group'] : '(نامشخص)';
        $c[$g] = ($c[$g] ?? 0) + 1;
    }
    ksort($c);
    return $c;
}

/** حدس پسوند فایل از URL تصویر. */
function guess_ext(string $url): string
{
    $p = parse_url($url, PHP_URL_PATH) ?: '';
    $e = strtolower(pathinfo($p, PATHINFO_EXTENSION));
    if (in_array($e, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
        return $e === 'jpeg' ? 'jpg' : $e;
    }
    return 'jpg';
}

/** دانلود موازی تصاویر (دسته‌ای با curl_multi + ددلاین سخت و یک پاس تلاش مجدد). */
function download_images(array $jobs, int $conc, string $out): array
{
    $stat = ['ok' => 0, 'fail' => 0, 'skip' => 0];
    $queue = [];
    foreach ($jobs as $j) {
        if (is_file($j[1]) && filesize($j[1]) > 0) { $stat['skip']++; continue; }
        $queue[] = $j;
    }
    if ($queue === []) { return $stat; }

    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0 Safari/537.36';

    // دو پاس: پاس اول همه، پاس دوم فقط ناموفق‌ها.
    for ($pass = 0; $pass < 2; $pass++) {
        if ($queue === []) { break; }
        $failed = [];

        foreach (array_chunk($queue, $conc) as $batch) {
            $mh  = curl_multi_init();
            $chs = [];
            foreach ($batch as [$url, $dest, ]) {
                @mkdir(dirname($dest), 0775, true);
                $fp = @fopen($dest . '.part', 'wb');
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_FILE           => $fp,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 3,
                    CURLOPT_TIMEOUT        => 25,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_USERAGENT      => $ua,
                    CURLOPT_REFERER        => str_contains($url, 'divar') ? 'https://divar.ir/' : 'https://www.sheypoor.com/',
                ]);
                curl_multi_add_handle($mh, $ch);
                $chs[] = ['ch' => $ch, 'url' => $url, 'dest' => $dest, 'fp' => $fp];
            }

            // اجرای دسته با ددلاین سخت تا هیچ‌گاه گیر نکند.
            $deadline = microtime(true) + 60.0;
            do {
                curl_multi_exec($mh, $running);
                if ($running > 0) { curl_multi_select($mh, 0.5); }
            } while ($running > 0 && microtime(true) < $deadline);

            foreach ($chs as $h) {
                $code = (int) curl_getinfo($h['ch'], CURLINFO_HTTP_CODE);
                $err  = curl_errno($h['ch']);
                @fclose($h['fp']);
                $part = $h['dest'] . '.part';
                if ($err === 0 && $code >= 200 && $code < 300 && is_file($part) && filesize($part) > 0) {
                    @rename($part, $h['dest']);
                    $stat['ok']++;
                } else {
                    @unlink($part);
                    if ($pass === 0) { $failed[] = [$h['url'], $h['dest'], null]; }
                    else             { $stat['fail']++; }
                }
                curl_multi_remove_handle($mh, $h['ch']);
                curl_close($h['ch']);
            }
            curl_multi_close($mh);
        }

        $queue = $failed;
        if ($queue !== []) {
            echo '  ↻ تلاش مجدد برای ' . count($queue) . ' تصویر ناموفق...' . PHP_EOL;
            sleep(3);
        }
    }

    return $stat;
}

/** حذف بازگشتی پوشه. */
function rrmdir(string $dir): void
{
    if (!is_dir($dir)) { return; }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') { continue; }
        $p = $dir . '/' . $f;
        is_dir($p) ? rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

function print_help(): void
{
    echo <<<TXT
ابزار خروجی‌گیری داده‌ی مرجع قیمت برای دیپلوی

گزینه‌ها:
  --in=مسیر          پوشه‌ی فایل‌های خام (پیش‌فرض: storage/market_raw)
  --out=مسیر         پوشه‌ی خروجی (پیش‌فرض: market_deploy)
  --sources=a,b      منابع (پیش‌فرض: divar,sheypoor)
  --img-limit=N      حداکثر تصویر هر آگهی (۰ = همه؛ پیش‌فرض: ۰)
  --concurrency=N    تعداد دانلود موازی تصاویر (پیش‌فرض: ۸)
  --no-images        بدون دانلود تصویر
  --no-raw-copy      بدون ساخت کپی خام آماده‌ی ایمپورت
  --help             همین راهنما

TXT;
}
