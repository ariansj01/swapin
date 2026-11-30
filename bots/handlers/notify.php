<?php
/**
 * handlers/notify.php — اعلان‌های کاربر و ارسال اعلان‌های معاملاتی.
 */

if (!function_exists('bot_notif_send_pending')) {
    /**
     * ارسال اعلان‌های خوانده‌نشده‌ای که هنوز در ربات به کاربر نرسیده‌اند.
     *
     * @return int تعداد اعلان‌های ارسال‌شده
     */
    function bot_notif_send_pending(string $platform, int $userId, int $chatId): int
    {
        $rows = bot_notifications_unpushed($userId, 20);
        if (!$rows) {
            return 0;
        }
        $mq = bot_messenger($platform);
        $sent = 0;
        foreach ($rows as $n) {
            $text = '🔔 <b>' . bot_esc((string) $n['title']) . '</b>';
            if (!empty($n['body'])) {
                $text .= "\n" . bot_esc((string) $n['body']);
            }
            $kb = null;
            if (!empty($n['link'])) {
                $kb = bot_kb([[bot_url_btn('🌐 مشاهده', (string) $n['link'])]]);
            }
            $res = $mq->sendMessage($chatId, $text, $kb);
            if (!empty($res['ok'])) {
                bot_notified_once($userId, (int) $n['id']);
                $sent++;
            }
        }
        return $sent;
    }
}

if (!function_exists('bot_h_notif_callback')) {
    function bot_h_notif_callback(array $ctx, string $a1, int $arg2): void
    {
        if (!bot_require_login($ctx)) {
            return;
        }
        $userId = (int) $ctx['user']['id'];

        switch ($a1) {
            case '':
                bot_h_notif_list($ctx, 1);
                return;
            case 'page':
                bot_h_notif_list($ctx, max(1, $arg2));
                return;
            case 'view':
                bot_notification_mark_read($userId, $arg2);
                bot_h_notif_view($ctx, $arg2);
                return;
            case 'all':
                bot_notifications_mark_all_read($userId);
                bot_answer_callback($ctx, '✅ همه خوانده شد');
                bot_h_notif_list($ctx, 1);
                return;
        }
    }
}

if (!function_exists('bot_h_notif_list')) {
    function bot_h_notif_list(array $ctx, int $page): void
    {
        $userId = (int) $ctx['user']['id'];
        $perPage = 8;
        $total = (int) (DB::fetch('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ?', [$userId])['c'] ?? 0);
        $unread = bot_notifications_unread_count($userId);

        if ($total === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "🔔 هنوز اعلانی ندارید.",
                bot_kb([[bot_btn('🔙 منو', 'menu')]])
            );
            return;
        }

        $pg = paginate($total, $perPage, $page);
        $rows = bot_notifications_list($userId, $perPage, $pg['offset']);

        $text = "🔔 <b>اعلان‌ها</b>";
        if ($unread > 0) {
            $text .= " — " . fmt_num($unread) . " خوانده‌نشده";
        }
        $text .= "\n\n";

        $kbRows = [];
        foreach ($rows as $n) {
            $mark = ((int) $n['is_read'] === 0) ? '🔵 ' : '⚪ ';
            $kbRows[] = [bot_btn($mark . bot_short((string) $n['title'], 38), 'notif:view:' . (int) $n['id'])];
        }

        $nav = [];
        if ($pg['has_prev']) {
            $nav[] = bot_btn('⬅️ قبلی', 'notif:page:' . ($pg['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($pg['page']) . ' / ' . fmt_num(max(1, $pg['pages'])), 'res:noop:0');
        if ($pg['has_next']) {
            $nav[] = bot_btn('بعدی ➡️', 'notif:page:' . ($pg['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }

        if ($unread > 0) {
            $kbRows[] = [bot_btn('✅ خواندن همه', 'notif:all:0')];
        }
        $kbRows[] = [bot_btn('🏠 منو', 'menu')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

if (!function_exists('bot_h_notif_view')) {
    function bot_h_notif_view(array $ctx, int $id): void
    {
        $userId = (int) $ctx['user']['id'];
        $n = DB::fetch('SELECT * FROM notifications WHERE id = ? AND user_id = ? LIMIT 1', [$id, $userId]);
        if (!$n) {
            bot_h_notif_list($ctx, 1);
            return;
        }
        $text = "🔔 <b>" . bot_esc((string) $n['title']) . "</b>\n\n";
        if (!empty($n['body'])) {
            $text .= bot_esc((string) $n['body']) . "\n\n";
        }
        if (!empty($n['created_at'])) {
            $text .= '<i>' . bot_esc(timeago((string) $n['created_at'])) . '</i>';
        }
        $rows = [];
        if (!empty($n['link'])) {
            $rows[] = [bot_url_btn('🌐 مشاهده', (string) $n['link'])];
        }
        $rows[] = [bot_btn('🔙 اعلان‌ها', 'notif'), bot_btn('🏠 منو', 'menu')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}
