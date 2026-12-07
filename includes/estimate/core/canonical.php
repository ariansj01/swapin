<?php
/**
 * سواپین — هسته‌ی موتور تخمین: مدل کانونیک (توابع خالص).
 *
 * این توابع «عمومی» هستند و در همه‌ی دسته‌ها (دیجیتال، املاک، خودرو) قابل استفاده‌اند:
 * فقط برند/مدل/ویژگی‌های کلیدی می‌گیرند و یک «کلید کانونیک» یکتا می‌سازند که برای
 * تجمیع آمار قیمت، تشخیص تکراری و گزارش‌گیری به‌کار می‌رود.
 *
 * قاعده‌ها:
 *   - برند و مدل از هم جدا می‌شوند (brand جدا، model جدا).
 *   - ظرفیت حافظه/RAM «ویژگی مستقل» هستند؛ وارد کلید مدل نمی‌شوند.
 *   - نسخه‌های مختلف یک مدل با هم ادغام نمی‌شوند (pro ≠ pro max).
 *   - اگر برند یا مدل معلوم نباشد، کلید کانونیک خالی برمی‌گردد (هرگز حدس نزن).
 *
 * «خالص»: بدون DB/شبکه.
 */

declare(strict_types=1);

require_once __DIR__ . '/text.php';

if (!function_exists('estimate_canonical_slug')) {
    /** اسلاگ امن برای بخشی از کلید کانونیک. */
    function estimate_canonical_slug(string $s): string
    {
        return estimate_text_slug($s);
    }
}

if (!function_exists('estimate_canonical_model_key')) {
    /**
     * کلید کانونیک مدل: «brand|model». اگر یکی از دو بخش خالی باشد → '' (نامعلوم).
     *
     * @param string $brand کلید برند (مثل apple, samsung)
     * @param string $model مدل نرمال‌شده (مثل «iphone 14 pro max») — بدون ظرفیت/RAM
     * @return array{key:string,brand:string,model:string}
     */
    function estimate_canonical_model_key(string $brand, string $model): array
    {
        $brandSlug = estimate_canonical_slug($brand);
        $modelSlug = estimate_canonical_slug($model);
        $key = ($brandSlug !== '' && $modelSlug !== '') ? $brandSlug . '|' . $modelSlug : '';
        return ['key' => $key, 'brand' => $brandSlug, 'model' => $modelSlug];
    }
}

if (!function_exists('estimate_canonical_variant_key')) {
    /**
     * کلید ویژگی (variant) — بدون ورود به «کلید مدل» ولی برای تفکیک آماری.
     * مثال: storage=256 | ram=8 | battery=89
     *
     * @param array<string,int|string|null> $parts
     */
    function estimate_canonical_variant_key(array $parts): string
    {
        $out = [];
        foreach ($parts as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $out[] = $k . '=' . $v;
        }
        sort($out);
        return implode('|', $out);
    }
}
