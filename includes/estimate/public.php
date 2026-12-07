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
        - brand را با حروف کوچک لاتین بنویس (مثال: apple, samsung, xiaomi). اگر معادل لاتین را نمی‌دانی، همان را با حروف کوچک بنویس.
        - model را کوتاه بنویس (مثال: 13, note 12, 206) و برند/ظرفیت/کلماتی مثل «گیگ» را در آن نگذار.
        - storage_gb و ram_gb فقط عدد صحیح؛ اگر ذکر نشده، null بگذار.
        - condition یکی از: new, like_new, used, fair, poor (پیش‌فرض used).
        - در features فقط ویژگی‌های صریحِ ذکرشده (رنگ، باتری، گارانتی، وضعیت بدنه…) را بگذار.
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
     * استخراج قاعدمند مشخصات از متن (بدون AI) — فقط fallback. اگر مطمئن نباشد،
     * فیلد را خالی می‌گذارد؛ هیچ مقدار حدسی تولید نمی‌شود.
     *
     * @return array<string,mixed>
     */
    function estimate_public_extract_rules(string $title, string $description = '', string $condition = ''): array
    {
        $raw = trim($title . ' ' . $description);
        $t   = estimate_public_normalize_text($raw);

        $brand = '';
        foreach (estimate_public_mobile_brand_map() as $kw => $slug) {
            $n = estimate_public_normalize_text($kw);
            if ($n !== '' && str_contains($t, $n)) {
                $brand = $slug;
                break;
            }
        }

        // حافظه/رم: «۱۲۸ گیگ»، «128gb»، «8/128» و موارد مشابه.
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

        // مدل: اولین توکن لاتین حاوی رقم (مثل 13، note12، s23). بدون حدس برای مدل‌های فارسی.
        $model = '';
        if (preg_match('/([a-z]{0,6}\d{1,4}[a-z0-9]{0,6})/', $t, $mm)) {
            $cand = trim((string) $mm[1]);
            if ($cand !== '' && $cand !== (string) $storage) {
                $model = $cand;
            }
        }

        // زیردسته: اگر نشانه‌ی موبایل باشد → mobile، وگرنه خالی (تا مسیر هیبرید/قبلی استفاده شود).
        $mobileHints = ['موبایل', 'گوشی', 'تلفن همراه', 'iphone', 'ایفون', 'آیفون', 'samsung', 'سامسونگ', 'galaxy', 'گلکسی'];
        $isMobile    = $brand !== '';
        foreach ($mobileHints as $h) {
            $nh = estimate_public_normalize_text($h);
            if ($nh !== '' && str_contains($t, $nh)) {
                $isMobile = true;
                break;
            }
        }

        return [
            'subcategory' => $isMobile ? 'mobile' : '',
            'brand'       => $brand,
            'model'       => $model,
            'storage_gb'  => $storage,
            'ram_gb'      => $ram,
            'condition'   => estimate_public_condition_from_text($raw . ' ' . $condition, 'used'),
            'features'    => [],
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
            return array_key_exists($k, $src) ? $src[$k] : null;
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

        // features: فقط اسکالرهای ساده.
        $featRaw = $pick($raw, 'features');
        if (is_array($featRaw)) {
            $feat = [];
            foreach ($featRaw as $fk => $fv) {
                if (is_string($fk) && (is_scalar($fv) || $fv === null)) {
                    $val = trim((string) $fv);
                    if ($val !== '') {
                        $feat[$fk] = $val;
                    }
                }
            }
            if ($feat !== []) {
                $out['features'] = $feat;
            }
        }

        return $out;
    }
}
