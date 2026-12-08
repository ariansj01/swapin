<?php
/**
 * سواپین — API موتور تخمین عمومی: فاز «استخراج مشخصات» (مرحله ۹).
 *
 * این نقطه‌ی ورود، متن آزاد کاربر (عنوان + توضیحات) را می‌گیرد و پیام استخراج
 * مشخصات را برای LLM آماده می‌کند تا مرورگر کاربر (نه IP سرور) آن را تکمیل کند.
 * همچنین یک استخراج قاعدمند (بدون AI) به‌عنوان fallback برمی‌گرداند.
 *
 * نکته: اجرای واقعی Pipeline در این فایل نیست؛ پس از استخراج، کلاینت مشخصات
 * ساختاریافته را به `/api/estimate_pipeline.php` می‌فرستد.
 *
 * امنیت: POST + CSRF + محدودیت نرخ + اعتبارسنجی ورودی. هیچ نوشتنی روی DB ندارد.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/ai.php';
require_once __DIR__ . '/../includes/estimate/public.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!function_exists('estimate_public_json')) {
    /** خروجی JSON استاندارد و پایان اجرا. */
    function estimate_public_json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    estimate_public_json(['ok' => true]);
}
if ($method !== 'POST') {
    estimate_public_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

csrf_verify_or_fail(true);
rate_limit_ip_or_fail('estimate_public_extract', 40, 3600, true);

// موتور عمومی خاموش است ⇒ کلاینت باید مسیر قبلی AI را ادامه دهد.
if (!estimate_public_engine_enabled()) {
    estimate_public_json([
        'ok'          => true,
        'type'        => 'disabled',
        'supported'   => [],
        'message'     => 'موتور تخمین عمومی غیرفعال است.',
    ]);
}

$title       = clean($_POST['title'] ?? '');
$description = clean($_POST['description'] ?? '');
$condition   = strtolower(clean($_POST['condition'] ?? 'used'));

$minTitle = (int) estimate_public_cfg('extract_min_title', 3);
if (mb_strlen($title) < max(1, $minTitle)) {
    estimate_public_json(['ok' => false, 'error' => 'title_too_short'], 400);
}

// استخراج قاعدمند (fallback همیشه در دسترس؛ حتی وقتی AI کار نمی‌کند).
$fallbackInput = estimate_public_extract_rules($title, $description, $condition);

$messages  = estimate_public_extract_messages($title, $description, $condition);
$providers = function_exists('ai_client_providers') ? ai_client_providers() : [];

estimate_public_json([
    'ok'            => true,
    'type'          => 'client_prepare',
    'messages'      => $messages,
    'temperature'   => (float) estimate_public_cfg('extract_temperature', 0.0),
    'max_tokens'    => (int) estimate_public_cfg('extract_max_tokens', 640),
    'providers'     => $providers,
    'fallback_input'=> estimate_public_sanitize_input($fallbackInput),
    'supported'     => estimate_public_supported_subcategories(),
    'fields'        => estimate_public_field_map(),
]);
