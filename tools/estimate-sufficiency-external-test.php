<?php
/**
 * سواپین — ابزار تست مرحله ۴ (Data Sufficiency + External Fetch).
 *
 * این ابزار «هسته‌ی خالص» مرحله ۴ را بدون دیتابیس، بدون AI و بدون شبکه‌ی واقعی می‌آزماید.
 * درخواست خارجی (برچین) با یک «Mock Fetcher» جایگزین می‌شود تا هیچ کردیت مصرف نشود و
 * هیچ داده‌ای رد و بدل نشود.
 *
 * پوشش (spec مرحله ۴، بخش ۸):
 *   الف) Data Sufficiency: دیجیتال/خودرو/املاک + قاعده‌ی «نمونه‌های نامرتبط ⇒ sufficient نشود».
 *   ب) External Fetch — ۸ سناریو:
 *     ۱) داده‌ی داخلی کافی ⇒ API فراخوانی نمی‌شود.
 *     ۲) داده‌ی داخلی ناکافی ⇒ External Fetch اجرا می‌شود.
 *     ۳) API داده‌ی معتبر برمی‌گرداند.
 *     ۴) API داده‌ی نامعتبر/تکراری برمی‌گرداند.
 *     ۵) آگهی اقساطی بدون قیمت نقدی مستقل حذف می‌شود.
 *     ۶) API خطا/Timeout می‌دهد.
 *     ۷) داده‌ی خارجی هم کافی نیست.
 *     ۸) هر سه دسته (Digital/Vehicle/RealEstate) جداگانه.
 *     ۹) چندمنبعه‌ی پله‌ای: دیوار ناکافی ⇒ شیپور؛ توقف پس از کفایت.
 *    ۱۰) توقف زودهنگام: دیوار کافی ⇒ شیپور فراخوانی نمی‌شود.
 *   ج) معماری: قرارداد Adapter (دیوار + شیپور) + Cache + Rate Limit.
 *
 * اصول ایمنی:
 *   - هیچ نوشتنی روی DB (این ابزار به DB وصل نمی‌شود).
 *   - هیچ تغییری در listings_norm / market_comps.
 *   - هیچ API واقعی و هیچ AI فراخوانی نمی‌شود (fetcher تزریق‌شده).
 *
 * اجرا:
 *   php tools/estimate-sufficiency-external-test.php
 *   php tools/estimate-sufficiency-external-test.php --json=out.json
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/external.php';

// ─────────────────────────── پارس آرگومان‌ها ───────────────────────────────
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9_\-]+)=(.*)$/i', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z0-9_\-]+)$/i', $a, $m)) {
        $opts[$m[1]] = true;
    }
}
$jsonPath = (string) ($opts['json'] ?? '');

$line  = str_repeat('=', 78);
$dash  = str_repeat('-', 78);
$NOW   = time();
$TMP   = sys_get_temp_dir() . '/swaapin_est_p4_' . getmypid();
@mkdir($TMP, 0775, true);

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

function t_near(float $a, float $b, float $eps = 0.5): bool
{
    return abs($a - $b) <= $eps;
}

// ────────────────────────────── Fixture سازها ──────────────────────────────

/** ساخت query نرمال‌شده‌ی Retriever از ورودی خام (همان مسیر تولید). */
function sx_query(array $input): array
{
    return estimate_retriever_normalize_input($input);
}

/** ساخت یک نتیجه‌ی Retriever (شکل خروجی results). */
function sx_internal_result(array $o = []): array
{
    return array_merge([
        'raw_id'           => 'int-1',
        'brand'            => 'apple',
        'model'            => '13 pro max',
        'storage_gb'       => 256,
        'condition'        => 'used',
        'price'            => 100000000,
        'source'           => 'swaapin',
        'published_at'     => date('Y-m-d'),
        'dqs'              => 0.9,
        'similarity_score' => 92.0,
        'match_level'      => 1,
        'match_reasons'    => [],
    ], $o);
}

/** ساخت خروجی کامل Retriever. */
function sx_retriever_output(array $query, array $results, array $o = []): array
{
    return array_merge([
        'query'               => $query,
        'level_used'          => $results === [] ? null : 1,
        'level_used_name'     => '',
        'insufficient_reason' => $results === [] ? 'no_candidates' : '',
        'results'             => $results,
        'summary'             => [
            'count'            => count($results),
            'per_level_counts' => [],
            'avg_dqs'          => 0.0,
            'avg_similarity'   => 0.0,
        ],
        'log'                 => [],
    ], $o);
}

/** ساخت یک آیتم خارجی به «شکل مشترک» (خروجی fetch/map_item). */
function sx_ext_item(array $o = []): array
{
    static $n = 0;
    $n++;
    return array_merge([
        'ad_id'       => 'dv-' . $n,
        'title'       => 'iPhone 13 Pro Max 256GB',
        'description' => '',
        'price'       => 100000000,
        'price_type'  => 'fixed',
        'currency'    => 'toman',
        'city'        => 'tehran',
        'district'    => '',
        'posted_at'   => date('Y-m-d H:i:s', time() - 3 * 86400),
        'scraped_at'  => null,
        'bumped_at'   => null,
        'url'         => '',
        'attrs'       => [],
        'source'      => 'divar',
        'raw'         => [],
    ], $o);
}

/**
 * Mock Fetcher: به‌جای فراخوانی واقعی برچین.
 *
 * @param list<array<string,mixed>> $items آیتم‌های «شکل مشترک»
 * @param array<string,mixed>       $o     {ok?:bool,error?:string,run_status?:string}
 * @param int                       &$calls شمارنده‌ی فراخوانی (مرجع)
 * @return callable
 */
function sx_mock_fetcher(array $items, array $o = [], ?int &$calls = null): callable
{
    $calls = 0;
    return static function (array $request, array $fetchOpts) use ($items, $o, &$calls): array {
        $calls++;
        return [
            'ok'         => (bool) ($o['ok'] ?? true),
            'error'      => (string) ($o['error'] ?? ''),
            'items'      => (bool) ($o['ok'] ?? true) ? $items : [],
            'run_status' => (string) ($o['run_status'] ?? 'done'),
        ];
    };
}

/** پاک‌سازی یک پوشه‌ی موقت به‌صورت بازگشتی. */
function sx_rmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) ? sx_rmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

echo $line . PHP_EOL;
echo ' سواپین — تست مرحله ۴ (Data Sufficiency + External Fetch)' . PHP_EOL;
echo ' حالت: بدون DB · بدون شبکه‌ی واقعی (Mock) · بدون AI' . PHP_EOL;
echo $line . PHP_EOL;

// ═══════════════════════════ بخش الف — Data Sufficiency ═══════════════════════════

echo PHP_EOL . $line . PHP_EOL;
echo ' بخش الف — Data Sufficiency Engine' . PHP_EOL;
echo $line . PHP_EOL;

// الف-۱) صفر نمونه ⇒ insufficient
t_case('A1', 'صفر نمونه ⇒ insufficient');
$qDigital = sx_query(['subcategory' => 'mobile', 'category' => 'digital', 'brand' => 'apple', 'model' => 'iphone 13 pro max', 'storage_gb' => 256]);
$s0 = estimate_sufficiency_evaluate(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']));
t_assert("وضعیت insufficient", $s0['status'] === 'insufficient', 'status=' . $s0['status']);
t_assert("external_recommended = true", $s0['external_recommended'] === true);
t_assert("دسته = digital", $s0['category'] === 'digital', 'category=' . $s0['category']);

// الف-۲) نمونه‌ی زیاد ولی نامرتبط ⇒ هرگز sufficient نشود (قاعده‌ی محوری spec بخش ۲)
t_case('A2', 'نمونه‌ی زیاد ولی نامرتبط ⇒ sufficient نشود');
$irrelevant = [];
for ($i = 0; $i < 40; $i++) {
    $irrelevant[] = sx_internal_result([
        'raw_id'           => 'irr-' . $i,
        'brand'            => 'samsung',
        'model'            => 'a' . $i,
        'storage_gb'       => 64,
        'similarity_score' => 18.0, // شباهت فاحش‌کم
        'dqs'              => 0.35,
    ]);
}
$sIrr = estimate_sufficiency_evaluate(sx_retriever_output($qDigital, $irrelevant));
t_assert("تعداد نمونه = ۴۰", $sIrr['metrics']['sample_count'] === 40);
t_assert("وضعیت sufficient نیست", $sIrr['status'] !== 'sufficient', 'status=' . $sIrr['status']);
t_assert("دلیل irrelevant_samples ثبت شد", in_array('irrelevant_samples', $sIrr['reasons'], true), 'reasons=' . implode(',', $sIrr['reasons']));

// الف-۳) دیجیتال با نمونه‌های معتبر و مرتبط ⇒ sufficient
t_case('A3', 'دیجیتال: نمونه‌ی معتبر و مرتبط ⇒ sufficient');
$goodDigital = [];
for ($i = 0; $i < 8; $i++) {
    $goodDigital[] = sx_internal_result([
        'raw_id'           => 'g-' . $i,
        'price'            => 99000000 + $i * 500000,
        'similarity_score' => 90.0,
        'dqs'              => 0.9,
    ]);
}
$sGood = estimate_sufficiency_evaluate(sx_retriever_output($qDigital, $goodDigital));
t_assert("وضعیت sufficient", $sGood['status'] === 'sufficient', 'status=' . $sGood['status']);
t_assert("feature_match = ۱", t_near((float) $sGood['metrics']['feature_match'], 1.0, 0.001), 'fm=' . $sGood['metrics']['feature_match']);
t_assert("external_recommended = false", $sGood['external_recommended'] === false);

// الف-۴) تعداد کافی ولی کیفیت پایین ⇒ low_confidence
t_case('A4', 'تعداد کافی ولی کیفیت پایین ⇒ low_confidence');
$lowq = [];
for ($i = 0; $i < 6; $i++) {
    $lowq[] = sx_internal_result([
        'raw_id'           => 'lq-' . $i,
        'price'            => 99000000 + $i * 300000,
        'similarity_score' => 50.0, // بین آستانه‌ی sufficient (۵۵) و مرز low (۴۶.۷۵)
        'dqs'              => 0.42,
    ]);
}
$sLow = estimate_sufficiency_evaluate(sx_retriever_output($qDigital, $lowq));
t_assert("وضعیت low_confidence", $sLow['status'] === 'low_confidence', 'status=' . $sLow['status'] . ' | reasons=' . implode(',', $sLow['reasons']));

// الف-۵) خودرو (key_features اختصاصی دسته)
t_case('A5', 'خودرو: key_features اختصاصی + sufficient');
$qVehicle = sx_query(['subcategory' => 'car', 'category' => 'vehicle', 'brand' => 'toyota', 'model' => 'corolla']);
$veh = [];
for ($i = 0; $i < 7; $i++) {
    $veh[] = sx_internal_result([
        'raw_id'           => 'veh-' . $i,
        'brand'            => 'toyota',
        'model'            => 'corolla',
        'storage_gb'       => null,
        'year'             => 1398,
        'trim'             => 'full',
        'mileage'          => 60000,
        'price'            => 1500000000 + $i * 10000000,
        'similarity_score' => 88.0,
        'dqs'              => 0.85,
    ]);
}
$sVeh = estimate_sufficiency_evaluate(sx_retriever_output($qVehicle, $veh));
t_assert("دسته = vehicle", $sVeh['category'] === 'vehicle', 'category=' . $sVeh['category']);
t_assert("وضعیت sufficient", $sVeh['status'] === 'sufficient', 'status=' . $sVeh['status'] . ' | reasons=' . implode(',', $sVeh['reasons']));
t_assert("key_features خودرو اعمال شد", in_array('mileage', (array) $sVeh['thresholds']['key_features'], true));

// الف-۶) املاک (key_features اختصاصی دسته)
t_case('A6', 'املاک: key_features اختصاصی + sufficient');
$qRe = sx_query(['subcategory' => 'apartment', 'category' => 'real_estate', 'city' => 'tehran', 'model' => '']);
$re = [];
for ($i = 0; $i < 7; $i++) {
    $re[] = sx_internal_result([
        'raw_id'           => 're-' . $i,
        'brand'            => '',
        'model'            => '',
        'storage_gb'       => null,
        'city'             => 'tehran',
        'district'         => 'sadeghieh',
        'area'             => 120,
        'property_type'    => 'apartment',
        'price'            => 5000000000 + $i * 50000000,
        'similarity_score' => 85.0,
        'dqs'              => 0.8,
    ]);
}
$sRe = estimate_sufficiency_evaluate(sx_retriever_output($qRe, $re));
t_assert("دسته = real_estate", $sRe['category'] === 'real_estate', 'category=' . $sRe['category']);
t_assert("وضعیت sufficient", $sRe['status'] === 'sufficient', 'status=' . $sRe['status'] . ' | reasons=' . implode(',', $sRe['reasons']));
t_assert("key_features املاک اعمال شد", in_array('area', (array) $sRe['thresholds']['key_features'], true));

// ═══════════════════════ بخش ب — External Fetch (۸ سناریو) ═══════════════════════

echo PHP_EOL . $line . PHP_EOL;
echo ' بخش ب — External Fetch (Mock Fetcher؛ بدون کردیت واقعی)' . PHP_EOL;
echo $line . PHP_EOL;

$baseOpts = [
    'enabled'      => true,
    'category'     => 'digital',
    'now_ts'       => $NOW,
    'no_cache'     => true,
    'no_ratelimit' => true,
    'cache_dir'    => $TMP . '/cache',
];

// ب-۱) داده‌ی داخلی کافی ⇒ API فراخوانی نمی‌شود
t_case('1', 'داده‌ی داخلی کافی ⇒ هیچ درخواست خارجی');
$calls1 = 0;
$fetcher1 = sx_mock_fetcher([sx_ext_item()], [], $calls1);
$out1 = estimate_external_run(sx_retriever_output($qDigital, $goodDigital), $baseOpts + ['fetcher' => $fetcher1]);
t_assert("وضعیت sufficient", $out1['status'] === 'sufficient', 'status=' . $out1['status']);
t_assert("external_used = false", $out1['external_used'] === false);
t_assert("external_requests = ۰", $out1['external_requests'] === 0, 'req=' . $out1['external_requests']);
t_assert("Fetcher فراخوانی نشد", $calls1 === 0, 'calls=' . $calls1);

// ب-۲) داده‌ی داخلی ناکافی ⇒ External Fetch اجرا می‌شود
t_case('2', 'داده‌ی داخلی ناکافی ⇒ External Fetch اجرا می‌شود');
$validItems = [];
for ($i = 0; $i < 6; $i++) {
    $validItems[] = sx_ext_item(['ad_id' => 'v-' . $i, 'title' => 'آیفون 13 پرو مکس 256 گیگ', 'price' => 98000000 + $i * 400000]);
}
$calls2 = 0;
$fetcher2 = sx_mock_fetcher($validItems, [], $calls2);
$out2 = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['fetcher' => $fetcher2]);
t_assert("external_used = true", $out2['external_used'] === true);
t_assert("external_requests = ۱", $out2['external_requests'] === 1, 'req=' . $out2['external_requests']);
t_assert("Fetcher یک‌بار فراخوانی شد", $calls2 === 1, 'calls=' . $calls2);
t_assert("external.ok = true", $out2['external']['ok'] === true, 'err=' . ($out2['external']['error'] ?? ''));

// ب-۳) API داده‌ی معتبر برمی‌گرداند
t_case('3', 'API داده‌ی معتبر برمی‌گرداند');
t_assert("accepted > ۰", $out2['external']['accepted'] > 0, 'accepted=' . $out2['external']['accepted'] . ' fetched=' . $out2['external']['fetched']);
t_assert("merged = internal + external", $out2['merged']['count'] === (int) $out2['external']['accepted'], 'merged=' . $out2['merged']['count']);
t_assert("کفایت دوباره ارزیابی شد", isset($out2['final_sufficiency']['status']), 'final=' . ($out2['final_sufficiency']['status'] ?? 'n/a'));
$firstRej = $out2['external']['rejected'][0]['reason'] ?? '';
echo '   · نمونه دلیل رد (در صورت وجود): ' . ($firstRej !== '' ? $firstRej : '(بدون رد)') . PHP_EOL;

// ب-۴) API داده‌ی نامعتبر/تکراری برمی‌گرداند
t_case('4', 'API داده‌ی نامعتبر/تکراری ⇒ حذف می‌شود');
$badItems = [
    sx_ext_item(['ad_id' => 'dup-1', 'title' => 'آیفون 13 پرو مکس 256 گیگ']),
    sx_ext_item(['ad_id' => 'dup-1', 'title' => 'آیفون 13 پرو مکس 256 گیگ']), // تکراری
    sx_ext_item(['ad_id' => 'z-1', 'title' => 'آیفون 13 پرو مکس 256 گیگ', 'price' => 0]), // قیمت صفر
    sx_ext_item(['ad_id' => 'z-2', 'title' => 'آیفون 13 پرو مکس 256 گیگ', 'price_type' => 'agreement']), // توافقی
    sx_ext_item(['ad_id' => 'z-3', 'title' => '', 'price' => 99000000]), // عنوان خالی
    sx_ext_item(['ad_id' => 'ok-1', 'title' => 'آیفون 13 پرو مکس 256 گیگ']), // معتبر
];
$calls4 = 0;
$fetcher4 = sx_mock_fetcher($badItems, [], $calls4);
$out4 = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['fetcher' => $fetcher4]);
$reasons4 = array_column($out4['external']['rejected'], 'reason');
t_assert("duplicate_id در دلایل رد هست", in_array('duplicate_id', $reasons4, true), 'reasons=' . implode(',', $reasons4));
t_assert("no_price در دلایل رد هست", in_array('no_price', $reasons4, true), 'reasons=' . implode(',', $reasons4));
t_assert("price_type:agreement در دلایل رد هست", in_array('price_type:agreement', $reasons4, true), 'reasons=' . implode(',', $reasons4));
t_assert("empty_title در دلایل رد هست", in_array('empty_title', $reasons4, true), 'reasons=' . implode(',', $reasons4));
t_assert("accepted < fetched", $out4['external']['accepted'] < $out4['external']['fetched'], 'acc=' . $out4['external']['accepted'] . ' fetched=' . $out4['external']['fetched']);

// ب-۵) آگهی اقساطی بدون قیمت نقدی مستقل ⇒ حذف
t_case('5', 'آگهی اقساطی بدون قیمت نقدی مستقل ⇒ حذف');
$instItems = [
    sx_ext_item(['ad_id' => 'ins-1', 'title' => 'آیفون 13 پرو مکس 256 گیگ اقساطی', 'price_type' => 'agreement']),
    sx_ext_item(['ad_id' => 'ins-2', 'title' => 'آیفون 13 پرو مکس 256 گیگ اقساطی', 'price' => null, 'price_type' => 'fixed']),
];
$calls5 = 0;
$fetcher5 = sx_mock_fetcher($instItems, [], $calls5);
$out5 = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['fetcher' => $fetcher5]);
$reasons5 = array_column($out5['external']['rejected'], 'reason');
t_assert("قیمت اقساطی/توافقی رد شد", in_array('price_type:agreement', $reasons5, true), 'reasons=' . implode(',', $reasons5));
t_assert("آگهی بدون قیمت نقدی رد شد", in_array('no_price', $reasons5, true), 'reasons=' . implode(',', $reasons5));
t_assert("هیچ آیتم اقساطی پذیرفته نشد", $out5['external']['accepted'] === 0, 'accepted=' . $out5['external']['accepted']);

// ب-۶) API خطا/Timeout می‌دهد
t_case('6', 'API خطا/Timeout ⇒ قیمت ساختگی ساخته نمی‌شود');
$calls6 = 0;
$fetcher6 = sx_mock_fetcher([], ['ok' => false, 'error' => 'timeout', 'run_status' => 'error'], $calls6);
$out6 = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['fetcher' => $fetcher6]);
t_assert("external.ok = false", $out6['external']['ok'] === false);
t_assert("error = timeout", ($out6['external']['error'] ?? '') === 'timeout', 'err=' . ($out6['external']['error'] ?? ''));
t_assert("وضعیت = insufficient (مطابق on_error)", $out6['status'] === 'insufficient', 'status=' . $out6['status']);
t_assert("هیچ نتیجه‌ای ادغام نشد", $out6['merged']['count'] === 0, 'merged=' . $out6['merged']['count']);

// استثنا در fetcher هم باید مهار شود
$calls6b = 0;
$fetcher6b = static function () use (&$calls6b): array {
    $calls6b++;
    throw new RuntimeException('connection reset');
};
$out6b = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['fetcher' => $fetcher6b]);
t_assert("استثنا مهار شد و وضعیت محافظه‌کارانه ماند", $out6b['status'] === 'insufficient' && $out6b['external']['ok'] === false, 'status=' . $out6b['status'] . ' err=' . ($out6b['external']['error'] ?? ''));

// ب-۷) داده‌ی خارجی هم کافی نیست
t_case('7', 'داده‌ی خارجی هم کافی نیست ⇒ insufficient/low_confidence');
$fewItems = [
    sx_ext_item(['ad_id' => 'f-1', 'title' => 'آیفون 13 پرو مکس 256 گیگ', 'price' => 99000000]),
];
$calls7 = 0;
$fetcher7 = sx_mock_fetcher($fewItems, [], $calls7);
$out7 = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['fetcher' => $fetcher7]);
t_assert("وضعیت sufficient نیست", $out7['status'] !== 'sufficient', 'status=' . $out7['status']);
t_assert("external.ok = true ولی کافی نیست", $out7['external']['ok'] === true, 'acc=' . $out7['external']['accepted']);

// ب-۸) هر سه دسته
t_case('8', 'هر سه دسته: Digital · Vehicle · RealEstate');

// ۸-الف) دیجیتال — مسیر کامل
$callsD = 0;
$fetcherD = sx_mock_fetcher($validItems, [], $callsD);
$outD = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['fetcher' => $fetcherD]);
t_assert("دیجیتال: accepted > ۰", $outD['external']['accepted'] > 0, 'acc=' . $outD['external']['accepted']);

// ۸-ب) خودرو — معماری چنددسته‌ای؛ ماژول نرمال‌سازی خودرو هنوز 없다 ⇒ رفتار ایمن (بدون قیمت ساختگی)
$qVeh2 = sx_query(['subcategory' => 'car', 'category' => 'vehicle', 'brand' => 'toyota', 'model' => 'corolla']);
$callsV = 0;
$fetcherV = sx_mock_fetcher([
    sx_ext_item(['ad_id' => 'car-1', 'title' => 'تویوتا کرولا 1398', 'price' => 1500000000, 'city' => 'tehran']),
], [], $callsV);
$outV = estimate_external_run(sx_retriever_output($qVeh2, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['category' => 'vehicle', 'fetcher' => $fetcherV]);
t_assert("خودرو: درخواست خارجی ارسال شد", $outV['external_used'] === true, 'used=' . ($outV['external_used'] ? 'true' : 'false'));
t_assert("خودرو: بدون ماژول نرمال‌سازی، هیچ آیتمی پذیرفته نشد", $outV['external']['accepted'] === 0, 'acc=' . $outV['external']['accepted']);
t_assert("خودرو: وضعیت محافظه‌کارانه (بدون قیمت ساختگی)", $outV['status'] !== 'sufficient', 'status=' . $outV['status']);

// ۸-ج) املاک — همان رفتار ایمن
$qRe2 = sx_query(['subcategory' => 'apartment', 'category' => 'real_estate', 'city' => 'tehran']);
$callsR = 0;
$fetcherR = sx_mock_fetcher([
    sx_ext_item(['ad_id' => 're-1', 'title' => 'آپارتمان 120 متری', 'price' => 5000000000, 'city' => 'tehran']),
], [], $callsR);
$outR = estimate_external_run(sx_retriever_output($qRe2, [], ['insufficient_reason' => 'no_candidates']), $baseOpts + ['category' => 'real_estate', 'fetcher' => $fetcherR]);
t_assert("املاک: درخواست خارجی ارسال شد", $outR['external_used'] === true);
t_assert("املاک: بدون ماژول نرمال‌سازی، هیچ آیتمی پذیرفته نشد", $outR['external']['accepted'] === 0, 'acc=' . $outR['external']['accepted']);
t_assert("املاک: وضعیت محافظه‌کارانه (بدون قیمت ساختگی)", $outR['status'] !== 'sufficient', 'status=' . $outR['status']);

// ب-۹) چندمنبعه‌ی پله‌ای: اول دیوار ناکافی ⇒ سپس شیپور؛ توقف پس از رسیدن به کفایت
t_case('9', 'چندمنبعه‌ی پله‌ای: دیوار ناکافی ⇒ شیپور (توقف پس از کفایت)');
$seqSources = [
    ['adapter' => 'barchin',  'actor' => 'divar-scraper',    'source' => 'divar'],
    ['adapter' => 'sheypoor', 'actor' => 'sheypoor-scraper', 'source' => 'sheypoor'],
];
$seqSheypoorItems = [];
for ($i = 0; $i < 7; $i++) {
    $seqSheypoorItems[] = sx_ext_item(['ad_id' => 'sh-' . $i, 'title' => 'آیفون 13 پرو مکس 256 گیگ', 'price' => 98000000 + $i * 300000]);
}
$callsSeq    = 0;
$sourcesSeen = [];
$fetcherSeq  = static function (array $request, array $fetchOpts) use ($seqSheypoorItems, &$callsSeq, &$sourcesSeen): array {
    $callsSeq++;
    $src = (string) ($fetchOpts['source'] ?? '');
    $sourcesSeen[] = $src;
    if ($src === 'divar') {
        // دیوار: یک نمونه ⇒ ناکافی؛ باید به منبع بعدی برود.
        return [
            'ok' => true, 'error' => '', 'run_status' => 'done',
            'items' => [sx_ext_item(['ad_id' => 'dv-only', 'title' => 'آیفون 13 پرو مکس 256 گیگ', 'price' => 99000000])],
        ];
    }
    return ['ok' => true, 'error' => '', 'items' => $seqSheypoorItems, 'run_status' => 'done'];
};
$outSeq = estimate_external_run(
    sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']),
    array_merge($baseOpts, ['sources' => $seqSources, 'fetcher' => $fetcherSeq])
);
t_assert("هر دو منبع به‌ترتیب فراخوانی شدند", $callsSeq === 2, 'calls=' . $callsSeq);
t_assert("ترتیب منابع: دیوار سپس شیپور", $sourcesSeen === ['divar', 'sheypoor'], 'seen=' . implode(',', $sourcesSeen));
t_assert("external_requests = ۲", $outSeq['external_requests'] === 2, 'req=' . $outSeq['external_requests']);
t_assert("منبع دوم در خروجی ثبت شد", ($outSeq['sources'][1]['source'] ?? '') === 'sheypoor', 'srcs=' . implode(',', array_column($outSeq['sources'], 'source')));
t_assert("پس از کفایت، زنجیره متوقف شد", $outSeq['status'] === 'sufficient', 'status=' . $outSeq['status']);

// ب-۱۰) توقف زودهنگام: دیوار به‌تنهایی کافی ⇒ شیپور فراخوانی نمی‌شود
t_case('10', 'توقف زودهنگام: دیوار کافی ⇒ شیپور فراخوانی نمی‌شود');
$callsEarly    = 0;
$sourcesEarly  = [];
$fetcherEarly  = static function (array $request, array $fetchOpts) use ($validItems, &$callsEarly, &$sourcesEarly): array {
    $callsEarly++;
    $sourcesEarly[] = (string) ($fetchOpts['source'] ?? '');
    return ['ok' => true, 'error' => '', 'items' => $validItems, 'run_status' => 'done'];
};
$outEarly = estimate_external_run(
    sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']),
    array_merge($baseOpts, ['sources' => $seqSources, 'fetcher' => $fetcherEarly])
);
t_assert("فقط دیوار فراخوانی شد", $callsEarly === 1, 'calls=' . $callsEarly);
t_assert("شیپور فراخوانی نشد", $sourcesEarly === ['divar'], 'seen=' . implode(',', $sourcesEarly));
t_assert("external_requests = ۱", $outEarly['external_requests'] === 1, 'req=' . $outEarly['external_requests']);

// ═══════════════════════ بخش ج — معماری · Cache · Rate Limit ═══════════════════════

echo PHP_EOL . $line . PHP_EOL;
echo ' بخش ج — معماری · Cache · Rate Limit' . PHP_EOL;
echo $line . PHP_EOL;

// ج-۱) قرارداد Adapter
t_case('C1', 'قرارداد Adapter');
$supported = estimate_adapter_supported();
t_assert("آداپتر barchin ثبت شده", in_array('barchin', $supported, true), 'supported=' . implode(',', $supported));
$manifest = estimate_adapter_load('barchin');
$errors = estimate_adapter_validate('barchin', $manifest);
t_assert("manifest برچین با قرارداد می‌خواند", $errors === [], 'errors=' . implode(' | ', $errors));
t_assert("map_item ∈ manifest", is_callable($manifest['map_item'] ?? null));

// ج-۱-ب) آداپتر شیپور (منبع دوم) هم با قرارداد می‌خواند
t_assert("آداپتر sheypoor ثبت شده", in_array('sheypoor', $supported, true), 'supported=' . implode(',', $supported));
$shManifest = estimate_adapter_load('sheypoor');
$shErrors = estimate_adapter_validate('sheypoor', $shManifest);
t_assert("manifest شیپور با قرارداد می‌خواند", $shErrors === [], 'errors=' . implode(' | ', $shErrors));

// ج-۲) Map آیتم خام دیوار → شکل مشترک
t_case('C2', 'نگاشت آیتم خام دیوار (map_item)');
$mapped = estimate_adapter_barchin_map_item([
    'adId' => 'dv-xyz', 'title' => 'آیفون 13', 'price' => 90000000, 'priceType' => 'fixed',
    'currency' => 'toman', 'location' => ['city' => 'tehran'], 'postedAt' => '2026-11-01T10:00:00',
]);
t_assert("map_item شناسه را حفظ می‌کند", ($mapped['ad_id'] ?? '') === 'dv-xyz', 'ad=' . ($mapped['ad_id'] ?? 'n/a'));
t_assert("map_item قیمت را منتقل می‌کند", ($mapped['price'] ?? null) === 90000000);
t_assert("map_item بدون adId ⇒ null", estimate_adapter_barchin_map_item(['title' => 'x']) === null);

// ج-۳) Cache (بدون DB؛ فایل مستقل)
t_case('C3', 'Cache داده‌ی خارجی (فایل مستقل، بدون DB)');
$cacheDir = $TMP . '/cache2';
$cacheItems = [];
for ($i = 0; $i < 4; $i++) {
    $cacheItems[] = sx_ext_item(['ad_id' => 'c-' . $i, 'title' => 'آیفون 13 پرو مکس 256 گیگ', 'price' => 97000000 + $i * 300000]);
}
$callsC1 = 0;
$fetchC1 = sx_mock_fetcher($cacheItems, [], $callsC1);
$cOpts = ['enabled' => true, 'category' => 'digital', 'now_ts' => $NOW, 'no_ratelimit' => true, 'cache_dir' => $cacheDir, 'fetcher' => $fetchC1];
$r1 = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $cOpts);
$callsC2 = 0;
$fetchC2 = sx_mock_fetcher($cacheItems, [], $callsC2);
$r2 = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $cOpts + ['fetcher' => $fetchC2]);
t_assert("اجرای اول: cache_hit = false", $r1['cache_hit'] === false);
t_assert("اجرای دوم: cache_hit = true", $r2['cache_hit'] === true, 'cache_hit=' . ($r2['cache_hit'] ? 'true' : 'false'));
t_assert("اجرای دوم: Fetcher فراخوانی نشد", $callsC2 === 0, 'calls=' . $callsC2);

// ج-۴) Rate Limit
t_case('C4', 'Rate Limit (پنجره‌ی درخواست)');
$rlDir = $TMP . '/cache3';
$rlOpts = ['enabled' => true, 'category' => 'digital', 'now_ts' => $NOW, 'no_cache' => true, 'cache_dir' => $rlDir, 'no_ratelimit' => false];
$maxReq = (int) swaapin_estimate_cfg('core.external.rate_limit.max_requests', 5);
for ($i = 0; $i < $maxReq; $i++) {
    estimate_external_ratelimit_record($NOW, $rlOpts);
}
$callsRl = 0;
$fetchRl = sx_mock_fetcher([sx_ext_item(['ad_id' => 'rl-1', 'title' => 'آیفون 13 پرو مکس 256 گیگ'])], [], $callsRl);
$outRl = estimate_external_run(sx_retriever_output($qDigital, [], ['insufficient_reason' => 'no_candidates']), $rlOpts + ['fetcher' => $fetchRl]);
t_assert("درخواست محدود شد (rate_window_exceeded)", ($outRl['external']['error'] ?? '') === 'rate_window_exceeded', 'err=' . ($outRl['external']['error'] ?? ''));
t_assert("Fetcher فراخوانی نشد", $callsRl === 0, 'calls=' . $callsRl);
t_assert("وضعیت محافظه‌کارانه", $outRl['status'] !== 'sufficient', 'status=' . $outRl['status']);

// ج-۵) نگاشت دسته‌ی اختصاصی هر منبع (دیوار: mobile-phones · شیپور: mobile-tablet)
t_case('C5', 'نگاشت دسته‌ی اختصاصی منابع');
$srcs = estimate_external_sources();
t_assert("ترتیب منابع: divar سپس sheypoor", array_column($srcs, 'source') === ['divar', 'sheypoor'], 'srcs=' . implode(',', array_column($srcs, 'source')));
$ctxDivar = estimate_external_build_ctx(sx_retriever_output($qDigital, []), 'digital', ['source' => 'divar']);
t_assert("دیوار: category_slug = mobile-phones", ($ctxDivar['category_slug'] ?? '') === 'mobile-phones', 'slug=' . ($ctxDivar['category_slug'] ?? 'n/a'));
$sheypoorDef = $srcs[1] ?? [];
$ctxSh = estimate_external_build_ctx(sx_retriever_output($qDigital, []), 'digital', [
    'source'       => 'sheypoor',
    'category_map' => (array) ($sheypoorDef['category_map'] ?? []),
]);
t_assert("شیپور: category_slug = mobile-tablet", ($ctxSh['category_slug'] ?? '') === 'mobile-tablet', 'slug=' . ($ctxSh['category_slug'] ?? 'n/a'));

// ─────────────────────────── خلاصه ─────────────────────────────────────────
echo PHP_EOL . $dash . PHP_EOL;
printf("خلاصه: %d موفق، %d ناموفق%s", $GLOBALS['__tests']['passed'], $GLOBALS['__tests']['failed'], PHP_EOL);
echo $dash . PHP_EOL;

// ─────────────────────────── گزارش JSON ────────────────────────────────────
if ($jsonPath !== '') {
    $report = [
        'generated_at'       => date('c'),
        'mode'               => 'mock_no_db_no_network',
        'tests'              => $GLOBALS['__tests'],
        'sufficiency'        => [
            'digital_irrelevant' => $sIrr['status'],
            'digital_good'       => $sGood['status'],
            'digital_low'        => $sLow['status'],
            'vehicle_good'       => $sVeh['status'],
            'real_estate_good'   => $sRe['status'],
        ],
        'external_scenarios' => [
            's1_internal_sufficient_external_requests' => $out1['external_requests'],
            's2_external_requests'                     => $out2['external_requests'],
            's2_accepted'                              => $out2['external']['accepted'],
            's4_fetched'                               => $out4['external']['fetched'],
            's4_accepted'                              => $out4['external']['accepted'],
            's6_error'                                 => $out6['external']['error'],
            's6_status'                                => $out6['status'],
            's8_digital_accepted'                      => $outD['external']['accepted'],
            's8_vehicle_accepted'                      => $outV['external']['accepted'],
            's8_real_estate_accepted'                  => $outR['external']['accepted'],
            's9_sequential_requests'                   => $outSeq['external_requests'],
            's9_sequential_sources'                    => array_column($outSeq['sources'], 'source'),
            's9_sequential_status'                     => $outSeq['status'],
            's10_early_stop_requests'                  => $outEarly['external_requests'],
        ],
    ];
    $ok = @file_put_contents($jsonPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo ($ok !== false ? " · گزارش JSON نوشته شد: {$jsonPath}" : " · نوشتن JSON ناموفق: {$jsonPath}") . PHP_EOL;
}

// پاک‌سازی موقت
sx_rmdir($TMP);

echo PHP_EOL;
exit($GLOBALS['__tests']['failed'] > 0 ? 1 : 0);
