<?php
/**
 * سواپین — پروفایل دسته‌ی «digital» (Adjustment Engine مرحله ۳).
 *
 * این فایل فقط «ساختار قوانین» را تعریف می‌کند (feature/type/برچسب/وضعیت پوشش Retriever).
 * «اعداد» ضرایب در config متمرکز است: core.adjustment.coefficients.digital.<rule_id>
 * اگر ضریبی در config نبود، آن قاعده اعمال نمی‌شود (هیچ ضریب ساختگی‌ای ساخته نمی‌شود).
 *
 * قرارداد پروفایل:
 *   category           : string   اسلاگ دسته
 *   version            : string   نسخه‌ی پروفایل (برای Explainability)
 *   retriever_covered  : string[] ویژگی‌هایی که Retriever از قبل در انتخاب نمونه لحاظ کرده
 *                                 ⇒ تعدیل دوباره ممنوع (Double Adjustment Prevention)
 *   rules              : array    قوانین تعدیل (feature/type/label/clamp)
 *   checks             : string[] بررسی‌های سازگاری (اختیاری)
 */

declare(strict_types=1);

return [
    'category' => 'digital',
    'version'  => 'adj-digital-1',

    // ویژگی‌هایی که Retriever در تطبیق/انتخاب نمونه به‌کار برده است؛ تعدیل دوباره = ممنوع.
    // (منطبق با core.retriever.weights: brand/model/storage/condition)
    'retriever_covered' => ['brand', 'model', 'storage_gb', 'condition'],

    'rules' => [
        [
            'id'      => 'battery_health',
            'feature' => 'battery_health',
            'label'   => 'سلامت باتری',
            'type'    => 'scale',
            'clamp'   => true,
        ],
        [
            'id'      => 'body_condition',
            'feature' => 'body_condition',
            'label'   => 'وضعیت ظاهری',
            'type'    => 'category',
            'clamp'   => true,
        ],
        [
            'id'      => 'registered',
            'feature' => 'registered',
            'label'   => 'رجیستری',
            'type'    => 'boolean',
            'clamp'   => true,
        ],
    ],
];
