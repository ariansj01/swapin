<?php
/**
 * سواپین — ممیزی داده‌ی «بازار مرجع قیمت» (فقط‌خواندنی / dry-run).
 *
 * این ابزار هیچ‌چیز را تغییر نمی‌دهد؛ فقط آمار پوشش داده را گزارش می‌کند تا قبل از
 * بازطراحی تخمین قیمت بدانیم داده‌ی هر دسته (خصوصاً موبایل) چقدر و چقدر تمیز است:
 *   - تعداد ردیف و پوشش (قیمت / توضیحات / attributes)
 *   - توزیع قیمت (میانه/چارک‌ها) و نرخ تکراری
 *   - سن آگهی‌ها (برای وزن‌دهی زمانی)
 *   - پوشش هر «مدل» و فهرست مدل‌های کم‌داده (صف کرال)
 *   - فراوانی کلیدهای attributes
 *
 * اجرا (از ریشه‌ی پروژه، ترجیحاً روی سرور با یوزر read-only دیتابیس):
 *   php tools/audit-data.php                          # هر سه دسته
 *   php tools/audit-data.php --group=mobile-phones    # فقط موبایل (پایلوت)
 *   php tools/audit-data.php --group=mobile-phones --top=40 --thin=5
 *   php tools/audit-data.php --json                   # خروجی JSON
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/market/db.php';
require_once __DIR__ . '/../includes/market/retriever.php';

$allGroups = ['mobile-phones', 'cars', 'real-estate'];
$groups    = $allGroups;
$groupArg  = '';
$top       = 30;
$thin      = 5;
$json      = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        audit_print_help();
        exit(0);
    }
    if ($arg === '--json') {
        $json = true;
        continue;
    }
    if (preg_match('/^--([a-zA-Z-]+)(?:=(.*))?$/s', $arg, $m)) {
        $val = trim($m[2] ?? '');
        switch ($m[1]) {
            case 'group': $groupArg = $val; break;
            case 'top':   $top      = max(1, min(500, (int) $val)); break;
            case 'thin':  $thin     = max(1, min(100, (int) $val)); break;
            default:
                fwrite(STDERR, 'گزینه‌ی ناشناخته: --' . $m[1] . PHP_EOL);
                exit(2);
        }
        continue;
    }
    fwrite(STDERR, 'آرگومان نامعتبر: ' . $arg . PHP_EOL);
    exit(2);
}

if ($groupArg !== '') {
    if (!in_array($groupArg, $allGroups, true)) {
        fwrite(STDERR, '✗ دسته‌ی نامعتبر: ' . $groupArg . '   (مجاز: ' . implode(', ', $allGroups) . ')' . PHP_EOL);
        exit(2);
    }
    $groups = [$groupArg];
}

// اتصال فقط‌خواندنی
try {
    $pdo = market_db_pdo();
    $pdo->query('SELECT 1')->fetchColumn();
} catch (Throwable $e) {
    fwrite(STDERR, '✗ اتصال به دیتابیس بازار ناموفق: ' . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, '  این ابزار فقط‌خواندنی است؛ آن را روی سروری اجرا کن که دیتابیس «' . market_db_name() . '» را دارد.' . PHP_EOL);
    exit(1);
}

if (!$json) {
    echo 'دیتابیس بازار: ' . market_db_name() . ' @ ' . market_db_host() . PHP_EOL;
    echo 'حالت: فقط‌خواندنی (dry-run) — هیچ تغییری اعمال نمی‌شود' . PHP_EOL;
    echo str_repeat('─', 72) . PHP_EOL;
}

$report = ['db' => market_db_name(), 'generated_at' => gmdate('c'), 'groups' => []];
foreach ($groups as $group) {
    $data = audit_run_group($pdo, $group, $top, $thin);
    $report['groups'][$group] = $data;
    if (!$json) {
        audit_print_group($data, $top, $thin);
    }
}

if ($json) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
}

exit(0);

/* ─────────────────────────────── منطق ممیزی ─────────────────────────────── */

/**
 * ممیزی یک دسته‌ی اصلی. فقط SELECT، بدون هیچ نوشتن.
 *
 * @return array<string,mixed>
 */
function audit_run_group(PDO $pdo, string $group, int $top, int $thin): array
{
    $out = ['group' => $group, 'label' => market_group_label($group), 'rows' => 0];

    try {
        $stmt = $pdo->prepare(
            'SELECT source, ad_id, title, price, city, category_slug, category_name,
                    attributes, posted_at, description
             FROM `market_comps`
             WHERE category_group = ?
             LIMIT 20000'
        );
        $stmt->execute([$group]);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        $out['error'] = 'query_failed';
        return $out;
    }

    $total = count($rows);
    $out['rows'] = $total;
    if ($total === 0) {
        return $out;
    }

    $withPrice = 0;
    $withDesc  = 0;
    $withAttrs = 0;
    $aggregators = 0;
    $sourceFreq  = [];
    $attrKeyFreq = [];
    $priceList   = [];
    $dupIndex    = [];
    $ages        = ['<=7' => 0, '<=30' => 0, '<=90' => 0, '<=365' => 0, '>365' => 0, 'unknown' => 0];
    $models      = [];
    $now         = time();

    foreach ($rows as $r) {
        $title = (string) ($r['title'] ?? '');
        $price = (int) ($r['price'] ?? 0);

        if ($price > 0) {
            $withPrice++;
            $priceList[] = $price;
        }
        if (trim((string) ($r['description'] ?? '')) !== '') {
            $withDesc++;
        }

        $src = (string) ($r['source'] ?? '');
        if ($src !== '') {
            $sourceFreq[$src] = ($sourceFreq[$src] ?? 0) + 1;
        }

        if (function_exists('market_is_aggregator_title') && market_is_aggregator_title($title)) {
            $aggregators++;
        }

        $attrs = audit_decode_attrs($r['attributes'] ?? null);
        if ($attrs !== []) {
            $withAttrs++;
            foreach (array_keys($attrs) as $k) {
                $k = (string) $k;
                $attrKeyFreq[$k] = ($attrKeyFreq[$k] ?? 0) + 1;
            }
        }

        $ages[audit_age_bucket((string) ($r['posted_at'] ?? ''), $now)]++;

        $mk = audit_model_key($attrs, $title);
        if ($mk !== '') {
            if (!isset($models[$mk])) {
                $models[$mk] = ['n' => 0, 'prices' => [], 'storage' => 0, 'battery' => 0, 'sample' => $title];
            }
            $models[$mk]['n']++;
            if ($price > 0) {
                $models[$mk]['prices'][] = $price;
            }
            if (audit_has_storage($attrs, $title)) {
                $models[$mk]['storage']++;
            }
            if (audit_has_battery($attrs, $title)) {
                $models[$mk]['battery']++;
            }
        }

        if ($title !== '') {
            $sig = md5(market_normalize_text($title) . '|' . $price);
            $dupIndex[$sig] = ($dupIndex[$sig] ?? 0) + 1;
        }
    }

    sort($priceList);
    $stats = function_exists('market_prices_stats') ? market_prices_stats($priceList) : ['n' => count($priceList)];
    arsort($attrKeyFreq);
    arsort($sourceFreq);

    $dupGroups = 0;
    $dupRows   = 0;
    foreach ($dupIndex as $c) {
        if ($c > 1) {
            $dupGroups++;
            $dupRows += $c;
        }
    }

    $modelRows = [];
    foreach ($models as $key => $m) {
        $pr = $m['prices'];
        sort($pr);
        $modelRows[] = [
            'model'       => $key,
            'n'           => $m['n'],
            'median_price' => $pr !== [] ? audit_median($pr) : 0,
            'storage_cov' => $m['n'] > 0 ? (int) round($m['storage'] / $m['n'] * 100) : 0,
            'battery_cov' => $m['n'] > 0 ? (int) round($m['battery'] / $m['n'] * 100) : 0,
            'sample'      => mb_substr($m['sample'], 0, 70),
        ];
    }
    usort($modelRows, static fn(array $a, array $b): int => $b['n'] <=> $a['n']);

    $coverable = array_values(array_filter($modelRows, static fn(array $m): bool => $m['n'] >= $thin));
    $thinList  = array_values(array_filter($modelRows, static fn(array $m): bool => $m['n'] < $thin));

    $out['coverage'] = [
        'with_price'       => $withPrice,
        'with_description' => $withDesc,
        'with_attributes'  => $withAttrs,
        'aggregators'      => $aggregators,
    ];
    $out['price']      = $stats;
    $out['age_days']   = $ages;
    $out['sources']    = $sourceFreq;
    $out['attr_keys']  = $attrKeyFreq;
    $out['duplicates'] = [
        'groups' => $dupGroups,
        'rows'   => $dupRows,
        'rate'   => $total > 0 ? round($dupRows / $total * 100, 1) : 0.0,
    ];
    $out['models_total']     = count($modelRows);
    $out['models_coverable'] = count($coverable);
    $out['models_thin']      = count($thinList);
    $out['models']           = array_slice($modelRows, 0, $top);
    $out['thin_models']      = $thinList;

    return $out;
}

/** رنگ/برچسب سن آگهی بر حسب روز. */
function audit_age_bucket(string $postedAt, int $now): string
{
    if ($postedAt === '') {
        return 'unknown';
    }
    $ts = strtotime($postedAt);
    if ($ts === false) {
        return 'unknown';
    }
    $d = (int) floor(($now - $ts) / 86400);
    if ($d <= 7)   return '<=7';
    if ($d <= 30)  return '<=30';
    if ($d <= 90)  return '<=90';
    if ($d <= 365) return '<=365';
    return '>365';
}

/** @return array<string,mixed> */
function audit_decode_attrs(mixed $raw): array
{
    if (is_string($raw) && $raw !== '') {
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }
    return is_array($raw) ? $raw : [];
}

/**
 * کلید «مدل» برای گروه‌بندی پوشش: اول از ویژگی «برند و مدل»، در نبودش از عنوان.
 * تقریبی است؛ هدف ممیزی پوشش است نه نرمال‌سازی دقیق (آن در فاز بعد می‌آید).
 */
function audit_model_key(array $attrs, string $title): string
{
    foreach (['برند و مدل', 'برند و مدل گوشی', 'brand', 'model'] as $k) {
        if (!empty($attrs[$k])) {
            $v = is_array($attrs[$k]) ? implode(' ', array_map('strval', $attrs[$k])) : (string) $attrs[$k];
            $n = audit_model_norm($v);
            if ($n !== '') {
                return $n;
            }
        }
    }
    return audit_model_norm($title);
}

/** نرمال‌سازی رشته‌ی مدل: حذف ظرفیت حافظه و واژه‌های پرت. */
function audit_model_norm(string $s): string
{
    $s = market_normalize_text($s);
    // ظرفیت حافظه: «۲۵۶ گیگابایت» / «256» / «1 ترابایت»
    $s = preg_replace('/\b\d{2,4}\s*(?:گیگابایت|گیگ|gb|g|ترابایت|tb)\b/u', ' ', $s) ?? $s;
    $s = preg_replace('/\b(?:32|64|128|256|512|1024)\b/u', ' ', $s) ?? $s;

    static $stop = [
        'گوشی', 'موبایل', 'دستگاه', 'کارکرده', 'نو', 'درحد', 'حد', 'خط', 'خش', 'تمیز',
        'سالم', 'اصلی', 'اصل', 'مایل', 'معاوضه', 'فروش', 'با', 'و', 'بدون', 'دارد',
        'تست', 'گارانتی', 'بیمه', 'حافظه', 'داخلی', 'رنگ', 'مشکی', 'سفید', 'طلایی',
        'نقره‌ای', 'آبی', 'سبز', 'خاکستری', 'گیگ', 'گیگابایت',
    ];
    $parts = preg_split('/\s+/u', trim($s)) ?: [];
    $out = [];
    foreach ($parts as $p) {
        if ($p === '' || in_array($p, $stop, true)) {
            continue;
        }
        $out[] = $p;
        if (count($out) >= 5) {
            break;
        }
    }
    return implode(' ', $out);
}

/** آیا آگهی/ویژگی‌ها نشانه‌ی ظرفیت حافظه دارند؟ */
function audit_has_storage(array $attrs, string $title): bool
{
    foreach (array_keys($attrs) as $k) {
        if (str_contains((string) $k, 'حافظه') || str_contains((string) $k, 'ظرفیت')) {
            return true;
        }
    }
    return (bool) preg_match('/\b\d{2,4}\s*(?:گیگابایت|گیگ|gb)\b/u', market_normalize_text($title));
}

/** آیا آگهی/ویژگی‌ها نشانه‌ی سلامت باتری دارند؟ */
function audit_has_battery(array $attrs, string $title): bool
{
    foreach (array_keys($attrs) as $k) {
        if (str_contains((string) $k, 'باتری')) {
            return true;
        }
    }
    return (bool) preg_match('/\b(?:سلامت|درصد)\s*باتری\b|باتری/u', market_normalize_text($title));
}

/** میانه‌ی یک لیست مرتب‌شده‌ی صحیح. */
function audit_median(array $sorted): int
{
    $n = count($sorted);
    if ($n === 0) {
        return 0;
    }
    $mid = intdiv($n, 2);
    return $n % 2 ? (int) $sorted[$mid] : (int) round(($sorted[$mid - 1] + $sorted[$mid]) / 2);
}

/* ─────────────────────────────── چاپ گزارش ─────────────────────────────── */

/** @param array<string,mixed> $d */
function audit_print_group(array $d, int $top, int $thin): void
{
    echo PHP_EOL . '● ' . $d['group'] . ' (' . $d['label'] . ')' . PHP_EOL;

    if (isset($d['error'])) {
        echo '  ✗ خطا در خواندن داده: ' . $d['error'] . PHP_EOL;
        return;
    }
    $total = (int) $d['rows'];
    if ($total === 0) {
        echo '  → هیچ ردیفی ندارد.' . PHP_EOL;
        return;
    }

    $c = $d['coverage'];
    $pct = static fn(int $n): string => $total > 0 ? round($n / $total * 100) . '٪' : '0٪';
    echo '  ردیف: ' . number_format($total)
        . ' | قیمت‌دار: ' . number_format($c['with_price']) . ' (' . $pct($c['with_price']) . ')'
        . ' | توضیحات: ' . number_format($c['with_description']) . ' (' . $pct($c['with_description']) . ')'
        . ' | attributes: ' . number_format($c['with_attributes']) . ' (' . $pct($c['with_attributes']) . ')'
        . ' | aggregator: ' . number_format($c['aggregators']) . PHP_EOL;

    $p = $d['price'];
    if (($p['n'] ?? 0) > 0) {
        echo '  قیمت (تومان): میانه ' . number_format((int) $p['med'])
            . ' | p25 ' . number_format((int) $p['p25'])
            . ' | p75 ' . number_format((int) $p['p75'])
            . ' | min ' . number_format((int) $p['min'])
            . ' | max ' . number_format((int) $p['max']) . PHP_EOL;
    }

    $dup = $d['duplicates'];
    echo '  تکراری (عنوان+قیمت یکسان): ' . number_format((int) $dup['rows']) . ' ردیف در '
        . number_format((int) $dup['groups']) . ' گروه (' . $dup['rate'] . '٪)' . PHP_EOL;

    $a = $d['age_days'];
    echo '  سن آگهی (روز): ≤۷:' . $a['<=7'] . ' | ≤۳۰:' . $a['<=30'] . ' | ≤۹۰:' . $a['<=90']
        . ' | ≤۳۶۵:' . $a['<=365'] . ' | >۳۶۵:' . $a['>365'] . ' | نامعلوم:' . $a['unknown'] . PHP_EOL;

    if (!empty($d['sources'])) {
        $srcParts = [];
        foreach ($d['sources'] as $s => $n) {
            $srcParts[] = $s . ': ' . $n;
        }
        echo '  منابع: ' . implode(' | ', array_slice($srcParts, 0, 8)) . PHP_EOL;
    }

    echo '  مدل‌ها: کل ' . number_format((int) $d['models_total'])
        . ' | پوشش‌کافی (≥' . $thin . '): ' . number_format((int) $d['models_coverable'])
        . ' | کم‌داده (<' . $thin . '): ' . number_format((int) $d['models_thin']) . PHP_EOL;

    echo PHP_EOL . '  ── پوشش مدل‌ها (برتر) ──' . PHP_EOL;
    if (empty($d['models'])) {
        echo '    (مدلی شناسایی نشد)' . PHP_EOL;
    }
    foreach ($d['models'] as $i => $m) {
        $flag = $m['n'] >= $thin ? '✓' : '·';
        printf(
            "  %s %2d) %-34s n=%-4d میانه=%-14s حافظه=%d٪ باتری=%d٪\n",
            $flag,
            $i + 1,
            mb_substr((string) $m['model'], 0, 34),
            (int) $m['n'],
            number_format((int) $m['median_price']),
            (int) $m['storage_cov'],
            (int) $m['battery_cov']
        );
    }

    if (!empty($d['thin_models'])) {
        echo PHP_EOL . '  ── مدل‌های کم‌داده (صف کرال) ──' . PHP_EOL;
        $preview = array_slice($d['thin_models'], 0, 40);
        $names = array_map(static fn(array $m): string => $m['model'] . '(' . $m['n'] . ')', $preview);
        echo '    ' . implode('  |  ', $names) . PHP_EOL;
        $rest = count($d['thin_models']) - count($preview);
        if ($rest > 0) {
            echo '    … و ' . $rest . ' مدل کم‌داده‌ی دیگر' . PHP_EOL;
        }
    }

    if (!empty($d['attr_keys'])) {
        echo PHP_EOL . '  ── کلیدهای attributes (برتر) ──' . PHP_EOL;
        $i = 0;
        foreach ($d['attr_keys'] as $k => $n) {
            if ($i >= 20) {
                break;
            }
            echo '    ' . $k . ': ' . number_format((int) $n) . ' (' . $pct((int) $n) . ')' . PHP_EOL;
            $i++;
        }
    }
}

function audit_print_help(): void
{
    echo <<<TXT
ابزار ممیزی (فقط‌خواندنی) داده‌ی بازار مرجع قیمت — سواپین

استفاده:
  php tools/audit-data.php [گزینه‌ها]

گزینه‌ها:
  --group=NAME   فقط یک دسته (mobile-phones | cars | real-estate). پیش‌فرض: هر سه
  --top=N        تعداد مدل‌های نمایش‌داده‌شده در جدول برتر (پیش‌فرض: 30)
  --thin=N       آستانه‌ی «کم‌داده» بر حسب تعداد نمونه (پیش‌فرض: 5)
  --json         خروجی JSON به‌جای گزارش متنی
  --help         همین راهنما

این ابزار هیچ‌چیز را تغییر نمی‌دهد و فقط SELECT می‌زند. برای اجرا روی سرور، از یوزر
read-only دیتابیس استفاده کن.

TXT;
}
