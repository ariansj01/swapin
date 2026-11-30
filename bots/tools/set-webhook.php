<?php
/**
 * bots/tools/set-webhook.php — ثبت آدرس وبهوک برای پلتفرم‌ها (CLI).
 *
 * پیش‌نیاز: مقدار webhook_base در bots/secrets.php پر شده باشد.
 *
 *   php bots/tools/set-webhook.php                 # ثبت وبهوک همه پلتفرم‌ها
 *   php bots/tools/set-webhook.php --platform=bale # فقط بله
 *   php bots/tools/set-webhook.php --delete        # حذف وبهوک
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

$argvList = $argv ?? [];
$delete = in_array('--delete', $argvList, true);
$only = null;
foreach ($argvList as $a) {
    if (str_starts_with($a, '--platform=')) {
        $only = strtolower(substr($a, 11));
    }
}

$platforms = $only !== null ? [$only] : bot_platforms();
if (!$platforms) {
    fwrite(STDERR, "هیچ پلتفرم پیکربندی‌شده‌ای یافت نشد.\n");
    exit(1);
}

$base = bot_webhook_base();
if (!$delete && $base === '') {
    fwrite(STDERR, "مقدار webhook_base در bots/secrets.php تنظیم نشده است.\n");
    exit(1);
}

foreach ($platforms as $p) {
    if (!bot_platform_ready($p)) {
        fwrite(STDOUT, "[{$p}] توکن تنظیم نشده — رد شد.\n");
        continue;
    }
    $mq = bot_messenger($p);
    if ($delete) {
        $res = $mq->deleteWebhook();
        fwrite(STDOUT, "[{$p}] حذف وبهوک: " . (($res['ok'] ?? false) ? 'موفق' : ('ناموفق ' . ($res['error'] ?: ('HTTP ' . $res['status'])))) . "\n");
        continue;
    }
    $url = $base . '/bots/webhook.php?p=' . $p;
    $res = $mq->setWebhook($url, bot_webhook_secret());
    if (!empty($res['ok'])) {
        fwrite(STDOUT, "[{$p}] وبهوک ثبت شد: {$url}\n");
    } else {
        fwrite(STDERR, "[{$p}] ثبت وبهوک ناموفق: " . ($res['error'] ?: ('HTTP ' . $res['status'])) . "\n");
    }
}
