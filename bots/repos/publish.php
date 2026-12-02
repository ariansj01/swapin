<?php
/**
 * repos/publish.php — لایه داده درخواست انتشار آگهی در کانال ربات.
 *
 * کاربر آگهی را در سایت ثبت می‌کند (و توسط سایت تأیید می‌شود)، سپس از ربات
 * برای همان آگهی «درخواست انتشار در کانال» می‌فرستد. پس از تأیید مدیر، ربات
 * آگهی را در کانال منتشر می‌کند.
 */

if (!function_exists('bot_publish_eligible_listings')) {
    /** آگهی‌های تأییدشده و فعال کاربر که مجاز به درخواست انتشار هستند. */
    function bot_publish_eligible_listings(int $userId, int $limit = 50): array
    {
        return DB::fetchAll(
            "SELECT l.id, l.title, l.estimated_value, l.sell_price, l.listing_mode, l.city, l.created_at,
                    (SELECT r.status FROM bot_publish_requests r
                      WHERE r.listing_id = l.id ORDER BY r.id DESC LIMIT 1) AS req_status
               FROM listings l
              WHERE l.user_id = ? AND l.status = 'active' AND l.review_status = 'approved'
              ORDER BY l.created_at DESC
              LIMIT ?",
            [$userId, $limit]
        );
    }
}

if (!function_exists('bot_publish_pending_for_listing')) {
    function bot_publish_pending_for_listing(int $listingId): bool
    {
        return (bool) DB::fetch(
            "SELECT 1 AS x FROM bot_publish_requests WHERE listing_id = ? AND status = 'pending' LIMIT 1",
            [$listingId]
        );
    }
}

if (!function_exists('bot_publish_request_create')) {
    /**
     * ثبت درخواست انتشار برای یک آگهی کاربر.
     *
     * @return array{ok:bool,id?:int,error?:string}
     */
    function bot_publish_request_create(int $userId, string $platform, int $chatId, int $listingId): array
    {
        $listing = DB::fetch(
            'SELECT id, user_id, title, status, review_status FROM listings WHERE id = ? LIMIT 1',
            [$listingId]
        );
        if (!$listing || (int) $listing['user_id'] !== $userId) {
            return ['ok' => false, 'error' => 'آگهی یافت نشد.'];
        }
        if ((string) $listing['status'] !== 'active' || (string) $listing['review_status'] !== 'approved') {
            return ['ok' => false, 'error' => 'فقط آگهی‌های تأییدشده و فعال قابل درخواست انتشار هستند.'];
        }
        if (bot_publish_pending_for_listing($listingId)) {
            return ['ok' => false, 'error' => 'برای این آگهی قبلاً درخواست ثبت شده و در انتظار بررسی است.'];
        }

        try {
            $id = DB::insert('bot_publish_requests', [
                'platform'   => $platform,
                'chat_id'    => $chatId,
                'user_id'    => $userId,
                'listing_id' => $listingId,
                'status'     => 'pending',
            ]);
        } catch (Throwable $e) {
            bot_error('publish_request_create_failed', ['listing_id' => $listingId, 'msg' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'ثبت درخواست ناموفق بود. لطفاً بعداً تلاش کنید.'];
        }
        return ['ok' => true, 'id' => $id];
    }
}

if (!function_exists('bot_publish_request_get')) {
    function bot_publish_request_get(int $id): ?array
    {
        return DB::fetch(
            "SELECT r.*, l.title AS listing_title, l.status AS listing_status, l.review_status AS listing_review
               FROM bot_publish_requests r
               LEFT JOIN listings l ON l.id = r.listing_id
              WHERE r.id = ?
              LIMIT 1",
            [$id]
        );
    }
}

if (!function_exists('bot_publish_request_set')) {
    function bot_publish_request_set(int $id, string $status, string $note = '', ?string $target = null): bool
    {
        $data = ['status' => $status];
        if ($note !== '') {
            $data['review_note'] = mb_substr($note, 0, 255);
        }
        if ($target !== null) {
            $data['target'] = mb_substr($target, 0, 190);
        }
        DB::update('bot_publish_requests', $data, 'id = ?', [$id]);
        return true;
    }
}

if (!function_exists('bot_publish_requests')) {
    /**
     * فهرست درخواست‌های انتشار برای مدیر.
     *
     * @param array $f status (pending|published|rejected|all), user_id, listing_id
     * @return array{rows:array,total:int,page:int,pages:int}
     */
    function bot_publish_requests(array $f, int $page = 1, int $perPage = 8): array
    {
        $where = [];
        $params = [];
        if (!empty($f['status']) && $f['status'] !== 'all') {
            $where[] = 'r.status = ?';
            $params[] = (string) $f['status'];
        }
        if (!empty($f['user_id'])) {
            $where[] = 'r.user_id = ?';
            $params[] = (int) $f['user_id'];
        }
        if (!empty($f['listing_id'])) {
            $where[] = 'r.listing_id = ?';
            $params[] = (int) $f['listing_id'];
        }
        $whereSql = $where ? implode(' AND ', $where) : '1=1';

        $total = (int) (DB::fetch("SELECT COUNT(*) AS c FROM bot_publish_requests r WHERE $whereSql", $params)['c'] ?? 0);
        $pg = paginate($total, $perPage, $page);

        $rows = DB::fetchAll(
            "SELECT r.id, r.platform, r.chat_id, r.user_id, r.listing_id, r.status, r.review_note, r.target, r.created_at,
                    l.title AS listing_title, l.city, l.sell_price, l.estimated_value, l.listing_mode,
                    u.name AS seller_name
               FROM bot_publish_requests r
               LEFT JOIN listings l ON l.id = r.listing_id
               LEFT JOIN users u ON u.id = r.user_id
              WHERE $whereSql
              ORDER BY (r.status = 'pending') DESC, r.id DESC
              LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $pg['offset']])
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $pg['page'], 'pages' => $pg['pages']];
    }
}

if (!function_exists('bot_publish_pending_count')) {
    function bot_publish_pending_count(): int
    {
        try {
            return (int) (DB::fetch("SELECT COUNT(*) AS c FROM bot_publish_requests WHERE status = 'pending'")['c'] ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }
}

if (!function_exists('bot_publish_requests_user')) {
    /** درخواست‌های انتشار یک کاربر (برای مشاهده وضعیت در ربات). */
    function bot_publish_requests_user(int $userId, int $limit = 20): array
    {
        return DB::fetchAll(
            "SELECT r.id, r.status, r.review_note, r.created_at, l.title AS listing_title
               FROM bot_publish_requests r
               LEFT JOIN listings l ON l.id = r.listing_id
              WHERE r.user_id = ?
              ORDER BY r.id DESC
              LIMIT ?",
            [$userId, $limit]
        );
    }
}

/* ─────────────────────────── عملیات مدیر ─────────────────────────── */

if (!function_exists('bot_notify_admins')) {
    /** ارسال پیام به چت‌های متصلِ مدیران یک پلتفرم. */
    function bot_notify_admins(string $platform, string $text, ?array $kb = null): void
    {
        foreach (bot_admin_ids($platform) as $pid) {
            $u = bot_user_get($platform, (int) $pid);
            if (!$u || !empty($u['is_blocked'])) {
                continue;
            }
            try {
                bot_messenger($platform)->sendMessage((int) $u['chat_id'], $text, $kb);
            } catch (Throwable $e) {
                bot_error('notify_admins_failed', ['platform' => $platform, 'msg' => $e->getMessage()]);
            }
        }
    }
}

if (!function_exists('bot_admin_approve_publish_request')) {
    /**
     * تأیید درخواست و انتشار آگهی در کانال پیش‌فرض.
     *
     * @return array{ok:bool,error?:string}
     */
    function bot_admin_approve_publish_request(int $id): array
    {
        $req = bot_publish_request_get($id);
        if (!$req || (string) $req['status'] !== 'pending') {
            return ['ok' => false, 'error' => 'درخواست یافت نشد یا قبلاً بررسی شده است.'];
        }
        $target = bot_publish_channel((string) $req['platform']);
        if ($target === '') {
            return ['ok' => false, 'error' => 'کانال پیش‌فرض تنظیم نشده است.'];
        }
        return bot_admin_publish_request_to($id, $target);
    }
}

if (!function_exists('bot_admin_publish_request_to')) {
    /** انتشار آگهی یک درخواست در مقصد مشخص و به‌روزرسانی وضعیت. */
    function bot_admin_publish_request_to(int $id, string $target): array
    {
        $req = bot_publish_request_get($id);
        if (!$req || (string) $req['status'] !== 'pending') {
            return ['ok' => false, 'error' => 'درخواست یافت نشد یا قبلاً بررسی شده است.'];
        }
        $listingId = (int) $req['listing_id'];
        $res = bot_admin_publish_listing((string) $req['platform'], $target, $listingId);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => $res['error'] ?? 'انتشار ناموفق بود.'];
        }

        bot_publish_request_set($id, 'published', '', $target);
        $title = (string) ($req['listing_title'] ?? '');
        bot_admin_notify(
            (int) $req['user_id'],
            'listing_published',
            'آگهی شما در کانال منتشر شد',
            'آگهی «' . bot_short($title, 60) . '» با تأیید مدیر در کانال منتشر شد.',
            $listingId > 0 ? listing_url($listingId, $title) : null
        );
        return ['ok' => true];
    }
}

if (!function_exists('bot_admin_reject_publish_request')) {
    function bot_admin_reject_publish_request(int $id, string $note): bool
    {
        $req = bot_publish_request_get($id);
        if (!$req || (string) $req['status'] !== 'pending') {
            return false;
        }
        bot_publish_request_set($id, 'rejected', $note);
        $title = (string) ($req['listing_title'] ?? '');
        bot_admin_notify(
            (int) $req['user_id'],
            'listing_publish_rejected',
            'درخواست انتشار رد شد',
            'درخواست انتشار آگهی «' . bot_short($title, 60) . "» رد شد.\nدلیل: " . bot_short($note, 160),
            null
        );
        return true;
    }
}
