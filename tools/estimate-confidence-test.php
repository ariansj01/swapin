<?php
/**
 * سواپین — ابزار تست مرحله ۶ (Confidence Engine).
 *
 * موتور اطمینان را «خالص» و بدون DB/شبکه/AI می‌آزماید: ورودی = خروجی Mock مراحل قبل.
 *
 * پوشش (spec مرحله ۶، بخش ۶):
 *   ۱) داده‌ی زیاد/مرتبط/باکیفیت      ۲) داده‌ی کم                ۳) داده‌ی زیاد ولی نامرتبط
 *   ۴) پراکندگی زیاد قیمت             ۵) Similarity پایین        ۶) DQS پایین
 *   ۷) Supervisor=rejected            ۸) Supervisor=warning      ۹) Supervisor ناموجود
 *  ۱۰) داده‌ی داخلی کافی بدون External ۱۱) داده‌ی خارجی معتبر
 *  ۱۲) جداگانه‌ی سه دسته (digital/vehicle/real_estate)            ۱۳) عدم تغییر قیمت/داده
 *   + افزون بر spec: رفتار disabled و اثبات درستی خروجی (int/range).
 *
 * اصول ایمنی: هیچ نوشتنی روی DB و هیچ تغییر در listings_norm/market_comps؛ هیچ AI واقعی.
 *
 * اجرا:
 *   php tools/estimate-confidence-test.php
 *   php tools/estimate-confidence-test.php --json=out.json
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/confidence.php';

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

function conf_same(mixed $a, mixed $b): bool
{
    return json_encode($a, JSON_UNESCAPED_UNICODE) === json_encode($b, JSON_UNESCAPED_UNICODE);
}

function conf_factor(array $out, string $key): ?array
{
    foreach ($out['confidence_factors'] as $f) {
        if (($f['key'] ?? '') === $key) {
            return $f;
        }
    }
    return null;
}

// ─────────────────────────────── Fixture سازها ──────────────────────────────
function conf_suff(array $metrics = [], string $status = 'sufficient'): array
{
    return [
        'status'  => $status,
        'metrics' => array_merge([
            'sample_count'        => 15,
            'avg_similarity'      => 92.0,
            'avg_dqs'             => 0.90,
            'feature_match'       => 0.90,
            'source_diversity'    => 3,
            'price_dispersion_cv' => 0.08,
            'recency_ratio'       => 0.70,
        ], $metrics),
    ];
}

function conf_sup(string $status = 'passed', int $risk = 5, array $issues = []): array
{
    return [
        'status'          => $status,
        'risk_score'      => $risk,
        'detected_issues' => $issues,
        'supervision'     => ['enabled' => true, 'ai_status' => 'skipped', 'ai_used' => false, 'signals' => []],
    ];
}

function conf_context(array $o = []): array
{
    $category = (string) ($o['category'] ?? 'digital');
    $ctx = [
        'category'  => $category,
        'retriever' => [
            'summary' => $o['summary'] ?? ['count' => 15, 'avg_dqs' => 0.90, 'avg_similarity' => 92.0],
            'query'   => ['category' => $category, 'subcategory' => 'mobile'],
        ],
        'pricing'    => $o['pricing'] ?? [
            'base_price'            => 100000000,
            'median_price'          => 100000000,
            'weighted_median_price' => 100000000,
            'valid_sample_count'    => 15,
            'outlier_count'         => 0,
            'input_sample_count'    => 15,
            'insufficient_data'     => false,
        ],
        'adjustment' => $o['adjustment'] ?? ['adjusted_price' => 102000000, 'total_adjustment_ratio' => 0.02],
        'sufficiency' => $o['sufficiency'] ?? conf_suff(),
        'supervisor'  => $o['supervisor'] ?? conf_sup(),
    ];
    if (array_key_exists('external', $o)) {
        $ctx['external'] = $o['external'];
    }
    if (array_key_exists('external_used', $o)) {
        $ctx['external_used'] = $o['external_used'];
    }
    return $ctx;
}

echo $line . PHP_EOL . 'Confidence Engine — Phase 6 test suite' . PHP_EOL . $line . PHP_EOL;

// ── ۱) داده‌ی زیاد/مرتبط/باکیفیت ──
t_case('1', 'داده‌ی زیاد، مرتبط و باکیفیت ⇒ high/accept');
$ctx1 = conf_context();
$out = estimate_confidence_run($ctx1);
t_assert('confidence_score عدد صحیح 0..100', is_int($out['confidence_score']) && $out['confidence_score'] >= 0 && $out['confidence_score'] <= 100, 'score=' . var_export($out['confidence_score'], true));
t_assert('conf_level = high', $out['confidence_level'] === 'high', 'level=' . $out['confidence_level']);
t_assert('recommended_action = accept', $out['recommended_action'] === 'accept', 'action=' . $out['recommended_action']);
t_assert('confidence_factors پر است', count($out['confidence_factors']) >= 12, 'n=' . count($out['confidence_factors']));
t_assert('no caps applied', $out['confidence']['caps_applied'] === []);

// ── ۲) داده‌ی کم ──
t_case('2', 'داده‌ی کم (insufficient) ⇒ حداکثر low');
$ctx2 = conf_context([
    'pricing'     => ['base_price' => null, 'median_price' => 100000000, 'weighted_median_price' => 100000000, 'valid_sample_count' => 1, 'outlier_count' => 0, 'input_sample_count' => 1, 'insufficient_data' => true],
    'sufficiency' => conf_suff(['sample_count' => 1, 'avg_similarity' => 40.0, 'avg_dqs' => 0.5, 'feature_match' => 0.4, 'source_diversity' => 1, 'recency_ratio' => 0.7], 'insufficient'),
]);
$out = estimate_confidence_run($ctx2);
t_assert('conf_level = low', $out['confidence_level'] === 'low', 'level=' . $out['confidence_level']);
t_assert('confidence_score ≤ 30', $out['confidence_score'] <= 30, 'score=' . $out['confidence_score']);
t_assert('limitations شامل insufficient_data', in_array('insufficient_data', $out['limitations'], true));
t_assert('cap اعمال شد', in_array('sufficiency:insufficient', $out['confidence']['caps_applied'], true));

// ── ۳) داده‌ی زیاد ولی نامرتبط ──
t_case('3', 'داده‌ی زیاد ولی نامرتبط ⇒ low');
$ctx3 = conf_context([
    'pricing'     => ['base_price' => null, 'median_price' => 100000000, 'weighted_median_price' => 100000000, 'valid_sample_count' => 25, 'outlier_count' => 0, 'input_sample_count' => 25, 'insufficient_data' => true],
    'sufficiency' => conf_suff(['sample_count' => 25, 'avg_similarity' => 22.0, 'avg_dqs' => 0.5, 'feature_match' => 0.10, 'source_diversity' => 2, 'recency_ratio' => 0.5], 'insufficient'),
]);
$out = estimate_confidence_run($ctx3);
t_assert('conf_level = low', $out['confidence_level'] === 'low', 'level=' . $out['confidence_level']);
t_assert('similarity عامل پایین', (conf_factor($out, 'similarity')['score'] ?? 100) <= 30, 'sim=' . (conf_factor($out, 'similarity')['score'] ?? 'null'));

// ── ۴) پراکندگی زیاد قیمت ──
t_case('4', 'پراکندگی زیاد قیمت (CV≥1) ⇒ سقف medium');
$ctx4 = conf_context([
    'sufficiency' => conf_suff(['price_dispersion_cv' => 1.25], 'low_confidence'),
]);
$out = estimate_confidence_run($ctx4);
t_assert('dispersion عامل ~0', (conf_factor($out, 'dispersion')['score'] ?? 100) <= 5, 'disp=' . (conf_factor($out, 'dispersion')['score'] ?? 'null'));
t_assert('confidence_score ≤ 55', $out['confidence_score'] <= 55, 'score=' . $out['confidence_score']);
t_assert('conf_level = medium', $out['confidence_level'] === 'medium', 'level=' . $out['confidence_level']);
t_assert('cap پراکندگی اعمال شد', in_array('dispersion:severe', $out['confidence']['caps_applied'], true));

// ── ۵) Similarity پایین ──
t_case('5', 'Similarity پایین ⇒ نه high');
$ctx5 = conf_context(['sufficiency' => conf_suff(['avg_similarity' => 35.0], 'low_confidence')]);
$out = estimate_confidence_run($ctx5);
t_assert('conf_level ≠ high', $out['confidence_level'] !== 'high', 'level=' . $out['confidence_level']);
t_assert('confidence_score ≤ 60', $out['confidence_score'] <= 60, 'score=' . $out['confidence_score']);

// ── ۶) DQS پایین ──
t_case('6', 'DQS پایین ⇒ نه high');
$ctx6 = conf_context(['sufficiency' => conf_suff(['avg_dqs' => 0.20], 'low_confidence')]);
$out = estimate_confidence_run($ctx6);
t_assert('conf_level ≠ high', $out['confidence_level'] !== 'high', 'level=' . $out['confidence_level']);
t_assert('dqs عامل پایین', (conf_factor($out, 'dqs')['score'] ?? 100) <= 30, 'dqs=' . (conf_factor($out, 'dqs')['score'] ?? 'null'));

// ── ۷) Supervisor = rejected ──
t_case('7', 'Supervisor=rejected ⇒ حداکثر low + manual_check');
$ctx7 = conf_context(['supervisor' => conf_sup('rejected', 85, [['code' => 'x', 'severity' => 'critical', 'scope' => 'data', 'reason' => 'r']])]);
$out = estimate_confidence_run($ctx7);
t_assert('conf_level = low', $out['confidence_level'] === 'low', 'level=' . $out['confidence_level']);
t_assert('recommended_action = manual_check', $out['recommended_action'] === 'manual_check', 'action=' . $out['recommended_action']);
t_assert('cap supervisor:rejected', in_array('supervisor:rejected', $out['confidence']['caps_applied'], true));

// ── ۸) Supervisor = warning ──
t_case('8', 'Supervisor=warning ⇒ حداقل review (حتی با داده‌ی خوب)');
$ctx8 = conf_context(['supervisor' => conf_sup('warning', 40)]);
$out = estimate_confidence_run($ctx8);
t_assert('recommended_action = review', $out['recommended_action'] === 'review', 'action=' . $out['recommended_action']);
t_assert('supervision گروه کاهش یافت (<100)', ($out['confidence']['groups']['supervision'] ?? 100) < 100, 'g=' . var_export($out['confidence']['groups']['supervision'] ?? null, true));

// ── ۹) Supervisor ناموجود ──
t_case('9', 'نبود Supervisor ⇒ نه تقویت نه جریمه (گروه حذف می‌شود)');
$ctx9 = conf_context();
unset($ctx9['supervisor']);
$out = estimate_confidence_run($ctx9);
$base = estimate_confidence_run(conf_context());
t_assert('supervision گروه null', ($out['confidence']['groups']['supervision'] ?? null) === null);
t_assert('limitation supervisor_inactive', in_array('supervisor_inactive', $out['limitations'], true));
t_assert('سطح high حفظ شد', $out['confidence_level'] === 'high', 'level=' . $out['confidence_level']);
t_assert('اختلاف ناچیز با حالت دارای Supervisor', abs($out['confidence_score'] - $base['confidence_score']) <= 3, 'diff=' . ($out['confidence_score'] - $base['confidence_score']));

// ── ۱۰) داده‌ی داخلی کافی بدون External ──
t_case('10', 'داده‌ی داخلی کافی، بدون External ⇒ بدون جریمه');
$out = estimate_confidence_run(conf_context());
t_assert('conf_level = high', $out['confidence_level'] === 'high', 'level=' . $out['confidence_level']);
t_assert('بدون limitation مربوط به external', !in_array('external_unavailable', $out['limitations'], true));

// ── ۱۱) داده‌ی خارجی معتبر ──
t_case('11', 'داده‌ی خارجی معتبر ⇒ عامل external بالا');
$ctx11 = conf_context([
    'external'      => ['ok' => true, 'fetched' => 10, 'accepted' => 9, 'rejected' => 1],
    'external_used' => true,
]);
$out = estimate_confidence_run($ctx11);
$extF = conf_factor($out, 'external');
t_assert('عامل external موجود', $extF !== null && $extF['score'] !== null);
t_assert('عامل external ≥ 85', ($extF['score'] ?? 0) >= 85, 'score=' . ($extF['score'] ?? 'null'));
t_assert('conf_level = high', $out['confidence_level'] === 'high', 'level=' . $out['confidence_level']);

// ── ۱۲) بررسی جداگانه‌ی سه دسته ──
t_case('12', 'سه دسته به‌صورت مستقل (digital/vehicle/real_estate)');
$outD = estimate_confidence_run(conf_context(['category' => 'digital']));
$outV = estimate_confidence_run(conf_context([
    'category' => 'vehicle',
    'pricing'  => ['base_price' => 100000000, 'median_price' => 100000000, 'weighted_median_price' => 100000000, 'valid_sample_count' => 10, 'outlier_count' => 0, 'input_sample_count' => 10, 'insufficient_data' => false],
]));
$outR = estimate_confidence_run(conf_context([
    'category' => 'real_estate',
    'pricing'  => ['base_price' => 100000000, 'median_price' => 100000000, 'weighted_median_price' => 100000000, 'valid_sample_count' => 8, 'outlier_count' => 0, 'input_sample_count' => 8, 'insufficient_data' => false],
]));
t_assert('digital: category/profile', ($outD['confidence']['category'] ?? '') === 'digital' && ($outD['confidence']['profile_used'] ?? '') === 'digital');
t_assert('vehicle: category/profile', ($outV['confidence']['category'] ?? '') === 'vehicle' && ($outV['confidence']['profile_used'] ?? '') === 'vehicle');
t_assert('real_estate: category/profile', ($outR['confidence']['category'] ?? '') === 'real_estate' && ($outR['confidence']['profile_used'] ?? '') === 'real_estate');
t_assert('vehicle با ۱۰ نمونه ⇒ count=100 (آستانه‌ی اختصاصی دسته)', (conf_factor($outV, 'count')['score'] ?? 0) === 100, 'v.count=' . (conf_factor($outV, 'count')['score'] ?? 'null'));
t_assert('real_estate با ۸ نمونه ⇒ count=100 (آستانه‌ی اختصاصی دسته)', (conf_factor($outR, 'count')['score'] ?? 0) === 100, 'r.count=' . (conf_factor($outR, 'count')['score'] ?? 'null'));
t_assert('همه‌ی دسته‌ها high', $outD['confidence_level'] === 'high' && $outV['confidence_level'] === 'high' && $outR['confidence_level'] === 'high');

// ── ۱۳) اثبات عدم تغییر قیمت/داده ──
t_case('13', 'عدم تغییر قیمت/داده و نبود کلید قیمت در خروجی');
$ctx13 = conf_context();
$beforePricing = $ctx13['pricing'];
$beforeAdj = $ctx13['adjustment'];
$out = estimate_confidence_run($ctx13);
t_assert('pricing دست‌نخورده', conf_same($ctx13['pricing'], $beforePricing));
t_assert('adjustment دست‌نخورده', conf_same($ctx13['adjustment'], $beforeAdj));
t_assert('خروجی هیچ کلید قیمتی ندارد', !array_key_exists('base_price', $out) && !array_key_exists('adjusted_price', $out));

// ── E1) رفتار disabled ──
t_case('E1', 'Confidence غیرفعال ⇒ unavailable');
$out = estimate_confidence_run(conf_context(), ['enabled' => false]);
t_assert('conf_level = unavailable', $out['confidence_level'] === 'unavailable');
t_assert('confidence_score = null', $out['confidence_score'] === null);

// ── E2) صحت ساختار خروجی ──
t_case('E2', 'ساختار خروجی مطابق spec (کلیدهای الزامی)');
$out = estimate_confidence_run(conf_context());
$keys = ['confidence_score', 'confidence_level', 'confidence_factors', 'limitations', 'recommended_action'];
$missing = array_values(array_filter($keys, static fn ($k): bool => !array_key_exists($k, $out)));
t_assert('همه‌ی کلیدهای الزامی موجود', $missing === [], 'missing=' . implode(',', $missing));
t_assert('confidence_level ∈ {high,medium,low}', in_array($out['confidence_level'], ['high', 'medium', 'low'], true));
t_assert('recommended_action ∈ {accept,review,manual_check,reject}', in_array($out['recommended_action'], ['accept', 'review', 'manual_check', 'reject'], true));

// ──────────────────────────────── خلاصه ─────────────────────────────────────
echo PHP_EOL . $line . PHP_EOL;
$p = $GLOBALS['__tests']['passed'];
$f = $GLOBALS['__tests']['failed'];
echo "نتیجه: {$p} پاس، {$f} ناموفق" . PHP_EOL;
echo $line . PHP_EOL;

if ($jsonPath !== '') {
    @file_put_contents($jsonPath, (string) json_encode(['passed' => $p, 'failed' => $f, 'items' => $GLOBALS['__tests']['items']], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "گزارش JSON نوشته شد: {$jsonPath}" . PHP_EOL;
}

exit($f > 0 ? 1 : 0);
