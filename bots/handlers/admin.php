<?php
/**
 * handlers/admin.php — پنل مدیریت ربات (آگهی، کاربر، آمار، تخلف، تبلیغات، پیام همگانی، انتشار در کانال).
 * تنها با شناسه‌های مدیر (is_admin) در دسترس است.
 */

/* ─────────────────────────── کمکی‌ها ─────────────────────────── */

if (!function_exists('bot_admin_guard')) {
    /** اطمینان از مدیر بودن؛ در غیر این‌صورت پیام و false. */
    function bot_admin_guard(array $ctx): bool
    {
        if (bot_ctx_is_admin($ctx)) {
            return true;
        }
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '⛔ دسترسی به پنل مدیریت مجاز نیست.', bot_main_menu_kb());
        return false;
    }
}

if (!function_exists('bot_admin_review_label')) {
    function bot_admin_review_label($v): string
    {
        return match ((string) $v) {
            'pending'  => '⏳ در انتظار',
            'approved' => '✅ تأییدشده',
            'rejected' => '⛔ رد‌شده',
            default    => '—',
        };
    }
}

if (!function_exists('bot_admin_status_label')) {
    function bot_admin_status_label($v): string
    {
        return match ((string) $v) {
            'active'   => '✅ فعال',
            'reserved' => '🔒 رزرو',
            'expired'  => '⏸ غیرفعال',
            'traded'   => '🤝 معاوضه‌شده',
            'sold'     => '💵 فروخته‌شده',
            'inactive' => '⏸ غیرفعال',
            'paused'   => '⏸ متوقف',
            'draft'    => '📝 پیش‌نویس',
            'deleted'  => '🗑 حذف‌شده',
            default     => (string) $v,
        };
    }
}

if (!function_exists('bot_admin_menu_kb')) {
    function bot_admin_menu_kb(): array
    {
        $pending = bot_admin_pending_count();
        return bot_kb([
            [bot_btn('📊 آمار سایت', 'adm:stats')],
            [bot_btn('⏳ آگهی‌های در انتظار (' . fmt_num($pending) . ')', 'adm:l'), bot_btn('🔎 جستجوی آگهی', 'adm:ls')],
            [bot_btn('📢 درخواست‌های انتشار (' . fmt_num(bot_publish_pending_count()) . ')', 'adm:pr')],
            [bot_btn('👥 کاربران', 'adm:u:p:1'), bot_btn('🔎 جستجوی کاربر', 'adm:us')],
            [bot_btn('⚠️ گزارش‌های تخلف', 'adm:d:open:1'), bot_btn('📣 پیام همگانی', 'adm:bc')],
            [bot_btn('🖼 تبلیغات/بنرها', 'adm:bn:1'), bot_btn('📢 کانال', 'adm:ch')],
            [bot_btn('🏠 منوی کاربری', 'menu')],
        ]);
    }
}

/* ─────────────────────────── منو و ورودی ─────────────────────────── */

if (!function_exists('bot_h_admin_menu')) {
    function bot_h_admin_menu(array $ctx, string $intro = ''): void
    {
        $text = $intro !== '' ? $intro . "\n\n" : '';
        $text .= "🛠 <b>پنل مدیریت</b>\nیک بخش را انتخاب کنید:";
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_admin_menu_kb(), bot_remove_kb());
    }
}

if (!function_exists('bot_h_admin_callback')) {
    function bot_h_admin_callback(array $ctx): void
    {
        if (!bot_admin_guard($ctx)) {
            return;
        }
        $parts = explode(':', (string) ($ctx['callback_data'] ?? ''));
        $action = $parts[1] ?? '';
        $p1 = $parts[2] ?? '';
        $p2 = $parts[3] ?? '';

        switch ($action) {
            case '':
            case 'menu':
                bot_h_admin_menu($ctx);
                return;

            case 'stats':
                bot_h_admin_stats($ctx);
                return;

            /* آگهی‌ها */
            case 'l':
                bot_h_admin_listings_callback($ctx, $p1, $p2);
                return;
            case 'ls':
                bot_h_admin_search_ask($ctx);
                return;

            /* درخواست‌های انتشار */
            case 'pr':
                bot_h_admin_publish_requests_callback($ctx, $p1, $p2);
                return;

            /* کاربران */
            case 'u':
                bot_h_admin_users_callback($ctx, $p1, $p2);
                return;
            case 'us':
                bot_h_admin_user_search_ask($ctx);
                return;

            /* گزارش تخلف */
            case 'd':
                bot_h_admin_disputes_callback($ctx, $p1, $p2);
                return;

            /* پیام همگانی */
            case 'bc':
                bot_h_admin_broadcast_callback($ctx, $p1, $p2);
                return;

            /* تبلیغات */
            case 'bn':
                bot_h_admin_banners_callback($ctx, $p1, $p2);
                return;

            /* کانال */
            case 'ch':
                bot_h_admin_channel_info($ctx);
                return;
        }
    }
}

/* ─────────────────────────── آمار ─────────────────────────── */

if (!function_exists('bot_h_admin_stats')) {
    function bot_h_admin_stats(array $ctx): void
    {
        $s = bot_admin_stats();
        $text = "📊 <b>آمار سایت</b>\n\n";
        $text .= "👥 <b>کاربران</b>\n";
        $text .= "• کل: " . fmt_num($s['users_total']) . "\n";
        $text .= "• فعال: " . fmt_num($s['users_active']) . "\n";
        $text .= "• امروز: " . fmt_num($s['users_today']) . "\n\n";
        $text .= "📦 <b>آگهی‌ها</b>\n";
        $text .= "• کل: " . fmt_num($s['listings_total']) . "\n";
        $text .= "• فعال (تأییدشده): " . fmt_num($s['listings_active']) . "\n";
        $text .= "• در انتظار تأیید: " . fmt_num($s['listings_pending']) . "\n";
        $text .= "• امروز: " . fmt_num($s['listings_today']) . "\n\n";
        $text .= "🤝 <b>معاملات</b>\n";
        $text .= "• کل پیشنهادها: " . fmt_num($s['offers_total']) . "\n";
        $text .= "• در انتظار پاسخ: " . fmt_num($s['offers_pending']) . "\n";
        $text .= "• پذیرفته‌شده: " . fmt_num($s['offers_accepted']) . "\n\n";
        $text .= "🛟 <b>پشتیبانی</b>\n";
        $text .= "• گزارش تخلف باز: " . fmt_num($s['disputes_open']) . "\n";
        $text .= "• تیکت باز: " . fmt_num($s['tickets_open']) . "\n";
        $text .= "• گزارش خطای جدید: " . fmt_num($s['errors_new']);

        $rows = [
            [bot_btn('⏳ آگهی‌های در انتظار', 'adm:l'), bot_btn('⚠️ گزارش تخلف', 'adm:d:open:1')],
            [bot_btn('🔄 به‌روزرسانی', 'adm:stats'), bot_btn('🔙 پنل', 'adm')],
        ];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

/* ─────────────────────────── آگهی‌ها ─────────────────────────── */

if (!function_exists('bot_h_admin_listings_callback')) {
    function bot_h_admin_listings_callback(array $ctx, string $sub, string $arg): void
    {
        switch ($sub) {
            case '':
            case 'p':
                bot_h_admin_listings_list($ctx, $sub === 'p' ? max(1, (int) $arg) : 1);
                return;
            case 'v':
                bot_h_admin_listing_view($ctx, (int) $arg);
                return;
            case 'ap':
                $ok = bot_admin_approve_listing((int) $arg);
                bot_answer_callback($ctx, $ok ? '✅ تأیید شد' : 'خطا در تأیید');
                bot_h_admin_listing_view($ctx, (int) $arg);
                return;
            case 'rj':
                bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_reject_note', ['listing_id' => (int) $arg]);
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    "📝 دلیل رد آگهی #" . (int) $arg . " را بنویسید:",
                    bot_kb([[bot_btn('🔙 انصراف', 'adm:l:v:' . (int) $arg)]])
                );
                return;
            case 'del':
                bot_h_admin_listing_delete_confirm($ctx, (int) $arg);
                return;
            case 'delok':
                $ok = bot_admin_delete_listing((int) $arg);
                bot_answer_callback($ctx, $ok ? '🗑 حذف شد' : 'خطا');
                bot_h_admin_listings_list($ctx, 1);
                return;
            case 'pub':
                bot_h_admin_publish($ctx, (int) $arg);
                return;
        }
    }
}

if (!function_exists('bot_h_admin_listings_list')) {
    function bot_h_admin_listings_list(array $ctx, int $page, string $reviewFilter = 'pending'): void
    {
        $res = bot_admin_listings(['review_status' => $reviewFilter], $page, 8);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "✅ آگهی در انتظار تأییدی وجود ندارد.",
                bot_kb([
                    [bot_btn('🔎 جستجوی همه آگهی‌ها', 'adm:ls')],
                    [bot_btn('🔙 پنل', 'adm')],
                ])
            );
            return;
        }

        $text = "⏳ <b>آگهی‌های در انتظار تأیید</b> (" . fmt_num($res['total']) . ")\n\n";
        $text .= "برای بررسی، روی هر آگهی بزنید:";

        $kbRows = [];
        foreach ($res['rows'] as $l) {
            $kbRows[] = [bot_btn(
                '#' . (int) $l['id'] . ' ' . bot_short((string) $l['title'], 30),
                'adm:l:v:' . (int) $l['id']
            )];
        }

        $nav = [];
        if ($res['page'] > 1) {
            $nav[] = bot_btn('⬅️', 'adm:l:p:' . ($res['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($res['page']) . ' / ' . fmt_num(max(1, $res['pages'])), 'res:noop:0');
        if ($res['page'] < $res['pages']) {
            $nav[] = bot_btn('➡️', 'adm:l:p:' . ($res['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }
        $kbRows[] = [bot_btn('🔎 جستجوی آگهی', 'adm:ls'), bot_btn('🔙 پنل', 'adm')];

        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

if (!function_exists('bot_h_admin_listing_view')) {
    function bot_h_admin_listing_view(array $ctx, int $id): void
    {
        $l = bot_admin_listing_get($id);
        if (!$l) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'آگهی یافت نشد.', bot_kb([[bot_btn('🔙 بازگشت', 'adm:l')]]));
            return;
        }

        $text = "🆔 <b>آگهی #" . (int) $l['id'] . "</b>\n";
        $text .= '<b>' . bot_esc((string) $l['title']) . "</b>\n\n";
        $text .= "وضعیت: " . bot_admin_status_label($l['status'] ?? '') . "\n";
        $text .= "بررسی: " . bot_admin_review_label($l['review_status'] ?? '') . "\n";
        $text .= "🗂 دسته: " . bot_esc((string) ($l['cat_name'] ?? '—')) . "\n";
        $mode = (string) ($l['listing_mode'] ?? 'swap');
        $text .= "🔄 نوع: " . bot_esc(bot_mode_label($mode)) . "\n";
        if ($mode === 'sell' || $mode === 'both') {
            $text .= "💵 قیمت: " . bot_money($l['sell_price'] ?? 0) . "\n";
        }
        $text .= "💰 ارزش تقریبی: " . bot_money($l['estimated_value'] ?? 0) . "\n";
        if (!empty($l['city'])) {
            $text .= "📍 " . bot_esc((string) $l['city']) . "\n";
        }
        $text .= "👤 فروشنده: " . bot_esc((string) ($l['seller_name'] ?? '—')) . " (#" . (int) $l['user_id'] . ")\n";
        $text .= "👁 بازدید: " . fmt_num((int) ($l['views'] ?? 0)) . "\n";
        if (!empty($l['review_note'])) {
            $text .= "\n📝 یادداشت بررسی: " . bot_esc(bot_short((string) $l['review_note'], 160)) . "\n";
        }
        if (!empty($l['created_at'])) {
            $text .= "\n<i>" . bot_esc(timeago((string) $l['created_at'])) . "</i>";
        }

        $rows = [];
        if ((string) ($l['review_status'] ?? '') !== 'approved') {
            $rows[] = [bot_btn('✅ تأیید', 'adm:l:ap:' . $id), bot_btn('⛔ رد', 'adm:l:rj:' . $id)];
        }
        $rows[] = [bot_btn('📢 انتشار در کانال', 'adm:l:pub:' . $id)];
        if (defined('APP_URL')) {
            $rows[] = [bot_url_btn('🌐 مشاهده در سایت', listing_url($id, (string) $l['title']))];
        }
        $rows[] = [bot_btn('👤 پروفایل کاربر', 'adm:u:v:' . (int) $l['user_id'])];
        $rows[] = [bot_btn('🗑 حذف آگهی', 'adm:l:del:' . $id)];
        $rows[] = [bot_btn('⏳ لیست در انتظار', 'adm:l'), bot_btn('🔙 پنل', 'adm')];

        $images = bot_listing_images($id);
        if ($images) {
            $ctx['messenger']->sendPhoto(bot_ctx_chat($ctx), (string) $images[0]['filename'], $text, bot_kb($rows));
        } else {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
        }
    }
}

if (!function_exists('bot_h_admin_listing_delete_confirm')) {
    function bot_h_admin_listing_delete_confirm(array $ctx, int $id): void
    {
        $l = bot_admin_listing_get($id);
        if (!$l) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'آگهی یافت نشد.');
            return;
        }
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "⚠️ حذف آگهی «" . bot_esc(bot_short((string) $l['title'], 50)) . "»؟\nاین عمل قابل بازگشت نیست.",
            bot_kb([
                [bot_btn('🗑 بله، حذف کن', 'adm:l:delok:' . $id)],
                [bot_btn('🔙 انصراف', 'adm:l:v:' . $id)],
            ])
        );
    }
}

if (!function_exists('bot_h_admin_reject_text')) {
    function bot_h_admin_reject_text(array $ctx, string $text): void
    {
        $d = bot_ctx_data($ctx);
        $id = (int) ($d['listing_id'] ?? 0);
        $note = trim($text);
        if ($id <= 0) {
            bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
            bot_h_admin_menu($ctx);
            return;
        }
        if (mb_strlen($note) < 3) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ دلیل خیلی کوتاه است. دوباره بنویسید:');
            return;
        }
        $ok = bot_admin_reject_listing($id, mb_substr($note, 0, 300));
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        bot_answer_callback($ctx, $ok ? '⛔ رد شد' : 'خطا');
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            $ok ? "✅ آگهی #{$id} رد شد و به کاربر اطلاع داده شد." : "❌ رد آگهی ناموفق بود.",
            bot_kb([[bot_btn('⏳ لیست در انتظار', 'adm:l')], [bot_btn('🔙 پنل', 'adm')]])
        );
    }
}

/* ─────────────────────────── جستجوی آگهی ─────────────────────────── */

if (!function_exists('bot_h_admin_search_ask')) {
    function bot_h_admin_search_ask(array $ctx): void
    {
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_search_q', []);
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "🔎 عنوان، توضیح یا کد آگهی را بنویسید:",
            bot_kb([[bot_btn('🔙 پنل', 'adm')]]),
            bot_remove_kb()
        );
    }
}

if (!function_exists('bot_h_admin_search_text')) {
    function bot_h_admin_search_text(array $ctx, string $text): void
    {
        $q = trim($text);
        if (mb_strlen($q) < 2) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ عبارت کوتاه است. دوباره بنویسید:');
            return;
        }
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        $res = bot_admin_listings(['q' => mb_substr($q, 0, 60)], 1, 10);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "😕 آگهی‌ای با «" . bot_esc($q) . "» پیدا نشد.",
                bot_kb([[bot_btn('🔎 جستجوی دیگر', 'adm:ls')], [bot_btn('🔙 پنل', 'adm')]])
            );
            return;
        }
        $kbRows = [];
        foreach ($res['rows'] as $l) {
            $kbRows[] = [bot_btn(
                '#' . (int) $l['id'] . ' ' . bot_short((string) $l['title'], 26) . ' | ' . bot_admin_review_label($l['review_status'] ?? ''),
                'adm:l:v:' . (int) $l['id']
            )];
        }
        $kbRows[] = [bot_btn('🔎 جستجوی دیگر', 'adm:ls'), bot_btn('🔙 پنل', 'adm')];
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "🔎 نتایج (" . fmt_num($res['total']) . " نخست):",
            bot_kb($kbRows)
        );
    }
}

/* ─────────────────────────── کاربران ─────────────────────────── */

if (!function_exists('bot_h_admin_users_callback')) {
    function bot_h_admin_users_callback(array $ctx, string $sub, string $arg): void
    {
        switch ($sub) {
            case '':
            case 'p':
                bot_h_admin_users_list($ctx, $sub === 'p' ? max(1, (int) $arg) : 1);
                return;
            case 'v':
                bot_h_admin_user_view($ctx, (int) $arg);
                return;
            case 'ban':
                $ok = bot_admin_user_set_active((int) $arg, false);
                bot_answer_callback($ctx, $ok ? '⛔ مسدود شد' : 'امکان‌پذیر نیست');
                bot_h_admin_user_view($ctx, (int) $arg);
                return;
            case 'unban':
                $ok = bot_admin_user_set_active((int) $arg, true);
                bot_answer_callback($ctx, $ok ? '✅ فعال شد' : 'امکان‌پذیر نیست');
                bot_h_admin_user_view($ctx, (int) $arg);
                return;
            case 'msg':
                bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_user_msg', ['user_id' => (int) $arg]);
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    "✍️ پیام خود را برای کاربر #" . (int) $arg . " بنویسید:",
                    bot_kb([[bot_btn('🔙 انصراف', 'adm:u:v:' . (int) $arg)]])
                );
                return;
            case 'x':
                bot_h_admin_user_listings($ctx, (int) $arg);
                return;
        }
    }
}

if (!function_exists('bot_h_admin_user_listings')) {
    function bot_h_admin_user_listings(array $ctx, int $userId): void
    {
        $res = bot_admin_listings(['user_id' => $userId], 1, 10);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                'این کاربر آگهی‌ای ندارد.',
                bot_kb([[bot_btn('👤 پروفایل', 'adm:u:v:' . $userId)], [bot_btn('🔙 پنل', 'adm')]])
            );
            return;
        }
        $kbRows = [];
        foreach ($res['rows'] as $l) {
            $kbRows[] = [bot_btn(
                '#' . (int) $l['id'] . ' ' . bot_short((string) $l['title'], 24) . ' | ' . bot_admin_review_label($l['review_status'] ?? ''),
                'adm:l:v:' . (int) $l['id']
            )];
        }
        $kbRows[] = [bot_btn('👤 پروفایل', 'adm:u:v:' . $userId), bot_btn('🔙 پنل', 'adm')];
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "📦 <b>آگهی‌های کاربر #" . $userId . "</b> (" . fmt_num($res['total']) . ")",
            bot_kb($kbRows)
        );
    }
}

if (!function_exists('bot_h_admin_users_list')) {
    function bot_h_admin_users_list(array $ctx, int $page): void
    {
        $res = bot_admin_users([], $page, 8);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'کاربری یافت نشد.', bot_kb([[bot_btn('🔙 پنل', 'adm')]]));
            return;
        }

        $text = "👥 <b>کاربران</b> (" . fmt_num($res['total']) . ")\nبرای مشاهده جزئیات روی کاربر بزنید:";
        $kbRows = [];
        foreach ($res['rows'] as $u) {
            $mark = ((int) $u['is_active'] === 1) ? '' : '⛔ ';
            $kbRows[] = [bot_btn(
                $mark . '#' . (int) $u['id'] . ' ' . bot_short((string) ($u['name'] ?: 'بی‌نام'), 24)
                    . ' | ' . fmt_num((int) $u['listings_count']) . ' آگهی',
                'adm:u:v:' . (int) $u['id']
            )];
        }

        $nav = [];
        if ($res['page'] > 1) {
            $nav[] = bot_btn('⬅️', 'adm:u:p:' . ($res['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($res['page']) . ' / ' . fmt_num(max(1, $res['pages'])), 'res:noop:0');
        if ($res['page'] < $res['pages']) {
            $nav[] = bot_btn('➡️', 'adm:u:p:' . ($res['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }
        $kbRows[] = [bot_btn('🔎 جستجوی کاربر', 'adm:us'), bot_btn('🔙 پنل', 'adm')];

        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

if (!function_exists('bot_h_admin_user_view')) {
    function bot_h_admin_user_view(array $ctx, int $userId): void
    {
        $u = bot_admin_user_get($userId);
        if (!$u) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'کاربر یافت نشد.', bot_kb([[bot_btn('🔙 کاربران', 'adm:u:p:1')]]));
            return;
        }
        $st = bot_admin_user_stats($userId);

        $text = "👤 <b>کاربر #" . (int) $u['id'] . "</b>\n\n";
        $text .= "نام: " . bot_esc(bot_user_display_name($u)) . "\n";
        $text .= "موبایل: <code>" . bot_esc(bot_phone_local((string) ($u['phone'] ?? ''))) . "</code>\n";
        if (!empty($u['email'])) {
            $text .= "ایمیل: " . bot_esc((string) $u['email']) . "\n";
        }
        if (!empty($u['city'])) {
            $text .= "شهر: " . bot_esc((string) $u['city']) . "\n";
        }
        $text .= "نقش: " . bot_esc((string) ($u['role'] ?? 'user')) . "\n";
        $text .= "وضعیت: " . (((int) $u['is_active'] === 1) ? '✅ فعال' : '⛔ مسدود') . "\n";
        if (db_has_column('users', 'kyc_status')) {
            $text .= "احراز هویت: " . bot_esc((string) ($u['kyc_status'] ?? 'none')) . "\n";
        }
        $text .= "\n📦 آگهی‌ها: " . fmt_num($st['listings']) . " (فعال: " . fmt_num($st['active']) . ")\n";
        $text .= "🤝 پیشنهادهای ارسالی: " . fmt_num($st['offers']) . "\n";
        if (!empty($u['created_at'])) {
            $text .= "\n<i>عضویت: " . bot_esc(timeago((string) $u['created_at'])) . "</i>";
        }

        $rows = [[bot_btn('🔎 آگهی‌های این کاربر', 'adm:u:x:' . $userId)]];
        if ((string) ($u['role'] ?? 'user') !== 'admin') {
            $rows[] = ((int) $u['is_active'] === 1)
                ? [bot_btn('⛔ مسدودسازی', 'adm:u:ban:' . $userId)]
                : [bot_btn('✅ رفع مسدودی', 'adm:u:unban:' . $userId)];
        }
        $rows[] = [bot_btn('✍️ ارسال پیام', 'adm:u:msg:' . $userId)];
        $rows[] = [bot_btn('👥 کاربران', 'adm:u:p:1'), bot_btn('🔙 پنل', 'adm')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

if (!function_exists('bot_h_admin_user_search_ask')) {
    function bot_h_admin_user_search_ask(array $ctx): void
    {
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_user_q', []);
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "🔎 نام، موبایل، ایمیل یا کد کاربر را بنویسید:",
            bot_kb([[bot_btn('🔙 پنل', 'adm')]]),
            bot_remove_kb()
        );
    }
}

if (!function_exists('bot_h_admin_user_search_text')) {
    function bot_h_admin_user_search_text(array $ctx, string $text): void
    {
        $q = trim($text);
        if (mb_strlen($q) < 2) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ عبارت کوتاه است. دوباره بنویسید:');
            return;
        }
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        $res = bot_admin_users(['q' => mb_substr($q, 0, 60)], 1, 10);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "😕 کاربری با «" . bot_esc($q) . "» پیدا نشد.",
                bot_kb([[bot_btn('🔎 جستجوی دیگر', 'adm:us')], [bot_btn('🔙 پنل', 'adm')]])
            );
            return;
        }
        $kbRows = [];
        foreach ($res['rows'] as $u) {
            $kbRows[] = [bot_btn(
                '#' . (int) $u['id'] . ' ' . bot_short((string) ($u['name'] ?: 'بی‌نام'), 24)
                    . ' | ' . bot_phone_local((string) ($u['phone'] ?? '')),
                'adm:u:v:' . (int) $u['id']
            )];
        }
        $kbRows[] = [bot_btn('🔎 جستجوی دیگر', 'adm:us'), bot_btn('🔙 پنل', 'adm')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), "🔎 نتایج (" . fmt_num($res['total']) . " نخست):", bot_kb($kbRows));
    }
}

if (!function_exists('bot_h_admin_user_msg_text')) {
    function bot_h_admin_user_msg_text(array $ctx, string $text): void
    {
        $d = bot_ctx_data($ctx);
        $userId = (int) ($d['user_id'] ?? 0);
        $msg = trim($text);
        if ($userId <= 0) {
            bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
            bot_h_admin_menu($ctx);
            return;
        }
        if (mb_strlen($msg) < 2) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ پیام کوتاه است. دوباره بنویسید:');
            return;
        }
        $sent = bot_admin_msg_user($userId, '📩 <b>پیام از پشتیبانی سواَپین</b>' . "\n\n" . bot_esc($msg));
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            $sent > 0
                ? "✅ پیام به کاربر #" . $userId . " ارسال شد."
                : "⚠️ کاربر #" . $userId . " به ربات متصل نیست؛ پیام ارسال نشد.",
            bot_kb([[bot_btn('👤 پروفایل کاربر', 'adm:u:v:' . $userId)], [bot_btn('🔙 پنل', 'adm')]])
        );
    }
}

/* ─────────────────────────── گزارش تخلف ─────────────────────────── */

if (!function_exists('bot_h_admin_disputes_callback')) {
    function bot_h_admin_disputes_callback(array $ctx, string $sub, string $arg): void
    {
        switch ($sub) {
            case '':
            case 'open':
                bot_h_admin_disputes_list($ctx, 'open', (int) $arg ?: 1);
                return;
            case 'all':
                bot_h_admin_disputes_list($ctx, 'all', (int) $arg ?: 1);
                return;
            case 'v':
                bot_h_admin_dispute_view($ctx, (int) $arg);
                return;
            case 'ra':
                bot_h_admin_dispute_do($ctx, (int) $arg, 'resolved_a');
                return;
            case 'rb':
                bot_h_admin_dispute_do($ctx, (int) $arg, 'resolved_b');
                return;
            case 'dis':
                bot_h_admin_dispute_do($ctx, (int) $arg, 'dismissed');
                return;
            case 'rv':
                bot_h_admin_dispute_do($ctx, (int) $arg, 'reviewing');
                return;
        }
    }
}

if (!function_exists('bot_h_admin_disputes_list')) {
    function bot_h_admin_disputes_list(array $ctx, string $status, int $page): void
    {
        if (!db_has_table('disputes')) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'جدول گزارش تخلف در دسترس نیست.', bot_kb([[bot_btn('🔙 پنل', 'adm')]]));
            return;
        }
        $res = bot_admin_disputes($status, $page, 8);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "✅ گزارش تخلف بازی وجود ندارد.",
                bot_kb([[bot_btn('🔎 همه گزارش‌ها', 'adm:d:all:1')], [bot_btn('🔙 پنل', 'adm')]])
            );
            return;
        }

        $title = $status === 'all' ? 'همه گزارش‌های تخلف' : 'گزارش‌های تخلف باز';
        $text = "⚠️ <b>" . $title . "</b> (" . fmt_num($res['total']) . ")";
        $kbRows = [];
        foreach ($res['rows'] as $d) {
            $kbRows[] = [bot_btn(
                '#' . (int) $d['id'] . ' ' . bot_esc(bot_short((string) $d['filed_by_name'], 16)) . ' ← ' . bot_esc(bot_short((string) $d['against_name'], 16)),
                'adm:d:v:' . (int) $d['id']
            )];
        }

        $nav = [];
        if ($res['page'] > 1) {
            $nav[] = bot_btn('⬅️', 'adm:d:' . ($status === 'all' ? 'all' : 'open') . ':' . ($res['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($res['page']) . ' / ' . fmt_num(max(1, $res['pages'])), 'res:noop:0');
        if ($res['page'] < $res['pages']) {
            $nav[] = bot_btn('➡️', 'adm:d:' . ($status === 'all' ? 'all' : 'open') . ':' . ($res['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }
        $kbRows[] = [
            $status === 'all' ? bot_btn('⚠️ فقط باز', 'adm:d:open:1') : bot_btn('📄 همه', 'adm:d:all:1'),
            bot_btn('🔙 پنل', 'adm'),
        ];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

if (!function_exists('bot_h_admin_dispute_view')) {
    function bot_h_admin_dispute_view(array $ctx, int $id): void
    {
        $d = bot_admin_dispute_get($id);
        if (!$d) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'گزارش یافت نشد.', bot_kb([[bot_btn('🔙 پنل', 'adm')]]));
            return;
        }
        $filedBy = bot_admin_user_get((int) $d['filed_by']);
        $against = bot_admin_user_get((int) $d['against']);

        $reasonLabel = match ((string) $d['reason']) {
            'wrong_item' => 'کالای اشتباه',
            'damaged'    => 'آسیب‌دیده',
            'missing'    => 'مفقود',
            'fraud'      => 'کلاهبرداری',
            default      => 'سایر',
        };
        $statusLabel = match ((string) $d['status']) {
            'open'       => 'باز',
            'reviewing'  => 'در حال بررسی',
            'resolved_a' => 'به نفع شاکی',
            'resolved_b' => 'به نفع طرف مقابل',
            'dismissed'  => 'رد‌شده',
            default      => (string) $d['status'],
        };

        $text = "⚠️ <b>گزارش تخلف #" . (int) $d['id'] . "</b>\n\n";
        $text .= "وضعیت: <b>" . bot_esc($statusLabel) . "</b>\n";
        $text .= "دلیل: " . bot_esc($reasonLabel) . "\n";
        $text .= "معامله: #" . (int) $d['trade_id'] . "\n";
        $text .= "شاکی: " . bot_esc(bot_short((string) ($filedBy['name'] ?? '—'), 30)) . " (#" . (int) $d['filed_by'] . ")\n";
        $text .= "طرف مقابل: " . bot_esc(bot_short((string) ($against['name'] ?? '—'), 30)) . " (#" . (int) $d['against'] . ")\n\n";
        $text .= "📝 " . bot_esc(bot_short((string) $d['description'], 300));
        if (!empty($d['admin_note'])) {
            $text .= "\n\n🗒 یادداشت مدیر: " . bot_esc(bot_short((string) $d['admin_note'], 160));
        }

        $rows = [];
        if (!in_array((string) $d['status'], ['resolved_a', 'resolved_b', 'dismissed'], true)) {
            $rows[] = [bot_btn('🟢 به نفع شاکی', 'adm:d:ra:' . $id), bot_btn('🔵 به نفع طرف مقابل', 'adm:d:rb:' . $id)];
            $rows[] = [bot_btn('⚪ رد گزارش', 'adm:d:dis:' . $id)];
            if ((string) $d['status'] === 'open') {
                $rows[] = [bot_btn('🔍 در حال بررسی', 'adm:d:rv:' . $id)];
            }
        }
        $rows[] = [bot_btn('👤 پروفایل شاکی', 'adm:u:v:' . (int) $d['filed_by'])];
        $rows[] = [bot_btn('⚠️ گزارش‌ها', 'adm:d:open:1'), bot_btn('🔙 پنل', 'adm')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

if (!function_exists('bot_h_admin_dispute_do')) {
    function bot_h_admin_dispute_do(array $ctx, int $id, string $status): void
    {
        $ok = bot_admin_dispute_resolve($id, $status);
        $labels = [
            'resolved_a' => '🟢 حل به نفع شاکی',
            'resolved_b' => '🔵 حل به نفع طرف مقابل',
            'dismissed'  => '⚪ رد شد',
            'reviewing'  => '🔍 در حال بررسی',
        ];
        bot_answer_callback($ctx, $ok ? ($labels[$status] ?? 'ثبت شد') : 'خطا');
        bot_h_admin_dispute_view($ctx, $id);
    }
}

/* ─────────────────────────── پیام همگانی ─────────────────────────── */

if (!function_exists('bot_h_admin_broadcast_callback')) {
    function bot_h_admin_broadcast_callback(array $ctx, string $sub, string $arg): void
    {
        switch ($sub) {
            case '':
                bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_broadcast', []);
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    "📣 متن پیام همگانی را بنویسید:\n<i>(پس از نوشتن متن، مخاطب را انتخاب می‌کنید)</i>",
                    bot_kb([[bot_btn('🔙 انصراف', 'adm')]]),
                    bot_remove_kb()
                );
                return;
            case 'run':
                bot_h_admin_broadcast_run($ctx, $arg === '' ? 'all' : $arg);
                return;
            case 'city':
                // حفظ متن پیام هنگام رفتن به گام انتخاب شهر
                $bcText = (string) (bot_ctx_data($ctx)['bc_text'] ?? '');
                bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_bc_city', ['bc_text' => $bcText]);
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    "📍 نام شهر مخاطبان را بنویسید (مثلاً تهران):",
                    bot_kb([[bot_btn('🔙 انصراف', 'adm')]])
                );
                return;
        }
    }
}

if (!function_exists('bot_h_admin_broadcast_text')) {
    function bot_h_admin_broadcast_text(array $ctx, string $text): void
    {
        $msg = trim($text);
        if (mb_strlen($msg) < 3) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ متن خیلی کوتاه است. دوباره بنویسید:');
            return;
        }
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['bc_text' => mb_substr($msg, 0, 3500)], 'adm_broadcast_confirm');

        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "📣 <b>پیش‌نمایش پیام</b>\n\n" . bot_esc(bot_short($msg, 300)) . "\n\nمخاطبان را انتخاب کنید:",
            bot_kb([
                [bot_btn('🌐 همه کاربران', 'adm:bc:run:all')],
                [bot_btn('🛒 فروشندگان فعال', 'adm:bc:run:sellers')],
                [bot_btn('📍 کاربران یک شهر', 'adm:bc:city')],
                [bot_btn('🔙 انصراف', 'adm')],
            ])
        );
    }
}

if (!function_exists('bot_h_admin_broadcast_city_text')) {
    function bot_h_admin_broadcast_city_text(array $ctx, string $text): void
    {
        $city = bot_city_guess($text);
        if ($city === null) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ شهر یافت نشد. نام دیگری امتحان کنید:');
            return;
        }
        $d = bot_ctx_data($ctx);
        if (empty($d['bc_text'])) {
            bot_h_admin_broadcast_callback($ctx, '', '');
            return;
        }
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['bc_city' => $city]);
        $ctx['data']['bc_city'] = $city;
        bot_h_admin_broadcast_run($ctx, 'city');
    }
}

if (!function_exists('bot_h_admin_broadcast_run')) {
    function bot_h_admin_broadcast_run(array $ctx, string $audience): void
    {
        $d = bot_ctx_data($ctx);
        $text = (string) ($d['bc_text'] ?? '');
        $city = $audience === 'city' ? (string) ($d['bc_city'] ?? '') : null;
        if ($text === '') {
            bot_h_admin_broadcast_callback($ctx, '', '');
            return;
        }

        $chatId = bot_ctx_chat($ctx);
        $ctx['messenger']->sendMessage($chatId, '⏳ در حال ارسال پیام همگانی...');
        $res = bot_admin_broadcast($text, $audience, $city);
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));

        $audLabel = match ($audience) {
            'sellers' => 'فروشندگان فعال',
            'city'    => 'کاربران ' . $city,
            default   => 'همه کاربران',
        };
        $ctx['messenger']->sendMessage(
            $chatId,
            "✅ <b>ارسال پیام همگانی پایان یافت</b>\n\n"
            . "مخاطب: " . bot_esc($audLabel) . "\n"
            . "گیرندگان: " . fmt_num($res['total']) . "\n"
            . "موفق: " . fmt_num($res['sent']) . "\n"
            . "ناموفق: " . fmt_num($res['failed']),
            bot_kb([[bot_btn('📣 پیام دیگر', 'adm:bc')], [bot_btn('🔙 پنل', 'adm')]])
        );
    }
}

/* ─────────────────────────── تبلیغات / بنر ─────────────────────────── */

if (!function_exists('bot_h_admin_banners_callback')) {
    function bot_h_admin_banners_callback(array $ctx, string $sub, string $arg): void
    {
        switch ($sub) {
            case '':
            case 'p':
                bot_h_admin_banners_list($ctx, $sub === 'p' ? max(1, (int) $arg) : 1);
                return;
            case 't':
                $b = db_has_table('banners') ? DB::fetch('SELECT id, is_active FROM banners WHERE id = ?', [(int) $arg]) : null;
                if ($b) {
                    $now = ((int) $b['is_active'] === 1) ? false : true;
                    bot_admin_banner_toggle((int) $arg, $now);
                    bot_answer_callback($ctx, $now ? '✅ فعال شد' : '⏸ غیرفعال شد');
                }
                bot_h_admin_banners_list($ctx, 1);
                return;
        }
    }
}

if (!function_exists('bot_h_admin_banners_list')) {
    function bot_h_admin_banners_list(array $ctx, int $page): void
    {
        if (!db_has_table('banners')) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'جدول بنرها در دسترس نیست.', bot_kb([[bot_btn('🔙 پنل', 'adm')]]));
            return;
        }
        $res = bot_admin_banners($page, 8);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "🖼 هنوز بنر/تبلیغی ثبت نشده است.",
                bot_kb([[bot_btn('🔙 پنل', 'adm')]])
            );
            return;
        }

        $text = "🖼 <b>بنرها و تبلیغات</b> (" . fmt_num($res['total']) . ")\nبرای فعال/غیرفعال‌سازی بزنید:";
        $kbRows = [];
        foreach ($res['rows'] as $b) {
            $mark = ((int) $b['is_active'] === 1) ? '✅ ' : '⏸ ';
            $kbRows[] = [bot_btn($mark . bot_short((string) ($b['title'] ?: 'بنر #' . $b['id']), 34), 'adm:bn:t:' . (int) $b['id'])];
        }

        $nav = [];
        if ($res['page'] > 1) {
            $nav[] = bot_btn('⬅️', 'adm:bn:p:' . ($res['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($res['page']) . ' / ' . fmt_num(max(1, $res['pages'])), 'res:noop:0');
        if ($res['page'] < $res['pages']) {
            $nav[] = bot_btn('➡️', 'adm:bn:p:' . ($res['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }
        $kbRows[] = [bot_btn('🔙 پنل', 'adm')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

/* ─────────────────────────── انتشار در کانال ─────────────────────────── */

if (!function_exists('bot_h_admin_channel_info')) {
    function bot_h_admin_channel_info(array $ctx): void
    {
        $platform = bot_ctx_platform($ctx);
        $channel = bot_publish_channel($platform);
        $text = "📢 <b>انتشار در کانال</b>\n\n";
        $text .= "کانال پیش‌فرض (" . bot_esc($platform) . "): "
            . ($channel !== '' ? '<code>' . bot_esc($channel) . '</code>' : 'تنظیم نشده') . "\n\n";
        $text .= "برای انتشار آگهی، از صفحه هر آگهی گزینه «📢 انتشار در کانال» را بزنید.\n";
        $text .= "اگر کانال پیش‌فرض خالی باشد، هنگام انتشار، شناسه یا آدرس کانال/گروه را وارد می‌کنید.\n\n";
        $text .= "⚠️ ربات باید مدیر کانال/گروه باشد تا بتواند پیام بفرستد.";

        $rows = [];
        if (defined('APP_URL')) {
            $rows[] = [bot_url_btn('🌐 پنل بنرهای سایت', APP_URL . '/admin/banners.php')];
        }
        $rows[] = [bot_btn('🖼 تبلیغات/بنرها', 'adm:bn:1'), bot_btn('🔙 پنل', 'adm')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

if (!function_exists('bot_h_admin_publish')) {
    function bot_h_admin_publish(array $ctx, int $listingId): void
    {
        $platform = bot_ctx_platform($ctx);
        $channel = bot_publish_channel($platform);
        if ($channel === '') {
            bot_state_set($platform, bot_ctx_chat($ctx), 'adm_pub_target', ['listing_id' => $listingId]);
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "📢 کانال پیش‌فرض تنظیم نشده است.\nشناسه یا آدرس کانال/گروه مقصد را بفرستید (مثلاً <code>@swaapin_channel</code> یا <code>-1001234567890</code>):",
                bot_kb([[bot_btn('🔙 انصراف', 'adm:l:v:' . $listingId)]])
            );
            return;
        }
        // پاسخ فوری به callback پیش از انتشار تا مهلت answerCallbackQuery منقضی نشود.
        bot_answer_callback($ctx, '⏳ در حال انتشار در کانال…');
        bot_h_admin_publish_to($ctx, $listingId, $channel);
    }
}

if (!function_exists('bot_h_admin_pub_target_text')) {
    function bot_h_admin_pub_target_text(array $ctx, string $text): void
    {
        $d = bot_ctx_data($ctx);
        $listingId = (int) ($d['listing_id'] ?? 0);
        $target = trim($text);
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        if ($listingId <= 0 || $target === '') {
            bot_h_admin_menu($ctx);
            return;
        }
        bot_h_admin_publish_to($ctx, $listingId, $target);
    }
}

if (!function_exists('bot_h_admin_publish_to')) {
    function bot_h_admin_publish_to(array $ctx, int $listingId, string $target): void
    {
        $res = bot_admin_publish_listing(bot_ctx_platform($ctx), $target, $listingId);
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            !empty($res['ok'])
                ? "✅ آگهی #" . $listingId . " در «" . bot_esc($target) . "» منتشر شد."
                : "❌ " . bot_esc($res['error'] ?? 'انتشار ناموفق بود.'),
            bot_kb([
                [bot_btn('📄 آگهی', 'adm:l:v:' . $listingId)],
                [bot_btn('🔙 پنل', 'adm')],
            ])
        );
    }
}

/* ─────────────────────────── درخواست‌های انتشار ─────────────────────────── */

if (!function_exists('bot_h_admin_publish_requests_callback')) {
    function bot_h_admin_publish_requests_callback(array $ctx, string $sub, string $arg): void
    {
        switch ($sub) {
            case '':
            case 'p':
            case 'all':
                bot_h_admin_publish_requests_list($ctx, $sub === 'all' ? 'all' : 'pending', max(1, (int) $arg) ?: 1);
                return;
            case 'v':
                bot_h_admin_publish_request_view($ctx, (int) $arg);
                return;
            case 'ap':
                bot_h_admin_pubreq_approve($ctx, (int) $arg);
                return;
            case 'rj':
                bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_pubreq_reject', ['req_id' => (int) $arg]);
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    "📝 دلیل رد درخواست انتشار #" . (int) $arg . " را بنویسید:",
                    bot_kb([[bot_btn('🔙 انصراف', 'adm:pr:v:' . (int) $arg)]])
                );
                return;
        }
    }
}

if (!function_exists('bot_h_admin_publish_requests_list')) {
    function bot_h_admin_publish_requests_list(array $ctx, string $status, int $page): void
    {
        $res = bot_publish_requests(['status' => $status], $page, 8);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                $status === 'pending'
                    ? "✅ درخواست انتشارِ در انتظاری وجود ندارد."
                    : "درخواست انتشاری یافت نشد.",
                bot_kb([
                    [$status === 'pending'
                        ? bot_btn('📄 همه درخواست‌ها', 'adm:pr:all:1')
                        : bot_btn('⏳ فقط در انتظار', 'adm:pr:p:1')],
                    [bot_btn('🔙 پنل', 'adm')],
                ])
            );
            return;
        }

        $title = $status === 'pending' ? 'درخواست‌های انتشار در انتظار' : 'همه درخواست‌های انتشار';
        $text = "📢 <b>" . $title . "</b> (" . fmt_num($res['total']) . ")\n\nبرای بررسی، روی هر درخواست بزنید:";

        $kbRows = [];
        foreach ($res['rows'] as $r) {
            $kbRows[] = [bot_btn(
                '#' . (int) $r['id'] . ' ' . bot_short((string) ($r['listing_title'] ?? '—'), 26)
                    . ' | ' . bot_admin_pubreq_status_label($r['status']),
                'adm:pr:v:' . (int) $r['id']
            )];
        }

        $nav = [];
        if ($res['page'] > 1) {
            $nav[] = bot_btn('⬅️', 'adm:pr:' . ($status === 'all' ? 'all' : 'p') . ':' . ($res['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($res['page']) . ' / ' . fmt_num(max(1, $res['pages'])), 'res:noop:0');
        if ($res['page'] < $res['pages']) {
            $nav[] = bot_btn('➡️', 'adm:pr:' . ($status === 'all' ? 'all' : 'p') . ':' . ($res['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }
        $kbRows[] = [
            $status === 'all' ? bot_btn('⏳ فقط در انتظار', 'adm:pr:p:1') : bot_btn('📄 همه', 'adm:pr:all:1'),
            bot_btn('🔙 پنل', 'adm'),
        ];

        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

if (!function_exists('bot_admin_pubreq_status_label')) {
    function bot_admin_pubreq_status_label($v): string
    {
        return match ((string) $v) {
            'pending'   => '⏳ در انتظار',
            'published' => '📢 منتشرشده',
            'rejected'  => '⛔ رد‌شده',
            default     => '—',
        };
    }
}

if (!function_exists('bot_h_admin_publish_request_view')) {
    function bot_h_admin_publish_request_view(array $ctx, int $id): void
    {
        $r = bot_publish_request_get($id);
        if (!$r) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'درخواست یافت نشد.', bot_kb([[bot_btn('🔙 بازگشت', 'adm:pr')]]));
            return;
        }

        $listingId = (int) $r['listing_id'];
        $text = "📢 <b>درخواست انتشار #" . (int) $r['id'] . "</b>\n\n";
        $text .= "وضعیت: <b>" . bot_admin_pubreq_status_label($r['status']) . "</b>\n";
        $text .= "🆔 آگهی: #" . $listingId . "\n";
        $text .= "📦 " . bot_esc(bot_short((string) ($r['listing_title'] ?? '—'), 60)) . "\n";
        if (!empty($r['city'])) {
            $text .= "📍 " . bot_esc((string) $r['city']) . "\n";
        }
        $mode = (string) ($r['listing_mode'] ?? 'swap');
        if ($mode === 'sell' || $mode === 'both') {
            $text .= "💵 " . bot_money($r['sell_price'] ?? 0) . "\n";
        } else {
            $text .= "💰 ارزش: " . bot_money($r['estimated_value'] ?? 0) . "\n";
        }
        $text .= "👤 کاربر: " . bot_esc((string) ($r['seller_name'] ?? '—')) . " (#" . (int) $r['user_id'] . ")\n";
        if (!empty($r['review_note'])) {
            $text .= "\n📝 یادداشت: " . bot_esc(bot_short((string) $r['review_note'], 160)) . "\n";
        }
        if (!empty($r['created_at'])) {
            $text .= "\n<i>" . bot_esc(timeago((string) $r['created_at'])) . "</i>";
        }

        $rows = [];
        if ((string) $r['status'] === 'pending') {
            $rows[] = [bot_btn('✅ تأیید و انتشار در کانال', 'adm:pr:ap:' . $id)];
            $rows[] = [bot_btn('⛔ رد درخواست', 'adm:pr:rj:' . $id)];
        }
        if (defined('APP_URL') && $listingId > 0) {
            $rows[] = [bot_url_btn('🌐 مشاهده آگهی در سایت', listing_url($listingId, (string) ($r['listing_title'] ?? '')))];
        }
        $rows[] = [bot_btn('👤 پروفایل کاربر', 'adm:u:v:' . (int) $r['user_id'])];
        $rows[] = [bot_btn('📢 لیست درخواست‌ها', 'adm:pr'), bot_btn('🔙 پنل', 'adm')];

        $images = bot_listing_images($listingId);
        if ($images) {
            $ctx['messenger']->sendPhoto(bot_ctx_chat($ctx), (string) $images[0]['filename'], $text, bot_kb($rows));
        } else {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
        }
    }
}

if (!function_exists('bot_h_admin_pubreq_approve')) {
    function bot_h_admin_pubreq_approve(array $ctx, int $id): void
    {
        $r = bot_publish_request_get($id);
        if (!$r || (string) $r['status'] !== 'pending') {
            bot_answer_callback($ctx, '⚠️ درخواست یافت نشد یا بررسی شده است.', true);
            bot_h_admin_publish_requests_list($ctx, 'pending', 1);
            return;
        }

        $channel = bot_publish_channel(bot_ctx_platform($ctx));
        if ($channel === '') {
            bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'adm_pubreq_target', ['req_id' => $id]);
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "📢 کانال پیش‌فرض تنظیم نشده است.\nشناسه یا آدرس کانال/گروه مقصد را بفرستید (مثلاً <code>@swaapin_channel</code> یا <code>-1001234567890</code>):",
                bot_kb([[bot_btn('🔙 انصراف', 'adm:pr:v:' . $id)]])
            );
            return;
        }

        // پاسخ فوری به callback پیش از انتشار؛ انتشار در کانال ممکن است چند ثانیه طول بکشد
        // و باعث منقضی‌شدن مهلت answerCallbackQuery تلگرام («query is too old») شود.
        bot_answer_callback($ctx, '⏳ در حال انتشار در کانال…');

        $res = bot_admin_approve_publish_request($id);
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            !empty($res['ok'])
                ? "✅ آگهی درخواست #" . $id . " در کانال منتشر شد."
                : "❌ " . bot_esc($res['error'] ?? 'انتشار ناموفق بود.'),
            bot_kb([
                [bot_btn('📄 مشاهده درخواست', 'adm:pr:v:' . $id)],
                [bot_btn('🔙 پنل', 'adm')],
            ])
        );
    }
}

if (!function_exists('bot_h_admin_pubreq_target_text')) {
    function bot_h_admin_pubreq_target_text(array $ctx, string $text): void
    {
        $d = bot_ctx_data($ctx);
        $reqId = (int) ($d['req_id'] ?? 0);
        $target = trim($text);
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        if ($reqId <= 0 || $target === '') {
            bot_h_admin_menu($ctx);
            return;
        }
        $res = bot_admin_publish_request_to($reqId, $target);
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            !empty($res['ok'])
                ? "✅ آگهی درخواست #" . $reqId . " در «" . bot_esc($target) . "» منتشر شد."
                : "❌ " . bot_esc($res['error'] ?? 'انتشار ناموفق بود.'),
            bot_kb([
                [bot_btn('📄 درخواست', 'adm:pr:v:' . $reqId)],
                [bot_btn('🔙 پنل', 'adm')],
            ])
        );
    }
}

if (!function_exists('bot_h_admin_pubreq_reject_text')) {
    function bot_h_admin_pubreq_reject_text(array $ctx, string $text): void
    {
        $d = bot_ctx_data($ctx);
        $reqId = (int) ($d['req_id'] ?? 0);
        $note = trim($text);
        if ($reqId <= 0) {
            bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
            bot_h_admin_menu($ctx);
            return;
        }
        if (mb_strlen($note) < 3) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ دلیل خیلی کوتاه است. دوباره بنویسید:');
            return;
        }
        $ok = bot_admin_reject_publish_request($reqId, mb_substr($note, 0, 255));
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            $ok ? "✅ درخواست #{$reqId} رد شد و به کاربر اطلاع داده شد." : "❌ رد درخواست ناموفق بود.",
            bot_kb([[bot_btn('📢 لیست درخواست‌ها', 'adm:pr')], [bot_btn('🔙 پنل', 'adm')]])
        );
    }
}
