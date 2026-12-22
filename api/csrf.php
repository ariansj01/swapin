<?php
/**
 * Returns the CSRF token bound to the current session.
 *
 * The token is embedded in every page via <meta name="csrf-token">, but a
 * page served from a cache layer (or rendered before a session id changed)
 * can carry a stale token, which makes every AJAX call fail with
 * "csrf_invalid". This endpoint always produces a token for the live session
 * and is never cached, so the client can refresh its token before posting.
 */
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

echo json_encode(['ok' => true, 'token' => csrf_token()], JSON_UNESCAPED_UNICODE);
