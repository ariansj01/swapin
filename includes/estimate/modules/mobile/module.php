<?php
/**
 * سواپین — ماژول زیردسته‌ی «mobile» (دسته: digital).
 *
 * این فایل فقط «ساختار/قرارداد» ماژول را برمی‌گرداند؛ منطق واقعی در فایل‌های کنارِ آن
 * (schema / cleaner / normalizer / classifier / adjustments) قرار دارد و در مراحل
 * بعدی پر می‌شود. هیچ منطق ساختگی اینجا نوشته نشده است.
 *
 * قرارداد کامل: includes/estimate/core/module.php → estimate_module_contract().
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/cleaner.php';
require_once __DIR__ . '/normalizer.php';
require_once __DIR__ . '/classifier.php';
require_once __DIR__ . '/adjustments.php';

return [
    'subcategory' => 'mobile',
    'category'    => 'digital',
    'schema'      => 'estimate_mobile_schema',
    'cleaner'     => 'estimate_mobile_clean',
    'normalizer'  => 'estimate_mobile_normalize',
    'classifier'  => 'estimate_mobile_classify',
    'adjustments' => 'estimate_mobile_adjustments',
];
