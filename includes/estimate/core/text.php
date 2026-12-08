<?php
/**
 * سواپین — هسته‌ی موتور تخمین: نرمال‌سازی متن (توابع خالص).
 *
 * این توابع هیچ وابستگی به DB/شبکه ندارند و برای تطبیق مطمئن متن فارسی/انگلیسی
 * به‌کار می‌روند: یکسان‌سازی ی/ک عربی، ارقام فارسی/عربی، نیم‌فاصله (ZWNJ)، اعراب و
 * فاصله‌گذاری بین حرف فارسی و رقم.
 *
 * نکته: با نرمال‌سازی ZWNJ به فاصله، کلیدهای خرابِ مثل «حافظهٔ داخلی» (با نیم‌فاصله)
 * و «حافظه داخلی» به یک شکل واحد می‌رسند.
 */

declare(strict_types=1);

if (!function_exists('estimate_text_normalize')) {
    /** نرمال‌سازی متن برای تطبیق. */
    function estimate_text_normalize(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');

        // یکسان‌سازی ی/ک عربی و همزه‌ها/ه‌ی پایانی
        $s = str_replace(
            ['ي', 'ك', 'ى', 'ۀ', 'ة', 'ؤ', 'إ', 'أ', 'آ'],
            ['ی', 'ک', 'ی', 'ه', 'ه', 'و', 'ا', 'ا', 'ا'],
            $s
        );

        // ارقام فارسی/عربی → ASCII
        $s = str_replace(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $s
        );

        // نیم‌فاصله/نویسه‌های کنترلی جهت‌دهی و کشیده‌ی عربی → فاصله
        $s = preg_replace('/[\x{200b}\x{200c}\x{200d}\x{200e}\x{200f}\x{202a}-\x{202e}\x{0640}]/u', ' ', $s) ?? $s;

        // حذف اعراب
        $s = preg_replace('/[\x{064b}-\x{0652}\x{0670}]/u', '', $s) ?? $s;

        // درج فاصله بین حرف فارسی و رقم (دو طرف) تا «17مکس» → «17 مکس»
        $s = preg_replace('/(?<=[\x{0600}-\x{06ff}])(?=[0-9])|(?<=[0-9])(?=[\x{0600}-\x{06ff}])/u', ' ', $s) ?? $s;

        // حذف هر چیز غیر حرف/رقم
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}

if (!function_exists('estimate_text_tokens')) {
    /**
     * توکن‌های یک متن نرمال‌شده.
     *
     * @return array<int,string>
     */
    function estimate_text_tokens(string $s): array
    {
        $n = estimate_text_normalize($s);
        return $n === '' ? [] : explode(' ', $n);
    }
}

if (!function_exists('estimate_text_has_token')) {
    /** آیا توکن (یا عبارت چندکلمه‌ای) دقیقاً در متن نرمال‌شده وجود دارد؟ */
    function estimate_text_has_token(string $normalizedHaystack, string $needle): bool
    {
        $n = estimate_text_normalize($needle);
        if ($n === '' || $normalizedHaystack === '') {
            return false;
        }
        return str_contains(' ' . $normalizedHaystack . ' ', ' ' . $n . ' ');
    }
}

if (!function_exists('estimate_text_slug')) {
    /** اسلاگ امن (حروف/ارقام/خط تیره) برای ساخت کلید کانونیک. */
    function estimate_text_slug(string $s): string
    {
        $n = str_replace(' ', '-', estimate_text_normalize($s));
        return trim((string) preg_replace('/-+/u', '-', $n), '-');
    }
}
