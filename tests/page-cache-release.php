<?php
/** A new release must miss old public HTML without modifying old entries. */
declare(strict_types=1);

$root = sys_get_temp_dir() . '/swaapin-page-cache-test-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
define('STORAGE_DIR', $root);
require dirname(__DIR__) . '/includes/page_cache.php';
$_SERVER['HTTP_HOST'] = 'swaapin.ir';
$_SERVER['REQUEST_URI'] = '/';

try {
    $before = page_cache_request_key('home');
    file_put_contents(page_cache_dir() . '/' . $before . '.html', 'previous release');
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    file_put_contents(page_cache_dir() . '/.release', $first . "\n");
    $after = page_cache_request_key('home');
    if ($before === $after || file_exists(page_cache_dir() . '/' . $after . '.html')) {
        throw new RuntimeException('New release reused old HTML');
    }
    file_put_contents(page_cache_dir() . '/.release', $second . "\n");
    $next = page_cache_request_key('home');
    if ($next === $after || !file_exists(page_cache_dir() . '/' . $before . '.html')) {
        throw new RuntimeException('Release switching changed an old entry');
    }
    file_put_contents(page_cache_dir() . '/.release', $first . "\n");
    if (page_cache_request_key('home') !== $after) {
        throw new RuntimeException('Rollback did not restore its cache key');
    }
    echo "PAGE_CACHE_RELEASE_TEST_PASS\n";
} finally {
    foreach (glob(page_cache_dir() . '/*') as $file) {
        unlink($file);
    }
    unlink(page_cache_dir() . '/.release');
    rmdir(page_cache_dir());
    rmdir($root);
}
