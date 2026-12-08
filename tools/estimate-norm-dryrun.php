<?php
/**
 * سواپین — Dry-run لایه‌ی Normalization (مرحله ۵) — فقط‌خواندنی / بدون نوشتن در DB.
 *
 * چه می‌کند:
 *   پایپ‌لاین کامل نرمال‌سازی (cleaner → classifier → normalizer) را روی داده‌های ورودی
 *   اجرا می‌کند و گزارش کاملی از لایه‌ی norm تولید می‌کند — بدون هیچ نوشتنی در دیتابیس و
 *   بدون اجرای migration.
 *
 * دو حالت منبع داده:
 *   ۱) Seed (پیش‌فرض):
 *        database/seed/market-import/ads.json  (گروه: mobile-phones)
 *   ۲) دیتابیس واقعی (فقط SELECT):
 *        با ست‌کردن SWAPIN_DRYRUN_DB=1 از جدول market_comps خوانده می‌شود.
 *
 * اجرا:
 *   php tools/estimate-norm-dryrun.php
 *   php tools/estimate-norm-dryrun.php --source=divar --samples=20
 *   php tools/estimate-norm-dryrun.php --json=storage/private/norm-dryrun.json
 *   SWAPIN_DRYRUN_DB=1 php tools/estimate-norm-dryrun.php
 *
 * گزارش‌های تولیدی:
 *   - تعداد کل / قابل‌نرمال‌سازی / Unknown / نامعتبر
 *   - توزیع برند و مدل
 *   - توزیع price_flag
 *   - تعداد Duplicate (تفکیک «تکرار» از «مستقل مشابه»)
 *   - توزیع Data Quality Score
 *   - تعداد رکوردهای با مشخصات ناقص
 *   - نمونه‌های نرمال‌شده + فهرست کامل حذف/نامعتبر + جدول خطاها
 *   - خروجی JSON برای مقایسه‌ی نسخه‌های بعدی
 *
 * قیدها:
 *   - هیچ INSERT/UPDATE و هیچ migration‌ای انجام نمی‌شود.
 *   - جدول market_comps فقط با SELECT خوانده می‌شود.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/module.php';

// ── آرگومان‌ها ───────────────────────────────────────────────────────────────
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z_]+)=(.*)$/', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z_]+)$/', $a, $m)) {
        $opts[$m[1]] = true;
    }
}
$sourceFilter = isset($opts['source']) ? (string) $opts['source'] : '';
$sampleLimit  = isset($opts['samples']) ? max(1, (int) $opts['samples']) : 20;
$topLimit     = isset($opts['top']) ? max(1, (int) $opts['top']) : 25;
$sourceGroup  = isset($opts['group']) ? (string) $opts['group'] : 'mobile-phones';
$jsonPath     = isset($opts['json']) ? (string) $opts['json'] : (__DIR__ . '/../storage/private/estimate-norm-dryrun.json');
$usingDb      = (getenv('SWAPIN_DRYRUN_DB') === '1');

$subcategory  = 'mobile';
$normVersion  = (string) swaapin_estimate_cfg('core.norm_version', '');

// ── خواندن داده (بدون هیچ نوشتنی) ────────────────────────────────────────────
$rawRows = [];
$dataSourceLabel = '';
$dataSourceNote  = '';
$totalInputRows  = 0;

// نمای کلی کل جدول (فقط SELECT/تجمیعی — بدون نوشتن).
$overview = [
    'total'         => 0,
    'by_group'      => [],
    'by_slug'       => [],
    'by_source'     => [],
    'digital_rows'  => 0,
    'digital_rule'  => "گروه/اسلاگ مطابق digit|mobile|tablet|laptop|console|game",
];
$digitalRe = '/digit|mobile|tablet|laptop|console|game/i';

if ($usingDb) {
    // مثل market-import.php: فقط .env خوانده می‌شود (config.php لود نمی‌شود تا مایگریشن خودکار CLI اجرا نشود).
    require_once __DIR__ . '/../includes/load_env.php';
    load_env(__DIR__ . '/../.env');
    require_once __DIR__ . '/../includes/market/db.php';
    $dataSourceLabel = 'DB (market_comps) — فقط SELECT';
    $dataSourceNote  = 'خواندن فقط‌خواندنی از جدول market_comps؛ هیچ نوشتنی انجام نمی‌شود.';
    try {
        $pdo = market_db_pdo();
        $sql = "SELECT id, source, ad_id, url, title, description, price, currency, city,
                       attributes, posted_at, scraped_at, first_seen_at
                  FROM market_comps
                 WHERE category_slug = :g1 OR category_group = :g2";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':g1' => $sourceGroup, ':g2' => $sourceGroup]);
        $dbRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // نمای کلی کل جدول market_comps (تجمیعی، فقط‌خواندنی).
        $overview['total'] = (int) $pdo->query('SELECT COUNT(*) FROM `market_comps`')->fetchColumn();
        foreach ($pdo->query('SELECT `category_group` g, COUNT(*) c FROM `market_comps` GROUP BY `category_group` ORDER BY c DESC') as $r) {
            $overview['by_group'][(string) $r['g']] = (int) $r['c'];
        }
        foreach ($pdo->query('SELECT `category_slug` s, COUNT(*) c FROM `market_comps` GROUP BY `category_slug` ORDER BY c DESC') as $r) {
            $overview['by_slug'][(string) $r['s']] = (int) $r['c'];
        }
        foreach ($pdo->query('SELECT `source` s, COUNT(*) c FROM `market_comps` GROUP BY `source` ORDER BY c DESC') as $r) {
            $overview['by_source'][(string) $r['s']] = (int) $r['c'];
        }
        $overview['digital_rows'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM `market_comps`
              WHERE `category_group` REGEXP 'digit|mobile|tablet|laptop|console|game'
                 OR `category_slug`  REGEXP 'digit|mobile|tablet|laptop|console|game'"
        )->fetchColumn();
    } catch (Throwable $e) {
        fwrite(STDERR, 'خطا: اتصال/خواندن دیتابیس واقعی ناموفق بود — ' . $e->getMessage() . PHP_EOL);
        fwrite(STDERR, 'در این محیط، دیتابیس در دسترس نیست. برای اجرا روی سرور: SWAPIN_DRYRUN_DB=1 php tools/estimate-norm-dryrun.php' . PHP_EOL);
        exit(3);
    }
    foreach ($dbRows as $r) {
        $attrs = [];
        if (!empty($r['attributes'])) {
            $decoded = json_decode((string) $r['attributes'], true);
            if (is_array($decoded)) {
                $attrs = $decoded;
            }
        }
        $rawRows[] = [
            'raw_id'       => (int) $r['id'],
            'ad_id'        => (string) $r['ad_id'],
            'source'       => (string) $r['source'],
            'title'        => (string) $r['title'],
            'description'  => (string) ($r['description'] ?? ''),
            'price'        => $r['price'] !== null ? (int) $r['price'] : null,
            'city'         => (string) ($r['city'] ?? ''),
            'url'          => (string) ($r['url'] ?? ''),
            'posted_at'    => $r['posted_at'] ?? null,
            'scraped_at'   => $r['scraped_at'] ?? null,
            'first_seen_at' => $r['first_seen_at'] ?? null,
            'attrs'        => $attrs,
        ];
    }
    $totalInputRows = count($rawRows);
} else {
    $seedPath = __DIR__ . '/../database/seed/market-import/ads.json';
    $dataSourceLabel = 'SEED (database/seed/market-import/ads.json)';
    if (!is_file($seedPath)) {
        fwrite(STDERR, "فایل seed یافت نشد: {$seedPath}" . PHP_EOL);
        exit(2);
    }
    $json = json_decode((string) file_get_contents($seedPath), true);
    $ads  = is_array($json) && isset($json['ads']) && is_array($json['ads']) ? $json['ads'] : [];
    $totalInputRows = count($ads);
    // نمای کلی seed (همه‌ی گروه‌ها) برای مقایسه با DB واقعی.
    $overview['total'] = count($ads);
    foreach ($ads as $a) {
        $g = (string) ($a['group'] ?? '');
        $overview['by_group'][$g] = ($overview['by_group'][$g] ?? 0) + 1;
        $s = (string) ($a['source'] ?? '');
        $overview['by_source'][$s] = ($overview['by_source'][$s] ?? 0) + 1;
        if (preg_match($digitalRe, $g)) {
            $overview['digital_rows']++;
        }
    }
    arsort($overview['by_group']);
    arsort($overview['by_source']);
    foreach ($ads as $a) {
        if (($a['group'] ?? '') !== $sourceGroup) {
            continue;
        }
        $rawRows[] = [
            'raw_id'       => (string) ($a['ad_id'] ?? ''),
            'ad_id'        => (string) ($a['ad_id'] ?? ''),
            'source'       => (string) ($a['source'] ?? ''),
            'title'        => (string) ($a['title'] ?? ''),
            'description'  => (string) ($a['description'] ?? ''),
            'price'        => isset($a['price']) && $a['price'] !== null ? (int) $a['price'] : null,
            'city'         => (string) ($a['city'] ?? ''),
            'url'          => (string) ($a['url'] ?? ''),
            'posted_at'    => $a['posted_at'] ?? null,
            'scraped_at'   => $a['scraped_at'] ?? null,
            'first_seen_at' => $a['first_seen_at'] ?? null,
            'attrs'        => is_array($a['attrs'] ?? null) ? $a['attrs'] : [],
        ];
    }
    $dataSourceNote = 'دیتابیس زنده در دسترس نیست؛ آمار روی seed است، نه داده‌ی واقعی سرور (~۶۷۰ ردیف).';
}

// فیلتر منبع (اختیاری)
$inputRows = $rawRows;
if ($sourceFilter !== '') {
    $inputRows = array_values(array_filter($inputRows, static fn ($r) => $r['source'] === $sourceFilter));
}

// ── اجرای پایپ‌لاین نرمال‌سازی روی هر ردیف ───────────────────────────────────
$rows = [];
foreach ($inputRows as $raw) {
    $norm = estimate_module_process($subcategory, $raw);
    $rows[] = $norm;
}

// ── کمکی‌ها ─────────────────────────────────────────────────────────────────
$countBy = static function (array $items, string $key): array {
    $out = [];
    foreach ($items as $it) {
        $v = (string) ($it[$key] ?? '');
        $out[$v] = ($out[$v] ?? 0) + 1;
    }
    arsort($out);
    return $out;
};

$completenessWeights = (array) swaapin_estimate_cfg('subcategories.mobile.data_quality.completeness_field_weights', []);
if ($completenessWeights === []) {
    $completenessWeights = array_fill_keys(
        (array) swaapin_estimate_cfg('subcategories.mobile.data_quality.completeness_fields',
            ['brand', 'model', 'storage_gb']),
        1.0
    );
}
$completenessFields = array_map('strval', array_keys($completenessWeights));

$fieldPresent = static function (array $r, string $field): bool {
    $map = [
        'brand'          => $r['brand'] ?? null,
        'model'          => ($r['canonical_model_key'] ?? '') !== '' ? $r['canonical_model_key'] : null,
        'storage_gb'     => $r['storage_gb'] ?? null,
        'ram_gb'         => $r['ram_gb'] ?? null,
        'battery_health' => $r['battery_health'] ?? null,
        'body_condition' => $r['body_condition'] ?? null,
        'city'           => $r['city'] ?? null,
        'condition'      => $r['condition'] ?? null,
    ];
    $v = $map[$field] ?? ($r[$field] ?? null);
    return $v !== null && $v !== '';
};

// ── شمارش‌ها ─────────────────────────────────────────────────────────────────
$total = count($rows);
$normalizable = 0;   // مدل کانونیک قابل‌تشخیص (brand+model)
$modelUnknown = 0;   // مدل کانونیک خالی
$typeUnknown = 0;    // item_type = unknown
$invalidPrice = 0;   // price_flag = invalid
$includedInStats = 0;
$excludedFromStats = 0;
$incomplete = 0;
$dqScores = [];

$dqBuckets = ['0.00-0.20' => 0, '0.20-0.40' => 0, '0.40-0.60' => 0, '0.60-0.80' => 0, '0.80-1.00' => 0];
$missingFieldCounts = array_fill_keys(array_map('strval', $completenessFields), 0);

foreach ($rows as $r) {
    if (($r['canonical_model_key'] ?? '') !== '') {
        $normalizable++;
    } else {
        $modelUnknown++;
    }
    if (($r['item_type'] ?? '') === 'unknown') {
        $typeUnknown++;
    }
    if (($r['price_flag'] ?? '') === 'invalid') {
        $invalidPrice++;
    }
    if ((int) ($r['include_in_stats'] ?? 0) === 1) {
        $includedInStats++;
    } else {
        $excludedFromStats++;
    }

    $dq = (float) ($r['data_quality_score'] ?? 0.0);
    $dqScores[] = $dq;
    if ($dq < 0.20) {
        $dqBuckets['0.00-0.20']++;
    } elseif ($dq < 0.40) {
        $dqBuckets['0.20-0.40']++;
    } elseif ($dq < 0.60) {
        $dqBuckets['0.40-0.60']++;
    } elseif ($dq < 0.80) {
        $dqBuckets['0.60-0.80']++;
    } else {
        $dqBuckets['0.80-1.00']++;
    }

    $complete = true;
    foreach ($completenessFields as $f) {
        if (!$fieldPresent($r, (string) $f)) {
            $missingFieldCounts[(string) $f]++;
            $complete = false;
        }
    }
    if (!$complete) {
        $incomplete++;
    }
}

$avgDq = $dqScores === [] ? 0.0 : array_sum($dqScores) / count($dqScores);
$minDq = $dqScores === [] ? 0.0 : min($dqScores);
$maxDq = $dqScores === [] ? 0.0 : max($dqScores);

// ── تشخیص تکراری (روی cross_dup_key؛ تفکیک «تکرار» از «مستقل مشابه») ─────────
$dupInput = [];
foreach ($rows as $i => $r) {
    $dupInput[] = [
        'source'       => (string) ($r['source'] ?? ''),
        'source_id'    => (string) ($r['source_id'] ?? ''),
        'title_norm'   => (string) ($r['title_norm'] ?? ''),
        'cross_dup_key' => (string) ($r['cross_dup_key'] ?? ''),
    ];
}
$dups = estimate_dup_find_groups($dupInput, 'cross_dup_key');

// ── جدول خطاها/موارد مشکوک ──────────────────────────────────────────────────
$errorRows = [];
foreach ($rows as $r) {
    $reasons = [];
    if (($r['item_type'] ?? '') === 'unknown') {
        $reasons[] = 'نوع نامعلوم';
    }
    if ((float) ($r['classify_confidence'] ?? 0) < 0.6) {
        $reasons[] = 'اطمینان پایین';
    }
    if (($r['item_type'] ?? '') === 'device_original' && (string) ($r['brand'] ?? '') === '') {
        $reasons[] = 'دستگاه بدون برندِ شناخته‌شده';
    }
    if (($r['canonical_model_key'] ?? '') === '' && ($r['item_type'] ?? '') !== 'unknown') {
        $reasons[] = 'مدل کانونیک نامشخص';
    }
    if (($r['price_flag'] ?? '') === 'invalid') {
        $reasons[] = 'قیمت نامعتبر';
    }
    if ((int) ($r['include_in_stats'] ?? 0) === 0 && ($r['price_flag'] ?? '') === 'ok') {
        $reasons[] = 'خارج از آمار با قیمت معتبر (لوازم/قطعه/کپی/معیوب)';
    }
    if ($reasons !== []) {
        $errorRows[] = [
            'source'     => $r['source'] ?? '',
            'title'      => $r['title'] ?? '',
            'item_type'  => $r['item_type'] ?? '',
            'price_flag' => $r['price_flag'] ?? '',
            'confidence' => (float) ($r['classify_confidence'] ?? 0),
            'reasons'    => $reasons,
        ];
    }
}

// ── نمونه‌های نرمال‌شده ─────────────────────────────────────────────────────
$samplePool = array_values(array_filter($rows, static fn ($r) => ($r['canonical_model_key'] ?? '') !== ''));
if ($samplePool === []) {
    $samplePool = $rows;
}
$samples = [];
foreach (array_slice($samplePool, 0, $sampleLimit) as $r) {
    $samples[] = [
        'source'    => $r['source'] ?? '',
        'title'     => $r['title'] ?? '',
        'item_type' => $r['item_type'] ?? '',
        'brand'     => $r['brand'] ?? null,
        'canonical_model_key' => $r['canonical_model_key'] ?? '',
        'storage_gb' => $r['storage_gb'] ?? null,
        'ram_gb'     => $r['ram_gb'] ?? null,
        'battery_health' => $r['battery_health'] ?? null,
        'price_toman' => $r['price_toman'] ?? null,
        'price_flag'  => $r['price_flag'] ?? '',
        'include_in_stats' => (int) ($r['include_in_stats'] ?? 0),
        'data_quality_score' => (float) ($r['data_quality_score'] ?? 0),
        'unknown_reason' => $r['unknown_reason'] ?? '',
    ];
}

// ── فهرست کامل ردیف‌های حذف/نامعتبر ─────────────────────────────────────────
$excludedRows = [];
foreach ($rows as $r) {
    if ((int) ($r['include_in_stats'] ?? 0) === 1) {
        continue;
    }
    $excludedRows[] = [
        'source'      => $r['source'] ?? '',
        'title'       => $r['title'] ?? '',
        'item_type'   => $r['item_type'] ?? '',
        'price_flag'  => $r['price_flag'] ?? '',
        'excluded_reason' => $r['excluded_reason'] ?? '',
        'unknown_reason'  => $r['unknown_reason'] ?? '',
        'price_toman' => $r['price_toman'] ?? null,
    ];
}

$brandDist = $countBy($rows, 'brand');
$sourceDist = $countBy($rows, 'source');
$priceFlagDist = $countBy($rows, 'price_flag');
$typeDist = $countBy($rows, 'item_type');
$exclReasonDist = $countBy($rows, 'excluded_reason');
$modelDist = $countBy($rows, 'canonical_model_key');
$modelDist = array_filter($modelDist, static fn ($k) => $k !== '', ARRAY_FILTER_USE_KEY);

// ── خروجی JSON ──────────────────────────────────────────────────────────────
$report = [
    'meta' => [
        'generated_at'   => date('c'),
        'subcategory'    => $subcategory,
        'norm_version'   => $normVersion,
        'data_source'    => $dataSourceLabel,
        'note'           => $dataSourceNote,
        'source_filter'  => $sourceFilter,
        'source_group'   => $sourceGroup,
        'input_rows_after_filter' => $total,
    ],
    'counts' => [
        'total'              => $total,
        'normalizable'       => $normalizable,
        'model_unknown'      => $modelUnknown,
        'item_type_unknown'  => $typeUnknown,
        'invalid_price'      => $invalidPrice,
        'included_in_stats'  => $includedInStats,
        'excluded_from_stats' => $excludedFromStats,
        'incomplete_specs'   => $incomplete,
    ],
    'table_overview'   => $overview,
    'source'           => $sourceDist,
    'item_type'        => $typeDist,
    'price_flag'       => $priceFlagDist,
    'excluded_reason'  => $exclReasonDist,
    'brand'            => $brandDist,
    'canonical_model_top' => array_slice($modelDist, 0, $topLimit, true),
    'duplicates'       => [
        'duplicate_rows'    => $dups['duplicates'],
        'independent_groups' => $dups['independent_groups'],
        'candidate_groups'  => count($dups['groups']),
    ],
    'data_quality'     => [
        'avg'     => round($avgDq, 4),
        'min'     => round($minDq, 4),
        'max'     => round($maxDq, 4),
        'buckets' => $dqBuckets,
        'missing_fields' => $missingFieldCounts,
    ],
    'samples'          => $samples,
    'excluded_rows'    => $excludedRows,
    'errors'           => $errorRows,
];

$jsonDir = dirname($jsonPath);
if (is_dir($jsonDir)) {
    file_put_contents($jsonPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// ── چاپ گزارش ───────────────────────────────────────────────────────────────
$line = str_repeat('=', 78);
$dash = str_repeat('-', 78);

echo $line . PHP_EOL;
echo 'گزارش Dry-run لایه‌ی Normalization — زیردسته: ' . $subcategory . PHP_EOL;
echo $line . PHP_EOL;
echo 'منبع داده        : ' . $dataSourceLabel . PHP_EOL;
echo 'توجه             : ' . $dataSourceNote . PHP_EOL;
echo 'نسخه‌ی نرمال‌سازی : ' . $normVersion . PHP_EOL;
echo 'کل ردیف ورودی    : ' . $totalInputRows . PHP_EOL;
echo 'ردیف پردازش‌شده   : ' . $total . ($sourceFilter !== '' ? " (فیلتر منبع: {$sourceFilter})" : '') . PHP_EOL;
echo '(هیچ نوشتنی در DB انجام نشد؛ هیچ migration‌ای اجرا نشد.)' . PHP_EOL;
echo $dash . PHP_EOL;

echo '۰) نمای کلی کل جدول market_comps:' . PHP_EOL;
printf("   %-32s %d\n", 'کل رکوردهای جدول', $overview['total']);
printf("   %-32s %d\n", 'رکوردهای دیجیتال (طبق قاعده)', $overview['digital_rows']);
printf("   %-32s %s\n", 'قاعده‌ی دیجیتال', $overview['digital_rule']);
echo '   توزیع گروه (category_group):' . PHP_EOL;
foreach ($overview['by_group'] as $k => $n) {
    printf("      %-26s %d\n", $k === '' ? '(خالی)' : $k, $n);
}
echo '   توزیع اسلاگ (category_slug) — ۱۵ مورد اول:' . PHP_EOL;
$si = 0;
foreach ($overview['by_slug'] as $k => $n) {
    printf("      %-26s %d\n", $k === '' ? '(خالی)' : $k, $n);
    if (++$si >= 15) {
        break;
    }
}
echo '   توزیع منبع (source):' . PHP_EOL;
foreach ($overview['by_source'] as $k => $n) {
    printf("      %-26s %d\n", $k === '' ? '(خالی)' : $k, $n);
}
echo '   منبعِ ردیف‌های پردازش‌شده (موبایل):' . PHP_EOL;
foreach ($sourceDist as $k => $n) {
    printf("      %-26s %d\n", $k === '' ? '(خالی)' : $k, $n);
}
echo $dash . PHP_EOL;

echo '۱) شمارش‌های کلیدی:' . PHP_EOL;
printf("   %-32s %d\n", 'کل رکوردها', $total);
printf("   %-32s %d\n", 'قابل‌نرمال‌سازی (مدل کانونیک)', $normalizable);
printf("   %-32s %d\n", 'مدل نامشخص (model_unknown)', $modelUnknown);
printf("   %-32s %d\n", 'نوع نامعلوم (item_type=unknown)', $typeUnknown);
printf("   %-32s %d\n", 'قیمت نامعتبر (invalid)', $invalidPrice);
printf("   %-32s %d\n", 'وارد آمار قیمت (include_in_stats)', $includedInStats);
printf("   %-32s %d\n", 'حذف از آمار', $excludedFromStats);
printf("   %-32s %d\n", 'مشخصات ناقص', $incomplete);
echo $dash . PHP_EOL;

echo '۲) توزیع item_type:' . PHP_EOL;
foreach ($typeDist as $k => $n) {
    printf("   %-24s %d\n", $k, $n);
}
echo $dash . PHP_EOL;

echo '۳) توزیع price_flag:' . PHP_EOL;
foreach ($priceFlagDist as $k => $n) {
    printf("   %-24s %d\n", $k, $n);
}
echo $dash . PHP_EOL;

echo '۴) توزیع excluded_reason:' . PHP_EOL;
foreach ($exclReasonDist as $k => $n) {
    printf("   %-24s %d\n", ($k === '' ? '(خالی = بدون حذف/معیوب‌نشده)' : $k), $n);
}
echo $dash . PHP_EOL;

echo '۵) توزیع برند:' . PHP_EOL;
foreach ($brandDist as $k => $n) {
    printf("   %-24s %d\n", ($k === '' ? '(نامشخص)' : $k), $n);
}
echo $dash . PHP_EOL;

echo '۶) پرتکرارترین مدل‌های کانونیک (حداکثر ' . $topLimit . '):' . PHP_EOL;
$shown = 0;
foreach ($modelDist as $k => $n) {
    printf("   %-34s %d\n", $k, $n);
    if (++$shown >= $topLimit) {
        break;
    }
}
if ($modelDist === []) {
    echo '   — هیچ مدل کانونیکی استخراج نشد.' . PHP_EOL;
}
echo $dash . PHP_EOL;

echo '۷) تشخیص تکراری (روی cross_dup_key):' . PHP_EOL;
printf("   %-32s %d\n", 'ردیف‌های تکراری', $dups['duplicates']);
printf("   %-32s %.1f%%\n", 'درصد تکراری از کل پردازش‌شده', $total > 0 ? ($dups['duplicates'] / $total * 100) : 0.0);
printf("   %-32s %d\n", 'گروه‌های «مستقل مشابه» (حفظ شد)', $dups['independent_groups']);
printf("   %-32s %d\n", 'گروه‌های کاندید (≥۲ عضو)', count($dups['groups']));
echo $dash . PHP_EOL;

echo '۸) توزیع Data Quality Score (۰..۱):' . PHP_EOL;
foreach ($dqBuckets as $k => $n) {
    printf("   %-24s %d\n", $k, $n);
}
printf("   میانگین=%.3f | کمینه=%.3f | بیشینه=%.3f\n", $avgDq, $minDq, $maxDq);
echo $dash . PHP_EOL;

echo '۸-۲) رکوردهای دارای مشخصات ناقص: ' . $incomplete . PHP_EOL;
foreach ($missingFieldCounts as $f => $n) {
    printf("   فیلد «%s» غایب در %d ردیف\n", $f, $n);
}
echo $dash . PHP_EOL;

echo '۹) تا ' . $sampleLimit . ' نمونه‌ی نرمال‌شده:' . PHP_EOL;
foreach ($samples as $s) {
    printf("   • [%s] %s\n     → type=%s | brand=%s | model=%s | storage=%s | ram=%s | flag=%s | dq=%.2f | in_stats=%d\n",
        $s['source'], mb_strimwidth($s['title'], 0, 46, '…'),
        $s['item_type'], (string) $s['brand'], $s['canonical_model_key'],
        $s['storage_gb'] === null ? '-' : (string) $s['storage_gb'],
        $s['ram_gb'] === null ? '-' : (string) $s['ram_gb'],
        $s['price_flag'], $s['data_quality_score'], $s['include_in_stats']);
}
echo $dash . PHP_EOL;

echo '۱۰) فهرست کامل ردیف‌های حذف‌شده/خارج از آمار (' . count($excludedRows) . '):' . PHP_EOL;
if ($excludedRows === []) {
    echo '   — خالی.' . PHP_EOL;
} else {
    foreach ($excludedRows as $e) {
        $reason = $e['excluded_reason'] !== '' ? $e['excluded_reason'] : ($e['unknown_reason'] !== '' ? $e['unknown_reason'] : '-');
        printf("   - [%s] %-18s | flag=%-11s | reason=%-18s | %s\n",
            $e['source'], $e['item_type'], $e['price_flag'], $reason, mb_strimwidth($e['title'], 0, 40, '…'));
    }
}
echo $dash . PHP_EOL;

echo '۱۱) جدول خطاها/موارد مشکوک (' . count($errorRows) . '):' . PHP_EOL;
if ($errorRows === []) {
    echo '   — خالی.' . PHP_EOL;
} else {
    foreach ($errorRows as $e) {
        printf("   - %-18s | conf=%.2f | %-38s ← %s\n",
            $e['item_type'], $e['confidence'], mb_strimwidth($e['title'], 0, 38, '…'), implode(' + ', $e['reasons']));
    }
}
echo $line . PHP_EOL;
if (is_dir($jsonDir)) {
    echo 'خروجی JSON: ' . realpath($jsonPath) . PHP_EOL;
} else {
    echo 'خروجی JSON نوشته نشد (پوشه موجود نیست): ' . $jsonPath . PHP_EOL;
}
echo $line . PHP_EOL;

exit(0);
