<?php
/**
 * سواپین — پروفایل دسته‌ی «real_estate» برای AI Supervisor (مرحله ۵).
 *
 * این پروفایل فقط «ساختار قواعد بررسی» را تعریف می‌کند؛ هیچ قیمت/ضریبی تولید نمی‌کند.
 *
 * قرارداد پروفایل Supervisor:
 *   category, version, key_features, known_brands, conflict_rules,
 *   installment_keywords, checks
 */

declare(strict_types=1);

return [
    'category' => 'real_estate',
    'version'  => 'sup-real-estate-1',

    'key_features' => ['city', 'district', 'area_m2', 'property_type', 'year_built'],

    // املاک «برند» ندارند ⇒ بررسی برند ناشناخته غیرفعال (خالی).
    'known_brands' => [],

    'conflict_rules' => [
        [
            'id'       => 'area_title_conflict',
            'feature'  => 'area_m2',
            'regex'    => '/([0-9۰-۹]{2,4})\s*(?:متر مربع|مترمربع|متری|متر|م2|م۲)/u',
            'unit'     => 1,
            'severity' => 'high',
            'label'    => 'متراژ',
        ],
        [
            'id'       => 'year_built_title_conflict',
            'feature'  => 'year_built',
            'regex'    => '/(?:سال ساخت|ساخت)\s*:?\s*([0-9۰-۹]{4})/u',
            'unit'     => 1,
            'severity' => 'warning',
            'label'    => 'سال ساخت',
        ],
    ],

    // برای املاک، «رهن/اجاره/ودیعه» همان معنای «فقدان قیمت نقدی مستقل» را دارد.
    'installment_keywords' => [
        'اقساط', 'اقساطی', 'قسط', 'قسطی', 'رهن', 'ودیعه', 'اجاره', 'پیش پرداخت',
        'پرداخت ماهانه', 'سفته',
    ],

    'checks' => [
        'price_per_m2_consistency',
        'area_type_consistency',
    ],
];
