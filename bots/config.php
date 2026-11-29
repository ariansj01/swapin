<?php
/**
 * bots/config.php — تنظیمات ربات تلگرام و بازوی بله
 *
 * مقادیر حساس از bots/secrets.php خوانده می‌شوند (این فایل را کپی و پر کنید).
 * در نبود فایل، از متغیرهای محیطی با پیشوند BOT_ استفاده می‌شود.
 *   مثال: BOT_TELEGRAM_TOKEN, BOT_BALE_TOKEN, BOT_WEBHOOK_SECRET, BOT_MODE
 */

if (!function_exists('bot_secrets')) {
    function bot_secrets(): array {
        static $secrets = null;
        if ($secrets !== null) {
            return $secrets;
        }
        $secrets = [];
        $path = __DIR__ . '/secrets.php';
        if (is_file($path)) {
            $loaded = require $path;
            if (is_array($loaded)) {
                $secrets = $loaded;
            }
        }
        return $secrets;
    }
}

if (!function_exists('bot_cfg')) {
    /** خواندن یک کلید تنظیمات: اول secrets.php، سپس ENV با پیشوند BOT_. */
    function bot_cfg(string $key, $default = null) {
        $secrets = bot_secrets();
        if (array_key_exists($key, $secrets) && $secrets[$key] !== '' && $secrets[$key] !== null) {
            return $secrets[$key];
        }
        $env = getenv('BOT_' . strtoupper($key));
        return ($env !== false && $env !== '') ? $env : $default;
    }
}

if (!defined('BOT_DIR')) {
    define('BOT_DIR', __DIR__);
}

/** توکن ربات برای یک پلتفرم (telegram|bale). */
function bot_token(string $platform): string {
    return (string) bot_cfg($platform . '_token', '');
}

/** یوزرنیم ربات (بدون @) برای ساخت لینک و نمایش. */
function bot_username(string $platform): string {
    return ltrim((string) bot_cfg($platform . '_username', ''), '@');
}

/** حالت اجرا: polling | webhook */
function bot_mode(): string {
    $mode = strtolower((string) bot_cfg('mode', 'polling'));
    return in_array($mode, ['polling', 'webhook'], true) ? $mode : 'polling';
}

/** رشته مخفی برای تأیید درخواست‌های webhook. */
function bot_webhook_secret(): string {
    return (string) bot_cfg('webhook_secret', '');
}

/** آدرس پایه وبهوک (برای ثبت خودکار setWebhook). */
function bot_webhook_base(): string {
    return rtrim((string) bot_cfg('webhook_base', ''), '/');
}

/** آیا پلتفرم پیکربندی شده است (توکن دارد)؟ */
function bot_platform_ready(string $platform): bool {
    return bot_token($platform) !== '';
}

/** فهرست پلتفرم‌های فعال. */
function bot_platforms(): array {
    $list = [];
    foreach (['telegram', 'bale'] as $p) {
        if (bot_platform_ready($p)) {
            $list[] = $p;
        }
    }
    return $list;
}

/**
 * شناسه‌های عددی مدیران ربات روی یک پلتفرم.
 * علاوه بر لیست config، حساب‌های سایت با role=admin که لینک شده‌اند نیز مدیر محسوب می‌شوند.
 */
function bot_admin_ids(string $platform): array {
    $raw = bot_cfg($platform . '_admin_ids', []);
    if (is_string($raw)) {
        $raw = array_filter(array_map('trim', explode(',', $raw)));
    }
    if (!is_array($raw)) {
        $raw = [];
    }
    $ids = array_map('intval', array_filter($raw, fn($v) => $v !== ''));
    $ids = array_values(array_unique(array_filter($ids)));

    // مدیران لینک‌شده از سایت
    try {
        if (function_exists('bot_linked_admin_ids')) {
            $ids = array_values(array_unique(array_merge($ids, bot_linked_admin_ids($platform))));
        }
    } catch (Throwable) {
        // نادیده گرفتن خطا هنگام نبود جداول
    }

    return $ids;
}

/** کانال انتشار پیش‌فرض (مثل @swaapin_channel یا -100...) — برای پنل مدیریت. */
function bot_publish_channel(string $platform): string {
    return trim((string) bot_cfg($platform . '_channel', ''));
}

/** فعال بودن لاگ اشکال‌زدایی. */
function bot_debug(): bool {
    $v = bot_cfg('debug', null);
    if ($v === null) {
        return function_exists('app_is_production') ? !app_is_production() : true;
    }
    return (bool) $v;
}

/** حداکثر تعداد تصویر آگهی (هم‌راستا با سایت). */
if (!defined('BOT_MAX_IMAGES')) {
    define('BOT_MAX_IMAGES', defined('MAX_IMAGES') ? MAX_IMAGES : 8);
}
