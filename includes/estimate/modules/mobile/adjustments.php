<?php
/**
 * سواپین — ضرایب تعدیل زیردسته‌ی موبایل (فقط ساختار).
 *
 * قرارداد: estimate_mobile_adjustments(): array
 *   ضرایب تعدیل ویژگی‌ها (باتری/وضعیت بدنه/رجیستری/گارانتی/منطقه/اصل-کپی) با برچسب
 *   initial_assumption. مقادیر باید از config خوانده شوند، نه عدد جادویی داخل کد.
 *
 * فقط ساختار — مقادیر در مرحله‌ی adjustments پر می‌شوند.
 */

declare(strict_types=1);

if (!function_exists('estimate_mobile_adjustments')) {
    /**
     * @return array<string,mixed>
     */
    function estimate_mobile_adjustments(): array
    {
        // TODO(adjustments): خواندن ضرایب از config (subcategories.mobile.adjustments)
        // با برچسب initial_assumption.
        return [];
    }
}
