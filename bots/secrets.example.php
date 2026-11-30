<?php
/**
 * نمونه فایل تنظیمات ربات — این فایل را با نام secrets.php کپی کنید و مقادیر را پر کنید.
 * فایل secrets.php نباید در گیت نگهداری شود.
 */

return [
    // توکن ربات تلگرام از @BotFather
    'telegram_token'    => '123456789:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
    'telegram_username' => 'swaapin_bot',
    // شناسه‌های عددی مدیران ربات تلگرام (کاما جدا) — از @userinfobot
    'telegram_admin_ids' => '111111111',
    // کانال انتشار پیش‌فرض (اختیاری)
    'telegram_channel'  => '@swaapin_channel',

    // آدرس پایه API تلگرام (برای عبور از فیلترینگ از طریق Cloudflare Worker).
    // خالی = پیش‌فرض https://api.telegram.org
    'telegram_api_base' => '',

    // توکن بازوی بله (پنل توسعه‌دهندگان بله)
    'bale_token'        => 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB',
    'bale_username'     => 'swaapin_bot',
    'bale_admin_ids'    => '222222222',
    'bale_channel'      => '',

    // حالت اجرا: polling (پیش‌فرض، مناسب تست لوکال) یا webhook (استقرار روی سرور)
    'mode'              => 'polling',

    // رشته مخفی webhook (تصادفی و طولانی)
    'webhook_secret'    => 'change-this-to-a-long-random-string',

    // آدرس پایه عمومی برای ثبت خودکار webhook، مثل https://swaapin.ir
    'webhook_base'      => '',

    // لاگ اشکال‌زدایی
    'debug'             => true,
];
