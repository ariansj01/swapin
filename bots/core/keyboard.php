<?php
/**
 * core/keyboard.php — سازنده‌های کیبورد (inline و reply).
 */

if (!function_exists('bot_kb')) {
    /** ساخت inline_keyboard از آرایه ردیف‌ها. */
    function bot_kb(array $rows): array
    {
        return ['inline_keyboard' => array_values($rows)];
    }
}

if (!function_exists('bot_btn')) {
    function bot_btn(string $text, string $callback): array
    {
        return ['text' => $text, 'callback_data' => $callback];
    }
}

if (!function_exists('bot_url_btn')) {
    function bot_url_btn(string $text, string $url): array
    {
        return ['text' => $text, 'url' => $url];
    }
}

if (!function_exists('bot_contact_kb')) {
    /** کیبورد درخواست شماره تماس (ارسال شماره) + بازگشت. */
    function bot_contact_kb(): array
    {
        return [
            'keyboard' => [
                [['text' => '📱 ارسال شماره من', 'request_contact' => true]],
                [['text' => '⌨️ ورود دستی شماره']],
            ],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ];
    }
}

if (!function_exists('bot_remove_kb')) {
    function bot_remove_kb(): array
    {
        return ['remove_keyboard' => true];
    }
}

if (!function_exists('bot_main_menu_kb')) {
    /** منوی اصلی کاربر. برای مدیران، دکمه ورود به پنل مدیریت اضافه می‌شود. */
    function bot_main_menu_kb(bool $isAdmin = false): array
    {
        $rows = [
            [bot_btn('🔍 جستجوی آگهی', 'srch')],
            [bot_btn('➕ ثبت آگهی جدید', 'create'), bot_btn('📦 آگهی‌های من', 'mine')],
            [bot_btn('⭐ ذخیره‌شده‌ها', 'saved'), bot_btn('🔔 اعلان‌ها', 'notif')],
            [bot_btn('👤 حساب کاربری', 'profile')],
        ];
        if ($isAdmin) {
            $rows[] = [bot_btn('🛠 پنل مدیریت', 'adm')];
        }
        return bot_kb($rows);
    }
}

if (!function_exists('bot_back_row')) {
    function bot_back_row(string $callback = 'menu', string $label = '🔙 بازگشت'): array
    {
        return [bot_btn($label, $callback)];
    }
}
