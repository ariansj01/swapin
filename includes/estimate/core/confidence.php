<?php
/**
 * سواپین — هسته‌ی موتور: Confidence Engine (مرحله ۶).
 *
 * هدف: ساخت یک معیار «اطمینان سیستم» به تخمین قیمت، با «خواندنِ» خروجی همه‌ی مراحل قبل:
 *   Retriever → Price Engine → Adjustment Engine → Data Sufficiency → External Fetch → AI Supervisor.
 *
 * اصول:
 *   - هیچ معیاری که قبلاً تولید شده «دوباره» محاسبه نمی‌شود؛ از مقادیر موجود (summary/metrics/
 *     signals) استفاده می‌شود. تنها نسبت‌های مشتق‌شده (مثل فاصله‌ی median و weighted_median،
 *     نسبت پرت، و نسبت تعدیل) که جای دیگری تولید نشده‌اند، از اعداد موجود ساخته می‌شوند.
 *   - «خالص»: بدون DB، بدون شبکه، بدون AI، بدون نوشتن. هیچ قیمتی تغییر نمی‌کند.
 *   - همه‌ی وزن‌ها/آستانه‌ها از config (core.confidence) می‌آیند؛ هیچ عددی داخل کد نیست.
 *   - امتیاز نشان‌دهنده‌ی «اطمینان سیستم» است، نه احتمال آماری؛ بنابراین با دقت درشت (عدد صحیح)
 *     گزارش می‌شود تا از «دقت کاذب» پرهیز شود.
 *
 * خروجی استاندارد (spec بخش ۴):
 *   confidence_score (0..100) | confidence_level (high/medium/low) | confidence_factors
 *   | limitations | recommended_action  +  بلوک explainability «confidence».
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

if (!function_exists('estimate_confidence_cfg')) {
    /** خواندن یک مسیر تنظیمات Confidence (زیر core.confidence). */
    function estimate_confidence_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.confidence.' . $key, $default);
    }
}

if (!function_exists('estimate_confidence_profile')) {
    /**
     * پروفایل اطمینان یک دسته = مقادیر «مشترک» + override همان دسته.
     *
     * تأکید spec: در نبود بلوک یک دسته، فقط مقادیر مشترک اعمال می‌شود و «هرگز» از ضرایب
     * دسته‌ی دیگر استفاده نمی‌شود (چون هر بلوک فقط از کلید دسته‌ی خودش خوانده می‌شود).
     *
     * @return array<string,mixed>
     */
    function estimate_confidence_profile(string $category): array
    {
        $base = [
            'category'           => $category,
            'version'            => (string) estimate_confidence_cfg('version', 'conf-1'),
            'levels'             => estimate_confidence_cfg('levels', ['high_min' => 70, 'medium_min' => 40]),
            'weights'            => estimate_confidence_cfg('weights', []),
            'group_weights'      => estimate_confidence_cfg('group_weights', []),
            'sufficiency_scores' => estimate_confidence_cfg('sufficiency_scores', []),
            'supervision_scores' => estimate_confidence_cfg('supervision_scores', []),
            'norms'              => estimate_confidence_cfg('norms', []),
            'caps'               => estimate_confidence_cfg('caps', []),
        ];

        $over = estimate_confidence_cfg('category.' . $category, []);
        if (is_array($over)) {
            foreach (['levels', 'weights', 'group_weights', 'sufficiency_scores', 'supervision_scores', 'norms', 'caps'] as $k) {
                if (isset($over[$k]) && is_array($over[$k])) {
                    $base[$k] = array_merge(is_array($base[$k]) ? $base[$k] : [], $over[$k]);
                }
            }
            if (isset($over['version'])) {
                $base['version'] = (string) $over['version'];
            }
        }

        // profile_used = همان دسته (هیچ ارث‌بری از دسته‌ی دیگر).
        $base['profile_used'] = $category;
        return $base;
    }
}

if (!function_exists('estimate_confidence_resolve_category')) {
    /** تشخیص دسته از context/opts (بدون جست‌وجوی DB). */
    function estimate_confidence_resolve_category(array $context, array $opts = []): string
    {
        if (!empty($opts['category'])) {
            return (string) $opts['category'];
        }
        if (!empty($context['category'])) {
            return (string) $context['category'];
        }
        $q = isset($context['retriever']['query']) && is_array($context['retriever']['query'])
            ? $context['retriever']['query'] : [];
        if (!empty($q['category'])) {
            return (string) $q['category'];
        }
        $sub = (string) ($q['subcategory'] ?? '');
        if ($sub !== '' && function_exists('swaapin_estimate_category_of')) {
            $cat = swaapin_estimate_category_of($sub);
            if ($cat !== null && $cat !== '') {
                return $cat;
            }
        }
        return 'generic';
    }
}

// ─────────────────────────── توابع کمکی نرمال‌سازی ───────────────────────────

if (!function_exists('estimate_confidence_clamp')) {
    function estimate_confidence_clamp(float $v, float $lo = 0.0, float $hi = 100.0): float
    {
        return max($lo, min($hi, $v));
    }
}

if (!function_exists('estimate_confidence_scale_up')) {
    /** هرچه بزرگ‌تر بهتر: v≥at100 ⇒ ۱۰۰، v≤at0 ⇒ ۰. */
    function estimate_confidence_scale_up(float $v, float $at0, float $at100): float
    {
        if ($at100 === $at0) {
            return 50.0;
        }
        return estimate_confidence_clamp(($v - $at0) / ($at100 - $at0) * 100.0);
    }
}

if (!function_exists('estimate_confidence_scale_down')) {
    /** هرچه کوچک‌تر بهتر: v≤at100 ⇒ ۱۰۰، v≥at0 ⇒ ۰. */
    function estimate_confidence_scale_down(float $v, float $at100, float $at0): float
    {
        if ($at0 === $at100) {
            return 50.0;
        }
        return estimate_confidence_clamp(($at0 - $v) / ($at0 - $at100) * 100.0);
    }
}

if (!function_exists('estimate_confidence_num')) {
    /** تبدیل به عدد معتبر؛ در غیر این صورت null. */
    function estimate_confidence_num(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }
}

// ─────────────────────────── استخراجِ معیارها از مراحل قبل ───────────────────────────

if (!function_exists('estimate_confidence_extract')) {
    /**
     * استخراجِ «فقط-خواندنیِ» معیارها از خروجی مراحل قبل، با ثبت منبع هر مقدار.
     * هیچ محاسبه‌ی سنگینی انجام نمی‌شود؛ فقط مقادیر موجود برداشته می‌شوند و چند نسبت
     * مشتق‌شده (که جای دیگری تولید نشده) از همان اعداد ساخته می‌شود.
     *
     * @param array<string,mixed> $context
     * @return array<string,?array{v:mixed,src:string}>
     */
    function estimate_confidence_extract(array $context): array
    {
        $suff = isset($context['sufficiency']) && is_array($context['sufficiency']) ? $context['sufficiency'] : [];
        $sm   = isset($suff['metrics']) && is_array($suff['metrics']) ? $suff['metrics'] : [];
        $ret  = isset($context['retriever']) && is_array($context['retriever']) ? $context['retriever'] : [];
        $rs   = isset($ret['summary']) && is_array($ret['summary']) ? $ret['summary'] : [];
        $supC = isset($context['supervisor']) && is_array($context['supervisor']) ? $context['supervisor'] : [];
        $sup  = isset($supC['supervision']) && is_array($supC['supervision']) ? $supC['supervision'] : [];
        $ss   = isset($sup['signals']) && is_array($sup['signals']) ? $sup['signals'] : [];
        $pr   = isset($context['pricing']) && is_array($context['pricing']) ? $context['pricing'] : [];
        $adj  = isset($context['adjustment']) && is_array($context['adjustment']) ? $context['adjustment'] : [];
        $ext  = isset($context['external']) && is_array($context['external']) ? $context['external'] : [];

        // اولین مقدار غیر-null از میان نامزدها.
        $pick = static function (array $cands): ?array {
            foreach ($cands as $c) {
                if (is_array($c) && array_key_exists('v', $c) && $c['v'] !== null && $c['v'] !== '') {
                    return $c;
                }
            }
            return null;
        };
        $c = static fn (mixed $v, string $src): array => ['v' => $v, 'src' => $src];
        $num = static fn (mixed $v): mixed => is_numeric($v) ? (float) $v : null;

        $out = [];

        // ── کیفیت نمونه‌ها ──
        $out['sample_count'] = $pick([
            isset($sm['sample_count']) ? $c($num($sm['sample_count']), 'sufficiency.metrics.sample_count') : null,
            isset($ss['sample_count']) ? $c($num($ss['sample_count']), 'supervisor.signals.sample_count') : null,
            isset($rs['count']) ? $c($num($rs['count']), 'retriever.summary.count') : null,
            isset($pr['input_sample_count']) ? $c($num($pr['input_sample_count']), 'pricing.input_sample_count') : null,
        ]);
        $out['valid_sample_count'] = $pick([
            isset($pr['valid_sample_count']) ? $c($num($pr['valid_sample_count']), 'pricing.valid_sample_count') : null,
            isset($ss['valid_sample_count']) ? $c($num($ss['valid_sample_count']), 'supervisor.signals.valid_sample_count') : null,
            isset($sm['sample_count']) ? $c($num($sm['sample_count']), 'sufficiency.metrics.sample_count') : null,
        ]);
        $out['avg_similarity'] = $pick([
            isset($sm['avg_similarity']) ? $c($num($sm['avg_similarity']), 'sufficiency.metrics.avg_similarity') : null,
            isset($rs['avg_similarity']) ? $c($num($rs['avg_similarity']), 'retriever.summary.avg_similarity') : null,
            isset($ss['avg_similarity']) ? $c($num($ss['avg_similarity']), 'supervisor.signals.avg_similarity') : null,
        ]);
        $out['avg_dqs'] = $pick([
            isset($sm['avg_dqs']) ? $c($num($sm['avg_dqs']), 'sufficiency.metrics.avg_dqs') : null,
            isset($rs['avg_dqs']) ? $c($num($rs['avg_dqs']), 'retriever.summary.avg_dqs') : null,
            isset($ss['avg_dqs']) ? $c($num($ss['avg_dqs']), 'supervisor.signals.avg_dqs') : null,
        ]);
        $out['feature_match'] = isset($sm['feature_match']) && $sm['feature_match'] !== null
            ? $c($num($sm['feature_match']), 'sufficiency.metrics.feature_match') : null;
        $out['source_diversity'] = isset($sm['source_diversity'])
            ? $c($num($sm['source_diversity']), 'sufficiency.metrics.source_diversity') : null;

        // ── پایداری قیمت ──
        $out['price_dispersion_cv'] = $pick([
            isset($sm['price_dispersion_cv']) ? $c($num($sm['price_dispersion_cv']), 'sufficiency.metrics.price_dispersion_cv') : null,
            isset($ss['price_dispersion_cv']) ? $c($num($ss['price_dispersion_cv']), 'supervisor.signals.price_dispersion_cv') : null,
        ]);
        $out['median_price'] = isset($pr['median_price']) ? $c($num($pr['median_price']), 'pricing.median_price') : null;
        $out['weighted_median_price'] = isset($pr['weighted_median_price'])
            ? $c($num($pr['weighted_median_price']), 'pricing.weighted_median_price') : null;
        $out['outlier_count'] = $pick([
            isset($pr['outlier_count']) ? $c($num($pr['outlier_count']), 'pricing.outlier_count') : null,
            isset($ss['outlier_count']) ? $c($num($ss['outlier_count']), 'supervisor.signals.outlier_count') : null,
        ]);
        // نسبت پرت: از supervisor.signals (اگر بود)، وگرنه نسبت مشتق‌شده از اعداد pricing.
        if (isset($ss['outlier_ratio']) && $ss['outlier_ratio'] !== null) {
            $out['outlier_ratio'] = $c((float) $ss['outlier_ratio'], 'supervisor.signals.outlier_ratio');
        } elseif (is_numeric($pr['outlier_count'] ?? null) && is_numeric($pr['input_sample_count'] ?? null) && (float) $pr['input_sample_count'] > 0) {
            $out['outlier_ratio'] = $c((float) $pr['outlier_count'] / (float) $pr['input_sample_count'], 'derived:pricing.outlier_count/input_sample_count');
        } else {
            $out['outlier_ratio'] = null;
        }
        // نسبت تعدیل: از adjustment.total_adjustment_ratio، وگرنه مشتق از base/adjusted.
        if (is_numeric($adj['total_adjustment_ratio'] ?? null)) {
            $out['adjustment_ratio'] = $c((float) $adj['total_adjustment_ratio'], 'adjustment.total_adjustment_ratio');
        } elseif (is_numeric($adj['adjusted_price'] ?? null) && is_numeric($pr['base_price'] ?? null) && (float) $pr['base_price'] > 0) {
            $out['adjustment_ratio'] = $c(((float) $adj['adjusted_price'] - (float) $pr['base_price']) / (float) $pr['base_price'], 'derived:(adjusted-base)/base');
        } else {
            $out['adjustment_ratio'] = null;
        }

        // ── کفایت داده ──
        if (isset($suff['status']) && (string) $suff['status'] !== '') {
            $out['sufficiency_status'] = $c((string) $suff['status'], 'sufficiency.status');
        } elseif (array_key_exists('insufficient_data', $pr)) {
            $out['sufficiency_status'] = $c(!empty($pr['insufficient_data']) ? 'insufficient' : 'sufficient', 'pricing.insufficient_data');
        } else {
            $out['sufficiency_status'] = null;
        }
        $out['recency_ratio'] = isset($sm['recency_ratio']) && $sm['recency_ratio'] !== null
            ? $c($num($sm['recency_ratio']), 'sufficiency.metrics.recency_ratio') : null;

        // ── داده‌ی خارجی (فقط اگر استفاده شده؛ نبودنش جریمه نیست) ──
        $extUsed = !empty($context['external_used'])
            || (isset($ext['fetched']) && is_numeric($ext['fetched']) && (float) $ext['fetched'] > 0);
        $out['external_used'] = $c($extUsed, $extUsed ? 'external.used' : 'external.not_used');
        $out['external_fetched'] = isset($ext['fetched']) ? $c($num($ext['fetched']), 'external.fetched') : null;
        $out['external_accepted'] = isset($ext['accepted']) ? $c($num($ext['accepted']), 'external.accepted') : null;

        // ── نظارت هوشمند (فقط اگر Supervisor واقعاً اجرا شده باشد) ──
        $supEnabled = !empty($sup['enabled']);
        if ($supEnabled && isset($supC['status']) && (string) $supC['status'] !== '') {
            $out['supervisor_status'] = $c((string) $supC['status'], 'supervisor.status');
            $out['supervisor_risk'] = isset($supC['risk_score']) && is_numeric($supC['risk_score'])
                ? $c((float) $supC['risk_score'], 'supervisor.risk_score') : null;
            $crit = 0;
            foreach ((array) ($supC['detected_issues'] ?? []) as $i) {
                if (is_array($i) && strtolower((string) ($i['severity'] ?? '')) === 'critical') {
                    $crit++;
                }
            }
            $out['supervisor_critical'] = $c($crit, 'derived:supervisor.detected_issues[critical].count');
        } else {
            $out['supervisor_status'] = null;
            $out['supervisor_risk'] = null;
            $out['supervisor_critical'] = null;
        }

        return $out;
    }
}

// ─────────────────────────── ساخت امتیاز گروه‌ها ───────────────────────────

if (!function_exists('estimate_confidence_build')) {
    /**
     * ساخت امتیاز ۰..۱۰۰ برای هر عامل و هر گروه.
     * عاملِ ناموجود (null) از میانگین گروه حذف و در limitations ثبت می‌شود.
     *
     * @return array{groups:array<string,?float>,factors:list<array<string,mixed>>}
     */
    function estimate_confidence_build(array $m, array $profile): array
    {
        $n   = is_array($profile['norms']) ? $profile['norms'] : [];
        $get = static fn (string $k): ?float => isset($m[$k]['v']) && is_numeric($m[$k]['v']) ? (float) $m[$k]['v'] : null;
        $src = static fn (string $k): string => (string) ($m[$k]['src'] ?? '');

        $sub = [];
        $add = static function (string $group, string $key, ?float $score, mixed $raw, string $source) use (&$sub): void {
            $sub[$group][$key] = ['score' => $score, 'raw' => $raw, 'src' => $source];
        };

        // ── کیفیت نمونه‌ها ──
        $cnt = $get('valid_sample_count');
        $add('samples', 'count', $cnt !== null ? estimate_confidence_scale_up($cnt, 0.0, (float) ($n['good_sample_count'] ?? 12)) : null, $cnt, $src('valid_sample_count'));
        $sim = $get('avg_similarity');
        $add('samples', 'similarity', $sim !== null ? estimate_confidence_clamp($sim) : null, $sim, $src('avg_similarity'));
        $dqs = $get('avg_dqs');
        $dqsFull = (float) ($n['dqs_full'] ?? 0.80);
        $add('samples', 'dqs', $dqs !== null && $dqsFull > 0 ? estimate_confidence_clamp($dqs / $dqsFull * 100.0) : null, $dqs, $src('avg_dqs'));
        $fmatch = $get('feature_match');
        $fmFull = (float) ($n['feature_match_full'] ?? 0.80);
        $add('samples', 'feature_match', $fmatch !== null && $fmFull > 0 ? estimate_confidence_clamp($fmatch / $fmFull * 100.0) : null, $fmatch, $src('feature_match'));
        $div = $get('source_diversity');
        $add('samples', 'source_diversity', $div !== null ? estimate_confidence_scale_up($div, 0.0, (float) ($n['source_div_good'] ?? 3)) : null, $div, $src('source_diversity'));

        // ── پایداری قیمت ──
        $cv = $get('price_dispersion_cv');
        $add('stability', 'dispersion', $cv !== null ? estimate_confidence_scale_down($cv, (float) ($n['dispersion_full_at'] ?? 0.10), (float) ($n['dispersion_zero_at'] ?? 0.80)) : null, $cv, $src('price_dispersion_cv'));
        $med = $get('median_price');
        $wmed = $get('weighted_median_price');
        if ($med !== null && $wmed !== null && $med > 0) {
            $gap = abs($med - $wmed) / $med;
            $add('stability', 'median_gap', estimate_confidence_scale_down($gap, 0.0, (float) ($n['median_gap_zero_at'] ?? 0.15)), round($gap, 4), 'derived:pricing.median_price,weighted_median_price');
        } else {
            $add('stability', 'median_gap', null, null, 'pricing.median_price/weighted_median_price');
        }
        $orate = $get('outlier_ratio');
        $add('stability', 'outlier', $orate !== null ? estimate_confidence_scale_down($orate, 0.0, (float) ($n['outlier_zero_at'] ?? 0.50)) : null, $orate, $src('outlier_ratio'));
        $aratio = $get('adjustment_ratio');
        $add('stability', 'adjustment', $aratio !== null ? estimate_confidence_scale_down(abs($aratio), 0.0, (float) ($n['adjust_zero_at'] ?? 0.35)) : null, $aratio, $src('adjustment_ratio'));

        // ── کفایت داده ──
        $sstatus = isset($m['sufficiency_status']['v']) ? (string) $m['sufficiency_status']['v'] : null;
        $sscores = is_array($profile['sufficiency_scores']) ? $profile['sufficiency_scores'] : [];
        $add('sufficiency', 'status', $sstatus !== null && array_key_exists($sstatus, $sscores) ? (float) $sscores[$sstatus] : null, $sstatus, $src('sufficiency_status'));
        $rec = $get('recency_ratio');
        $recFull = (float) ($n['recency_full'] ?? 0.50);
        $add('sufficiency', 'recency', $rec !== null && $recFull > 0 ? estimate_confidence_clamp($rec / $recFull * 100.0) : null, $rec, $src('recency_ratio'));
        $fetched = $get('external_fetched');
        $accepted = $get('external_accepted');
        $extUsed = !empty($m['external_used']['v']);
        if ($extUsed && $fetched !== null && $fetched > 0) {
            $add('sufficiency', 'external', estimate_confidence_clamp(($accepted ?? 0.0) / $fetched * 100.0), $fetched > 0 ? round(($accepted ?? 0.0) / $fetched, 3) : null, 'external.accepted/fetched');
        } else {
            // داده‌ی خارجی استفاده نشده ⇒ عامل «ناموجود» (نه جریمه، نه تقویت).
            $add('sufficiency', 'external', null, null, 'external.not_used');
        }

        // ── نظارت هوشمند ──
        $supStatus = isset($m['supervisor_status']['v']) ? (string) $m['supervisor_status']['v'] : null;
        $supScores = is_array($profile['supervision_scores']) ? $profile['supervision_scores'] : [];
        $add('supervision', 'status', $supStatus !== null && array_key_exists($supStatus, $supScores) ? (float) $supScores[$supStatus] : null, $supStatus, $src('supervisor_status'));
        $srisk = $get('supervisor_risk');
        $add('supervision', 'risk', $srisk !== null ? estimate_confidence_clamp(100.0 - $srisk) : null, $srisk, $src('supervisor_risk'));

        // ── ترکیب هر گروه (نرمال‌سازی وزن‌های حاضر) ──
        $gw = is_array($profile['group_weights']) ? $profile['group_weights'] : [];
        $groups = [];
        foreach ($sub as $g => $factors) {
            $w = is_array($gw[$g] ?? null) ? $gw[$g] : [];
            $numSum = 0.0;
            $wSum = 0.0;
            foreach ($factors as $k => $f) {
                if ($f['score'] === null) {
                    continue;
                }
                $fk = (float) ($w[$k] ?? 0.0);
                $numSum += $fk * (float) $f['score'];
                $wSum += $fk;
            }
            $groups[$g] = $wSum > 0.0 ? round($numSum / $wSum, 2) : null;
        }

        // ── خروجی عوامل (برای confidence_factors) ──
        $factors = [];
        foreach ($sub as $g => $items) {
            foreach ($items as $k => $f) {
                $factors[] = [
                    'key'    => $k,
                    'group'  => $g,
                    'raw'    => is_float($f['raw']) ? round($f['raw'], 4) : $f['raw'],
                    'score'  => $f['score'] !== null ? (int) round((float) $f['score']) : null,
                    'source' => $f['src'],
                ];
            }
        }

        return ['groups' => $groups, 'factors' => $factors];
    }
}

// ─────────────────────────── سقف‌ها، سطح و اقدام ───────────────────────────

if (!function_exists('estimate_confidence_apply_caps')) {
    /**
     * اعمال سقف‌های سخت (spec بخش ۴) روی امتیاز و سطح.
     *
     * @return array{score:float,max_level:?string,applied:list<string>}
     */
    function estimate_confidence_apply_caps(float $score, array $m, array $profile): array
    {
        $caps = is_array($profile['caps']) ? $profile['caps'] : [];
        $maxLevel = null;
        $applied = [];

        $capBy = static function (string $label, float $capScore, string $capLevel) use (&$score, &$maxLevel, &$applied): void {
            $score = min($score, $capScore);
            $order = ['low' => 0, 'medium' => 1, 'high' => 2];
            if ($maxLevel === null || $order[$capLevel] < $order[$maxLevel]) {
                $maxLevel = $capLevel;
            }
            $applied[] = $label;
        };

        $sstatus = isset($m['sufficiency_status']['v']) ? (string) $m['sufficiency_status']['v'] : null;
        if ($sstatus === 'insufficient') {
            $capBy('sufficiency:insufficient', (float) ($caps['insufficient_score'] ?? 30), 'low');
        } elseif ($sstatus === 'low_confidence') {
            $capBy('sufficiency:low_confidence', (float) ($caps['low_confidence_score'] ?? 60), 'medium');
        }

        $supStatus = isset($m['supervisor_status']['v']) ? (string) $m['supervisor_status']['v'] : null;
        if ($supStatus === 'rejected') {
            $capBy('supervisor:rejected', (float) ($caps['supervisor_rejected_score'] ?? 30), 'low');
        }

        $cv = isset($m['price_dispersion_cv']['v']) && is_numeric($m['price_dispersion_cv']['v'])
            ? (float) $m['price_dispersion_cv']['v'] : null;
        if ($cv !== null && $cv >= (float) ($caps['severe_dispersion_cv'] ?? 1.0)) {
            $capBy('dispersion:severe', (float) ($caps['severe_dispersion_score'] ?? 55), 'medium');
        }

        return ['score' => $score, 'max_level' => $maxLevel, 'applied' => $applied];
    }
}

if (!function_exists('estimate_confidence_level_from_score')) {
    /** تبدیل امتیاز به سطح با آستانه‌های config. */
    function estimate_confidence_level_from_score(float $score, array $levels): string
    {
        $high = (float) ($levels['high_min'] ?? 70);
        $med  = (float) ($levels['medium_min'] ?? 40);
        if ($score >= $high) {
            return 'high';
        }
        if ($score >= $med) {
            return 'medium';
        }
        return 'low';
    }
}

if (!function_exists('estimate_confidence_cap_level')) {
    /** محدودکردن سطح به سقف داده‌شده (low<medium<high). */
    function estimate_confidence_cap_level(string $level, ?string $maxLevel): string
    {
        if ($maxLevel === null) {
            return $level;
        }
        $order = ['low' => 0, 'medium' => 1, 'high' => 2];
        return $order[$level] <= $order[$maxLevel] ? $level : $maxLevel;
    }
}

if (!function_exists('estimate_confidence_action')) {
    /** تعیین اقدام پیشنهادی بر پایه‌ی سطح/امتیاز/نظارت. */
    function estimate_confidence_action(string $level, int $score, array $m, array $profile): string
    {
        $caps = is_array($profile['caps']) ? $profile['caps'] : [];
        $veryLow = (float) ($caps['very_low_score'] ?? 20);
        $supStatus = isset($m['supervisor_status']['v']) ? (string) $m['supervisor_status']['v'] : null;

        if ($score < $veryLow) {
            return 'reject';
        }
        if ($supStatus === 'rejected') {
            return 'manual_check';
        }
        if ($level === 'high') {
            $action = 'accept';
        } elseif ($level === 'medium') {
            $action = 'review';
        } else {
            $action = 'manual_check';
        }
        // Supervisor=warning حداقل «review» را الزامی می‌کند (حتی اگر داده‌ی خام قوی باشد).
        if ($supStatus === 'warning' && $action === 'accept') {
            $action = 'review';
        }
        return $action;
    }
}

if (!function_exists('estimate_confidence_limitations')) {
    /**
     * فهرست محدودیت‌ها/نکات (شفاف‌سازی این‌که چه چیزی در امتیاز لحاظ نشده).
     *
     * @return list<string>
     */
    function estimate_confidence_limitations(array $m, array $profile, array $build): array
    {
        $lim = [];
        if (!isset($m['feature_match']['v']) || $m['feature_match']['v'] === null) {
            $lim[] = 'feature_match_unavailable';
        } elseif ((float) $m['feature_match']['v'] < (float) ($profile['norms']['feature_match_full'] ?? 0.80)) {
            $lim[] = 'low_feature_match';
        }
        if (!isset($m['source_diversity']['v']) || $m['source_diversity']['v'] === null) {
            $lim[] = 'source_diversity_unavailable';
        }
        if (!isset($m['recency_ratio']['v']) || $m['recency_ratio']['v'] === null) {
            $lim[] = 'recency_unavailable';
        }
        if (($build['groups']['supervision'] ?? null) === null) {
            $lim[] = 'supervisor_inactive';
        }
        $sstatus = isset($m['sufficiency_status']['v']) ? (string) $m['sufficiency_status']['v'] : null;
        if ($sstatus === 'insufficient') {
            $lim[] = 'insufficient_data';
        } elseif ($sstatus === 'low_confidence') {
            $lim[] = 'low_confidence_data';
        }
        $cv = isset($m['price_dispersion_cv']['v']) && is_numeric($m['price_dispersion_cv']['v']) ? (float) $m['price_dispersion_cv']['v'] : null;
        $caps = is_array($profile['caps']) ? $profile['caps'] : [];
        if ($cv !== null && $cv >= (float) ($caps['severe_dispersion_cv'] ?? 1.0)) {
            $lim[] = 'high_price_dispersion';
        }
        // نبود داده‌ی خارجی فقط زمانی محدودیت است که داده‌ی داخلی هم کافی نباشد.
        $extUsed = !empty($m['external_used']['v']);
        if (!$extUsed && $sstatus !== null && $sstatus !== 'sufficient') {
            $lim[] = 'external_unavailable';
        }

        // یادآوری‌های همیشگی (شفاف‌سازی دقت کاذب و نیاز کالیبراسیون).
        $lim[] = 'score_is_system_confidence_not_probability';
        $lim[] = 'calibration_needed: thresholds/weights are initial_assumption (need real deal_prices)';
        return array_values(array_unique($lim));
    }
}

// ─────────────────────────── هماهنگ‌کننده‌ی نهایی ───────────────────────────

if (!function_exists('estimate_confidence_run')) {
    /**
     * اجرای موتور اطمینان (خالص).
     *
     * @param array<string,mixed> $context خروجی مراحل قبل: retriever/pricing/adjustment/sufficiency/external/supervisor
     * @param array<string,mixed> $opts {enabled?:bool, category?:string}
     * @return array<string,mixed>
     */
    function estimate_confidence_run(array $context, array $opts = []): array
    {
        $started = microtime(true);

        $enabled = array_key_exists('enabled', $opts)
            ? (bool) $opts['enabled']
            : (bool) estimate_confidence_cfg('enabled', true);

        $category = estimate_confidence_resolve_category($context, $opts);
        $profile  = estimate_confidence_profile($category);

        if (!$enabled) {
            return [
                'confidence_score'   => null,
                'confidence_level'   => 'unavailable',
                'confidence_factors' => [],
                'limitations'        => ['confidence_engine_disabled'],
                'recommended_action' => 'review',
                'confidence'         => [
                    'enabled'         => false,
                    'category'        => $category,
                    'profile_used'    => $profile['profile_used'],
                    'profile_version' => $profile['version'],
                    'groups'          => [],
                    'caps_applied'    => [],
                    'elapsed_ms'      => round((microtime(true) - $started) * 1000, 2),
                ],
            ];
        }

        $m     = estimate_confidence_extract($context);
        $build = estimate_confidence_build($m, $profile);

        // ترکیب گروه‌ها با وزن‌های config (نرمال‌سازی وزن‌های حاضر).
        $weights = is_array($profile['weights']) ? $profile['weights'] : [];
        $numSum = 0.0;
        $wSum   = 0.0;
        $groupOut = [];
        foreach ($weights as $g => $w) {
            $gs = $build['groups'][$g] ?? null;
            if ($gs === null) {
                continue;
            }
            $groupOut[$g] = $gs;
            $numSum += (float) $w * (float) $gs;
            $wSum += (float) $w;
        }
        $rawScore = $wSum > 0.0 ? $numSum / $wSum : 0.0;

        // سقف‌های سخت ⇒ امتیاز نهایی (عدد صحیح؛ پرهیز از دقت کاذب).
        $caps = estimate_confidence_apply_caps($rawScore, $m, $profile);
        $score = (int) round(estimate_confidence_clamp($caps['score']));
        if ($score > 100) {
            $score = 100;
        }

        $level  = estimate_confidence_level_from_score((float) $score, $profile['levels']);
        $level  = estimate_confidence_cap_level($level, $caps['max_level']);
        $action = estimate_confidence_action($level, $score, $m, $profile);

        return [
            'confidence_score'   => $score,
            'confidence_level'   => $level,
            'confidence_factors' => $build['factors'],
            'limitations'        => estimate_confidence_limitations($m, $profile, $build),
            'recommended_action' => $action,
            'confidence'         => [
                'enabled'         => true,
                'category'        => $category,
                'profile_used'    => $profile['profile_used'],
                'profile_version' => $profile['version'],
                'groups'          => array_map(static fn ($v) => $v !== null ? (int) round((float) $v) : null, $groupOut),
                'raw_score'       => round($rawScore, 2),
                'caps_applied'    => $caps['applied'],
                'inputs'          => $m,
                'elapsed_ms'      => round((microtime(true) - $started) * 1000, 2),
            ],
        ];
    }
}
