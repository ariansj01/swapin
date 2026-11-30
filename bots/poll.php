<?php
/**
 * bots/poll.php — اجرای ربات در حالت Long-Polling (مناسب تست لوکال و سرورهای بدون وبهوک).
 *
 * استفاده:
 *   php bots/poll.php                          # همه پلتفرم‌های پیکربندی‌شده
 *   php bots/poll.php --platform=telegram      # فقط تلگرام
 *   php bots/poll.php --once                   # یک دور و خروج (برای تست)
 *
 * توصیه: برای هر پلتفرم یک پروسه‌ی جدا اجرا کنید تا polling موازی باشد.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/bootstrap.php';

$argvList = $argv ?? [];
$once = in_array('--once', $argvList, true);
$only = null;
foreach ($argvList as $a) {
    if (str_starts_with($a, '--platform=')) {
        $only = strtolower(substr($a, 11));
    }
}

$platforms = $only !== null ? [$only] : bot_platforms();
$platforms = array_values(array_filter($platforms, fn($p) => in_array($p, ['telegram', 'bale'], true) && bot_platform_ready($p)));

if (!$platforms) {
    fwrite(STDERR, "هیچ پلتفرم پیکربندی‌شده‌ای یافت نشد. ابتدا bots/secrets.php را تنظیم کنید.\n");
    exit(1);
}

$storageDir = BOT_DIR . '/storage';
if (!is_dir($storageDir)) {
    @mkdir($storageDir, 0775, true);
}
$offsetFile = fn(string $p): string => $storageDir . '/offset_' . $p . '.txt';

$multi = count($platforms) > 1;
$timeout = $once ? 1 : ($multi ? 1 : 30);

fwrite(STDOUT, "شروع polling: " . implode(', ', $platforms) . ($once ? ' (یک دور)' : '') . "\n");

$running = true;
while ($running) {
    foreach ($platforms as $p) {
        $mq = bot_messenger($p);
        $offset = 0;
        if (is_file($offsetFile($p))) {
            $offset = (int) trim((string) @file_get_contents($offsetFile($p)));
        }

        $res = $mq->getUpdates($offset, $timeout);
        if (empty($res['ok'])) {
            fwrite(STDERR, "[{$p}] getUpdates ناموفق: " . ($res['error'] ?: ('HTTP ' . $res['status'])) . "\n");
            usleep(500000);
            continue;
        }

        $updates = $res['body']['result'] ?? [];
        foreach ((array) $updates as $u) {
            $offset = (int) ($u['update_id'] ?? 0) + 1;
            try {
                bot_handle_update($p, $u);
            } catch (Throwable $e) {
                bot_error('poll_handle_failed', ['platform' => $p, 'msg' => $e->getMessage()]);
            }
        }
        if (!empty($updates)) {
            @file_put_contents($offsetFile($p), (string) $offset);
        }

        if ($once) {
            $running = false;
        }
    }
    if (!$once) {
        usleep(200000);
    }
}

fwrite(STDOUT, "پایان polling.\n");
