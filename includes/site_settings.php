<?php
/**
 * site_settings.php — تنظیمات قابل‌ویرایش سایت (key-value).
 *
 * منبع واحد آستانه‌های سئو (حداقل آگهی برای ایندکس، پنجرهٔ بازبینی صفحات کم‌آگهی).
 * مقادیر از پنل ادمین (admin/seo_settings.php) خوانده/نوشته می‌شوند.
 * جدول به‌صورت lazy ساخته می‌شود؛ در نبود جدول، مقدار پیش‌فرض برگردانده می‌شود.
 */

if (!function_exists('swaapin_settings_table_exists')) {
    function swaapin_settings_table_exists(): bool {
        // بدون کش دائمی: جدول به‌صورت lazy ساخته می‌شود و باید بلافاصله پس از ساخت دیده شود.
        return function_exists('db_has_table') && db_has_table('site_settings');
    }
}

if (!function_exists('swaapin_ensure_settings_table')) {
    function swaapin_ensure_settings_table(): void {
        if (swaapin_settings_table_exists()) {
            return;
        }
        try {
            DB::query(
                "CREATE TABLE IF NOT EXISTS `site_settings` (
                    `k` VARCHAR(191) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `v` TEXT COLLATE utf8mb4_unicode_ci NULL,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`k`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('site_settings_create_fail', ['msg' => $e->getMessage()]);
            }
        }
    }
}

if (!function_exists('swaapin_setting_get')) {
    /** خواندن مقدار یک تنظیم؛ در نبود جدول/کلید، پیش‌فرض برگردانده می‌شود. */
    function swaapin_setting_get(string $key, string $default = ''): string {
        if ($key === '' || !swaapin_settings_table_exists()) {
            return $default;
        }
        try {
            $row = DB::fetch('SELECT v FROM site_settings WHERE k = ? LIMIT 1', [$key]);
        } catch (Throwable $e) {
            return $default;
        }
        if ($row === null || !array_key_exists('v', $row) || $row['v'] === null) {
            return $default;
        }
        return (string) $row['v'];
    }
}

if (!function_exists('swaapin_setting_int')) {
    /** خواندن تنظیم عددی؛ مقدار نامعتبر → پیش‌فرض. */
    function swaapin_setting_int(string $key, int $default): int {
        $raw = trim(swaapin_setting_get($key, (string) $default));
        return is_numeric($raw) ? (int) $raw : $default;
    }
}

if (!function_exists('swaapin_setting_set')) {
    /** ذخیرهٔ یک تنظیم (ساخت جدول در صورت نبود). */
    function swaapin_setting_set(string $key, string $value): bool {
        if ($key === '') {
            return false;
        }
        swaapin_ensure_settings_table();
        if (!swaapin_settings_table_exists()) {
            return false;
        }
        try {
            DB::query(
                'INSERT INTO site_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)',
                [$key, $value]
            );
            return true;
        } catch (Throwable $e) {
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('site_settings_set_fail', ['key' => $key, 'msg' => $e->getMessage()]);
            }
            return false;
        }
    }
}

if (!function_exists('swaapin_min_listings_for_index')) {
    /**
     * آستانهٔ ایندکس صفحات لیستی: حداقل تعداد «آگهی واقعی».
     * پیش‌فرض ۶ (SWAAPIN_MIN_LISTINGS_FOR_INDEX)؛ قابل تنظیم از پنل ادمین.
     */
    function swaapin_min_listings_for_index(): int {
        $default = defined('SWAAPIN_MIN_LISTINGS_FOR_INDEX') ? (int) SWAAPIN_MIN_LISTINGS_FOR_INDEX : 6;
        return max(1, swaapin_setting_int('seo_min_listings_for_index', $default));
    }
}

if (!function_exists('swaapin_low_listing_review_min_days')) {
    /** حد پایین پنجرهٔ بازبینی صفحات کم‌آگهی (روز) — پیش‌فرض ۶۰. */
    function swaapin_low_listing_review_min_days(): int {
        return max(1, swaapin_setting_int('seo_low_listing_review_min_days', 60));
    }
}

if (!function_exists('swaapin_low_listing_review_max_days')) {
    /** حد بالای پنجرهٔ بازبینی صفحات کم‌آگهی (روز) — پیش‌فرض ۹۰ (هرگز کمتر از حد پایین). */
    function swaapin_low_listing_review_max_days(): int {
        return max(swaapin_low_listing_review_min_days(), swaapin_setting_int('seo_low_listing_review_max_days', 90));
    }
}

if (!function_exists('swaapin_low_listing_real_threshold')) {
    /** آستانهٔ «آگهی واقعی کم» برای ورود به فهرست بازبینی — پیش‌فرض ۲ (<۲ آگهی واقعی). */
    function swaapin_low_listing_real_threshold(): int {
        return max(1, swaapin_setting_int('seo_low_listing_real_threshold', 2));
    }
}
