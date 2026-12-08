<?php
/**
 * سواپین — هسته‌ی موتور: Market Trend Engine (مرحله ۷).
 *
 * هدف: تحلیل «روند قیمت بازار» از فهرست نمونه‌های واقعی بازار (قیمت + زمان) — بدون AI،
 * بدون DB، بدون نوشتن. این موتور «خالص» است و فقط روی آرایه‌ی نمونه‌ها کار می‌کند؛ ورودی
 * همان ردیف‌های نرمال‌شده (listings_norm) است که توسط فراخوان از DB واکشی می‌شود.
 *
 * قواعد (spec بخش ۲):
 *   - فقط نمونه‌های معتبر و مرتبط (price_flag=ok، device_original، include_in_stats=1).
 *   - حذف تکرار (dedup) و قیمت‌های پرت/نامعتبر.
 *   - بدون تعداد کافی نمونه، روند اعلام نمی‌شود (insufficient_data).
 *   - وزن‌دهی زمانی: داده‌ی قدیمی سبک‌تر از داده‌ی جدید (نیمه‌عمر).
 *   - روند یک دسته هرگز به دسته‌ی دیگر تعمیم داده نمی‌شود (پروفایل per-category).
 *
 * خروجی (spec بخش ۲):
 *   trend_direction | change_percent | current_median | previous_median |
 *   sample_count | period | trend_confidence | limitations  +  بلوک «trend» (explainability).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

const ESTIMATE_TREND_DAY_SECONDS = 86400;

if (!function_exists('estimate_trend_cfg')) {
    /** خواندن یک مسیر تنظیمات Trend (زیر core.trend). */
    function estimate_trend_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.trend.' . $key, $default);
    }
}

if (!function_exists('estimate_trend_profile')) {
    /**
     * پروفایل روند یک دسته = مقادیر «مشترک» + override همان دسته.
     *
     * تأکید spec: در نبود بلوک یک دسته، فقط مقادیر مشترک اعمال می‌شود و هرگز از ضرایب
     * دسته‌ی دیگر استفاده نمی‌شود (هر بلوک فقط از کلید دسته‌ی خودش خوانده می‌شود).
     *
     * @return array<string,mixed>
     */
    function estimate_trend_profile(string $category): array
    {
        $base = [
            'category'               => $category,
            'version'                => (string) estimate_trend_cfg('version', 'trend-1'),
            'periods'                => estimate_trend_cfg('periods', ['daily' => 1, 'weekly' => 7, 'monthly' => 30]),
            'default_period'         => (string) estimate_trend_cfg('default_period', 'weekly'),
            'min_samples_per_window' => (int) estimate_trend_cfg('min_samples_per_window', 5),
            'up_threshold_percent'   => (float) estimate_trend_cfg('up_threshold_percent', 3.0),
            'down_threshold_percent' => (float) estimate_trend_cfg('down_threshold_percent', -3.0),
            'time_decay'             => estimate_trend_cfg('time_decay', ['enabled' => true, 'half_life_days' => 30]),
            'validity'               => estimate_trend_cfg('validity', []),
            'dedupe'                 => estimate_trend_cfg('dedupe', []),
            'outlier'                => estimate_trend_cfg('outlier', []),
            'volatility'             => estimate_trend_cfg('volatility', []),
            'confidence'             => estimate_trend_cfg('confidence', []),
        ];

        $over = estimate_trend_cfg('category.' . $category, []);
        if (is_array($over)) {
            foreach ($over as $k => $v) {
                if ($k === 'version') {
                    $base['version'] = (string) $v;
                } elseif (is_array($v) && is_array($base[$k] ?? null)) {
                    $base[$k] = array_merge($base[$k], $v);
                } elseif (array_key_exists($k, $base)) {
                    $base[$k] = $v;
                }
            }
        }

        $base['profile_used'] = $category; // هیچ ارث‌بری از دسته‌ی دیگر
        return $base;
    }
}

if (!function_exists('estimate_trend_resolve_category')) {
    /** تشخیص دسته از opts/نمونه‌ها (بدون جست‌وجوی DB). */
    function estimate_trend_resolve_category(array $samples, array $opts = []): string
    {
        if (!empty($opts['category'])) {
            return (string) $opts['category'];
        }
        foreach ($samples as $s) {
            if (!is_array($s)) {
                continue;
            }
            if (!empty($s['category'])) {
                return (string) $s['category'];
            }
            $sub = (string) ($s['subcategory'] ?? '');
            if ($sub !== '' && function_exists('swaapin_estimate_category_of')) {
                $cat = swaapin_estimate_category_of($sub);
                if ($cat !== null && $cat !== '') {
                    return $cat;
                }
            }
        }
        return 'generic';
    }
}

// ─────────────────────────── توابع کمکی عددی ───────────────────────────

if (!function_exists('estimate_trend_clamp')) {
    function estimate_trend_clamp(float $v, float $lo = 0.0, float $hi = 100.0): float
    {
        return max($lo, min($hi, $v));
    }
}

if (!function_exists('estimate_trend_scale_up')) {
    /** هرچه بزرگ‌تر بهتر: v≥at100 ⇒ ۱۰۰، v≤at0 ⇒ ۰. */
    function estimate_trend_scale_up(float $v, float $at0, float $at100): float
    {
        if ($at100 <= $at0) {
            return $v >= $at100 ? 100.0 : 0.0;
        }
        return estimate_trend_clamp(($v - $at0) / ($at100 - $at0) * 100.0);
    }
}

if (!function_exists('estimate_trend_scale_down')) {
    /** هرچه کوچک‌تر بهتر: v≤at100 ⇒ ۱۰۰، v≥at0 ⇒ ۰. */
    function estimate_trend_scale_down(float $v, float $at100, float $at0): float
    {
        if ($at0 <= $at100) {
            return $v <= $at100 ? 100.0 : 0.0;
        }
        return estimate_trend_clamp(($at0 - $v) / ($at0 - $at100) * 100.0);
    }
}

if (!function_exists('estimate_trend_median')) {
    /** میانه‌ی ساده‌ی یک فهرست عددی. */
    function estimate_trend_median(array $values): ?float
    {
        $v = array_values(array_filter(array_map(
            static fn ($x) => is_numeric($x) ? (float) $x : null,
            $values
        ), static fn ($x) => $x !== null));
        if ($v === []) {
            return null;
        }
        sort($v, SORT_NUMERIC);
        $n = count($v);
        $mid = intdiv($n, 2);
        return $n % 2 === 1 ? $v[$mid] : ($v[$mid - 1] + $v[$mid]) / 2.0;
    }
}

if (!function_exists('estimate_trend_weighted_median')) {
    /**
     * میانه‌ی وزن‌دار. ورودی: فهرست جفت‌های [price, weight].
     * اولین قیمتی که مجموع وزن تجمعی به نیمه‌ی کل وزن برسد.
     */
    function estimate_trend_weighted_median(array $pairs): ?float
    {
        $pairs = array_values(array_filter($pairs, static fn ($p) => is_array($p) && isset($p[0]) && is_numeric($p[0]) && is_numeric($p[1] ?? null) && $p[1] > 0));
        if ($pairs === []) {
            return null;
        }
        usort($pairs, static fn ($a, $b) => $a[0] <=> $b[0]);
        $total = 0.0;
        foreach ($pairs as $p) {
            $total += (float) $p[1];
        }
        $half = $total / 2.0;
        $acc = 0.0;
        foreach ($pairs as $p) {
            $acc += (float) $p[1];
            if ($acc >= $half) {
                return (float) $p[0];
            }
        }
        return (float) end($pairs)[0];
    }
}

if (!function_exists('estimate_trend_cv')) {
    /** ضریب تغییرات (std/mean). null اگر نمونه‌ی کافی/میانگین معتبر نباشد. */
    function estimate_trend_cv(array $values): ?float
    {
        $v = array_values(array_filter(array_map(
            static fn ($x) => is_numeric($x) ? (float) $x : null,
            $values
        ), static fn ($x) => $x !== null));
        $n = count($v);
        if ($n < 2) {
            return null;
        }
        $mean = array_sum($v) / $n;
        if ($mean <= 0.0) {
            return null;
        }
        $var = 0.0;
        foreach ($v as $x) {
            $var += ($x - $mean) ** 2;
        }
        $var /= $n;
        return sqrt($var) / $mean;
    }
}

// ─────────────────────────── استخراج قیمت/زمان نمونه ───────────────────────────

if (!function_exists('estimate_trend_sample_price')) {
    /** قیمت تومانی نمونه (price یا price_toman). */
    function estimate_trend_sample_price(array $s): ?float
    {
        foreach (['price', 'price_toman', 'final_price_toman'] as $k) {
            if (isset($s[$k]) && is_numeric($s[$k])) {
                return (float) $s[$k];
            }
        }
        return null;
    }
}

if (!function_exists('estimate_trend_sample_ts')) {
    /** زمان نمونه به‌صورت Unix timestamp (ts عددی؛ وگرنه posted_at ← scraped_at ← first_seen). */
    function estimate_trend_sample_ts(array $s): ?int
    {
        if (isset($s['ts']) && is_numeric($s['ts'])) {
            return (int) $s['ts'];
        }
        foreach (['posted_at', 'scraped_at', 'first_seen', 'last_seen'] as $k) {
            if (!empty($s[$k]) && is_string($s[$k])) {
                $t = strtotime($s[$k]);
                if ($t !== false) {
                    return $t;
                }
            } elseif (isset($s[$k]) && is_numeric($s[$k])) {
                return (int) $s[$k];
            }
        }
        return null;
    }
}

// ─────────────────────────── پاک‌سازی نمونه‌ها ───────────────────────────

if (!function_exists('estimate_trend_clean')) {
    /**
     * پاک‌سازی: حذف نمونه‌های نامعتبر، تکراری و پرت.
     *
     * @param list<array<string,mixed>> $samples
     * @param array<string,mixed> $profile
     * @return array{kept:list<array{price:float,ts:int}>,cleaning:array<string,int>}
     */
    function estimate_trend_clean(array $samples, array $profile): array
    {
        $val = is_array($profile['validity']) ? $profile['validity'] : [];
        $reqPos = (bool) ($val['require_price_positive'] ?? true);
        $allowedFlags = is_array($val['allowed_price_flags'] ?? null) ? $val['allowed_price_flags'] : ['ok'];
        $reqItemType = (string) ($val['required_item_type'] ?? '');
        $reqInclude = (bool) ($val['require_include_in_stats'] ?? true);

        $dedupe = is_array($profile['dedupe']) ? $profile['dedupe'] : [];
        $dedupeOn = (bool) ($dedupe['enabled'] ?? true);
        $dedupeKeys = is_array($dedupe['keys'] ?? null) ? $dedupe['keys'] : ['dedup_key', 'cross_dup_key', 'source_id', 'id'];

        $clean = ['input' => count($samples), 'removed_price' => 0, 'removed_flag' => 0, 'removed_itemtype' => 0, 'removed_excluded' => 0, 'removed_notime' => 0, 'removed_duplicate' => 0, 'removed_outlier' => 0];

        $kept = [];
        $seen = [];
        foreach ($samples as $s) {
            if (!is_array($s)) {
                continue;
            }
            $price = estimate_trend_sample_price($s);
            if ($reqPos && ($price === null || $price <= 0.0)) {
                $clean['removed_price']++;
                continue;
            }
            if (array_key_exists('price_flag', $s) && (string) $s['price_flag'] !== ''
                && !in_array((string) $s['price_flag'], $allowedFlags, true)) {
                $clean['removed_flag']++;
                continue;
            }
            if ($reqItemType !== '' && array_key_exists('item_type', $s) && (string) $s['item_type'] !== ''
                && (string) $s['item_type'] !== $reqItemType) {
                $clean['removed_itemtype']++;
                continue;
            }
            if ($reqInclude && array_key_exists('include_in_stats', $s) && empty($s['include_in_stats'])) {
                $clean['removed_excluded']++;
                continue;
            }
            $ts = estimate_trend_sample_ts($s);
            if ($ts === null) {
                $clean['removed_notime']++;
                continue;
            }
            if ($dedupeOn) {
                $key = '';
                foreach ($dedupeKeys as $k) {
                    if (isset($s[$k]) && (string) $s[$k] !== '') {
                        $key = $k . ':' . (string) $s[$k];
                        break;
                    }
                }
                if ($key !== '') {
                    if (isset($seen[$key])) {
                        $clean['removed_duplicate']++;
                        continue;
                    }
                    $seen[$key] = true;
                }
            }
            $kept[] = ['price' => (float) $price, 'ts' => $ts];
        }

        // حذف پرت نسبت به میانه‌ی کل مجموعه (فقط با نمونه‌ی کافی).
        $oc = is_array($profile['outlier']) ? $profile['outlier'] : [];
        if (($oc['enabled'] ?? true) && count($kept) >= max(1, (int) ($oc['min_n'] ?? 5))) {
            $median = estimate_trend_median(array_column($kept, 'price'));
            if ($median !== null && $median > 0) {
                $lo = $median * (float) ($oc['low_factor'] ?? 0.35);
                $hi = $median * (float) ($oc['high_factor'] ?? 3.0);
                $filtered = [];
                foreach ($kept as $r) {
                    if ($r['price'] < $lo || $r['price'] > $hi) {
                        $clean['removed_outlier']++;
                    } else {
                        $filtered[] = $r;
                    }
                }
                $kept = $filtered;
            }
        }

        return ['kept' => $kept, 'cleaning' => $clean];
    }
}

// ─────────────────────────── تحلیل یک دوره ───────────────────────────

if (!function_exists('estimate_trend_window_stats')) {
    /**
     * آمار یک پنجره‌ی زمانی: تعداد، میانه (وزن‌دار یا ساده) و CV.
     *
     * @param list<array{price:float,ts:int}> $rows
     * @return array{count:int,median:?float,cv:?float}
     */
    function estimate_trend_window_stats(array $rows, int $now, array $profile): array
    {
        $td = is_array($profile['time_decay']) ? $profile['time_decay'] : [];
        $decay = (bool) ($td['enabled'] ?? true);
        $halfLife = max(0.001, (float) ($td['half_life_days'] ?? 30));

        $prices = [];
        $pairs = [];
        foreach ($rows as $r) {
            $prices[] = $r['price'];
            $w = 1.0;
            if ($decay) {
                $ageDays = max(0.0, ($now - $r['ts']) / ESTIMATE_TREND_DAY_SECONDS);
                $w = 0.5 ** ($ageDays / $halfLife);
            }
            $pairs[] = [$r['price'], $w];
        }
        $median = $decay ? estimate_trend_weighted_median($pairs) : estimate_trend_median($prices);
        return [
            'count'  => count($rows),
            'median' => $median,
            'cv'     => estimate_trend_cv($prices),
        ];
    }
}

if (!function_exists('estimate_trend_analyze_period')) {
    /**
     * تحلیل یک دوره: پنجره‌ی جاری vs پنجره‌ی قبلی.
     *
     * @param list<array{price:float,ts:int}> $kept
     * @return array<string,mixed>
     */
    function estimate_trend_analyze_period(array $kept, int $days, int $now, array $profile): array
    {
        $periodSec = max(1, $days) * ESTIMATE_TREND_DAY_SECONDS;
        $curFrom = $now - $periodSec;
        $prevFrom = $now - 2 * $periodSec;

        $cur = [];
        $prev = [];
        foreach ($kept as $r) {
            if ($r['ts'] > $now) {
                continue; // نمونه‌ی آینده‌دار در روند جاری وارد نمی‌شود
            }
            if ($r['ts'] > $curFrom) {
                $cur[] = $r;
            } elseif ($r['ts'] > $prevFrom) {
                $prev[] = $r;
            }
        }

        $curStats = estimate_trend_window_stats($cur, $now, $profile);
        $prevStats = estimate_trend_window_stats($prev, $now, $profile);

        $minN = max(1, (int) $profile['min_samples_per_window']);
        $change = null;
        if ($curStats['median'] !== null && $prevStats['median'] !== null && $prevStats['median'] > 0) {
            $change = ($curStats['median'] - $prevStats['median']) / $prevStats['median'] * 100.0;
        }

        $direction = 'insufficient_data';
        if ($curStats['count'] >= $minN && $prevStats['count'] >= $minN && $change !== null) {
            if ($change >= (float) $profile['up_threshold_percent']) {
                $direction = 'rising';
            } elseif ($change <= (float) $profile['down_threshold_percent']) {
                $direction = 'falling';
            } else {
                $direction = 'stable';
            }
        }

        return [
            'period_days'      => $days,
            'current_count'    => $curStats['count'],
            'previous_count'   => $prevStats['count'],
            'current_median'   => $curStats['median'],
            'previous_median'  => $prevStats['median'],
            'current_cv'       => $curStats['cv'],
            'change_percent'   => $change,
            'direction'        => $direction,
            'window'           => ['from' => gmdate('Y-m-d H:i:s', $curFrom), 'to' => gmdate('Y-m-d H:i:s', $now)],
            'previous_window'  => ['from' => gmdate('Y-m-d H:i:s', $prevFrom), 'to' => gmdate('Y-m-d H:i:s', $curFrom)],
        ];
    }
}

if (!function_exists('estimate_trend_confidence')) {
    /** امتیاز اطمینان روند (۰..۱۰۰): ترکیب «تعداد نمونه‌ی پنجره‌ها» و «پایداری قیمت». */
    function estimate_trend_confidence(array $analysis, array $profile): int
    {
        $conf = is_array($profile['confidence']) ? $profile['confidence'] : [];
        $w = is_array($conf['weights'] ?? null) ? $conf['weights'] : ['count' => 0.60, 'stability' => 0.40];
        $full = max(1.0, (float) ($conf['sample_full'] ?? 12));
        $minN = max(1, (int) $profile['min_samples_per_window']);

        $minCount = (float) min((int) $analysis['current_count'], (int) $analysis['previous_count']);
        $countScore = estimate_trend_scale_up($minCount, (float) $minN, $full);

        $cv = $analysis['current_cv'];
        $stabilityScore = $cv !== null
            ? estimate_trend_scale_down((float) $cv, (float) ($conf['dispersion_full_at'] ?? 0.10), (float) ($conf['dispersion_zero_at'] ?? 0.60))
            : 0.0;

        $num = (float) ($w['count'] ?? 0.6) * $countScore + (float) ($w['stability'] ?? 0.4) * $stabilityScore;
        $wSum = (float) ($w['count'] ?? 0.6) + (float) ($w['stability'] ?? 0.4);
        $score = $wSum > 0 ? $num / $wSum : 0.0;
        return (int) round(estimate_trend_clamp($score));
    }
}

if (!function_exists('estimate_trend_limitations')) {
    /**
     * فهرست محدودیت‌ها/نکات.
     *
     * @return list<string>
     */
    function estimate_trend_limitations(array $analysis, array $cleaning, array $profile, string $category): array
    {
        $lim = [];
        if ($analysis['direction'] === 'insufficient_data') {
            $lim[] = 'insufficient_samples_for_period';
        }
        if ($analysis['previous_median'] === null || (float) $analysis['previous_median'] === 0.0) {
            $lim[] = 'no_previous_window_baseline';
        }
        if ($analysis['current_cv'] !== null && $analysis['current_cv'] >= (float) (($profile['volatility']['anomaly_cv'] ?? 0.25))) {
            $lim[] = 'high_price_volatility';
        }
        if (($cleaning['removed_outlier'] ?? 0) > 0) {
            $lim[] = 'outliers_removed';
        }
        if ($category === 'generic') {
            $lim[] = 'category_unknown_generic_profile';
        }
        $lim[] = 'trend_is_descriptive_not_a_price_input';
        $lim[] = 'thresholds_are_initial_assumption (need calibration)';
        return array_values(array_unique($lim));
    }
}

// ─────────────────────────── هماهنگ‌کننده‌ی نهایی ───────────────────────────

if (!function_exists('estimate_trend_run')) {
    /**
     * اجرای موتور روند (خالص).
     *
     * @param list<array<string,mixed>> $samples ردیف‌های نرمال‌شده‌ی بازار (قیمت+زمان)
     * @param array<string,mixed> $opts {enabled?:bool, category?:string, period?:string, now?:int}
     * @return array<string,mixed>
     */
    function estimate_trend_run(array $samples, array $opts = []): array
    {
        $started = microtime(true);

        $enabled = array_key_exists('enabled', $opts)
            ? (bool) $opts['enabled']
            : (bool) estimate_trend_cfg('enabled', true);

        $category = estimate_trend_resolve_category($samples, $opts);
        $profile  = estimate_trend_profile($category);

        if (!$enabled) {
            return [
                'trend_direction' => 'insufficient_data',
                'change_percent'  => null,
                'current_median'  => null,
                'previous_median' => null,
                'sample_count'    => 0,
                'period'          => (string) $profile['default_period'],
                'trend_confidence' => 0,
                'limitations'     => ['trend_engine_disabled'],
                'trend'           => [
                    'enabled'         => false,
                    'category'        => $category,
                    'profile_used'    => $profile['profile_used'],
                    'profile_version' => $profile['version'],
                    'elapsed_ms'      => round((microtime(true) - $started) * 1000, 2),
                ],
            ];
        }

        $now = isset($opts['now']) && is_numeric($opts['now']) ? (int) $opts['now'] : time();
        $periods = is_array($profile['periods']) && $profile['periods'] !== [] ? $profile['periods'] : ['weekly' => 7];
        $activePeriod = (string) ($opts['period'] ?? $profile['default_period']);
        if (!array_key_exists($activePeriod, $periods)) {
            $activePeriod = (string) array_key_first($periods);
        }

        $cleaned = estimate_trend_clean($samples, $profile);
        $kept = $cleaned['kept'];

        // تحلیل همه‌ی دوره‌ها (برای «مقایسه‌ی روزانه/هفتگی/ماهانه»).
        $periodOut = [];
        foreach ($periods as $name => $days) {
            $periodOut[(string) $name] = estimate_trend_analyze_period($kept, (int) $days, $now, $profile);
        }
        $active = $periodOut[$activePeriod];

        $confidence = estimate_trend_confidence($active, $profile);
        $sampleCount = (int) $active['current_count'] + (int) $active['previous_count'];

        return [
            'trend_direction'  => (string) $active['direction'],
            'change_percent'   => $active['change_percent'] !== null ? round((float) $active['change_percent'], 2) : null,
            'current_median'   => $active['current_median'] !== null ? (int) round((float) $active['current_median']) : null,
            'previous_median'  => $active['previous_median'] !== null ? (int) round((float) $active['previous_median']) : null,
            'sample_count'     => $sampleCount,
            'period'           => $activePeriod,
            'trend_confidence' => $confidence,
            'limitations'      => estimate_trend_limitations($active, $cleaned['cleaning'], $profile, $category),
            'trend'            => [
                'enabled'         => true,
                'category'        => $category,
                'profile_used'    => $profile['profile_used'],
                'profile_version' => $profile['version'],
                'active_period'   => $activePeriod,
                'periods'         => array_map(static function (array $p): array {
                    return [
                        'period_days'     => $p['period_days'],
                        'direction'       => $p['direction'],
                        'change_percent'  => $p['change_percent'] !== null ? round((float) $p['change_percent'], 2) : null,
                        'current_median'  => $p['current_median'] !== null ? (int) round((float) $p['current_median']) : null,
                        'previous_median' => $p['previous_median'] !== null ? (int) round((float) $p['previous_median']) : null,
                        'current_count'   => $p['current_count'],
                        'previous_count'  => $p['previous_count'],
                        'current_cv'      => $p['current_cv'] !== null ? round((float) $p['current_cv'], 4) : null,
                    ];
                }, $periodOut),
                'window'          => $active['window'],
                'previous_window' => $active['previous_window'],
                'cleaning'        => $cleaned['cleaning'],
                'time_decay'      => (bool) (($profile['time_decay']['enabled'] ?? true)),
                'elapsed_ms'      => round((microtime(true) - $started) * 1000, 2),
            ],
        ];
    }
}

if (!function_exists('estimate_trend_segments')) {
    /**
     * تفکیک روند بر اساس دسته/برند/مدل/منطقه — فقط برای گروه‌هایی با داده‌ی کافی.
     *
     * @param list<array<string,mixed>> $samples
     * @param list<string> $groupBy کلیدهای گروه‌بندی (مثل ['brand','model'] یا ['city'])
     * @return array<string,mixed>
     */
    function estimate_trend_segments(array $samples, array $groupBy, array $opts = []): array
    {
        $groupBy = array_values(array_filter(array_map('strval', $groupBy), static fn ($k) => $k !== ''));
        $groups = [];
        foreach ($samples as $s) {
            if (!is_array($s)) {
                continue;
            }
            $parts = [];
            foreach ($groupBy as $k) {
                $parts[] = trim(mb_strtolower((string) ($s[$k] ?? '')));
            }
            $key = implode('|', $parts);
            if ($key === '' || trim(str_replace('|', '', $key)) === '') {
                continue; // گروه بدون شناسه‌ی معتبر کنار گذاشته می‌شود
            }
            $groups[$key][] = $s;
        }

        $segments = [];
        $skipped = 0;
        foreach ($groups as $key => $rows) {
            $res = estimate_trend_run($rows, $opts);
            if ($res['trend_direction'] === 'insufficient_data') {
                $skipped++;
                continue;
            }
            $segments[$key] = [
                'trend_direction'  => $res['trend_direction'],
                'change_percent'   => $res['change_percent'],
                'current_median'   => $res['current_median'],
                'previous_median'  => $res['previous_median'],
                'sample_count'     => $res['sample_count'],
                'trend_confidence' => $res['trend_confidence'],
            ];
        }

        return [
            'group_by'   => $groupBy,
            'segments'   => $segments,
            'segment_count' => count($segments),
            'skipped_insufficient' => $skipped,
            'limitations' => $groupBy === [] ? ['no_group_keys'] : [],
        ];
    }
}
