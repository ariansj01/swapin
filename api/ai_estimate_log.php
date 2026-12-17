<?php
/**
 * سواپین — ثبت تخمین واقعی قیمت در «حافظه‌ی AI» (دیتابیس بازار).
 *
 * چون فراخوانی واقعی AI از مرورگر انجام می‌شود (IP سرور بلاک است)، نتیجه‌ی
 * تخمین از سمت کلاینت به این endpoint ارسال و در جدول ai_estimate_log ذخیره
 * می‌شود. سپس ابزار tools/ai-memory-summarize.php این لاگ‌ها را به «حافظه‌ی
 * آموخته‌شده» (ai_memory) تبدیل می‌کند.
 *
 * این endpoint سبک است و هیچ‌گاه تخمین نمی‌گیرد؛ فقط ثبت می‌کند.
 */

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
rate_limit_ip_or_fail('ai_estimate_log', 120, 3600, true);

$user  = auth_user();
$title = clean($_POST['title'] ?? '');
$value = (int) ($_POST['value'] ?? 0);

// مقدار نامعتبر = چیزی برای یادگیری نیست؛ بی‌صدا رد می‌شود.
if (mb_strlen($title) < 3 || $value <= 0) {
    echo json_encode(['ok' => true, 'skipped' => true]);
    exit;
}

$condition = clean($_POST['condition'] ?? 'good');
if (!in_array($condition, ['new', 'like_new', 'good', 'fair', 'poor'], true)) {
    $condition = 'good';
}

$categoryId = (int) ($_POST['category_id'] ?? 0);
$cat = $categoryId
    ? DB::fetch('SELECT name, slug FROM categories WHERE id = ? AND is_active = 1', [$categoryId])
    : null;

$listing = [
    'title'           => $title,
    'description'     => clean($_POST['description'] ?? ''),
    'condition'       => $condition,
    'category_id'     => $categoryId,
    'category_label'  => $cat ? category_label($cat['slug'], $cat['name']) : 'عمومی',
    'city'            => clean($_POST['city'] ?? ''),
];

$result = [
    'value'      => $value,
    'range_low'  => (int) ($_POST['range_low'] ?? 0),
    'range_high' => (int) ($_POST['range_high'] ?? 0),
    'confidence' => (int) ($_POST['confidence'] ?? 0),
    'ai_source'  => clean($_POST['ai_source'] ?? ''),
];

$ok = ai_estimate_log($listing, $result, $user ? (int) $user['id'] : null);

$requestId = strtolower((string)($_POST['valuation_request_id'] ?? ''));
$pendingRequest = preg_match('/^[a-f0-9]{32}$/', $requestId)
    ? ($_SESSION['ai_valuation_requests'][$requestId] ?? null) : null;
if ($ok && is_array($pendingRequest)
    && (int)($pendingRequest['at'] ?? 0) >= time() - 900
    && (int)($pendingRequest['category_id'] ?? 0) === $categoryId) {
    // This is a client-reported result persisted in the separate AI memory DB.
    // It is not an authoritative or independently verified AI valuation.
    behavior_track('valuation_completed', [
        'object_type' => 'listing_draft', 'category_id' => $categoryId,
        'value' => $value,
        'dedupe_key' => hash('sha256', 'valuation_completed|' . $requestId),
        'meta' => ['valuation_request_id' => $requestId, 'engine' => 'client_reported'],
    ]);
    unset($_SESSION['ai_valuation_requests'][$requestId]);
}

echo json_encode(['ok' => true, 'stored' => $ok], JSON_UNESCAPED_UNICODE);
