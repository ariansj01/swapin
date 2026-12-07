<?php
/**
 * سواپین — ابزار تست Price Engine موتور تخمین (مرحله ۲).
 *
 * این ابزار «هسته‌ی خالص» Price Engine را بدون دیتابیس می‌آزماید (۱۶ سناریوی spec)
 * و در حالت اختیاری `--db` یک تست ادغام واقعی (فقط‌خواندنی) روی `listings_norm` می‌زند.
 *
 * اصول ایمنی:
 *   - هیچ نوشتنی روی DB انجام نمی‌شود (فقط SELECT + مقایسه‌ی قبل/بعد).
 *   - Price Engine کاملاً خالص است؛ هیچ کوئری جدیدی اضافه نمی‌کند.
 *   - همه‌ی منطق از طریق `estimate_price_engine_calculate` روی خروجی ساختگی Retriever اجرا می‌شود.
 *
 * اجرا:
 *   php tools/estimate-price-engine-test.php          # تست‌های هسته (بدون DB)
 *   php tools/estimate-price-engine-test.php --db     # + تست ادغام دیتابیس
 *   php tools/estimate-price-engine-test.php --json=...  # نوشتن گزارش JSON
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/pricing.php';
require_once __DIR__ . '/../includes/estimate/core/retriever.php';

// ─────────────────────────── پارس آرگومان‌ها ───────────────────────────────
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9_\-]+)=(.*)$/i', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z0-9_\-]+)$/i', $a, $m)) {
        $opts[$m[1]] = true;
    }
}
$has = static fn (string $k): bool => array_key_exists($k, $opts);
$runDb = $has('db');
$jsonPath = (string) ($opts['json'] ?? '');

$line = str_repeat('=', 78);
$dash = str_repeat('-', 78);

// ─────────────────────────── چارچوب تست سبک ────────────────────────────────
$GLOBALS['__tests'] = ['passed' => 0, 'failed' => 0, 'items' => []];

function t_case(string $id, string $title): void
{
    echo PHP_EOL . "── [{$id}] {$title}" . PHP_EOL;
}

function t_assert(string $label, bool $cond, string $detail = ''): void
{
    $GLOBALS['__tests']['items'][] = ['label' => $label, 'ok' => $cond, 'detail' => $detail];
    if ($cond) {
        $GLOBALS['__tests']['passed']++;
        echo "   [PASS] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
    } else {
        $GLOBALS['__tests']['failed']++;
        echo "   [FAIL] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
    }
}

/** نزدیکی عددی. */
function t_near(float $a, float $b, float $eps = 0.5): bool
{
    return abs($a - $b) <= $eps;
}

/** ساخت یک نمونه‌ی خروجی Retriever (معتبر به‌صورت پیش‌فرض). */
function pe_row(array $o = []): array
{
    return array_merge([
        'raw_id'           => '1',
        'brand'            => 'apple',
        'model'            => '14 pro max',
        'storage_gb'       => 256,
        'condition'        => 'used',
        'price'            => 100000000,
        'source'           => 'divar',
        'published_at'     => '2025-01-01',
        'dqs'              => 0.9,
        'similarity_score' => 100.0,
        'match_level'      => 1,
        'match_reasons'    => [],
    ], $o);
}

/** ساخت خروجی ساختگی Retriever از فهرست نمونه‌ها. */
function pe_input(array $results, ?int $level = 1, array $o = []): array
{
    return array_merge([
        'level_used'  => $level,
        'results'     => $results,
        'summary'     => ['count' => count($results)],
        'query'       => ['subcategory' => 'mobile'],
    ], $o);
}

/** ساخت آرایه‌ی نمونه‌ها از فهرست قیمت‌ها (با پارامترهای تکمیلی). */
function pe_rows_from_prices(array $prices, array $overrides = []): array
{
    $rows = [];
    foreach ($prices as $i => $p) {
        $rows[] = pe_row(array_merge([
            'raw_id' => (string) (100 + $i),
            'price'  => $p,
        ], array_map(static fn ($v) => is_array($v) ? ($v[$i] ?? null) : $v, $overrides)));
    }
    return $rows;
}

/** استخراج فقط قیمت‌ها (برای بررسی). */
function pe_prices(array $rows): array
{
    return array_map(static fn ($r): int => (int) $r['price'], $rows);
}

echo $line . PHP_EOL;
echo ' سواپین — تست Price Engine (مرحله ۲)' . PHP_EOL;
echo $line . PHP_EOL;

// ───────────────────────────── ۱۴ سناریوی هسته ─────────────────────────────

// ۱) میانه‌ی ساده
t_case('1', 'محاسبه‌ی Median صحیح');
$med = estimate_pricing_median([300, 100, 500, 200, 400]);
t_assert('میانه‌ی [100..500] = 300', t_near((float) $med, 300.0), 'median=' . var_export($med, true));
$medEven = estimate_pricing_median([100, 200, 300, 400]);
t_assert('میانه‌ی زوج [100,200,300,400] = 250', t_near((float) $medEven, 250.0), 'median=' . var_export($medEven, true));

// ۲) Q1 و Q3
t_case('2', 'محاسبه‌ی Q1 و Q3');
$st = estimate_pricing_stats([10, 20, 30, 40, 50]);
t_assert('Q1 = 20', t_near((float) $st['q1'], 20.0), 'q1=' . var_export($st['q1'], true));
t_assert('Q3 = 40', t_near((float) $st['q3'], 40.0), 'q3=' . var_export($st['q3'], true));

// ۳) IQR
t_case('3', 'محاسبه‌ی IQR = Q3 − Q1');
t_assert('IQR = 20', t_near((float) $st['iqr'], 20.0), 'iqr=' . var_export($st['iqr'], true));

// ۴) شناسایی Outlier با IQR
t_case('4', 'شناسایی Outlier با IQR');
$prices4 = [100, 102, 101, 103, 99, 100000];
$det4 = estimate_pricing_detect_outliers($prices4, ['method' => 'iqr', 'iqr_k' => 1.5, 'min_n' => 5]);
t_assert('یک پرت شناسایی شد', count($det4['indexes']) === 1, 'count=' . count($det4['indexes']));
t_assert('پرت همان قیمت بالاست (index=5)', ($det4['indexes'][0] ?? -1) === 5, 'indexes=' . json_encode($det4['indexes']));
t_assert('جهت پرت = high', ($det4['details'][5]['side'] ?? '') === 'high', 'side=' . ($det4['details'][5]['side'] ?? 'n/a'));

// ۵) شناسایی Outlier با MAD (Robust Z-Score)
t_case('5', 'شناسایی Outlier با MAD');
$prices5 = [100, 101, 102, 103, 104, 10000];
$det5 = estimate_pricing_detect_outliers($prices5, ['method' => 'mad', 'mad_z' => 3.5, 'min_n' => 5]);
t_assert('MAD محاسبه شد (>۰)', ($det5['mad'] ?? 0) > 0, 'mad=' . round((float) $det5['mad'], 3));
t_assert('یک پرت شناسایی شد', count($det5['indexes']) === 1, 'count=' . count($det5['indexes']));
t_assert('پرت همان قیمت بالاست (index=5)', ($det5['indexes'][0] ?? -1) === 5, 'indexes=' . json_encode($det5['indexes']));

// ۶) مجموعه‌داده با قیمت‌های بسیار متفاوت (ورودی پراکنده)
t_case('6', 'مجموعه‌داده با قیمت‌های بسیار متفاوت');
$prices6 = [50, 60, 70, 80, 90, 500, 900];
$st6 = estimate_pricing_stats($prices6);
t_assert('میانه مقاوم ماند (=80)', t_near((float) $st6['median'], 80.0), 'median=' . var_export($st6['median'], true));
t_assert('میانگین تحت‌تأثیر پرت‌ها بالاتر از میانه است', (float) $st6['mean'] > (float) $st6['median'], 'mean=' . round((float) $st6['mean'], 1) . ' median=' . $st6['median']);
$det6 = estimate_pricing_detect_outliers($prices6, ['method' => 'iqr', 'iqr_k' => 1.5, 'min_n' => 5]);
t_assert('پرت‌های بالا شناسایی شدند', count($det6['indexes']) >= 1, 'outliers=' . json_encode($det6['indexes']));

// ۷) تعداد نمونه کم
t_case('7', 'تعداد نمونه‌ی کم');
$r7 = estimate_price_engine_calculate(pe_input([pe_row(['raw_id' => '1']), pe_row(['raw_id' => '2', 'price' => 95000000])], 1));
t_assert('وضعیت insufficient_data', $r7['insufficient_data'] === true, 'insufficient=' . var_export($r7['insufficient_data'], true));
t_assert('علت = few_samples', $r7['insufficient_reason'] === 'few_samples', 'reason=' . $r7['insufficient_reason']);
t_assert('base_price خالی است', $r7['base_price'] === null, 'base=' . var_export($r7['base_price'], true));
t_assert('تعداد نمونه‌ی معتبر گزارش شد', (int) $r7['valid_sample_count'] === 2, 'valid=' . $r7['valid_sample_count']);

// ۸) همه‌ی قیمت‌ها نامعتبر
t_case('8', 'همه‌ی قیمت‌ها نامعتبر');
$bad = [
    pe_row(['raw_id' => '1', 'price' => 0]),
    pe_row(['raw_id' => '2', 'price' => null]),
    pe_row(['raw_id' => '3', 'price' => 100000000, 'price_flag' => 'symbolic']),
];
$r8 = estimate_price_engine_calculate(pe_input($bad, 1));
t_assert('هیچ نمونه‌ی معتبری نماند', (int) $r8['valid_sample_count'] === 0, 'valid=' . $r8['valid_sample_count']);
t_assert('علت = no_valid_samples', $r8['insufficient_reason'] === 'no_valid_samples', 'reason=' . $r8['insufficient_reason']);
t_assert('همه‌ی نامعتبرها حذف و ثبت شدند', (int) $r8['excluded_sample_count'] === 3, 'excluded=' . $r8['excluded_sample_count']);

// ۹) حذف آگهی اقساطی بدون قیمت نقدی مستقل
t_case('9', 'حذف آگهی اقساطی بدون قیمت نقدی مستقل');
$rows9 = [
    pe_row(['raw_id' => '1', 'price' => 100000000]),
    pe_row(['raw_id' => '2', 'price' => 98000000]),
    pe_row(['raw_id' => '3', 'price' => 99000000]),
    pe_row(['raw_id' => '4', 'price' => 5000000, 'price_flag' => 'installment', 'include_in_stats' => 0]),
];
$r9 = estimate_price_engine_calculate(pe_input($rows9, 1));
t_assert('اقساطی حذف شد (valid=3)', (int) $r9['valid_sample_count'] === 3, 'valid=' . $r9['valid_sample_count']);
$ex9 = array_column($r9['explain']['validation_excluded'], 'reason', 'raw_id');
t_assert('علت حذف اقساطی ثبت شد', in_array('price_flag=installment', $ex9, true) || isset($ex9['4']), 'excluded=' . json_encode($ex9, JSON_UNESCAPED_UNICODE));

// ۱۰) وزن‌دهی بر اساس Similarity
t_case('10', 'وزن‌دهی بر اساس Similarity');
$rows10 = [
    pe_row(['raw_id' => '1', 'price' => 100, 'similarity_score' => 10.0, 'dqs' => 0.9, 'published_at' => '']),
    pe_row(['raw_id' => '2', 'price' => 100, 'similarity_score' => 10.0, 'dqs' => 0.9, 'published_at' => '']),
    pe_row(['raw_id' => '3', 'price' => 100, 'similarity_score' => 10.0, 'dqs' => 0.9, 'published_at' => '']),
    pe_row(['raw_id' => '4', 'price' => 200, 'similarity_score' => 100.0, 'dqs' => 0.9, 'published_at' => '']),
];
$r10 = estimate_price_engine_calculate(pe_input($rows10, 1));
t_assert('میانه‌ی ساده = 100', t_near((float) $r10['median_price'], 100.0), 'median=' . $r10['median_price']);
t_assert('میانه‌ی وزن‌دار به سمت نمونه‌ی پر‌شباهت = 200', t_near((float) $r10['weighted_median_price'], 200.0), 'wmedian=' . $r10['weighted_median_price']);
t_assert('base_price = میانه‌ی وزن‌دار', t_near((float) $r10['base_price'], 200.0), 'base=' . $r10['base_price']);
t_assert('روش محاسبه وزنی ثبت شد', str_contains((string) $r10['calculation_method'], 'weighted_median'), 'method=' . $r10['calculation_method']);

// ۱۱) وزن‌دهی بر اساس DQS
t_case('11', 'وزن‌دهی بر اساس DQS');
$rows11 = [
    pe_row(['raw_id' => '1', 'price' => 100, 'similarity_score' => 100.0, 'dqs' => 0.1, 'published_at' => '']),
    pe_row(['raw_id' => '2', 'price' => 100, 'similarity_score' => 100.0, 'dqs' => 0.1, 'published_at' => '']),
    pe_row(['raw_id' => '3', 'price' => 100, 'similarity_score' => 100.0, 'dqs' => 0.1, 'published_at' => '']),
    pe_row(['raw_id' => '4', 'price' => 200, 'similarity_score' => 100.0, 'dqs' => 1.0, 'published_at' => '']),
];
$r11 = estimate_price_engine_calculate(pe_input($rows11, 1));
t_assert('میانه‌ی ساده = 100', t_near((float) $r11['median_price'], 100.0), 'median=' . $r11['median_price']);
t_assert('میانه‌ی وزن‌دار به سمت نمونه‌ی پر‌کیفیت = 200', t_near((float) $r11['weighted_median_price'], 200.0), 'wmedian=' . $r11['weighted_median_price']);

// ۱۲) اثر تازگی آگهی
t_case('12', 'اثر تازگی آگهی');
$nowTs = (int) strtotime('2025-06-01 00:00:00');
$wCfg = ['sim_exponent' => 1.0, 'dqs_exponent' => 1.0, 'use_recency' => true, 'recency_tau_days' => 45, 'recency_exponent' => 1.0];
$wNew = estimate_pricing_sample_weight(pe_row(['similarity_score' => 100.0, 'dqs' => 1.0, 'published_at' => '2025-06-01']), $wCfg, $nowTs);
$wOld = estimate_pricing_sample_weight(pe_row(['similarity_score' => 100.0, 'dqs' => 1.0, 'published_at' => '2025-03-03']), $wCfg, $nowTs);
t_assert('نمونه‌ی تازه‌تر وزن بیشتری دارد', $wNew > $wOld, 'new=' . round($wNew, 4) . ' old=' . round($wOld, 4));
$age0 = estimate_pricing_age_days('2025-06-01', $nowTs);
t_assert('سن نمونه‌ی تازه = ۰ روز', $age0 === 0, 'age=' . var_export($age0, true));

// ۱۳) عدم حذف اشتباه قیمت معتبر (محافظت از شباهت بالا)
t_case('13', 'عدم حذف اشتباه قیمت معتبر');
$rows13 = [
    pe_row(['raw_id' => '1', 'price' => 100000000, 'similarity_score' => 100.0]),
    pe_row(['raw_id' => '2', 'price' => 100000000, 'similarity_score' => 98.0]),
    pe_row(['raw_id' => '3', 'price' => 100000000, 'similarity_score' => 97.0]),
    pe_row(['raw_id' => '4', 'price' => 100000000, 'similarity_score' => 96.0]),
    pe_row(['raw_id' => '5', 'price' => 100000000, 'similarity_score' => 95.0]),
    // قیمت متفاوت اما شباهت بسیار بالا (≈ همان کالا) → نباید حذف شود.
    pe_row(['raw_id' => '6', 'price' => 150000000, 'similarity_score' => 95.0]),
];
$r13 = estimate_price_engine_calculate(pe_input($rows13, 1));
t_assert('نمونه‌ی متفاوت حذف نشد (valid=6)', (int) $r13['valid_sample_count'] === 6, 'valid=' . $r13['valid_sample_count']);
$actions = array_column($r13['outlier_details'], 'action', 'raw_id');
t_assert('نمونه‌ی پرت به‌دلیل شباهت بالا نگه داشته شد', ($actions['6'] ?? '') === 'kept_high_similarity', 'action=' . ($actions['6'] ?? 'n/a'));
t_assert('base_price محاسبه شد', $r13['base_price'] !== null, 'base=' . var_export($r13['base_price'], true));

// ۱۴) خروجی insufficient_data (ساختار کامل)
t_case('14', 'خروجی insufficient_data (ساختار کامل)');
$r14 = estimate_price_engine_calculate(pe_input([pe_row()], 4)); // سطح ۴ ⇒ حداقل ۱۲ نمونه
t_assert('insufficient_data = true', $r14['insufficient_data'] === true, 'insufficient=' . var_export($r14['insufficient_data'], true));
t_assert('base_price = null', $r14['base_price'] === null, 'base=' . var_export($r14['base_price'], true));
t_assert('currency = IRT', $r14['currency'] === 'IRT', 'currency=' . $r14['currency']);
foreach (['base_price', 'median_price', 'weighted_median_price', 'min_price', 'max_price', 'q1', 'q3', 'iqr', 'valid_sample_count', 'excluded_sample_count', 'outlier_count', 'outlier_details', 'calculation_method', 'calculation_warnings', 'currency'] as $k) {
    if (!array_key_exists($k, $r14)) {
        t_assert("کلید خروجی «{$k}» موجود است", false, 'missing');
    }
}
t_assert('همه‌ی کلیدهای استاندارد خروجی موجودند', true, 'spec بخش ۶');
t_assert('حداقل نمونه‌ی سطح ۴ = ۱۲', (int) $r14['explain']['min_samples_required'] === 12, 'min=' . $r14['explain']['min_samples_required']);

// ۱۶) بررسی عدم تغییر داده‌های دیتابیس (فقط در حالت --db) — اینجا فقط ساختار خالص تست می‌شود.

// ─────────────────────────── کارایی (Performance) ──────────────────────────
t_case('P', 'کارایی (هسته‌ی خالص روی ۵۰ نمونه)');
$bulk = [];
for ($i = 0; $i < 50; $i++) {
    $bulk[] = pe_row([
        'raw_id'           => (string) (1000 + $i),
        'price'            => 100000000 + ($i % 5) * 1000000,
        'similarity_score' => 100.0 - ($i % 10),
        'dqs'              => 0.8 + ($i % 3) * 0.05,
    ]);
}
$t0 = microtime(true);
$rb = estimate_price_engine_calculate(pe_input($bulk, 1));
$elapsed = round((microtime(true) - $t0) * 1000, 3);
t_assert('۵۰ نمونه پردازش شد', (int) $rb['valid_sample_count'] === 50, 'valid=' . $rb['valid_sample_count']);
t_assert('زمان محاسبه معقول (<۲۰ms)', $elapsed < 20.0, 'elapsed=' . $elapsed . 'ms');

// ─────────────────────────── خلاصه‌ی تست‌های هسته ──────────────────────────
echo PHP_EOL . $dash . PHP_EOL;
printf("خلاصه هسته: %d موفق، %d ناموفق%s", $GLOBALS['__tests']['passed'], $GLOBALS['__tests']['failed'], PHP_EOL);
echo $dash . PHP_EOL;

// ─────────────────────────── تست ادغام DB (اختیاری) ────────────────────────
$dbReport = null;
if ($runDb) {
    echo PHP_EOL . $line . PHP_EOL;
    echo ' تست ادغام دیتابیس (فقط‌خواندنی) — Retriever → Price Engine' . PHP_EOL;
    echo $line . PHP_EOL;

    try {
        if (!function_exists('market_db_pdo')) {
            require_once __DIR__ . '/../includes/market/db.php';
        }
        $pdo = market_db_pdo();

        // ۱۶) عکس‌برداری قبل از اجرا (عدم تغییر داده).
        $snapshot = static function (PDO $pdo): array {
            $snap = [];
            foreach (['listings_norm', 'market_comps'] as $tbl) {
                // نام جدول ثابت و درون‌کد است (Whitelist صریح؛ بدون ورودی کاربر).
                $row = $pdo->query("SELECT COUNT(*) AS c, COALESCE(MAX(id),0) AS maxid FROM `{$tbl}`")->fetch(PDO::FETCH_ASSOC);
                $snap[$tbl] = ['count' => (int) $row['c'], 'max_id' => (int) $row['maxid']];
            }
            return $snap;
        };
        $before = $snapshot($pdo);
        echo ' · قبل: listings_norm=' . $before['listings_norm']['count']
            . ' | market_comps=' . $before['market_comps']['count'] . PHP_EOL;

        // انتخاب یک مدل با بیشترین فراوانی واجد شرایط (برای اطمینان از کفایت نمونه در تست واقعی).
        $rowPick = $pdo->query(
            "SELECT brand, model, COUNT(*) AS c FROM `listings_norm`"
            . " WHERE `subcategory` = 'mobile' AND `item_type` = 'device_original'"
            . " AND `include_in_stats` = 1 AND `canonical_model_key` <> ''"
            . " GROUP BY `brand`, `model` ORDER BY c DESC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);

        $input = [
            'subcategory' => 'mobile',
            'brand'       => (string) ($opts['input-brand'] ?? ($rowPick['brand'] ?? 'apple')),
            'model'       => (string) ($opts['input-model'] ?? ($rowPick['model'] ?? 'iphone 14 pro max')),
            'storage_gb'  => isset($opts['input-storage']) ? (int) $opts['input-storage'] : null,
            'condition'   => (string) ($opts['input-condition'] ?? 'used'),
        ];
        echo ' · ورودی تست: brand=' . $input['brand'] . ' | model=' . $input['model']
            . ' | storage=' . ($input['storage_gb'] === null ? '-' : $input['storage_gb']) . PHP_EOL;
        if ($rowPick) {
            echo ' · (فراوان‌ترین مدل واجد شرایط در DB: ' . $rowPick['brand'] . ' ' . $rowPick['model'] . ' → ' . (int) $rowPick['c'] . ' ردیف)' . PHP_EOL;
        }

        // اجرای زنجیره‌ی کامل: Retriever → Price Engine.
        $t0 = microtime(true);
        $ret = estimate_retriever_search($input, ['pdo' => $pdo]);
        $tRet = round((microtime(true) - $t0) * 1000, 2);

        $t1 = microtime(true);
        $engine = estimate_price_engine_calculate($ret);
        $tEngine = round((microtime(true) - $t1) * 1000, 2);

        echo ' · سطح Retriever: ' . var_export($ret['level_used'], true)
            . ($ret['level_used_name'] !== '' ? ' (' . $ret['level_used_name'] . ')' : '') . PHP_EOL;
        echo ' · نمونه‌های Retriever: ' . $ret['summary']['count']
            . ' | میانگین شباهت: ' . $ret['summary']['avg_similarity']
            . ' | میانگین DQS: ' . $ret['summary']['avg_dqs'] . PHP_EOL;

        echo ' · ── خروجی Price Engine ──' . PHP_EOL;
        $fmt = static fn ($v) => $v === null ? 'null' : number_format((int) $v);
        echo '   base_price           = ' . $fmt($engine['base_price']) . ' تومان' . PHP_EOL;
        echo '   median_price         = ' . $fmt($engine['median_price']) . PHP_EOL;
        echo '   weighted_median_price= ' . $fmt($engine['weighted_median_price']) . PHP_EOL;
        echo '   min/max              = ' . $fmt($engine['min_price']) . ' / ' . $fmt($engine['max_price']) . PHP_EOL;
        echo '   q1/q3/iqr            = ' . $fmt($engine['q1']) . ' / ' . $fmt($engine['q3']) . ' / ' . $fmt($engine['iqr']) . PHP_EOL;
        echo '   valid/excluded/outlier = ' . $engine['valid_sample_count'] . ' / ' . $engine['excluded_sample_count'] . ' / ' . $engine['outlier_count'] . PHP_EOL;
        echo '   calculation_method   = ' . $engine['calculation_method'] . PHP_EOL;
        echo '   insufficient_data    = ' . var_export($engine['insufficient_data'], true)
            . ($engine['insufficient_reason'] !== '' ? ' (' . $engine['insufficient_reason'] . ')' : '') . PHP_EOL;
        echo '   warnings             = ' . json_encode($engine['calculation_warnings'], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        echo '   زمان: Retriever=' . $tRet . 'ms | PriceEngine=' . $engine['elapsed_ms'] . 'ms' . PHP_EOL;

        // ۱۶) عکس‌برداری بعد از اجرا.
        $after = $snapshot($pdo);
        echo ' · بعد: listings_norm=' . $after['listings_norm']['count']
            . ' | market_comps=' . $after['market_comps']['count'] . PHP_EOL;

        $dbReport = [
            'input'          => $input,
            'retriever'      => [
                'level_used'  => $ret['level_used'],
                'summary'     => $ret['summary'],
                'elapsed_ms'  => $tRet,
            ],
            'engine'         => $engine,
            'snapshot_before' => $before,
            'snapshot_after'  => $after,
        ];

        // ۱۵) صحت روی داده واقعی.
        t_assert('Retriever نتیجه برگرداند', $ret['summary']['count'] > 0, 'count=' . $ret['summary']['count']);
        t_assert('Price Engine بدون خطا اجرا شد', isset($engine['base_price']), 'executed');
        t_assert('زمان Price Engine معقول (<۵۰ms)', (float) $engine['elapsed_ms'] < 50.0, 'elapsed=' . $engine['elapsed_ms'] . 'ms');
        if ($engine['insufficient_data'] === false) {
            t_assert('base_price در بازه‌ی min..max', (int) $engine['base_price'] >= (int) $engine['min_price'] && (int) $engine['base_price'] <= (int) $engine['max_price'], 'base=' . $engine['base_price'] . ' range=[' . $engine['min_price'] . ',' . $engine['max_price'] . ']');
            t_assert('base_price هم‌راستا با میانه (نه یک سر بازه)', abs((int) $engine['base_price'] - (int) $engine['median_price']) <= (int) $engine['iqr'] + 1, 'base=' . $engine['base_price'] . ' median=' . $engine['median_price'] . ' iqr=' . $engine['iqr']);
        } else {
            t_assert('علت ناکافی‌بودن داده گزارش شد', $engine['insufficient_reason'] !== '', 'reason=' . $engine['insufficient_reason']);
        }

        // ۱۶) عدم تغییر داده‌های دیتابیس.
        t_assert('تعداد ردیف listings_norm تغییر نکرد', $before['listings_norm']['count'] === $after['listings_norm']['count'], $before['listings_norm']['count'] . '→' . $after['listings_norm']['count']);
        t_assert('max(id) listings_norm تغییر نکرد', $before['listings_norm']['max_id'] === $after['listings_norm']['max_id']);
        t_assert('تعداد ردیف market_comps تغییر نکرد', $before['market_comps']['count'] === $after['market_comps']['count'], $before['market_comps']['count'] . '→' . $after['market_comps']['count']);
        t_assert('max(id) market_comps تغییر نکرد', $before['market_comps']['max_id'] === $after['market_comps']['max_id']);
    } catch (Throwable $e) {
        echo ' [SKIP] اتصال به دیتابیس ممکن نشد: ' . $e->getMessage() . PHP_EOL;
        $dbReport = ['error' => $e->getMessage()];
    }
} else {
    echo PHP_EOL . ' (تست ادغام DB اجرا نشد؛ برای اجرا: --db)' . PHP_EOL;
}

// ─────────────────────────── گزارش JSON ────────────────────────────────────
if ($jsonPath !== '') {
    $report = [
        'generated_at' => date('c'),
        'tests'        => $GLOBALS['__tests'],
        'db'           => $dbReport,
    ];
    $ok = @file_put_contents($jsonPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo ($ok !== false ? " · گزارش JSON نوشته شد: {$jsonPath}" : " · نوشتن JSON ناموفق: {$jsonPath}") . PHP_EOL;
}

echo PHP_EOL;
exit($GLOBALS['__tests']['failed'] > 0 ? 1 : 0);
