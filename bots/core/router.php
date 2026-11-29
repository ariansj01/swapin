<?php
/**
 * core/router.php — نرمال‌سازی آپدیت ورودی و مسیر‌یابی به هندلرها.
 */

if (!function_exists('bot_ctx_platform')) {
    function bot_ctx_platform(array $ctx): string { return (string) $ctx['platform']; }
    function bot_ctx_chat(array $ctx): int { return (int) $ctx['chat_id']; }
    function bot_ctx_user(array $ctx): ?array { return $ctx['user'] ?? null; }
    function bot_ctx_is_admin(array $ctx): bool { return !empty($ctx['is_admin']); }
    function bot_ctx_data(array $ctx): array { return is_array($ctx['data'] ?? null) ? $ctx['data'] : []; }
}

if (!function_exists('bot_answer_callback')) {
    /** پاسخ به callback تنها یک‌بار (برای نمایش toast و جلوگیری از خطای «قبلاً پاسخ داده شد»). */
    function bot_answer_callback(array $ctx, string $text = '', bool $alert = false): void
    {
        $key = (string) $ctx['platform'] . ':' . (string) $ctx['callback_id'];
        if (empty($ctx['callback_id']) || !empty($GLOBALS['__bot_cb_answered'][$key])) {
            return;
        }
        $GLOBALS['__bot_cb_answered'][$key] = true;
        $ctx['messenger']->answerCallback((string) $ctx['callback_id'], $text, $alert);
    }
}

if (!function_exists('bot_require_login')) {
    /** اگر کاربر به حساب سایت متصل نیست، درخواست ورود می‌کند و false برمی‌گرداند. */
    function bot_require_login(array $ctx): bool
    {
        if (!empty($ctx['user'])) {
            return true;
        }
        bot_h_auth_begin($ctx, 'برای این بخش ابتدا باید وارد حساب کاربری شوید.');
        return false;
    }
}

if (!function_exists('bot_build_ctx')) {
    function bot_build_ctx(string $platform, array $update): ?array
    {
        $mq = bot_messenger($platform);
        $type = 'unknown';
        $from = [];
        $chatId = 0;
        $messageId = null;
        $text = null;
        $contact = null;
        $photo = null;
        $document = null;
        $callbackId = null;
        $callbackData = null;
        $callbackMessageId = null;

        if (isset($update['callback_query'])) {
            $type = 'callback';
            $cq = $update['callback_query'];
            $from = $cq['from'] ?? [];
            $callbackId = (string) ($cq['id'] ?? '');
            $callbackData = (string) ($cq['data'] ?? '');
            $callbackMessageId = isset($cq['message']['message_id']) ? (int) $cq['message']['message_id'] : null;
            $chatId = (int) ($cq['message']['chat']['id'] ?? ($from['id'] ?? 0));
            $messageId = $callbackMessageId;
        } elseif (isset($update['message'])) {
            $type = 'message';
            $msg = $update['message'];
            $from = $msg['from'] ?? [];
            $chatId = (int) ($msg['chat']['id'] ?? ($from['id'] ?? 0));
            $messageId = isset($msg['message_id']) ? (int) $msg['message_id'] : null;
            $text = isset($msg['text']) ? (string) $msg['text'] : null;
            $contact = $msg['contact'] ?? null;
            if (!empty($msg['photo']) && is_array($msg['photo'])) {
                // بزرگ‌ترین تصویر
                $best = end($msg['photo']);
                $photo = ['file_id' => (string) ($best['file_id'] ?? ''), 'file_unique_id' => (string) ($best['file_unique_id'] ?? '')];
            }
            if (!empty($msg['document']['file_id'])) {
                $document = ['file_id' => (string) $msg['document']['file_id']];
            }
        } else {
            return null;
        }

        $platformUserId = (int) ($from['id'] ?? 0);
        if ($platformUserId <= 0 || $chatId === 0) {
            return null;
        }

        $botUser = bot_user_upsert($platform, $from, $chatId);
        $siteUser = !empty($botUser['user_id']) ? bot_site_user_by_id((int) $botUser['user_id']) : null;
        if (!empty($botUser['user_id']) && !$siteUser) {
            // حساب سایت حذف/غیرفعال شده — اتصال را پاک کن
            bot_user_unlink($platform, $platformUserId);
            $botUser['user_id'] = null;
        }

        $st = bot_state_get($platform, $chatId);

        return [
            'platform'            => $platform,
            'update_id'           => (int) ($update['update_id'] ?? 0),
            'type'                => $type,
            'chat_id'             => $chatId,
            'from'                => $from,
            'platform_user_id'    => $platformUserId,
            'message_id'          => $messageId,
            'text'                => $text,
            'contact'             => $contact,
            'photo'               => $photo,
            'document'            => $document,
            'callback_id'         => $callbackId,
            'callback_data'       => $callbackData,
            'callback_message_id' => $callbackMessageId,
            'messenger'           => $mq,
            'bot_user'            => $botUser,
            'user'                => $siteUser,
            'state'               => $st['state'],
            'data'                => $st['data'],
            'is_admin'            => in_array($platformUserId, bot_admin_ids($platform), true),
        ];
    }
}

if (!function_exists('bot_handle_update')) {
    function bot_handle_update(string $platform, array $update): void
    {
        try {
            $ctx = bot_build_ctx($platform, $update);
            if ($ctx === null) {
                return;
            }
            if (!empty($ctx['bot_user']['is_blocked'])) {
                return; // کاربر مسدود — نادیده گرفته می‌شود
            }
            bot_dispatch($ctx);
        } catch (Throwable $e) {
            bot_error('handle_update_failed', [
                'platform' => $platform,
                'msg'      => $e->getMessage(),
                'file'     => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }
}

if (!function_exists('bot_dispatch')) {
    function bot_dispatch(array $ctx): void
    {
        // دکمه‌های کیبورد پاسخ سریع (Reply keyboard)
        if ($ctx['type'] === 'message') {
            $text = trim((string) ($ctx['text'] ?? ''));
            if ($text === '⌨️ ورود دستی شماره') {
                bot_h_auth_ask_manual($ctx);
                return;
            }
            if ($text === '📱 ارسال شماره من') {
                bot_h_auth_begin($ctx);
                return;
            }
            if ($text !== '' && str_starts_with($text, '/')) {
                bot_route_command($ctx, $text);
                return;
            }
            if (!empty($ctx['contact'])) {
                bot_h_auth_contact($ctx);
                return;
            }
            if (bot_route_state_text($ctx, $text)) {
                return;
            }
            if (!empty($ctx['photo'])) {
                if (bot_route_state_photo($ctx)) {
                    return;
                }
            }
        }

        if ($ctx['type'] === 'callback') {
            bot_route_callback($ctx);
            bot_answer_callback($ctx); // در صورت پاسخ‌ندادن هندلر
            return;
        }

        bot_h_show_menu($ctx);
    }
}

if (!function_exists('bot_route_command')) {
    function bot_route_command(array $ctx, string $text): void
    {
        $cmd = strtolower(preg_replace('/@.*/', '', ltrim($text, '/')));
        switch ($cmd) {
            case 'start':
                bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
                bot_h_start($ctx);
                break;
            case 'help':
                bot_h_help($ctx);
                break;
            case 'menu':
                bot_h_show_menu($ctx);
                break;
            case 'cancel':
                bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
                bot_h_show_menu($ctx, 'عملیات لغو شد.');
                break;
            case 'id':
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    'شناسه شما: <code>' . (int) $ctx['platform_user_id'] . '</code>'
                    . ($ctx['is_admin'] ? "\nشما مدیر هستید." : '')
                );
                break;
            case 'admin':
                if (bot_ctx_is_admin($ctx)) {
                    bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
                    bot_h_admin_menu($ctx);
                } else {
                    bot_h_show_menu($ctx, 'دسترسی به پنل مدیریت مجاز نیست.');
                }
                break;
            default:
                bot_h_show_menu($ctx, 'دستور ناشناخته. از منو استفاده کنید.');
        }
    }
}

if (!function_exists('bot_route_state_text')) {
    function bot_route_state_text(array $ctx, string $text): bool
    {
        switch ($ctx['state']) {
            case 'auth_phone':
                bot_h_auth_phone_text($ctx, $text);
                return true;
            case 'auth_code':
                bot_h_auth_code_text($ctx, $text);
                return true;
            case 'search_city':
                bot_h_search_city_text($ctx, $text);
                return true;
            case 'search_q':
                bot_h_search_q_text($ctx, $text);
                return true;
            case 'offer_msg':
                bot_h_offer_message_text($ctx, $text);
                return true;
            case 'c_title':
            case 'c_desc':
            case 'c_price':
            case 'c_value':
            case 'c_city':
                bot_h_create_text($ctx, $text);
                return true;
            case 'adm_search_q':
                bot_h_admin_search_text($ctx, $text);
                return true;
            case 'adm_user_q':
                bot_h_admin_user_search_text($ctx, $text);
                return true;
            case 'adm_user_msg':
                bot_h_admin_user_msg_text($ctx, $text);
                return true;
            case 'adm_reject_note':
                bot_h_admin_reject_text($ctx, $text);
                return true;
            case 'adm_broadcast':
            case 'adm_broadcast_confirm':
                bot_h_admin_broadcast_text($ctx, $text);
                return true;
            case 'adm_bc_city':
                bot_h_admin_broadcast_city_text($ctx, $text);
                return true;
            case 'adm_pub_target':
                bot_h_admin_pub_target_text($ctx, $text);
                return true;
            default:
                return false;
        }
    }
}

if (!function_exists('bot_route_state_photo')) {
    function bot_route_state_photo(array $ctx): bool
    {
        if ($ctx['state'] === 'c_images') {
            bot_h_create_photo($ctx);
            return true;
        }
        return false;
    }
}

if (!function_exists('bot_route_callback')) {
    function bot_route_callback(array $ctx): void
    {
        $data = (string) ($ctx['callback_data'] ?? '');
        $parts = explode(':', $data);
        $ns = $parts[0] ?? '';
        $arg1 = $parts[1] ?? '';
        $arg2 = $parts[2] ?? '';

        switch ($ns) {
            case 'menu':
                bot_h_show_menu($ctx);
                return;
            case 'help':
                bot_h_help($ctx);
                return;
            case 'profile':
                bot_h_profile($ctx);
                return;

            /* احراز هویت */
            case 'auth':
                if ($arg1 === 'manual') {
                    bot_h_auth_ask_manual($ctx);
                } elseif ($arg1 === 'logout') {
                    bot_h_auth_logout($ctx);
                } else {
                    bot_h_auth_begin($ctx);
                }
                return;

            /* منوی جستجو */
            case 'srch':
                bot_h_search_callback($ctx, $arg1, $arg2);
                return;

            /* ناوبری دسته‌بندی (مشترک جستجو و ویزارد) */
            case 'cat':
                bot_h_category_open($ctx, (int) $arg1);
                return;
            case 'catsel':
                bot_h_category_select($ctx, (int) $arg1);
                return;
            case 'catup':
                bot_h_category_up($ctx);
                return;

            /* نتایج جستجو */
            case 'res':
                bot_h_result_callback($ctx, $arg1, (int) $arg2);
                return;

            /* نمایش آگهی با شناسه */
            case 'lst':
                bot_h_show_listing($ctx, (int) $arg1, true);
                return;

            /* آگهی‌های من */
            case 'mine':
                bot_h_mine_callback($ctx, $arg1, (int) $arg2);
                return;

            /* ذخیره‌شده‌ها و اعلان‌ها */
            case 'saved':
                bot_h_saved_callback($ctx, $arg1, (int) $arg2);
                return;
            case 'notif':
                bot_h_notif_callback($ctx, $arg1, (int) $arg2);
                return;

            /* ثبت آگهی */
            case 'create':
                bot_h_create_callback($ctx, $arg1, $arg2);
                return;

            /* درخواست معاوضه */
            case 'offer':
                bot_h_offer_callback($ctx, $arg1, (int) $arg2);
                return;

            /* پنل مدیریت */
            case 'adm':
                bot_h_admin_callback($ctx);
                return;

            default:
                bot_h_show_menu($ctx);
        }
    }
}
