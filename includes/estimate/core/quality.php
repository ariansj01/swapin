<?php
/**
 * سواپین — هسته‌ی موتور تخمین: امتیاز کیفیت داده (توابع خالص).
 *
 * Data Quality Score بین ۰..۱ و «مستقل» از confidence تخمین قیمت است:
 *   - کیفیت داده = چقدر اطلاعات این ردیف کامل/قابل‌اعتماد است.
 *   - confidence  = چقدر به «قیمت تخمینی» اطمینان داریم.
 *
 * ماژول هر زیردسته «سیگنال‌ها» (هر کدام ۰..۱) را می‌سازد و این هسته با وزن‌های
 * config (core.data_quality.weights) ترکیب می‌کند.
 *
 * «خالص»: بدون DB/شبکه.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

if (!function_exists('estimate_data_quality_weights')) {
    /**
     * وزن‌های کیفیت داده (از config؛ پیش‌فرض ایمن اگر نبود).
     *
     * @return array<string,float>
     */
    function estimate_data_quality_weights(): array
    {
        $w = swaapin_estimate_cfg('core.data_quality.weights', []);
        return is_array($w) ? array_map('floatval', $w) : [];
    }
}

if (!function_exists('estimate_source_quality')) {
    /** امتیاز کیفیت منبع (۰..۱) از config. */
    function estimate_source_quality(string $source): float
    {
        $map = swaapin_estimate_cfg('core.data_quality.source_quality', []);
        $s = strtolower(trim($source));
        if (is_array($map) && array_key_exists($s, $map)) {
            return (float) $map[$s];
        }
        return 0.5; // منبع ناشناس
    }
}

if (!function_exists('estimate_recency_score')) {
    /**
     * تازگی آگهی (۰..۱) با کاهش نمایی بر پایه‌ی نیمه‌عمر tau (روز).
     * ageDays=null → ناشناس (امتیاز محافظه‌کارانه‌ی neutral).
     */
    function estimate_recency_score(?int $ageDays, float $tauDays): float
    {
        if ($ageDays === null) {
            return 0.5;
        }
        if ($ageDays < 0) {
            $ageDays = 0;
        }
        if ($tauDays <= 0) {
            $tauDays = 45.0;
        }
        return (float) max(0.0, min(1.0, pow(0.5, $ageDays / $tauDays)));
    }
}

if (!function_exists('estimate_data_quality_score')) {
    /**
     * ترکیب وزنی سیگنال‌ها به یک امتیاز ۰..۱.
     * وزن‌ها از config؛ اگر سیگنالی در وزن‌ها نبود نادیده گرفته می‌شود. مجموع وزن‌های
     * موجود به ۱ نرمال می‌شود تا امتیاز در بازه‌ی ۰..۱ بماند.
     *
     * @param array<string,float> $signals کلید → مقدار ۰..۱
     * @return array{score:float,signals:array<string,float>}
     */
    function estimate_data_quality_score(array $signals): array
    {
        $weights = estimate_data_quality_weights();

        $num = 0.0;
        $den = 0.0;
        $used = [];
        foreach ($weights as $k => $w) {
            if (!array_key_exists($k, $signals)) {
                continue;
            }
            $v = max(0.0, min(1.0, (float) $signals[$k]));
            $used[$k] = round($v, 4);
            $num += $w * $v;
            $den += $w;
        }
        $score = $den > 0 ? $num / $den : 0.0;
        return ['score' => (float) round(max(0.0, min(1.0, $score)), 4), 'signals' => $used];
    }
}
