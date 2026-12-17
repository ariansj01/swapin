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
rate_limit_ip_or_fail('ai_valuate', 40, 3600, true);

$user = auth_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'login_required']);
    exit;
}

rate_limit_user_or_fail(
    'ai_valuate',
    (int) $user['id'],
    ai_limit('VALUATE_USER', 3),
    ai_window('VALUATE_USER', 900),
    true
);

$title       = clean($_POST['title'] ?? '');
$description = clean($_POST['description'] ?? '');
$condition   = clean($_POST['condition'] ?? 'good');
$categoryId  = (int)($_POST['category_id'] ?? 0);
$subcategoryId = (int)($_POST['subcategory_id'] ?? 0);

$details = [];
if (!empty($_POST['details'])) {
    $decoded = json_decode((string)$_POST['details'], true);
    if (is_array($decoded)) {
        foreach ($decoded as $k => $v) {
            $k = clean((string)$k);
            $v = clean((string)$v);
            if ($k !== '' && $v !== '') {
                $details[$k] = mb_substr($v, 0, 80);
            }
        }
    }
}

if (mb_strlen($title) < 5) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'title_too_short']);
    exit;
}

if (!in_array($condition, ['new', 'like_new', 'good', 'fair', 'poor'], true)) {
    $condition = 'good';
}

$cat = $categoryId
    ? DB::fetch('SELECT name, slug FROM categories WHERE id = ?', [$categoryId])
    : null;

$categoryLabel = $cat ? category_label($cat['slug'], $cat['name']) : 'عمومی';

$subcategoryLabel = '';
if ($subcategoryId > 0) {
    $sub = DB::fetch('SELECT name, slug FROM categories WHERE id = ?', [$subcategoryId]);
    if ($sub) {
        $subcategoryLabel = category_label($sub['slug'], $sub['name']);
    }
}

$demandLevel   = ai_demand_level($categoryId);
$similar       = $categoryId > 0 ? ai_fetch_similar_listings($categoryId, 6) : [];

$listing = [
    'title'           => $title,
    'description'     => $description,
    'condition'       => $condition,
    'category_id'     => $categoryId,
    'category_label'  => $categoryLabel,
    'subcategory_label' => $subcategoryLabel,
    'details'         => $details,
    'demand_level'    => $demandLevel,
];

$geminiMessages = ai_pricing_build_gemini_messages($listing, $similar);
$providers      = ai_pricing_client_providers($geminiMessages);
if (empty($providers)) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'ai_not_configured']);
    exit;
}

// Server IP is often blocked (403) by AI providers; same as chat:
// prepare mode:pricing messages here, complete from the visitor browser.
$fallback = ai_sanitize_pricing_for_client(ai_price_listing_fallback($listing));

// Correlate a browser-completed result with this authenticated preparation.
// Only opaque IDs and the category are retained; title/description stay out
// of the analytics event stream.
$valuationRequestId = bin2hex(random_bytes(16));
$pending = (array)($_SESSION['ai_valuation_requests'] ?? []);
$pending = array_filter($pending, static fn($entry) => is_array($entry) &&
    (int)($entry['at'] ?? 0) >= time() - 900);
$pending[$valuationRequestId] = ['at' => time(), 'category_id' => $categoryId];
$_SESSION['ai_valuation_requests'] = array_slice($pending, -20, null, true);
behavior_track('valuation_requested', [
    'object_type' => 'listing_draft', 'category_id' => $categoryId,
    'meta' => ['valuation_request_id' => $valuationRequestId, 'engine' => 'browser_ai'],
]);

echo json_encode([
    'ok'          => true,
    'type'        => 'client_prepare',
    'messages'    => ai_pricing_build_messages($listing, $similar),
    'temperature' => 0.10,
    'max_tokens'  => 2048,
    'providers'   => $providers,
    'fallback'    => $fallback,
    'meta'        => [
        'similar_count' => count($similar),
        'category_id'   => $categoryId,
        'demand_level'  => $demandLevel,
        'valuation_request_id' => $valuationRequestId,
    ],
], JSON_UNESCAPED_UNICODE);
