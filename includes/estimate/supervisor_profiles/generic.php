<?php
/**
 * سواپین — پروفایل «generic» برای AI Supervisor (مرحله ۵).
 *
 * پروفایل پیش‌فرض برای دسته‌های ناشناخته: هیچ قانون تناقض/برند اختصاصی ندارد ⇒ بررسی
 * محلی فقط موارد عمومی (عنوان/توضیحات/مدل/تکرار/اقساط) را می‌سنجد. Supervisor هرگز روی
 * دسته‌ی ناشناخته «قاعده‌ی ساختگی» اعمال نمی‌کند.
 *
 * قرارداد پروفایل Supervisor:
 *   category             : string
 *   version              : string
 *   key_features         : string[]   ویژگی‌های کلیدی دسته
 *   known_brands         : string[]   برندهای شناخته‌شده (lowercase؛ خالی = بدون بررسی برند)
 *   conflict_rules       : array      قواعد تناقض عنوان↔ویژگی
 *                        [{id, feature, regex, unit, severity, label}]
 *   installment_keywords : string[]   نشانه‌های قیمت‌گذاری اقساطی/بدون قیمت نقدی مستقل
 *   checks               : string[]   بررسی‌های سازگاری (نمادین؛ منطق در هسته/AI)
 */

declare(strict_types=1);

return [
    'category' => 'generic',
    'version'  => 'sup-generic-1',

    'key_features' => [],

    // خالی ⇒ بررسی «برند ناشناخته» برای دسته‌ی ناشناخته انجام نمی‌شود.
    'known_brands' => [],

    'conflict_rules' => [],

    // نشانه‌های عمومی «قیمت‌گذاری اقساطی/بدون قیمت نقدی مستقل» (initial_assumption).
    'installment_keywords' => [
        'اقساط', 'اقساطی', 'قسط', 'قسطی', 'سفته', 'پرداخت ماهانه', 'پیش پرداخت',
    ],

    'checks' => [],
];
