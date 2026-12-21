<?php
declare(strict_types=1);
// Public, privacy-preserving frontend-error intake. No raw exception text or user identifiers.
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
function fail(int $status): never { http_response_code($status); echo '{}'; exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail(405);
$origin = strtolower((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if (!in_array($origin, ['https://swaapin.ir', 'https://www.swaapin.ir'], true)) fail(403);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 2048) fail(413);
$raw = file_get_contents('php://input', false, null, 0, 2049);
if (!is_string($raw) || strlen($raw) > 2048) fail(413);
$data = json_decode($raw, true);
if (!is_array($data)) fail(400);
$code = $data['code'] ?? '';
if (!is_string($code)) fail(400);
if (!preg_match('/^(JS_RUNTIME_ERROR|JS_PROMISE_REJECTION|RESOURCE_LOAD_FAILED|API_NETWORK_ERROR|API_HTTP_[45][0-9]{2}|XHR_HTTP_[45][0-9]{2}|TEST_CLIENT_MONITOR)$/D', $code)) fail(400);
$route = $data['route'] ?? '';
if (!is_string($route)) fail(400);
$route = preg_match('~^/(iran|listings/create|listings/view|auth/login|search/ai|ai-assistant|trades|dashboard|app|valuation|shops)(?:[/?#]|$)~D', $route, $parts)
    ? '/' . $parts[1] : ($route === '/' ? '/' : '/unknown');
$file = $data['file'] ?? '';
if (!is_string($file)) fail(400);
if (!preg_match('~^/(?:src/js/(?:pwa/)?[\w-]+\.js|src/css/[\w-]+\.css|api/[\w-]+\.php)$~D', $file)
    || !is_file(dirname(__DIR__) . $file)) {
    $file = $file === 'external' ? 'external' : 'unknown';
}
$kind = $data['kind'] ?? '';
if (!in_array($kind, ['js', 'css', 'api', 'other'], true)) $kind = 'other';
$status = $data['status'] ?? null;
if (preg_match('/_HTTP_(\d{3})$/D', $code, $parts)) $status = (int)$parts[1];
if (!is_int($status) || $status < 400 || $status > 599) $status = 'unknown';
// Limits public endpoint abuse. Never stores client IP or user data in event log.
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$keys = [hash('sha256', 'swaapin-monitor-user|' . $ip) => 12, 'global' => 180];
foreach ($keys as $key => $limit) {
    $path = sys_get_temp_dir() . '/swaapin-monitor-rate-' . $key;
    $fp = @fopen($path, 'c+');
    if (!$fp) fail(503);
    @chmod($path, 0600);
    if (!flock($fp, LOCK_EX)) { fclose($fp); fail(503); }
    $current = time();
    $previous = trim((string)stream_get_contents($fp));
    [$since, $count] = array_pad(explode(':', $previous, 2), 2, '0');
    if ($current - (int)$since >= 60) { $since = (string)$current; $count = '0'; }
    if ((int)$count >= $limit) { flock($fp, LOCK_UN); fclose($fp); fail(429); }
    rewind($fp); ftruncate($fp, 0); fwrite($fp, $since . ':' . ((int)$count + 1)); fflush($fp);
    flock($fp, LOCK_UN); fclose($fp);
}
$logFile = '/var/www/swapin/storage/logs/error.log';
if (!is_file($logFile) || is_link($logFile) || !is_writable($logFile)) fail(503);
if (error_log("SWAAPIN_CLIENT_ERROR code={$code} route={$route} source=browser file={$file} kind={$kind} http={$status}\n", 3, $logFile) === false) fail(503);
http_response_code(204);
