<?php
/**
 * سواپین — ابزار تست مرحله ۷ (Market Trend + Evaluation).
 *
 * هر دو موتور را «خالص» و بدون DB/شبکه/AI می‌آزماید: ورودی = داده‌ی Mock.
 *
 * پوشش (spec مرحله ۷، بخش ۸):
 *   ۱) روند افزایشی     ۲) روند کاهشی      ۳) روند ثابت       ۴) نمونه ناکافی
 *   ۵) داده پرت/نامعتبر ۶) دسته‌ها مستقل    ۷) MAE             ۸) MAPE
 *   ۹) WAPE            ۱۰) نبود قیمت واقعی ۱۱) Data Leakage   ۱۲) عدم تغییر داده/خروجی موتور قیمت
 *   + افزون: ساختار خروجی، رفتار disabled، تفکیک سگمنت، رفتار زیر-آستانه.
 *
 * اصول ایمنی: هیچ نوشتنی روی DB و هیچ تغییر در market_comps/listings_norm؛ هیچ AI واقعی.
 *
 * اجرا:
 *   php tools/estimate-trend-evaluation-test.php
 *   php tools/estimate-trend-evaluation-test.php --json=out.json
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/trend.php';
require_once __DIR__ . '/../includes/estimate/core/evaluation.php';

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

function te_same(mixed $a, mixed $b): bool
{
    return json_encode($a, JSON_UNESCAPED_UNICODE) === json_encode($b, JSON_UNESCAPED_UNICODE);
}

// ─────────────────────────────── Fixture سازها ──────────────────────────────
define('TR_NOW', strtotime('2026-12-07 12:00:00'));

function tr_sample(int $price, ?int $daysAgo, array $extra = []): array
{
    $s = ['price' => $price, 'subcategory' => $extra['subcategory'] ?? 'mobile'];
    if ($daysAgo !== null) {
        $s['ts'] = TR_NOW - $daysAgo * 86400;
    }
    return array_merge($s, $extra);
}

/** چند نمونه با قیمت یکسان و فاصله‌ی روزانه پیوسته از روزِ شروع. */
function tr_window(int $price, int $fromDay, int $count, array $extra = []): array
{
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        $out[] = tr_sample($price, $fromDay + $i, $extra);
    }
    return $out;
}

/** رکورد ارزیابی با گاردهای Data Leakage کامل (تخمین پیش از معامله). */
function ev_rec(int $pred, int $act, array $o = []): array
{
    return array_merge([
        'id'              => $o['id'] ?? (string) random_int(1000, 9999),
        'predicted'       => $pred,
        'actual'          => $act,
        'category'        => $o['category'] ?? 'digital',
        'subcategory'     => $o['subcategory'] ?? 'mobile',
        'confidence_level' => $o['confidence_level'] ?? 'high',
        'estimated_at'    => $o['estimated_at'] ?? '2026-01-01 10:00:00',
        'agreed_at'       => $o['agreed_at'] ?? '2026-01-05 10:00:00',
    ], $o['extra'] ?? []);
}

echo $line . PHP_EOL . 'Market Trend + Evaluation — Phase 7 test suite' . PHP_EOL . $line . PHP_EOL;

// ═══════════════════════════ Market Trend ═══════════════════════════

// ── ۱) روند افزایشی ──
t_case('1', 'روند افزایشی (پنجره‌ی جاری > قبلی) ⇒ rising');
$up = array_merge(tr_window(100000000, 8, 6), tr_window(120000000, 1, 6));
$out = estimate_trend_run($up, ['category' => 'digital', 'now' => TR_NOW]);
t_assert('trend_direction = rising', $out['trend_direction'] === 'rising', 'dir=' . $out['trend_direction']);
t_assert('change_percent ≈ +20', $out['change_percent'] !== null && abs($out['change_percent'] - 20.0) < 0.5, 'chg=' . var_export($out['change_percent'], true));
t_assert('current_median = 120M', $out['current_median'] === 120000000, 'cur=' . var_export($out['current_median'], true));
t_assert('previous_median = 100M', $out['previous_median'] === 100000000, 'prev=' . var_export($out['previous_median'], true));
t_assert('sample_count = 12', $out['sample_count'] === 12, 'n=' . $out['sample_count']);

// ── ۲) روند کاهشی ──
t_case('2', 'روند کاهشی (پنجره‌ی جاری < قبلی) ⇒ falling');
$down = array_merge(tr_window(120000000, 8, 6), tr_window(90000000, 1, 6));
$out = estimate_trend_run($down, ['category' => 'digital', 'now' => TR_NOW]);
t_assert('trend_direction = falling', $out['trend_direction'] === 'falling', 'dir=' . $out['trend_direction']);
t_assert('change_percent < 0', $out['change_percent'] !== null && $out['change_percent'] < 0, 'chg=' . var_export($out['change_percent'], true));

// ── ۳) روند ثابت ──
t_case('3', 'روند ثابت (تغییر ناچیز) ⇒ stable');
$flat = array_merge(tr_window(100000000, 8, 6), tr_window(101500000, 1, 6));
$out = estimate_trend_run($flat, ['category' => 'digital', 'now' => TR_NOW]);
t_assert('trend_direction = stable', $out['trend_direction'] === 'stable', 'dir=' . $out['trend_direction'] . ' chg=' . var_export($out['change_percent'], true));

// ── ۴) نمونه ناکافی ──
t_case('4', 'نمونه‌ی ناکافی ⇒ insufficient_data');
$few = array_merge(tr_window(100000000, 8, 2), tr_window(120000000, 1, 1));
$out = estimate_trend_run($few, ['category' => 'digital', 'now' => TR_NOW]);
t_assert('trend_direction = insufficient_data', $out['trend_direction'] === 'insufficient_data', 'dir=' . $out['trend_direction']);
t_assert('limitations شامل insufficient_samples_for_period', in_array('insufficient_samples_for_period', $out['limitations'], true));

// ── ۵) داده پرت و نامعتبر ──
t_case('5', 'داده‌ی پرت/نامعتبر و تکراری ⇒ پاک‌سازی و میانه‌ی مقاوم');
$dirty = array_merge(
    tr_window(100000000, 8, 6),
    tr_window(120000000, 1, 6),
    [
        tr_sample(0, 2),                                              // قیمت نامعتبر
        tr_sample(-5000, 3),                                          // قیمت منفی
        tr_sample(120000000, 3, ['price_flag' => 'symbolic']),        // پرچم نامعتبر
        tr_sample(120000000, 4, ['include_in_stats' => 0]),           // حذف‌شده از آمار
        tr_sample(120000000, 5, ['item_type' => 'accessory']),        // لوازم جانبی
        tr_sample(120000000, null),                                   // بدون زمان
        tr_sample(120000000, 3, ['dedup_key' => 'DUP-1']),            // تکراری (اول)
        tr_sample(120000000, 3, ['dedup_key' => 'DUP-1']),            // تکراری (دوم)
        tr_sample(900000000, 2),                                      // پرت بالا (۷.۵×)
    ]
);
$out = estimate_trend_run($dirty, ['category' => 'digital', 'now' => TR_NOW]);
$cl = $out['trend']['cleaning'];
t_assert('حذف قیمت نامعتبر ≥ 2', ($cl['removed_price'] ?? 0) >= 2, 'price=' . ($cl['removed_price'] ?? 0));
t_assert('حذف پرچم نامعتبر ≥ 1', ($cl['removed_flag'] ?? 0) >= 1, 'flag=' . ($cl['removed_flag'] ?? 0));
t_assert('حذف از آمار ≥ 1', ($cl['removed_excluded'] ?? 0) >= 1, 'exc=' . ($cl['removed_excluded'] ?? 0));
t_assert('حذف لوازم جانبی ≥ 1', ($cl['removed_itemtype'] ?? 0) >= 1, 'it=' . ($cl['removed_itemtype'] ?? 0));
t_assert('حذف بدون زمان ≥ 1', ($cl['removed_notime'] ?? 0) >= 1, 'nt=' . ($cl['removed_notime'] ?? 0));
t_assert('حذف تکراری ≥ 1', ($cl['removed_duplicate'] ?? 0) >= 1, 'dup=' . ($cl['removed_duplicate'] ?? 0));
t_assert('حذف پرت ≥ 1', ($cl['removed_outlier'] ?? 0) >= 1, 'out=' . ($cl['removed_outlier'] ?? 0));
t_assert('روند هنوز rising (میانه‌ی مقاوم)', $out['trend_direction'] === 'rising', 'dir=' . $out['trend_direction']);
t_assert('current_median دست‌نخورده = 120M', $out['current_median'] === 120000000, 'cur=' . var_export($out['current_median'], true));

// ── ۶) دسته‌ها مستقل ──
t_case('6', 'دسته‌ها مستقل: همان داده در digital ناکافی ولی vehicle کافی');
$mixed = array_merge(tr_window(100000000, 8, 4), tr_window(120000000, 1, 4)); // ۴ نمونه در هر پنجره
$outD = estimate_trend_run($mixed, ['category' => 'digital', 'now' => TR_NOW]);
$outV = estimate_trend_run($mixed, ['category' => 'vehicle', 'now' => TR_NOW]);
t_assert('digital با ۴ نمونه ⇒ insufficient_data', $outD['trend_direction'] === 'insufficient_data', 'dir=' . $outD['trend_direction']);
t_assert('vehicle با ۴ نمونه ⇒ rising', $outV['trend_direction'] === 'rising', 'dir=' . $outV['trend_direction']);
t_assert('vehicle profile_used = vehicle', ($outV['trend']['profile_used'] ?? '') === 'vehicle');

// ═══════════════════════════ Evaluation ═══════════════════════════

// ── ۷) MAE ──
t_case('7', 'محاسبه‌ی MAE');
$pairsMae = [ev_rec(100, 110), ev_rec(200, 190), ev_rec(300, 300)]; // |e| = 10,10,0 ⇒ MAE=6.67
$out = estimate_evaluation_run($pairsMae);
t_assert('evaluated_count = 3', $out['evaluated_count'] === 3, 'n=' . $out['evaluated_count']);
t_assert('mae ≈ 6.67', $out['mae'] !== null && abs($out['mae'] - 6.67) < 0.01, 'mae=' . var_export($out['mae'], true));

// ── ۸) MAPE ──
t_case('8', 'محاسبه‌ی MAPE');
// |e|/actual: 10/110 + 10/190 + 0/300 ⇒ میانگین×۱۰۰
$out = estimate_evaluation_run([ev_rec(100, 110), ev_rec(200, 190), ev_rec(300, 300)]);
$expMape = (10 / 110 + 10 / 190 + 0 / 300) / 3 * 100;
t_assert('mape ≈ ' . round($expMape, 2), $out['mape'] !== null && abs($out['mape'] - $expMape) < 0.01, 'mape=' . var_export($out['mape'], true));

// ── ۹) WAPE ──
t_case('9', 'محاسبه‌ی WAPE');
$out = estimate_evaluation_run([ev_rec(100, 110), ev_rec(200, 190), ev_rec(300, 300)]);
$expWape = 20 / 600 * 100; // sum|e|=20، sum|a|=600
t_assert('wape ≈ ' . round($expWape, 2), $out['wape'] !== null && abs($out['wape'] - $expWape) < 0.01, 'wape=' . var_export($out['wape'], true));
t_assert('median_absolute_error = 10', $out['median_absolute_error'] === 10.0, 'medae=' . var_export($out['median_absolute_error'], true));

// ── ۱۰) نبود قیمت واقعی معامله ──
t_case('10', 'نبود قیمت واقعی معامله ⇒ ارزیابی ساختگی انجام نمی‌شود');
$noActual = [
    ev_rec(100, 0),
    ['id' => 'a', 'predicted' => 100, 'category' => 'digital', 'estimated_at' => '2026-01-01', 'agreed_at' => '2026-01-05'],
    ['id' => 'b', 'predicted' => 100, 'actual' => null, 'category' => 'digital'],
];
$out = estimate_evaluation_run($noActual);
t_assert('evaluated_count = 0', $out['evaluated_count'] === 0, 'n=' . $out['evaluated_count']);
t_assert('mae/mape/wape = null', $out['mae'] === null && $out['mape'] === null && $out['wape'] === null);
t_assert('limitation no_real_deal_prices_available', in_array('no_real_deal_prices_available', $out['evaluation']['limitations'], true));

// ── ۱۱) جلوگیری از Data Leakage ──
t_case('11', 'گاردهای Data Leakage ⇒ حذف رکوردهای نامعتبر/نشتی');
$leak = [
    ev_rec(100, 110, ['id' => 'ok']),                                                       // پذیرفته
    ev_rec(100, 110, ['id' => '']),                                                          // بدون شناسه
    ev_rec(100, 110, ['id' => 'x', 'estimated_at' => '2026-01-10 00:00:00', 'agreed_at' => '2026-01-05 00:00:00']), // تخمین بعد از معامله
    ['predicted' => 100, 'actual' => 110, 'id' => 'y', 'category' => 'digital'],            // بدون تاریخ
    ev_rec(100, 110, ['id' => 'z', 'extra' => ['used_actual' => true]]),                     // دیده‌ی قیمت واقعی
    ['id' => 'w', 'predicted' => 100, 'category' => 'digital', 'estimated_at' => '2026-01-01', 'agreed_at' => '2026-01-05'], // بدون actual
];
$out = estimate_evaluation_run($leak);
$exc = $out['evaluation']['leakage']['excluded'];
t_assert('evaluated_count = 1', $out['evaluated_count'] === 1, 'n=' . $out['evaluated_count']);
t_assert('missing_id ≥ 1', ($exc['missing_id'] ?? 0) >= 1, 'id=' . ($exc['missing_id'] ?? 0));
t_assert('leak_estimate_after_deal ≥ 1', ($exc['leak_estimate_after_deal'] ?? 0) >= 1, 'leak=' . ($exc['leak_estimate_after_deal'] ?? 0));
t_assert('missing_timestamp ≥ 1', ($exc['missing_timestamp'] ?? 0) >= 1, 'ts=' . ($exc['missing_timestamp'] ?? 0));
t_assert('flagged_used_actual ≥ 1', ($exc['flagged_used_actual'] ?? 0) >= 1, 'used=' . ($exc['flagged_used_actual'] ?? 0));
t_assert('missing_actual ≥ 1', ($exc['missing_actual'] ?? 0) >= 1, 'act=' . ($exc['missing_actual'] ?? 0));

// ── ۱۲) عدم تغییر داده‌ها و خروجی موتور قیمت ──
t_case('12', 'عدم تغییر داده‌های ورودی و نبود کلید قیمتی در خروجی');
$recs = [ev_rec(100, 110), ev_rec(200, 190)];
$recsBefore = $recs;
$trSamples = $up;
$trBefore = $trSamples;
$evOut = estimate_evaluation_run($recs);
$trOut = estimate_trend_run($trSamples, ['category' => 'digital', 'now' => TR_NOW]);
t_assert('رکوردهای ورودی ارزیابی دست‌نخورده', te_same($recs, $recsBefore));
t_assert('نمونه‌های ورودی روند دست‌نخورده', te_same($trSamples, $trBefore));
t_assert('خروجی ارزیابی کلید قیمتی ندارد', !array_key_exists('final_price', $evOut) && !array_key_exists('base_price', $evOut));
t_assert('خروجی روند کلید قیمتیِ تغییری ندارد', !array_key_exists('adjusted_price', $trOut) && !array_key_exists('final_price', $trOut));

// ═══════════════════════════ افزون بر spec ═══════════════════════════

// ── E1) رفتار disabled ──
t_case('E1', 'رفتار disabled برای هر دو موتور');
$out = estimate_trend_run($up, ['enabled' => false, 'now' => TR_NOW]);
t_assert('trend disabled ⇒ insufficient_data', $out['trend_direction'] === 'insufficient_data');
t_assert('trend limitation trend_engine_disabled', in_array('trend_engine_disabled', $out['limitations'], true));
$out = estimate_evaluation_run($recs, ['enabled' => false]);
t_assert('eval disabled ⇒ evaluated_count=0', $out['evaluated_count'] === 0);
t_assert('eval limitation evaluation_engine_disabled', in_array('evaluation_engine_disabled', $out['evaluation']['limitations'], true));

// ── E2) ساختار خروجی مطابق spec ──
t_case('E2', 'ساختار خروجی مطابق spec');
$trOut = estimate_trend_run($up, ['category' => 'digital', 'now' => TR_NOW]);
$trKeys = ['trend_direction', 'change_percent', 'current_median', 'previous_median', 'sample_count', 'period', 'trend_confidence', 'limitations'];
$missingTr = array_values(array_filter($trKeys, static fn ($k) => !array_key_exists($k, $trOut)));
t_assert('کلیدهای الزامی روند موجود', $missingTr === [], 'missing=' . implode(',', $missingTr));
t_assert('trend_direction ∈ مجموعه‌ی مجاز', in_array($trOut['trend_direction'], ['rising', 'falling', 'stable', 'insufficient_data'], true));
$evOut = estimate_evaluation_run($recs);
$evKeys = ['evaluated_count', 'mae', 'mape', 'wape', 'median_absolute_error'];
$missingEv = array_values(array_filter($evKeys, static fn ($k) => !array_key_exists($k, $evOut)));
t_assert('کلیدهای الزامی ارزیابی موجود', $missingEv === [], 'missing=' . implode(',', $missingEv));
t_assert('مقایسه‌ی سه دوره موجود (daily/weekly/monthly)', isset($trOut['trend']['periods']['daily'], $trOut['trend']['periods']['weekly'], $trOut['trend']['periods']['monthly']));

// ── E3) تفکیک سگمنت (برند) و رفتار زیر-آستانه ──
t_case('E3', 'تفکیک سگمنت برند + رفتار زیر-آستانه‌ی ارزیابی');
$segSamples = array_merge(
    tr_window(100000000, 8, 6, ['brand' => 'apple']),
    tr_window(120000000, 1, 6, ['brand' => 'apple']),
    [tr_sample(50000000, 3, ['brand' => 'samsung'])], // فقط یک نمونه ⇒ ناکافی
);
$seg = estimate_trend_segments($segSamples, ['brand'], ['category' => 'digital', 'now' => TR_NOW]);
t_assert('سگمنت apple موجود و rising', ($seg['segments']['apple']['trend_direction'] ?? '') === 'rising', 'apple=' . var_export($seg['segments']['apple'] ?? null, true));
t_assert('سگمنت ناکافی samsung حذف شد', !isset($seg['segments']['samsung']) && $seg['skipped_insufficient'] >= 1, 'keys=' . implode(',', array_keys($seg['segments'])) . ' skipped=' . $seg['skipped_insufficient']);
// by_category زیر آستانه ⇒ insufficient_data
$out = estimate_evaluation_run([ev_rec(100, 110, ['category' => 'digital'])]);
t_assert('by_category digital زیر آستانه ⇒ insufficient_data', ($out['evaluation']['by_category']['digital']['insufficient_data'] ?? false) === true);

// ── E4) استقلال دسته‌ها در ارزیابی ──
t_case('E4', 'ارزیابی دسته‌ها مستقل (ادغام نمی‌شوند)');
$mixedRecs = [
    ev_rec(100, 110, ['category' => 'digital']),
    ev_rec(200, 180, ['category' => 'vehicle']),
];
$out = estimate_evaluation_run($mixedRecs);
t_assert('by_category شامل digital', isset($out['evaluation']['by_category']['digital']));
t_assert('by_category شامل vehicle', isset($out['evaluation']['by_category']['vehicle']));
t_assert('هر دسته count مستقل', ($out['evaluation']['by_category']['digital']['count'] ?? 0) === 1 && ($out['evaluation']['by_category']['vehicle']['count'] ?? 0) === 1);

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
