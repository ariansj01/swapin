<?php
/**
 * repos/account.php — حساب کاربری، آگهی‌های ذخیره‌شده، درخواست معاوضه و اعلان‌ها.
 */

/* ─────────────────────────── کاربر سایت ─────────────────────────── */

if (!function_exists('bot_site_user_by_phone')) {
    function bot_site_user_by_phone(string $phoneIntl): ?array
    {
        return DB::fetch('SELECT * FROM users WHERE phone = ? AND is_active = 1 LIMIT 1', [$phoneIntl]);
    }
}

if (!function_exists('bot_site_user_by_id')) {
    function bot_site_user_by_id(int $id): ?array
    {
        return DB::fetch('SELECT * FROM users WHERE id = ? AND is_active = 1 LIMIT 1', [$id]);
    }
}

if (!function_exists('bot_user_display_name')) {
    function bot_user_display_name(array $user): string
    {
        $name = trim((string) ($user['name'] ?? ''));
        return $name !== '' ? $name : 'کاربر سواَپین';
    }
}

/* ─────────────────────────── آگهی‌های ذخیره‌شده ─────────────────────────── */

if (!function_exists('bot_saved_exists')) {
    function bot_saved_exists(int $userId, int $listingId): bool
    {
        return (bool) DB::fetch(
            'SELECT 1 AS x FROM saved_listings WHERE user_id = ? AND listing_id = ? LIMIT 1',
            [$userId, $listingId]
        );
    }
}

if (!function_exists('bot_saved_toggle')) {
    /** افزودن/حذف از ذخیره‌شده‌ها؛ حالت جدید را برمی‌گرداند (true=ذخیره شد). */
    function bot_saved_toggle(int $userId, int $listingId): bool
    {
        if (bot_saved_exists($userId, $listingId)) {
            DB::query('DELETE FROM saved_listings WHERE user_id = ? AND listing_id = ?', [$userId, $listingId]);
            return false;
        }
        DB::insert('saved_listings', ['user_id' => $userId, 'listing_id' => $listingId]);
        return true;
    }
}

if (!function_exists('bot_saved_list')) {
    function bot_saved_list(int $userId, int $limit = 10, int $offset = 0): array
    {
        return DB::fetchAll(
            "SELECT s.listing_id AS id, l.title, l.status, l.review_status, l.estimated_value, l.sell_price,
                    l.listing_mode, l.city, l.created_at,
                    (SELECT filename FROM listing_images WHERE listing_id = l.id ORDER BY is_primary DESC, sort_order ASC LIMIT 1) AS thumb
               FROM saved_listings s
               JOIN listings l ON l.id = s.listing_id
              WHERE s.user_id = ? AND l.status <> 'deleted'
              ORDER BY s.created_at DESC
              LIMIT ? OFFSET ?",
            [$userId, $limit, $offset]
        );
    }
}

if (!function_exists('bot_saved_count')) {
    function bot_saved_count(int $userId): int
    {
        return (int) (DB::fetch('SELECT COUNT(*) AS c FROM saved_listings WHERE user_id = ?', [$userId])['c'] ?? 0);
    }
}

/* ─────────────────────────── درخواست معاوضه ─────────────────────────── */

if (!function_exists('bot_offer_create')) {
    /**
     * ثبت درخواست معاوضه روی یک آگهی و ارسال اعلان به صاحب آگهی.
     *
     * @return array{ok:bool,id?:int,error?:string}
     */
    function bot_offer_create(int $listingId, int $fromUserId, ?int $offerListingId, string $message): array
    {
        $listing = DB::fetch('SELECT id, user_id, title FROM listings WHERE id = ? LIMIT 1', [$listingId]);
        if (!$listing) {
            return ['ok' => false, 'error' => 'آگهی یافت نشد.'];
        }
        if ((int) $listing['user_id'] === $fromUserId) {
            return ['ok' => false, 'error' => 'نمی‌توانید روی آگهی خودتان درخواست بگذارید.'];
        }

        $row = [
            'listing_id'        => $listingId,
            'from_user_id'      => $fromUserId,
            'offer_listing_id'  => $offerListingId ?: null,
            'offer_credit'      => 0,
            'message'           => mb_substr(trim($message), 0, 1000),
            'status'            => 'pending',
        ];
        $row = db_filter_row('trade_offers', $row);

        try {
            $offerId = DB::insert('trade_offers', $row);
        } catch (Throwable $e) {
            bot_error('offer_create_failed', ['msg' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'ثبت درخواست ناموفق بود.'];
        }

        $from = bot_site_user_by_id($fromUserId);
        $fromName = $from ? bot_user_display_name($from) : 'کاربر';
        bot_notify_user(
            (int) $listing['user_id'],
            'trade_offer',
            'درخواست معاوضه جدید',
            $fromName . ' برای آگهی «' . bot_short((string) $listing['title'], 60) . '» درخواست فرستاد.',
            listing_url($listingId, (string) $listing['title'])
        );

        return ['ok' => true, 'id' => $offerId];
    }
}

if (!function_exists('bot_offers_received_count')) {
    function bot_offers_received_count(int $userId): int
    {
        return (int) (DB::fetch(
            "SELECT COUNT(*) AS c FROM trade_offers o
               JOIN listings l ON l.id = o.listing_id
              WHERE l.user_id = ? AND o.status = 'pending'",
            [$userId]
        )['c'] ?? 0);
    }
}

/* ─────────────────────────── اعلان‌ها ─────────────────────────── */

if (!function_exists('bot_notify_user')) {
    function bot_notify_user(int $userId, string $type, string $title, string $body = '', ?string $link = null): void
    {
        try {
            DB::insert('notifications', [
                'user_id' => $userId,
                'type'    => mb_substr($type, 0, 50),
                'title'   => mb_substr($title, 0, 200),
                'body'    => $body,
                'link'    => $link,
                'is_read' => 0,
            ]);
        } catch (Throwable $e) {
            bot_error('notify_user_failed', ['msg' => $e->getMessage()]);
        }
    }
}

if (!function_exists('bot_notifications_list')) {
    function bot_notifications_list(int $userId, int $limit = 8, int $offset = 0): array
    {
        return DB::fetchAll(
            'SELECT id, type, title, body, link, is_read, created_at
               FROM notifications
              WHERE user_id = ?
              ORDER BY created_at DESC
              LIMIT ? OFFSET ?',
            [$userId, $limit, $offset]
        );
    }
}

if (!function_exists('bot_notifications_unread_count')) {
    function bot_notifications_unread_count(int $userId): int
    {
        return (int) (DB::fetch(
            'SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0',
            [$userId]
        )['c'] ?? 0);
    }
}

if (!function_exists('bot_notification_mark_read')) {
    function bot_notification_mark_read(int $userId, int $notificationId): void
    {
        DB::query('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [$notificationId, $userId]);
    }
}

if (!function_exists('bot_notifications_mark_all_read')) {
    function bot_notifications_mark_all_read(int $userId): void
    {
        DB::query('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$userId]);
    }
}

if (!function_exists('bot_notifications_unpushed')) {
    /** اعلان‌های خوانده‌نشده‌ای که هنوز در ربات به کاربر ارسال نشده‌اند. */
    function bot_notifications_unpushed(int $userId, int $limit = 20): array
    {
        return DB::fetchAll(
            'SELECT n.id, n.type, n.title, n.body, n.link, n.created_at
               FROM notifications n
               LEFT JOIN bot_notified bn ON bn.notification_id = n.id AND bn.user_id = n.user_id
              WHERE n.user_id = ? AND n.is_read = 0 AND bn.id IS NULL
              ORDER BY n.created_at ASC
              LIMIT ?',
            [$userId, $limit]
        );
    }
}
