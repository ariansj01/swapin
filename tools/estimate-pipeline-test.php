<?php
/**
 * سواپین — ابزار تست مرحله ۸ (Pipeline مرکزی + API Integration).
 *
 * دو بخش مجزا:
 *   بخش الف — Mock (بدون DB، بدون شبکه‌ی واقعی، بدون AI):
 *     ۱۵ سناریوی spec بخش ۸ روی Orchestrator (با تزریق ورودی Retriever و Fetcher).
 *   بخش ب — Integration (محیط‌محور؛ در نبود XAMPP/سرور خودکار SKIP می‌شود):
 *     - اتصال واقعی به DB بازار (فقط خواندن) در صورت دسترسی.
 *     - آزمون HTTP endpoint واقعی (CSRF / متد) در صورت اجرای وب‌سرور محلی.
 *
 * اصول ایمنی:
 *   - هیچ نوشتنی روی market_comps / listings_norm (این ابزار فقط SELECT/هیچ).
 *   - External Fetch با Mock Fetcher؛ هیچ کردیت واقعی مصرف نمی‌شود.
 *   - هیچ Migration و هیچ تغییر DB.
 *
 * اجرا:
 *   php tools/estimate-pipeline-test.php
 *   php tools/estimate-pipeline-test.php --json=out.json
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/orchestrator.php';
require_once __DIR__ . '/../includes/security.php'; // برای آزمون مستقیم primitive محدودیت نرخ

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

$line = str_repeat('=', 78);
$NOW  = time();
$TMP  = sys_get_temp_dir() . '/swaapin_est_p8_' . getmypid();
@mkdir($TMP, 0775, true);

// ─────────────────────────── چارچوب تست سبک ────────────────────────────────
$GLOBALS['__tests'] = ['passed' => 0, 'failed' => 0, 'skipped' => 0, 'items' => []];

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

function t_skip(string $label, string $detail = ''): void
{
    $GLOBALS['__tests']['skipped']++;
    $GLOBALS['__tests']['items'][] = ['label' => $label, 'ok' => null, 'detail' => $detail];
    echo "   [SKIP] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
}

// ────────────────────────────── Fixture سازها ──────────────────────────────

/** ساخت نتیجه‌ی داخلی Retriever (شکل results). */
function pt_result(array $o = []): array
{
    return array_merge([
        'raw_id'           => 'pt-1',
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
        'price_flag'       => 'ok',
        'item_type'        => 'device_original',
        'include_in_stats' => 1,
    ], $o);
}

/** ساخت خروجی کامل Retriever. */
function pt_retriever_output(array $query, array $results, array $o = []): array
{
    return array_merge([
        'query'               => $query,
        'level_used'          => $results === [] ? null : 1,
        'level_used_name'     => '',
        'insufficient_reason' => $results === [] ? 'no_candidates' : '',
        'results'             => $results,
        'summary'             => ['count' => count($results), 'per_level_counts' => [], 'avg_dqs' => 0.0, 'avg_similarity' => 0.0],
        'log'                 => [],
    ], $o);
}

/** ساخت آیتم خارجی به «شکل مشترک». */
function pt_ext_item(array $o = []): array
{
    static $n = 0;
    $n++;
    return array_merge([
        'ad_id'       => 'ptext-' . $n,
        'title'       => 'آیفون 13 پرو مکس 256 گیگ',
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

/** Mock Fetcher. */
function pt_mock_fetcher(array $items, array $o = [], ?int &$calls = null): callable
{
    $calls = 0;
    return static function (array $request, array $fetchOpts) use ($items, $o, &$calls): array {
        $calls++;
        if (!empty($o['throw'])) {
            throw new RuntimeException((string) ($o['error'] ?? 'mock_fetch_error'));
        }
        return [
            'ok'         => (bool) ($o['ok'] ?? true),
            'error'      => (string) ($o['error'] ?? ''),
            'items'      => (bool) ($o['ok'] ?? true) ? $items : [],
            'run_status' => (string) ($o['run_status'] ?? 'done'),
        ];
    };
}

// ورودی پایه‌ی موبایل (دیجیتال) و نمونه‌های «کافی و مرتبط».
$mobileInput = [
    'subcategory' => 'mobile',
    'category'    => 'digital',
    'brand'       => 'apple',
    'model'       => 'iphone 13 pro max',
    'storage_gb'  => 256,
    'condition'   => 'used',
];
$mobileQuery = estimate_retriever_normalize_input($mobileInput);

$goodResults = [];
for ($i = 0; $i < 8; $i++) {
    $goodResults[] = pt_result(['raw_id' => 'good-' . $i, 'price' => 99000000 + $i * 500000]);
}
$goodRetriever = pt_retriever_output($mobileQuery, $goodResults);

// نمونه‌های کم‌کیفیت (برای سناریوی Confidence پایین).
$lowResults = [];
for ($i = 0; $i < 6; $i++) {
    $lowResults[] = pt_result([
        'raw_id' => 'low-' . $i,
        'brand' => 'samsung',
        'model' => 's21',
        'storage_gb' => 64,
        'price' => 99000000 + $i * 300000,
        'similarity_score' => 35.0,
        'dqs' => 0.30,
    ]);
}

echo $line . PHP_EOL;
echo ' سواپین — تست مرحله ۸ (Pipeline Orchestration + API)' . PHP_EOL;
echo ' بخش الف: Mock (بدون DB/شبکه/AI) · بخش ب: Integration (محیط‌محور)' . PHP_EOL;
echo $line . PHP_EOL;

// ══════════════════════════ بخش الف — Mock (۱۵ سناریو) ══════════════════════════
echo PHP_EOL . $line . PHP_EOL . ' بخش الف — Mock Pipeline (۱۵ سناریوی spec بخش ۸)' . PHP_EOL . $line . PHP_EOL;

// ۱) تخمین موفق موبایل با داده‌ی داخلی
t_case('1', 'تخمین موفق موبایل با داده‌ی داخلی');
$r1 = estimate_pipeline_run($mobileInput, ['retriever_output' => $goodRetriever, 'now_ts' => $NOW]);
t_assert('status = ok', $r1['status'] === 'ok', 'status=' . $r1['status']);
t_assert('estimated_price عددی مثبت', is_int($r1['estimated_price']) && $r1['estimated_price'] > 0, 'price=' . var_export($r1['estimated_price'], true));
t_assert('currency = IRT', $r1['currency'] === 'IRT', 'cur=' . $r1['currency']);
t_assert('price_range موجود', is_array($r1['price_range']) && isset($r1['price_range']['low'], $r1['price_range']['high']));
t_assert('confidence_score موجود', $r1['confidence_score'] !== null, 'score=' . var_export($r1['confidence_score'], true));
t_assert('sample_count = ۸', (int) $r1['sample_count'] === 8, 'n=' . $r1['sample_count']);
t_assert('همه‌ی مراحل در pipeline.stages', isset($r1['pipeline']['stages']['validate'], $r1['pipeline']['stages']['retriever'], $r1['pipeline']['stages']['sufficiency'], $r1['pipeline']['stages']['pricing'], $r1['pipeline']['stages']['adjustment'], $r1['pipeline']['stages']['supervisor'], $r1['pipeline']['stages']['confidence']));

// ۲) تخمین موبایل با External Fetch (Mock)
t_case('2', 'تخمین موبایل با External Fetch (Mock Fetcher)');
$extItems = [];
for ($i = 0; $i < 7; $i++) {
    $extItems[] = pt_ext_item(['ad_id' => 'e-' . $i, 'price' => 98000000 + $i * 400000]);
}
$calls2 = 0;
$fetcher2 = pt_mock_fetcher($extItems, [], $calls2);
$r2 = estimate_pipeline_run($mobileInput, [
    'retriever_output' => pt_retriever_output($mobileQuery, [], ['insufficient_reason' => 'no_candidates']),
    'fetcher'          => $fetcher2,
    'external_enabled' => true,
    'no_cache'         => true,
    'no_ratelimit'     => true,
    'cache_dir'        => $TMP . '/cache',
    'now_ts'           => $NOW,
]);
t_assert('external_used = true', ($r2['data_source_summary']['external_used'] ?? false) === true, 'used=' . var_export($r2['data_source_summary']['external_used'] ?? null, true));
t_assert('fetcher فراخوانی شد', $calls2 >= 1, 'calls=' . $calls2);
t_assert('estimated_price تولید شد', is_int($r2['estimated_price']) && $r2['estimated_price'] > 0, 'price=' . var_export($r2['estimated_price'], true));

// ۳) داده‌ی ناکافی ⇒ قیمت null و دلیل مشخص
t_case('3', 'داده‌ی ناکافی ⇒ estimated_price = null');
$r3 = estimate_pipeline_run($mobileInput, [
    'retriever_output' => pt_retriever_output($mobileQuery, [], ['insufficient_reason' => 'no_candidates']),
    'external_enabled' => false,
    'now_ts'           => $NOW,
]);
t_assert('status = insufficient_data', $r3['status'] === 'insufficient_data', 'status=' . $r3['status']);
t_assert('estimated_price = null', $r3['estimated_price'] === null);
t_assert('دلیل ناکافی‌بودن ثبت شد', (bool) array_filter($r3['limitations'], static fn ($l) => str_starts_with((string) $l, 'insufficient_data:')), 'lim=' . implode(',', $r3['limitations']));

// ۴) خطای برچین ⇒ (الف) داخلی کافی ⇒ اصلاً فراخوانی نمی‌شود؛ (ب) داخلی ناکافی ⇒ تخریب کنترل‌شده
t_case('4', 'خطای برچین ⇒ غیرکشنده و بدون قیمت ساختگی');
$calls4 = 0;
$fetcher4 = pt_mock_fetcher([], ['throw' => true, 'error' => 'barkhin 500'], $calls4);
$r4a = estimate_pipeline_run($mobileInput, [
    'retriever_output' => $goodRetriever,
    'fetcher'          => $fetcher4,
    'external_enabled' => true,
    'no_cache'         => true,
    'no_ratelimit'     => true,
    'cache_dir'        => $TMP . '/cache',
    'now_ts'           => $NOW,
]);
t_assert('داخلی کافی ⇒ fetcher فراخوانی نشد', $calls4 === 0, 'calls=' . $calls4);
t_assert('قیمت حفظ شد', is_int($r4a['estimated_price']) && $r4a['estimated_price'] > 0, 'price=' . var_export($r4a['estimated_price'], true));

$calls4b = 0;
$fetcher4b = pt_mock_fetcher([], ['throw' => true, 'error' => 'barkhin 500'], $calls4b);
$r4b = estimate_pipeline_run($mobileInput, [
    'retriever_output' => pt_retriever_output($mobileQuery, [], ['insufficient_reason' => 'no_candidates']),
    'fetcher'          => $fetcher4b,
    'external_enabled' => true,
    'no_cache'         => true,
    'no_ratelimit'     => true,
    'cache_dir'        => $TMP . '/cache',
    'now_ts'           => $NOW,
]);
t_assert('خطای برچین باعث fatal نشد', isset($r4b['status']), 'status=' . ($r4b['status'] ?? '?'));
t_assert('قیمت ساختگی تولید نشد', $r4b['estimated_price'] === null);
t_assert('خطای خارجی قابل‌ردیابی است', (string) ($r4b['explanation']['external']['error'] ?? '') !== '' || (bool) array_filter($r4b['limitations'], static fn ($l) => str_starts_with((string) $l, 'external_note:')), 'ext=' . ($r4b['explanation']['external']['error'] ?? ''));

// ۵) خطای AI ⇒ فقط هشدار، بدون توقف
t_case('5', 'خطای AI ⇒ قیمت محاسبه می‌شود (بدون توقف)');
$r5 = estimate_pipeline_run($mobileInput, [
    'retriever_output' => $goodRetriever,
    'supervisor_output' => [
        'status' => 'passed', 'risk_score' => 0, 'warnings' => [], 'detected_issues' => [],
        'explanation' => '', 'recommended_action' => 'accept',
        'supervision' => ['enabled' => true, 'ai_status' => 'error', 'ai_errors' => ['timeout']],
    ],
    'now_ts' => $NOW,
]);
t_assert('قیمت محاسبه شد', is_int($r5['estimated_price']) && $r5['estimated_price'] > 0, 'price=' . var_export($r5['estimated_price'], true));
t_assert('هشدار خطای AI ثبت شد', in_array('ai_supervisor:error', $r5['warnings'], true), 'warn=' . implode(',', $r5['warnings']));

// ۶) Supervisor rejected ⇒ علامت‌گذاری برای بررسی انسانی
t_case('6', 'Supervisor rejected ⇒ flagged/manual_check');
$r6 = estimate_pipeline_run($mobileInput, [
    'retriever_output' => $goodRetriever,
    'supervisor_output' => [
        'status' => 'rejected', 'risk_score' => 65,
        'warnings' => ['contradiction'], 'detected_issues' => [['code' => 'price_dispersion', 'severity' => 'critical']],
        'explanation' => '', 'recommended_action' => 'manual_check',
        'supervision' => ['enabled' => true, 'ai_status' => 'ok'],
    ],
    'now_ts' => $NOW,
]);
t_assert('status = flagged', $r6['status'] === 'flagged', 'status=' . $r6['status']);
t_assert('recommended_action = manual_check', $r6['recommended_action'] === 'manual_check', 'act=' . $r6['recommended_action']);
t_assert('محدودیت بررسی انسانی ثبت شد', in_array('supervisor_rejected_manual_review', $r6['limitations'], true), 'lim=' . implode(',', $r6['limitations']));

// ۷) Confidence پایین (نمونه‌های کم‌کیفیت، اجرای واقعی)
t_case('7', 'Confidence پایین ⇒ سطح high نمی‌شود');
$r7 = estimate_pipeline_run($mobileInput, [
    'retriever_output' => pt_retriever_output($mobileQuery, $lowResults),
    'supervisor_output' => [
        'status' => 'warning',
        'risk_score' => 60,
        'warnings' => ['low_quality_comps'],
        'detected_issues' => [],
        'recommended_action' => 'review',
        'supervision' => ['enabled' => true, 'ai_status' => 'ok'],
    ],
    'now_ts' => $NOW,
]);
t_assert(
    'اطمینان کمتر از تخمین خوب یا اقدام محافظه‌کارانه',
    ((int) ($r7['confidence_score'] ?? 100) < (int) ($r1['confidence_score'] ?? 0))
        || estimate_pipeline_action_rank((string) $r7['recommended_action']) >= estimate_pipeline_action_rank('review'),
    'level=' . $r7['confidence_level'] . ' score=' . var_export($r7['confidence_score'], true) . ' act=' . $r7['recommended_action']
);
t_assert('recommended_action محافظه‌کارانه', estimate_pipeline_action_rank((string) $r7['recommended_action']) >= estimate_pipeline_action_rank('review'), 'act=' . $r7['recommended_action']);

// ۸) ورودی نامعتبر
t_case('8', 'ورودی نامعتبر ⇒ status=error و بدون قیمت');
$r8 = estimate_pipeline_run(['subcategory' => 'mobile', 'category' => 'digital', 'brand' => '', 'model' => ''], ['retriever_output' => pt_retriever_output($mobileQuery, $goodResults), 'now_ts' => $NOW]);
t_assert('status = error', $r8['status'] === 'error', 'status=' . $r8['status']);
t_assert('estimated_price = null', $r8['estimated_price'] === null);
t_assert('خطای فیلد برند ثبت شد', (bool) array_filter((array) ($r8['explanation']['field_errors'] ?? []), static fn ($v, $k) => $k === 'brand', ARRAY_FILTER_USE_BOTH), 'err=' . json_encode($r8['explanation']['field_errors'] ?? [], JSON_UNESCAPED_UNICODE));

// ۹) Rate Limit (بدون HTTP؛ آزمون مستقیم primitive)
t_case('9', 'Rate Limit ⇒ بعد از سقف، مسدود');
$rlAction = 'estimate_pipeline_test_' . getmypid() . '_' . $NOW;
$ip = preg_replace('/[^a-fA-F0-9\.:]/', '', client_ip()) ?: '0';
$rlFile = rate_limit_storage_dir() . '/' . hash('sha256', $rlAction . '|' . $ip) . '.json';
$a1 = rate_limit_ip($rlAction, 2, 3600);
$a2 = rate_limit_ip($rlAction, 2, 3600);
$a3 = rate_limit_ip($rlAction, 2, 3600);
t_assert('اولین دو درخواست مجاز', $a1 === true && $a2 === true, "a1={$a1} a2={$a2}");
t_assert('درخواست سوم مسدود', $a3 === false, 'a3=' . var_export($a3, true));
@unlink($rlFile);

// ۱۰) Timeout (Fetcher تایم‌اوت) داخلی ناکافی ⇒ تخریب کنترل‌شده (بدون قیمت ساختگی)
t_case('10', 'Timeout منبع خارجی ⇒ غیرکشنده');
$calls10 = 0;
$fetcher10 = pt_mock_fetcher([], ['throw' => true, 'error' => 'timeout'], $calls10);
$r10 = estimate_pipeline_run($mobileInput, [
    'retriever_output' => pt_retriever_output($mobileQuery, [], ['insufficient_reason' => 'no_candidates']),
    'fetcher'          => $fetcher10,
    'external_enabled' => true,
    'no_cache'         => true,
    'no_ratelimit'     => true,
    'cache_dir'        => $TMP . '/cache',
    'now_ts'           => $NOW,
]);
t_assert('Timeout باعث fatal نشد', isset($r10['status']), 'status=' . ($r10['status'] ?? '?'));
t_assert('قیمت ساختگی تولید نشد', $r10['estimated_price'] === null);
t_assert('مرحله‌ی external ثبت شد', isset($r10['pipeline']['stages']['external']));

// ۱۱) خروجی JSON استاندارد (کلیدهای spec بخش ۵)
t_case('11', 'خروجی JSON استاندارد');
$required = ['status', 'category', 'estimated_price', 'price_range', 'confidence_score', 'confidence_level', 'currency', 'sample_count', 'data_source_summary', 'market_trend', 'warnings', 'limitations', 'explanation', 'recommended_action'];
$missing = array_values(array_filter($required, static fn ($k) => !array_key_exists($k, $r1)));
$json = json_encode($r1, JSON_UNESCAPED_UNICODE);
$round = is_string($json) ? json_decode($json, true) : null;
t_assert('همه‌ی کلیدهای الزامی موجود', $missing === [], 'missing=' . implode(',', $missing));
t_assert('قابل‌سریال‌سازی JSON و بازخوانی', is_array($round) && ($round['status'] ?? null) === $r1['status']);

// ۱۲) AI قیمت را تغییر نمی‌دهد (passed vs rejected)
t_case('12', 'AI/Supervisor قیمت را تغییر نمی‌دهد');
$r12a = estimate_pipeline_run($mobileInput, ['retriever_output' => $goodRetriever, 'supervisor_output' => ['status' => 'passed', 'risk_score' => 0, 'warnings' => [], 'detected_issues' => [], 'recommended_action' => 'accept', 'supervision' => ['enabled' => true, 'ai_status' => 'ok']], 'now_ts' => $NOW]);
$r12b = estimate_pipeline_run($mobileInput, ['retriever_output' => $goodRetriever, 'supervisor_output' => ['status' => 'rejected', 'risk_score' => 80, 'warnings' => [], 'detected_issues' => [], 'recommended_action' => 'manual_check', 'supervision' => ['enabled' => true, 'ai_status' => 'ok']], 'now_ts' => $NOW]);
t_assert('قیمت در دو حالت یکسان است', $r12a['estimated_price'] === $r12b['estimated_price'], 'a=' . var_export($r12a['estimated_price'], true) . ' b=' . var_export($r12b['estimated_price'], true));
t_assert('فقط وضعیت تغییر کرد', $r12a['status'] === 'ok' && $r12b['status'] === 'flagged');

// ۱۳) عدم اجرای Trend/Evaluation در درخواست عادی
t_case('13', 'Trend/Evaluation در درخواست عادی اجرا نمی‌شوند');
t_assert('market_trend = null', $r1['market_trend'] === null);
t_assert('مرحله‌ی trend/evaluation در stages نیست', !isset($r1['pipeline']['stages']['trend'], $r1['pipeline']['stages']['evaluation']));

// ۱۴) جداسازی دسته‌ها: هر دسته با داده کافی تخمین می‌دهد؛ کلیدهای اجباری متفاوت‌اند.
t_case('14', 'جداسازی دسته‌ها (digital / vehicle / real_estate)');
$vehInput = ['subcategory' => 'car', 'category' => 'vehicle', 'brand' => 'toyota', 'model' => 'corolla'];
$vehQuery = estimate_retriever_normalize_input($vehInput);
$vehResults = [];
for ($i = 0; $i < 7; $i++) {
    $vehResults[] = pt_result(['raw_id' => 'veh-' . $i, 'brand' => 'toyota', 'model' => 'corolla', 'storage_gb' => null, 'year' => 1398, 'trim' => 'full', 'mileage' => 60000, 'price' => 1500000000 + $i * 10000000, 'similarity_score' => 88.0, 'dqs' => 0.85]);
}
$r14v = estimate_pipeline_run($vehInput, ['retriever_output' => pt_retriever_output($vehQuery, $vehResults), 'now_ts' => $NOW]);
$reInput = ['subcategory' => 'apartment', 'category' => 'real_estate', 'city' => 'tehran', 'area' => 120, 'features' => ['city' => 'tehran', 'area' => 120]];
$reQuery = estimate_retriever_normalize_input($reInput);
$reResults = [];
for ($i = 0; $i < 7; $i++) {
    $reResults[] = pt_result(['raw_id' => 're-' . $i, 'brand' => '', 'model' => '', 'storage_gb' => null, 'city' => 'tehran', 'district' => 'sadeghieh', 'area' => 120, 'property_type' => 'apartment', 'price' => 5000000000 + $i * 50000000, 'similarity_score' => 85.0, 'dqs' => 0.8, 'features' => ['area' => 120, 'city' => 'tehran']]);
}
$r14r = estimate_pipeline_run($reInput, ['retriever_output' => pt_retriever_output($reQuery, $reResults), 'now_ts' => $NOW]);
t_assert('digital ⇒ قیمت قطعی', is_int($r1['estimated_price']) && $r1['estimated_price'] > 0);
t_assert('vehicle ⇒ قیمت قطعی با داده کافی', is_int($r14v['estimated_price']) && $r14v['estimated_price'] > 0, 'price=' . var_export($r14v['estimated_price'], true));
t_assert('real_estate ⇒ قیمت قطعی با city+area', is_int($r14r['estimated_price']) && $r14r['estimated_price'] > 0, 'price=' . var_export($r14r['estimated_price'], true) . ' status=' . ($r14r['status'] ?? ''));

// ۱۵) عدم تغییر داده‌های خام ورودی
t_case('15', 'عدم تغییر داده‌های خام ورودی');
$rawIn = $mobileInput;
$rawSnapshot = $rawIn;
estimate_pipeline_run($rawIn, ['retriever_output' => $goodRetriever, 'now_ts' => $NOW]);
t_assert('آرایه‌ی ورودی بدون تغییر ماند', $rawIn === $rawSnapshot);

// ══════════════════════════ بخش ب — Integration (محیط‌محور) ══════════════════════════
echo PHP_EOL . $line . PHP_EOL . ' بخش ب — Integration (در نبود سرور/DB خودکار SKIP)' . PHP_EOL . $line . PHP_EOL;

// ب-۱) اتصال واقعی DB بازار (فقط خواندن)
t_case('I1', 'اتصال DB بازار (فقط خواندن)');
$dbOk = false;
if (!empty($opts['db']) && function_exists('market_db_pdo')) {
    try {
        $pdo = market_db_pdo();
        $dbOk = (bool) $pdo;
    } catch (Throwable $e) {
        $dbOk = false;
    }
}
if ($dbOk) {
    $hasNorm = function_exists('db_has_table') ? db_has_table('listings_norm') : false;
    t_assert('اتصال DB بازار برقرار است', true);
    t_assert('جدول listings_norm در دسترس', $hasNorm, 'listings_norm=' . var_export($hasNorm, true));
} else {
    t_skip('اتصال DB بازار', 'XAMPP/MariaDB در دسترس نیست — در صورت نیاز روی سرور اجرا شود.');
}

// ب-۲) آزمون HTTP endpoint واقعی (CSRF و متد)
t_case('I2', 'آزمون HTTP endpoint (/api/estimate_pipeline.php)');
$fs = @fsockopen('127.0.0.1', 80, $errno, $errstr, 1.0);
if ($fs) {
    fclose($fs);
    $url = 'http://127.0.0.1/api/estimate_pipeline.php';
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\n",
            'content'       => json_encode($mobileInput, JSON_UNESCAPED_UNICODE),
            'ignore_errors' => true,
            'timeout'       => 5,
        ],
    ]);
    @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $code = (int) $m[1];
        }
    }
    t_assert('بدون CSRF/توکن ⇒ ۴۰۳ (csrf_invalid)', $code === 403, 'http=' . $code);

    $ctxGet = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 5]]);
    @file_get_contents($url, false, $ctxGet);
    $codeGet = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $codeGet = (int) $m[1];
        }
    }
    t_assert('متد GET ⇒ ۴۰۵', $codeGet === 405, 'http=' . $codeGet);
} else {
    t_skip('آزمون HTTP endpoint', 'وب‌سرور محلی روی 127.0.0.1:80 در دسترس نیست — روی سرور/staging اجرا شود.');
}

// ─────────────────────────────── خلاصه ───────────────────────────────
echo PHP_EOL . $line . PHP_EOL;
echo ' خلاصه: ' . $GLOBALS['__tests']['passed'] . ' موفق · ' . $GLOBALS['__tests']['failed'] . ' ناموفق · ' . $GLOBALS['__tests']['skipped'] . ' رد‌شده (SKIP)' . PHP_EOL;
echo $line . PHP_EOL;

// پاک‌سازی موقت
if (is_dir($TMP)) {
    foreach (scandir($TMP) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $TMP . '/' . $e;
        is_dir($p) ? @array_map('unlink', glob($p . '/*') ?: []) : null;
        is_dir($p) ? @rmdir($p) : @unlink($p);
    }
    @rmdir($TMP);
}

if ($jsonPath !== '') {
    @file_put_contents($jsonPath, json_encode($GLOBALS['__tests'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo ' گزارش JSON نوشته شد: ' . $jsonPath . PHP_EOL;
}

exit($GLOBALS['__tests']['failed'] > 0 ? 1 : 0);
