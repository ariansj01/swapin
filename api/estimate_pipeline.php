<?php
/**
 * سواپین — API تخمین قیمت (Pipeline مرکزی، مرحله ۸).
 *
 * این نقطه‌ی ورود، «مستقل از UI» است و تخمین را از طریق Orchestrator مرکزی
 * (`includes/estimate/core/orchestrator.php`) انجام می‌دهد. هیچ‌کدام از موتورهای مرحله‌ی
 * قبل بازنویسی نمی‌شوند؛ اینجا فقط ورودی اعتبارسنجی و به Pipeline سپرده می‌شود و خروجی
 * استاندارد (spec بخش ۵) با کد وضعیت HTTP مناسب برگردانده می‌شود.
 *
 * امنیت (spec بخش ۴):
 *   - فقط POST (+ پاسخ به OPTIONS).
 *   - احراز هویت: توکن Bearer (اگر موجود باشد) در غیر این صورت «سشن + CSRF».
 *   - محدودیت نرخ: بر پایه‌ی IP و (در حالت کاربر) بر پایه‌ی کاربر.
 *   - محدودیت اندازه‌ی درخواست (بایت).
 *   - اعتبارسنجی ورودی + «لیست سفید» فیلدها (جلوگیری از Mass Assignment).
 *   - خروجی JSON استاندارد؛ مدیریت خطا بدون افشای اطلاعات داخلی.
 *   - لاگ غیرحساس (بدون ورودی خام)؛ ثبت تاریخچه به‌صورت پیش‌فرض «خاموش».
 *
 * محدودیت‌های اجرا (spec بخش ۹):
 *   - External Fetch پیش‌فرض خاموش است (config core.orchestrator.external_default_enabled=false).
 *   - «Trend» و «Evaluation» در درخواست عادی اجرا نمی‌شوند (سرویس‌های مستقل تحلیلی).
 *   - هیچ نوشتنی روی DB انجام نمی‌شود مگر تاریخچه که پیش‌فرض غیرفعال و مشروط به تأیید است.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/estimate/core/orchestrator.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Swaapin-Estimate: ' . estimate_orchestrator_version());
header('Cache-Control: no-store');

// ─────────────────────────────── helperها ───────────────────────────────

if (!function_exists('estimate_api_json')) {
    /** خروجی JSON استاندارد و پایان اجرا. */
    function estimate_api_json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!function_exists('estimate_api_error')) {
    /** خطای استاندارد API بدون افشای جزئیات داخلی. */
    function estimate_api_error(string $error, int $status = 400, string $message = '', array $extra = []): never
    {
        $out = ['ok' => false, 'error' => $error];
        if ($message !== '') {
            $out['message'] = $message;
        }
        if ($extra !== []) {
            $out += $extra;
        }
        estimate_api_json($out, $status);
    }
}

if (!function_exists('estimate_api_bearer_user')) {
    /**
     * احراز هویت اختیاری با توکن Bearer (برداشت مستقیم؛ بدون ساختن/تغییر جدول).
     * فقط SELECT روی `api_tokens` انجام می‌شود و در نبود جدول، null برمی‌گردد.
     */
    function estimate_api_bearer_user(): ?array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/Bearer\s+(\S+)/i', (string) $header, $m)) {
            return null;
        }
        if (!function_exists('db_has_table') || !db_has_table('api_tokens')) {
            return null;
        }
        $hash = hash('sha256', $m[1]);
        $row  = DB::fetch('SELECT user_id, expires_at FROM api_tokens WHERE token_hash = ? LIMIT 1', [$hash]);
        if (!$row) {
            return null;
        }
        if (!empty($row['expires_at']) && strtotime((string) $row['expires_at']) < time()) {
            return null;
        }
        $user = DB::fetch('SELECT id FROM users WHERE id = ? AND is_active = 1', [(int) $row['user_id']]);
        return $user ?: null;
    }
}

if (!function_exists('estimate_api_whitelist_input')) {
    /**
     * «لیست سفید» ورودی (جلوگیری از Mass Assignment): فقط فیلدهای اسکالرِ شناخته‌شده و
     * آرایه‌ی `features` عبور می‌کنند. برای اجرای Trend هیچ کلیدی از سمت کلاینت پذیرفته
     * نمی‌شود (Trend سرویس مستقل است و در درخواست عادی اجرا نمی‌شود).
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    function estimate_api_whitelist_input(array $raw): array
    {
        $scalars = [
            'subcategory', 'category', 'brand', 'model', 'condition', 'city',
            'battery_health', 'body_condition', 'registered', 'storage_gb', 'ram_gb',
            'description', 'title', 'color', 'warranty',
            'year', 'year_built', 'mileage_km', 'area', 'rooms', 'floor',
            'property_type', 'district', 'trim',
        ];
        $out = [];
        foreach ($scalars as $k) {
            if (array_key_exists($k, $raw) && (is_scalar($raw[$k]) || $raw[$k] === null)) {
                $out[$k] = is_string($raw[$k]) ? trim($raw[$k]) : $raw[$k];
            }
        }
        if (isset($raw['features']) && is_array($raw['features'])) {
            $feat = [];
            foreach ($raw['features'] as $fk => $fv) {
                if (is_string($fk) && (is_scalar($fv) || $fv === null)) {
                    $feat[$fk] = is_string($fv) ? trim($fv) : $fv;
                }
            }
            $out['features'] = $feat;
        }
        return $out;
    }
}

if (!function_exists('estimate_api_log')) {
    /** ثبت لاگ «غیرحساس» (بدون ورودی خام): فقط وضعیت/دسته/سطح/زمان. */
    function estimate_api_log(array $resp): void
    {
        if (!(bool) estimate_orchestrator_cfg('api_logging.enabled', true)) {
            return;
        }
        $dir = (defined('STORAGE_DIR') ? STORAGE_DIR : __DIR__ . '/../storage') . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $line = json_encode([
            'ts'       => date('c'),
            'status'   => (string) ($resp['status'] ?? ''),
            'category' => (string) ($resp['category'] ?? ''),
            'level'    => (string) ($resp['confidence_level'] ?? ''),
            'action'   => (string) ($resp['recommended_action'] ?? ''),
            'samples'  => (int) ($resp['sample_count'] ?? 0),
            'ext_used' => (bool) ($resp['data_source_summary']['external_used'] ?? false),
            'elapsed'  => $resp['pipeline']['elapsed_ms'] ?? null,
            'ver'      => (string) ($resp['engine']['version'] ?? ''),
        ], JSON_UNESCAPED_UNICODE);
        @file_put_contents($dir . '/estimate_pipeline.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }
}

if (!function_exists('estimate_api_record_history')) {
    /**
     * ثبت تاریخچه‌ی تخمین (spec بخش ۶) — پیش‌فرض «خاموش».
     * تا زمانی که `core.orchestrator.history.enabled=false` باشد و Migration تأیید نشده،
     * هیچ نوشتنی انجام نمی‌شود. فقط اگر فعال و جدول موجود باشد، خلاصه ثبت می‌شود.
     */
    function estimate_api_record_history(array $input, array $resp, ?int $userId): void
    {
        if (!(bool) estimate_orchestrator_cfg('history.enabled', false)) {
            return;
        }
        $table = (string) estimate_orchestrator_cfg('history.table', 'estimate_pipeline_history');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $table)) {
            return;
        }
        if (!function_exists('db_has_table') || !db_has_table($table)) {
            return;
        }
        try {
            $inputJson = json_encode($input, JSON_UNESCAPED_UNICODE);
            DB::insert($table, [
                'user_id'            => $userId,
                'category'           => (string) ($resp['category'] ?? ''),
                'subcategory'        => (string) ($input['subcategory'] ?? ''),
                'engine_version'     => (string) ($resp['engine']['version'] ?? ''),
                'input_json'         => $inputJson,
                'input_hash'         => hash('sha256', (string) $inputJson),
                'estimated_price'    => $resp['estimated_price'] ?? null,
                'price_low'          => $resp['price_range']['low'] ?? null,
                'price_high'         => $resp['price_range']['high'] ?? null,
                'currency'           => (string) ($resp['currency'] ?? 'IRT'),
                'confidence_score'   => $resp['confidence_score'] ?? null,
                'confidence_level'   => (string) ($resp['confidence_level'] ?? ''),
                'sample_count'       => (int) ($resp['sample_count'] ?? 0),
                'status'             => (string) ($resp['status'] ?? ''),
                'recommended_action' => (string) ($resp['recommended_action'] ?? ''),
                'external_used'      => (int) (bool) ($resp['data_source_summary']['external_used'] ?? false),
                'warnings_json'      => json_encode($resp['warnings'] ?? [], JSON_UNESCAPED_UNICODE),
                'created_at'         => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable) {
            // ثبت تاریخچه هرگز نباید پاسخ تخمین را خراب کند.
        }
    }
}

// ─────────────────────────────── جریان اصلی ───────────────────────────────

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    estimate_api_json(['ok' => true]);
}
if ($method !== 'POST') {
    estimate_api_error('method_not_allowed', 405, 'فقط متد POST مجاز است.');
}

// محدودیت اندازه‌ی درخواست (قبل از هر پردازش).
$maxBytes      = (int) estimate_orchestrator_cfg('api_max_bytes', 65536);
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > $maxBytes) {
    estimate_api_error('payload_too_large', 413, 'حجم درخواست بیش از حد مجاز است.');
}
$rawBody = file_get_contents('php://input') ?: '';
if (strlen($rawBody) > $maxBytes) {
    estimate_api_error('payload_too_large', 413, 'حجم درخواست بیش از حد مجاز است.');
}

// احراز هویت: Bearer معتبر ⇒ توکنی؛ در غیر این صورت سشن + CSRF الزامی است.
$user = estimate_api_bearer_user();
if ($user === null) {
    csrf_verify_or_fail(true);
}

// محدودیت نرخ.
$ipRate = (array) estimate_orchestrator_cfg('api_rate_ip', ['max' => 60, 'window' => 3600]);
rate_limit_ip_or_fail('estimate_pipeline', (int) ($ipRate['max'] ?? 60), (int) ($ipRate['window'] ?? 3600), true);
if ($user !== null) {
    $uRate = (array) estimate_orchestrator_cfg('api_rate_user', ['max' => 120, 'window' => 3600]);
    rate_limit_user_or_fail('estimate_pipeline_user', (int) $user['id'], (int) ($uRate['max'] ?? 120), (int) ($uRate['window'] ?? 3600), true);
}

// تحلیل بدنه.
$decoded = $rawBody !== '' ? json_decode($rawBody, true) : ($_POST ?: []);
if (!is_array($decoded)) {
    estimate_api_error('invalid_json', 400, 'بدنه‌ی درخواست JSON معتبر نیست.');
}
$input = estimate_api_whitelist_input($decoded);

// محافظت زمانی در برابر Timeout.
@set_time_limit((int) estimate_orchestrator_cfg('api_time_limit', 30));

try {
    $response = estimate_pipeline_run($input, []);
} catch (Throwable) {
    estimate_api_error('internal_error', 500, 'خطای داخلی در پردازش تخمین رخ داد.');
}

// ثبت تاریخچه (پیش‌فرض خاموش — هیچ نوشتن DB).
estimate_api_record_history($input, $response, isset($user['id']) ? (int) $user['id'] : null);

// لاگ غیرحساس.
estimate_api_log($response);

// کد وضعیت HTTP: خطای اعتبارسنجی/داخلی ⇒ 4xx؛ در غیر این صورت 200.
$http = (($response['status'] ?? '') === 'error') ? 422 : 200;
estimate_api_json($response, $http);
