<?php
/**
 * سواپین — گزارش dry-run بک‌فیل لایه‌ی norm (فقط‌خواندنی / بدون DB).
 *
 * چه می‌کند:
 *   ردیف‌های موبایل را از seed می‌خواند (چون دیتابیس زنده در دسترس نیست)، classifier
 *   را روی «عنوان» اجرا می‌کند و گزارش کامل توزیع‌ها/نمونه‌ها/حذف‌شده‌ها را چاپ می‌کند.
 *
 * قیدها:
 *   - هیچ چیزی در DB نوشته نمی‌شود؛ هیچ migration‌ای اعمال نمی‌شود.
 *   - هیچ تغییر در UPSERT لایه‌ی norm یا در منطق classifier ایجاد نمی‌کند.
 *
 * اجرا:
 *   php tools/estimate-backfill-dryrun.php
 *   php tools/estimate-backfill-dryrun.php --source=divar      (فیلتر منبع)
 *   php tools/estimate-backfill-dryrun.php --samples=10
 *
 * منبع داده‌ی جایگزین (اختیاری برای مرحله‌ی بعد، روی سرور):
 *   با ست‌کردن SWAPIN_DRYRUN_DB=1 اسکریپت از جدول market_comps می‌خواند (فقط SELECT).
 *   پیش‌فرض: seed.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/module.php';

$argvOpts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z_]+)=(.*)$/', $a, $m)) {
        $argvOpts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z_]+)$/', $a, $m)) {
        $argvOpts[$m[1]] = true;
    }
}
$sourceFilter = isset($argvOpts['source']) ? (string) $argvOpts['source'] : '';
$sampleLimit  = isset($argvOpts['samples']) ? max(1, (int) $argvOpts['samples']) : 10;

$manifest = estimate_module_load('mobile');
$classify = $manifest['classifier'];
$schema   = $manifest['schema'];

$cfgOf = static fn (string $k, mixed $d = null): mixed
    => swaapin_estimate_cfg('subcategories.mobile.' . $k, $d);
$confMap = (array) swaapin_estimate_cfg('core.confidence', ['low_below' => 0.4, 'medium_below' => 0.7]);
$normVersion = (string) swaapin_estimate_cfg('core.norm_version', '');

// ── منبع داده ───────────────────────────────────────────────────────────────
$dataSourceLabel = 'SEED (database/seed/market-import/ads.json)';
$dataSourceNote  = 'دیتابیس زنده در دسترس نیست (MySQL لوکال بالا نیست) — آمار روی seed است، نه داده‌ی واقعی سرور (~۶۷۰ ردیف).';
$seedPath = __DIR__ . '/../database/seed/market-import/ads.json';
$usingDb  = (getenv('SWAPIN_DRYRUN_DB') === '1');

$raw = [];
$totalSeed = 0;
if ($usingDb) {
    // مسیر جایگزین (مرحله‌ی بعد، روی سرور): فقط SELECT از market_comps.
    // اصلاح مرحله ۷: جدول market_comps ستون `subcategory` ندارد؛ فیلتر درست روی
    // `category_slug` / `category_group` است. همچنین از لایه‌ی db بازار و load_env
    // استفاده می‌شود (نه includes/config.php) تا هیچ مایگریشن خودکاری اجرا نشود.
    require_once __DIR__ . '/../includes/load_env.php';
    load_env(__DIR__ . '/../.env');
    require_once __DIR__ . '/../includes/market/db.php';
    $dataSourceLabel = 'DB (market_comps)';
    $dataSourceNote  = 'قرائت فقط‌خواندنی از جدول market_comps (بدون هیچ نوشتنی).';
    $pdo = market_db_pdo();
    $sql = "SELECT id AS raw_id, source, ad_id, title, price, posted_at, scraped_at
              FROM market_comps
             WHERE category_slug = :g1 OR category_group = :g2
             ORDER BY id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':g1' => 'mobile-phones', ':g2' => 'mobile-phones']);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $raw[] = [
            'ad_id'       => (string) ($r['ad_id'] ?? ''),
            'raw_id'      => (int) $r['raw_id'],
            'source'      => (string) $r['source'],
            'group'       => 'mobile-phones',
            'title'       => (string) $r['title'],
            'description' => '',
            'price'       => $r['price'] !== null ? (int) $r['price'] : null,
        ];
    }
    $totalSeed = count($raw);
} else {
    if (!is_file($seedPath)) {
        fwrite(STDERR, "فایل seed یافت نشد: {$seedPath}" . PHP_EOL);
        exit(2);
    }
    $json = json_decode((string) file_get_contents($seedPath), true);
    $ads  = is_array($json) && isset($json['ads']) && is_array($json['ads']) ? $json['ads'] : [];
    $totalSeed = count($ads);
    foreach ($ads as $a) {
        if (($a['group'] ?? '') !== 'mobile-phones') {
            continue;
        }
        $raw[] = [
            'ad_id'       => (string) ($a['ad_id'] ?? ''),
            'raw_id'      => (string) ($a['ad_id'] ?? ''),
            'source'      => (string) ($a['source'] ?? ''),
            'group'       => (string) ($a['group'] ?? ''),
            'title'       => (string) ($a['title'] ?? ''),
            'description' => (string) ($a['description'] ?? ''),
            'price'       => isset($a['price']) && $a['price'] !== null ? (int) $a['price'] : null,
        ];
    }
}

// فیلتر منبع
$rows = $raw;
if ($sourceFilter !== '') {
    $rows = array_values(array_filter($rows, static fn ($r) => $r['source'] === $sourceFilter));
}

// ── کمکی‌ها ─────────────────────────────────────────────────────────────────
$hasToken = static function (string $hay, string $needle): bool {
    return estimate_text_has_token(estimate_text_normalize($hay), $needle);
};

$derivePriceFlag = static function (array $r) use ($cfgOf, $hasToken): string {
    $flags = (array) $cfgOf('price_flags', []);
    $symbolicMax = (int) ($flags['symbolic_max'] ?? 3000000);
    $unitMin     = (int) ($flags['unit_suspect_min'] ?? 1000000000);
    $p = $r['price'];
    if ($p === null || $p <= 0) {
        return 'symbolic';
    }
    if ($p < $symbolicMax) {
        return 'symbolic';
    }
    if ($p >= $unitMin) {
        return 'unit_suspect';
    }
    $hay = $r['title'] . ' ' . $r['description'];
    foreach ((array) $cfgOf('installment_keywords', []) as $kw) {
        if ($hasToken($hay, (string) $kw)) {
            return 'installment';
        }
    }
    foreach ((array) $cfgOf('negotiable_keywords', []) as $kw) {
        if ($hasToken($hay, (string) $kw)) {
            return 'negotiable';
        }
    }
    return 'ok';
};

$brandKeywords = (array) $cfgOf('brand_keywords', []);
$replicaKeywords = (array) $cfgOf('replica_keywords', []);

$confBucket = static function (float $c) use ($confMap): string {
    if ($c < (float) ($confMap['low_below'] ?? 0.4)) {
        return 'low(<' . ($confMap['low_below'] ?? 0.4) . ')';
    }
    if ($c < (float) ($confMap['medium_below'] ?? 0.7)) {
        return 'medium(<' . ($confMap['medium_below'] ?? 0.7) . ')';
    }
    return 'high(>=' . ($confMap['medium_below'] ?? 0.7) . ')';
};

// ── پردازش ──────────────────────────────────────────────────────────────────
$items = [];
foreach ($rows as $i => $r) {
    $c = $classify(['title' => $r['title']]);
    $priceFlag = $derivePriceFlag($r);

    // شواهد کپی (برای تفکیک «فقط طرح اصلی»).
    $replicaEvidence = [];
    $titleNorm = estimate_text_normalize($r['title']);
    foreach ($replicaKeywords as $kw) {
        if ($hasToken($titleNorm, (string) $kw)) {
            $replicaEvidence[] = (string) $kw;
        }
    }

    // برند (فقط برای جدول بازبینی) — مثل classifier: توکن یا زیررشته (خریدسامسونگ).
    $brandHit = '';
    foreach ($brandKeywords as $kw) {
        $kn = estimate_text_normalize((string) $kw);
        if ($kn !== '' && ($hasToken($titleNorm, (string) $kw) || str_contains($titleNorm, $kn))) {
            $brandHit = (string) $kw;
            break;
        }
    }

    $items[] = [
        'idx'           => $i,
        'raw_id'        => $r['raw_id'],
        'source'        => $r['source'],
        'title'         => $r['title'],
        'price'         => $r['price'],
        'price_flag'    => $priceFlag,
        'item_type'     => (string) $c['item_type'],
        'excluded_reason' => (string) ($c['excluded_reason'] ?? ''),
        'confidence'    => (float) $c['classify_confidence'],
        'conf_bucket'   => $confBucket((float) $c['classify_confidence']),
        'brand_hit'     => $brandHit,
        'replica_evidence' => $replicaEvidence,
    ];
}

$countBy = static function (array $items, string $key): array {
    $out = [];
    foreach ($items as $it) {
        $v = (string) ($it[$key] ?? '');
        $out[$v] = ($out[$v] ?? 0) + 1;
    }
    arsort($out);
    return $out;
};

$line = str_repeat('=', 78);
$dash = str_repeat('-', 78);

echo $line . PHP_EOL;
echo "گزارش dry-run بک‌فیل لایه‌ی norm — زیردسته: mobile" . PHP_EOL;
echo $line . PHP_EOL;
echo "منبع داده        : {$dataSourceLabel}" . PHP_EOL;
echo "⚠ توجه           : {$dataSourceNote}" . PHP_EOL;
echo "کل ردیف seed     : {$totalSeed}" . PHP_EOL;
echo "ردیف موبایل      : " . count($raw) . ($sourceFilter !== '' ? " | پس از فیلتر منبع «{$sourceFilter}»: " . count($rows) : '') . PHP_EOL;
echo "نسخه نرمال‌سازی  : {$normVersion}" . PHP_EOL;
echo "(هیچ نوشتنی در DB انجام نشد.)" . PHP_EOL;
echo $dash . PHP_EOL;

// ۱) item_type
echo "۱) توزیع item_type:" . PHP_EOL;
foreach ($countBy($items, 'item_type') as $k => $n) {
    printf("   %-20s %d\n", $k, $n);
}
echo $dash . PHP_EOL;

// ۲) excluded_reason
echo "۲) توزیع excluded_reason (دلیل حذف از آمار گوشی سالم):" . PHP_EOL;
foreach ($countBy($items, 'excluded_reason') as $k => $n) {
    printf("   %-20s %d\n", ($k === '' ? '(خالی = شامل آمار)' : $k), $n);
}
echo $dash . PHP_EOL;

// ۳) price_flag
echo "۳) توزیع price_flag (پیش‌نمایشی — منطق نهایی در cleaner لایه‌ی norm):" . PHP_EOL;
foreach ($countBy($items, 'price_flag') as $k => $n) {
    printf("   %-20s %d\n", $k, $n);
}
echo $dash . PHP_EOL;

// ۴) classify_confidence
echo "۴) توزیع classify_confidence:" . PHP_EOL;
foreach ($countBy($items, 'conf_bucket') as $k => $n) {
    printf("   %-20s %d\n", $k, $n);
}
echo $dash . PHP_EOL;

// ۵) تفکیک بر اساس منبع
echo "۵) تفکیک بر اساس منبع (پلتفرم):" . PHP_EOL;
$bySource = [];
foreach ($items as $it) {
    $bySource[$it['source']][$it['item_type']] = ($bySource[$it['source']][$it['item_type']] ?? 0) + 1;
}
foreach ($bySource as $src => $types) {
    echo "   [{$src}]" . PHP_EOL;
    foreach ($types as $t => $n) {
        printf("      %-20s %d\n", $t, $n);
    }
}
echo $dash . PHP_EOL;

// ۶) ۱۰ نمونه از هر دسته
echo "۶) تا {$sampleLimit} نمونه واقعی از هر item_type:" . PHP_EOL;
$byType = [];
foreach ($items as $it) {
    $byType[$it['item_type']][] = $it;
}
foreach ($byType as $type => $list) {
    echo "   ── {$type} (" . count($list) . ") ──" . PHP_EOL;
    foreach (array_slice($list, 0, $sampleLimit) as $it) {
        printf("      • [%s] %s  | %s تومان | conf=%.2f | excl=%s\n",
            $it['source'], $it['title'], number_format((int) ($it['price'] ?? 0)),
            $it['confidence'], ($it['excluded_reason'] === '' ? '-' : $it['excluded_reason']));
    }
}
echo $dash . PHP_EOL;

// ۷) فهرست کامل حذف‌شده‌ها
echo "۷) فهرست کامل ردیف‌های حذف‌شده از آمار قیمت (accessory|part|device_replica|bundle):" . PHP_EOL;
$excludedTypes = ['accessory', 'part', 'device_replica', 'bundle_or_generic'];
$anyExcluded = false;
foreach ($items as $it) {
    if (!in_array($it['item_type'], $excludedTypes, true)) {
        continue;
    }
    $anyExcluded = true;
    $extra = '';
    if ($it['item_type'] === 'device_replica') {
        $ev = $it['replica_evidence'];
        $onlyTarh = (count($ev) === 1 && estimate_text_normalize($ev[0]) === estimate_text_normalize('طرح اصلی'));
        $extra = ' | شواهد کپی: ' . (empty($ev) ? '(هیچ)' : implode('،', $ev))
            . ($onlyTarh ? '  ← فقط «طرح اصلی»' : '');
    }
    printf("   - [%s] %-18s | %s%s\n", $it['source'], $it['item_type'], $it['title'], $extra);
}
if (!$anyExcluded) {
    echo "   — هیچ ردیفی در این دسته‌ها نبود." . PHP_EOL;
}
echo $dash . PHP_EOL;

// ۸) اطمینان < 0.6
echo "۸) همه‌ی ردیف‌های با اطمینان خیلی پایین (< 0.6):" . PHP_EOL;
$low = array_values(array_filter($items, static fn ($it) => $it['confidence'] < 0.6));
if ($low === []) {
    echo "   — خالی." . PHP_EOL;
} else {
    foreach ($low as $it) {
        printf("   - [%s] %-18s | conf=%.2f | %s\n", $it['source'], $it['item_type'], $it['confidence'], $it['title']);
    }
}
echo $dash . PHP_EOL;

// ۹) جدول خطاها/موارد مشکوک (بازبینی خودکار)
echo "۹) جدول خطاها/موارد مشکوک به طبقه‌بندی اشتباه (بازبینی):" . PHP_EOL;
$suspicious = [];
foreach ($items as $it) {
    $reasons = [];
    if ($it['item_type'] === 'unknown') {
        $reasons[] = 'نوع نامعلوم';
    }
    if ($it['confidence'] < 0.6) {
        $reasons[] = 'اطمینان پایین';
    }
    if ($it['item_type'] === 'device_original' && $it['brand_hit'] === '') {
        $reasons[] = 'دستگاه بدون برندِ شناخته‌شده';
    }
    if ($it['item_type'] === 'device_replica'
        && count($it['replica_evidence']) === 1
        && estimate_text_normalize($it['replica_evidence'][0]) === estimate_text_normalize('طرح اصلی')) {
        $reasons[] = 'کپی تنها با نشانه‌ی «طرح اصلی»';
    }
    if ($reasons !== []) {
        $suspicious[] = $it + ['suspicion' => implode(' + ', $reasons)];
    }
}
if ($suspicious === []) {
    echo "   — خالی." . PHP_EOL;
} else {
    foreach ($suspicious as $it) {
        printf("   - %-18s | %-40s ← %s\n",
            $it['item_type'], mb_strimwidth($it['title'], 0, 40, '…'), $it['suspicion']);
    }
}
echo $line . PHP_EOL;

exit(0);
