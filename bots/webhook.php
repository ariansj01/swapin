<?php
/**
 * bots/webhook.php — نقطه ورود وبهوک (تلگرام و بازه بله).
 *
 * آدرس ثبت وبهوک:
 *   https://example.com/bots/webhook.php?p=telegram
 *   https://example.com/bots/webhook.php?p=bale
 */

require_once __DIR__ . '/bootstrap.php';

$platform = strtolower((string) ($_GET['p'] ?? 'telegram'));
if (!in_array($platform, ['telegram', 'bale'], true)) {
    http_response_code(404);
    echo 'not found';
    exit;
}

if (!bot_platform_ready($platform)) {
    http_response_code(503);
    echo 'bot not configured';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo 'method not allowed';
    exit;
}

// تأیید رشته مخفی وبهوک (در صورت تنظیم)
$secret = bot_webhook_secret();
if ($secret !== '') {
    $sent = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ($_SERVER['HTTP_X_BOT_API_SECRET_TOKEN'] ?? ''));
    if ($sent === '' || !hash_equals($secret, $sent)) {
        http_response_code(403);
        echo 'forbidden';
        exit;
    }
}

$raw = (string) file_get_contents('php://input');
$update = json_decode($raw, true);
if (is_array($update)) {
    bot_handle_update($platform, $update);
}

http_response_code(200);
echo 'ok';
