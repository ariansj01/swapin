<?php
/**
 * handlers/start.php — شروع، منو، راهنما، حساب کاربری و ورود با موبایل.
 */

if (!function_exists('bot_h_start')) {
    function bot_h_start(array $ctx): void
    {
        $brand = defined('APP_NAME') ? APP_NAME : 'سواَپین';
        $text = "👋 سلام! به ربات <b>{$brand}</b> خوش آمدید.\n\n";
        $text .= "از این‌جا می‌توانید آگهی جستجو کنید، درخواست انتشار بدهید، معاوضه پیشنهاد دهید و اعلان‌ها را دریافت کنید.";

        if (!empty($ctx['user'])) {
            $name = bot_user_display_name($ctx['user']);
            $text .= "\n\nخوش برگشتی، <b>" . bot_esc($name) . "</b>!";
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_main_menu_kb(bot_ctx_is_admin($ctx)), bot_remove_kb());
            return;
        }

        $text .= "\n\nبرای استفاده کامل، ابتدا وارد حساب کاربری سواَپین شوید.";
        $kb = bot_kb([
            [bot_btn('📱 ورود با شماره موبایل', 'auth')],
            [bot_btn('🔍 جستجوی آگهی بدون ورود', 'srch')],
        ]);
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, $kb);
    }
}

if (!function_exists('bot_h_show_menu')) {
    function bot_h_show_menu(array $ctx, string $intro = ''): void
    {
        $text = $intro !== '' ? $intro . "\n\n" : '';
        $text .= "🏠 <b>منوی اصلی</b>\nیکی از گزینه‌ها را انتخاب کنید:";
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_main_menu_kb(bot_ctx_is_admin($ctx)), bot_remove_kb());
    }
}

if (!function_exists('bot_h_help')) {
    function bot_h_help(array $ctx): void
    {
        $text = "📖 <b>راهنما</b>\n\n";
        $text .= "• /start — شروع و منوی اصلی\n";
        $text .= "• /menu — منوی اصلی\n";
        $text .= "• /cancel — لغو عملیات جاری\n";
        $text .= "• /id — نمایش شناسه شما\n\n";
        $text .= "با دکمه‌های منو می‌توانید آگهی جستجو کنید، درخواست انتشار بدهید، آگهی‌ها را ذخیره کنید، درخواست معاوضه بفرستید و اعلان‌ها را ببینید.";
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_main_menu_kb(bot_ctx_is_admin($ctx)));
    }
}

if (!function_exists('bot_h_profile')) {
    function bot_h_profile(array $ctx): void
    {
        if (!bot_require_login($ctx)) {
            return;
        }
        $u = $ctx['user'];
        $mine = bot_listings_mine_count((int) $u['id']);
        $saved = bot_saved_count((int) $u['id']);
        $unread = bot_notifications_unread_count((int) $u['id']);

        $text = "👤 <b>حساب کاربری</b>\n\n";
        $text .= "نام: " . bot_esc(bot_user_display_name($u)) . "\n";
        $text .= "موبایل: <code>" . bot_esc(bot_phone_local((string) ($u['phone'] ?? ''))) . "</code>\n";
        if (!empty($u['city'])) {
            $text .= "شهر: " . bot_esc((string) $u['city']) . "\n";
        }
        $text .= "\n📦 آگهی‌های من: " . fmt_num($mine) . "\n";
        $text .= "⭐ ذخیره‌شده‌ها: " . fmt_num($saved) . "\n";
        $text .= "🔔 اعلان‌های خوانده‌نشده: " . fmt_num($unread) . "\n";

        $rows = [
            [bot_btn('📦 آگهی‌های من', 'mine'), bot_btn('⭐ ذخیره‌شده‌ها', 'saved')],
            [bot_btn('🔔 اعلان‌ها', 'notif'), bot_btn('📢 درخواست انتشار', 'pub')],
        ];
        if (defined('APP_URL')) {
            $rows[] = [bot_url_btn('🌐 ورود به سایت', APP_URL)];
        }
        $rows[] = [bot_btn('🚪 خروج از حساب', 'auth:logout'), bot_btn('🔙 منو', 'menu')];

        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

/* ─────────────────────────── ورود / اتصال حساب ─────────────────────────── */

if (!function_exists('bot_h_auth_begin')) {
    function bot_h_auth_begin(array $ctx, string $intro = ''): void
    {
        $text = $intro !== '' ? $intro . "\n\n" : '';
        $text .= "📱 <b>ورود به حساب سواَپین</b>\n\n";
        $text .= "برای اتصال، شماره موبایل حساب خود را به اشتراک بگذارید یا به‌صورت دستی وارد کنید.";
        $kb = bot_kb([
            [bot_btn('⌨️ ورود دستی با کد', 'auth:manual')],
            [bot_btn('🔙 منو', 'menu')],
        ]);
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, $kb, bot_contact_kb());
    }
}

if (!function_exists('bot_h_auth_contact')) {
    function bot_h_auth_contact(array $ctx): void
    {
        $contact = $ctx['contact'] ?? [];
        $phoneRaw = (string) ($contact['phone_number'] ?? '');
        $ownerId = isset($contact['user_id']) ? (int) $contact['user_id'] : null;

        // امنیت: فقط شماره‌ای که خودِ فرستنده مالک آن است پذیرفته می‌شود.
        if ($ownerId !== null && $ownerId !== (int) $ctx['platform_user_id']) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                '⚠️ لطفاً فقط شماره حساب خودتان را به اشتراک بگذارید.',
                bot_kb([[bot_btn('🔁 تلاش دوباره', 'auth')]])
            );
            return;
        }

        $intl = bot_phone_intl($phoneRaw);
        if ($intl === null) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'شماره نامعتبر است. دوباره تلاش کنید.', bot_kb([[bot_btn('🔁 تلاش دوباره', 'auth')]]));
            return;
        }

        $user = bot_site_user_by_phone($intl);
        if (!$user) {
            // شماره تأییدشده توسط پیام‌رسان → ایجاد حساب جدید (هم‌راستا با ثبت‌نام سایت)
            try {
                $uid = register_phone_user($intl);
                $user = bot_site_user_by_id($uid);
            } catch (Throwable $e) {
                bot_error('auth_contact_register_failed', ['msg' => $e->getMessage()]);
            }
        }
        if (!$user) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "حسابی با این شماره یافت نشد و ساخت حساب ناموفق بود.\nلطفاً از سایت ثبت‌نام کنید.",
                bot_kb([[bot_btn('🌐 سایت سواَپین', 'menu')]])
            );
            return;
        }

        bot_finish_login($ctx, $user, $intl);
    }
}

if (!function_exists('bot_h_auth_ask_manual')) {
    function bot_h_auth_ask_manual(array $ctx): void
    {
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'auth_phone', []);
        $text = "⌨️ شماره موبایل خود را به‌صورت ۰۹xxxxxxxxx وارد کنید:";
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb([[bot_btn('🔙 منو', 'menu')]]), bot_remove_kb());
    }
}

if (!function_exists('bot_h_auth_phone_text')) {
    function bot_h_auth_phone_text(array $ctx, string $text): void
    {
        $intl = bot_phone_intl($text);
        if ($intl === null) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ شماره نامعتبر است. مثال صحیح: 09123456789');
            return;
        }

        $data = bot_ctx_data($ctx);
        $last = (int) ($data['otp_sent_at'] ?? 0);
        if ($last > 0 && (time() - $last) < 60) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '⏳ لطفاً ' . (60 - (time() - $last)) . ' ثانیه دیگر تلاش کنید.');
            return;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        try {
            DB::query('DELETE FROM otp_codes WHERE phone = ?', [$intl]);
            DB::query(
                'INSERT INTO otp_codes (phone, code, expires_at, created_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())',
                [$intl, password_hash($code, PASSWORD_BCRYPT), OTP_EXPIRE]
            );
        } catch (Throwable $e) {
            bot_error('auth_otp_insert_failed', ['msg' => $e->getMessage()]);
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'خطای موقت. دوباره تلاش کنید.');
            return;
        }

        $sent = false;
        try {
            $sent = send_otp_sms($intl, $code);
        } catch (Throwable $e) {
            bot_error('auth_otp_sms_failed', ['msg' => $e->getMessage()]);
        }

        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'auth_code', [
            'phone_intl'   => $intl,
            'otp_sent_at'  => time(),
            'dev_code'     => function_exists('app_is_production') && !app_is_production() ? $code : null,
        ]);

        if ($sent) {
            $msg = "📩 کد تأیید به شماره <code>" . bot_esc(bot_phone_local($intl)) . "</code> ارسال شد.\nکد ۶ رقمی را وارد کنید:";
        } else {
            $msg = "⚠️ ارسال پیامک ناموفق بود.";
            if (function_exists('app_is_production') && !app_is_production()) {
                $msg .= "\n(حالت توسعه) کد: <code>{$code}</code>";
            }
            $msg .= "\nکد را وارد کنید یا دوباره تلاش کنید.";
        }
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $msg, bot_kb([[bot_btn('🔁 شماره دیگر', 'auth:manual'), bot_btn('🔙 منو', 'menu')]]));
    }
}

if (!function_exists('bot_h_auth_code_text')) {
    function bot_h_auth_code_text(array $ctx, string $text): void
    {
        $data = bot_ctx_data($ctx);
        $intl = (string) ($data['phone_intl'] ?? '');
        $code = preg_replace('/\D+/', '', normalize_digits($text)) ?? '';

        if ($intl === '') {
            bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
            bot_h_auth_begin($ctx);
            return;
        }

        $row = DB::fetch(
            'SELECT * FROM otp_codes WHERE phone = ? AND used = 0 AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1',
            [$intl]
        );

        if ($row && $code !== '' && password_verify($code, (string) $row['code'])) {
            DB::query('UPDATE otp_codes SET used = 1 WHERE id = ?', [(int) $row['id']]);
            $user = bot_site_user_by_phone($intl);
            if (!$user) {
                try {
                    $uid = register_phone_user($intl);
                    $user = bot_site_user_by_id($uid);
                } catch (Throwable $e) {
                    bot_error('auth_code_register_failed', ['msg' => $e->getMessage()]);
                }
            }
            if ($user) {
                bot_finish_login($ctx, $user, $intl);
                return;
            }
        }

        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            '❌ کد نامعتبر یا منقضی‌شده است. دوباره تلاش کنید.',
            bot_kb([[bot_btn('🔁 شماره دیگر', 'auth:manual'), bot_btn('🔙 منو', 'menu')]])
        );
    }
}

if (!function_exists('bot_finish_login')) {
    function bot_finish_login(array $ctx, array $user, string $intl): void
    {
        bot_user_link(bot_ctx_platform($ctx), (int) $ctx['platform_user_id'], (int) $user['id'], $intl);
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));

        $name = bot_user_display_name($user);
        $text = "✅ با موفقیت وارد شدید، <b>" . bot_esc($name) . "</b>.\n\nاز منوی زیر استفاده کنید:";
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_main_menu_kb(bot_ctx_is_admin($ctx)), bot_remove_kb());
    }
}

if (!function_exists('bot_h_auth_logout')) {
    function bot_h_auth_logout(array $ctx): void
    {
        bot_user_unlink(bot_ctx_platform($ctx), (int) $ctx['platform_user_id']);
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            '🚪 از حساب خود خارج شدید.',
            bot_kb([[bot_btn('📱 ورود دوباره', 'auth'), bot_btn('🔙 منو', 'menu')]])
        );
    }
}
