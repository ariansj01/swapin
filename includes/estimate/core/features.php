<?php
/**
 * سواپین — هسته‌ی موتور تخمین: موتور ویژگی‌های دسته‌بندی (Category Feature Engine).
 *
 * هدف (مرحله ۲): تعریف، ارزیابی و تطبیق ویژگی‌های تخصصی هر دسته‌بندی.
 * این موتور به DQS، Retriever و Adjustment کمک می‌کند تا با ویژگی‌ها به‌صورت تخصصی برخورد کنند.
 *
 * وظایف:
 *   - استخراج ویژگی‌های یک دسته بر اساس وزن‌ها و گروه‌های تعریف‌شده در config.
 *   - محاسبه امتیاز کامل بودن (Completeness) تخصصی برای هر دسته.
 *   - شناسایی اطلاعات ناقص (Mandatory vs Optional).
 *   - محاسبه امتیاز تطابق ویژگی‌ها بین دو کالا (Feature Match Score).
 *
 * اصول:
 *   - تمام تنظیمات (وزن‌ها، گروه‌ها، فیلدهای اجباری) در config.php متمرکز است.
 *   - این ماژول «خالص» است: بدون DB، بدون شبکه.
 *   - وزن ویژگی‌ها درصد افزایش/کاهش قیمت نیست؛ فقط اهمیت ارزیابی است.
 *   - نبود مقدار ≠ عدم تطابق؛ گروه بدون دادهٔ قابل‌مقایسه وارد مخرج نمی‌شود.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

if (!function_exists('estimate_features_cfg')) {
    /** خواندن تنظیمات ویژگی‌های یک دسته. */
    function estimate_features_cfg(string $category, string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.category_defaults.' . $category . '.' . $key, $default);
    }
}

if (!function_exists('estimate_features_get_weights')) {
    /** دریافت وزن‌های ویژگی‌های یک دسته. @return array<string,float> */
    function estimate_features_get_weights(string $category): array
    {
        $w = estimate_features_cfg($category, 'feature_weights', []);
        return is_array($w) ? array_map('floatval', $w) : [];
    }
}

if (!function_exists('estimate_features_get_groups')) {
    /** دریافت گروه‌بندی ویژگی‌های یک دسته. @return array<string,list<string>> */
    function estimate_features_get_groups(string $category): array
    {
        $g = estimate_features_cfg($category, 'feature_groups', []);
        return is_array($g) ? $g : [];
    }
}

if (!function_exists('estimate_features_get_mandatory')) {
    /** دریافت فیلدهای اجباری یک دسته. @return list<string> */
    function estimate_features_get_mandatory(string $category): array
    {
        $m = estimate_features_cfg($category, 'mandatory_features', []);
        return is_array($m) ? array_map('strval', $m) : [];
    }
}

if (!function_exists('estimate_features_present')) {
    /** آیا مقدار ویژگی «موجود» است؟ (خالی/null/false = نبود) */
    function estimate_features_present(mixed $val): bool
    {
        return $val !== null && $val !== '' && $val !== false;
    }
}

if (!function_exists('estimate_features_evaluate_completeness')) {
    /**
     * ارزیابی کامل بودن ویژگی‌های یک کالا بر اساس وزن‌های دسته.
     *
     * @param string $category اسلاگ دسته
     * @param array<string,mixed> $features ویژگی‌های کالا (کلید => مقدار)
     * @return array{score:float, missing_mandatory:list<string>, group_scores:array<string,float>}
     */
    function estimate_features_evaluate_completeness(string $category, array $features): array
    {
        $weights = estimate_features_get_weights($category);
        $groups  = estimate_features_get_groups($category);
        $mandatory = estimate_features_get_mandatory($category);

        if ($weights === [] || $groups === []) {
            return ['score' => 0.0, 'missing_mandatory' => [], 'group_scores' => []];
        }

        $missingMandatory = [];
        foreach ($mandatory as $field) {
            if (!estimate_features_present($features[$field] ?? null)) {
                $missingMandatory[] = $field;
            }
        }

        $groupScores = [];
        $totalScore = 0.0;
        $totalWeight = 0.0;

        foreach ($weights as $groupName => $weight) {
            $groupFields = $groups[$groupName] ?? [];
            if (!is_array($groupFields) || $groupFields === []) {
                continue;
            }

            $hit = 0;
            foreach ($groupFields as $field) {
                if (estimate_features_present($features[(string) $field] ?? null)) {
                    $hit++;
                }
            }

            $groupScore = count($groupFields) > 0 ? $hit / count($groupFields) : 0.0;
            $groupScores[$groupName] = (float) round($groupScore, 4);

            $totalScore += $groupScore * (float) $weight;
            $totalWeight += (float) $weight;
        }

        $finalScore = $totalWeight > 0 ? $totalScore / $totalWeight : 0.0;

        return [
            'score' => (float) round($finalScore, 4),
            'missing_mandatory' => $missingMandatory,
            'group_scores' => $groupScores,
        ];
    }
}

if (!function_exists('estimate_features_match_score')) {
    /**
     * محاسبه امتیاز تطابق بین دو کالا بر اساس ویژگی‌های دسته.
     *
     * @param string $category اسلاگ دسته
     * @param array<string,mixed> $item1 ویژگی‌های کالای اول (معمولاً ورودی کاربر)
     * @param array<string,mixed> $item2 ویژگی‌های کالای دوم (معمولاً نمونه بازار)
     * @return array{score:float, matches:array<string,float>}
     */
    function estimate_features_match_score(string $category, array $item1, array $item2): array
    {
        $weights = estimate_features_get_weights($category);
        $groups  = estimate_features_get_groups($category);

        if ($weights === [] || $groups === []) {
            return ['score' => 0.0, 'matches' => []];
        }

        $groupMatches = [];
        $totalScore = 0.0;
        $totalWeight = 0.0;

        foreach ($weights as $groupName => $weight) {
            $groupFields = $groups[$groupName] ?? [];
            if (!is_array($groupFields) || $groupFields === []) {
                continue;
            }

            $matchSum = 0.0;
            $comparableCount = 0;

            foreach ($groupFields as $field) {
                $v1 = $item1[(string) $field] ?? null;
                $v2 = $item2[(string) $field] ?? null;
                if (!estimate_features_present($v1) || !estimate_features_present($v2)) {
                    continue;
                }
                $comparableCount++;
                if (is_numeric($v1) && is_numeric($v2)) {
                    $diff = abs((float) $v1 - (float) $v2);
                    $max = max(1.0, abs((float) $v1), abs((float) $v2));
                    $matchSum += max(0.0, 1.0 - ($diff / $max));
                } else {
                    $a = mb_strtolower(trim((string) $v1));
                    $b = mb_strtolower(trim((string) $v2));
                    $matchSum += ($a === $b) ? 1.0 : 0.0;
                }
            }

            $groupMatch = $comparableCount > 0 ? $matchSum / $comparableCount : 0.0;
            $groupMatches[$groupName] = (float) round($groupMatch, 4);

            if ($comparableCount > 0) {
                $totalScore += $groupMatch * (float) $weight;
                $totalWeight += (float) $weight;
            }
        }

        $finalScore = $totalWeight > 0 ? $totalScore / $totalWeight : 0.0;

        return [
            'score' => (float) round($finalScore, 4),
            'matches' => $groupMatches,
        ];
    }
}
