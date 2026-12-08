<?php
/**
 * سواپین — normalizer زیردسته‌ی موبایل.
 *
 * قرارداد: estimate_mobile_normalize(array $row): array
 *   ورودی : ردیف پاک‌شده (خروجی cleaner). اگر item_type نداشته باشد، classifier اجرا می‌شود.
 *   خروجی : فیلدهای کانونیک پرشده + features_json اختصاصی زیردسته + کلیدها و امتیازها.
 *
 * مسئولیت‌ها:
 *   - نگاشت attributes خام (شامل «حافظهٔ داخلی» با ZWNJ) به فیلدهای کانونیک.
 *   - تفکیک برند/مدل و ساخت مدل کانونیک (بدون ظرفیت/RAM).
 *   - تفکیک «ظرفیت حافظه» و «RAM» (RAM فقط با ذکر صریح؛ هرگز حدس نزن).
 *   - ساخت dedup_key/cross_dup_key، امتیاز کیفیت داده و وضعیت unknown.
 *
 * «خالص»: بدون DB/شبکه.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/text.php';
require_once dirname(__DIR__, 2) . '/core/canonical.php';
require_once dirname(__DIR__, 2) . '/core/dedup.php';
require_once dirname(__DIR__, 2) . '/core/quality.php';
require_once dirname(__DIR__, 2) . '/config.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/cleaner.php';
require_once __DIR__ . '/classifier.php';

if (!function_exists('estimate_mobile_normalize')) {
    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    function estimate_mobile_normalize(array $row): array
    {
        $cfg = static fn (string $key, mixed $def = null): mixed
            => swaapin_estimate_cfg('subcategories.mobile.' . $key, $def);

        $titleNorm = (string) ($row['title_norm'] ?? estimate_text_normalize((string) ($row['title'] ?? '')));
        $attrs     = isset($row['attrs']) && is_array($row['attrs']) ? $row['attrs'] : [];

        // ── نگاشت attributes → فیلدهای کانونیک / features ──
        $canonical = [
            'brand' => null, 'model' => null, 'variant' => null, 'storage_gb' => null,
            'ram_gb' => null, 'battery_health' => null, 'body_condition' => null,
            'registered' => null, 'warranty' => null, 'region_version' => null,
            'is_original' => null, 'city' => null,
        ];
        $features = [];
        foreach ($attrs as $rawKey => $rawVal) {
            if (!is_scalar($rawVal)) {
                continue;
            }
            $normKey = estimate_text_normalize((string) $rawKey);

            // کلید ویژه (خارج از attributes_map): اصالت برند → is_original.
            if ($normKey === estimate_text_normalize('اصالت برند')) {
                $canonical['is_original'] = estimate_mobile_attr_bool($rawVal);
                continue;
            }
            $spec = estimate_mobile_attribute_lookup((string) $rawKey);
            if ($spec === null) {
                continue;
            }
            $field = $spec['field'];
            $target = $spec['target'] ?? 'canonical';
            if ($target === 'features') {
                $features[$field] = (string) $rawVal;
                continue;
            }
            if (array_key_exists($field, $canonical) && $canonical[$field] === null) {
                $canonical[$field] = estimate_mobile_attr_cast($rawVal, $spec['cast']);
            }
        }
        // شهر از ردیف خام (اگر در attrs نبود)
        if ($canonical['city'] === null && isset($row['city'])) {
            $canonical['city'] = (string) $row['city'];
        }

        // ── برند/مدل ──
        $brandMap = (array) $cfg('brand_canonical', []);
        $stopwords = array_map('strval', (array) $cfg('model_stopwords', []));
        $units = (array) $cfg('storage_units', []);
        $capacityVals = array_map('intval', (array) $cfg('storage_capacity_values', [32, 64, 128, 256, 512]));

        $brandKey = estimate_mobile_brand_lookup(
            (string) ($canonical['brand'] ?? '') . ' ' . (string) ($canonical['model'] ?? ''),
            $brandMap
        );
        if ($brandKey === null) {
            $brandKey = estimate_mobile_brand_lookup($titleNorm, $brandMap);
        }

        $modelText = trim((string) ($canonical['model'] ?? ''));
        if ($modelText === '') {
            $modelText = $titleNorm;
        }
        $modelClean = estimate_mobile_model_clean(
            $modelText,
            $brandMap,
            $stopwords,
            $capacityVals,
            (string) $cfg('storage_pattern_regex', ''),
            (array) $cfg('model_token_canonical', []),
            (array) $cfg('ram_keywords', [])
        );

        $canonKey = estimate_canonical_model_key((string) ($brandKey ?? ''), $modelClean);

        // ── ظرفیت حافظه ──
        $storageGb = is_int($canonical['storage_gb']) ? $canonical['storage_gb'] : null;
        $storageFromText = estimate_mobile_parse_storage($modelText . ' ' . $titleNorm, $units, $capacityVals);
        if ($storageGb === null) {
            $storageGb = $storageFromText;
        }

        // ── RAM (فقط با ذکر صریح: از attributes یا متن؛ هرگز حدس نزن) ──
        $ramGb = is_int($canonical['ram_gb']) ? $canonical['ram_gb'] : null;
        if ($ramGb === null) {
            $ramGb = estimate_mobile_parse_ram($titleNorm . ' ' . $modelText, (array) $cfg('ram_keywords', []));
        }
        if ($ramGb !== null && ($ramGb <= 0 || $ramGb > 64)) {
            $ramGb = null;
        }

        // ── سلامت باتری (بازه‌ی معقول ۱..۱۰۰) ──
        $battery = is_int($canonical['battery_health']) ? $canonical['battery_health'] : null;
        if ($battery !== null && ($battery <= 0 || $battery > 100)) {
            $battery = null;
        }

        // ── وضعیت ──
        $condition = $row['condition'] ?? null;
        if ($condition === null && $canonical['body_condition'] !== null) {
            $condition = estimate_clean_condition((string) $canonical['body_condition'], (array) $cfg('condition_map', []));
        }

        // ── طبقه‌بندی (اگر در ردیف نبود، خودمان اجرا می‌کنیم) ──
        $cls = $row;
        if (!isset($row['item_type'])) {
            $cls = estimate_mobile_classify(['title' => (string) ($row['title'] ?? '')]);
        }
        $itemType   = (string) ($cls['item_type'] ?? 'unknown');
        $excluded   = (string) ($cls['excluded_reason'] ?? '');
        $classConf  = (float) ($cls['classify_confidence'] ?? 0.0);

        // ── کلیدهای تشخیص تکراری ──
        $source   = (string) ($row['source'] ?? '');
        $sourceId = (string) ($row['source_id'] ?? '');
        $priceToman = isset($row['price_toman']) && is_numeric($row['price_toman']) ? (int) $row['price_toman'] : null;
        $priceFlag  = (string) ($row['price_flag'] ?? 'invalid');

        $dedupKey = estimate_dedup_key($source, $sourceId, $titleNorm, $canonKey['key']);
        $crossKey = estimate_cross_dup_key($canonKey['key'], $priceToman, ['storage' => $storageGb, 'condition' => $condition]);
        $urlHash  = ($row['url'] ?? '') !== '' ? sha1((string) $row['url']) : '';

        // ── include_in_stats ──
        $includeInStats = ($priceFlag === 'ok' && $itemType === 'device_original' && $excluded === '' && $canonKey['key'] !== '');

        // ── unknown / دلیل ──
        $unknownReason = '';
        if ($itemType === 'unknown') {
            $unknownReason = 'item_type_unknown';
        } elseif ($brandKey === null) {
            $unknownReason = 'brand_unknown';
        } elseif ($canonKey['key'] === '') {
            $unknownReason = 'model_unknown';
        }

        // ── Data Quality Score ──
        // کامل بودن مشخصات با «وزن اهمیت» هر فیلد (قابل تنظیم در config) — مرحله ۶.۲.
        $checkVals = [
            'brand' => $brandKey, 'model' => $canonKey['key'] !== '' ? $canonKey['key'] : null,
            'storage_gb' => $storageGb, 'battery_health' => $battery,
            'body_condition' => $canonical['body_condition'], 'city' => $canonical['city'],
            'ram_gb' => $ramGb, 'condition' => $condition,
        ];
        $dqWeights = (array) $cfg('data_quality.completeness_field_weights', []);
        if ($dqWeights === []) {
            // پسنشین: همه‌ی فیلدهای پایه با وزن یکسان.
            foreach ((array) $cfg('data_quality.completeness_fields', ['brand', 'model', 'storage_gb']) as $f) {
                $dqWeights[(string) $f] = 1.0;
            }
        }
        $weightSum = 0.0;
        $weightHit = 0.0;
        foreach ($dqWeights as $f => $w) {
            $w = (float) $w;
            $weightSum += $w;
            $v = $checkVals[(string) $f] ?? null;
            if ($v !== null && $v !== '') {
                $weightHit += $w;
            }
        }
        $completeness = $weightSum > 0.0 ? $weightHit / $weightSum : 0.0;

        $pvMap = (array) $cfg('data_quality.price_validity', []);
        $priceValidity = (float) ($pvMap[$priceFlag] ?? 0.0);

        // تناقض: وجود قیمت و همزمان flag نامعتبر، یا اختلاف ظرفیت attr و متن.
        $contradiction = false;
        if ($priceToman !== null && $priceToman > 0 && $priceFlag === 'invalid') {
            $contradiction = true;
        }
        if ($storageGb !== null && $storageFromText !== null && $storageGb !== $storageFromText) {
            $contradiction = true;
        }

        $signals = [
            'completeness'     => $completeness,
            'price_validity'   => $priceValidity,
            'model_confidence' => max(0.0, min(1.0, $classConf)),
            'recency'          => estimate_recency_score(
                isset($row['age_days']) && $row['age_days'] !== null ? (int) $row['age_days'] : null,
                (float) $cfg('time_decay_tau_days', 45)
            ),
            'source_quality'   => estimate_source_quality($source),
            'consistency'      => $contradiction ? 0.0 : 1.0,
        ];
        $dq = estimate_data_quality_score($signals);

        // ── خروجی ──
        $out = $row;
        $out['item_type']           = $itemType;
        $out['accessory_kind']      = (string) ($cls['accessory_kind'] ?? '');
        $out['compatible_with']     = (string) ($cls['compatible_with'] ?? '');
        $out['classify_source']     = (string) ($cls['classify_source'] ?? '');
        $out['classify_confidence'] = $classConf;
        $out['excluded_reason']     = $excluded;

        $out['brand']               = $brandKey;
        $out['model']               = $modelClean !== '' ? $modelClean : null;
        $out['variant']             = null;
        $out['storage_gb']          = $storageGb;
        $out['ram_gb']              = $ramGb;
        $out['battery_health']      = $battery;
        $out['body_condition']      = $canonical['body_condition'];
        $out['registered']          = $canonical['registered'];
        $out['warranty']            = $canonical['warranty'];
        $out['region_version']      = $canonical['region_version'];
        $out['is_original']         = $canonical['is_original'];
        $out['city']                = $canonical['city'];
        $out['condition']           = $condition;

        $out['features_json']       = $features;
        $out['attributes_json']     = $canonical;

        $out['canonical_model_key'] = $canonKey['key'];
        $out['url_hash']            = $urlHash;
        $out['dedup_key']           = $dedupKey;
        $out['cross_dup_key']       = $crossKey;

        $out['include_in_stats']    = $includeInStats ? 1 : 0;
        $out['unknown_reason']      = $unknownReason;
        $out['data_quality_score']  = $dq['score'];
        $out['data_quality_signals'] = $dq['signals'];
        $out['norm_version']        = (string) swaapin_estimate_cfg('core.norm_version', '');

        return $out;
    }
}

if (!function_exists('estimate_mobile_attr_cast')) {
    /** تبدیل مقدار خام attributes به نوع هدف (int|string|bool). */
    function estimate_mobile_attr_cast(mixed $val, string $cast): mixed
    {
        if ($cast === 'int') {
            return estimate_clean_price_int($val); // استخراج رقم‌ها (ارقام فارسی خودکار)
        }
        if ($cast === 'bool') {
            return estimate_mobile_attr_bool($val);
        }
        return trim((string) $val);
    }
}

if (!function_exists('estimate_mobile_attr_bool')) {
    /** تفسیر مقدار bool از متن فارسی/انگلیسی. نامشخص → null (هرگز حدس نزن). */
    function estimate_mobile_attr_bool(mixed $val): ?bool
    {
        if (is_bool($val)) {
            return $val;
        }
        $n = estimate_text_normalize((string) $val);
        if ($n === '') {
            return null;
        }
        $yes = ['دارد', 'بله', 'بلی', 'هست', 'داره', 'شده', 'ثبت شده', 'true', '1', 'yes', 'اصل'];
        $no  = ['ندارد', 'خیر', 'نیست', 'false', '0', 'no', 'نخیر', 'طرح', 'کپی'];
        foreach ($yes as $y) {
            if (estimate_text_has_token($n, $y)) {
                return true;
            }
        }
        foreach ($no as $y) {
            if (estimate_text_has_token($n, $y)) {
                return false;
            }
        }
        return null;
    }
}

if (!function_exists('estimate_mobile_brand_lookup')) {
    /**
     * یافتن کلید کانونیک برند از متن، بر پایه‌ی نقشه‌ی brand_canonical.
     * اولویت با طولانی‌ترین تطبیق (مثلاً «جی ال ایکس» بر «glx» اولویت ندارد ولی هر دو یک نتیجه می‌دهند).
     *
     * @param array<string,string> $map
     */
    function estimate_mobile_brand_lookup(string $text, array $map): ?string
    {
        $norm = estimate_text_normalize($text);
        if ($norm === '') {
            return null;
        }
        $best = null;
        $bestLen = 0;
        foreach ($map as $alias => $canon) {
            $a = estimate_text_normalize((string) $alias);
            if ($a === '') {
                continue;
            }
            $hit = ($a === estimate_text_normalize($norm))
                || str_contains($norm, $a)
                || estimate_text_has_token($norm, $a);
            if ($hit && mb_strlen($a) > $bestLen) {
                $best = (string) $canon;
                $bestLen = mb_strlen($a);
            }
        }
        return $best;
    }
}

if (!function_exists('estimate_mobile_model_clean')) {
    /**
     * پاک‌سازی متن مدل: حذف نام برند، واژه‌های توقف، توکن‌های ظرفیت/RAM، و یکسان‌سازی
     * واژه‌های مدل (پرو مکس == pro max).
     *
     * نکته‌ی مرحله ۶.۲: عددِ RAM («رم 4»، «4 رم») هم از نام مدل حذف می‌شود؛ در عوض
     * عددِ بخشی از مدل (a07، note 4) دست‌نخورده می‌ماند، چون فقط عددِ «چسبیده به
     * کلیدواژه‌ی RAM» حذف می‌شود، نه هر عدد برهنه.
     *
     * @param array<string,string> $brandMap
     * @param array<int,string> $stopwords
     * @param array<int,int> $capacityVals
     * @param array<string,string> $tokenMap
     * @param array<int,string> $ramKeywords
     */
    function estimate_mobile_model_clean(
        string $text,
        array $brandMap,
        array $stopwords,
        array $capacityVals,
        string $storageRegex,
        array $tokenMap = [],
        array $ramKeywords = []
    ): string {
        $norm = estimate_text_normalize($text);
        if ($norm === '') {
            return '';
        }

        // حذف «مشخصات RAM» از نام مدل: «رم 4» / «4 رم» / «ram 8» / «رام 4».
        // فقط وقتی که عدد مستقیماً کنارِ کلیدواژه‌ی RAM آمده باشد (نه هر عدد برهنه) تا
        // اعداد واقعیِ مدل مانند a07 یا note 4 خراب نشوند.
        if ($ramKeywords !== []) {
            $ramAlt = [];
            foreach ($ramKeywords as $k) {
                $k = estimate_text_normalize((string) $k);
                if ($k !== '') {
                    $ramAlt[] = preg_quote($k, '/');
                }
            }
            if ($ramAlt !== []) {
                $alt = implode('|', $ramAlt);
                // فقط الگوی رایج «کلیدواژه + عدد» («رم 4»، «ram8»، «رام 6») حذف می‌شود.
                // الگوی «عدد + کلیدواژه» عمداً اعمال نمی‌شود تا شماره‌ی واقعی مدل
                // (مثل «iphone 14» در «iphone 14 رم») خراب نشود.
                $norm = (string) preg_replace(
                    '/(?<![\p{L}\p{N}])(?:' . $alt . ')\s*\d{1,3}(?![\p{N}])/u',
                    ' ',
                    $norm
                );
                $norm = trim((string) preg_replace('/\s+/u', ' ', $norm));
            }
        }
        if ($norm === '') {
            return '';
        }

        $stop = [];
        foreach ($stopwords as $w) {
            foreach (explode(' ', estimate_text_normalize($w)) as $p) {
                if ($p !== '') {
                    $stop[$p] = true;
                }
            }
        }
        foreach ($brandMap as $alias => $canon) {
            foreach (explode(' ', estimate_text_normalize((string) $alias)) as $p) {
                if ($p !== '') {
                    $stop[$p] = true;
                }
            }
            foreach (explode(' ', estimate_text_normalize((string) $canon)) as $p) {
                if ($p !== '') {
                    $stop[$p] = true;
                }
            }
        }
        $keep = [];
        foreach (explode(' ', $norm) as $t) {
            if ($t === '' || isset($stop[$t])) {
                continue;
            }
            if (preg_match('/^\d+$/', $t) === 1 && in_array((int) $t, $capacityVals, true)) {
                continue; // عدد خالص ظرفیت
            }
            if ($storageRegex !== '' && preg_match($storageRegex, $t) === 1) {
                continue; // 256g / 128gb / 1tb
            }
            // یکسان‌سازی واژه‌های مدل (پرو مکس == pro max).
            if (isset($tokenMap[$t])) {
                foreach (explode(' ', (string) $tokenMap[$t]) as $piece) {
                    if ($piece !== '') {
                        $keep[] = $piece;
                    }
                }
                continue;
            }
            $keep[] = $t;
        }
        return trim(implode(' ', $keep));
    }
}

if (!function_exists('estimate_mobile_parse_storage')) {
    /**
     * استخراج ظرفیت حافظه از متن — فقط با «واحد صریح» تا با RAM/شماره‌ی مدل قاطی نشود.
     *
     * @param array<string,int> $units
     * @param array<int,int> $capacityVals
     */
    function estimate_mobile_parse_storage(string $text, array $units, array $capacityVals): ?int
    {
        $norm = estimate_text_normalize($text);
        if ($norm === '') {
            return null;
        }
        // الگوی «عدد + واحد ظرفیت» (مثل «256 گیگابایت»، «128gb»، «1 ترابایت»).
        $unitAlternatives = [];
        foreach (array_keys($units) as $u) {
            $u = estimate_text_normalize((string) $u);
            if ($u !== '') {
                $unitAlternatives[] = preg_quote($u, '/');
            }
        }
        if ($unitAlternatives === []) {
            return null;
        }
        $alt = implode('|', $unitAlternatives);
        if (preg_match('/(\d{1,5})\s*(' . $alt . ')\b/u', $norm, $m) === 1) {
            $val = (int) $m[1];
            $unit = estimate_text_normalize($m[2]);
            $mult = (int) ($units[$unit] ?? 1);
            $result = $val * $mult;
            return $result > 0 ? $result : null;
        }
        return null;
    }
}

if (!function_exists('estimate_mobile_parse_ram')) {
    /**
     * استخراج RAM فقط با «ذکر صریح» کلیدواژه‌ی رم. هرگز از اعداد برهنه حدس نمی‌زنیم.
     *
     * @param array<int,string> $ramKeywords
     */
    function estimate_mobile_parse_ram(string $text, array $ramKeywords): ?int
    {
        $norm = estimate_text_normalize($text);
        if ($norm === '') {
            return null;
        }
        $kwAlt = [];
        foreach ($ramKeywords as $kw) {
            $k = estimate_text_normalize((string) $kw);
            if ($k !== '') {
                $kwAlt[] = preg_quote($k, '/');
            }
        }
        if ($kwAlt === []) {
            return null;
        }
        $alt = implode('|', $kwAlt);
        // «رم 8» یا «8 رم» یا «8gb ram»
        if (preg_match('/(?:' . $alt . ')\s*(\d{1,3})\b/u', $norm, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('/(\d{1,3})\s*(?:' . $alt . ')\b/u', $norm, $m) === 1) {
            return (int) $m[1];
        }
        return null;
    }
}
