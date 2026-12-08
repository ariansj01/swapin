<?php
/**
 * سواپین — پروفایل دسته‌ی «real_estate» (Adjustment Engine مرحله ۳).
 *
 * زیرساخت آماده؛ اما چون هنوز «داده‌ی معتبر/ضریب مستند» برای املاک نداریم،
 * core.adjustment.coefficients.real_estate خالی است و هیچ‌یک از این قوانین
 * به‌صورت پیش‌فرض اعمال نمی‌شود (هیچ ضریب تخمینی/غیرمستند ساخته نشده است).
 *
 * نکته‌ی تفکیک: قیمت زمین/آپارتمان/ویلا/تجاری نباید مخلوط شوند. این تفکیک در
 * لایه‌ی Retriever/مقایسه انجام می‌شود؛ در اینجا قاعده‌ی «نوع ملک» فقط زمانی تعدیل
 * می‌کند که ضریب مستند موجود باشد. بررسی سازگاری «قیمت کل ↔ قیمت هر مترمربع» نیز
 * به‌عنوان check ثبت شده تا در صورت ناسازگاری، warning برگردد (بدون تعدیل ساختگی).
 */

declare(strict_types=1);

return [
    'category' => 'real_estate',
    'version'  => 'adj-real-estate-1',

    // موقعیت مکانی (شهر) مبنای تطبیق نمونه است؛ تعدیل دوباره‌ی آن انجام نمی‌شود.
    'retriever_covered' => ['city'],

    'rules' => [
        ['id' => 'area',          'feature' => 'area',          'label' => 'متراژ',       'type' => 'scale',        'clamp' => true],
        ['id' => 'district',      'feature' => 'district',      'label' => 'منطقه/محله',  'type' => 'category',     'clamp' => true],
        ['id' => 'year_built',    'feature' => 'year_built',    'label' => 'سال ساخت',    'type' => 'scale',        'clamp' => true],
        ['id' => 'rooms',         'feature' => 'rooms',         'label' => 'تعداد اتاق',  'type' => 'scale',        'clamp' => true],
        ['id' => 'floor',         'feature' => 'floor',         'label' => 'طبقه',        'type' => 'category',     'clamp' => true],
        ['id' => 'amenities',     'feature' => 'amenities',     'label' => 'امکانات',     'type' => 'count_amount', 'clamp' => false],
        ['id' => 'property_type', 'feature' => 'property_type', 'label' => 'نوع ملک',     'type' => 'category',     'clamp' => true],
        ['id' => 'deed_type',     'feature' => 'deed_type',     'label' => 'نوع سند',     'type' => 'category',     'clamp' => true],
    ],

    // بررسی‌های سازگاری (بدون تعدیل؛ فقط warning).
    'checks' => ['price_per_m2_consistency'],
];
