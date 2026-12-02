<?php
/**
 * bots/bootstrap.php — بارگذاری هسته سایت (config) و هسته ربات.
 * این فایل نقطه ورود مشترک webhook.php و poll.php و cron/notify.php است.
 */

// در حالت CLI نیازی به session نیست (config.php با این ثابت از session_start صرف‌نظر می‌کند)
if (!defined('SKIP_SESSION')) {
    define('SKIP_SESSION', PHP_SAPI === 'cli');
}

// هسته سایت — همان DB و توابع کمکی پروژه
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/sms.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/admin.php';

// پیکربندی و هسته ربات
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core/logger.php';
require_once __DIR__ . '/core/http.php';
require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/messenger.php';
require_once __DIR__ . '/core/state.php';
require_once __DIR__ . '/core/text.php';
require_once __DIR__ . '/core/keyboard.php';
require_once __DIR__ . '/repos/catalog.php';
require_once __DIR__ . '/repos/account.php';
require_once __DIR__ . '/repos/admin.php';
require_once __DIR__ . '/repos/publish.php';
require_once __DIR__ . '/core/router.php';

// هندلرها (توابع bot_h_* که router به آن‌ها مسیر می‌دهد)
require_once __DIR__ . '/handlers/start.php';
require_once __DIR__ . '/handlers/browse.php';
require_once __DIR__ . '/handlers/mine.php';
require_once __DIR__ . '/handlers/saved.php';
require_once __DIR__ . '/handlers/notify.php';
require_once __DIR__ . '/handlers/publish.php';
require_once __DIR__ . '/handlers/admin.php';

// آماده‌سازی جداول ربات (سبک — فقط در صورت نبود)
bot_ensure_tables();
