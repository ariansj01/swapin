<?php
/** PHP built-in server route for isolated analytics HTTP acceptance only. */
if (getenv('SWAPIN_ENV') !== 'testing'
    || getenv('SWAPIN_DB_NAME') !== 'swapin_release_qa'
    || getenv('SWAPIN_DB_HOST') !== '127.0.0.1;port=3307') {
    http_response_code(500);
    exit('isolated QA environment required');
}
$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if ($path === '/iran') {
    require __DIR__ . '/../listings/all.php';
    return true;
}
return false;
