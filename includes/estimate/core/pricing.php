<?php
/**
 * سواپین — هسته‌ی موتور تخمین: Price Engine (مرحله ۲).
 *
 * هدف: تبدیل «خروجی Retriever» به یک «قیمت پایه‌ی آماری قابل‌توضیح» — بدون AI و بدون حدس.
 *
 * تفکیک مسئولیت (اصلی معماری):
 *   کد و داده تصمیم می‌گیرند؛ هیچ مدل زبانی در این ماژول دخالت ندارد.
 *   کل ماژول «خالص» است: بدون DB، بدون شبکه، بدون نوشتن. فقط روی آرایه‌ی خروجی Retriever کار می‌کند.
 *
 * زنجیره:
 *   ۱) اعتبارسنجی نمونه‌ها (قیمت مثبت، price_flag، include_in_stats، dedupe…) → نمونه‌های معتبر
 *   ۲) شناسایی پرت (IQR / MAD) با محافظت از نمونه‌های «مشابهِ نزدیک»
 *   ۳) آمار توصیفی (min/max/median/Q1/Q3/IQR/mean)
 *   ۴) وزن‌دهی (similarity و DQS) و «میانه‌ی وزن‌دار»
 *   ۵) انتخاب base_price (میانه‌ی وزن‌دار، وگرنه میانه‌ی ساده) + خروجی قابل‌توضیح
 *
 * نکته‌ی وزن‌دهی: تازگی آگهی از قبل داخل DQS هست؛ بنابراین به‌صورت پیش‌فرض جداگانه
 * وزن داده نمی‌شود تا «یک عامل دوبار وزن نگیرد». در صورت نیاز با config روشن می‌شود.
 *
 * جمعیت آماری: هر محاسبه فقط روی نمونه‌های یک سطح Retriever انجام می‌شود؛ این ماژول
 * نمی‌تواند روی چند سطح ترکیب کند (چون خروجی Retriever فقط یک سطحِ انتخاب‌شده دارد).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/quality.php';

// ─────────────────────────────── خواندن config ───────────────────────────────

if (!function_exists('estimate_pricing_cfg')) {
    /** خواندن یک مسیر تنظیمات Price Engine (زیر core.pricing). */
    function estimate_pricing_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.pricing.' . $key, $default);
    }
}

if (!function_exists('estimate_pricing_min_samples')) {
    /** حداقل تعداد نمونه‌ی معتبر این محاسبه (بر پایه‌ی سطح Retriever). */
    function estimate_pricing_min_samples(?int $level): int
    {
        $map = estimate_pricing_cfg('min_samples_by_level', []);
        if (is_array($map) && $level !== null && isset($map[$level])) {
            return max(1, (int) $map[$level]);
        }
        return max(1, (int) estimate_pricing_cfg('min_samples_default', 5));
    }
}

if (!function_exists('estimate_pricing_sample_numeric')) {
    /**
     * خواندن یک فیلد عددی از نمونه (سطح‌بالا یا features / features_json).
     */
    function estimate_pricing_sample_numeric(array $sample, string $field): ?float
    {
        $bags = [$sample];
        if (isset($sample['features']) && is_array($sample['features'])) {
            $bags[] = $sample['features'];
        }
        $fj = $sample['features_json'] ?? null;
        if (is_array($fj)) {
            $bags[] = $fj;
        } elseif (is_string($fj) && $fj !== '') {
            $dec = json_decode($fj, true);
            if (is_array($dec)) {
                $bags[] = $dec;
            }
        }
        foreach ($bags as $bag) {
            if (isset($bag[$field]) && is_numeric($bag[$field]) && (float) $bag[$field] > 0) {
                return (float) $bag[$field];
            }
        }
        return null;
    }
}

// ────────────────────────────── آمار پایه (خالص) ──────────────────────────────

if (!function_exists('estimate_pricing_quantile')) {
    /**
     * چندک (quantile) با درون‌یابی خطی روی آرایه‌ی «مرتب‌شده‌ی صعودی».
     *
     * @param list<float|int> $sorted
     */
    function estimate_pricing_quantile(array $sorted, float $q): ?float
    {
        $n = count($sorted);
        if ($n === 0) {
            return null;
        }
        if ($n === 1) {
            return (float) $sorted[0];
        }
        $q = max(0.0, min(1.0, $q));
        $pos = $q * ($n - 1);
        $lo = (int) floor($pos);
        $hi = (int) ceil($pos);
        if ($lo === $hi) {
            return (float) $sorted[$lo];
        }
        $frac = $pos - $lo;
        return (float) ($sorted[$lo] + ((float) $sorted[$hi] - (float) $sorted[$lo]) * $frac);
    }
}

if (!function_exists('estimate_pricing_median')) {
    /** میانه‌ی ساده. */
    function estimate_pricing_median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        $v = array_map('floatval', array_values($values));
        sort($v, SORT_NUMERIC);
        return estimate_pricing_quantile($v, 0.5);
    }
}

if (!function_exists('estimate_pricing_mad')) {
    /**
     * انحراف مطلق میانه (Median Absolute Deviation).
     *
     * @param list<float|int> $values
     */
    function estimate_pricing_mad(array $values, float $median): float
    {
        if ($values === []) {
            return 0.0;
        }
        $dev = [];
        foreach ($values as $x) {
            $dev[] = abs((float) $x - $median);
        }
        sort($dev, SORT_NUMERIC);
        return (float) (estimate_pricing_quantile($dev, 0.5) ?? 0.0);
    }
}

if (!function_exists('estimate_pricing_stats')) {
    /**
     * آمار توصیفی یک مجموعه قیمت.
     *
     * @param list<float|int> $prices
     * @return array{n:int,min:?float,max:?float,median:?float,q1:?float,q3:?float,iqr:?float,mean:?float}
     */
    function estimate_pricing_stats(array $prices): array
    {
        $n = count($prices);
        if ($n === 0) {
            return ['n' => 0, 'min' => null, 'max' => null, 'median' => null, 'q1' => null, 'q3' => null, 'iqr' => null, 'mean' => null];
        }
        $s = array_map('floatval', array_values($prices));
        sort($s, SORT_NUMERIC);
        $q1 = estimate_pricing_quantile($s, 0.25);
        $med = estimate_pricing_quantile($s, 0.5);
        $q3 = estimate_pricing_quantile($s, 0.75);
        return [
            'n'      => $n,
            'min'    => (float) $s[0],
            'max'    => (float) $s[$n - 1],
            'median' => $med,
            'q1'     => $q1,
            'q3'     => $q3,
            'iqr'    => ($q3 !== null && $q1 !== null) ? ($q3 - $q1) : null,
            'mean'   => array_sum($s) / $n,
        ];
    }
}

// ─────────────────────────── شناسایی پرت (Outlier) ───────────────────────────

if (!function_exists('estimate_pricing_detect_outliers')) {
    /**
     * شناسایی پرت با IQR و/یا MAD (Robust Z-Score). «خالص».
     *
     * قواعد ایمنی:
     *   - زیر `min_n` نمونه، هیچ پرتی علامت نمی‌خورد (نبود داده‌ی کافی ⇒ محافظه‌کاری).
     *   - اگر MAD صفر باشد، روش MAD غیرقابل‌استفاده است (نادیده گرفته می‌شود).
     *
     * @param list<float|int> $prices
     * @param array<string,mixed> $outCfg
     * @return array{method:string,bounds:array<string,?float>,median:?float,mad:float,indexes:list<int>,details:array<int,array<string,mixed>>,skipped_small_n:bool}
     */
    function estimate_pricing_detect_outliers(array $prices, array $outCfg): array
    {
        $n      = count($prices);
        $method = (string) ($outCfg['method'] ?? 'iqr');
        $iqrK   = (float) ($outCfg['iqr_k'] ?? 1.5);
        $madZ   = (float) ($outCfg['mad_z'] ?? 3.5);
        $minN   = (int) ($outCfg['min_n'] ?? 5);

        $res = [
            'method' => $method, 'bounds' => [], 'median' => null, 'mad' => 0.0,
            'indexes' => [], 'details' => [], 'skipped_small_n' => false,
        ];

        $stats  = estimate_pricing_stats($prices);
        $median = $stats['median'];
        $res['median'] = $median;
        if ($n === 0 || $median === null) {
            return $res;
        }
        $mad = estimate_pricing_mad($prices, (float) $median);
        $res['mad'] = $mad;

        // مرزهای IQR
        $lowIqr = $highIqr = $lowMad = $highMad = null;
        if ($stats['iqr'] !== null) {
            $lowIqr  = (float) $stats['q1'] - $iqrK * (float) $stats['iqr'];
            $highIqr = (float) $stats['q3'] + $iqrK * (float) $stats['iqr'];
        }
        // مرزهای MAD (Robust Z-Score): |0.6745·(x−median)/MAD| > z  ⇔  x خارج از median ± (z/0.6745)·MAD
        $madUsable = $mad > 0.0;
        if ($madUsable) {
            $scale   = $madZ / 0.6745;
            $lowMad  = (float) $median - $scale * $mad;
            $highMad = (float) $median + $scale * $mad;
        }
        $res['bounds'] = [
            'iqr_low' => $lowIqr, 'iqr_high' => $highIqr,
            'mad_low' => $lowMad, 'mad_high' => $highMad,
        ];

        // نمونه‌ی کم → هیچ پرتی علامت نمی‌خورد.
        if ($n < $minN) {
            $res['skipped_small_n'] = true;
            return $res;
        }

        foreach ($prices as $i => $p) {
            $p = (float) $p;
            $byIqr = ($lowIqr !== null && ($p < $lowIqr || $p > $highIqr));
            $byMad = ($madUsable && ($p < $lowMad || $p > $highMad));
            $flag = match ($method) {
                'mad'   => $byMad,
                'both'  => $byIqr || $byMad,
                default => $byIqr,
            };
            if ($flag) {
                $res['indexes'][] = $i;
                $res['details'][$i] = [
                    'price_algo' => $p,
                    'by_iqr'     => $byIqr,
                    'by_mad'     => $byMad,
                    'side'       => $p < (float) $median ? 'low' : 'high',
                ];
            }
        }
        return $res;
    }
}

// ───────────────────────────────── وزن‌دهی ─────────────────────────────────

if (!function_exists('estimate_pricing_age_days')) {
    /** سن آگهی (روز) از تاریخ انتشار؛ نامشخص → null. */
    function estimate_pricing_age_days(string $publishedAt, ?int $nowTs = null): ?int
    {
        $publishedAt = trim($publishedAt);
        if ($publishedAt === '') {
            return null;
        }
        $ts = strtotime($publishedAt);
        if ($ts === false) {
            return null;
        }
        $now = $nowTs ?? time();
        return max(0, (int) floor(($now - $ts) / 86400));
    }
}

if (!function_exists('estimate_pricing_sample_weight')) {
    /**
     * وزن یک نمونه = (similarity/100)^a · dqs^b · (اختیاری) recency^c.
     * «قابل توضیح» و «قابل تنظیم» با config. تازگی پیش‌فرض خاموش (چون داخل DQS هست).
     *
     * @param array<string,mixed> $sample
     * @param array<string,mixed> $wCfg
     */
    function estimate_pricing_sample_weight(array $sample, array $wCfg, ?int $nowTs = null): float
    {
        $sim = max(0.0, min(100.0, (float) ($sample['similarity_score'] ?? 0.0)));
        $dqs = max(0.0, min(1.0, (float) ($sample['dqs'] ?? 0.0)));
        $a   = (float) ($wCfg['sim_exponent'] ?? 1.0);
        $b   = (float) ($wCfg['dqs_exponent'] ?? 1.0);

        $w = pow($sim / 100.0, $a) * pow($dqs, $b);

        if (!empty($wCfg['use_recency'])) {
            $age = estimate_pricing_age_days((string) ($sample['published_at'] ?? ''), $nowTs);
            $rec = estimate_recency_score($age, (float) ($wCfg['recency_tau_days'] ?? 45));
            $w *= pow($rec, (float) ($wCfg['recency_exponent'] ?? 1.0));
        }
        return (float) $w;
    }
}

if (!function_exists('estimate_pricing_weighted_median')) {
    /**
     * میانه‌ی وزن‌دار: کمترین قیمتی که وزن تجمعی به ≥ نیمی از کل وزن می‌رسد.
     * اگر مجموع وزن صفر باشد، به میانه‌ی ساده برمی‌گردد.
     *
     * @param list<float|int> $prices
     * @param list<float> $weights
     */
    function estimate_pricing_weighted_median(array $prices, array $weights): ?float
    {
        $n = count($prices);
        if ($n === 0) {
            return null;
        }
        if ($n === 1) {
            return (float) $prices[0];
        }
        $pairs = [];
        $total = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $w = max(0.0, (float) ($weights[$i] ?? 0.0));
            $pairs[] = ['p' => (float) $prices[$i], 'w' => $w];
            $total += $w;
        }
        if ($total <= 0.0) {
            return estimate_pricing_median($prices);
        }
        usort($pairs, static fn (array $x, array $y): int => $x['p'] <=> $y['p']);
        $half = $total / 2.0;
        $acc = 0.0;
        foreach ($pairs as $pr) {
            $acc += $pr['w'];
            if ($acc >= $half) {
                return $pr['p'];
            }
        }
        return $pairs[$n - 1]['p'];
    }
}

// ─────────────────────────── اعتبارسنجی نمونه‌ها ────────────────────────────

if (!function_exists('estimate_pricing_validate_candidates')) {
    /**
     * اعتبارسنجی و حذف نمونه‌های نامعتبر (دفاع لایه‌ای؛ Retriever از قبل فیلتر اجباری زده).
     *
     * معیارهای رد (به‌ترتیب):
     *   price_invalid | price_flag≠ok | include_in_stats≠1 | item_type خارج از نوع‌های اصلی config |
     *   duplicate_raw_id | low_dqs
     *
     * @param list<array<string,mixed>> $candidates
     * @return array{valid:list<array<string,mixed>>,excluded:list<array<string,mixed>>}
     */
    function estimate_pricing_validate_candidates(array $candidates, array $opts = []): array
    {
        $minDqs = (float) ($opts['min_dqs'] ?? estimate_pricing_cfg('quality.min_dqs', 0.0));
        $valid = [];
        $excluded = [];
        $seen = [];

        foreach ($candidates as $c) {
            if (!is_array($c)) {
                continue;
            }
            $id = (string) ($c['raw_id'] ?? '');
            $price = $c['price'] ?? null;
            $reason = '';

            if (!is_numeric($price) || (int) $price <= 0) {
                $reason = 'price_invalid';
            } elseif (array_key_exists('price_flag', $c) && (string) $c['price_flag'] !== 'ok') {
                $reason = 'price_flag=' . (string) $c['price_flag'];
            } elseif (array_key_exists('include_in_stats', $c) && (int) $c['include_in_stats'] !== 1) {
                $reason = 'include_in_stats!=1';
            } elseif (array_key_exists('item_type', $c)
                && !in_array((string) $c['item_type'], swaapin_estimate_primary_item_types(), true)) {
                $reason = 'item_type=' . (string) $c['item_type'];
            } elseif ($id !== '' && isset($seen[$id])) {
                $reason = 'duplicate_raw_id';
            } elseif ($minDqs > 0.0 && (float) ($c['dqs'] ?? 0.0) < $minDqs) {
                $reason = 'low_dqs';
            }

            if ($reason !== '') {
                $excluded[] = [
                    'raw_id' => $id,
                    'price'  => is_numeric($price) ? (int) $price : null,
                    'reason' => $reason,
                ];
                continue;
            }
            if ($id !== '') {
                $seen[$id] = true;
            }
            $valid[] = $c;
        }
        return ['valid' => $valid, 'excluded' => $excluded];
    }
}

// ─────────────────────── محاسبه‌ی قیمت (هسته‌ی خالص) ───────────────────────

if (!function_exists('estimate_pricing_compute')) {
    /**
     * محاسبه‌ی آماری روی نمونه‌های «معتبر» (خالص؛ بدون DB/شبکه/نوشتن).
     *
     * @param list<array<string,mixed>> $valid
     * @param array<string,mixed> $opts {now_ts?:int}
     * @return array<string,mixed>
     */
    function estimate_pricing_compute(array $valid, array $opts = []): array
    {
        $outCfg = estimate_pricing_cfg('outlier', []);
        $wCfg   = estimate_pricing_cfg('weighting', []);
        $outCfg = is_array($outCfg) ? $outCfg : [];
        $wCfg   = is_array($wCfg) ? $wCfg : [];
        $nowTs  = isset($opts['now_ts']) ? (int) $opts['now_ts'] : time();

        $warnings = [];
        $prices = [];
        foreach ($valid as $v) {
            $prices[] = (float) $v['price'];
        }

        // آمار پیش از حذف پرت (برای توضیح‌پذیری).
        $statsAll = estimate_pricing_stats($prices);

        // شناسایی پرت.
        $det = estimate_pricing_detect_outliers($prices, $outCfg);
        if (!empty($det['skipped_small_n'])) {
            $warnings[] = 'outliers_skipped_small_n';
        }
        if ((string) ($outCfg['method'] ?? 'iqr') === 'mad' && ($det['mad'] ?? 0.0) <= 0.0 && count($prices) >= (int) ($outCfg['min_n'] ?? 5)) {
            $warnings[] = 'mad_zero_skipped';
        }

        // اعمال محافظت از نمونه‌های مشابهِ نزدیک.
        $protectSim = (float) ($outCfg['protect_similarity'] ?? 90.0);
        $outlierDetails = [];
        $outlierExcluded = 0;
        $processed = [];
        foreach ($valid as $i => $v) {
            $isFlagged = in_array($i, $det['indexes'], true);
            if (!$isFlagged) {
                $processed[] = $v;
                continue;
            }
            $sim = (float) ($v['similarity_score'] ?? 0.0);
            $protected = $sim >= $protectSim;
            $meta = $det['details'][$i] ?? [];
            $outlierDetails[] = [
                'raw_id'     => (string) ($v['raw_id'] ?? ''),
                'price'      => (int) $v['price'],
                'similarity' => round($sim, 2),
                'side'       => (string) ($meta['side'] ?? ''),
                'by_iqr'     => (bool) ($meta['by_iqr'] ?? false),
                'by_mad'     => (bool) ($meta['by_mad'] ?? false),
                'action'     => $protected ? 'kept_high_similarity' : 'excluded',
                'reason'     => $protected
                    ? 'شباهت بالا؛ احتمال تفاوت واقعی مشخصات، نه خطای داده (حذف نشد)'
                    : 'قیمت پرت آماری (حذف شد)',
            ];
            if ($protected) {
                $processed[] = $v;
            } else {
                $outlierExcluded++;
            }
        }

        // اگر حذف همه‌ی نمونه‌ها را ببرد، محافظه‌کارانه برمی‌گردیم.
        if ($processed === [] && $valid !== []) {
            $processed = $valid;
            $outlierDetails = [];
            $outlierExcluded = 0;
            $warnings[] = 'all_outliers_reverted';
        }

        $pricesFinal = [];
        foreach ($processed as $v) {
            $pricesFinal[] = (float) $v['price'];
        }
        $stats = estimate_pricing_stats($pricesFinal);

        // وزن‌دهی.
        $weightingEnabled = (bool) ($wCfg['enabled'] ?? true);
        $weights = [];
        foreach ($processed as $v) {
            $weights[] = $weightingEnabled ? estimate_pricing_sample_weight($v, $wCfg, $nowTs) : 1.0;
        }
        $wMedian = $weightingEnabled ? estimate_pricing_weighted_median($pricesFinal, $weights) : null;

        $median = $stats['median'];
        if ($weightingEnabled) {
            $base = $wMedian ?? $median;
            $method = !empty($wCfg['use_recency'])
                ? 'weighted_median(similarity,dqs,recency)'
                : 'weighted_median(similarity,dqs)';
        } else {
            $base = $median;
            $method = 'median';
        }

        $rInt = static fn (?float $v): ?int => $v === null ? null : (int) round($v);

        return [
            'base_price'             => $rInt($base),
            'median_price'           => $rInt($median),
            'weighted_median_price'  => $wMedian !== null ? $rInt($wMedian) : null,
            'mean_price'             => $rInt($stats['mean']),
            'min_price'              => $rInt($stats['min']),
            'max_price'              => $rInt($stats['max']),
            'q1'                     => $rInt($stats['q1']),
            'q3'                     => $rInt($stats['q3']),
            'iqr'                    => $rInt($stats['iqr']),
            'valid_in_stats_count'   => count($processed),
            'outlier_count'          => count($det['indexes']),
            'outlier_excluded_count' => $outlierExcluded,
            'outlier_details'        => $outlierDetails,
            'outlier_method'         => (string) ($det['method'] ?? 'iqr'),
            'outlier_bounds'         => $det['bounds'],
            'stats'                  => $stats,
            'stats_all'              => $statsAll,
            'method'                 => $method,
            'weighting_enabled'      => $weightingEnabled,
            'warnings'               => array_values(array_unique($warnings)),
        ];
    }
}

// ─────────────────────────── هماهنگ‌کننده (ورودی) ───────────────────────────

if (!function_exists('estimate_price_engine_calculate')) {
    /**
     * ورودی: خروجی `estimate_retriever_search*`. خروجی: قیمت پایه‌ی آماری + توضیح کامل.
     *
     * @param array<string,mixed> $retrieverOutput
     * @param array<string,mixed> $opts {min_samples?:int, min_dqs?:float, now_ts?:int}
     * @return array<string,mixed>
     */
    function estimate_price_engine_calculate(array $retrieverOutput, array $opts = []): array
    {
        $started = microtime(true);

        $results = $retrieverOutput['results'] ?? [];
        $results = is_array($results) ? array_values($results) : [];

        $rawLevel = $retrieverOutput['level_used'] ?? null;
        $level = is_numeric($rawLevel) ? (int) $rawLevel : null;

        // ۱) اعتبارسنجی.
        $val = estimate_pricing_validate_candidates($results, $opts);
        $valid = $val['valid'];
        $excluded = $val['excluded'];

        // ۲) محاسبه.
        $calc = estimate_pricing_compute($valid, $opts);

        // ۳) محاسبات اختصاصی دسته: اگر «واحدمحور» باشد (مثل املاک: قیمت بر مترمربع).
        $basePrice = $calc['base_price'] ?? null;
        $query = (isset($retrieverOutput['query']) && is_array($retrieverOutput['query'])) ? $retrieverOutput['query'] : [];
        $subcategory = (string) ($query['subcategory'] ?? '');
        $areaField = function_exists('swaapin_estimate_subcategory_cfg')
            ? swaapin_estimate_subcategory_cfg($subcategory, 'area_field', null)
            : null;

        if (is_string($areaField) && $areaField !== '' && $basePrice !== null) {
            $qFeat = (isset($query['features']) && is_array($query['features'])) ? $query['features'] : [];
            $userArea = $qFeat[$areaField] ?? ($query[$areaField] ?? null);
            if (is_numeric($userArea) && (float) $userArea > 0) {
                $unitPrices = [];
                foreach ($valid as $v) {
                    if (!is_array($v) || !is_numeric($v['price'] ?? null)) {
                        continue;
                    }
                    $vArea = estimate_pricing_sample_numeric($v, $areaField);
                    if ($vArea !== null && $vArea > 0) {
                        $unitPrices[] = (float) $v['price'] / $vArea;
                    }
                }
                if (count($unitPrices) >= 3) {
                    $medianUnitPrice = estimate_pricing_median($unitPrices);
                    if ($medianUnitPrice !== null && $medianUnitPrice > 0) {
                        $basePrice = (int) round($medianUnitPrice * (float) $userArea);
                        $calc['method'] = (string) ($calc['method'] ?? '') . ' | unit_price_logic(' . $areaField . ')';
                        $calc['unit_price_median'] = (int) round($medianUnitPrice);
                    }
                } else {
                    $calc['warnings'] = array_values(array_unique(array_merge(
                        (array) ($calc['warnings'] ?? []),
                        ['unit_price_skipped_few_areas']
                    )));
                }
            }
        }

        $validCount = (int) ($calc['valid_in_stats_count'] ?? 0);
        $minSamples = (int) ($opts['min_samples'] ?? estimate_pricing_min_samples($level));

        // ۳) کافی بودن داده.
        $insufficient = false;
        $reason = '';
        if ($validCount === 0) {
            $insufficient = true;
            $reason = 'no_valid_samples';
        } elseif ($validCount < $minSamples) {
            $insufficient = true;
            $reason = 'few_samples';
        }

        $warnings = (array) ($calc['warnings'] ?? []);
        if ($insufficient) {
            $warnings[] = 'insufficient:' . $reason;
        }

        $excludedCount = count($excluded) + (int) ($calc['outlier_excluded_count'] ?? 0);

        return [
            // ── خروجی استاندارد (spec بخش ۶) ──
            'base_price'            => $insufficient ? null : $basePrice,
            'median_price'          => $calc['median_price'] ?? null,
            'weighted_median_price' => $calc['weighted_median_price'] ?? null,
            'min_price'             => $calc['min_price'] ?? null,
            'max_price'             => $calc['max_price'] ?? null,
            'q1'                    => $calc['q1'] ?? null,
            'q3'                    => $calc['q3'] ?? null,
            'iqr'                   => $calc['iqr'] ?? null,
            'valid_sample_count'    => $validCount,
            'excluded_sample_count' => $excludedCount,
            'outlier_count'         => (int) ($calc['outlier_count'] ?? 0),
            'outlier_details'       => (array) ($calc['outlier_details'] ?? []),
            'calculation_method'    => (string) ($calc['method'] ?? ''),
            'calculation_warnings'  => array_values(array_unique($warnings)),
            'currency'              => (string) estimate_pricing_cfg('currency', 'IRT'),

            // ── وضعیت داده ──
            'insufficient_data'   => $insufficient,
            'insufficient_reason' => $reason,
            'level_used'          => $level,

            // ── تکمیلی ──
            'mean_price'        => $calc['mean_price'] ?? null,
            'input_sample_count' => count($results),

            // ── Explainability (spec بخش ۸) ──
            'explain' => [
                'input_count'              => count($results),
                'valid_count'              => $validCount,
                'validation_excluded'      => $excluded,
                'validation_excluded_count' => count($excluded),
                'outlier_excluded_count'   => (int) ($calc['outlier_excluded_count'] ?? 0),
                'outlier_method'           => (string) ($calc['outlier_method'] ?? ''),
                'outlier_bounds'           => (array) ($calc['outlier_bounds'] ?? []),
                'stats'                    => (array) ($calc['stats'] ?? []),
                'stats_all'                => (array) ($calc['stats_all'] ?? []),
                'base_price_method'        => (string) ($calc['method'] ?? ''),
                'min_samples_required'     => $minSamples,
            ],
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 2),
        ];
    }
}
