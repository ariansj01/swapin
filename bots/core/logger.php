<?php
/**
 * core/logger.php — لاگ ساده رویدادهای ربات در فایل و جدول bot_logs.
 */

if (!function_exists('bot_log')) {
    function bot_log(string $kind, array $data = []): void {
        $line = json_encode([
            'ts'      => date('Y-m-d H:i:s'),
            'kind'    => $kind,
            'data'    => $data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (bot_debug()) {
            $dir = STORAGE_DIR . '/logs';
            if (is_dir($dir) && is_writable($dir)) {
                @file_put_contents($dir . '/bot.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
            }
        }
    }
}

if (!function_exists('bot_error')) {
    function bot_error(string $message, array $context = []): void {
        bot_log('error', ['message' => $message] + $context);
        if (bot_debug()) {
            $dir = STORAGE_DIR . '/logs';
            if (is_dir($dir) && is_writable($dir)) {
                @file_put_contents(
                    $dir . '/bot-error.log',
                    date('Y-m-d H:i:s') . ' ' . $message . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) . PHP_EOL,
                    FILE_APPEND | LOCK_EX
                );
            }
        }
    }
}
