<?php
/**
 * sitemap-brands.xml — صفحه‌های برند و مدل (سند معماری سئو — بخش ۱، ۲ و ۷).
 * مثال: /iran/car/peugeot/206. فقط با حداقل ۶ آگهی فعال یا «ایندکس‌شده از تاریخ».
 */
require_once __DIR__ . '/includes/sitemap_lib.php';
swaapin_sitemap_boot();

$base    = rtrim(APP_URL, '/');
$indexed = swaapin_sitemap_indexed_paths();
$lastmod = swaapin_sitemap_listing_lastmod();
$newly   = [];

// فهرست مسیرهای برند/مدل از تابع مشترک گرفته می‌شود تا تصمیم ایندکس در sitemap-index.php
// همیشه با محتوای واقعی همین فایل یکسان بماند.
$paths = swaapin_sitemap_brand_paths();

swaapin_sitemap_open();

foreach ($paths as $path) {
    swaapin_sitemap_url($base . $path, '0.6', 'daily', $lastmod);
    if (!isset($indexed[$path])) {
        $newly[] = $path;
    }
}

swaapin_sitemap_close();

swaapin_sitemap_mark($newly);
