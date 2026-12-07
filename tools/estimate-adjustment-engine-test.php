<?php
/**
 * سواپین — ابزار تست Adjustment Engine موتور تخمین (مرحله ۳).
 *
 * این ابزار «هسته‌ی خالص» Adjustment Engine را بدون دیتابیس، بدون AI و بدون شبکه
 * می‌آزماید: ۲۴ سناریوی spec مرحله ۳
 *   هسته (۱۰) + دیجیتال (۴) + خودرو (۴) + املاک (۶).
 *
 * اصول ایمنی:
 *   - هیچ نوشتنی روی DB انجام نمی‌شود (این ابزار اصلاً به DB وصل نمی‌شود).
 *   - هیچ تغییری در listings_norm / market_comps داده نمی‌شود.
 *   - هیچ API خارجی و هیچ AI فراخوانی نمی‌شود.
 *   - فقط تابع خالص `estimate_adjustment_engine_calculate` روی ورودیِ ساختگی اجرا می‌شود.
 *
 * داده‌ی آزمایشی (Fixture):
 *   - دسته‌ی digital ضرایب واقعی config را دارد ⇒ همان مسیر تولید اجرا می‌شود.
 *   - دسته‌های vehicle/real_estate در config «ضریب مستند» ندارند ⇒ برای آزمودن «خودِ
 *     قوانین» از جایگزینی ضرایب آزمایشی (`opts['coefficients']`) استفاده می‌شود؛ این
 *     جایگزینی صرفاً در همین تست است و در تولید هیچ ضریب ساختگی‌ای اضافه نمی‌کند.
 *
 * اجرا:
 *   php tools/estimate-adjustment-engine-test.php              # ۲۴ سناریو
 *   php tools/estimate-adjustment-engine-test.php --json=out.json
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/adjustment.php';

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

/** قالب‌بندی تومانی. */
function aj_toman(mixed $v): string
{
    return $v === null ? 'null' : number_format((int) $v);
}

/** ساخت خروجی ساختگی Price Engine (ورودی Adjustment). */
function aj_pricing(mixed $base, array $o = []): array
{
    return array_merge(['base_price' => $base, 'currency' => 'IRT', 'insufficient_data' => false], $o);
}

/** ساخت ورودی کالا (ویژگی‌ها). */
function aj_input(array $features = [], string $subcategory = 'mobile', array $o = []): array
{
    return array_merge(['subcategory' => $subcategory, 'features' => $features], $o);
}

/** یافتن یک تعدیل اعمال‌شده بر پایه‌ی rule_id. */
function aj_applied(array $r, string $ruleId): ?array
{
    foreach ((array) ($r['applied_adjustments'] ?? []) as $a) {
        if (is_array($a) && ($a['rule_id'] ?? '') === $ruleId) {
            return $a;
        }
    }
    return null;
}

/** یافتن یک تعدیل رد‌شده بر پایه‌ی rule_id. */
function aj_skipped(array $r, string $ruleId): ?array
{
    foreach ((array) ($r['skipped_adjustments'] ?? []) as $s) {
        if (is_array($s) && ($s['rule_id'] ?? '') === $ruleId) {
            return $s;
        }
    }
    return null;
}

/** آیا هشدار/دلیل خاصی در خروجی هست؟ */
function aj_has_warning(array $r, string $needle): bool
{
    foreach ((array) ($r['warnings'] ?? []) as $w) {
        if (str_contains((string) $w, $needle)) {
            return true;
        }
    }
    return false;
}

/** چاپ خلاصه‌ی یک نتیجه‌ی تعدیل. */
function aj_print(array $r): void
{
    echo '   base_price            = ' . aj_toman($r['base_price']) . ' تومان' . PHP_EOL;
    echo '   adjusted_price        = ' . aj_toman($r['adjusted_price']) . ' تومان' . PHP_EOL;
    echo '   total_adjustment      = ' . aj_toman($r['total_adjustment']) . ' (نسبت ' . round((float) $r['total_adjustment_ratio'] * 100, 2) . '%)' . PHP_EOL;
    echo '   category/profile      = ' . $r['category'] . ' / ' . $r['profile_used'] . ' @ ' . $r['profile_version'] . PHP_EOL;
    echo '   applied (' . count($r['applied_adjustments']) . '):' . PHP_EOL;
    foreach ($r['applied_adjustments'] as $a) {
        echo '     · ' . $a['label'] . ' (' . $a['feature'] . '=' . (is_scalar($a['input_value']) ? $a['input_value'] : json_encode($a['input_value'], JSON_UNESCAPED_UNICODE)) . ')'
            . ' ⇒ ' . ($a['direction'] === 'up' ? '+' : '') . round($a['delta_ratio'] * 100, 2) . '%'
            . ' (' . aj_toman($a['delta_amount']) . ')' . PHP_EOL;
    }
    if ($r['skipped_adjustments']) {
        echo '   skipped:' . PHP_EOL;
        foreach ($r['skipped_adjustments'] as $s) {
            echo '     · ' . $s['label'] . ' ⇒ ' . $s['reason'] . PHP_EOL;
        }
    }
    if ($r['warnings']) {
        echo '   warnings              = ' . json_encode($r['warnings'], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
    echo '   method                = ' . $r['calculation_method'] . PHP_EOL;
}

echo $line . PHP_EOL;
echo ' سواپین — تست Adjustment Engine (مرحله ۳)' . PHP_EOL;
echo $line . PHP_EOL;

$BASE = 100000000; // ۱۰۰ میلیون تومان (پایه‌ی پیش‌فرض تست‌ها)

// ═══════════════════════════ بخش الف — هسته (۱۰ تست) ═══════════════════════════

// ۱) محاسبه بدون هیچ تعدیلی (مقدار خنثی در پروفایل فعال)
t_case('1', 'محاسبه بدون هیچ تعدیلی');
$r1 = estimate_adjustment_engine_calculate(
    aj_pricing($BASE),
    aj_input(['body_condition' => 'good']) // good = 0.0 ⇒ خنثی
);
t_assert('adjusted_price = base_price', (int) $r1['adjusted_price'] === $BASE, 'adjusted=' . aj_toman($r1['adjusted_price']));
t_assert('total_adjustment = ۰', (int) $r1['total_adjustment'] === 0, 'total=' . $r1['total_adjustment']);
t_assert('هیچ تعدیلی اعمال نشد', count($r1['applied_adjustments']) === 0, 'applied=' . count($r1['applied_adjustments']));
$s1 = aj_skipped($r1, 'body_condition');
t_assert('مقدار خنثی با علت zero_effect رد شد', ($s1['reason'] ?? '') === 'zero_effect', 'reason=' . ($s1['reason'] ?? 'n/a'));

// ۲) اعمال یک تعدیل
t_case('2', 'اعمال یک تعدیل');
$r2 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['registered' => true]));
$a2 = aj_applied($r2, 'registered');
t_assert('تعدیل «رجیستری» اعمال شد', $a2 !== null, 'applied=' . ($a2 ? 'yes' : 'no'));
t_assert('delta_ratio = ۴٪', $a2 !== null && t_near((float) $a2['delta_ratio'], 0.04, 1e-6), 'ratio=' . ($a2['delta_ratio'] ?? 'n/a'));
t_assert('delta_amount = ۴٬۰۰۰٬۰۰۰', $a2 !== null && (int) $a2['delta_amount'] === 4000000, 'amount=' . aj_toman($a2['delta_amount'] ?? null));
t_assert('adjusted = ۱۰۴٬۰۰۰٬۰۰۰', (int) $r2['adjusted_price'] === 104000000, 'adjusted=' . aj_toman($r2['adjusted_price']));

// ۳) اعمال چند تعدیل
t_case('3', 'اعمال چند تعدیل');
$r3 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['registered' => true, 'battery_health' => 100]));
$a3b = aj_applied($r3, 'battery_health');
t_assert('تعدیل باتری اعمال شد', $a3b !== null, 'battery=' . ($a3b ? 'yes' : 'no'));
t_assert('باتری در سقف clamp (۶٪)', $a3b !== null && t_near((float) $a3b['delta_ratio'], 0.06, 1e-6), 'ratio=' . ($a3b['delta_ratio'] ?? 'n/a'));
t_assert('۲ تعدیل اعمال شد', count($r3['applied_adjustments']) === 2, 'applied=' . count($r3['applied_adjustments']));
t_assert('adjusted = ۱۱۰٬۰۰۰٬۰۰۰ (۱۰٪)', (int) $r3['adjusted_price'] === 110000000, 'adjusted=' . aj_toman($r3['adjusted_price']));
t_assert('total_adjustment = ۱۰٬۰۰۰٬۰۰۰', (int) $r3['total_adjustment'] === 10000000, 'total=' . aj_toman($r3['total_adjustment']));

// ۴) رد تعدیل نامعتبر
t_case('4', 'رد تعدیل نامعتبر');
$r4 = estimate_adjustment_engine_calculate(
    aj_pricing($BASE),
    aj_input(['battery_health' => 'نامشخص', 'body_condition' => 'space'])
);
$s4b = aj_skipped($r4, 'battery_health');
$s4c = aj_skipped($r4, 'body_condition');
t_assert('باتری غیرعددی با علت not_numeric رد شد', ($s4b['reason'] ?? '') === 'not_numeric', 'reason=' . ($s4b['reason'] ?? 'n/a'));
t_assert('وضعیت خارج از نقشه با علت value_not_in_map رد شد', ($s4c['reason'] ?? '') === 'value_not_in_map', 'reason=' . ($s4c['reason'] ?? 'n/a'));
t_assert('هیچ تعدیلی اعمال نشد', count($r4['applied_adjustments']) === 0, 'applied=' . count($r4['applied_adjustments']));
t_assert('adjusted_price = base_price', (int) $r4['adjusted_price'] === $BASE, 'adjusted=' . aj_toman($r4['adjusted_price']));

// ۵) ویژگی نامشخص
t_case('5', 'ویژگی نامشخص (unknown)');
$r5 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input([])); // هیچ ویژگی‌ای
t_assert('هر ۳ قانون با علت unknown_input رد شدند', count($r5['skipped_adjustments']) === 3
    && count(array_filter($r5['skipped_adjustments'], static fn ($s) => $s['reason'] === 'unknown_input')) === 3,
    'skipped=' . count($r5['skipped_adjustments']));
t_assert('adjusted_price = base_price', (int) $r5['adjusted_price'] === $BASE, 'adjusted=' . aj_toman($r5['adjusted_price']));

// ۶) محدودیت حداکثر و حداقل تعدیل
t_case('6', 'محدودیت حداکثر/حداقل تعدیل کل');
$r6up = estimate_adjustment_engine_calculate(
    aj_pricing($BASE),
    aj_input(['body_condition' => 'good']),
    ['coefficients' => ['body_condition' => ['map' => ['good' => 5.0]]]] // +۵۰۰٪ خام
);
t_assert('افزایش کل به سقف ۳۵٪ محدود شد', t_near((float) $r6up['total_adjustment_ratio'], 0.35, 1e-6), 'ratio=' . $r6up['total_adjustment_ratio']);
t_assert('هشدار clamped_total_adjustment ثبت شد', aj_has_warning($r6up, 'clamped_total_adjustment'), 'warnings=' . json_encode($r6up['warnings']));
$r6dn = estimate_adjustment_engine_calculate(
    aj_pricing($BASE),
    aj_input(['body_condition' => 'good']),
    ['coefficients' => ['body_condition' => ['map' => ['good' => -5.0]]]] // −۵۰۰٪ خام
);
t_assert('کاهش کل به کف ۳۵٪ محدود شد', t_near((float) $r6dn['total_adjustment_ratio'], -0.35, 1e-6), 'ratio=' . $r6dn['total_adjustment_ratio']);
t_assert('adjusted = ۶۵٪ پایه', (int) $r6dn['adjusted_price'] === 65000000, 'adjusted=' . aj_toman($r6dn['adjusted_price']));

// ۷) جلوگیری از Double Adjustment
t_case('7', 'جلوگیری از Double Adjustment');
// ۷-الف) ویژگی پوشش‌داده‌شده در Retriever ⇒ تعدیل دوباره نکن.
$r7a = estimate_adjustment_engine_calculate(
    aj_pricing($BASE),
    aj_input(['condition' => 'used']),
    [
        'profile'      => [
            'category'          => 'digital',
            'version'           => 'adj-test-covered',
            'retriever_covered' => ['condition'],
            'rules'             => [['id' => 'condition', 'feature' => 'condition', 'label' => 'وضعیت', 'type' => 'category', 'clamp' => true]],
        ],
        'coefficients' => ['condition' => ['map' => ['used' => 0.15]]],
    ]
);
$s7a = aj_skipped($r7a, 'condition');
t_assert('ویژگی پوشش‌داده‌شده با علت retriever_covered رد شد', ($s7a['reason'] ?? '') === 'double_adjustment:retriever_covered', 'reason=' . ($s7a['reason'] ?? 'n/a'));
t_assert('هیچ تعدیلی اعمال نشد', count($r7a['applied_adjustments']) === 0, 'applied=' . count($r7a['applied_adjustments']));
// ۷-ب) یکسان بودن با اجماع نمونه‌ها ⇒ تعدیل دوباره نکن.
$r7b = estimate_adjustment_engine_calculate(
    aj_pricing($BASE),
    aj_input(['battery_health' => 85]),
    ['samples' => [['battery_health' => 85], ['battery_health' => 85], ['battery_health' => 85]]]
);
$s7b = aj_skipped($r7b, 'battery_health');
t_assert('مقدار برابر اجماع با علت no_difference:consensus رد شد', ($s7b['reason'] ?? '') === 'no_difference:consensus', 'reason=' . ($s7b['reason'] ?? 'n/a'));

// ۸) خروجی نامعتبر و قیمت صفر
t_case('8', 'خروجی نامعتبر و قیمت صفر');
$r8zero = estimate_adjustment_engine_calculate(aj_pricing(0), aj_input(['registered' => true]));
t_assert('قیمت پایه‌ی صفر ⇒ بدون تعدیل', (int) $r8zero['adjusted_price'] === 0 && (int) $r8zero['total_adjustment'] === 0, 'adjusted=' . $r8zero['adjusted_price']);
t_assert('هشدار invalid_base_price برگشت', aj_has_warning($r8zero, 'invalid_base_price'), 'warnings=' . json_encode($r8zero['warnings']));
$r8null = estimate_adjustment_engine_calculate(aj_pricing(null), aj_input(['registered' => true]));
t_assert('قیمت پایه‌ی null ⇒ adjusted = null', $r8null['adjusted_price'] === null, 'adjusted=' . var_export($r8null['adjusted_price'], true));
$r8ins = estimate_adjustment_engine_calculate(aj_pricing($BASE, ['insufficient_data' => true]), aj_input(['registered' => true]));
t_assert('داده‌ی ناکافی Price Engine ⇒ بدون تعدیل', aj_has_warning($r8ins, 'base_insufficient_data') && count($r8ins['applied_adjustments']) === 0, 'warnings=' . json_encode($r8ins['warnings']));

// ۹) دسته ناشناخته و استفاده از generic
t_case('9', 'دسته ناشناخته ⇒ generic');
$r9 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['registered' => true], 'widgets'));
t_assert('category = generic', $r9['category'] === 'generic', 'category=' . $r9['category']);
t_assert('profile_used = generic', $r9['profile_used'] === 'generic', 'profile=' . $r9['profile_used']);
t_assert('هیچ تعدیلی اعمال نشد', count($r9['applied_adjustments']) === 0, 'applied=' . count($r9['applied_adjustments']));
t_assert('adjusted_price = base_price', (int) $r9['adjusted_price'] === $BASE, 'adjusted=' . aj_toman($r9['adjusted_price']));

// ۱۰) حفظ Explainability
t_case('10', 'حفظ Explainability');
t_assert('کلیدهای استاندارد خروجی موجودند', array_key_exists('base_price', $r3) && array_key_exists('adjusted_price', $r3)
    && array_key_exists('total_adjustment', $r3) && array_key_exists('applied_adjustments', $r3)
    && array_key_exists('skipped_adjustments', $r3) && array_key_exists('adjustment_reasons', $r3)
    && array_key_exists('category', $r3) && array_key_exists('profile_used', $r3)
    && array_key_exists('warnings', $r3) && array_key_exists('calculation_method', $r3), 'spec بخش ۷');
$aFields = ['rule_id', 'feature', 'label', 'input_value', 'delta_ratio', 'delta_amount', 'direction', 'reason', 'source_basis'];
$missA = [];
foreach ($aFields as $f) {
    if (!array_key_exists($f, $r3['applied_adjustments'][0] ?? [])) {
        $missA[] = $f;
    }
}
t_assert('رکورد تعدیل همه‌ی فیلدهای توضیحی را دارد', $missA === [], 'missing=' . json_encode($missA));
t_assert('source_basis (مبنای ضریب) ثبت شده', ($r3['applied_adjustments'][0]['source_basis'] ?? '') !== '', 'basis=' . mb_substr((string) ($r3['applied_adjustments'][0]['source_basis'] ?? ''), 0, 40) . '…');
t_assert('explain شامل retriever_covered و limits است', isset($r3['explain']['retriever_covered'], $r3['explain']['limits']), 'explain ok');

// ═══════════════════════════ بخش ب — دیجیتال (۴ تست) ═══════════════════════════

// ۱۱) تفاوت سلامت باتری
t_case('11', 'دیجیتال — تفاوت سلامت باتری');
$r11 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['battery_health' => 70]));
$a11 = aj_applied($r11, 'battery_health');
t_assert('افت باتری تعدیل کاهشی داد', $a11 !== null && ($a11['direction'] ?? '') === 'down', 'dir=' . ($a11['direction'] ?? 'n/a'));
t_assert('delta_ratio ≈ −۶٪', $a11 !== null && t_near((float) $a11['delta_ratio'], -0.06, 1e-6), 'ratio=' . ($a11['delta_ratio'] ?? 'n/a'));
t_assert('delta_amount = −۶٬۰۰۰٬۰۰۰', $a11 !== null && (int) $a11['delta_amount'] === -6000000, 'amount=' . aj_toman($a11['delta_amount'] ?? null));
t_assert('adjusted = ۹۴٬۰۰۰٬۰۰۰', (int) $r11['adjusted_price'] === 94000000, 'adjusted=' . aj_toman($r11['adjusted_price']));

// ۱۲) تفاوت وضعیت ظاهری
t_case('12', 'دیجیتال — تفاوت وضعیت ظاهری');
$r12 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['body_condition' => 'poor']));
$a12 = aj_applied($r12, 'body_condition');
t_assert('وضعیت poor تعدیل −۲۰٪ داد', $a12 !== null && t_near((float) $a12['delta_ratio'], -0.20, 1e-6), 'ratio=' . ($a12['delta_ratio'] ?? 'n/a'));
t_assert('adjusted = ۸۰٬۰۰۰٬۰۰۰', (int) $r12['adjusted_price'] === 80000000, 'adjusted=' . aj_toman($r12['adjusted_price']));
$r12e = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['body_condition' => 'excellent']));
$a12e = aj_applied($r12e, 'body_condition');
t_assert('وضعیت excellent تعدیل +۶٪ داد', $a12e !== null && t_near((float) $a12e['delta_ratio'], 0.06, 1e-6), 'ratio=' . ($a12e['delta_ratio'] ?? 'n/a'));

// ۱۳) تفاوت حافظه (باید تعدیل نشود؛ Retriever پوشش داده)
t_case('13', 'دیجیتال — تفاوت حافظه (نباید تعدیل شود)');
$r13 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['storage_gb' => 512]));
t_assert('storage_gb در retriever_covered اعلام شده', in_array('storage_gb', (array) $r13['explain']['retriever_covered'], true), 'covered=' . json_encode($r13['explain']['retriever_covered']));
t_assert('تغییر حافظه هیچ تعدیلی اعمال نکرد', count($r13['applied_adjustments']) === 0, 'applied=' . count($r13['applied_adjustments']));
t_assert('adjusted_price = base_price', (int) $r13['adjusted_price'] === $BASE, 'adjusted=' . aj_toman($r13['adjusted_price']));

// ۱۴) اطلاعات ناقص دستگاه
t_case('14', 'دیجیتال — اطلاعات ناقص دستگاه');
$r14 = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['registered' => true]));
$s14b = aj_skipped($r14, 'battery_health');
$s14c = aj_skipped($r14, 'body_condition');
t_assert('باتری غایب ⇒ unknown_input', ($s14b['reason'] ?? '') === 'unknown_input', 'reason=' . ($s14b['reason'] ?? 'n/a'));
t_assert('وضعیت غایب ⇒ unknown_input', ($s14c['reason'] ?? '') === 'unknown_input', 'reason=' . ($s14c['reason'] ?? 'n/a'));
t_assert('فقط «رجیستری» اعمال شد', count($r14['applied_adjustments']) === 1 && ($r14['applied_adjustments'][0]['rule_id'] ?? '') === 'registered', 'applied=' . count($r14['applied_adjustments']));

// ═══════════════════════════ بخش پ — خودرو (۴ تست) ═══════════════════════════
// ضرایب آزمایشی (config دسته‌ی vehicle خالی است ⇒ تستِ خودِ قوانین با override).
$coefVeh = [
    'year'           => ['reference' => 1395, 'per_unit' => 0.03, 'direction' => 'higher_is_better', 'clamp' => ['min' => -0.30, 'max' => 0.30], 'basis' => 'test'],
    'mileage_km'     => ['reference' => 100000, 'per_unit' => 0.000002, 'direction' => 'lower_is_better', 'clamp' => ['min' => -0.30, 'max' => 0.30], 'basis' => 'test'],
    'body_condition' => ['map' => ['clean' => 0.05, 'minor' => -0.05, 'major' => -0.15], 'basis' => 'test'],
    'trim'           => ['map' => ['base' => 0.0, 'full' => 0.08], 'basis' => 'test'],
];
$BASEV = 1500000000; // ۱.۵ میلیارد (خودرو)

// ۱۵) تفاوت سال ساخت
t_case('15', 'خودرو — تفاوت سال ساخت');
$r15 = estimate_adjustment_engine_calculate(aj_pricing($BASEV), aj_input(['year' => 1398], 'car'), ['coefficients' => $coefVeh]);
$a15 = aj_applied($r15, 'year');
t_assert('۳ سال جدیدتر ⇒ +۹٪', $a15 !== null && t_near((float) $a15['delta_ratio'], 0.09, 1e-6), 'ratio=' . ($a15['delta_ratio'] ?? 'n/a'));
t_assert('category = vehicle', $r15['category'] === 'vehicle', 'category=' . $r15['category']);

// ۱۶) تفاوت کارکرد
t_case('16', 'خودرو — تفاوت کارکرد');
$r16 = estimate_adjustment_engine_calculate(aj_pricing($BASEV), aj_input(['mileage_km' => 50000], 'car'), ['coefficients' => $coefVeh]);
$a16 = aj_applied($r16, 'mileage_km');
t_assert('کارکرد کمتر ⇒ افزایش قیمت', $a16 !== null && ($a16['direction'] ?? '') === 'up', 'dir=' . ($a16['direction'] ?? 'n/a'));
t_assert('کارکرد نصف مرجع ⇒ +۱۰٪', $a16 !== null && t_near((float) $a16['delta_ratio'], 0.10, 1e-6), 'ratio=' . ($a16['delta_ratio'] ?? 'n/a'));

// ۱۷) تفاوت وضعیت بدنه
t_case('17', 'خودرو — تفاوت وضعیت بدنه');
$r17 = estimate_adjustment_engine_calculate(aj_pricing($BASEV), aj_input(['body_condition' => 'major'], 'car'), ['coefficients' => $coefVeh]);
$a17 = aj_applied($r17, 'body_condition');
t_assert('بدنه major ⇒ −۱۵٪', $a17 !== null && t_near((float) $a17['delta_ratio'], -0.15, 1e-6), 'ratio=' . ($a17['delta_ratio'] ?? 'n/a'));

// ۱۸) تفاوت تیپ خودرو
t_case('18', 'خودرو — تفاوت تیپ');
$r18 = estimate_adjustment_engine_calculate(aj_pricing($BASEV), aj_input(['trim' => 'full'], 'car'), ['coefficients' => $coefVeh]);
$a18 = aj_applied($r18, 'trim');
t_assert('تیپ full ⇒ +۸٪', $a18 !== null && t_near((float) $a18['delta_ratio'], 0.08, 1e-6), 'ratio=' . ($a18['delta_ratio'] ?? 'n/a'));
// بدون ضریب مستند (config خالی) ⇒ هیچ تعدیل ساختگی اعمال نشود.
$r18d = estimate_adjustment_engine_calculate(aj_pricing($BASEV), aj_input(['trim' => 'full', 'year' => 1398], 'car'));
t_assert('بدون ضریب مستند در config ⇒ no_coefficient (بدون تعدیل ساختگی)', count($r18d['applied_adjustments']) === 0
    && ($r18d['skipped_adjustments'][0]['reason'] ?? '') === 'no_coefficient', 'applied=' . count($r18d['applied_adjustments']));

// ═══════════════════════════ بخش ت — املاک (۶ تست) ═══════════════════════════
$coefRE = [
    'area_m2'       => ['reference' => 100, 'per_unit' => 0.005, 'direction' => 'higher_is_better', 'clamp' => ['min' => -0.30, 'max' => 0.50], 'basis' => 'test'],
    'district'      => ['map' => ['upmarket' => 0.15, 'mid' => 0.0, 'low' => -0.10], 'basis' => 'test'],
    'year_built'    => ['reference' => 1390, 'per_unit' => 0.01, 'direction' => 'higher_is_better', 'clamp' => ['min' => -0.20, 'max' => 0.20], 'basis' => 'test'],
    'amenities'     => ['items' => ['parking', 'elevator', 'storage'], 'per_item_toman' => 50000000, 'sign' => 1, 'basis' => 'test'],
    'property_type' => ['map' => ['apartment' => 0.0, 'commercial' => 0.20, 'land' => 0.0, 'villa' => 0.10], 'basis' => 'test'],
];
$BASER = 5000000000; // ۵ میلیارد (ملک)

// ۱۹) تفاوت متراژ
t_case('19', 'املاک — تفاوت متراژ');
$r19 = estimate_adjustment_engine_calculate(aj_pricing($BASER), aj_input(['area_m2' => 120], 'apartment'), ['coefficients' => $coefRE]);
$a19 = aj_applied($r19, 'area_m2');
t_assert('۲۰ متر بیشتر ⇒ +۱۰٪', $a19 !== null && t_near((float) $a19['delta_ratio'], 0.10, 1e-6), 'ratio=' . ($a19['delta_ratio'] ?? 'n/a'));
t_assert('category = real_estate', $r19['category'] === 'real_estate', 'category=' . $r19['category']);

// ۲۰) تفاوت منطقه
t_case('20', 'املاک — تفاوت منطقه');
$r20 = estimate_adjustment_engine_calculate(aj_pricing($BASER), aj_input(['district' => 'upmarket'], 'apartment'), ['coefficients' => $coefRE]);
$a20 = aj_applied($r20, 'district');
t_assert('منطقه upmarket ⇒ +۱۵٪', $a20 !== null && t_near((float) $a20['delta_ratio'], 0.15, 1e-6), 'ratio=' . ($a20['delta_ratio'] ?? 'n/a'));

// ۲۱) تفاوت سال ساخت
t_case('21', 'املاک — تفاوت سال ساخت');
$r21 = estimate_adjustment_engine_calculate(aj_pricing($BASER), aj_input(['year_built' => 1395], 'apartment'), ['coefficients' => $coefRE]);
$a21 = aj_applied($r21, 'year_built');
t_assert('۵ سال جدیدتر ⇒ +۵٪', $a21 !== null && t_near((float) $a21['delta_ratio'], 0.05, 1e-6), 'ratio=' . ($a21['delta_ratio'] ?? 'n/a'));

// ۲۲) تفاوت امکانات (count_amount)
t_case('22', 'املاک — تفاوت امکانات (مبلغ ثابت)');
$r22 = estimate_adjustment_engine_calculate(aj_pricing($BASER), aj_input(['amenities' => ['parking', 'elevator']], 'apartment'), ['coefficients' => $coefRE]);
$a22 = aj_applied($r22, 'amenities');
t_assert('۲ امکان × ۵۰م ⇒ +۱۰۰٬۰۰۰٬۰۰۰ تومان', $a22 !== null && (int) $a22['delta_amount'] === 100000000, 'amount=' . aj_toman($a22['delta_amount'] ?? null));
t_assert('adjusted = ۵٬۱۰۰٬۰۰۰٬۰۰۰', (int) $r22['adjusted_price'] === 5100000000, 'adjusted=' . aj_toman($r22['adjusted_price']));

// ۲۳) تفکیک ملک مسکونی و تجاری
t_case('23', 'املاک — تفکیک مسکونی/تجاری');
$r23a = estimate_adjustment_engine_calculate(aj_pricing($BASER), aj_input(['property_type' => 'apartment'], 'apartment'), ['coefficients' => $coefRE]);
$r23c = estimate_adjustment_engine_calculate(aj_pricing($BASER), aj_input(['property_type' => 'commercial'], 'commercial'), ['coefficients' => $coefRE]);
$a23a = aj_applied($r23a, 'property_type');
$a23c = aj_applied($r23c, 'property_type');
t_assert('مسکونی (apartment) ⇒ تعدیل صفر', $a23a === null && (int) $r23a['adjusted_price'] === $BASER, 'apartment_ratio=' . ($a23a['delta_ratio'] ?? '0'));
t_assert('تجاری (commercial) ⇒ +۲۰٪', $a23c !== null && t_near((float) $a23c['delta_ratio'], 0.20, 1e-6), 'commercial_ratio=' . ($a23c['delta_ratio'] ?? 'n/a'));
t_assert('مسکونی و تجاری تعدیل متمایز گرفتند', $r23a['adjusted_price'] !== $r23c['adjusted_price'], 'residential=' . aj_toman($r23a['adjusted_price']) . ' commercial=' . aj_toman($r23c['adjusted_price']));

// ۲۴) سازگاری قیمت کل و قیمت هر مترمربع
t_case('24', 'املاک — سازگاری قیمت کل ↔ قیمت هر مترمربع');
$r24bad = estimate_adjustment_engine_calculate(
    aj_pricing($BASER),
    aj_input(['area_m2' => 100, 'price_per_m2' => 20000000], 'apartment') // expected 50م ⇒ ناسازگار
);
t_assert('ناسازگاری ⇒ هشدار price_per_m2_mismatch', aj_has_warning($r24bad, 'price_per_m2_mismatch'), 'warnings=' . json_encode($r24bad['warnings'], JSON_UNESCAPED_UNICODE));
$r24ok = estimate_adjustment_engine_calculate(
    aj_pricing($BASER),
    aj_input(['area_m2' => 100, 'price_per_m2' => 50000000], 'apartment') // expected 50م ⇒ سازگار
);
t_assert('سازگاری ⇒ بدون هشدار', !aj_has_warning($r24ok, 'price_per_m2_mismatch'), 'warnings=' . json_encode($r24ok['warnings'], JSON_UNESCAPED_UNICODE));

// ═══════════════════════════ کارایی ════════════════════════════════════════════
t_case('P', 'کارایی (هسته‌ی خالص)');
$t0 = microtime(true);
$rp = estimate_adjustment_engine_calculate(aj_pricing($BASE), aj_input(['registered' => true, 'battery_health' => 90, 'body_condition' => 'good']));
$elapsed = round((microtime(true) - $t0) * 1000, 3);
t_assert('زمان تعدیل معقول (<۵ms)', $elapsed < 5.0, 'elapsed=' . $elapsed . 'ms');

// ─────────────────────────── خلاصه ─────────────────────────────────────────
echo PHP_EOL . $dash . PHP_EOL;
printf("خلاصه: %d موفق، %d ناموفق%s", $GLOBALS['__tests']['passed'], $GLOBALS['__tests']['failed'], PHP_EOL);
echo $dash . PHP_EOL;

// ═══════════════════ نمونه خروجی برای هر سه دسته (بخش ۱۱.۷ spec) ═══════════════════
echo PHP_EOL . $line . PHP_EOL;
echo ' نمونه خروجی برای هر سه دسته با داده‌ی آزمایشی' . PHP_EOL;
echo $line . PHP_EOL;

$demoDigital = estimate_adjustment_engine_calculate(
    aj_pricing(125000000),
    aj_input(['registered' => true, 'battery_health' => 72, 'body_condition' => 'good'])
);
echo PHP_EOL . '▶ دیجیتال (موبایل | ضرایب config):' . PHP_EOL;
aj_print($demoDigital);

$demoVehicle = estimate_adjustment_engine_calculate(
    aj_pricing(1500000000),
    aj_input(['year' => 1398, 'mileage_km' => 60000, 'body_condition' => 'minor', 'trim' => 'full'], 'car'),
    ['coefficients' => $coefVeh]
);
echo PHP_EOL . '▶ خودرو (ضرایب آزمایشی — config خودرو خالی است):' . PHP_EOL;
aj_print($demoVehicle);

$demoVehicleNoCoef = estimate_adjustment_engine_calculate(
    aj_pricing(1500000000),
    aj_input(['year' => 1398, 'mileage_km' => 60000, 'body_condition' => 'minor', 'trim' => 'full'], 'car')
);
echo PHP_EOL . '▶ خودرو (config واقعی — بدون ضریب مستند ⇒ بدون تعدیل ساختگی):' . PHP_EOL;
aj_print($demoVehicleNoCoef);

$demoRe = estimate_adjustment_engine_calculate(
    aj_pricing(5000000000),
    aj_input(['area_m2' => 120, 'district' => 'upmarket', 'year_built' => 1395, 'amenities' => ['parking', 'elevator'], 'property_type' => 'apartment'], 'apartment'),
    ['coefficients' => $coefRE]
);
echo PHP_EOL . '▶ املاک (ضرایب آزمایشی — config املاک خالی است):' . PHP_EOL;
aj_print($demoRe);

// ─────────────────────────── گزارش JSON ────────────────────────────────────
if ($jsonPath !== '') {
    $report = [
        'generated_at' => date('c'),
        'tests'        => $GLOBALS['__tests'],
        'samples'      => [
            'digital'      => $demoDigital,
            'vehicle'      => $demoVehicle,
            'vehicle_raw'  => $demoVehicleNoCoef,
            'real_estate'  => $demoRe,
        ],
    ];
    $ok = @file_put_contents($jsonPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo ($ok !== false ? " · گزارش JSON نوشته شد: {$jsonPath}" : " · نوشتن JSON ناموفق: {$jsonPath}") . PHP_EOL;
}

echo PHP_EOL;
exit($GLOBALS['__tests']['failed'] > 0 ? 1 : 0);
