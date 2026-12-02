<?php
/**
 * core/db.php — جداول و توابع داده ربات (کاربران ربات، وضعیت گفتگو، لاگ، اعلان‌های ارسال‌شده).
 * تمام جداول با پیشوند bot_ ساخته می‌شوند و به جداول سایت دست نمی‌زنند.
 */

if (!function_exists('bot_ensure_tables')) {
    function bot_ensure_tables(): void
    {
        try {
            if (!db_has_table('bot_users')) {
                DB::query("
                    CREATE TABLE `bot_users` (
                        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `platform` VARCHAR(16) NOT NULL,
                        `platform_user_id` BIGINT NOT NULL,
                        `chat_id` BIGINT NOT NULL,
                        `username` VARCHAR(64) NULL,
                        `first_name` VARCHAR(120) NULL,
                        `phone` VARCHAR(20) NULL,
                        `user_id` INT UNSIGNED NULL,
                        `is_blocked` TINYINT(1) NOT NULL DEFAULT 0,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        `last_seen` DATETIME NULL,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uq_bot_users_platform` (`platform`, `platform_user_id`),
                        KEY `idx_bot_users_user` (`user_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }

            if (!db_has_table('bot_states')) {
                DB::query("
                    CREATE TABLE `bot_states` (
                        `platform` VARCHAR(16) NOT NULL,
                        `chat_id` BIGINT NOT NULL,
                        `state` VARCHAR(64) NOT NULL DEFAULT 'idle',
                        `data` MEDIUMTEXT NULL,
                        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (`platform`, `chat_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }

            if (!db_has_table('bot_logs')) {
                DB::query("
                    CREATE TABLE `bot_logs` (
                        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `platform` VARCHAR(16) NULL,
                        `kind` VARCHAR(40) NOT NULL,
                        `payload` MEDIUMTEXT NULL,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        KEY `idx_bot_logs_kind` (`kind`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }

            if (!db_has_table('bot_publish_requests')) {
                DB::query("
                    CREATE TABLE `bot_publish_requests` (
                        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `platform` VARCHAR(16) NOT NULL,
                        `chat_id` BIGINT NOT NULL,
                        `user_id` INT UNSIGNED NOT NULL,
                        `listing_id` INT UNSIGNED NOT NULL,
                        `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
                        `review_note` VARCHAR(255) NULL,
                        `target` VARCHAR(190) NULL,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        KEY `idx_bpr_status` (`status`),
                        KEY `idx_bpr_listing` (`listing_id`),
                        KEY `idx_bpr_user` (`user_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }

            if (!db_has_table('bot_notified')) {
                DB::query("
                    CREATE TABLE `bot_notified` (
                        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `user_id` INT UNSIGNED NOT NULL,
                        `notification_id` INT UNSIGNED NOT NULL,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uq_bot_notified` (`user_id`, `notification_id`),
                        KEY `idx_bot_notified_user` (`user_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }
        } catch (Throwable $e) {
            bot_error('bot_ensure_tables_failed', ['msg' => $e->getMessage()]);
        }
    }
}

if (!function_exists('bot_user_get')) {
    function bot_user_get(string $platform, int $platformUserId): ?array
    {
        return DB::fetch(
            'SELECT * FROM bot_users WHERE platform = ? AND platform_user_id = ? LIMIT 1',
            [$platform, $platformUserId]
        );
    }
}

if (!function_exists('bot_user_upsert')) {
    /**
     * ایجاد یا به‌روزرسانی کاربر ربات از اطلاعات پیام‌رسان.
     *
     * @param array $from اطلاعات فرستنده (id, first_name, username, ...)
     */
    function bot_user_upsert(string $platform, array $from, int $chatId): array
    {
        $pid = (int) ($from['id'] ?? 0);
        $row = bot_user_get($platform, $pid);
        $payload = [
            'platform'         => $platform,
            'platform_user_id' => $pid,
            'chat_id'          => $chatId,
            'username'         => isset($from['username']) ? mb_substr((string) $from['username'], 0, 64) : null,
            'first_name'       => isset($from['first_name']) ? mb_substr((string) $from['first_name'], 0, 120) : null,
            'last_seen'        => date('Y-m-d H:i:s'),
        ];
        if ($row) {
            DB::update('bot_users', $payload, 'id = ?', [(int) $row['id']]);
            return bot_user_get($platform, $pid) ?? $row;
        }
        $id = DB::insert('bot_users', $payload);
        return DB::fetch('SELECT * FROM bot_users WHERE id = ?', [$id]) ?? [];
    }
}

if (!function_exists('bot_user_link')) {
    function bot_user_link(string $platform, int $platformUserId, int $userId, string $phone = ''): void
    {
        $data = ['user_id' => $userId];
        if ($phone !== '') {
            $data['phone'] = $phone;
        }
        DB::update('bot_users', $data, 'platform = ? AND platform_user_id = ?', [$platform, $platformUserId]);
    }
}

if (!function_exists('bot_user_unlink')) {
    function bot_user_unlink(string $platform, int $platformUserId): void
    {
        DB::update('bot_users', ['user_id' => null], 'platform = ? AND platform_user_id = ?', [$platform, $platformUserId]);
    }
}

if (!function_exists('bot_user_set_blocked')) {
    function bot_user_set_blocked(string $platform, int $platformUserId, bool $blocked): void
    {
        DB::update('bot_users', ['is_blocked' => $blocked ? 1 : 0], 'platform = ? AND platform_user_id = ?', [$platform, $platformUserId]);
    }
}

if (!function_exists('bot_linked_admin_ids')) {
    /** شناسه‌های پلتفرمی کاربران ربات که به حساب مدیر سایت (role=admin) وصل‌اند. */
    function bot_linked_admin_ids(string $platform): array
    {
        try {
            $rows = DB::fetchAll(
                'SELECT b.platform_user_id
                   FROM bot_users b
                   JOIN users u ON u.id = b.user_id
                  WHERE b.platform = ? AND u.role = "admin" AND u.is_active = 1',
                [$platform]
            );
            return array_map(fn($r) => (int) $r['platform_user_id'], $rows);
        } catch (Throwable) {
            return [];
        }
    }
}

if (!function_exists('bot_notified_once')) {
    /** ثبت و بررسی یکتایی ارسال اعلان؛ true اگر تازه ثبت شد. */
    function bot_notified_once(int $userId, int $notificationId): bool
    {
        try {
            DB::insert('bot_notified', ['user_id' => $userId, 'notification_id' => $notificationId]);
            return true;
        } catch (Throwable) {
            return false; // قبلاً ارسال شده
        }
    }
}

if (!function_exists('bot_users_linked')) {
    /** کاربران رباتِ لینک‌شده به سایت (برای ارسال اعلان و پیام همگانی). */
    function bot_users_linked(string $platform, int $limit = 500, int $offset = 0): array
    {
        return DB::fetchAll(
            'SELECT b.*, u.role AS site_role
               FROM bot_users b
               JOIN users u ON u.id = b.user_id
              WHERE b.platform = ? AND b.is_blocked = 0 AND u.is_active = 1
              ORDER BY b.id ASC
              LIMIT ? OFFSET ?',
            [$platform, $limit, $offset]
        );
    }
}
