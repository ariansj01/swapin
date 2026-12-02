<?php
/**
 * handlers/publish.php — درخواست انتشار آگهی در کانال (سمت کاربر).
 * کاربر آگهی را در سایت ثبت می‌کند؛ این‌جا برای آگهی‌های تأییدشده و فعال خود
 * درخواست انتشار می‌فرستد تا پس از تأیید مدیر در کانال منتشر شود.
 */

if (!function_exists('bot_publish_status_label')) {
    function bot_publish_status_label($v): string
    {
        return match ((string) $v) {
            'pending'   => '⏳ در انتظار بررسی',
            'published' => '📢 منتشرشده',
            'rejected'  => '⛔ رد‌شده',
            default     => '—',
        };
    }
}

if (!function_exists('bot_h_publish_callback')) {
    function bot_h_publish_callback(array $ctx, string $a1, int $a2): void
    {
        if (!bot_require_login($ctx)) {
            return;
        }
        switch ($a1) {
            case '':
                bot_h_publish_screen($ctx);
                return;
            case 'req':
                bot_h_publish_request($ctx, $a2);
                return;
            case 'my':
                bot_h_publish_my($ctx);
                return;
        }
    }
}

if (!function_exists('bot_h_publish_screen')) {
    function bot_h_publish_screen(array $ctx): void
    {
        $userId = (int) $ctx['user']['id'];
        $listings = bot_publish_eligible_listings($userId);

        if (!$listings) {
            $rows = [];
            if (defined('APP_URL')) {
                $rows[] = [bot_url_btn('🌐 ثبت آگهی در سایت', APP_URL . '/listings/create.php')];
            }
            $rows[] = [bot_btn('📋 درخواست‌های من', 'pub:my'), bot_btn('🏠 منو', 'menu')];
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "📢 <b>درخواست انتشار در کانال</b>\n\n"
                . "آگهی تأییدشده و فعالی برای انتشار ندارید.\n"
                . "ابتدا آگهی خود را در سایت ثبت کنید؛ پس از تأیید، از همین بخش درخواست انتشار بدهید.",
                bot_kb($rows)
            );
            return;
        }

        $text = "📢 <b>درخواست انتشار در کانال</b>\n\n";
        $text .= "آگهی موردنظر را برای انتشار در کانال انتخاب کنید:";

        $kbRows = [];
        foreach ($listings as $l) {
            $mark = '';
            $st = (string) ($l['req_status'] ?? '');
            if ($st === 'pending') {
                $mark = ' | ⏳';
            } elseif ($st === 'published') {
                $mark = ' | 📢';
            } elseif ($st === 'rejected') {
                $mark = ' | ⛔';
            }
            $kbRows[] = [bot_btn(bot_short((string) $l['title'], 30) . $mark, 'pub:req:' . (int) $l['id'])];
        }
        $kbRows[] = [bot_btn('📋 درخواست‌های من', 'pub:my'), bot_btn('🏠 منو', 'menu')];

        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($kbRows));
    }
}

if (!function_exists('bot_h_publish_request')) {
    function bot_h_publish_request(array $ctx, int $listingId): void
    {
        $userId = (int) $ctx['user']['id'];
        $res = bot_publish_request_create($userId, bot_ctx_platform($ctx), bot_ctx_chat($ctx), $listingId);
        if (empty($res['ok'])) {
            bot_answer_callback($ctx, '⚠️ ' . ($res['error'] ?? 'ثبت ناموفق بود.'), true);
            bot_h_publish_screen($ctx);
            return;
        }

        bot_answer_callback($ctx, '✅ درخواست ثبت شد');

        $listing = DB::fetch('SELECT id, title FROM listings WHERE id = ? LIMIT 1', [$listingId]);
        $title = (string) ($listing['title'] ?? '');
        $user = bot_user_display_name($ctx['user']);

        bot_notify_admins(
            bot_ctx_platform($ctx),
            "📢 <b>درخواست انتشار جدید</b>\n\n"
            . "آگهی: <b>" . bot_esc(bot_short($title, 60)) . "</b>\n"
            . "کاربر: " . bot_esc($user) . " (#" . (int) $userId . ")\n\n"
            . "برای بررسی: پنل مدیریت → درخواست‌های انتشار",
            bot_kb([[bot_btn('📢 درخواست‌های انتشار', 'adm:pr')]])
        );

        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "✅ درخواست انتشار آگهی «" . bot_esc(bot_short($title, 50)) . "» ثبت شد.\n"
            . "پس از بررسی و تأیید مدیر، آگهی در کانال منتشر می‌شود و به شما اطلاع داده می‌شود.",
            bot_kb([[bot_btn('📋 درخواست‌های من', 'pub:my')], [bot_btn('🏠 منو', 'menu')]])
        );
    }
}

if (!function_exists('bot_h_publish_my')) {
    function bot_h_publish_my(array $ctx): void
    {
        $rows = bot_publish_requests_user((int) $ctx['user']['id']);
        if (!$rows) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                '📋 هنوز درخواست انتشار ثبت نکرده‌اید.',
                bot_kb([[bot_btn('📢 درخواست جدید', 'pub')], [bot_btn('🏠 منو', 'menu')]])
            );
            return;
        }

        $text = "📋 <b>درخواست‌های انتشار من</b>\n\n";
        foreach ($rows as $r) {
            $text .= '• ' . bot_esc(bot_short((string) ($r['listing_title'] ?? '—'), 40))
                . ' — ' . bot_publish_status_label($r['status']) . "\n";
            if ((string) $r['status'] === 'rejected' && !empty($r['review_note'])) {
                $text .= '   ↳ ' . bot_esc(bot_short((string) $r['review_note'], 120)) . "\n";
            }
        }

        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            $text,
            bot_kb([[bot_btn('📢 درخواست جدید', 'pub')], [bot_btn('🏠 منو', 'menu')]])
        );
    }
}
