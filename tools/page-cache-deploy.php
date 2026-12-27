<?php
/** Atomically switch the public page cache to the deployed commit. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 2 || !preg_match('/\A[0-9a-f]{40}\z/D', $argv[1])) {
    fwrite(STDERR, "Usage: php tools/page-cache-deploy.php <40-character commit SHA>\n");
    exit(2);
}

$dir = dirname(__DIR__) . '/storage/page_cache';
if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
    fwrite(STDERR, "Page cache directory is unavailable\n");
    exit(1);
}

$tmp = tempnam($dir, '.release-');
if ($tmp === false) {
    fwrite(STDERR, "Page cache release marker cannot be created\n");
    exit(1);
}

try {
    if (file_put_contents($tmp, $argv[1] . "\n", LOCK_EX) === false
        || !rename($tmp, $dir . '/.release')) {
        throw new RuntimeException('Page cache release marker cannot be written');
    }
    $current = trim((string)file_get_contents($dir . '/.release'));
    if ($current !== $argv[1]) {
        throw new RuntimeException('Page cache release marker verification failed');
    }
} catch (Throwable $e) {
    @unlink($tmp);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

echo "PAGE_CACHE_RELEASE_PASS\n";
