<?php
/**
 * سواپین — هسته‌ی موتور تخمین: Adjustment Engine (مرحله ۳).
 *
 * هدف: تبدیل «قیمت پایه‌ی آماری» (خروجی Price Engine) به «قیمت تعدیل‌شده» بر اساس
 * ویژگی‌های واقعی کالا — بدون AI و بدون ضریب حدسی.
 *
 * معماری سه‌لایه (Multi-Category):
 *   ۱) این هسته (Core) — مشترک همه‌ی دسته‌ها: انتخاب پروفایل، اجرای قوانین، جمع تعدیل‌ها،
 *      اعتبارسنجی و Explainability. هیچ قانون اختصاصی موبایل/خودرو/املاک اینجا نیست.
 *   ۲) Profiles — `includes/estimate/profiles/<category>.php`: ویژگی‌های مؤثر، قوانین،
 *      اولویت، شرایط عدم‌اعمال و وضعیت پوشش Retriever برای هر دسته.
 *   ۳) Rules — قوانین مستقل/توسعه‌پذیر؛ «اعدادِ» ضرایب در config متمرکز است
 *      (core.adjustment.coefficients.<category>.<rule_id>) و اگر نبود، قانون اعمال نمی‌شود.
 *
 * جلوگیری از Double Adjustment:
 *   - ویژگی‌های پوشش‌داده‌شده در Retriever (retriever_covered) هرگز تعدیل نمی‌شوند.
 *   - اگر مقدار ورودی با «اجماع نمونه‌های Retriever» یکسان باشد، تعدیل انجام نمی‌شود.
 *   - ویژگی نامشخص (null/خالی) تعدیل نمی‌شود.
 *
 * «خالص»: بدون DB، بدون شبکه، بدون نوشتن. کاربر باید $itemInput (ویژگی‌های کالا) را بدهد.
 * هیچ داده‌ی حساس کاربر ذخیره نمی‌شود.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';

// ─────────────────────────────── خواندن config ───────────────────────────────

if (!function_exists('estimate_adjustment_cfg')) {
    /** خواندن یک مسیر تنظیمات Adjustment Engine (زیر core.adjustment). */
    function estimate_adjustment_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.adjustment.' . $key, $default);
    }
}

// ─────────────────────────────── بارگذاری پروفایل ───────────────────────────────

if (!function_exists('estimate_adjustment_profile_dir')) {
    /** مسیر پوشه‌ی پروفایل‌های دسته. */
    function estimate_adjustment_profile_dir(): string
    {
        return dirname(__DIR__) . '/profiles';
    }
}

if (!function_exists('estimate_adjustment_profile_path')) {
    /** مسیر فایل پروفایل یک دسته. */
    function estimate_adjustment_profile_path(string $category): string
    {
        return estimate_adjustment_profile_dir() . '/' . strtolower(trim($category)) . '.php';
    }
}

if (!function_exists('estimate_adjustment_load_profile')) {
    /**
     * بارگذاری پروفایل یک دسته (cache). اگر پروفایل نبود ⇒ پروفایل generic.
     *
     * @return array<string,mixed>
     */
    function estimate_adjustment_load_profile(string $category): array
    {
        static $cache = [];
        $slug = strtolower(trim($category));
        if ($slug === '') {
            $slug = 'generic';
        }
        if (isset($cache[$slug])) {
            return $cache[$slug];
        }

        $used = $slug;
        $path = estimate_adjustment_profile_path($slug);
        if (!is_file($path)) {
            $used = 'generic';
            $path = estimate_adjustment_profile_path('generic');
        }

        $m = is_file($path) ? require $path : null;
        if (!is_array($m)) {
            $m = ['category' => 'generic', 'version' => 'adj-generic-fallback', 'retriever_covered' => [], 'rules' => []];
        }
        $m['category']          = (string) ($m['category'] ?? $used);
        $m['version']           = (string) ($m['version'] ?? 'adj-unknown');
        $m['retriever_covered'] = array_values(array_unique(array_map('strval', (array) ($m['retriever_covered'] ?? []))));
        $m['rules']             = is_array($m['rules'] ?? null) ? array_values($m['rules']) : [];
        $m['checks']            = is_array($m['checks'] ?? null) ? array_values($m['checks']) : [];
        $m['_requested']        = $slug;
        $m['_profile_used']     = $used;

        return $cache[$slug] = $m;
    }
}

if (!function_exists('estimate_adjustment_resolve_category')) {
    /** تعیین دسته: صریح → از زیردسته (config) → generic. */
    function estimate_adjustment_resolve_category(string $subcategory, ?string $explicit = null): string
    {
        $explicit = strtolower(trim((string) $explicit));
        if ($explicit !== '') {
            return $explicit;
        }
        if ($subcategory !== '' && function_exists('swaapin_estimate_category_of')) {
            $cat = swaapin_estimate_category_of(strtolower(trim($subcategory)));
            if (is_string($cat) && $cat !== '') {
                return $cat;
            }
        }
        return 'generic';
    }
}

// ───────────────────────────── خواندن مقدار ویژگی ─────────────────────────────

if (!function_exists('estimate_adjustment_feature_value')) {
    /**
     * خواندن مقدار یک ویژگی از ورودی کالا.
     * ابتدا `features` سپس کلید سطح‌بالا (راحتی فراخوان). نبود → null.
     */
    function estimate_adjustment_feature_value(array $input, string $feature): mixed
    {
        $keys = [$feature];
        // سازگاری نام متراژ: موتور جدید `area` است؛ داده/تست قدیمی `area_m2`.
        if ($feature === 'area') {
            $keys[] = 'area_m2';
        } elseif ($feature === 'area_m2') {
            $keys[] = 'area';
        }
        foreach ($keys as $k) {
            if (isset($input['features']) && is_array($input['features']) && array_key_exists($k, $input['features'])) {
                $v = $input['features'][$k];
                if ($v !== null && $v !== '') {
                    return $v;
                }
            }
            if (array_key_exists($k, $input) && $input[$k] !== null && $input[$k] !== '') {
                return $input[$k];
            }
        }
        return null;
    }
}

if (!function_exists('estimate_adjustment_consensus')) {
    /**
     * «اجماع» یک ویژگی در نمونه‌های Retriever (برای جلوگیری از تعدیل دوباره).
     * عددی → میانه؛ غیرعددی → مقدار غالب. نبود داده → null.
     *
     * @param list<array<string,mixed>> $samples
     */
    function estimate_adjustment_consensus(array $samples, string $feature): mixed
    {
        $vals = [];
        foreach ($samples as $s) {
            if (!is_array($s)) {
                continue;
            }
            $v = estimate_adjustment_feature_value($s, $feature);
            if ($v === null || $v === '') {
                continue;
            }
            $vals[] = $v;
        }
        if ($vals === []) {
            return null;
        }
        $allNum = true;
        foreach ($vals as $v) {
            if (!is_numeric($v)) {
                $allNum = false;
                break;
            }
        }
        if ($allNum) {
            $nums = array_map('floatval', $vals);
            sort($nums, SORT_NUMERIC);
            return $nums[intdiv(count($nums) - 1, 2)];
        }
        $counts = array_count_values(array_map('strval', $vals));
        arsort($counts);
        return array_key_first($counts);
    }
}

if (!function_exists('estimate_adjustment_equivalent')) {
    /** آیا دو مقدار «تفاوت مؤثر» ندارند؟ (عددی با تلورانس نسبی؛ غیرعددی برابر متنی). */
    function estimate_adjustment_equivalent(mixed $a, mixed $b, float $tol): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            $x = (float) $a;
            $y = (float) $b;
            if (abs($y) < 1e-9) {
                return abs($x) < 1e-9;
            }
            return abs($x - $y) / abs($y) <= $tol;
        }
        return mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
    }
}

if (!function_exists('estimate_adjustment_to_bool')) {
    /** تبدیل مقادیر رایج به bool؛ ناشناخته → null. */
    function estimate_adjustment_to_bool(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return ((float) $v) > 0;
        }
        $s = mb_strtolower(trim((string) $v));
        if (in_array($s, ['true', '1', 'yes', 'y', 'دارد', 'بله', 'آری', 'رجیستر', 'registered'], true)) {
            return true;
        }
        if (in_array($s, ['false', '0', 'no', 'n', 'ندارد', 'خیر', 'بدون'], true)) {
            return false;
        }
        return null;
    }
}

// ─────────────────────────── ارزیابی یک قاعده‌ی تعدیل ───────────────────────────

if (!function_exists('estimate_adjustment_eval_rule')) {
    /**
     * ارزیابی یک قاعده و برگرداندن نسبت تعدیل (یا مبلغ).
     *
     * انواع (type):
     *   scale        : {reference:number, per_unit:number, direction:higher_is_better|lower_is_better, clamp?}
     *   category     : {map:{value:ratio}, default?:number}
     *   boolean      : {true:ratio, false:ratio}
     *   count_amount : {items:string[], per_item_toman:number, sign?:+1|-1}
     *
     * @param array<string,mixed> $params
     * @return array{ok:bool,delta_ratio?:float,delta_amount?:float,reason?:string}
     */
    function estimate_adjustment_eval_rule(string $type, mixed $val, array $params): array
    {
        switch ($type) {
            case 'scale':
                if (!is_numeric($val)) {
                    return ['ok' => false, 'reason' => 'not_numeric'];
                }
                $ref = $params['reference'] ?? null;
                if (!is_numeric($ref)) {
                    return ['ok' => false, 'reason' => 'no_reference'];
                }
                $per = (float) ($params['per_unit'] ?? 0.0);
                if ($per === 0.0) {
                    return ['ok' => false, 'reason' => 'no_coefficient'];
                }
                $diff = (float) $val - (float) $ref;
                if ((string) ($params['direction'] ?? 'higher_is_better') === 'lower_is_better') {
                    $diff = -$diff;
                }
                return ['ok' => true, 'delta_ratio' => $diff * $per];

            case 'category':
                $map = $params['map'] ?? null;
                if (!is_array($map) || $map === []) {
                    return ['ok' => false, 'reason' => 'no_coefficient'];
                }
                $key = mb_strtolower(trim((string) $val));
                if (array_key_exists($key, $map)) {
                    return ['ok' => true, 'delta_ratio' => (float) $map[$key]];
                }
                if (array_key_exists('default', $params)) {
                    return ['ok' => true, 'delta_ratio' => (float) $params['default']];
                }
                return ['ok' => false, 'reason' => 'value_not_in_map'];

            case 'boolean':
                $b = is_bool($val) ? $val : estimate_adjustment_to_bool($val);
                if ($b === null) {
                    return ['ok' => false, 'reason' => 'not_boolean'];
                }
                $key = $b ? 'true' : 'false';
                if (!array_key_exists($key, $params)) {
                    return ['ok' => false, 'reason' => 'no_coefficient'];
                }
                return ['ok' => true, 'delta_ratio' => (float) $params[$key]];

            case 'count_amount':
                $items = $params['items'] ?? [];
                $per = (float) ($params['per_item_toman'] ?? 0.0);
                if (!is_array($items) || $items === [] || $per === 0.0) {
                    return ['ok' => false, 'reason' => 'no_coefficient'];
                }
                $list = is_array($val) ? $val : array_map('trim', explode(',', (string) $val));
                $norm = array_map(static fn ($x): string => mb_strtolower(trim((string) $x)), $list);
                $wanted = array_map(static fn ($x): string => mb_strtolower(trim((string) $x)), $items);
                $count = count(array_intersect($wanted, $norm));
                if ($count === 0) {
                    return ['ok' => true, 'delta_ratio' => 0.0];
                }
                $sign = ((float) ($params['sign'] ?? 1.0)) >= 0 ? 1.0 : -1.0;
                return ['ok' => true, 'delta_amount' => $sign * $count * $per];

            default:
                return ['ok' => false, 'reason' => 'unknown_rule_type'];
        }
    }
}

// ─────────────────────────────── بررسی‌های سازگاری ───────────────────────────────

if (!function_exists('estimate_adjustment_check_price_per_m2')) {
    /**
     * سازگاری «قیمت کل ↔ قیمت هر مترمربع» (املاک): خروجی فقط برای warning است.
     *
     * @param array<string,mixed> $input
     * @return array{ok:bool,warning?:string,expected_ppm?:int,input_ppm?:int}
     */
    function estimate_adjustment_check_price_per_m2(array $input, float $base, float $tol): array
    {
        $ppm  = estimate_adjustment_feature_value($input, 'price_per_m2');
        $area = estimate_adjustment_feature_value($input, 'area');
        if (!is_numeric($area)) {
            $area = estimate_adjustment_feature_value($input, 'area_m2');
        }
        if (!is_numeric($ppm) || !is_numeric($area) || (float) $area <= 0.0 || $base <= 0.0) {
            return ['ok' => true]; // داده‌ی کافی نیست ⇒ بدون هشدار
        }
        $expected = $base / (float) $area;
        $denom = max(1.0, $expected);
        if (abs((float) $ppm - $expected) / $denom > $tol) {
            return [
                'ok'            => false,
                'warning'       => 'price_per_m2_mismatch',
                'expected_ppm'  => (int) round($expected),
                'input_ppm'     => (int) $ppm,
            ];
        }
        return ['ok' => true];
    }
}

// ───────────────────────────── هماهنگ‌کننده (ورودی) ─────────────────────────────

if (!function_exists('estimate_adjustment_engine_calculate')) {
    /**
     * ورودی: خروجی Price Engine (`$pricing`) + ویژگی‌های کالا (`$itemInput`).
     * خروجی: قیمت تعدیل‌شده + گزارش کامل تعدیل‌ها.
     *
     * @param array<string,mixed> $pricing   خروجی estimate_price_engine_calculate
     * @param array<string,mixed> $itemInput {subcategory, category?, features{...}}
     * @param array<string,mixed> $opts      {samples?:list<array>, coefficients?:array<string,array>}
     * @return array<string,mixed>
     */
    function estimate_adjustment_engine_calculate(array $pricing, array $itemInput, array $opts = []): array
    {
        $started = microtime(true);
        $warnings = [];
        $applied = [];
        $skipped = [];

        $subcategory = (string) ($itemInput['subcategory'] ?? '');
        $category    = estimate_adjustment_resolve_category($subcategory, $itemInput['category'] ?? null);
        $profile     = estimate_adjustment_load_profile($category);

        // جایگزینی پروفایل (اختیاری) — قرینه‌ی `opts['coefficients']`، فقط برای تست/سناریوهای خاص.
        // هیچ‌کدام از قوانین واقعی را تغییر نمی‌دهد؛ تنها مسیر اجرای هسته یکسان می‌ماند.
        if (isset($opts['profile']) && is_array($opts['profile'])) {
            $ov = $opts['profile'];
            $profile = [
                'category'          => (string) ($ov['category'] ?? $profile['category']),
                'version'           => (string) ($ov['version'] ?? $profile['version']),
                'retriever_covered' => array_values(array_map('strval', (array) ($ov['retriever_covered'] ?? []))),
                'rules'             => is_array($ov['rules'] ?? null) ? array_values($ov['rules']) : [],
                'checks'            => is_array($ov['checks'] ?? null) ? array_values($ov['checks']) : [],
                '_requested'        => $category,
                '_profile_used'     => (string) ($ov['category'] ?? $profile['_profile_used'] ?? $category),
            ];
        }

        $profileCat  = (string) $profile['category'];
        $profileUsed = (string) ($profile['_profile_used'] ?? $profileCat);
        $version     = (string) $profile['version'];

        $base    = $pricing['base_price'] ?? null;
        $base    = is_numeric($base) ? (float) $base : null;
        $currency = (string) ($pricing['currency'] ?? estimate_adjustment_cfg('currency', 'IRT'));

        $limits   = estimate_adjustment_cfg('limits', []);
        $limits   = is_array($limits) ? $limits : [];
        $enabled  = (bool) estimate_adjustment_cfg('enabled', true);
        $minBase  = (float) estimate_adjustment_cfg('min_base_price', 1);
        $tol      = (float) estimate_adjustment_cfg('consensus_tolerance', 0.02);

        $methodBase = 'adjustment:' . $profileCat . '@' . $version;

        // helper: ساخت رکورد skip
        $mkSkip = static function (string $id, string $feature, string $label, string $reason, mixed $val = null): array {
            return [
                'rule_id' => $id, 'feature' => $feature, 'label' => $label,
                'input_value' => $val, 'reason' => $reason, 'source_basis' => '',
            ];
        };

        // خروجی no-op (بدون تعدیل).
        $noop = static function (string $reason) use (&$warnings, $base, $currency, $category, $profileUsed, $version, $methodBase, $applied, $skipped, $subcategory, $started): array {
            $warnings[] = $reason;
            $baseInt = $base === null ? null : (int) round($base);
            return [
                'base_price'              => $baseInt,
                'adjusted_price'          => $baseInt,
                'total_adjustment'        => 0,
                'total_adjustment_ratio'  => 0.0,
                'applied_adjustments'     => $applied,
                'skipped_adjustments'     => $skipped,
                'adjustment_reasons'      => array_values(array_unique($warnings)),
                'category'                => $category,
                'profile_used'            => $profileUsed,
                'profile_version'         => $version,
                'subcategory'             => $subcategory,
                'currency'                => $currency,
                'warnings'                => array_values(array_unique($warnings)),
                'calculation_method'      => $methodBase . ' | no-op',
                'elapsed_ms'              => round((microtime(true) - $started) * 1000, 3),
                'explain'                 => [
                    'reason' => $reason, 'applied_count' => 0, 'skipped_count' => 0, 'limits' => [],
                ],
            ];
        };

        if (!$enabled) {
            return $noop('adjustment_disabled');
        }
        if ($base === null || $base < $minBase) {
            return $noop('invalid_base_price');
        }
        // اگر Price Engine وضعیت ناکافی داده برگردانده، تعدیل بی‌معناست.
        if (!empty($pricing['insufficient_data'])) {
            return $noop('base_insufficient_data');
        }

        $samples = isset($opts['samples']) && is_array($opts['samples']) ? $opts['samples'] : [];
        $covered = $profile['retriever_covered'];
        $consensusCache = [];

        $totalRatioRaw = 0.0;

        foreach ($profile['rules'] as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $id      = (string) ($rule['id'] ?? '');
            $feature = (string) ($rule['feature'] ?? $id);
            $label   = (string) ($rule['label'] ?? $feature);
            $type    = (string) ($rule['type'] ?? 'scale');

            // ۱) جلوگیری از Double Adjustment: ویژگی‌های پوشش‌داده‌شده در Retriever.
            if (in_array($feature, $covered, true)) {
                $skipped[] = $mkSkip($id, $feature, $label, 'double_adjustment:retriever_covered');
                continue;
            }

            // ۲) ویژگی نامشخص ⇒ بدون تعدیل.
            $val = estimate_adjustment_feature_value($itemInput, $feature);
            if ($val === null || $val === '') {
                $skipped[] = $mkSkip($id, $feature, $label, 'unknown_input', $val);
                continue;
            }

            // ۳) ضریب: override (تست) → config. نبود ⇒ بدون تعدیل (ضریب ساختگی ممنوع).
            $params = null;
            if (isset($opts['coefficients'][$id]) && is_array($opts['coefficients'][$id])) {
                $params = $opts['coefficients'][$id];
            } else {
                $all = estimate_adjustment_cfg('coefficients.' . $profileCat, []);
                if (is_array($all) && isset($all[$id]) && is_array($all[$id])) {
                    $params = $all[$id];
                }
            }
            if ($params === null || $params === []) {
                $skipped[] = $mkSkip($id, $feature, $label, 'no_coefficient', $val);
                continue;
            }

            // ۴) جلوگیری از Double Adjustment: یکسان بودن با اجماع نمونه‌ها.
            if (!array_key_exists($feature, $consensusCache)) {
                $consensusCache[$feature] = estimate_adjustment_consensus($samples, $feature);
            }
            $cons = $consensusCache[$feature];
            if ($cons !== null && estimate_adjustment_equivalent($val, $cons, $tol)) {
                $skipped[] = $mkSkip($id, $feature, $label, 'no_difference:consensus', $val);
                continue;
            }

            // ۵) ارزیابی.
            $eval = estimate_adjustment_eval_rule($type, $val, $params);
            if (($eval['ok'] ?? false) !== true) {
                $skipped[] = $mkSkip($id, $feature, $label, (string) ($eval['reason'] ?? 'not_evaluable'), $val);
                continue;
            }

            // نسبت تعدیل (از ratio یا amount/base).
            if (isset($eval['delta_amount'])) {
                $deltaRatio = $base > 0 ? ((float) $eval['delta_amount'] / $base) : 0.0;
            } else {
                $deltaRatio = (float) ($eval['delta_ratio'] ?? 0.0);
            }

            if ($deltaRatio === 0.0) {
                $skipped[] = $mkSkip($id, $feature, $label, 'zero_effect', $val);
                continue;
            }

            // clamp در سطح قاعده.
            if (!empty($rule['clamp']) && isset($params['clamp']) && is_array($params['clamp'])) {
                $c = $params['clamp'];
                $before = $deltaRatio;
                if (isset($c['min'])) {
                    $deltaRatio = max((float) $c['min'], $deltaRatio);
                }
                if (isset($c['max'])) {
                    $deltaRatio = min((float) $c['max'], $deltaRatio);
                }
                if ($deltaRatio !== $before) {
                    $warnings[] = 'clamped_rule:' . $id;
                }
            }

            $totalRatioRaw += $deltaRatio;
            $deltaAmount = (int) round($base * $deltaRatio);
            $applied[] = [
                'rule_id'      => $id,
                'feature'      => $feature,
                'label'        => $label,
                'type'         => $type,
                'input_value'  => $val,
                'delta_ratio'  => round($deltaRatio, 6),
                'delta_amount' => $deltaAmount,
                'direction'    => $deltaRatio > 0 ? 'up' : 'down',
                'reason'       => $deltaRatio > 0
                    ? 'ویژگی بالاتر از مبنای تعدیل ⇒ افزایش قیمت'
                    : 'ویژگی پایین‌تر از مبنای تعدیل ⇒ کاهش قیمت',
                'source_basis' => (string) ($params['basis'] ?? ''),
            ];
        }

        // ۶) محدودیت‌های کل.
        $maxUp   = (float) ($limits['max_total_up'] ?? 0.35);
        $maxDown = (float) ($limits['max_total_down'] ?? 0.35);
        $totalRatio = min($maxUp, max(-$maxDown, $totalRatioRaw));
        if (abs($totalRatio - $totalRatioRaw) > 1e-9) {
            $warnings[] = 'clamped_total_adjustment';
        }

        $adjusted = $base * (1.0 + $totalRatio);

        // محافظت نسبت قیمت نهایی.
        $minRatio = (float) ($limits['min_price_ratio'] ?? 0.30);
        $maxRatio = (float) ($limits['max_price_ratio'] ?? 3.00);
        if ($adjusted < $base * $minRatio) {
            $adjusted = $base * $minRatio;
            $warnings[] = 'clamped_min_price';
        } elseif ($adjusted > $base * $maxRatio) {
            $adjusted = $base * $maxRatio;
            $warnings[] = 'clamped_max_price';
        }

        // ۷) بررسی‌های سازگاری پروفایل (بدون تعدیل؛ فقط warning).
        foreach ($profile['checks'] as $check) {
            if ($check === 'price_per_m2_consistency') {
                $chk = estimate_adjustment_check_price_per_m2($itemInput, $base, $tol);
                if (($chk['ok'] ?? true) === false) {
                    $warnings[] = (string) ($chk['warning'] ?? 'consistency_warning');
                }
            }
        }

        $baseInt     = (int) round($base);
        $adjustedInt = (int) round($adjusted);
        $totalAdj    = $adjustedInt - $baseInt;

        $reasons = [];
        foreach ($applied as $a) {
            $reasons[] = sprintf(
                '%s: %s (%.2f%%)',
                $a['label'],
                $a['direction'] === 'up' ? 'افزایش' : 'کاهش',
                abs($a['delta_ratio']) * 100
            );
        }

        $method = $methodBase . ' | applied=' . count($applied) . '/' . count($profile['rules']);

        return [
            // ── خروجی استاندارد (spec بخش ۷) ──
            'base_price'             => $baseInt,
            'adjusted_price'         => $adjustedInt,
            'total_adjustment'       => $totalAdj,
            'total_adjustment_ratio' => round($totalRatio, 6),
            'applied_adjustments'    => $applied,
            'skipped_adjustments'    => $skipped,
            'adjustment_reasons'     => $reasons,
            'category'               => $category,
            'profile_used'           => $profileUsed,
            'profile_version'        => $version,
            'subcategory'            => $subcategory,
            'currency'               => $currency,
            'warnings'               => array_values(array_unique($warnings)),
            'calculation_method'     => $method,

            // ── Explainability ──
            'explain' => [
                'category_requested'   => $category,
                'profile_used'         => $profileUsed,
                'profile_version'      => $version,
                'retriever_covered'    => $covered,
                'rules_total'          => count($profile['rules']),
                'applied_count'        => count($applied),
                'skipped_count'        => count($skipped),
                'total_ratio_raw'      => round($totalRatioRaw, 6),
                'total_ratio_clamped'  => round($totalRatio, 6),
                'limits'               => $limits,
                'checks'               => $profile['checks'],
                'samples_used'         => count($samples),
            ],
            'elapsed_ms' => round((microtime(true) - $started) * 1000, 3),
        ];
    }
}
