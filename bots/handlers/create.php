<?php
/**
 * handlers/create.php — ویزارد ثبت آگهی از طریق ربات (عنوان، دسته، توضیح، تصاویر، مبلغ، شهر).
 */

/* ─────────────────────────── پیش‌نویس ─────────────────────────── */

if (!function_exists('bot_create_draft')) {
    function bot_create_draft(array $ctx): array
    {
        $d = bot_ctx_data($ctx);
        return is_array($d['draft'] ?? null) ? $d['draft'] : [];
    }
}

if (!function_exists('bot_create_save')) {
    function bot_create_save(array $ctx, array $draft): void
    {
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['draft' => $draft], 'create');
    }
}

if (!function_exists('bot_create_ask')) {
    function bot_create_ask(array $ctx, string $state, string $question, array $extraButtons = []): void
    {
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), $state, bot_ctx_data($ctx));
        $rows = $extraButtons;
        $rows[] = [bot_btn('🔙 انصراف', 'create')];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $question, bot_kb($rows), bot_remove_kb());
    }
}

/* ─────────────────────────── صفحه ویزارد ─────────────────────────── */

if (!function_exists('bot_h_create_callback')) {
    function bot_h_create_callback(array $ctx, string $a1, string $a2): void
    {
        if (!bot_require_login($ctx)) {
            return;
        }
        switch ($a1) {
            case '':
                bot_h_create_screen($ctx);
                return;

            case 'reset':
                bot_create_save($ctx, []);
                bot_h_create_screen($ctx);
                return;

            case 't':
                bot_create_ask($ctx, 'c_title', "📝 عنوان آگهی را بنویسید (۵ تا ۲۰۰ کاراکتر):");
                return;
            case 'd':
                bot_create_ask($ctx, 'c_desc', "🧾 توضیحات آگهی را بنویسید (حداقل ۲۰ کاراکتر):");
                return;
            case 'val':
                bot_create_ask($ctx, 'c_value', "💰 ارزش تقریبی کالا را به تومان و فقط عدد بنویسید (مثلاً 5000000):");
                return;
            case 'price':
                bot_create_ask($ctx, 'c_price', "💵 قیمت فروش را به تومان و فقط عدد بنویسید (مثلاً 5000000):");
                return;
            case 'city':
                bot_create_ask($ctx, 'c_city', "📍 نام شهر را بنویسید (مثلاً تهران):");
                return;

            case 'cat':
                bot_category_open_ctx($ctx, 0, 'wizard');
                return;
            case 'want':
                bot_category_open_ctx($ctx, 0, 'want');
                return;

            case 'cond':
                if ($a2 !== '') {
                    $draft = bot_create_draft($ctx);
                    $draft['condition'] = $a2;
                    bot_create_save($ctx, $draft);
                    bot_h_create_screen($ctx);
                    return;
                }
                $rows = [
                    [bot_btn('نو', 'create:cond:new'), bot_btn('در حد نو', 'create:cond:like_new')],
                    [bot_btn('سالم', 'create:cond:good'), bot_btn('متوسط', 'create:cond:fair')],
                    [bot_btn('کارکرده', 'create:cond:poor')],
                    [bot_btn('🔙 انصراف', 'create')],
                ];
                $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), "📦 وضعیت کالا:", bot_kb($rows));
                return;

            case 'mode':
                if ($a2 !== '') {
                    $draft = bot_create_draft($ctx);
                    $draft['listing_mode'] = in_array($a2, ['swap', 'sell', 'both'], true) ? $a2 : 'swap';
                    bot_create_save($ctx, $draft);
                    bot_h_create_screen($ctx);
                    return;
                }
                $rows = [
                    [bot_btn('🔄 معاوضه', 'create:mode:swap')],
                    [bot_btn('💵 فروش', 'create:mode:sell')],
                    [bot_btn('🔄💵 فروش و معاوضه', 'create:mode:both')],
                    [bot_btn('🔙 انصراف', 'create')],
                ];
                $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), "🔄 نوع معامله:", bot_kb($rows));
                return;

            case 'img':
                bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'c_images', bot_ctx_data($ctx));
                $rows = [
                    [bot_btn('✅ پایان تصاویر', 'create')],
                    [bot_btn('🔙 انصراف', 'create')],
                ];
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    "🖼 تصاویر آگهی را یکی‌یکی ارسال کنید (حداقل ۱ و حداکثر " . fmt_num(BOT_MAX_IMAGES) . " تصویر).\nپس از پایان، دکمه «پایان تصاویر» را بزنید.",
                    bot_kb($rows),
                    bot_remove_kb()
                );
                return;

            case 'submit':
                bot_h_create_submit($ctx);
                return;
        }
    }
}

if (!function_exists('bot_h_create_screen')) {
    function bot_h_create_screen(array $ctx): void
    {
        $draft = bot_create_draft($ctx);
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'create', ['draft' => $draft]);

        $check = fn($v) => !empty($v) ? '✅' : '⬜';
        $mode = (string) ($draft['listing_mode'] ?? 'swap');
        $images = is_array($draft['images'] ?? null) ? count($draft['images']) : 0;

        $text = "➕ <b>ثبت آگهی جدید</b>\n\n";
        $text .= $check($draft['title'] ?? '') . " عنوان: " . (!empty($draft['title']) ? bot_esc(bot_short((string) $draft['title'], 40)) : '—') . "\n";
        $text .= $check($draft['description'] ?? '') . " توضیحات: " . (!empty($draft['description']) ? bot_esc(bot_short((string) $draft['description'], 30)) : '—') . "\n";
        $text .= $check($draft['category_id'] ?? 0) . " دسته‌بندی: " . bot_esc((string) ($draft['category_name'] ?? '—')) . "\n";
        $text .= $check($draft['want_category_id'] ?? 0) . " دسته‌ی موردنظر: " . bot_esc((string) ($draft['want_category_name'] ?? '—')) . "\n";
        $text .= "📦 وضعیت: " . bot_esc(!empty($draft['condition']) ? bot_condition_label((string) $draft['condition']) : 'سالم') . "\n";
        $text .= "🔄 نوع معامله: " . bot_esc(bot_mode_label($mode)) . "\n";
        $text .= $check($draft['estimated_value'] ?? 0) . " ارزش تقریبی: " . (!empty($draft['estimated_value']) ? bot_money($draft['estimated_value']) : '—') . "\n";
        if ($mode === 'sell' || $mode === 'both') {
            $text .= $check($draft['sell_price'] ?? 0) . " قیمت فروش: " . (!empty($draft['sell_price']) ? bot_money($draft['sell_price']) : '—') . "\n";
        }
        $text .= $check($draft['city'] ?? '') . " شهر: " . bot_esc((string) ($draft['city'] ?? '—')) . "\n";
        $text .= ($images > 0 ? '✅' : '⬜') . " تصاویر: " . fmt_num($images) . "\n";

        $rows = [
            [bot_btn('📝 عنوان', 'create:t'), bot_btn('🧾 توضیحات', 'create:d')],
            [bot_btn('🗂 دسته‌بندی', 'create:cat'), bot_btn('🎁 دسته‌ی موردنظر', 'create:want')],
            [bot_btn('📦 وضعیت', 'create:cond'), bot_btn('🔄 نوع معامله', 'create:mode')],
            [bot_btn('💰 ارزش تقریبی', 'create:val')],
            [bot_btn('💵 قیمت فروش', 'create:price'), bot_btn('📍 شهر', 'create:city')],
            [bot_btn('🖼 تصاویر (' . fmt_num($images) . ')', 'create:img')],
            [bot_btn('✅ ثبت نهایی', 'create:submit')],
            [bot_btn('♻️ پاک‌کردن', 'create:reset'), bot_btn('🏠 منو', 'menu')],
        ];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

/* ─────────────────────────── ورودی متن ─────────────────────────── */

if (!function_exists('bot_h_create_text')) {
    function bot_h_create_text(array $ctx, string $text): void
    {
        $draft = bot_create_draft($ctx);

        switch ($ctx['state']) {
            case 'c_title':
                $text = trim($text);
                if (mb_strlen($text) < 5) {
                    $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ عنوان باید حداقل ۵ کاراکتر باشد. دوباره بنویسید:');
                    return;
                }
                $draft['title'] = mb_substr($text, 0, 200);
                break;

            case 'c_desc':
                $text = trim($text);
                if (mb_strlen($text) < 20) {
                    $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ توضیحات باید حداقل ۲۰ کاراکتر باشد. دوباره بنویسید:');
                    return;
                }
                $draft['description'] = mb_substr($text, 0, 3000);
                break;

            case 'c_value':
                $num = (int) preg_replace('/\D+/', '', normalize_digits($text));
                if ($num <= 0) {
                    $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ عدد نامعتبر است. فقط عدد بنویسید (مثلاً 5000000):');
                    return;
                }
                $draft['estimated_value'] = $num;
                break;

            case 'c_price':
                $num = (int) preg_replace('/\D+/', '', normalize_digits($text));
                if ($num <= 0) {
                    $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ عدد نامعتبر است. فقط عدد بنویسید (مثلاً 5000000):');
                    return;
                }
                $draft['sell_price'] = $num;
                break;

            case 'c_city':
                $city = bot_city_guess($text);
                if ($city === null) {
                    $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ شهر یافت نشد. نام دیگری امتحان کنید:');
                    return;
                }
                $draft['city'] = $city;
                break;

            default:
                bot_h_create_screen($ctx);
                return;
        }

        bot_create_save($ctx, $draft);
        bot_h_create_screen($ctx);
    }
}

/* ─────────────────────────── ورودی تصویر ─────────────────────────── */

if (!function_exists('bot_h_create_photo')) {
    function bot_h_create_photo(array $ctx): void
    {
        $fileId = (string) ($ctx['photo']['file_id'] ?? '');
        if ($fileId === '') {
            return;
        }
        $draft = bot_create_draft($ctx);
        $images = is_array($draft['images'] ?? null) ? $draft['images'] : [];

        if (in_array($fileId, $images, true)) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'این تصویر قبلاً اضافه شده است.');
            return;
        }
        if (count($images) >= BOT_MAX_IMAGES) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '⚠️ به حداکثر تعداد تصویر رسیدید. دکمه «پایان تصاویر» را بزنید.');
            return;
        }
        $images[] = $fileId;
        $draft['images'] = $images;
        bot_create_save($ctx, $draft);

        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "✅ تصویر اضافه شد (" . fmt_num(count($images)) . " از " . fmt_num(BOT_MAX_IMAGES) . ").\nتصویر دیگری بفرستید یا «پایان تصاویر» را بزنید.",
            bot_kb([
                [bot_btn('➕ افزودن تصویر دیگر', 'create:img')],
                [bot_btn('✅ پایان تصاویر', 'create')],
                [bot_btn('🔙 انصراف', 'create')],
            ])
        );
    }
}

/* ─────────────────────────── انتخاب دسته ─────────────────────────── */

if (!function_exists('bot_h_create_set_category')) {
    function bot_h_create_set_category(array $ctx, array $cat): void
    {
        if (!empty(bot_category_children((int) $cat['id']))) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                'برای آگهی باید یک زیردسته‌ی نهایی انتخاب شود. یکی از زیردسته‌ها را انتخاب کنید:',
                bot_kb([[bot_btn('🔙 بازگشت', 'cat:' . (int) $cat['id'])]])
            );
            bot_category_render($ctx, (int) $cat['id'], 'wizard');
            return;
        }
        $draft = bot_create_draft($ctx);
        $draft['category_id'] = (int) $cat['id'];
        $draft['category_name'] = (string) $cat['name'];
        bot_create_save($ctx, $draft);
        bot_h_create_screen($ctx);
    }
}

if (!function_exists('bot_h_create_set_want_category')) {
    function bot_h_create_set_want_category(array $ctx, array $cat): void
    {
        $draft = bot_create_draft($ctx);
        $draft['want_category_id'] = (int) $cat['id'];
        $draft['want_category_name'] = (string) $cat['name'];
        bot_create_save($ctx, $draft);
        bot_h_create_screen($ctx);
    }
}

/* ─────────────────────────── ثبت نهایی ─────────────────────────── */

if (!function_exists('bot_h_create_submit')) {
    function bot_h_create_submit(array $ctx): void
    {
        $draft = bot_create_draft($ctx);
        $mode = (string) ($draft['listing_mode'] ?? 'swap');

        $errors = [];
        if (empty($draft['title'])) {
            $errors[] = 'عنوان';
        }
        if (empty($draft['description'])) {
            $errors[] = 'توضیحات';
        }
        if (empty($draft['category_id'])) {
            $errors[] = 'دسته‌بندی';
        }
        if (empty($draft['estimated_value'])) {
            $errors[] = 'ارزش تقریبی';
        }
        if (($mode === 'sell' || $mode === 'both') && empty($draft['sell_price'])) {
            $errors[] = 'قیمت فروش';
        }
        if (empty($draft['city'])) {
            $errors[] = 'شهر';
        }
        if (empty($draft['images'])) {
            $errors[] = 'تصاویر';
        }
        if ($errors) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                '⚠️ این موارد کامل نشده‌اند: ' . implode('، ', $errors),
                bot_kb([[bot_btn('🔙 بازگشت به فرم', 'create')]])
            );
            return;
        }

        $mq = $ctx['messenger'];
        $chatId = bot_ctx_chat($ctx);
        $mq->sendChatAction($chatId, 'upload_photo');

        // دانلود تصاویر به فایل موقت (قبل از ساخت آگهی تا از آگهی بی‌تصویر جلوگیری شود)
        $temps = [];
        foreach ((array) $draft['images'] as $fileId) {
            $path = $mq->downloadFile((string) $fileId);
            if ($path !== null && is_file($path) && filesize($path) > 0) {
                $temps[] = $path;
            }
        }
        if (empty($temps)) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                '❌ دریافت تصاویر ناموفق بود. لطفاً تصاویر را دوباره ارسال کنید.',
                bot_kb([[bot_btn('🖼 تصاویر', 'create:img')]])
            );
            return;
        }

        $res = bot_listing_create((int) $ctx['user']['id'], [
            'title'            => (string) $draft['title'],
            'description'      => (string) $draft['description'],
            'category_id'      => (int) $draft['category_id'],
            'want_category_id' => (int) ($draft['want_category_id'] ?? 0),
            'condition'        => (string) ($draft['condition'] ?? 'good'),
            'listing_mode'     => $mode,
            'estimated_value'  => (int) $draft['estimated_value'],
            'sell_price'       => (int) ($draft['sell_price'] ?? 0),
            'city'             => (string) $draft['city'],
        ]);

        if (!$res['ok']) {
            foreach ($temps as $t) {
                @unlink($t);
            }
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ ' . bot_esc($res['error'] ?? 'ثبت ناموفق بود.'), bot_kb([[bot_btn('🔙 بازگشت به فرم', 'create')]]));
            return;
        }

        $files = [];
        foreach ($temps as $t) {
            $files[] = ['name' => basename($t), 'tmp_name' => $t, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($t)];
        }
        $added = bot_listing_add_images((int) $res['id'], $files);
        foreach ($temps as $t) {
            @unlink($t);
        }

        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));

        $text = "🎉 آگهی شما با موفقیت ثبت شد.\n";
        $text .= "🆔 کد آگهی: " . (int) $res['id'] . "\n";
        $text .= "🖼 تصاویر: " . fmt_num($added) . "\n\n";
        $text .= "آگهی پس از بررسی توسط کارشناسان منتشر می‌شود.";

        $rows = [[bot_btn('📦 آگهی‌های من', 'mine')]];
        if (defined('APP_URL')) {
            $rows[] = [bot_url_btn('🌐 مشاهده در سایت', listing_url((int) $res['id'], (string) $draft['title']))];
        }
        $rows[] = [bot_btn('🏠 منو', 'menu')];
        $ctx['messenger']->sendMessage($chatId, $text, bot_kb($rows));
    }
}
