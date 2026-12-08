<?php
/**
 * سواپین — لایه‌ی «موتور تخمین عمومی» (مرحله ۹): اتصال رابط‌های کاربری به Pipeline.
 *
 * مسئله: فرم‌های سایت (ثبت اگهی، /valuation، /ai/chat) «متن آزاد» می‌گیرند، اما
 * Pipeline تخمین ورودی «ساختاریافته» می‌خواهد (subcategory/brand/model/…).
 * راه‌حل: این لایه متن آزاد را با یک LLM (استخراج ویژگی) به مشخصات ساختاریافته
 * تبدیل می‌کند و فقط برای زیردسته‌های پشتیبانی‌شده به Pipeline می‌فرستد. بقیه‌ی
 * دسته‌ها (هیبرید) روی مسیر قبلی AI می‌مانند.
 *
 * مسئولیت‌ها:
 *   - ساخت پیام (prompt) استخراج برای LLM.
 *   - استخراج قاعدمند (بدون AI) به‌عنوان fallback وقتی AI در دسترس نیست.
 *   - پاک‌سازی/اعتبارسنجی نتیجه‌ی استخراج‌شده و تبدیل به ورودی امن Pipeline.
 *
 * اصول:
 *   - کاملاً «خالص» (بدون DB/شبکه). هیچ قیمتی اینجا تولید نمی‌شود.
 *   - هیچ مقدار/عددی حدس زده نمی‌شود؛ نبود مقدار ⇒ خالی/null.
 *   - همه‌ی آستانه‌ها/لیست‌ها از config می‌آید (core.orchestrator.public_engine).
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

if (!function_exists('estimate_public_cfg')) {
    /** خواندن یک مسیر تنظیمات موتور عمومی (زیر core.orchestrator.public_engine). */
    function estimate_public_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.orchestrator.public_engine.' . $key, $default);
    }
}

if (!function_exists('estimate_public_engine_enabled')) {
    /** آیا موتور عمومی (اتصال UI) فعال است؟ */
    function estimate_public_engine_enabled(): bool
    {
        return (bool) estimate_public_cfg('enabled', false);
    }
}

if (!function_exists('estimate_public_supported_subcategories')) {
    /**
     * فهرست زیردسته‌هایی که به موتور جدید مسیر می‌شوند.
     *
     * @return list<string>
     */
    function estimate_public_supported_subcategories(): array
    {
        $list = estimate_public_cfg('engine_subcategories', ['mobile']);
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $s) {
            $s = strtolower(trim((string) $s));
            if ($s !== '') {
                $out[$s] = $s;
            }
        }
        return array_values($out);
    }
}

if (!function_exists('estimate_public_is_supported')) {
    /** آیا این زیردسته از موتور جدید پشتیبانی می‌شود؟ */
    function estimate_public_is_supported(string $subcategory): bool
    {
        $subcategory = strtolower(trim($subcategory));
        return $subcategory !== '' && in_array($subcategory, estimate_public_supported_subcategories(), true);
    }
}

if (!function_exists('estimate_public_condition_whitelist')) {
    /** وضعیت‌های مجاز (مطابق ورودی Pipeline). @return list<string> */
    function estimate_public_condition_whitelist(): array
    {
        return ['new', 'like_new', 'used', 'fair', 'poor'];
    }
}

if (!function_exists('estimate_public_normalize_text')) {
    /** نرمال‌سازی سبک متن فارسی/انگلیسی برای تطبیق کلیدواژه (یکسان‌سازی ی/ک، اعداد، حذف نویسه‌های غیرحرفی). */
    function estimate_public_normalize_text(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = str_replace(['ي', 'ك'], ['ی', 'ک'], $s);
        $s = str_replace(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $s
        );
        $s = preg_replace('/[\x{200c}\x{200e}\x{200f}]/u', ' ', $s) ?? $s;
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
        return trim($s);
    }
}

if (!function_exists('estimate_public_mobile_brand_map')) {
    /**
     * نگاشت کلیدواژه‌ی برند (فارسی/انگلیسی) → اسلاگ برند لاتین. فقط برای fallback قاعدمند.
     *
     * @return array<string,string>
     */
    function estimate_public_mobile_brand_map(): array
    {
        return [
            'apple' => 'apple', 'اپل' => 'apple', 'ایفون' => 'apple', 'آیفون' => 'apple', 'iphone' => 'apple',
            'samsung' => 'samsung', 'سامسونگ' => 'samsung', 'گلکسی' => 'samsung', 'galaxy' => 'samsung',
            'xiaomi' => 'xiaomi', 'شیائومی' => 'xiaomi', 'redmi' => 'xiaomi',
            'ردمی' => 'xiaomi', 'پوکو' => 'xiaomi', 'poco' => 'xiaomi',
            'huawei' => 'huawei', 'هواوی' => 'huawei',
            'honor' => 'honor', 'انر' => 'honor', 'آنر' => 'honor',
            'realme' => 'realme', 'ریلمی' => 'realme', 'ریل می' => 'realme',
            'nokia' => 'nokia', 'نوکیا' => 'nokia',
            'google' => 'google', 'گوگل' => 'google', 'pixel' => 'google', 'پیکسل' => 'google',
            'oneplus' => 'oneplus', 'وان پلاس' => 'oneplus',
            'motorola' => 'motorola', 'موتورولا' => 'motorola',
            'sony' => 'sony', 'سونی' => 'sony',
            'asus' => 'asus', 'ایسوس' => 'asus',
        ];
    }
}

if (!function_exists('estimate_public_brand_keyword_map')) {
    /**
     * نگاشت «واژه‌ی برند/مدل → اسلاگ برند» برای یک زیردسته، از config
     * (`brand_canonical` + `model_brand_map`). برای موبایل، نگاشت اختصاصی هم ادغام می‌شود.
     *
     * @return array<string,string>
     */
    function estimate_public_brand_keyword_map(string $subcategory): array
    {
        $sub = strtolower(trim($subcategory));
        $map = [];
        if ($sub !== '' && function_exists('swaapin_estimate_subcategory_cfg')) {
            foreach (['brand_canonical', 'model_brand_map'] as $key) {
                $m = swaapin_estimate_subcategory_cfg($sub, $key, []);
                if (!is_array($m)) {
                    continue;
                }
                foreach ($m as $kw => $slug) {
                    $kw   = trim((string) $kw);
                    $slug = strtolower(trim((string) $slug));
                    if ($kw !== '' && $slug !== '' && !array_key_exists($kw, $map)) {
                        $map[$kw] = $slug;
                    }
                }
            }
        }
        if ($sub === 'mobile') {
            foreach (estimate_public_mobile_brand_map() as $kw => $slug) {
                if (!array_key_exists($kw, $map)) {
                    $map[$kw] = $slug;
                }
            }
        }
        return $map;
    }
}

if (!function_exists('estimate_public_key_fields')) {
    /** فیلدهای کلید کانونیک یک زیردسته. @return list<string> */
    function estimate_public_key_fields(string $subcategory): array
    {
        $f = function_exists('swaapin_estimate_subcategory_cfg')
            ? swaapin_estimate_subcategory_cfg($subcategory, 'canonical_key_fields', ['brand', 'model'])
            : ['brand', 'model'];
        if (!is_array($f) || $f === []) {
            $f = ['brand', 'model'];
        }
        return array_values(array_map('strval', $f));
    }
}

if (!function_exists('estimate_public_feature_fields')) {
    /**
     * نام همه‌ی فیلدهای ویژگیِ تعریف‌شده‌ی یک زیردسته (از schema_fields + attributes_map).
     *
     * @return list<string>
     */
    function estimate_public_feature_fields(string $subcategory): array
    {
        $sub = strtolower(trim($subcategory));
        if ($sub === '' || !function_exists('swaapin_estimate_subcategory_cfg')) {
            return [];
        }
        $seen = [];
        $schema = swaapin_estimate_subcategory_cfg($sub, 'schema_fields', []);
        if (is_array($schema)) {
            foreach (array_keys($schema) as $f) {
                $seen[(string) $f] = true;
            }
        }
        $attrMap = swaapin_estimate_subcategory_cfg($sub, 'attributes_map', []);
        if (is_array($attrMap)) {
            foreach ($attrMap as $spec) {
                if (is_array($spec) && isset($spec['field'])) {
                    $seen[(string) $spec['field']] = true;
                }
            }
        }
        return array_keys($seen);
    }
}

if (!function_exists('estimate_public_field_map')) {
    /**
     * نقشه‌ی «زیردسته → فیلدهای ویژگی» برای مصرف کلاینت.
     *
     * @return array<string,list<string>>
     */
    function estimate_public_field_map(): array
    {
        $out = [];
        foreach (estimate_public_supported_subcategories() as $sub) {
            $out[$sub] = estimate_public_feature_fields($sub);
        }
        return $out;
    }
}

if (!function_exists('estimate_public_extract_messages')) {
    /**
     * ساخت پیام‌های استخراج مشخصات برای LLM (بدون فراخوانی شبکه).
     *
     * @return list<array{role:string,content:string}>
     */
    function estimate_public_extract_messages(string $title, string $description = '', string $condition = ''): array
    {
        $system = <<<TXT
        تو «استخراج‌کننده‌ی مشخصات کالا» در سواپین هستی. از ورودی کاربر فقط مشخصات
        ساختاریافته را بیرون بکش و «تنها یک JSON معتبر» برگردان؛ هیچ متن، توضیح یا بلوک کد اضافه نکن.

        فیلدهای خروجی (دقیقاً همین کلیدها):
        {
          "subcategory": "",
          "brand": "",
          "model": "",
          "storage_gb": null,
          "ram_gb": null,
          "condition": "used",
          "features": {}
        }

        قواعد:
        - subcategory را از این فهرست انتخاب کن: mobile, laptop, tablet, console, smartwatch, camera, audio, tv, car, apartment, land, villa, commercial, other
        - brand را با حروف کوچک لاتین بنویس (مثال: apple, samsung, xiaomi, peugeot). اگر معادل لاتین را نمی‌دانی، همان را با حروف کوچک بنویس.
        - model را کوتاه بنویس (مثال: 13, note 12, 206) و برند/ظرفیت/کلماتی مثل «گیگ» را در آن نگذار.
        - storage_gb و ram_gb فقط عدد صحیح؛ اگر ذکر نشده، null بگذار.
        - condition یکی از: new, like_new, used, fair, poor (پیش‌فرض used).
        - در features فقط ویژگی‌های صریحِ ذکرشده را با «کلید لاتین» بگذار؛ برای مثال:
          · خودرو: year (سال ساخت شمسی، عدد صحیح)، mileage_km (کارکرد به کیلومتر، عدد صحیح)، city، trim، body_condition، color، transmission
          · املاک: city، area (متراژ، عدد صحیح)، rooms (تعداد اتاق)، year_built، floor، property_type، district
          · دیجیتال: color، battery_health، warranty
        - سال ساخت و کارکرد و متراژ را فقط اگر صریحاً در متن آمده بگذار (کارکرد «۱۹۷ هزار» = 197000).
        - هیچ عدد یا مقداری را حدس نزن؛ اگر در متن نبود، خالی/null بگذار.
        - هرگز قیمت تولید نکن.
        TXT;

        $user = 'عنوان: ' . trim($title) . "\n"
            . 'توضیحات: ' . trim($description !== '' ? $description : '-') . "\n"
            . 'وضعیت اعلام‌شده: ' . trim($condition !== '' ? $condition : 'used');

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }
}

if (!function_exists('estimate_public_condition_from_text')) {
    /** استخراج وضعیت (condition) از متن فارسی — fallback قاعدمند. */
    function estimate_public_condition_from_text(string $text, string $default = 'used'): string
    {
        $t = estimate_public_normalize_text($text);
        if ($t === '') {
            return $default;
        }
        $map = [
            'like_new' => ['مثل نو', 'در حد نو', 'حد نو', 'کم کارکرد'],
            'new'      => ['نو', 'صفر', 'اکبند', 'پلمب', 'نوی نو'],
            'fair'     => ['متوسط', 'معمولی'],
            'poor'     => ['خورده', 'خراب', 'خط و خش', 'شکسته', 'معیوب'],
            'used'     => ['کارکرده', 'دست دوم', 'تمیز', 'سالم', 'در حد'],
        ];
        foreach ($map as $cond => $kws) {
            foreach ($kws as $kw) {
                if (str_contains($t, estimate_public_normalize_text($kw))) {
                    return $cond;
                }
            }
        }
        return $default;
    }
}

if (!function_exists('estimate_public_extract_rules')) {
    /**
     * استخراج قاعدمند مشخصات از متن (بدون AI) — فقط fallback و best-effort.
     * زیردسته/برند از نگاشت‌های config هر زیردسته تشخیص داده می‌شود.
     * هیچ مقدار حدسی تولید نمی‌شود؛ فیلد نامعلوم خالی می‌ماند.
     *
     * @return array<string,mixed>
     */
    function estimate_public_extract_rules(string $title, string $description = '', string $condition = ''): array
    {
        $raw = trim($title . ' ' . $description);
        $t   = estimate_public_normalize_text($raw);

        $supported = estimate_public_supported_subcategories();

        $sub   = '';
        $brand = '';
        foreach ($supported as $cand) {
            foreach (estimate_public_brand_keyword_map((string) $cand) as $kw => $slug) {
                $n = estimate_public_normalize_text((string) $kw);
                if ($n !== '' && str_contains($t, $n)) {
                    $sub   = (string) $cand;
                    $brand = (string) $slug;
                    break 2;
                }
            }
        }

        if ($sub === '') {
            $hints = [
                'apartment' => ['آپارتمان', 'اپارتمان', 'واحد', 'خوابه'],
                'villa'     => ['ویلا', 'باغ ویلا'],
                'land'      => ['زمین', 'قطعه زمین'],
                'commercial'=> ['مغازه', 'تجاری', 'دفتر', 'اداری'],
                'car'       => ['خودرو', 'ماشین', 'اتومبیل', 'سواری', 'کارکرد'],
                'mobile'    => ['موبایل', 'گوشی', 'تلفن همراه'],
            ];
            foreach ($hints as $cand => $kws) {
                if (!in_array($cand, $supported, true)) {
                    continue;
                }
                foreach ($kws as $h) {
                    $nh = estimate_public_normalize_text($h);
                    if ($nh !== '' && str_contains($t, $nh)) {
                        $sub = $cand;
                        break 2;
                    }
                }
            }
        }

        $cat = ($sub !== '' && function_exists('swaapin_estimate_category_of'))
            ? (string) (swaapin_estimate_category_of($sub) ?? '')
            : '';

        $subCfg = static function (string $s, string $key, mixed $default = null): mixed {
            return function_exists('swaapin_estimate_subcategory_cfg')
                ? swaapin_estimate_subcategory_cfg($s, $key, $default)
                : $default;
        };

        $storage = null;
        if (preg_match('/(\d{2,4})\s*(?:گیگ|گیگابایت|gb)/u', $t, $m)) {
            $g = (int) $m[1];
            if ($g >= 8 && $g <= 4096) {
                $storage = $g;
            }
        }
        $ram = null;
        if (preg_match('/(\d{1,2})\s*(?:رم|ram)/u', $t, $mr)) {
            $r = (int) $mr[1];
            if ($r >= 1 && $r <= 64) {
                $ram = $r;
            }
        }

        $features = [];
        if ($cat === 'vehicle' || $sub === 'car') {
            $yMin = (int) $subCfg($sub !== '' ? $sub : 'car', 'year_min', 1300);
            $yMax = (int) $subCfg($sub !== '' ? $sub : 'car', 'year_max', 1500);
            if (preg_match('/(?:مدل|سال(?:\s*ساخت)?)[^\d]{0,6}(1[3-4]\d{2})/u', $t, $my)) {
                $y = (int) $my[1];
                if ($y >= $yMin && $y <= $yMax) {
                    $features['year'] = $y;
                }
            }
            $mileage = null;
            if (preg_match('/(\d{1,3})\s*هزار/u', $t, $mk)) {
                $mileage = (int) $mk[1] * 1000;
            } elseif (preg_match('/(\d{4,7})\s*(?:کیلومتر|کارکرد|km)/u', $t, $mk2)) {
                $mileage = (int) $mk2[1];
            }
            $mileageMax = (int) $subCfg($sub !== '' ? $sub : 'car', 'mileage_max', 1000000);
            if ($mileage !== null && $mileage > 0 && $mileage <= $mileageMax) {
                $features['mileage_km'] = $mileage;
            }
        } elseif ($cat === 'real_estate') {
            if (preg_match('/(\d{2,5})\s*(?:متر(?:\s*مربع)?|م2|مترمربع)/u', $t, $ma)) {
                $a = (int) $ma[1];
                if ($a >= 10 && $a <= 100000) {
                    $features['area'] = $a;
                }
            }
            if (preg_match('/(\d{1,2})\s*(?:خوابه|اتاق)/u', $t, $mc)) {
                $rc = (int) $mc[1];
                if ($rc >= 1 && $rc <= 20) {
                    $features['rooms'] = $rc;
                }
            }
        }

        $model = '';
        if ($sub !== '' && in_array('model', estimate_public_key_fields($sub), true)) {
            if (preg_match('/([a-z]{0,6}\d{1,4}[a-z0-9]{0,6})/', $t, $mmd)) {
                $cand = trim((string) $mmd[1]);
                if ($cand !== '' && $cand !== (string) $storage && (!isset($features['year']) || $cand !== (string) $features['year'])) {
                    $model = $cand;
                }
            }
        }

        return [
            'subcategory' => $sub,
            'brand'       => $brand,
            'model'       => $model,
            'storage_gb'  => $storage,
            'ram_gb'      => $ram,
            'condition'   => estimate_public_condition_from_text($raw . ' ' . $condition, 'used'),
            'features'    => $features,
        ];
    }
}

if (!function_exists('estimate_public_sanitize_input')) {
    /**
     * پاک‌سازی/ادغام نتیجه‌ی استخراج‌شده (از AI یا fallback) به ورودی امن Pipeline.
     * فیلدهای ناشناخته حذف می‌شوند؛ نوع‌ها اصلاح می‌شوند؛ مقدار حدسی ساخته نمی‌شود.
     *
     * @param array<string,mixed> $raw  نتیجه‌ی خام (AI یا rules)
     * @param array<string,mixed> $base مقادیر پایه (مثلاً rules) برای پرکردن جاهای خالی
     * @return array<string,mixed>
     */
    function estimate_public_sanitize_input(array $raw, array $base = []): array
    {
        $pick = static function (array $src, string $k): mixed {
            if (array_key_exists($k, $src) && $src[$k] !== '' && $src[$k] !== null) {
                return $src[$k];
            }
            $feat = $src['features'] ?? null;
            if (is_array($feat) && array_key_exists($k, $feat) && $feat[$k] !== '' && $feat[$k] !== null) {
                return $feat[$k];
            }
            return null;
        };
        $scalar = static function (mixed $v): string {
            if (is_scalar($v) || $v === null) {
                return trim((string) $v);
            }
            return '';
        };

        $sub = strtolower($scalar($pick($raw, 'subcategory')));
        if ($sub === '') {
            $sub = strtolower($scalar($pick($base, 'subcategory')));
        }

        $brand = $scalar($pick($raw, 'brand'));
        if ($brand === '') {
            $brand = $scalar($pick($base, 'brand'));
        }
        $brand = strtolower(preg_replace('/[^\p{L}\p{N}\-. ]+/u', '', $brand) ?? $brand);
        $brand = trim($brand);

        $model = $scalar($pick($raw, 'model'));
        if ($model === '') {
            $model = $scalar($pick($base, 'model'));
        }
        $model = trim($model);

        $cond = strtolower($scalar($pick($raw, 'condition')));
        if (!in_array($cond, estimate_public_condition_whitelist(), true)) {
            $cond = strtolower($scalar($pick($base, 'condition')));
        }
        if (!in_array($cond, estimate_public_condition_whitelist(), true)) {
            $cond = 'used';
        }

        $intOrNull = static function (mixed $v): ?int {
            if ($v === null || $v === '') {
                return null;
            }
            if (is_numeric($v)) {
                $n = (int) $v;
                return $n > 0 ? $n : null;
            }
            return null;
        };
        $storage = $intOrNull($pick($raw, 'storage_gb'));
        if ($storage === null) {
            $storage = $intOrNull($pick($base, 'storage_gb'));
        }
        if ($storage !== null && ($storage < 8 || $storage > 8192)) {
            $storage = null;
        }
        $ram = $intOrNull($pick($raw, 'ram_gb'));
        if ($ram === null) {
            $ram = $intOrNull($pick($base, 'ram_gb'));
        }
        if ($ram !== null && ($ram < 1 || $ram > 128)) {
            $ram = null;
        }

        $out = [
            'subcategory' => $sub,
            'brand'       => $brand,
            'model'       => $model,
            'condition'   => $cond,
        ];
        if ($storage !== null) {
            $out['storage_gb'] = $storage;
        }
        if ($ram !== null) {
            $out['ram_gb'] = $ram;
        }

        // features: اسکالرهای ساده + فیلدهای پویای همان زیردسته.
        $feat = [];
        $featRaw = $raw['features'] ?? null;
        if (is_array($featRaw)) {
            foreach ($featRaw as $fk => $fv) {
                if (is_string($fk) && (is_scalar($fv) || $fv === null)) {
                    $val = trim((string) $fv);
                    if ($val !== '') {
                        $feat[$fk] = $val;
                    }
                }
            }
        }
        foreach (estimate_public_feature_fields($sub) as $df) {
            if ($df === '' || array_key_exists($df, $feat)) {
                continue;
            }
            $v = $pick($raw, $df);
            if ($v === null) {
                $v = $pick($base, $df);
            }
            if (is_scalar($v) && trim((string) $v) !== '') {
                $feat[$df] = trim((string) $v);
            }
        }

        $intInRange = static function (mixed $v, int $min, int $max): ?int {
            if (!is_numeric($v)) {
                return null;
            }
            $n = (int) $v;
            return ($n >= $min && $n <= $max) ? $n : null;
        };
        $promote = [
            'year'       => [1350, 1420],
            'year_built' => [1300, 1420],
            'mileage_km' => [1, 2000000],
            'area'       => [1, 100000],
            'rooms'      => [1, 50],
            'floor'      => [0, 100],
        ];
        foreach ($promote as $k => $range) {
            $v = $out[$k] ?? ($feat[$k] ?? $pick($raw, $k) ?? $pick($base, $k));
            $n = $intInRange($v, $range[0], $range[1]);
            if ($n !== null) {
                $out[$k] = $n;
                $feat[$k] = (string) $n;
            }
        }
        $city = $scalar($pick($raw, 'city'));
        if ($city === '') {
            $city = $scalar($feat['city'] ?? $pick($base, 'city'));
        }
        if ($city !== '') {
            $out['city'] = $city;
            $feat['city'] = $city;
        }
        if ($feat !== []) {
            $out['features'] = $feat;
        }

        return $out;
    }
}
