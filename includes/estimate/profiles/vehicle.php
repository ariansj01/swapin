<?php
/**
 * سواپین — پروفایل دسته‌ی «vehicle» (Adjustment Engine مرحله ۳).
 *
 * زیرساخت آماده؛ اما چون هنوز «داده‌ی معتبر/ضریب مستند» برای خودرو نداریم،
 * core.adjustment.coefficients.vehicle خالی است و بنابراین هیچ‌یک از این قوانین
 * به‌صورت پیش‌فرض اعمال نمی‌شود (هیچ ضریب تخمینی/غیرمستند ساخته نشده است).
 *
 * با اضافه‌شدن داده‌ی واقعی، فقط اعداد را در config پر می‌کنیم؛ کد دست‌نمی‌خورد.
 */

declare(strict_types=1);

return [
    'category' => 'vehicle',
    'version'  => 'adj-vehicle-1',

    // فقط برند/مدل به‌عنوان مبنای تطبیق فرض می‌شود (تا زمانی که Retriever خودرو ساخته شود).
    'retriever_covered' => ['brand', 'model'],

    'rules' => [
        ['id' => 'year',           'feature' => 'year',           'label' => 'سال ساخت',   'type' => 'scale',    'clamp' => true],
        ['id' => 'mileage_km',     'feature' => 'mileage_km',     'label' => 'کارکرد',     'type' => 'scale',    'clamp' => true],
        ['id' => 'body_condition', 'feature' => 'body_condition', 'label' => 'وضعیت بدنه', 'type' => 'category', 'clamp' => true],
        ['id' => 'engine_health',  'feature' => 'engine_health',  'label' => 'سلامت موتور', 'type' => 'category', 'clamp' => true],
        ['id' => 'transmission',   'feature' => 'transmission',   'label' => 'گیربکس',     'type' => 'category', 'clamp' => true],
        ['id' => 'trim',           'feature' => 'trim',           'label' => 'تیپ و آپشن',  'type' => 'category', 'clamp' => true],
        ['id' => 'color',          'feature' => 'color',          'label' => 'رنگ',        'type' => 'category', 'clamp' => true],
    ],
];
