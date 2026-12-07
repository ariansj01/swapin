<?php
/**
 * سواپین — تنظیمات موتور تخمین قیمت (estimate).
 *
 * قانون معماری:
 *   - هیچ ضریب/آستانه‌ی عددی داخل کد نباشد؛ همه اینجا متمرکز است تا بعداً قابل انتقال
 *     به دیتابیس / پنل مدیریت باشد.
 *   - «هسته‌ی مشترک» از «ماژول‌های مخصوص دسته» جدا می‌ماند:
 *       core            = مشترک همه‌ی دسته‌ها (حداقل نمونه، نگاشت اطمینان، …)
 *       mobile          = مخصوص موبایل (نمونه‌گیری، کلیدواژه‌ها، …)
 *       cars / real-estate = بعداً همین‌جا اضافه می‌شوند، بدون دست‌زدن به هسته.
 *
 * مقادیر دارای برچسب «initial_assumption» فرض اولیه و قابل تنظیم‌اند.
 */

declare(strict_types=1);

if (!function_exists('swaapin_estimate_config')) {
    /**
     * درخت کامل تنظیمات موتور تخمین.
     *
     * @return array<string,mixed>
     */
    function swaapin_estimate_config(): array
    {
        static $cfg = null;
        if (is_array($cfg)) {
            return $cfg;
        }

        $cfg = [
            // ── هسته‌ی مشترک همه‌ی دسته‌ها ──
            'core' => [
                // حداقل «تعداد نمونه‌ی مؤثر» برای اینکه تخمین قابل‌اتکا شمرده شود. (initial_assumption)
                'min_n_eff' => 5,

                // نگاشت اطمینان (تأیید کاربر): < low_below → low ؛ تا medium_below → medium ؛ بالاتر → high.
                'confidence' => [
                    'low_below'    => 0.4,
                    'medium_below' => 0.7,
                ],
            ],

            // ── دسته‌ی موبایل ──
            'mobile' => [
                // آستانه‌های نمونه‌گیری فاز ممیزی (فقط‌خواندنی)
                'sample' => [
                    'high_price_min' => 500000000, // آگهی «گران» برای بررسی واحد/فیک
                    'low_price_max'  => 2000000,   // آگهی «ارزان» برای بررسی نمادین/لوازم
                    'high_count'     => 20,
                    'low_count'      => 20,
                    'replica_count'  => 15,
                    'future_count'   => 15,
                ],

                // نشانه‌های آگهی «طرح/کپی» — initial_assumption (در فاز پاک‌سازی نهایی می‌شود)
                'replica_keywords' => [
                    'طرح', 'کپی', 'های‌کپی', 'های کپی', 'فرست‌کپی', 'فرست کپی',
                    'master copy', 'کلون', 'رپلیکا', 'replica',
                ],

                // نشانه‌های لوازم جانبی — initial_assumption
                'accessory_keywords' => [
                    'قاب', 'کاور', 'گارد', 'محافظ', 'گلس', 'کابل', 'شارژر', 'آداپتور',
                    'پاوربانک', 'نگهدارنده', 'هندزفری', 'ایرپاد', 'اپل واچ', 'بند', 'لنز',
                ],

                // الگوی مدل‌های آینده/پیش‌فروش برای بررسی (iphone 17/18 …)
                'future_model_regex' => '/(?:iphone|آیفون|ایفون)\s*1[789]\b/iu',

                // نیمه‌عمر وزن‌دهی زمانی (روز) برای دیجیتال — initial_assumption
                'time_decay_tau_days' => 45,
            ],
        ];

        return $cfg;
    }
}

if (!function_exists('swaapin_estimate_cfg')) {
    /**
     * خواندن یک مسیر تنظیمات با نقطه، مثال: swaapin_estimate_cfg('mobile.sample.high_count', 20).
     */
    function swaapin_estimate_cfg(string $path, mixed $default = null): mixed
    {
        $node = swaapin_estimate_config();
        foreach (explode('.', $path) as $seg) {
            if (!is_array($node) || !array_key_exists($seg, $node)) {
                return $default;
            }
            $node = $node[$seg];
        }
        return $node;
    }
}
