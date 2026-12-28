<?php
/**
 * sitemap-shops.xml — صفحه‌های فروشگاه (سند معماری سئو — بخش ۷).
 * آدرس کانونیکال: /shop/{slug}
 * قانون A11: فقط فروشگاه‌های با حداقل ۶ آگهی فعال یا «ایندکس‌شده از تاریخ» منتشر می‌شوند.
 */
require_once __DIR__ . '/includes/sitemap_lib.php';
swaapin_sitemap_boot();

$base    = rtrim(APP_URL, '/');
$indexed = swaapin_sitemap_indexed_paths();
$lastmod = swaapin_sitemap_store_lastmod();
$newly = [];
$paths = swaapin_sitemap_shop_paths();
swaapin_sitemap_open();
foreach ($paths as $path => $encoded) {
    swaapin_sitemap_url($base . $encoded, '0.6', 'weekly', $lastmod);
    if (!isset($indexed[$path])) {
        $newly[] = $path;
    }
}
swaapin_sitemap_close();

swaapin_sitemap_mark($newly);
