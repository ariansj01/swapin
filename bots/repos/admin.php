<?php
/**
 * repos/admin.php — لایه داده و عملیات پنل مدیریت ربات (آگهی، کاربر، آمار، تخلف، تبلیغ، پیام).
 * تمام عملیات با جداول موجود سایت کار می‌کند و تغییری در ساختار آن‌ها ایجاد نمی‌کند.
 */

/* ─────────────────────────── آگهی‌ها ─────────────────────────── */

if (!function_exists('bot_admin_listings')) {
    /**
     * جستجو/مرور آگهی‌ها برای مدیر.
     *
     * @param array $f review_status, status, q, city, user_id
     * @return array{rows:array,total:int,page:int,pages:int}
     */
    function bot_admin_listings(array $f, int $page = 1, int $perPage = 8): array
    {
        $where = [];
        $params = [];

        if (!empty($f['review_status'])) {
            $where[] = 'l.review_status = ?';
            $params[] = (string) $f['review_status'];
        }
        if (!empty($f['status'])) {
            $where[] = 'l.status = ?';
            $params[] = (string) $f['status'];
        } else {
            $where[] = "l.status <> 'deleted'";
        }
        if (!empty($f['user_id'])) {
            $where[] = 'l.user_id = ?';
            $params[] = (int) $f['user_id'];
        }
        if (!empty($f['city'])) {
            $where[] = 'l.city = ?';
            $params[] = (string) $f['city'];
        }
        if (!empty($f['q'])) {
            $q = trim((string) $f['q']);
            $where[] = '(l.title LIKE ? OR l.description LIKE ? OR l.id = ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
            $params[] = (int) preg_replace('/\D+/', '', normalize_digits($q));
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) (DB::fetch("SELECT COUNT(*) AS c FROM listings l WHERE $whereSql", $params)['c'] ?? 0);
        $pg = paginate($total, $perPage, $page);

        $order = (!empty($f['review_status']) && $f['review_status'] === 'pending')
            ? 'l.created_at ASC'
            : 'l.created_at DESC';

        $rows = DB::fetchAll(
            "SELECT l.id, l.user_id, l.title, l.status, l.review_status, l.listing_mode,
                    l.estimated_value, l.sell_price, l.city, l.views, l.created_at,
                    u.name AS seller_name,
                    (SELECT filename FROM listing_images WHERE listing_id = l.id ORDER BY is_primary DESC, sort_order ASC LIMIT 1) AS thumb
               FROM listings l
               LEFT JOIN users u ON u.id = l.user_id
              WHERE $whereSql
              ORDER BY $order
              LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $pg['offset']])
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $pg['page'], 'pages' => $pg['pages']];
    }
}

if (!function_exists('bot_admin_listing_get')) {
    function bot_admin_listing_get(int $id): ?array
    {
        return DB::fetch(
            "SELECT l.*, u.name AS seller_name, u.phone AS seller_phone,
                    c.name AS cat_name
               FROM listings l
               LEFT JOIN users u ON u.id = l.user_id
               LEFT JOIN categories c ON c.id = l.category_id
              WHERE l.id = ?
              LIMIT 1",
            [$id]
        );
    }
}

if (!function_exists('bot_admin_pending_count')) {
    function bot_admin_pending_count(): int
    {
        try {
            return (int) (DB::fetch(
                "SELECT COUNT(*) AS c FROM listings WHERE review_status = 'pending' AND status <> 'deleted'"
            )['c'] ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }
}

if (!function_exists('bot_admin_approve_listing')) {
    /** تأیید آگهی + اعلان به صاحب آگهی. */
    function bot_admin_approve_listing(int $id, string $note = ''): bool
    {
        $listing = DB::fetch('SELECT id, user_id, title FROM listings WHERE id = ? LIMIT 1', [$id]);
        if (!$listing) {
            return false;
        }
        try {
            if (function_exists('admin_approve_listing')) {
                admin_approve_listing($id, $note);
            } else {
                DB::update('listings', [
                    'review_status' => 'approved',
                    'review_note'   => $note !== '' ? $note : null,
                    'updated_at'    => date('Y-m-d H:i:s'),
                ], 'id = ?', [$id]);
            }
        } catch (Throwable $e) {
            bot_error('admin_approve_failed', ['id' => $id, 'msg' => $e->getMessage()]);
            return false;
        }
        bot_admin_notify(
            (int) $listing['user_id'],
            'listing_approved',
            'آگهی شما تأیید شد',
            'آگهی «' . bot_short((string) $listing['title'], 60) . '» تأیید و منتشر شد.',
            listing_url($id, (string) $listing['title'])
        );
        return true;
    }
}

if (!function_exists('bot_admin_reject_listing')) {
    /** رد آگهی با ذکر دلیل + اعلان به صاحب آگهی. */
    function bot_admin_reject_listing(int $id, string $note): bool
    {
        $listing = DB::fetch('SELECT id, user_id, title FROM listings WHERE id = ? LIMIT 1', [$id]);
        if (!$listing) {
            return false;
        }
        try {
            if (function_exists('admin_reject_listing')) {
                admin_reject_listing($id, $note);
            } else {
                DB::update('listings', [
                    'review_status' => 'rejected',
                    'review_note'   => $note,
                    'updated_at'    => date('Y-m-d H:i:s'),
                ], 'id = ?', [$id]);
            }
        } catch (Throwable $e) {
            bot_error('admin_reject_failed', ['id' => $id, 'msg' => $e->getMessage()]);
            return false;
        }
        bot_admin_notify(
            (int) $listing['user_id'],
            'listing_rejected',
            'آگهی شما رد شد',
            'آگهی «' . bot_short((string) $listing['title'], 60) . "» رد شد.\nدلیل: " . bot_short($note, 160),
            listing_url($id, (string) $listing['title'])
        );
        return true;
    }
}

if (!function_exists('bot_admin_delete_listing')) {
    function bot_admin_delete_listing(int $id): bool
    {
        try {
            if (function_exists('admin_delete_listing')) {
                admin_delete_listing($id);
            } else {
                $set = ['status' => 'deleted', 'updated_at' => date('Y-m-d H:i:s')];
                if (db_has_column('listings', 'deleted_at')) {
                    $set['deleted_at'] = date('Y-m-d H:i:s');
                }
                DB::update('listings', $set, 'id = ?', [$id]);
            }
            return true;
        } catch (Throwable $e) {
            bot_error('admin_delete_listing_failed', ['id' => $id, 'msg' => $e->getMessage()]);
            return false;
        }
    }
}

/* ─────────────────────────── کاربران ─────────────────────────── */

if (!function_exists('bot_admin_users')) {
    /**
     * جستجو/مرور کاربران سایت.
     *
     * @param array $f q, active (1|0|null), role
     * @return array{rows:array,total:int,page:int,pages:int}
     */
    function bot_admin_users(array $f, int $page = 1, int $perPage = 8): array
    {
        $where = [];
        $params = [];

        if (!empty($f['q'])) {
            $q = trim((string) $f['q']);
            $where[] = '(u.name LIKE ? OR u.phone LIKE ? OR u.email LIKE ? OR u.id = ?)';
            $digits = '+' . ltrim(preg_replace('/\D+/', '', normalize_digits($q)) ?? '', '+');
            $params[] = '%' . $q . '%';
            $params[] = '%' . $digits . '%';
            $params[] = '%' . $q . '%';
            $params[] = (int) preg_replace('/\D+/', '', normalize_digits($q));
        }
        if (isset($f['active']) && $f['active'] !== null && $f['active'] !== '') {
            $where[] = 'u.is_active = ?';
            $params[] = (int) $f['active'];
        }
        if (!empty($f['role'])) {
            $where[] = 'u.role = ?';
            $params[] = (string) $f['role'];
        }

        $whereSql = $where ? implode(' AND ', $where) : '1=1';
        $total = (int) (DB::fetch("SELECT COUNT(*) AS c FROM users u WHERE $whereSql", $params)['c'] ?? 0);
        $pg = paginate($total, $perPage, $page);

        $rows = DB::fetchAll(
            "SELECT u.id, u.name, u.phone, u.email, u.city, u.role, u.is_active, u.kyc_status,
                    u.created_at, u.last_seen,
                    (SELECT COUNT(*) FROM listings l WHERE l.user_id = u.id AND l.status <> 'deleted') AS listings_count
               FROM users u
              WHERE $whereSql
              ORDER BY u.id DESC
              LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $pg['offset']])
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $pg['page'], 'pages' => $pg['pages']];
    }
}

if (!function_exists('bot_admin_user_get')) {
    function bot_admin_user_get(int $id): ?array
    {
        return DB::fetch('SELECT * FROM users WHERE id = ? LIMIT 1', [$id]);
    }
}

if (!function_exists('bot_admin_user_stats')) {
    function bot_admin_user_stats(int $userId): array
    {
        $count = fn(string $sql) => (int) (DB::fetch($sql, [$userId])['c'] ?? 0);
        return [
            'listings' => $count("SELECT COUNT(*) AS c FROM listings WHERE user_id = ? AND status <> 'deleted'"),
            'active'   => $count("SELECT COUNT(*) AS c FROM listings WHERE user_id = ? AND status = 'active' AND review_status = 'approved'"),
            'offers'   => $count('SELECT COUNT(*) AS c FROM trade_offers WHERE from_user_id = ?'),
            'received' => count(DB::fetchAll('SELECT o.id FROM trade_offers o JOIN listings l ON l.id = o.listing_id WHERE l.user_id = ? LIMIT 200', [$userId])),
        ];
    }
}

if (!function_exists('bot_admin_user_set_active')) {
    function bot_admin_user_set_active(int $userId, bool $active): bool
    {
        $user = DB::fetch('SELECT id, role, name, phone FROM users WHERE id = ? LIMIT 1', [$userId]);
        if (!$user || ($user['role'] ?? 'user') === 'admin') {
            return false;
        }
        DB::update('users', ['is_active' => $active ? 1 : 0], 'id = ?', [$userId]);
        bot_admin_notify(
            $userId,
            'account',
            $active ? 'حساب شما فعال شد' : 'حساب شما غیرفعال شد',
            $active
                ? 'دسترسی حساب شما به سواَپین از سر گرفته شد.'
                : 'حساب شما توسط مدیر غیرفعال شد. برای پیگیری با پشتیبانی تماس بگیرید.',
            null
        );
        return true;
    }
}

/* ─────────────────────────── آمار ─────────────────────────── */

if (!function_exists('bot_admin_stats')) {
    function bot_admin_stats(): array
    {
        $one = function (string $sql, array $p = []) {
            try {
                return (int) (DB::fetch($sql, $p)['c'] ?? 0);
            } catch (Throwable) {
                return 0;
            }
        };

        $stats = [
            'users_total'      => $one('SELECT COUNT(*) AS c FROM users'),
            'users_active'     => $one('SELECT COUNT(*) AS c FROM users WHERE is_active = 1'),
            'users_today'      => $one('SELECT COUNT(*) AS c FROM users WHERE DATE(created_at) = CURDATE()'),
            'listings_total'   => $one("SELECT COUNT(*) AS c FROM listings WHERE status <> 'deleted'"),
            'listings_active'  => $one("SELECT COUNT(*) AS c FROM listings WHERE status = 'active' AND review_status = 'approved'"),
            'listings_pending' => $one("SELECT COUNT(*) AS c FROM listings WHERE review_status = 'pending' AND status <> 'deleted'"),
            'listings_today'   => $one("SELECT COUNT(*) AS c FROM listings WHERE DATE(created_at) = CURDATE()"),
            'offers_total'     => $one('SELECT COUNT(*) AS c FROM trade_offers'),
            'offers_pending'   => $one("SELECT COUNT(*) AS c FROM trade_offers WHERE status = 'pending'"),
            'offers_accepted'  => $one("SELECT COUNT(*) AS c FROM trade_offers WHERE status = 'accepted'"),
        ];

        $stats['disputes_open'] = 0;
        try {
            if (db_has_table('disputes')) {
                $stats['disputes_open'] = $one("SELECT COUNT(*) AS c FROM disputes WHERE status IN ('open','reviewing')");
            }
        } catch (Throwable) {
        }

        $stats['tickets_open'] = 0;
        $stats['errors_new'] = 0;
        try {
            if (db_has_table('support_tickets')) {
                $stats['tickets_open'] = $one("SELECT COUNT(*) AS c FROM support_tickets WHERE status = 'open'");
            }
            if (db_has_table('error_reports')) {
                $stats['errors_new'] = $one("SELECT COUNT(*) AS c FROM error_reports WHERE status = 'new'");
            }
        } catch (Throwable) {
        }

        return $stats;
    }
}

/* ─────────────────────────── گزارش تخلف (disputes) ─────────────────────────── */

if (!function_exists('bot_admin_disputes')) {
    /**
     * @param string $status open|reviewing|resolved|all
     */
    function bot_admin_disputes(string $status, int $page = 1, int $perPage = 8): array
    {
        if (!db_has_table('disputes')) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }
        $where = '1=1';
        $params = [];
        if ($status === 'open') {
            $where .= " AND d.status IN ('open','reviewing')";
        } elseif (in_array($status, ['resolved_a', 'resolved_b', 'dismissed', 'reviewing'], true)) {
            $where .= ' AND d.status = ?';
            $params[] = $status;
        } elseif ($status === 'resolved') {
            $where .= " AND d.status IN ('resolved_a','resolved_b','dismissed')";
        }

        $total = (int) (DB::fetch("SELECT COUNT(*) AS c FROM disputes d WHERE $where", $params)['c'] ?? 0);
        $pg = paginate($total, $perPage, $page);

        $rows = DB::fetchAll(
            "SELECT d.id, d.status, d.reason, d.created_at, d.trade_id,
                    fu.name AS filed_by_name, au.name AS against_name
               FROM disputes d
               LEFT JOIN users fu ON fu.id = d.filed_by
               LEFT JOIN users au ON au.id = d.against
              WHERE $where
              ORDER BY d.created_at DESC
              LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $pg['offset']])
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $pg['page'], 'pages' => $pg['pages']];
    }
}

if (!function_exists('bot_admin_dispute_get')) {
    function bot_admin_dispute_get(int $id): ?array
    {
        if (!db_has_table('disputes')) {
            return null;
        }
        return DB::fetch('SELECT * FROM disputes WHERE id = ? LIMIT 1', [$id]);
    }
}

if (!function_exists('bot_admin_dispute_resolve')) {
    function bot_admin_dispute_resolve(int $id, string $status, string $note = ''): bool
    {
        if (!in_array($status, ['resolved_a', 'resolved_b', 'dismissed', 'reviewing'], true)) {
            return false;
        }
        $dispute = bot_admin_dispute_get($id);
        if (!$dispute) {
            return false;
        }
        try {
            if (function_exists('admin_resolve_dispute')) {
                admin_resolve_dispute($id, $status, $note);
            } else {
                DB::update('disputes', [
                    'status'      => $status,
                    'admin_note'  => $note !== '' ? $note : null,
                    'resolved_at' => in_array($status, ['resolved_a', 'resolved_b', 'dismissed'], true) ? date('Y-m-d H:i:s') : null,
                ], 'id = ?', [$id]);
            }
        } catch (Throwable $e) {
            bot_error('admin_dispute_resolve_failed', ['id' => $id, 'msg' => $e->getMessage()]);
            return false;
        }

        $label = match ($status) {
            'resolved_a' => 'به نفع شاکی حل شد',
            'resolved_b' => 'به نفع طرف مقابل حل شد',
            'dismissed'  => 'رد شد',
            default      => 'در حال بررسی',
        };
        foreach ([(int) $dispute['filed_by'], (int) $dispute['against']] as $uid) {
            bot_admin_notify($uid, 'dispute', 'به‌روزرسانی گزارش تخلف', "وضعیت گزارش #{$id}: {$label}", APP_URL . '/disputes');
        }
        return true;
    }
}

/* ─────────────────────────── تبلیغات (بنر) ─────────────────────────── */

if (!function_exists('bot_admin_banners')) {
    function bot_admin_banners(int $page = 1, int $perPage = 8): array
    {
        if (!db_has_table('banners')) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }
        $total = (int) (DB::fetch('SELECT COUNT(*) AS c FROM banners')['c'] ?? 0);
        $pg = paginate($total, $perPage, $page);
        $rows = DB::fetchAll(
            'SELECT id, title, subtitle, badge, image, link_url, is_active, sort_order
               FROM banners ORDER BY is_active DESC, sort_order ASC, id DESC
              LIMIT ? OFFSET ?',
            [$perPage, $pg['offset']]
        );
        return ['rows' => $rows, 'total' => $total, 'page' => $pg['page'], 'pages' => $pg['pages']];
    }
}

if (!function_exists('bot_admin_banner_toggle')) {
    function bot_admin_banner_toggle(int $id, bool $active): bool
    {
        if (!db_has_table('banners')) {
            return false;
        }
        $row = DB::fetch('SELECT id FROM banners WHERE id = ? LIMIT 1', [$id]);
        if (!$row) {
            return false;
        }
        DB::update('banners', ['is_active' => $active ? 1 : 0], 'id = ?', [$id]);
        return true;
    }
}

/* ─────────────────────────── انتشار در کانال ─────────────────────────── */

if (!function_exists('bot_admin_publish_listing')) {
    /**
     * انتشار یک آگهی در کانال/گروه.
     *
     * @return array{ok:bool,error?:string}
     */
    function bot_admin_publish_listing(string $platform, $target, int $listingId): array
    {
        $target = is_string($target) ? trim($target) : (string) $target;
        if ($target === '') {
            return ['ok' => false, 'error' => 'مقصد انتشار (کانال یا گروه) مشخص نیست.'];
        }
        $chatId = preg_match('/^-?\d+$/', $target) ? (int) $target : $target;

        $listing = bot_listing_get($listingId, false);
        if (!$listing) {
            return ['ok' => false, 'error' => 'آگهی یافت نشد.'];
        }
        if ((string) ($listing['review_status'] ?? '') !== 'approved' || (string) ($listing['status'] ?? '') !== 'active') {
            return ['ok' => false, 'error' => 'فقط آگهی‌های تأییدشده و فعال قابل انتشار هستند.'];
        }

        $mode = (string) ($listing['listing_mode'] ?? 'swap');
        $lines = [];
        $lines[] = 'آگهی #' . (int) $listing['id'];
        $lines[] = '<b>' . bot_esc((string) $listing['title']) . '</b>';
        $lines[] = '';
        $lines[] = 'وضعیت: ' . bot_admin_status_label($listing['status'] ?? '');
        $lines[] = 'بررسی: ' . bot_admin_review_label($listing['review_status'] ?? '');
        $lines[] = '🗂 دسته: ' . bot_esc((string) ($listing['cat_name'] ?? '—'));
        $lines[] = '🔄 نوع: ' . bot_esc(bot_mode_label($mode));
        if ($mode === 'sell' || $mode === 'both') {
            $lines[] = '💵 قیمت: ' . bot_money($listing['sell_price'] ?? 0);
        }
        $lines[] = '💰 ارزش تقریبی: ' . bot_money($listing['estimated_value'] ?? 0);
        if (!empty($listing['city'])) {
            $lines[] = '📍 ' . bot_esc((string) $listing['city']);
        }
        $lines[] = '👤 فروشنده: ' . bot_esc((string) ($listing['seller_name'] ?? '—'));
        $lines[] = '👁 بازدید: ' . fmt_num((int) ($listing['views'] ?? 0));
        $lines[] = '🔗 <a href="' . listing_url($listingId, (string) $listing['title']) . '">مشاهده در سواَپین</a>';
        $caption = implode("\n", $lines);

        $mq = bot_messenger($platform);
        $images = bot_listing_images($listingId);
        if ($images) {
            $res = $mq->sendPhoto($chatId, (string) $images[0]['filename'], $caption);
        } else {
            $res = $mq->sendMessage($chatId, $caption);
        }
        if (empty($res['ok'])) {
            $detail = '';
            if (is_array($res['body']) && !empty($res['body']['description'])) {
                $detail = ' (' . $res['body']['description'] . ')';
            }
            return ['ok' => false, 'error' => 'ارسال به مقصد ناموفق بود. دسترسی ربات به کانال/گروه را بررسی کنید.' . $detail];
        }
        return ['ok' => true];
    }
}

/* ─────────────────────────── اعلان و پیام ─────────────────────────── */

if (!function_exists('bot_admin_notify')) {
    /** ثبت اعلان در سایت + ارسال مستقیم به چت‌های متصلِ همان کاربر. */
    function bot_admin_notify(int $userId, string $type, string $title, string $body = '', ?string $link = null): void
    {
        bot_notify_user($userId, $type, $title, $body, $link);
        $chats = bot_user_chats_by_site($userId);
        if (!$chats) {
            return;
        }
        $text = '🔔 <b>' . bot_esc($title) . '</b>';
        if ($body !== '') {
            $text .= "\n" . bot_esc($body);
        }
        $kb = $link !== null ? bot_kb([[bot_url_btn('🌐 مشاهده', $link)]]) : null;
        foreach ($chats as $c) {
            if (!empty($c['is_blocked'])) {
                continue;
            }
            try {
                bot_messenger((string) $c['platform'])->sendMessage((int) $c['chat_id'], $text, $kb);
            } catch (Throwable $e) {
                bot_error('admin_notify_direct_failed', ['user_id' => $userId, 'msg' => $e->getMessage()]);
            }
        }
    }
}

if (!function_exists('bot_user_chats_by_site')) {
    /** چت‌های ربات مرتبط با یک کاربر سایت در همه پلتفرم‌ها. */
    function bot_user_chats_by_site(int $userId): array
    {
        try {
            return DB::fetchAll(
                'SELECT platform, chat_id, is_blocked FROM bot_users WHERE user_id = ? ORDER BY id ASC',
                [$userId]
            );
        } catch (Throwable) {
            return [];
        }
    }
}

if (!function_exists('bot_admin_msg_user')) {
    /** ارسال پیام مستقیم مدیر به کاربر (فقط چت‌های متصل). */
    function bot_admin_msg_user(int $userId, string $text): int
    {
        $chats = bot_user_chats_by_site($userId);
        $sent = 0;
        foreach ($chats as $c) {
            if (!empty($c['is_blocked'])) {
                continue;
            }
            try {
                $res = bot_messenger((string) $c['platform'])->sendMessage((int) $c['chat_id'], $text);
                if (!empty($res['ok'])) {
                    $sent++;
                }
            } catch (Throwable $e) {
                bot_error('admin_msg_user_failed', ['user_id' => $userId, 'msg' => $e->getMessage()]);
            }
        }
        return $sent;
    }
}

if (!function_exists('bot_admin_broadcast_targets')) {
    /**
     * گیرندگان پیام همگانی روی یک پلتفرم.
     *
     * @param string $audience all|sellers|city
     */
    function bot_admin_broadcast_targets(string $platform, string $audience = 'all', ?string $city = null): array
    {
        $where = ['b.platform = ?', 'b.is_blocked = 0', 'u.is_active = 1'];
        $params = [$platform];

        if ($audience === 'sellers') {
            $where[] = "EXISTS (SELECT 1 FROM listings l WHERE l.user_id = u.id AND l.status = 'active' AND l.review_status = 'approved')";
        } elseif ($audience === 'city' && $city !== null && $city !== '') {
            $where[] = 'u.city = ?';
            $params[] = $city;
        }

        try {
            return DB::fetchAll(
                'SELECT b.platform, b.chat_id, b.user_id
                   FROM bot_users b
                   JOIN users u ON u.id = b.user_id
                  WHERE ' . implode(' AND ', $where) . '
                  ORDER BY b.id ASC',
                $params
            );
        } catch (Throwable) {
            return [];
        }
    }
}

if (!function_exists('bot_admin_broadcast')) {
    /**
     * ارسال پیام همگانی روی همه پلتفرم‌های فعال.
     *
     * @param array{photo?:string,link?:string} $opts
     * @return array{sent:int,failed:int,total:int}
     */
    function bot_admin_broadcast(string $text, string $audience = 'all', ?string $city = null, array $opts = []): array
    {
        $sent = 0;
        $failed = 0;
        $total = 0;
        $photo = (string) ($opts['photo'] ?? '');
        $link = (string) ($opts['link'] ?? '');

        foreach (bot_platforms() as $platform) {
            $targets = bot_admin_broadcast_targets($platform, $audience, $city);
            $mq = bot_messenger($platform);
            foreach ($targets as $t) {
                $total++;
                $chatId = (int) $t['chat_id'];
                $kb = $link !== '' ? bot_kb([[bot_url_btn('🌐 مشاهده', $link)]]) : null;
                $res = $photo !== ''
                    ? $mq->sendPhoto($chatId, $photo, $text, $kb)
                    : $mq->sendMessage($chatId, $text, $kb);
                if (!empty($res['ok'])) {
                    $sent++;
                } else {
                    $failed++;
                }
                usleep(40000); // ~۲۵ پیام در ثانیه برای رعایت محدودیت‌ها
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'total' => $total];
    }
}
