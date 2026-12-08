<?php
/**
 * سواپین — پروفایل «generic» (Adjustment Engine مرحله ۳).
 *
 * پروفایل پیش‌فرض برای دسته‌های ناشناخته: هیچ قانونی ندارد ⇒ قیمت پایه بدون تعدیل
 * برگردانده می‌شود (adjusted_price = base_price). این تضمین می‌کند هسته هرگز روی دسته‌ی
 * ناشناخته تعدیل حدسی انجام ندهد.
 */

declare(strict_types=1);

return [
    'category' => 'generic',
    'version'  => 'adj-generic-1',
    'retriever_covered' => [],
    'rules' => [],
];
