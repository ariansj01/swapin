<?php
/**
 * سواپین — نمونه‌گیری ممیزی «بازار مرجع قیمت» (فقط‌خواندنی / dry-run).
 *
 * مرحله‌ی ۱ فاز پاک‌سازی: قبل از هر قاعده، داده را نگاه می‌کنیم. این ابزار هیچ‌چیز را
 * تغییر نمی‌دهد و فقط SELECT می‌زند. خروجی (بدون اطلاعات شخصی؛ شماره/ایمیل ماسک می‌شود):
 *   ۱) ۲۰ آگهی گران (> آستانه) و ۲۰ آگهی ارزان (< آستانه): عنوان/قیمت/منبع/مدل + علت محتمل
 *   ۲) جمع‌بندی علت‌های محتمل (واحد؟ لوازم؟ طرح؟ نمادین؟ چند-مدلی؟)
 *   ۳) جدول واحد پول به تفکیک منبع + ارجاع به فیلد/ثابت کرالر
 *   ۴) ۱۵ آگهی «طرح/کپی» و ۱۵ آگهی iphone 17/18
 *   ۵) وضعیت ستون‌های زمانی (وجود تاریخ برای آگهی‌های بدون سن)
 *
 * اجرا (روی سرور، یوزر read-only):
 *   php tools/sample-market-comps.php
 *   php tools/sample-market-comps.php --group=mobile-phones --json
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/estimate/config.php';
require_once __DIR__ . '/../includes/market/db.php';
require_once __DIR__ . '/../includes/market/retriever.php';

$group = 'mobile-phones';
$json  = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        sample_print_help();
        exit(0);
    }
    if ($arg === '--json') {
        $json = true;
        continue;
    }
    if (preg_match('/^--group=(.+)$/s', $arg, $m)) {
        $group = trim($m[1]);
        continue;
    }
    fwrite(STDERR, 'آرگومان نامعتبر: ' . $arg . PHP_EOL);
    exit(2);
}

$allowed = ['mobile-phones', 'cars', 'real-estate'];
if (!in_array($group, $allowed, true)) {
    fwrite(STDERR, '✗ دسته‌ی نامعتبر: ' . $group . '   (مجاز: ' . implode(', ', $allowed) . ')' . PHP_EOL);
    exit(2);
}

try {
    $pdo = market_db_pdo();
    $pdo->query('SELECT 1')->fetchColumn();
} catch (Throwable $e) {
    fwrite(STDERR, '✗ اتصال به دیتابیس بازار ناموفق: ' . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, '  این ابزار فقط‌خواندنی است؛ روی سروری اجرا کن که «' . market_db_name() . '» را دارد.' . PHP_EOL);
    exit(1);
}

$stmt = $pdo->prepare(
    'SELECT source, ad_id, title, price, currency, attributes,
            posted_at, listed_at, bumped_at, scraped_at, first_seen_at, updated_at
     FROM `market_comps`
     WHERE category_group = ?
     LIMIT 20000'
);
$stmt->execute([$group]);
$rows = $stmt->fetchAll();

$cfg = [
    'high_min' => (int) swaapin_estimate_cfg('subcategories.mobile.sample.high_price_min', 500000000),
    'low_max'  => (int) swaapin_estimate_cfg('subcategories.mobile.sample.low_price_max', 2000000),
    'high_n'   => (int) swaapin_estimate_cfg('subcategories.mobile.sample.high_count', 20),
    'low_n'    => (int) swaapin_estimate_cfg('subcategories.mobile.sample.low_count', 20),
    'rep_n'    => (int) swaapin_estimate_cfg('subcategories.mobile.sample.replica_count', 15),
    'fut_n'    => (int) swaapin_estimate_cfg('subcategories.mobile.sample.future_count', 15),
    'replica'  => (array) swaapin_estimate_cfg('subcategories.mobile.replica_keywords', []),
    'accessory' => (array) swaapin_estimate_cfg('subcategories.mobile.accessory_keywords', []),
    'future_re' => (string) swaapin_estimate_cfg('subcategories.mobile.future_model_regex', ''),
];

$out = ['group' => $group, 'rows' => count($rows)];
$out['unit_by_source']  = sample_unit_table($rows);
$out['high_priced']     = sample_price_slice($rows, 'high', $cfg);
$out['low_priced']      = sample_price_slice($rows, 'low', $cfg);
$out['cause_summary']   = sample_cause_summary($rows, $cfg);
$out['replica_samples'] = sample_keyword_rows($rows, $cfg['replica'], $cfg['rep_n']);
$out['future_samples']  = sample_regex_rows($rows, $cfg['future_re'], $cfg['fut_n']);
$out['time_columns']    = sample_time_columns($rows);

if ($json) {
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

sample_print_report($out, $cfg);
exit(0);

/* ─────────────────────────────── محاسبه ─────────────────────────────── */

/** @param list<array<string,mixed>> $rows @return array<string,mixed> */
function sample_unit_table(array $rows): array
{
    $bySrc = [];
    foreach ($rows as $r) {
        $src = (string) ($r['source'] ?? '?');
        $price = (int) ($r['price'] ?? 0);
        if (!isset($bySrc[$src])) {
            $bySrc[$src] = ['prices' => [], 'empty_currency' => 0, 'n' => 0, 'mult1000' => 0];
        }
        $bySrc[$src]['n']++;
        if (trim((string) ($r['currency'] ?? '')) === '') {
            $bySrc[$src]['empty_currency']++;
        }
        if ($price > 0) {
            $bySrc[$src]['prices'][] = $price;
            if ($price % 1000 === 0) {
                $bySrc[$src]['mult1000']++;
            }
        }
    }

    $out = [];
    foreach ($bySrc as $src => $d) {
        $prices = $d['prices'];
        sort($prices);
        $stats = market_prices_stats($prices);
        $nPrice = count($prices);
        $out[] = [
            'source' => $src,
            'n' => $d['n'],
            'n_price' => $nPrice,
            'min' => (int) ($stats['min'] ?? 0),
            'p25' => (int) ($stats['p25'] ?? 0),
            'median' => (int) ($stats['med'] ?? 0),
            'p75' => (int) ($stats['p75'] ?? 0),
            'max' => (int) ($stats['max'] ?? 0),
            'pct_mult1000' => $nPrice ? (int) round($d['mult1000'] / $nPrice * 100) : 0,
            'pct_empty_currency' => $d['n'] ? (int) round($d['empty_currency'] / $d['n'] * 100) : 0,
        ];
    }
    usort($out, static fn(array $a, array $b): int => $b['n'] <=> $a['n']);
    return $out;
}

/**
 * برش قیمتی بالا/پایین با علت محتمل هر ردیف.
 *
 * @param list<array<string,mixed>> $rows
 * @param array<string,mixed> $cfg
 * @return list<array<string,mixed>>
 */
function sample_price_slice(array $rows, string $which, array $cfg): array
{
    $picked = [];
    foreach ($rows as $r) {
        $price = (int) ($r['price'] ?? 0);
        if ($which === 'high' && $price >= $cfg['high_min']) {
            $picked[] = $r;
        } elseif ($which === 'low' && $price > 0 && $price < $cfg['low_max']) {
            $picked[] = $r;
        }
    }
    usort($picked, static function (array $a, array $b) use ($which): int {
        return $which === 'high'
            ? ((int) $b['price'] <=> (int) $a['price'])
            : ((int) $a['price'] <=> (int) $b['price']);
    });
    $limit = $which === 'high' ? $cfg['high_n'] : $cfg['low_n'];

    $out = [];
    foreach (array_slice($picked, 0, $limit) as $r) {
        $price = (int) ($r['price'] ?? 0);
        $title = (string) ($r['title'] ?? '');
        $out[] = [
            'source' => (string) ($r['source'] ?? ''),
            'price' => $price,
            'currency' => (string) ($r['currency'] ?? ''),
            'model' => sample_model_of($r),
            'title' => sample_mask(mb_substr($title, 0, 70)),
            'cause' => sample_cause($price, $title, (string) ($r['currency'] ?? ''), $cfg),
        ];
    }
    return $out;
}

/**
 * جمع‌بندی علت‌های محتمل روی کل دسته.
 *
 * @param list<array<string,mixed>> $rows
 * @param array<string,mixed> $cfg
 * @return array<string,int>
 */
function sample_cause_summary(array $rows, array $cfg): array
{
    $tally = ['unit_suspect' => 0, 'accessory' => 0, 'replica' => 0, 'symbolic_price' => 0, 'aggregator' => 0, 'unclear' => 0];
    foreach ($rows as $r) {
        $c = sample_cause((int) ($r['price'] ?? 0), (string) ($r['title'] ?? ''), (string) ($r['currency'] ?? ''), $cfg);
        $tally[$c] = ($tally[$c] ?? 0) + 1;
    }
    return $tally;
}

/**
 * علت محتمل هر ردیف (اولویت: نمادین > واحد > چند-مدلی > طرح > لوازم > نامشخص).
 *
 * @param array<string,mixed> $cfg
 */
function sample_cause(int $price, string $title, string $currency, array $cfg): string
{
    if ($price <= 0) {
        return 'unclear';
    }
    if (sample_is_symbolic_price($price)) {
        return 'symbolic_price';
    }
    if (sample_is_unit_suspect($price, $currency)) {
        return 'unit_suspect';
    }
    if (market_is_aggregator_title($title)) {
        return 'aggregator';
    }
    $t = market_normalize_text($title);
    if (sample_has_keyword($t, $cfg['replica'])) {
        return 'replica';
    }
    if (sample_has_keyword($t, $cfg['accessory'])) {
        return 'accessory';
    }
    return 'unclear';
}

/** قیمت نمادین: همه‌ی ارقام یکسان یا زیر ۱۰۰ هزار تومان. */
function sample_is_symbolic_price(int $price): bool
{
    if ($price < 100000) {
        return true;
    }
    return (bool) preg_match('/^(\d)\1+$/', (string) $price);
}

/** نشانه‌ی ریالی بودن: برای گوشی غیرواقعی بالاست (≥ ۱ میلیارد تومان) یا مضرب ۱۰۰۰ با مقدار بالا. */
function sample_is_unit_suspect(int $price, string $currency): bool
{
    $cur = mb_strtoupper(trim($currency));
    $looksToman = in_array($cur, ['تومان', 'IRT', 'TOMAN', 'IRMT'], true);
    if ($looksToman) {
        return $price >= 1000000000; // تومان ۱ میلیارد+ برای گوشی غیرواقعی
    }
    return $price >= 1000000000 && $price % 10 === 0;
}

/** @param list<string> $keywords */
function sample_has_keyword(string $normalizedText, array $keywords): bool
{
    foreach ($keywords as $kw) {
        $k = market_normalize_text((string) $kw);
        if ($k !== '' && str_contains($normalizedText, $k)) {
            return true;
        }
    }
    return false;
}

/** @param list<array<string,mixed>> $rows @param list<string> $keywords @return list<array<string,mixed>> */
function sample_keyword_rows(array $rows, array $keywords, int $limit): array
{
    $out = [];
    foreach ($rows as $r) {
        $title = (string) ($r['title'] ?? '');
        if (sample_has_keyword(market_normalize_text($title), $keywords)) {
            $out[] = [
                'source' => (string) ($r['source'] ?? ''),
                'price' => (int) ($r['price'] ?? 0),
                'model' => sample_model_of($r),
                'title' => sample_mask(mb_substr($title, 0, 70)),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
    }
    return $out;
}

/** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
function sample_regex_rows(array $rows, string $regex, int $limit): array
{
    if ($regex === '') {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $title = (string) ($r['title'] ?? '');
        $probe = market_normalize_text($title);
        if (preg_match($regex, $probe) || preg_match($regex, $title)) {
            $out[] = [
                'source' => (string) ($r['source'] ?? ''),
                'price' => (int) ($r['price'] ?? 0),
                'model' => sample_model_of($r),
                'title' => sample_mask(mb_substr($title, 0, 70)),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
    }
    return $out;
}

/**
 * وضعیت پرشدن ستون‌های زمانی.
 *
 * @param list<array<string,mixed>> $rows
 * @return array<string,array{non_null:int,sample:string}>
 */
function sample_time_columns(array $rows): array
{
    $cols = ['posted_at', 'listed_at', 'bumped_at', 'scraped_at', 'first_seen_at', 'updated_at'];
    $out = [];
    foreach ($cols as $c) {
        $nonNull = 0;
        $sample = '';
        foreach ($rows as $r) {
            $v = $r[$c] ?? null;
            if ($v !== null && trim((string) $v) !== '') {
                $nonNull++;
                if ($sample === '') {
                    $sample = (string) $v;
                }
            }
        }
        $out[$c] = ['non_null' => $nonNull, 'sample' => $sample];
    }
    return $out;
}

/** کلید «مدل» برای خوانایی گزارش (تقریبی؛ نرمال‌سازی دقیق در فاز بعد). */
function sample_model_of(array $r): string
{
    $attrs = [];
    $raw = $r['attributes'] ?? null;
    if (is_string($raw) && $raw !== '') {
        $d = json_decode($raw, true);
        if (is_array($d)) {
            $attrs = $d;
        }
    }
    foreach (['برند و مدل', 'برند و مدل گوشی', 'brand', 'model'] as $k) {
        if (!empty($attrs[$k])) {
            $v = is_array($attrs[$k]) ? implode(' ', array_map('strval', $attrs[$k])) : (string) $attrs[$k];
            return sample_mask(mb_substr(market_normalize_text($v), 0, 40));
        }
    }
    return sample_mask(mb_substr(market_normalize_text((string) ($r['title'] ?? '')), 0, 40));
}

/** حذف اطلاعات شخصی: شماره‌ی موبایل، ارقام ۱۰+ رقمی پشت‌سرهم، ایمیل. */
function sample_mask(string $s): string
{
    $s = preg_replace('/\b0?9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}\b/u', '[حذف‌شده]', $s) ?? $s;
    $s = preg_replace('/[\p{L}0-9._%+\-]+@[\p{L}0-9.\-]+\.[\p{L}]{2,}/u', '[ایمیل]', $s) ?? $s;
    $s = preg_replace('/[0-9۰-۹]{10,}/u', '[عددحذف‌شده]', $s) ?? $s;
    return $s;
}

/* ─────────────────────────────── چاپ گزارش ─────────────────────────────── */

/** @param array<string,mixed> $d @param array<string,mixed> $cfg */
function sample_print_report(array $d, array $cfg): void
{
    echo 'سواپین — نمونه‌گیری ممیزی (فقط‌خواندنی) | دسته: ' . $d['group'] . ' | ردیف: ' . number_format((int) $d['rows']) . PHP_EOL;
    echo str_repeat('─', 78) . PHP_EOL;

    echo PHP_EOL . '◆ بند ۳ — واحد پول به تفکیک منبع' . PHP_EOL;
    printf("  %-10s %5s %14s %14s %14s %14s %9s %9s\n", 'منبع', 'n', 'min', 'median', 'p75', 'max', '٪مضرب۱۰۰۰', '٪currencyخالی');
    foreach ($d['unit_by_source'] as $u) {
        printf(
            "  %-10s %5d %14s %14s %14s %14s %8d٪ %8d٪\n",
            $u['source'],
            $u['n'],
            number_format($u['min']),
            number_format($u['median']),
            number_format($u['p75']),
            number_format($u['max']),
            $u['pct_mult1000'],
            $u['pct_empty_currency']
        );
    }
    echo '  ↳ کد کرالر: market_norm_price() در includes/market/db.php — فقط اگر currency ∈ {IRR,RIAL,ریال}' . PHP_EOL;
    echo '    باشد ریال→تومان تقسیم بر ۱۰ می‌کند؛ وگرنه عدد را دست‌نخورده ذخیره می‌کند.' . PHP_EOL;

    echo PHP_EOL . '◆ بند ۲ — جمع‌بندی علت‌های محتمل (کل دسته)' . PHP_EOL;
    $labels = [
        'unit_suspect' => 'واحد مشکوک (ریال?)',
        'accessory' => 'لوازم جانبی',
        'replica' => 'طرح/کپی',
        'symbolic_price' => 'نمادین/توافقی',
        'aggregator' => 'چند-مدلی',
        'unclear' => 'نامشخص',
    ];
    foreach ($d['cause_summary'] as $k => $n) {
        echo '  ' . str_pad($labels[$k] ?? $k, 22) . ': ' . number_format((int) $n) . PHP_EOL;
    }

    sample_print_rows('بند ۱ — گران‌ترین‌ها (≥ ' . number_format($cfg['high_min']) . ' تومان)', $d['high_priced'], true);
    sample_print_rows('بند ۱ — ارزان‌ترین‌ها (< ' . number_format($cfg['low_max']) . ' تومان)', $d['low_priced'], true);
    sample_print_rows('بند ۴ — نمونه‌ی «طرح/کپی»', $d['replica_samples'], false);
    sample_print_rows('بند ۴ — نمونه‌ی iphone 17/18', $d['future_samples'], false);

    echo PHP_EOL . '◆ بند ۵ — وضعیت ستون‌های زمانی (وجود تاریخ برای آگهی‌های بدون سن)' . PHP_EOL;
    printf("  %-16s %10s   %s\n", 'ستون', 'غیرnull', 'نمونه');
    foreach ($d['time_columns'] as $col => $info) {
        printf("  %-16s %10d   %s\n", $col, $info['non_null'], $info['sample']);
    }
}

/** @param list<array<string,mixed>> $rows */
function sample_print_rows(string $title, array $rows, bool $withCause): void
{
    echo PHP_EOL . '◆ ' . $title . ' (' . count($rows) . ' مورد)' . PHP_EOL;
    if ($rows === []) {
        echo '  (موردی یافت نشد)' . PHP_EOL;
        return;
    }
    $i = 0;
    foreach ($rows as $r) {
        $i++;
        $line = sprintf('  %2d) %-8s %14s  %-22s  %s', $i, $r['source'], number_format((int) $r['price']), mb_substr((string) $r['model'], 0, 22), $r['title']);
        if ($withCause) {
            $line .= '   ← ' . $r['cause'];
        }
        echo $line . PHP_EOL;
    }
}

function sample_print_help(): void
{
    echo <<<TXT
ابزار نمونه‌گیری ممیزی (فقط‌خواندنی) — سواپین

استفاده:
  php tools/sample-market-comps.php [--group=mobile-phones|cars|real-estate] [--json]

این ابزار هیچ‌چیز را تغییر نمی‌دهد و فقط SELECT می‌زند.

TXT;
}
