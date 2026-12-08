<?php
/**
 * سواپین — هسته‌ی موتور: Evaluation Engine (مرحله ۷).
 *
 * هدف: ارزیابی «دقت تخمین قیمت» بر پایه‌ی «قیمت واقعی معاملات تکمیل‌شده» (جدول deal_prices)
 * — نه قیمت آگهی. موتور «خالص» و بدون DB: فقط رکوردهای ارائه‌شده را می‌سنجد، بنابراین با
 * Mock کاملاً قابل‌آزمایش است.
 *
 * قواعد (spec بخش ۳ و ۴):
 *   - تنها معاملات دارای «قیمت واقعی معتبر» ارزیابی می‌شوند.
 *   - گاردهای Data Leakage: تخمین باید پیش از تکمیل معامله ثبت شده باشد؛ رکوردهای فاقد
 *     شناسه/تاریخ یا آن‌هایی که قیمت واقعی را دیده‌اند حذف می‌شوند.
 *   - در نبود قیمت واقعی، هیچ ارزیابی ساختگی انجام نمی‌شود (evaluated_count=0 + limitation).
 *   - نتایج دسته‌ها هرگز با هم ادغام نمی‌شوند؛ هر دسته جدا گزارش می‌شود.
 *
 * خروجی (spec بخش ۳):
 *   evaluated_count | mae | mape | wape | median_absolute_error  +  بلوک «evaluation».
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

if (!function_exists('estimate_evaluation_cfg')) {
    /** خواندن یک مسیر تنظیمات Evaluation (زیر core.evaluation). */
    function estimate_evaluation_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.evaluation.' . $key, $default);
    }
}

if (!function_exists('estimate_evaluation_min_samples')) {
    /** حداقل تعداد نمونه‌ی یک بیانیه‌ی تفکیکی برای (دسته/بازه/سطح). */
    function estimate_evaluation_min_samples(?string $category = null): int
    {
        if ($category !== null && $category !== '') {
            $v = estimate_evaluation_cfg('category.' . $category . '.min_samples', null);
            if (is_numeric($v)) {
                return max(1, (int) $v);
            }
        }
        return max(1, (int) estimate_evaluation_cfg('min_samples', 5));
    }
}

if (!function_exists('estimate_evaluation_decimals')) {
    function estimate_evaluation_decimals(): int
    {
        return max(0, (int) estimate_evaluation_cfg('rounding.decimals', 2));
    }
}

if (!function_exists('estimate_evaluation_resolve_category')) {
    /** تشخیص دسته‌ی یک رکورد (category یا از subcategory). */
    function estimate_evaluation_resolve_category(array $rec): string
    {
        if (!empty($rec['category'])) {
            return (string) $rec['category'];
        }
        $sub = (string) ($rec['subcategory'] ?? '');
        if ($sub !== '' && function_exists('swaapin_estimate_category_of')) {
            $cat = swaapin_estimate_category_of($sub);
            if ($cat !== null && $cat !== '') {
                return $cat;
            }
        }
        return 'generic';
    }
}

// ─────────────────────────── استخراج مقادیر رکورد ───────────────────────────

if (!function_exists('estimate_evaluation_predicted')) {
    /** مقدار تخمین‌شده‌ی رکورد (قیمت پیش‌بینی‌شده). */
    function estimate_evaluation_predicted(array $rec): ?float
    {
        foreach (['predicted', 'estimate', 'est_value', 'base_price', 'final_price'] as $k) {
            if (isset($rec[$k]) && is_numeric($rec[$k])) {
                return (float) $rec[$k];
            }
        }
        return null;
    }
}

if (!function_exists('estimate_evaluation_actual')) {
    /** قیمت واقعی معامله‌ی رکورد. توجه: هرگز از price آگهی استفاده نمی‌شود. */
    function estimate_evaluation_actual(array $rec): ?float
    {
        foreach (['actual', 'final_price_toman', 'actual_price', 'deal_price'] as $k) {
            if (isset($rec[$k]) && is_numeric($rec[$k])) {
                return (float) $rec[$k];
            }
        }
        return null;
    }
}

if (!function_exists('estimate_evaluation_ts')) {
    /** تبدیل یک فیلد زمانی به Unix timestamp. */
    function estimate_evaluation_ts(mixed $v): ?int
    {
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            return (int) $v;
        }
        if (is_string($v) && $v !== '') {
            $t = strtotime($v);
            return $t === false ? null : $t;
        }
        return null;
    }
}

if (!function_exists('estimate_evaluation_median')) {
    function estimate_evaluation_median(array $values): ?float
    {
        $v = array_map('floatval', array_values($values));
        if ($v === []) {
            return null;
        }
        sort($v, SORT_NUMERIC);
        $n = count($v);
        $mid = intdiv($n, 2);
        return $n % 2 === 1 ? $v[$mid] : ($v[$mid - 1] + $v[$mid]) / 2.0;
    }
}

// ─────────────────────────── معیارهای دقت ───────────────────────────

if (!function_exists('estimate_evaluation_metrics')) {
    /**
     * محاسبه‌ی معیارهای دقت از فهرست جفت‌های [predicted, actual].
     *
     * MAE  = میانگین |خطا|
     * MAPE = میانگین |خطا|/|واقعی| × ۱۰۰  (رکوردهای با واقعی=۰ نادیده)
     * WAPE = مجموع |خطا| / مجموع |واقعی| × ۱۰۰
     * MedAE= میانه‌ی |خطا|
     *
     * @param list<array{0:float,1:float}> $pairs
     * @return array<string,mixed>
     */
    function estimate_evaluation_metrics(array $pairs): array
    {
        $dec = estimate_evaluation_decimals();
        $n = count($pairs);
        if ($n === 0) {
            return ['count' => 0, 'insufficient_data' => true, 'mae' => null, 'mape' => null, 'wape' => null, 'median_absolute_error' => null];
        }
        $absSum = 0.0;
        $actSum = 0.0;
        $pctSum = 0.0;
        $pctN = 0;
        $errors = [];
        foreach ($pairs as $p) {
            $pred = (float) $p[0];
            $act = (float) $p[1];
            $ae = abs($pred - $act);
            $errors[] = $ae;
            $absSum += $ae;
            $actSum += abs($act);
            if ($act !== 0.0) {
                $pctSum += $ae / abs($act);
                $pctN++;
            }
        }
        return [
            'count' => $n,
            'insufficient_data' => false,
            'mae' => round($absSum / $n, $dec),
            'mape' => $pctN > 0 ? round($pctSum / $pctN * 100.0, $dec) : null,
            'wape' => $actSum > 0 ? round($absSum / $actSum * 100.0, $dec) : null,
            'median_absolute_error' => estimate_evaluation_median($errors),
        ];
    }
}

if (!function_exists('estimate_evaluation_band_label')) {
    /** یافتن برچسب بازه‌ی قیمتی یک مقدار واقعی. */
    function estimate_evaluation_band_label(float $price): string
    {
        $bands = estimate_evaluation_cfg('price_bands', []);
        if (is_array($bands)) {
            foreach ($bands as $b) {
                if (!is_array($b)) {
                    continue;
                }
                $from = isset($b['from']) && is_numeric($b['from']) ? (float) $b['from'] : null;
                $to = isset($b['to']) && is_numeric($b['to']) ? (float) $b['to'] : null;
                if ($from !== null && $price < $from) {
                    continue;
                }
                if ($to !== null && $price >= $to) {
                    continue;
                }
                return (string) ($b['label'] ?? 'unknown');
            }
        }
        return 'unknown';
    }
}

if (!function_exists('estimate_evaluation_normalize_confidence')) {
    /** سطح اطمینان رکورد → high|medium|low|unassigned. */
    function estimate_evaluation_normalize_confidence(array $rec): string
    {
        $c = strtolower((string) ($rec['confidence_level'] ?? ''));
        return in_array($c, ['high', 'medium', 'low'], true) ? $c : 'unassigned';
    }
}

// ─────────────────────────── هماهنگ‌کننده‌ی نهایی ───────────────────────────

if (!function_exists('estimate_evaluation_run')) {
    /**
     * اجرای موتور ارزیابی (خالص).
     *
     * @param list<array<string,mixed>> $records رکوردهای تخمین+معامله
     * @param array<string,mixed> $opts {enabled?:bool, now?:int}
     * @return array<string,mixed>
     */
    function estimate_evaluation_run(array $records, array $opts = []): array
    {
        $started = microtime(true);

        $enabled = array_key_exists('enabled', $opts)
            ? (bool) $opts['enabled']
            : (bool) estimate_evaluation_cfg('enabled', true);

        $leak = estimate_evaluation_cfg('leakage', []);
        $leak = is_array($leak) ? $leak : [];
        $reqId      = (bool) ($leak['require_id'] ?? true);
        $reqTs      = (bool) ($leak['require_timestamps'] ?? true);
        $reqAfter   = (bool) ($leak['require_agreed_after_estimate'] ?? true);
        $excludeUsed = (bool) ($leak['exclude_flagged_used_actual'] ?? true);
        $now = isset($opts['now']) && is_numeric($opts['now']) ? (int) $opts['now'] : null;

        if (!$enabled) {
            return [
                'evaluated_count'       => 0,
                'mae'                   => null,
                'mape'                  => null,
                'wape'                  => null,
                'median_absolute_error' => null,
                'evaluation'            => [
                    'enabled'         => false,
                    'source'          => 'deal_prices',
                    'profile_version' => (string) estimate_evaluation_cfg('version', 'eval-1'),
                    'limitations'     => ['evaluation_engine_disabled'],
                    'elapsed_ms'      => round((microtime(true) - $started) * 1000, 2),
                ],
            ];
        }

        $excluded = [
            'total'                       => count($records),
            'missing_predicted'           => 0,
            'missing_actual'              => 0,
            'missing_id'                  => 0,
            'missing_timestamp'           => 0,
            'flagged_used_actual'         => 0,
            'leak_estimate_after_deal'    => 0,
            'future_dated'                => 0,
        ];
        $accepted = [];

        foreach ($records as $rec) {
            if (!is_array($rec)) {
                $excluded['missing_predicted']++;
                continue;
            }
            $pred = estimate_evaluation_predicted($rec);
            if ($pred === null || $pred <= 0.0) {
                $excluded['missing_predicted']++;
                continue;
            }
            $act = estimate_evaluation_actual($rec);
            if ($act === null || $act <= 0.0) {
                $excluded['missing_actual']++;
                continue;
            }
            if ($reqId) {
                $id = $rec['id'] ?? $rec['estimate_id'] ?? $rec['listing_ref'] ?? $rec['deal_id'] ?? null;
                if ($id === null || (string) $id === '') {
                    $excluded['missing_id']++;
                    continue;
                }
            }
            $estTs = estimate_evaluation_ts($rec['estimated_at'] ?? $rec['estimate_at'] ?? $rec['created_at'] ?? null);
            $agTs  = estimate_evaluation_ts($rec['agreed_at'] ?? $rec['deal_at'] ?? null);
            if ($reqTs && ($estTs === null || $agTs === null)) {
                $excluded['missing_timestamp']++;
                continue;
            }
            if ($excludeUsed && !empty($rec['used_actual'])) {
                $excluded['flagged_used_actual']++;
                continue;
            }
            if ($reqAfter && $estTs !== null && $agTs !== null && $estTs >= $agTs) {
                // تخمین هم‌زمان یا پس از معامله ⇒ نشت داده
                $excluded['leak_estimate_after_deal']++;
                continue;
            }
            if ($now !== null && $agTs !== null && $agTs > $now) {
                $excluded['future_dated']++;
                continue;
            }
            $accepted[] = [
                'pred'       => $pred,
                'act'        => $act,
                'category'   => estimate_evaluation_resolve_category($rec),
                'band'       => estimate_evaluation_band_label($act),
                'confidence' => estimate_evaluation_normalize_confidence($rec),
            ];
        }

        $pairs = array_map(static fn ($r) => [$r['pred'], $r['act']], $accepted);
        $overall = estimate_evaluation_metrics($pairs);
        $evalN = count($accepted);

        // ── تفکیک‌ها (هر گروه مستقل؛ زیر آستانه ⇒ insufficient_data) ──
        $groupBy = static function (array $accepted, callable $keyFn, ?string $categoryForMin = null): array {
            $min = estimate_evaluation_min_samples($categoryForMin);
            $bucket = [];
            foreach ($accepted as $r) {
                $bucket[$keyFn($r)][] = [$r['pred'], $r['act']];
            }
            $out = [];
            foreach ($bucket as $k => $prs) {
                $m = estimate_evaluation_metrics($prs);
                if (count($prs) < $min) {
                    $m['insufficient_data'] = true;
                }
                $out[(string) $k] = $m;
            }
            return $out;
        };

        // برای by_category آستانه‌ی همان دسته اعمال شود.
        $byCategory = [];
        $catBucket = [];
        foreach ($accepted as $r) {
            $catBucket[$r['category']][] = [$r['pred'], $r['act']];
        }
        foreach ($catBucket as $cat => $prs) {
            $m = estimate_evaluation_metrics($prs);
            if (count($prs) < estimate_evaluation_min_samples((string) $cat)) {
                $m['insufficient_data'] = true;
            }
            $byCategory[(string) $cat] = $m;
        }

        $byBand = $groupBy($accepted, static fn ($r) => $r['band']);
        $byConfidence = $groupBy($accepted, static fn ($r) => $r['confidence']);

        // ── محدودیت‌ها ──
        $limitations = [];
        if ($evalN === 0) {
            $limitations[] = 'no_real_deal_prices_available';
        }
        if (($excluded['missing_actual'] ?? 0) > 0) {
            $limitations[] = 'records_without_real_deal_price_excluded';
        }
        if (($excluded['leak_estimate_after_deal'] ?? 0) > 0) {
            $limitations[] = 'data_leakage_records_excluded';
        }
        if (($excluded['flagged_used_actual'] ?? 0) > 0) {
            $limitations[] = 'estimates_that_saw_actual_price_excluded';
        }
        $limitations[] = 'actual_price_is_completed_deal_not_listing_price';
        $limitations[] = 'metrics_reflect_available_deals_only';

        return [
            'evaluated_count'       => $evalN,
            'mae'                   => $overall['mae'],
            'mape'                  => $overall['mape'],
            'wape'                  => $overall['wape'],
            'median_absolute_error' => $overall['median_absolute_error'],
            'evaluation'            => [
                'enabled'         => true,
                'source'          => 'deal_prices',
                'profile_version' => (string) estimate_evaluation_cfg('version', 'eval-1'),
                'overall'         => $overall,
                'leakage'         => ['accepted' => $evalN, 'excluded' => $excluded],
                'by_category'     => $byCategory,
                'by_price_band'   => $byBand,
                'by_confidence'   => $byConfidence,
                'limitations'     => $limitations,
                'elapsed_ms'      => round((microtime(true) - $started) * 1000, 2),
            ],
        ];
    }
}
