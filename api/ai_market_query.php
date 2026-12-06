<?php
/**
 * سواپین — کوئری «داده‌ی مرجع بازار» برای ابزار function calling هوش مصنوعی.
 *
 * AI هنگام تخمین قیمت، این endpoint را (از مرورگر) صدا می‌زند تا آگهی‌های مشابه
 * تازه را مستقیماً از دیتابیس بازار (market_comps) بخواند. فقط خواندنی و پارامتری.
 *
 * ورودی (POST): category_group, query, city, min_price, max_price, max_age_days, limit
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
rate_limit_ip_or_fail('ai_market_query', 200, 3600, true);

// ابزار function calling هوش مصنوعی است و باید برای مهمان‌ها (صفحه‌ی عمومی ارزش‌گذاری)
// هم در دسترس باشد تا AI بتواند داده را مستقیماً از swaapin_market بخواند.
$user = auth_user();
if ($user) {
    rate_limit_user_or_fail('ai_market_query', (int) $user['id'], 120, 3600, true);
}

require_once __DIR__ . '/../includes/market/db.php';
require_once __DIR__ . '/../includes/market/retriever.php';

$filters = [
    'group'        => clean($_POST['category_group'] ?? ''),
    'query'        => clean($_POST['query'] ?? ''),
    'city'         => clean($_POST['city'] ?? ''),
    'min_price'    => (int) ($_POST['min_price'] ?? 0),
    'max_price'    => (int) ($_POST['max_price'] ?? 0),
    'max_age_days' => (int) ($_POST['max_age_days'] ?? 120),
    'limit'        => (int) ($_POST['limit'] ?? 15),
];

try {
    $result = market_query_comps($filters);
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => 'market_query_failed'];
}

echo json_encode($result, JSON_UNESCAPED_UNICODE);
