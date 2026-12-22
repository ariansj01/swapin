<?php
/**
 * سواپین — دموی زندهٔ Pipeline تخمین: مقایسهٔ «دادهٔ فراوان» و «دادهٔ کم».
 *
 * این ابزار یک اجرای واقعی (فقط‌خواندنی) روی دیتابیس بازار می‌زند و دو تخمین می‌سازد:
 *   ۱) موردی با بیشترین آگهی  → انتظار: کفایت دادهٔ داخلی → بدون درخواست خارجی.
 *   ۲) موردی با کمترین آگهی   → انتظار: دادهٔ ناکافی → فراخوانی برچین (اگر External فعال باشد).
 *
 * اصول ایمنی:
 *   - هیچ نوشتنی روی DB انجام نمی‌شود (فقط SELECT).
 *   - External در صورت فعال بودن config «واقعاً» فراخوانی می‌شود و کردیت برچین مصرف می‌کند.
 *     برای خاموش‌کردن: --external=0
 *
 * اجرا:
 *   php tools/estimate-live-demo.php
 *   php tools/estimate-live-demo.php --external=0
 *   php tools/estimate-live-demo.php --many-brand=apple --many-model="iphone 14 pro max" \
 *        --few-brand=apple --few-model="iphone 8" --few-storage=64
 *
 * حالت دسته‌ای (چند مورد در چند دسته، هم‌زمان):
 *   php tools/estimate-live-demo.php \
 *        --item="mobile:apple:13::1" --item="mobile:realme:12plus::1" \
 *        --item="car:peugeot:206::0" --item="apartment:tehran:tehran::0"
 *   قالب هر item: subcategory:brand:model:storage:external   (storage/external اختیاری)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/estimate/core/orchestrator.php';
require_once __DIR__ . '/../includes/market/db.php';
require_once __DIR__ . '/../includes/market/barchin.php';

// ─────────────────────────── پارس آرگومان‌ها ───────────────────────────────
$opts  = [];
$items = []; // حالت دسته‌ای: هر --item=subcategory:brand:model:storage:external
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9_\-]+)=(.*)$/i', $a, $m)) {
        $opts[$m[1]] = $m[2];
        if (strtolower($m[1]) === 'item') {
            $items[] = $m[2];
        }
    } elseif (preg_match('/^--([a-z0-9_\-]+)$/i', $a, $m)) {
        $opts[$m[1]] = true;
    }
}
$has = static fn (string $k): bool => array_key_exists($k, $opts);

// External: پیش‌فرض از config؛ قابل override با --external=0/1
$external    = $has('external') ? (bool) ((int) $opts['external']) : null;
$extSetting  = $external === null ? (bool) swaapin_estimate_cfg('core.external.enabled', false) : $external;
$extDefault  = (bool) swaapin_estimate_cfg('core.orchestrator.external_default_enabled', false);
$extAdapter  = (string) swaapin_estimate_cfg('core.external.adapter', 'barchin');
$extMaxWait  = (int) swaapin_estimate_cfg('core.external.max_wait_seconds', 240);

barchin_load_secrets();
$keyOk = function_exists('barchin_api_key') && barchin_api_key() !== '';

$line = str_repeat('=', 78);
$dash = str_repeat('-', 78);
$fmt  = static fn ($v): string => $v === null ? 'null' : number_format((int) $v);

// ─────────────────────────── اتصال و کشف کاندیدها ──────────────────────────
echo $line . PHP_EOL;
echo ' سواپین — دموی زندهٔ تخمین قیمت (Pipeline مرحله ۸)' . PHP_EOL;
echo $line . PHP_EOL;
echo ' · config: external.enabled=' . var_export($extSetting, true)
    . ' | orchestrator.external_default_enabled=' . var_export($extDefault, true) . PHP_EOL;
echo ' · adapter=' . $extAdapter . ' | max_wait=' . $extMaxWait . 's'
    . ' | BARCHIN_API_KEY=' . ($keyOk ? 'موجود' : 'غایب (!)') . PHP_EOL;
echo ' · اجرای External: ' . ($extSetting ? 'روشن' : 'خاموش') . PHP_EOL;

try {
    $pdo = market_db_pdo();
} catch (Throwable $e) {
    echo ' [خطا] اتصال به دیتابیس بازار ممکن نشد: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

/** کشف کاندیدهای موبایل (فقط‌خواندنی). */
$pickMany = $pdo->query(
    "SELECT brand, model, COUNT(*) AS c FROM `listings_norm`"
    . " WHERE `subcategory` = 'mobile' AND `item_type` = 'device_original'"
    . " AND `include_in_stats` = 1 AND `canonical_model_key` <> ''"
    . " GROUP BY `brand`, `model` ORDER BY c DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

$pickFew = $pdo->query(
    "SELECT brand, model, COUNT(*) AS c FROM `listings_norm`"
    . " WHERE `subcategory` = 'mobile' AND `item_type` = 'device_original'"
    . " AND `include_in_stats` = 1 AND `canonical_model_key` <> ''"
    . " GROUP BY `brand`, `model` HAVING c BETWEEN 1 AND 4 ORDER BY c ASC, RAND() LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

echo $dash . PHP_EOL;
echo ' · کاندید «دادهٔ فراوان»: '
    . ($pickMany ? $pickMany['brand'] . ' ' . $pickMany['model'] . ' → ' . (int) $pickMany['c'] . ' ردیف' : 'یافت نشد') . PHP_EOL;
echo ' · کاندید «دادهٔ کم»:    '
    . ($pickFew ? $pickFew['brand'] . ' ' . $pickFew['model'] . ' → ' . (int) $pickFew['c'] . ' ردیف' : 'یافت نشد') . PHP_EOL;

// ─────────────────────────── اجرای دو تخمین ────────────────────────────────
$runOpts = [];
if ($external !== null) {
    $runOpts['external_enabled'] = $external;
}

/** اجرا و چاپ فشردهٔ یک تخمین. */
function demo_run(string $title, array $input, array $runOpts, callable $fmt): void
{
    $line = str_repeat('=', 78);
    $dash = str_repeat('-', 78);
    echo PHP_EOL . $line . PHP_EOL . ' ' . $title . PHP_EOL . $line . PHP_EOL;
    echo ' ورودی: subcategory=' . ($input['subcategory'] ?? '-')
        . ' | brand=' . ($input['brand'] ?? '-')
        . ' | model=' . ($input['model'] ?? '-')
        . ' | storage=' . ($input['storage_gb'] ?? '-')
        . ' | condition=' . ($input['condition'] ?? '-') . PHP_EOL;

    $t0  = microtime(true);
    try {
        $r = estimate_pipeline_run($input, $runOpts);
    } catch (Throwable $e) {
        echo ' [خطا] اجرای Pipeline ناموفق: ' . $e->getMessage() . PHP_EOL;
        return;
    }
    $wall = round((microtime(true) - $t0) * 1000, 2);

    $suff  = (string) ($r['explanation']['sufficiency']['status'] ?? '');
    $dss   = (array) ($r['data_source_summary'] ?? []);
    $stExt = (array) ($r['pipeline']['stages']['external'] ?? []);

    echo $dash . PHP_EOL;
    echo ' status              = ' . ($r['status'] ?? '-') . PHP_EOL;
    echo ' sufficiency         = ' . ($suff !== '' ? $suff : '-') . PHP_EOL;
    echo ' estimated_price     = ' . $fmt($r['estimated_price'] ?? null) . ' ' . ($r['currency'] ?? '') . PHP_EOL;
    if (!empty($r['price_range'])) {
        echo ' price_range         = ' . $fmt($r['price_range']['low'] ?? null)
            . ' .. ' . $fmt($r['price_range']['high'] ?? null) . PHP_EOL;
    }
    echo ' confidence          = ' . ($r['confidence_score'] ?? 'null') . ' / ' . ($r['confidence_level'] ?? '-') . PHP_EOL;
    echo ' sample_count        = ' . ($r['sample_count'] ?? 0) . PHP_EOL;
    $pr = (array) ($r['explanation']['pricing'] ?? []);
    if (($pr['min_price'] ?? null) !== null) {
        echo ' sample_prices       = min=' . $fmt($pr['min_price'])
            . ' | median=' . $fmt($pr['median_price'] ?? null)
            . ' | max=' . $fmt($pr['max_price'] ?? null)
            . ' | q1=' . $fmt($pr['q1'] ?? null)
            . ' | q3=' . $fmt($pr['q3'] ?? null) . PHP_EOL;
    }
    echo ' data_source_summary = internal=' . ($dss['internal'] ?? 0)
        . ' | external=' . ($dss['external'] ?? 0)
        . ' | external_used=' . var_export((bool) ($dss['external_used'] ?? false), true) . PHP_EOL;
    echo ' sources             = ' . json_encode($dss['sources'] ?? [], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    echo ' ── مرحله External ──' . PHP_EOL;
    echo '   used=' . var_export((bool) ($stExt['used'] ?? false), true)
        . ' | fetched=' . ($stExt['fetched'] ?? 0)
        . ' | accepted=' . ($stExt['accepted'] ?? 0)
        . ' | error=' . (($stExt['external_error'] ?? '') !== '' ? $stExt['external_error'] : '-') . PHP_EOL;
    echo ' recommended_action  = ' . ($r['recommended_action'] ?? '-') . PHP_EOL;
    echo ' limitations         = ' . json_encode($r['limitations'] ?? [], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    echo ' warnings            = ' . json_encode($r['warnings'] ?? [], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    echo ' elapsed             = pipeline=' . ($r['pipeline']['elapsed_ms'] ?? '-') . 'ms | wall=' . $wall . 'ms' . PHP_EOL;
}

if ($items !== []) {
    // ── حالت دسته‌ای: چند مورد در چند دسته، هم‌زمان ──────────────────────────
    echo PHP_EOL . ' حالت دسته‌ای: ' . count($items) . ' مورد' . PHP_EOL;
    $n = 0;
    foreach ($items as $spec) {
        $n++;
        $p     = array_pad(explode(':', (string) $spec), 5, '');
        $input = [
            'subcategory' => trim($p[0]),
            'brand'       => trim($p[1]),
            'model'       => trim($p[2]),
            'condition'   => 'used',
        ];
        if (trim($p[3]) !== '' && is_numeric(trim($p[3]))) {
            $input['storage_gb'] = (int) trim($p[3]);
        }
        $ro = $runOpts;
        if (trim($p[4]) !== '') {
            $ro['external_enabled'] = (bool) ((int) trim($p[4]));
        }
        $extLabel = array_key_exists('external_enabled', $ro)
            ? ((bool) $ro['external_enabled'] ? 'on' : 'off')
            : ($extSetting ? 'on' : 'off');
        demo_run(
            sprintf('%d) %s — %s %s (external=%s)', $n, $input['subcategory'], $input['brand'], $input['model'], $extLabel),
            $input,
            $ro,
            $fmt
        );
    }
} else {
    // ── حالت پیش‌فرض: کشف خودکار «پرآگهی» و «کم‌آگهی» موبایل ─────────────────
    if ($pickMany || $has('many-brand')) {
        $manyInput = [
            'subcategory' => 'mobile',
            'brand'       => (string) ($opts['many-brand'] ?? ($pickMany['brand'] ?? 'apple')),
            'model'       => (string) ($opts['many-model'] ?? ($pickMany['model'] ?? 'iphone 14 pro max')),
            'condition'   => (string) ($opts['many-condition'] ?? 'used'),
        ];
        if ($has('many-storage')) {
            $manyInput['storage_gb'] = (int) $opts['many-storage'];
        }
        demo_run('۱) مورد با «دادهٔ فراوان» (انتظار: sufficient → بدون External)', $manyInput, $runOpts, $fmt);
    } else {
        echo PHP_EOL . ' [SKIP] کاندید «دادهٔ فراوان» یافت نشد.' . PHP_EOL;
    }

    if ($pickFew || $has('few-brand')) {
        $fewInput = [
            'subcategory' => 'mobile',
            'brand'       => (string) ($opts['few-brand'] ?? ($pickFew['brand'] ?? 'apple')),
            'model'       => (string) ($opts['few-model'] ?? ($pickFew['model'] ?? 'iphone 8')),
            'condition'   => (string) ($opts['few-condition'] ?? 'used'),
        ];
        if ($has('few-storage')) {
            $fewInput['storage_gb'] = (int) $opts['few-storage'];
        }
        demo_run('۲) مورد با «دادهٔ کم» (انتظار: insufficient → فراخوانی External)', $fewInput, $runOpts, $fmt);
    } else {
        echo PHP_EOL . ' [SKIP] کاندید «دادهٔ کم» یافت نشد.' . PHP_EOL;
    }
}

echo PHP_EOL . $line . PHP_EOL;
echo ' پایان دمو (هیچ نوشتنی روی DB انجام نشد).' . PHP_EOL;
echo $line . PHP_EOL;
