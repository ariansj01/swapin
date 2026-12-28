<?php
/**
 * Admin authentication and moderation helpers.
 */

function is_admin_user(?array $user): bool {
    return $user !== null && ($user['role'] ?? 'user') === 'admin';
}

function auth_admin(): ?array {
    $user = auth_user();
    return is_admin_user($user) ? $user : null;
}

function require_admin(): array {
    if (empty($_SESSION['user_id'])) {
        header('Location: ' . APP_URL . '/admin/login.php');
        exit;
    }

    $user = auth_user();
    if (!$user || !is_admin_user($user)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden\n";
        exit;
    }

    return $user;
}

/**
 * Check if the current admin has permission for a specific section.
 * Super admin (ID 1) has all permissions.
 */
function admin_has_permission(string $section, ?array $user = null): bool {
    if ($user === null) {
        $user = auth_user();
    }
    if (!$user || ($user['role'] ?? 'user') !== 'admin') {
        return false;
    }

    // Super admin (ID 1) always has all permissions
    if ((int)$user['id'] === 1) {
        return true;
    }

    $permissions = [];
    if (!empty($user['permissions'])) {
        $permissions = is_array($user['permissions']) 
            ? $user['permissions'] 
            : json_decode($user['permissions'], true);
    }

    if (empty($permissions)) {
        return false;
    }

    return in_array('*', $permissions) || in_array($section, $permissions);
}

/**
 * Enforce permission for a specific section.
 */
function admin_require_permission(string $section): void {
    $user = require_admin();
    if (!admin_has_permission($section, $user)) {
        http_response_code(403);
        include __DIR__ . '/../admin/forbidden.php'; // We'll create this or use a simple message
        exit;
    }
}

function admin_pending_counts(): array {
    $tickets = 0;
    $errors  = 0;
    try {
        $tickets = support_open_ticket_count();
        $errors  = support_new_error_count();
    } catch (Throwable) {}

    $listings = 0;
    $kyc = 0;
    $inspections = 0;
    $disputes = 0;
    $users = 0;

    try {
        $users = (int)(DB::fetch('SELECT COUNT(*) AS c FROM users WHERE is_active = 1')['c'] ?? 0);
    } catch (Throwable) {}

    try {
        if (db_has_column('listings', 'review_status')) {
            $listings = (int)(DB::fetch('SELECT COUNT(*) AS c FROM listings WHERE review_status = "pending" AND status = "active"')['c'] ?? 0);
        }
    } catch (Throwable) {}

    try {
        if (db_has_column('users', 'kyc_status')) {
            $kyc = (int)(DB::fetch('SELECT COUNT(*) AS c FROM users WHERE kyc_status = "pending"')['c'] ?? 0);
        }
    } catch (Throwable) {}

    try {
        if (db_has_table('inspection_requests')) {
            $inspections = (int)(DB::fetch('SELECT COUNT(*) AS c FROM inspection_requests WHERE status IN ("pending","scheduled")')['c'] ?? 0);
        }
    } catch (Throwable) {}

    try {
        if (db_has_table('disputes')) {
            $disputes = (int)(DB::fetch('SELECT COUNT(*) AS c FROM disputes WHERE status IN ("open","reviewing")')['c'] ?? 0);
        }
    } catch (Throwable) {}

    $trades = 0;
    try {
        if (db_has_table('trades')) {
            $trades = (int)(DB::fetch('SELECT COUNT(*) AS c FROM trades WHERE status = "in_progress"')['c'] ?? 0);
        }
    } catch (Throwable) {}

    $storeRequests = 0;
    try {
        $storeRequests = store_request_pending_count();
    } catch (Throwable) {}

    $clubs = 0;
    try {
        if (function_exists('clubs_pending_count')) {
            $clubs = clubs_pending_count();
        }
    } catch (Throwable) {}

    $liveChat = 0;
    try {
        if (db_has_table('live_chats')) {
            $liveChat = live_chat_unread_count();
        }
    } catch (Throwable) {}

    return [
        'listings'       => $listings,
        'kyc'            => $kyc,
        'inspections'    => $inspections,
        'trades'         => $trades,
        'disputes'       => $disputes,
        'tickets'        => $tickets + $errors,
        'live_chat'      => $liveChat,
        'store_requests' => $storeRequests,
        'clubs'          => $clubs,
        'users'          => $users,
    ];
}

function admin_approve_kyc(int $userId, string $note = ''): void {
    kyc_admin_approve($userId, $note);
}

function admin_reject_kyc(int $userId, string $note): void {
    kyc_admin_reject($userId, $note);
}

function admin_approve_listing(int $listingId, string $note = ''): void {
    $set = [
        'review_status' => 'approved',
        'review_note'   => $note ?: null,
        // تأیید باید آگهی را منتشر کند؛ اگر وضعیت فعال نیست (مثلاً با انقضای
        // خودکارِ ۶۰روزه به expired رفته) دوباره فعال می‌شود تا در سایت دیده شود.
        'status'        => 'active',
        'updated_at'    => date('Y-m-d H:i:s'),
    ];
    if (db_has_column('listings', 'status_changed_at')) {
        $set['status_changed_at'] = null;
    }
    DB::update('listings', $set, 'id = ?', [$listingId]);

    // تأیید (یا تأیید مجدد) = انتشار؛ تاریخ انتشار بازنشانی می‌شود تا هم آگهی
    // در بالای لیست‌ها بیاید و هم پنجرهٔ ۶۰روزهٔ انقضای خودکار از نو شمرده شود.
    if (db_has_column('listings', 'published_at')) {
        DB::query('UPDATE listings SET published_at = NOW() WHERE id = ?', [$listingId]);
    }

    if (function_exists('process_saved_search_alerts_for_listing')) {
        process_saved_search_alerts_for_listing($listingId);
    }

    if (function_exists('iso_process_new_listing_matches')) {
        try {
            iso_process_new_listing_matches($listingId);
        } catch (Throwable $e) {
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('iso-match-on-approve-failed', ['listing_id' => $listingId, 'msg' => $e->getMessage()]);
            }
        }
    }

    // انتشار آگهی محتوای عمومی را تغییر می‌دهد؛ کش صفحه پاک می‌شود تا آگهی فوراً
    // در خانه/دسته/صفحهٔ خودش دیده شود (وگرنه تا انقضای TTL پنهان می‌ماند).
    if (function_exists('page_cache_flush')) {
        page_cache_flush();
    }
}

function admin_reject_listing(int $listingId, string $note): void {
    DB::update('listings', [
        'review_status' => 'rejected',
        'review_note'   => $note,
        'updated_at'    => date('Y-m-d H:i:s'),
    ], 'id = ?', [$listingId]);
    if (function_exists('page_cache_flush')) {
        page_cache_flush();
    }
}

function admin_delete_listing(int $listingId): void {
    $set = [
        'status'     => 'deleted',
        'updated_at' => date('Y-m-d H:i:s'),
    ];
    if (db_has_column('listings', 'deleted_at')) {
        $set['deleted_at'] = date('Y-m-d H:i:s');
    }
    DB::update('listings', $set, 'id = ?', [$listingId]);
    if (function_exists('page_cache_flush')) {
        page_cache_flush();
    }
}

function admin_resolve_inspection(int $requestId, string $result, string $report = ''): bool {
    if (!in_array($result, ['passed', 'failed', 'conditional'], true)) return false;

    $req = DB::fetch('SELECT * FROM inspection_requests WHERE id = ?', [$requestId]);
    if (!$req) return false;

    DB::update('inspection_requests', [
        'status'  => 'done',
        'result'  => $result,
        'report'  => $report ?: null,
        'done_at' => date('Y-m-d H:i:s'),
    ], 'id = ?', [$requestId]);

    $inspStatus = match ($result) {
        'passed'       => 'approved',
        'failed'       => 'rejected',
        'conditional'  => 'approved',
        default        => 'none',
    };
    DB::update('listings', [
        'inspection_status' => $inspStatus,
    ], 'id = ?', [(int)$req['listing_id']]);

    return true;
}

function admin_resolve_dispute(int $disputeId, string $status, string $note = ''): bool {
    if (!in_array($status, ['resolved_a', 'resolved_b', 'dismissed', 'reviewing'], true)) return false;

    $dispute = DB::fetch('SELECT * FROM disputes WHERE id = ?', [$disputeId]);
    if (!$dispute) return false;

    DB::update('disputes', [
        'status'      => $status,
        'admin_note'  => $note ?: null,
        'resolved_at' => in_array($status, ['resolved_a', 'resolved_b', 'dismissed'], true)
            ? date('Y-m-d H:i:s') : null,
    ], 'id = ?', [$disputeId]);

    if ($status === 'dismissed') {
        DB::update('trades', ['status' => 'in_progress'], 'id = ?', [(int)$dispute['trade_id']]);
    }

    return true;
}

function admin_toggle_user_active(int $userId, bool $active): void {
    DB::update('users', ['is_active' => $active ? 1 : 0], 'id = ? AND role != "admin"', [$userId]);
    if (!$active && is_file(STORAGE_DIR.'/auth/remember.key')) {
        DB::query('UPDATE remembered_devices SET revoked_at=UNIX_TIMESTAMP() WHERE user_id=? AND revoked_at IS NULL', [$userId]);
    }
}

function admin_ensure_default_admin(): void {
    admin_sync_credentials(false);
}

/** Ensure admin role exists; password set only when explicitly requested (CLI + SWAPIN_ADMIN_PASS). */
function admin_sync_credentials(bool $resetPassword = false): void {
    $email = defined('ADMIN_EMAIL') ? ADMIN_EMAIL : 'admin@kalabkala.com';
    $user  = DB::fetch('SELECT id FROM users WHERE email = ?', [$email]);

    if ($user) {
        $update = ['role' => 'admin', 'is_active' => 1, 'permissions' => json_encode(['*'])];
        if ($resetPassword) {
            $pass = getenv('SWAPIN_ADMIN_PASS') ?: '';
            if ($pass === '') {
                return;
            }
            $update['password_hash'] = password_hash($pass, PASSWORD_BCRYPT);
        }
        DB::update('users', $update, 'id = ?', [(int)$user['id']]);
        return;
    }

    $pass = getenv('SWAPIN_ADMIN_PASS') ?: '';
    if ($pass === '') {
        return;
    }

    DB::insert('users', [
        'name'               => 'مدیر سیستم',
        'email'              => $email,
        'phone'              => '+989000000001',
        'password_hash'      => password_hash($pass, PASSWORD_BCRYPT),
        'role'               => 'admin',
        'credit_balance'     => 0,
        'verification_level' => 3,
        'is_active'          => 1,
        'kyc_status'         => 'approved',
        'seller_type'        => 'personal',
        'subscription_plan'  => 'none',
    ]);
}
