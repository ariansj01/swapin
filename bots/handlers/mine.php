<?php
/**
 * handlers/mine.php — مدیریت آگهی‌های شخصی کاربر (مشاهده، تغییر وضعیت، حذف).
 */

if (!function_exists('bot_listing_status_label')) {
    function bot_listing_status_label(array $l): string
    {
        $review = (string) ($l['review_status'] ?? '');
        if ($review === 'pending') {
            return '⏳ در انتظار تأیید';
        }
        if ($review === 'rejected') {
            return '⛔ رد شده';
        }
        return match ((string) ($l['status'] ?? '')) {
            'active'  => '✅ فعال',
            'traded'  => '🤝 معاوضه‌شده',
            'expired' => '⏸ غیرفعال',
            'deleted' => '🗑 حذف‌شده',
            default   => '—',
        };
    }
}

if (!function_exists('bot_h_mine_callback')) {
    function bot_h_mine_callback(array $ctx, string $a1, int $arg2): void
    {
        if (!bot_require_login($ctx)) {
            return;
        }
        $userId = (int) $ctx['user']['id'];

        switch ($a1) {
            case '':
                bot_h_mine_list($ctx, 1);
                return;
            case 'page':
                bot_h_mine_list($ctx, max(1, $arg2));
                return;
            case 'view':
                bot_h_mine_view($ctx, $arg2);
                return;
            case 'status':
                bot_listing_set_status($arg2, $userId, 'active');
                bot_answer_callback($ctx, '✅ فعال شد');
                bot_h_mine_view($ctx, $arg2);
                return;
            case 'off':
                bot_listing_set_status($arg2, $userId, 'expired');
                bot_answer_callback($ctx, '⏸ غیرفعال شد');
                bot_h_mine_view($ctx, $arg2);
                return;
            case 'traded':
                bot_listing_set_status($arg2, $userId, 'traded');
                bot_answer_callback($ctx, '🤝 معاوضه‌شده شد');
                bot_h_mine_view($ctx, $arg2);
                return;
            case 'del':
                bot_h_mine_delete_confirm($ctx, $arg2);
                return;
            case 'delok':
                bot_listing_set_status($arg2, $userId, 'deleted');
                bot_answer_callback($ctx, '🗑 حذف شد');
                bot_h_mine_list($ctx, 1);
                return;
        }
    }
}

if (!function_exists('bot_h_mine_list')) {
    function bot_h_mine_list(array $ctx, int $page): void
    {
        $userId = (int) $ctx['user']['id'];
        $perPage = 8;
        $total = bot_listings_mine_count($userId);
        if ($total === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "📦 هنوز آگهی‌ای ثبت نکرده‌اید.\nبرای ثبت آگهی به سایت مراجعه کنید؛ پس از تأیید، از همین ربات درخواست انتشار بدهید.",
                bot_kb([[bot_btn('📢 درخواست انتشار', 'pub')], [bot_btn('🔙 منو', 'menu')]])
            );
            return;
        }

        $pg = paginate($total, $perPage, $page);
        $rows = bot_listings_mine($userId, $perPage, $pg['offset']);

        $text = "📦 <b>آگهی‌های من</b> (" . fmt_num($total) . ")\n\n";
        $kbRows = [];
        foreach ($rows as $l) {
            $kbRows[] = [bot_btn(bot_short((string) $l['title'], 32) . ' | ' . bot_listing_status_label($l), 'mine:view:' . (int) $l['id'])];
        }

        $nav = [];
        if ($pg['has_prev']) {
            $nav[] = bot_btn('⬅️ قبلی', 'mine:page:' . ($pg['page'] - 1));
        }
        $nav[] = bot_btn(fmt_num($pg['page']) . ' / ' . fmt_num(max(1, $pg['pages'])), 'res:noop:0');
        if ($pg['has_next']) {
            $nav[] = bot_btn('بعدی ➡️', 'mine:page:' . ($pg['page'] + 1));
        }
        if (count($nav) > 1) {
            $kbRows[] = $nav;
        }

        $kbRows[] = [bot_btn('📢 درخواست انتشار', 'pub'), bot_btn('🏠 منو', 'menu')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

if (!function_exists('bot_h_mine_view')) {
    function bot_h_mine_view(array $ctx, int $id): void
    {
        $userId = (int) $ctx['user']['id'];
        $listing = bot_listing_get($id, false);
        if (!$listing || (int) $listing['user_id'] !== $userId) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'آگهی یافت نشد.', bot_kb([[bot_btn('🔙 آگهی‌های من', 'mine')]]));
            return;
        }

        $text = "📄 <b>" . bot_esc($listing['title']) . "</b>\n\n";
        $text .= "وضعیت: <b>" . bot_listing_status_label($listing) . "</b>\n";
        $text .= "بازدید: " . fmt_num((int) ($listing['views'] ?? 0)) . "\n";
        $text .= "🆔 کد: " . (int) $listing['id'];

        $rows = [];
        if ((string) $listing['status'] === 'active') {
            $rows[] = [bot_btn('⏸ غیرفعال کردن', 'mine:off:' . $id), bot_btn('🤝 معاوضه شد', 'mine:traded:' . $id)];
        } else {
            $rows[] = [bot_btn('✅ فعال‌سازی', 'mine:status:' . $id)];
        }
        if (defined('APP_URL')) {
            $rows[] = [bot_url_btn('🌐 مشاهده در سایت', listing_url($listing))];
        }
        $rows[] = [bot_btn('🗑 حذف آگهی', 'mine:del:' . $id)];
        $rows[] = [bot_btn('🔙 آگهی‌های من', 'mine'), bot_btn('🏠 منو', 'menu')];

        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

if (!function_exists('bot_h_mine_delete_confirm')) {
    function bot_h_mine_delete_confirm(array $ctx, int $id): void
    {
        $userId = (int) $ctx['user']['id'];
        $listing = bot_listing_get($id, false);
        if (!$listing || (int) $listing['user_id'] !== $userId) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'آگهی یافت نشد.');
            return;
        }
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "⚠️ آیا از حذف آگهی «" . bot_esc(bot_short((string) $listing['title'], 50)) . "» مطمئن هستید؟\nاین عمل قابل بازگشت نیست.",
            bot_kb([
                [bot_btn('🗑 بله، حذف کن', 'mine:delok:' . $id)],
                [bot_btn('🔙 انصراف', 'mine:view:' . $id)],
            ])
        );
    }
}
