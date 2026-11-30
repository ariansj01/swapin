<?php
/**
 * handlers/browse.php — جستجو، فیلترها، نتایج، جزئیات آگهی، آگهی‌های مرتبط و شروع معاوضه.
 */

/* ─────────────────────────── دسترسی به فیلترها ─────────────────────────── */

if (!function_exists('bot_sf')) {
    function bot_sf(array $ctx): array
    {
        $d = bot_ctx_data($ctx);
        return is_array($d['sf'] ?? null) ? $d['sf'] : [];
    }
    function bot_sf_save(array $ctx, array $sf): void
    {
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['sf' => $sf]);
    }
}

/* ─────────────────────────── صفحه جستجو ─────────────────────────── */

if (!function_exists('bot_h_search_screen')) {
    function bot_h_search_screen(array $ctx): void
    {
        $sf = bot_sf($ctx);
        $cat = $sf['cat_name'] ?? 'همه دسته‌ها';
        $city = $sf['city'] ?? 'همه شهرها';
        $price = bot_price_range_label($sf['price'] ?? null);
        $modeLbl = match ($sf['mode'] ?? '') {
            'swap' => 'معاوضه',
            'sell' => 'فروش',
            'both' => 'فروش/معاوضه',
            default => 'همه',
        };

        $text = "🔍 <b>جستجوی آگهی</b>\n\n";
        $text .= "🗂 دسته: <b>" . bot_esc($cat) . "</b>\n";
        $text .= "📍 شهر: <b>" . bot_esc($city) . "</b>\n";
        $text .= "💰 قیمت: <b>" . bot_esc($price) . "</b>\n";
        $text .= "🔄 نوع معامله: <b>" . bot_esc($modeLbl) . "</b>\n";
        if (!empty($sf['q'])) {
            $text .= "🔤 عبارت: <b>" . bot_esc($sf['q']) . "</b>\n";
        }

        $rows = [
            [bot_btn('🗂 دسته‌بندی', 'srch:cat'), bot_btn('📍 شهر', 'srch:city')],
            [bot_btn('💰 قیمت', 'srch:price'), bot_btn('🔄 نوع معامله', 'srch:mode')],
            [bot_btn('🔤 جستجوی متنی', 'srch:q')],
            [bot_btn('✅ نمایش نتایج', 'srch:run')],
            [bot_btn('♻️ پاک‌کردن فیلترها', 'srch:reset'), bot_btn('🔙 منو', 'menu')],
        ];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

if (!function_exists('bot_h_search_callback')) {
    function bot_h_search_callback(array $ctx, string $a1, string $a2): void
    {
        switch ($a1) {
            case '':
                bot_h_search_screen($ctx);
                return;

            case 'reset':
                bot_sf_save($ctx, []);
                bot_h_search_screen($ctx);
                return;

            case 'cat':
                bot_category_open_ctx($ctx, 0, 'search');
                return;

            case 'city':
                if ($a2 === 'all') {
                    $sf = bot_sf($ctx);
                    unset($sf['city']);
                    bot_sf_save($ctx, $sf);
                    bot_h_search_screen($ctx);
                } elseif ($a2 === 'type') {
                    bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'search_city', ['sf' => bot_sf($ctx)]);
                    $ctx['messenger']->sendMessage(
                        bot_ctx_chat($ctx),
                        "📍 نام شهر را بنویسید (مثلاً: تهران):",
                        bot_kb([[bot_btn('🌐 همه شهرها', 'srch:city:all')], [bot_btn('🔙 جستجو', 'srch')]])
                    );
                } else {
                    $rows = [
                        [bot_btn('🌐 همه شهرها', 'srch:city:all')],
                        [bot_btn('⌨️ نوشتن نام شهر', 'srch:city:type')],
                        [bot_btn('🔙 جستجو', 'srch')],
                    ];
                    $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), "📍 شهر موردنظر را انتخاب کنید:", bot_kb($rows));
                }
                return;

            case 'price':
                if ($a2 !== '') {
                    bot_h_search_set_value($ctx, 'price', $a2);
                    return;
                }
                $rows = [
                    [bot_btn('همه قیمت‌ها', 'srch:price:any')],
                    [bot_btn('تا ۱ میلیون', 'srch:price:p1'), bot_btn('۱ تا ۵ میلیون', 'srch:price:p2')],
                    [bot_btn('۵ تا ۲۰ میلیون', 'srch:price:p3'), bot_btn('بیش از ۲۰ میلیون', 'srch:price:p4')],
                    [bot_btn('🔙 جستجو', 'srch')],
                ];
                $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), "💰 محدوده قیمت (ارزش تقریبی):", bot_kb($rows));
                return;

            case 'mode':
                if ($a2 !== '') {
                    bot_h_search_set_value($ctx, 'mode', $a2);
                    return;
                }
                $rows = [
                    [bot_btn('همه', 'srch:mode:any')],
                    [bot_btn('معاوضه', 'srch:mode:swap'), bot_btn('فروش', 'srch:mode:sell')],
                    [bot_btn('🔙 جستجو', 'srch')],
                ];
                $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), "🔄 نوع معامله:", bot_kb($rows));
                return;

            case 'q':
                bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'search_q', ['sf' => bot_sf($ctx)]);
                $ctx['messenger']->sendMessage(
                    bot_ctx_chat($ctx),
                    "🔤 عبارت جستجو را بنویسید:",
                    bot_kb([[bot_btn('🔙 جستجو', 'srch')]])
                );
                return;

            case 'run':
                bot_h_search_run($ctx, 1);
                return;
        }
    }
}

if (!function_exists('bot_h_search_set_value')) {
    function bot_h_search_set_value(array $ctx, string $type, string $value): void
    {
        $sf = bot_sf($ctx);
        if ($type === 'price') {
            $range = match ($value) {
                'p1' => [0, 1000000],
                'p2' => [1000000, 5000000],
                'p3' => [5000000, 20000000],
                'p4' => [20000000, 0],
                default => null,
            };
            if ($range === null) {
                unset($sf['price']);
            } else {
                $sf['price'] = $range;
            }
        } elseif ($type === 'mode') {
            if (in_array($value, ['swap', 'sell', 'both'], true)) {
                $sf['mode'] = $value;
            } else {
                unset($sf['mode']);
            }
        }
        bot_sf_save($ctx, $sf);
        bot_h_search_screen($ctx);
    }
}

if (!function_exists('bot_h_search_city_text')) {
    function bot_h_search_city_text(array $ctx, string $text): void
    {
        $city = bot_city_guess($text);
        if ($city === null) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ شهر یافت نشد. نام دیگری امتحان کنید یا «همه شهرها» را بزنید.');
            return;
        }
        $sf = bot_sf($ctx);
        $sf['city'] = $city;
        bot_sf_save($ctx, $sf);
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'idle', bot_ctx_data($ctx));
        bot_h_search_screen($ctx);
    }
}

if (!function_exists('bot_h_search_q_text')) {
    function bot_h_search_q_text(array $ctx, string $text): void
    {
        $text = trim($text);
        if (mb_strlen($text) < 2) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ عبارت خیلی کوتاه است.');
            return;
        }
        $sf = bot_sf($ctx);
        $sf['q'] = mb_substr($text, 0, 60);
        bot_sf_save($ctx, $sf);
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'idle', bot_ctx_data($ctx));
        bot_h_search_screen($ctx);
    }
}

if (!function_exists('bot_h_search_run')) {
    function bot_h_search_run(array $ctx, int $page): void
    {
        $sf = bot_sf($ctx);
        $filters = [
            'category_id' => $sf['cat_id'] ?? null,
            'city'        => $sf['city'] ?? null,
            'q'           => $sf['q'] ?? null,
            'trade_mode'  => $sf['mode'] ?? null,
        ];
        if (!empty($sf['price'][0] ?? 0)) {
            $filters['price_min'] = $sf['price'][0];
        }
        if (!empty($sf['price'][1] ?? 0)) {
            $filters['price_max'] = $sf['price'][1];
        }

        $res = bot_listings_search($filters, $page, 12);
        if ($res['total'] === 0) {
            $ctx['messenger']->sendMessage(
                bot_ctx_chat($ctx),
                "😕 آگهی‌ای با این فیلترها پیدا نشد.\nفیلترها را تغییر دهید و دوباره تلاش کنید.",
                bot_kb([[bot_btn('🔧 تغییر فیلترها', 'srch')], [bot_btn('🔙 منو', 'menu')]])
            );
            return;
        }

        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), [
            'results' => $res['ids'],
            'rpage'   => $res['page'],
            'rpages'  => $res['pages'],
            'rtotal'  => $res['total'],
            'rindex'  => 0,
        ], 'idle');

        bot_h_show_result_at($ctx, 0);
    }
}

/* ─────────────────────────── نمایش یک نتیجه ─────────────────────────── */

if (!function_exists('bot_result_keyboard')) {
    function bot_result_keyboard(array $ctx, int $listingId, int $index): array
    {
        $d = bot_ctx_data($ctx);
        $count = count($d['results'] ?? []);
        $page = (int) ($d['rpage'] ?? 1);
        $pages = (int) ($d['rpages'] ?? 1);
        $total = (int) ($d['rtotal'] ?? $count);

        $nav = [];
        if ($index > 0 || $page > 1) {
            $nav[] = bot_btn('⬅️', 'res:nav:' . ($index - 1));
        }
        $nav[] = bot_btn(($index + 1) . ' / ' . $total, 'res:noop:0');
        if ($index < $count - 1 || $page < $pages) {
            $nav[] = bot_btn('➡️', 'res:nav:' . ($index + 1));
        }

        $saved = !empty($ctx['user']) && bot_saved_exists((int) $ctx['user']['id'], $listingId);
        $rows = [$nav];
        $rows[] = [
            bot_btn($saved ? '💔 حذف از ذخیره' : '⭐ ذخیره', 'res:save:' . $listingId),
            bot_btn('🤝 درخواست معاوضه', 'offer:start:' . $listingId),
        ];
        $rows[] = [bot_btn('🔎 آگهی‌های مرتبط', 'res:rel:' . $listingId)];
        $rows[] = [bot_btn('🔧 فیلترها', 'srch'), bot_btn('🏠 منو', 'menu')];
        return bot_kb($rows);
    }
}

if (!function_exists('bot_h_show_result_at')) {
    function bot_h_show_result_at(array $ctx, int $index): void
    {
        $d = bot_ctx_data($ctx);
        $ids = $d['results'] ?? [];
        $count = count($ids);
        if ($count === 0) {
            bot_h_search_run($ctx, 1);
            return;
        }

        $page = (int) ($d['rpage'] ?? 1);
        $pages = (int) ($d['rpages'] ?? 1);

        if ($index < 0) {
            if ($page > 1) {
                bot_h_search_run($ctx, $page - 1);
                // در صفحه قبل، آخرین آیتم نمایش داده شود
                $d2 = bot_ctx_data($ctx);
                bot_h_show_result_at_index($ctx, count($d2['results'] ?? []) - 1);
                return;
            }
            $index = 0;
        }
        if ($index >= $count) {
            if ($page < $pages) {
                bot_h_search_run($ctx, $page + 1);
                return;
            }
            $index = $count - 1;
        }

        bot_h_show_result_at_index($ctx, $index);
    }
}

if (!function_exists('bot_h_show_result_at_index')) {
    function bot_h_show_result_at_index(array $ctx, int $index): void
    {
        $d = bot_ctx_data($ctx);
        $ids = $d['results'] ?? [];
        if (!isset($ids[$index])) {
            $index = max(0, count($ids) - 1);
        }
        $id = (int) ($ids[$index] ?? 0);
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['rindex' => $index]);

        $listing = bot_listing_get($id, true);
        if (!$listing) {
            // آگهی حذف شده — به نتیجه بعدی برو
            if ($index + 1 < count($ids)) {
                bot_h_show_result_at_index($ctx, $index + 1);
            } else {
                $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'این آگهی دیگر در دسترس نیست.', bot_kb([[bot_btn('🔧 فیلترها', 'srch')]]));
            }
            return;
        }

        $caption = bot_listing_caption($listing, true);
        $kb = bot_result_keyboard($ctx, $id, $index);
        $images = bot_listing_images($id);

        if ($images) {
            $ctx['messenger']->sendPhoto(bot_ctx_chat($ctx), (string) $images[0]['filename'], $caption, $kb);
        } else {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $caption, $kb);
        }
    }
}

if (!function_exists('bot_h_result_callback')) {
    function bot_h_result_callback(array $ctx, string $a1, int $arg2): void
    {
        switch ($a1) {
            case 'nav':
                bot_h_show_result_at($ctx, $arg2);
                return;
            case 'noop':
                return;
            case 'save':
                if (!bot_require_login($ctx)) {
                    return;
                }
                $isSaved = bot_saved_toggle((int) $ctx['user']['id'], $arg2);
                $d = bot_ctx_data($ctx);
                $index = (int) ($d['rindex'] ?? 0);
                $kb = bot_result_keyboard($ctx, $arg2, $index);
                if (!empty($ctx['callback_message_id'])) {
                    $ctx['messenger']->editMessageReplyMarkup(bot_ctx_chat($ctx), (int) $ctx['callback_message_id'], $kb);
                }
                bot_answer_callback($ctx, $isSaved ? '⭐ ذخیره شد' : '💔 حذف شد');
                return;
            case 'rel':
                bot_h_listing_related($ctx, $arg2);
                return;
        }
    }
}

if (!function_exists('bot_h_show_listing')) {
    function bot_h_show_listing(array $ctx, int $id, bool $fromSearch = false): void
    {
        $listing = bot_listing_get($id, true);
        if (!$listing) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'آگهی موردنظر یافت نشد یا حذف شده است.', bot_kb([[bot_btn('🔙 منو', 'menu')]]));
            return;
        }

        $d = bot_ctx_data($ctx);
        $ids = $d['results'] ?? [];
        $index = array_search($id, array_map('intval', $ids), true);
        if ($index === false) {
            bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), [
                'results' => [$id], 'rpage' => 1, 'rpages' => 1, 'rtotal' => 1, 'rindex' => 0,
            ]);
            $index = 0;
        }

        $caption = bot_listing_caption($listing, true);
        $kb = bot_result_keyboard($ctx, $id, (int) $index);
        $images = bot_listing_images($id);
        if ($images) {
            $ctx['messenger']->sendPhoto(bot_ctx_chat($ctx), (string) $images[0]['filename'], $caption, $kb);
        } else {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $caption, $kb);
        }
    }
}

if (!function_exists('bot_h_listing_related')) {
    function bot_h_listing_related(array $ctx, int $id): void
    {
        $listing = bot_listing_get($id, true);
        if (!$listing) {
            return;
        }
        $rows = bot_listing_related($id, (int) $listing['category_id'], $listing['city'] ?? null, 8);
        if (!$rows) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'آگهی مرتبطی پیدا نشد.', bot_kb([[bot_btn('🔙 بازگشت', 'lst:' . $id)]]));
            return;
        }
        $kbRows = [];
        foreach ($rows as $r) {
            $price = ((string) ($r['listing_mode'] ?? 'swap') === 'sell' || (string) ($r['listing_mode'] ?? '') === 'both')
                ? bot_money($r['sell_price'] ?? 0)
                : ('ارزش ' . bot_money($r['estimated_value'] ?? 0));
            $kbRows[] = [bot_btn(bot_short((string) $r['title'], 34) . ' | ' . $price, 'lst:' . (int) $r['id'])];
        }
        $kbRows[] = [bot_btn('🔙 بازگشت به آگهی', 'lst:' . $id)];
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '🔎 <b>آگهی‌های مرتبط</b>', bot_kb($kbRows));
    }
}

/* ─────────────────────────── ناوبری دسته‌بندی (مشترک) ─────────────────────────── */

if (!function_exists('bot_category_open_ctx')) {
    /** باز کردن لیست دسته‌ها با تعیین زمینه (search|wizard|want). */
    function bot_category_open_ctx(array $ctx, int $parentId, string $context): void
    {
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['cat_ctx' => $context, 'cat_parent' => $parentId]);
        bot_category_render($ctx, $parentId, $context);
    }
}

if (!function_exists('bot_h_category_open')) {
    function bot_h_category_open(array $ctx, int $id): void
    {
        $d = bot_ctx_data($ctx);
        $context = (string) ($d['cat_ctx'] ?? 'search');
        if ($id <= 0) {
            bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['cat_parent' => 0]);
            bot_category_render($ctx, 0, $context);
            return;
        }
        $cat = bot_category_get($id);
        if (!$cat) {
            bot_category_render($ctx, 0, $context);
            return;
        }
        $children = bot_category_children($id);
        if (empty($children)) {
            bot_h_category_select($ctx, $id);
            return;
        }
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['cat_parent' => $id]);
        bot_category_render($ctx, $id, $context);
    }
}

if (!function_exists('bot_h_category_up')) {
    function bot_h_category_up(array $ctx): void
    {
        $d = bot_ctx_data($ctx);
        $context = (string) ($d['cat_ctx'] ?? 'search');
        $parent = (int) ($d['cat_parent'] ?? 0);
        if ($parent <= 0) {
            bot_category_render($ctx, 0, $context);
            return;
        }
        $row = bot_category_get($parent);
        $grand = (int) ($row['parent_id'] ?? 0);
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['cat_parent' => $grand]);
        bot_category_render($ctx, $grand, $context);
    }
}

if (!function_exists('bot_category_render')) {
    function bot_category_render(array $ctx, int $parentId, string $context): void
    {
        $cats = $parentId <= 0 ? bot_category_roots() : bot_category_children($parentId);
        $title = $parentId <= 0 ? '🗂 یک دسته‌بندی انتخاب کنید:' : '🗂 زیردسته را انتخاب کنید:';

        if (empty($cats)) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'دسته‌ای یافت نشد.', bot_kb([[bot_btn('🔙 بازگشت', 'catup')]]));
            return;
        }

        $rows = [];
        $pair = [];
        foreach ($cats as $c) {
            $pair[] = bot_btn(bot_short((string) $c['name'], 24), 'cat:' . (int) $c['id']);
            if (count($pair) === 2) {
                $rows[] = $pair;
                $pair = [];
            }
        }
        if ($pair) {
            $rows[] = $pair;
        }

        $extra = [];
        if ($parentId > 0) {
            $parent = bot_category_get($parentId);
            if ($parent) {
                $extra[] = bot_btn('✅ انتخاب «' . bot_short((string) $parent['name'], 22) . '»', 'catsel:' . $parentId);
            }
        }
        if ($extra) {
            array_unshift($rows, $extra);
        }

        $backRow = [];
        if ($parentId > 0) {
            $backRow[] = bot_btn('⬆️ دسته بالاتر', 'catup');
        }
        $backRow[] = bot_btn('🔙 انصراف', $context === 'search' ? 'srch' : 'create');
        $rows[] = $backRow;

        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $title, bot_kb($rows));
    }
}

if (!function_exists('bot_h_category_select')) {
    function bot_h_category_select(array $ctx, int $id): void
    {
        $cat = bot_category_get($id);
        if (!$cat) {
            bot_h_show_menu($ctx);
            return;
        }
        $d = bot_ctx_data($ctx);
        $context = (string) ($d['cat_ctx'] ?? 'search');

        if ($context === 'wizard') {
            bot_h_create_set_category($ctx, $cat);
            return;
        }
        if ($context === 'want') {
            bot_h_create_set_want_category($ctx, $cat);
            return;
        }

        // پیش‌فرض: فیلتر جستجو
        $sf = bot_sf($ctx);
        $sf['cat_id'] = (int) $cat['id'];
        $sf['cat_name'] = (string) $cat['name'];
        bot_sf_save($ctx, $sf);
        bot_state_patch(bot_ctx_platform($ctx), bot_ctx_chat($ctx), ['cat_ctx' => null]);
        bot_h_search_screen($ctx);
    }
}

/* ─────────────────────────── درخواست معاوضه ─────────────────────────── */

if (!function_exists('bot_h_offer_callback')) {
    function bot_h_offer_callback(array $ctx, string $a1, int $arg2): void
    {
        $parts = explode(':', (string) $ctx['callback_data']);
        if (!bot_require_login($ctx)) {
            return;
        }
        $listingId = (int) ($parts[2] ?? 0);

        switch ($a1) {
            case 'start':
                bot_h_offer_start($ctx, $listingId);
                return;
            case 'pick':
                $myId = (int) ($parts[3] ?? 0);
                bot_h_offer_ask_message($ctx, $listingId, $myId);
                return;
            case 'skip':
                bot_h_offer_ask_message($ctx, $listingId, 0);
                return;
        }
    }
}

if (!function_exists('bot_h_offer_start')) {
    function bot_h_offer_start(array $ctx, int $listingId): void
    {
        $listing = bot_listing_get($listingId, true);
        if (!$listing) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'آگهی یافت نشد.');
            return;
        }
        if ((int) $listing['user_id'] === (int) $ctx['user']['id']) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), 'این آگهی متعلق به خودتان است.');
            return;
        }

        $mine = bot_listings_mine((int) $ctx['user']['id'], 8, 0);
        $rows = [];
        foreach ($mine as $m) {
            if ((string) $m['status'] !== 'active') {
                continue;
            }
            $rows[] = [bot_btn('🔁 ' . bot_short((string) $m['title'], 36), 'offer:pick:' . $listingId . ':' . (int) $m['id'])];
        }
        $rows[] = [bot_btn('⏭ بدون پیشنهاد کالا', 'offer:skip:' . $listingId)];
        $rows[] = [bot_btn('🔙 بازگشت به آگهی', 'lst:' . $listingId)];

        $text = "🤝 <b>درخواست معاوضه</b>\n\n";
        $text .= "روی آگهی: <b>" . bot_esc(bot_short((string) $listing['title'], 60)) . "</b>\n\n";
        $text .= $mine ? "یکی از آگهی‌های خود را پیشنهاد دهید یا بدون کالا ادامه دهید:" : "آگهی فعالی برای پیشنهاد ندارید. بدون کالا ادامه دهید:";
        $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), $text, bot_kb($rows));
    }
}

if (!function_exists('bot_h_offer_ask_message')) {
    function bot_h_offer_ask_message(array $ctx, int $listingId, int $offerListingId): void
    {
        bot_state_set(bot_ctx_platform($ctx), bot_ctx_chat($ctx), 'offer_msg', [
            'listing_id'  => $listingId,
            'offer_item'  => $offerListingId,
        ]);
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "✍️ پیام خود را برای صاحب آگهی بنویسید (یا دکمه ارسال بدون پیام را بزنید):",
            bot_kb([
                [bot_btn('📤 ارسال بدون پیام', 'offer:skip:' . $listingId)],
                [bot_btn('🔙 انصراف', 'lst:' . $listingId)],
            ])
        );
    }
}

if (!function_exists('bot_h_offer_message_text')) {
    function bot_h_offer_message_text(array $ctx, string $text): void
    {
        $d = bot_ctx_data($ctx);
        $listingId = (int) ($d['listing_id'] ?? 0);
        $offerItem = (int) ($d['offer_item'] ?? 0);
        if ($listingId <= 0) {
            bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
            bot_h_show_menu($ctx);
            return;
        }
        $msg = trim($text);
        if (mb_strlen($msg) < 5) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ پیام خیلی کوتاه است. کمی توضیح دهید.');
            return;
        }
        bot_offer_finalize($ctx, $listingId, $offerItem, $msg);
    }
}

if (!function_exists('bot_offer_finalize')) {
    function bot_offer_finalize(array $ctx, int $listingId, int $offerItem, string $message): void
    {
        $res = bot_offer_create($listingId, (int) $ctx['user']['id'], $offerItem, $message);
        bot_state_clear(bot_ctx_platform($ctx), bot_ctx_chat($ctx));
        if (!$res['ok']) {
            $ctx['messenger']->sendMessage(bot_ctx_chat($ctx), '❌ ' . bot_esc($res['error'] ?? 'ثبت درخواست ناموفق بود.'), bot_kb([[bot_btn('🔙 آگهی', 'lst:' . $listingId)]]));
            return;
        }
        $ctx['messenger']->sendMessage(
            bot_ctx_chat($ctx),
            "✅ درخواست معاوضه شما ثبت شد.\nصاحب آگهی اعلان دریافت می‌کند و می‌تواند پاسخ دهد.",
            bot_kb([[bot_btn('🔙 بازگشت به آگهی', 'lst:' . $listingId)], [bot_btn('🏠 منو', 'menu')]])
        );
    }
}
