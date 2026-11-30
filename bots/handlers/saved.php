<?php
/**
 * handlers/saved.php — آگهی‌های ذخیره‌شده (ذخیره/حذف، نمایش لیست).
 */

if (!function_exists('bot_h_saved_callback')) {
    function bot_h_saved_callback(array $ctx, string $a1, int $arg2): void
    {
        if (!bot_require_login($ctx)) {
            return;
        }
        $userId = (int) $ctx['user']['id'];

        switch ($a1) {
            case '':
                bot_h_saved_list($ctx, 1);
                return;
            case 'page':
                bot_h_saved_list($ctx, max(1, $arg2));
                return;
            case 'view':
                bot_h_show_listing($ctx, $arg2, false);
                return;
            case 'remove':
                if (bot_saved_exists($userId, $arg2)) {
                    bot_saved_toggle($userId, $arg2);
                }
                bot_answer_callback($ctx, '💔 حذف شد');
                bot_h_saved_list($ctx, 1);
                return;
        }
    }
}

if (!function_exists('bot_h_saved_list')) {
    function bot_h_saved_list(array $ctx, int $page): void
    {
        $userId = (int) $ctx['user']['id'];
        $perPage = 8;
        $total = bot_saved_count($userId);
        if ($total === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "⭐ هنوز آگهی‌ای ذخیره نکرده‌اید.\nدر صفحه هر آگهی می‌توانید آن را ذخیره کنید.",
                bot_kb([[bot_btn('🔍 جستجوی آگهی', 'srch')], [bot_btn('🔙 منو', 'menu')]])
            );
            return;
        }

        $pg = paginate($total, $perPage, $page);
        $rows = bot_saved_list($userId, $perPage, $pg['offset']);

        $text = "⭐ <b>آگهی‌های ذخیره‌شده</b> (" . fmt_num($total) . ")\n\n";
        $kbRows = [];
        foreach ($rows as $l) {
            $kbRows[] = [bot_btn(bot_short((string) $l['title'], 36), 'saved:view:' . (int) $l['id'])];
        }

        $nav = [];
        if ($pg['has_prev']) {
            $nav[] = bot_btn('⬅️ قبلی', 'saved:page:' . ($pg['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($pg['page']) . ' / ' . fmt_num(max(1, $pg['pages'])), 'res:noop:0');
        if ($pg['has_next']) {
            $nav[] = bot_btn('بعدی ➡️', 'saved:page:' . ($pg['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }

        $kbRows[] = [bot_btn('🏠 منو', 'menu')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}
