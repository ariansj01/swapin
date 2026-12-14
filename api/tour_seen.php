<?php
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

csrf_verify_or_fail(true);

$user = auth_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'login_required']);
    exit;
}

if (!empty($user['tour_seen_at'])) {
    echo json_encode(['ok' => true, 'already' => true]);
    exit;
}

if (!db_has_column('users', 'tour_seen_at')) {
    // ستون در مهاجرت خودکار فقط در CLI/محیط توسعه ساخته می‌شود؛
    // در پروداکشن ممکن است وجود نداشته باشد، پس اینجا خودترمیم می‌کنیم.
    try {
        DB::query('ALTER TABLE `users` ADD COLUMN `tour_seen_at` DATETIME DEFAULT NULL COMMENT "زمان مشاهده تور معرفی داشبورد" AFTER `updated_at`');
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'column_missing']);
        exit;
    }
}

DB::query('UPDATE users SET tour_seen_at = NOW() WHERE id = ? AND tour_seen_at IS NULL', [(int)$user['id']]);

echo json_encode(['ok' => true]);
