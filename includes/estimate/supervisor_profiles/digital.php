<?php
/**
 * سواپین — پروفایل دسته‌ی «digital» برای AI Supervisor (مرحله ۵).
 *
 * این پروفایل فقط «ساختار قواعد بررسی» را تعریف می‌کند؛ هیچ قیمت/ضریبی تولید نمی‌کند.
 * اعداد آستانه در config متمرکز است: core.supervisor.thresholds
 *
 * قرارداد پروفایل Supervisor:
 *   category             : string
 *   version              : string
 *   key_features         : string[]   ویژگی‌های کلیدی دسته
 *   known_brands         : string[]   برندهای شناخته‌شده (lowercase؛ خالی = بدون بررسی برند)
 *   conflict_rules       : array      [{id, feature, regex, unit, severity, label}]
 *                        regex روی «عنوان + توضیحات» اجرا می‌شود و گروه ۱ عدد استخراج می‌شود؛
 *                        اگر مقدار استخراجی (×unit) با فیلد ویژگی اختلاف داشت ⇒ تناقض.
 *   installment_keywords : string[]   نشانه‌های قیمت‌گذاری اقساطی/بدون قیمت نقدی مستقل
 *   checks               : string[]   بررسی‌های سازگاری (نمادین؛ منطق در هسته/AI)
 */

declare(strict_types=1);

return [
    'category' => 'digital',
    'version'  => 'sup-digital-1',

    'key_features' => ['brand', 'model', 'storage_gb', 'condition'],

    // برندهای کانونیک دیجیتال (منطبق با brand_canonical ماژول mobile).
    'known_brands' => [
        'apple', 'samsung', 'xiaomi', 'huawei', 'honor', 'nokia', 'realme', 'oneplus',
        'oppo', 'vivo', 'motorola', 'sony', 'asus', 'google', 'glx', 'vertu',
        'infinix', 'htc', 'lenovo', 'tecno', 'blackberry', 'lg', 'blackview',
        'dell', 'hp', 'acer', 'msi', 'razer', 'nintendo', 'microsoft', 'canon',
        'nikon', 'jbl', 'bose', 'amazfit', 'garmin',
    ],

    // تناقض ظرفیت حافظه: عنوان می‌گوید «۲۵۶ گیگ» ولی فیلد storage_gb چیز دیگری است.
    // ارقام فارسی در هسته به ASCII تبدیل می‌شوند.
    'conflict_rules' => [
        [
            'id'       => 'storage_title_conflict',
            'feature'  => 'storage_gb',
            'regex'    => '/([0-9۰-۹]{2,4})\s*(?:گیگابایت|گیگ|gb|g)/iu',
            'unit'     => 1,
            'severity' => 'high',
            'label'    => 'ظرفیت حافظه',
        ],
    ],

    // از config ماژول mobile اقتباس شده (initial_assumption).
    'installment_keywords' => [
        'اقساط', 'اقساطی', 'قسط', 'قسطی', 'سفته', 'دیجی پی', 'دیجیپی',
        'پرداخت مرحله', 'مرحله ای', 'پرداخت ماهانه',
    ],

    'checks' => [
        'storage_title_consistency',
        'condition_title_consistency',
        'brand_model_consistency',
    ],
];
