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

rate_limit_ip_or_fail('ai_estimate_public', 30, 3600, true);

$title       = clean($_POST['title'] ?? '');
$description = clean($_POST['description'] ?? '');
$condition   = clean($_POST['condition'] ?? 'good');
$categoryId  = (int)($_POST['category_id'] ?? 0);

if (mb_strlen($title) < 3) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'title_too_short', 'msg' => 'نام کالا باید حداقل ۳ کاراکتر باشد.']);
    exit;
}

if (!in_array($condition, ['new', 'like_new', 'good', 'fair', 'poor'], true)) {
    $condition = 'good';
}

$cat = $categoryId
    ? DB::fetch('SELECT name, slug FROM categories WHERE id = ? AND is_active = 1', [$categoryId])
    : null;

$categoryLabel = $cat ? category_label($cat['slug'], $cat['name']) : 'عمومی';
$demandLevel   = ai_demand_level($categoryId);

// تخمین کلاً توسط هوش مصنوعی (در مرورگر کاربر) انجام می‌شود تا خودش با ابزار
// query_market_data داده را مستقیماً از دیتابیس بازار سواَپین (swaapin_market) بخواند.
$listing = [
    'title'           => $title,
    'description'     => $description,
    'condition'       => $condition,
    'category_id'     => $categoryId,
    'category_label'  => $categoryLabel,
    'demand_level'    => $demandLevel,
];

$fallback = ai_sanitize_pricing_for_client(ai_price_listing_fallback($listing));
$estMin = (int)($fallback['range_low'] ?? $fallback['min_value'] ?? 0);
$estMax = (int)($fallback['range_high'] ?? $fallback['max_value'] ?? 0);
$estMid = (int)($fallback['value'] ?? $fallback['estimated_value'] ?? 0);
$note   = trim((string)($fallback['note'] ?? ''));

$geminiMessages = ai_pricing_build_gemini_messages($listing);
$providers      = ai_pricing_client_providers($geminiMessages);

// Request preparation succeeded. The actual client-side AI price is not yet a
// server-verified valuation and must not be reported as a completed estimate.
behavior_track('valuation_requested', ['object_type' => 'listing_draft', 'category_id' => $categoryId]);

echo json_encode([
    'ok'          => true,
    'type'        => 'client_prepare',
    'messages'    => ai_pricing_build_messages($listing),
    'temperature' => 0.10,
    'max_tokens'  => 2048,
    'providers'   => $providers,
    'fallback'    => [
        'min'  => $estMin,
        'max'  => $estMax,
        'mid'  => $estMid,
        'note' => $note,
        'unit' => (string)CREDIT_UNIT,
    ],
    'meta'        => [
        'category_id'   => $categoryId,
        'demand_level'  => $demandLevel,
    ],
], JSON_UNESCAPED_UNICODE);
