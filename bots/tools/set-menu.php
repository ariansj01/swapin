<?php
/**
 * bots/tools/set-menu.php — ثبت فهرست دستورات و دکمهٔ منوی سایت (Mini App) ربات‌ها (CLI).
 *
 *   php bots/tools/set-menu.php
 *
 * دکمهٔ منو یک Web App است که سایت (APP_URL) را داخل خود پیام‌رسان باز می‌کند.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

$commands = [
    ['command' => 'start',  'description' => 'شروع و منوی اصلی'],
    ['command' => 'menu',   'description' => 'منوی اصلی'],
    ['command' => 'admin',  'description' => 'پنل مدیریت (فقط مدیران)'],
    ['command' => 'help',   'description' => 'راهنما'],
    ['command' => 'cancel', 'description' => 'لغو عملیات جاری'],
    ['command' => 'id',     'description' => 'نمایش شناسه شما'],
];

$payload = json_encode($commands, JSON_UNESCAPED_UNICODE);

// دکمهٔ منوی دائمی: باز کردن سایت داخل پیام‌رسان (Mini App)
$siteUrl = defined('APP_URL') ? (string) APP_URL : '';
$menuButton = $siteUrl !== ''
    ? json_encode([
        'type'    => 'web_app',
        'text'    => 'سایت ' . (defined('APP_NAME') ? APP_NAME : 'سواپین'),
        'web_app' => ['url' => $siteUrl],
    ], JSON_UNESCAPED_UNICODE)
    : '';

foreach (bot_platforms() as $p) {
    $mq = bot_messenger($p);

    $res = $mq->call('setMyCommands', ['commands' => $payload]);
    if (!empty($res['ok'])) {
        fwrite(STDOUT, "[{$p}] دستورات ثبت شد.\n");
    } else {
        fwrite(STDERR, "[{$p}] ثبت دستورات ناموفق: " . ($res['error'] ?: ('HTTP ' . $res['status'])) . "\n");
    }

    if ($menuButton === '') {
        fwrite(STDERR, "[{$p}] APP_URL تنظیم نشده — دکمهٔ منو ثبت نشد.\n");
        continue;
    }
    $res = $mq->call('setChatMenuButton', ['menu_button' => $menuButton]);
    if (!empty($res['ok'])) {
        fwrite(STDOUT, "[{$p}] دکمهٔ منوی سایت ثبت شد: {$siteUrl}\n");
    } else {
        fwrite(STDERR, "[{$p}] ثبت دکمهٔ منو ناموفق: " . ($res['error'] ?: ('HTTP ' . $res['status'])) . "\n");
    }
}
