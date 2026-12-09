<?php
/**
 * سواپین — هسته‌ی موتور تخمین: Data Sufficiency Engine (مرحله ۴).
 *
 * هدف: تشخیص «کفایت داده‌ی داخلی» برای تخمین قیمت. ورودی = خروجی Retriever؛ خروجی =
 * یکی از سه وضعیت:
 *   - sufficient     : داده برای تخمین قابل‌اتکا کافی است (هیچ نیاز به داده‌ی خارجی).
 *   - low_confidence : تعداد کافی است ولی «کیفیت» پایین است (تخمین پرریسک).
 *   - insufficient   : تعداد نمونه‌ی معتبر کافی نیست.
 *
 * معیارها (همه config-driven در core.sufficiency؛ وابسته به دسته):
 *   تعداد نمونه‌ی معتبر، میانگین شباهت، میانگین DQS، تطابق ویژگی‌های کلیدی، پراکندگی
 *   قیمت (CV)، تازگی آگهی‌ها، تنوع و کیفیت منبع.
 *
 * قاعده‌ی محوری (spec بخش ۲):
 *   «هیچ دسته‌ای نباید صرفاً به دلیل تعداد زیاد نمونه‌های نامرتبط sufficient اعلام شود.»
 *   بنابراین علاوه بر تعداد، دروازه‌های کیفیت (شباهت/تطابق ویژگی) هم باید عبور کنند.
 *
 * «خالص»: بدون DB، بدون شبکه، بدون نوشتن. هیچ آستانه‌ی عددی داخل کد نیست.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/text.php';
require_once __DIR__ . '/quality.php';
require_once __DIR__ . '/features.php';

if (!function_exists('estimate_sufficiency_cfg')) {
    /** خواندن یک مسیر تنظیمات Sufficiency (زیر core.sufficiency). */
    function estimate_sufficiency_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.sufficiency.' . $key, $default);
    }
}

if (!function_exists('estimate_sufficiency_profile')) {
    /**
     * پروفایل آستانه‌های کفایت برای یک دسته = default + override اختصاصی دسته.
     * (اگر دسته‌ای override نداشته باشد، همان default اعمال می‌شود.)
     *
     * @return array<string,mixed>
     */
    function estimate_sufficiency_profile(string $category): array
    {
        $default = estimate_sufficiency_cfg('default', []);
        $default = is_array($default) ? $default : [];
        $byCat   = estimate_sufficiency_cfg('category', []);
        $over    = (is_array($byCat) && isset($byCat[$category]) && is_array($byCat[$category]))
            ? $byCat[$category] : [];
        return array_merge($default, $over);
    }
}

if (!function_exists('estimate_sufficiency_low_confidence_ratios')) {
    /**
     * نسبت‌های مرز low_confidence نسبت به آستانه‌ی sufficient.
     *
     * @return array<string,float>
     */
    function estimate_sufficiency_low_confidence_ratios(): array
    {
        $r = estimate_sufficiency_cfg('low_confidence', []);
        $r = is_array($r) ? $r : [];
        return [
            'similarity_ratio'    => (float) ($r['similarity_ratio'] ?? 0.85),
            'dqs_ratio'           => (float) ($r['dqs_ratio'] ?? 0.85),
            'feature_match_ratio' => (float) ($r['feature_match_ratio'] ?? 0.70),
        ];
    }
}

if (!function_exists('estimate_sufficiency_category_of')) {
    /** تشخیص دسته‌ی کفایت از یک خروجی Retriever (query → categories). */
    function estimate_sufficiency_category_of(array $retrieverOutput, array $opts = []): string
    {
        if (!empty($opts['category'])) {
            return (string) $opts['category'];
        }
        $q = isset($retrieverOutput['query']) && is_array($retrieverOutput['query']) ? $retrieverOutput['query'] : [];
        if (!empty($q['category'])) {
            return (string) $q['category'];
        }
        $sub = (string) ($q['subcategory'] ?? '');
        if ($sub !== '' && function_exists('swaapin_estimate_category_of')) {
            $cat = swaapin_estimate_category_of($sub);
            if ($cat !== null) {
                return $cat;
            }
        }
        return 'generic';
    }
}

if (!function_exists('estimate_sufficiency_feature_value')) {
    /**
     * مقدار یک ویژگی از «کوئری» یا «نمونه».
     * اولویت برای نمونه: کلید مستقیم، سپس feature_values (ویژگی‌های اختصاصی دسته).
     */
    function estimate_sufficiency_feature_value(array $item, string $feature): mixed
    {
        if (array_key_exists($feature, $item) && $item[$feature] !== null && $item[$feature] !== '') {
            return $item[$feature];
        }
        foreach (['features', 'features_json', 'feature_values'] as $bag) {
            if (isset($item[$bag]) && is_array($item[$bag])
                && array_key_exists($feature, $item[$bag])
                && $item[$bag][$feature] !== null && $item[$bag][$feature] !== '') {
                return $item[$bag][$feature];
            }
        }
        return null;
    }
}

if (!function_exists('estimate_sufficiency_values_match')) {
    /** آیا دو مقدار ویژگی «یکسان»اند؟ (عددی → عددی؛ وگرنه مقایسه‌ی متن نرمال‌شده.) */
    function estimate_sufficiency_values_match(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        return estimate_text_normalize((string) $a) === estimate_text_normalize((string) $b);
    }
}

if (!function_exists('estimate_sufficiency_feature_match')) {
    /**
     * نسبت تطابق ویژگی‌های کلیدی: میانگین، روی ویژگی‌هایی که «کوئری مقدار دارد»،
     * از نسبت نمونه‌هایی که همان مقدار را دارند. ویژگی بدون مقدار در کوئری نادیده
     * گرفته می‌شود (جریمه نمی‌شود). اگر هیچ ویژگی قابل‌مقایسه‌ای نبود → null.
     *
     * @param array<string,mixed> $query
     * @param list<array<string,mixed>> $results
     * @param list<string> $keyFeatures
     */
    function estimate_sufficiency_feature_match(array $query, array $results, array $keyFeatures, string $category = 'generic'): ?float
    {
        $n = count($results);
        if ($n === 0) {
            return null;
        }

        if (function_exists('estimate_features_match_score') && $category !== '' && $category !== 'generic') {
            $sum = 0.0;
            $count = 0;
            $qFeats = array_merge($query, is_array($query['features'] ?? null) ? $query['features'] : []);
            foreach ($results as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $rBag = [];
                if (isset($r['features']) && is_array($r['features'])) {
                    $rBag = $r['features'];
                } elseif (isset($r['features_json']) && is_array($r['features_json'])) {
                    $rBag = $r['features_json'];
                }
                $match = estimate_features_match_score($category, $qFeats, array_merge($r, $rBag));
                if ($match['score'] > 0 || $match['matches'] !== []) {
                    $sum += $match['score'];
                    $count++;
                }
            }
            if ($count > 0) {
                return (float) round($sum / $count, 4);
            }
        }

        $ratios = [];
        foreach ($keyFeatures as $feat) {
            $feat = (string) $feat;
            $qv = estimate_sufficiency_feature_value($query, $feat);
            if ($qv === null) {
                continue; // کوئری این ویژگی را ندارد → قابل‌قضاوت نیست
            }
            $hit = 0;
            foreach ($results as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $rv = estimate_sufficiency_feature_value($r, $feat);
                if ($rv !== null && estimate_sufficiency_values_match($qv, $rv)) {
                    $hit++;
                }
            }
            $ratios[] = $hit / $n;
        }
        if ($ratios === []) {
            return null;
        }
        return (float) (array_sum($ratios) / count($ratios));
    }
}

if (!function_exists('estimate_sufficiency_price_dispersion')) {
    /**
     * ضریب تغییرات قیمت (CV = انحراف معیار / میانگین). نمونه‌های قیمت نامعتبر نادیده
     * می‌روند. کمتر از ۲ نمونه یا میانگین ≤ ۰ → null.
     *
     * @param list<array<string,mixed>> $results
     */
    function estimate_sufficiency_price_dispersion(array $results): ?float
    {
        $prices = [];
        foreach ($results as $r) {
            $p = $r['price'] ?? null;
            if (is_numeric($p) && (float) $p > 0) {
                $prices[] = (float) $p;
            }
        }
        $n = count($prices);
        if ($n < 2) {
            return null;
        }
        $mean = array_sum($prices) / $n;
        if ($mean <= 0.0) {
            return null;
        }
        $var = 0.0;
        foreach ($prices as $p) {
            $var += ($p - $mean) ** 2;
        }
        $sd = sqrt($var / $n);
        return (float) ($sd / $mean);
    }
}

if (!function_exists('estimate_sufficiency_metrics')) {
    /**
     * محاسبه‌ی همه‌ی معیارهای کفایت از خروجی Retriever.
     *
     * @param array<string,mixed> $retrieverOutput
     * @param array<string,mixed> $profile آستانه‌های دسته (برای recency_days/key_features)
     * @return array<string,mixed>
     */
    function estimate_sufficiency_metrics(array $retrieverOutput, array $profile, ?int $nowTs = null): array
    {
        $results = isset($retrieverOutput['results']) && is_array($retrieverOutput['results'])
            ? array_values($retrieverOutput['results']) : [];
        $query = isset($retrieverOutput['query']) && is_array($retrieverOutput['query'])
            ? $retrieverOutput['query'] : [];
        $nowTs = $nowTs ?? time();

        $n = count($results);

        $simSum = 0.0;
        $dqsSum = 0.0;
        $sources = [];
        $srcQualitySum = 0.0;
        $dated = 0;
        $fresh = 0;
        $recencyDays = (int) ($profile['recency_days'] ?? 60);
        foreach ($results as $r) {
            if (!is_array($r)) {
                continue;
            }
            $simSum += (float) ($r['similarity_score'] ?? 0.0);
            $dqsSum += (float) ($r['dqs'] ?? 0.0);
            $src = (string) ($r['source'] ?? '');
            if ($src !== '') {
                $sources[$src] = true;
                $srcQualitySum += estimate_source_quality($src);
            }
            $pub = trim((string) ($r['published_at'] ?? ''));
            if ($pub !== '') {
                $ts = strtotime($pub);
                if ($ts !== false) {
                    $dated++;
                    $ageDays = max(0, (int) floor(($nowTs - $ts) / 86400));
                    if ($ageDays <= $recencyDays) {
                        $fresh++;
                    }
                }
            }
        }

        $keyFeatures = (array) ($profile['key_features'] ?? []);

        return [
            'sample_count'        => $n,
            'avg_similarity'      => $n > 0 ? round($simSum / $n, 2) : 0.0,
            'avg_dqs'             => $n > 0 ? round($dqsSum / $n, 3) : 0.0,
            'feature_match'       => estimate_sufficiency_feature_match($query, $results, $keyFeatures, (string) ($profile['category'] ?? 'generic')),
            'price_dispersion_cv' => estimate_sufficiency_price_dispersion($results),
            'recency_ratio'       => $dated > 0 ? round($fresh / $dated, 3) : null,
            'dated_count'         => $dated,
            'source_diversity'    => count($sources),
            'source_quality_avg'  => $n > 0 ? round($srcQualitySum / $n, 3) : 0.0,
        ];
    }
}

if (!function_exists('estimate_sufficiency_evaluate')) {
    /**
     * ارزیابی کفایت یک خروجی Retriever (خالص).
     *
     * @param array<string,mixed> $retrieverOutput خروجی estimate_retriever_search*
     * @param array<string,mixed> $opts {category?:string, now_ts?:int}
     * @return array<string,mixed>
     */
    function estimate_sufficiency_evaluate(array $retrieverOutput, array $opts = []): array
    {
        $category = estimate_sufficiency_category_of($retrieverOutput, $opts);
        $profile  = estimate_sufficiency_profile($category);
        $ratios   = estimate_sufficiency_low_confidence_ratios();
        $nowTs    = isset($opts['now_ts']) ? (int) $opts['now_ts'] : time();

        $profile['category'] = $category;
        $m = estimate_sufficiency_metrics($retrieverOutput, $profile, $nowTs);

        $minSamples = (int) ($profile['min_valid_samples'] ?? 5);
        $minSim     = (float) ($profile['min_avg_similarity'] ?? 55.0);
        $minDqs     = (float) ($profile['min_avg_dqs'] ?? 0.40);
        $maxCv      = (float) ($profile['max_price_dispersion_cv'] ?? 0.60);
        $minFeat    = (float) ($profile['min_feature_match'] ?? 0.50);
        $minRecency = (float) ($profile['min_recency_ratio'] ?? 0.20);
        $minDiv     = (int) ($profile['min_source_diversity'] ?? 1);
        $minSrcQ    = (float) ($profile['min_source_quality'] ?? 0.40);

        $reasons = [];
        $status  = 'sufficient';

        if ($m['sample_count'] === 0) {
            $status = 'insufficient';
            $r = (string) ($retrieverOutput['insufficient_reason'] ?? '');
            $reasons[] = $r !== '' ? ('no_samples:' . $r) : 'no_samples';
        } elseif ($m['sample_count'] < $minSamples) {
            $status = 'insufficient';
            $reasons[] = 'few_samples(' . $m['sample_count'] . '<' . $minSamples . ')';
        } else {
            // دروازه‌های کیفیت: تعداد کافی است، ولی باید «مرتبط و معتبر» هم باشد.
            $lowReasons = [];
            if ($m['avg_similarity'] < $minSim) {
                $lowReasons[] = 'low_similarity(' . $m['avg_similarity'] . '<' . $minSim . ')';
            }
            if ($m['avg_dqs'] < $minDqs) {
                $lowReasons[] = 'low_dqs(' . $m['avg_dqs'] . '<' . $minDqs . ')';
            }
            if ($m['feature_match'] !== null && $m['feature_match'] < $minFeat) {
                $lowReasons[] = 'low_feature_match(' . round((float) $m['feature_match'], 3) . '<' . $minFeat . ')';
            }
            if ($m['price_dispersion_cv'] !== null && $m['price_dispersion_cv'] > $maxCv) {
                $lowReasons[] = 'high_price_dispersion(' . round((float) $m['price_dispersion_cv'], 3) . '>' . $maxCv . ')';
            }
            if ($m['recency_ratio'] !== null && (float) $m['recency_ratio'] < $minRecency) {
                $lowReasons[] = 'stale_data(' . $m['recency_ratio'] . '<' . $minRecency . ')';
            }
            if ($m['source_diversity'] < $minDiv) {
                $lowReasons[] = 'low_source_diversity(' . $m['source_diversity'] . '<' . $minDiv . ')';
            }
            if ($m['source_quality_avg'] < $minSrcQ) {
                $lowReasons[] = 'low_source_quality(' . $m['source_quality_avg'] . '<' . $minSrcQ . ')';
            }

            if ($lowReasons !== []) {
                // تشدید به insufficient فقط برای «شباهت/تطابق فاحش‌کم» (نمونه‌های نامرتبط).
                $severelyIrrelevant = ($m['avg_similarity'] < $minSim * (float) $ratios['similarity_ratio']
                        || ($m['feature_match'] !== null && (float) $m['feature_match'] < $minFeat * (float) $ratios['feature_match_ratio']));
                $status = $severelyIrrelevant ? 'insufficient' : 'low_confidence';
                foreach ($lowReasons as $lr) {
                    $reasons[] = $lr;
                }
                if ($severelyIrrelevant) {
                    $reasons[] = 'irrelevant_samples';
                }
            }
        }

        return [
            'status'               => $status,
            'category'             => $category,
            'external_recommended' => ($status !== 'sufficient'),
            'metrics'              => $m,
            'thresholds'           => [
                'min_valid_samples'       => $minSamples,
                'min_avg_similarity'      => $minSim,
                'min_avg_dqs'             => $minDqs,
                'max_price_dispersion_cv' => $maxCv,
                'min_feature_match'       => $minFeat,
                'recency_days'            => (int) ($profile['recency_days'] ?? 60),
                'min_recency_ratio'       => $minRecency,
                'min_source_diversity'    => $minDiv,
                'min_source_quality'      => $minSrcQ,
                'key_features'            => (array) ($profile['key_features'] ?? []),
            ],
            'reasons'              => $reasons,
        ];
    }
}
