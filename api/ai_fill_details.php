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
rate_limit_ip_or_fail('ai_fill_details', 60, 3600, true);

$user = auth_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'login_required']);
    exit;
}

rate_limit_user_or_fail(
    'ai_fill_details',
    (int) $user['id'],
    ai_limit('FILL_DETAILS_USER', 40),
    ai_window('FILL_DETAILS_USER', 3600),
    true
);

$title         = trim(clean($_POST['title'] ?? ''));
$description   = trim(clean($_POST['description'] ?? ''));
$categoryId    = (int)($_POST['category_id'] ?? 0);
$subcategoryId = (int)($_POST['subcategory_id'] ?? 0);

if (mb_strlen($title) < 3 && mb_strlen($description) < 3) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'text_too_short']);
    exit;
}

$title       = mb_substr($title, 0, 200);
$description = mb_substr($description, 0, 1500);

if ($subcategoryId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_subcategory']);
    exit;
}

$subSlug = swaapin_category_slug_by_id($subcategoryId);
$fields  = $subSlug !== '' ? category_detail_fields($subSlug) : [];
if (empty($fields)) {
    // زیردسته فیلد ویژه‌ای ندارد؛ کاری برای هوش مصنوعی نیست.
    echo json_encode(['ok' => true, 'type' => 'no_fields', 'fields' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$cat = $categoryId
    ? DB::fetch('SELECT name, slug FROM categories WHERE id = ?', [$categoryId])
    : null;
$categoryLabel = $cat ? category_label($cat['slug'], $cat['name']) : '';

$subRow = DB::fetch('SELECT name, slug FROM categories WHERE id = ?', [$subcategoryId]);
$subcategoryLabel = $subRow ? category_label($subRow['slug'], $subRow['name']) : '';

$providers = ai_client_providers();
if (empty($providers)) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'ai_not_configured']);
    exit;
}

// Server IP is often blocked (403) by AI providers; build the messages here
// and complete the request from the visitor browser (same as ai_chat/ai_valuate).
echo json_encode([
    'ok'          => true,
    'type'        => 'client_prepare',
    'messages'    => ai_fill_details_build_messages($title, $description, $categoryLabel, $subcategoryLabel, $fields),
    'temperature' => 0.10,
    'max_tokens'  => 700,
    'providers'   => $providers,
], JSON_UNESCAPED_UNICODE);
