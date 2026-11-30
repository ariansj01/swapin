<?php
/**
 * bots/cron/notify.php — ارسال اعلان‌های معاملاتی سایت به کاربران متصل در ربات.
 * این اسکریپت را با cron هر چند دقیقه یک‌بار اجرا کنید (CLI).
 *
 *   php bots/cron/notify.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

$total = 0;
foreach (bot_platforms() as $platform) {
    $offset = 0;
    $pageSize = 500;
    while (true) {
        $users = bot_users_linked($platform, $pageSize, $offset);
        if (!$users) {
            break;
        }
        foreach ($users as $u) {
            $userId = (int) ($u['user_id'] ?? 0);
            $chatId = (int) ($u['chat_id'] ?? 0);
            if ($userId <= 0 || $chatId === 0) {
                continue;
            }
            try {
                $total += bot_notif_send_pending($platform, $userId, $chatId);
            } catch (Throwable $e) {
                bot_error('cron_notify_failed', ['platform' => $platform, 'user_id' => $userId, 'msg' => $e->getMessage()]);
            }
        }
        $offset += $pageSize;
        if (count($users) < $pageSize) {
            break;
        }
    }
}

fwrite(STDOUT, "اعلان‌های ارسال‌شده: {$total}\n");
