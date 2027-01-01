<?php
/**
 * sitemap-categories.xml — صفحه‌های مکان × دسته (سند معماری سئو — بخش ۷).
 * مثال: /tehran/apartment. فقط با حداقل ۶ آگهی فعال (شامل زیردسته‌ها) یا «ایندکس‌شده از تاریخ».
 */
require_once __DIR__ . '/includes/sitemap_lib.php';
swaapin_sitemap_boot();

if (!swaapin_sitemap_preview()) {
    try {
        swaapin_ensure_location_tree();
        swaapin_ensure_category_tree();
    } catch (Throwable $e) {
        swapin_debug_log('sitemap_categories_tree_skip', ['msg' => $e->getMessage()]);
    }
}

$base     = rtrim(APP_URL, '/');
$indexed  = swaapin_sitemap_indexed_paths();
$lastmod  = swaapin_sitemap_listing_lastmod();
$cityCat  = swaapin_sitemap_city_category_counts();
$usedCat  = swaapin_sitemap_city_category_used_counts();
$allCities = array_keys($cityCat['city']);
$minIndex = function_exists('swaapin_min_listings_for_index') ? swaapin_min_listings_for_index() : SWAAPIN_MIN_LISTINGS_FOR_INDEX;
$newly    = [];

try {
    $locs = DB::fetchAll('SELECT id, parent_id, level, name, slug FROM locations WHERE is_active = 1');
    $cats = DB::fetchAll('SELECT id, slug, parent_id FROM categories WHERE is_active = 1');
} catch (Throwable $e) {
    $locs = [];
    $cats = [];
}
$scopes = swaapin_sitemap_category_scopes($cats);

// پیش‌محاسبهٔ دسته‌های «کالا» (نه خدمات/استخدام) برای لندینگ‌های /used — یک‌بار برای همهٔ مکان‌ها.
$goodsCatIds = [];
if (function_exists('swaapin_category_is_goods')) {
    foreach ($cats as $c) {
        if (swaapin_category_is_goods($c)) {
            $goodsCatIds[(int) ($c['id'] ?? 0)] = true;
        }
    }
}

swaapin_sitemap_open();
foreach ($locs as $loc) {
    $locSlug = (string) ($loc['slug'] ?? '');
    if ($locSlug === '') {
        continue;
    }
    $cities = swaapin_sitemap_location_cities($loc, $allCities);
    $neighborhood = $loc['level'] === 'neighborhood' ? (string) swaapin_location_filter($loc)['neighborhood'] : '';
    if ($cities === []) {
        continue;
    }
    foreach ($cats as $cat) {
        $catId   = (int) ($cat['id'] ?? 0);
        $catSlug = (string) ($cat['slug'] ?? '');
        if ($catId <= 0 || $catSlug === '') {
            continue;
        }
        $path  = '/' . $locSlug . '/' . $catSlug;
        $count = swaapin_sitemap_sum_counts($cityCat, $cities, $scopes[$catId] ?? [$catId], $neighborhood);
        // لندینگ «کارکرده» (سند — ساختار /{location}/{category}/used): فقط برای دسته‌های کالا
        // (نه خدمات/استخدام) و در صورت واجد شرایط بودن طبق قواعد ایندکس (هم‌سو با seo_list_page_indexable).
        // «نو» (/new) همیشه noindex است و هرگز وارد سایت‌مپ نمی‌شود.
        if ($neighborhood === '' && isset($goodsCatIds[$catId])) {
            $usedPath  = $path . '/used';
            $usedCount = swaapin_sitemap_sum_counts($usedCat, $cities, $scopes[$catId] ?? [$catId]);
            if (swaapin_sitemap_has_inventory($usedCount, $minIndex, isset($indexed[$usedPath]), false)) {
                $usedBlocked = false;
                if ((string) ($loc['level'] ?? '') === 'province' && !isset($indexed[$usedPath])
                    && function_exists('swaapin_sitemap_province_city_counts')
                    && function_exists('seo_province_duplicate_blocked')) {
                    // مبنای تصمیم دقیقاً مانند صفحهٔ /used است: توزیع همهٔ آگهی‌های دسته در شهرهای استان
                    // (صفحهٔ /used هم در محاسبهٔ seo_province_duplicate_blocked از همین توزیع استفاده می‌کند).
                    $perCityUsed = swaapin_sitemap_province_city_counts($cityCat, $cities, $scopes[$catId] ?? [$catId]);
                    $usedBlocked = seo_province_duplicate_blocked($perCityUsed);
                }
                if (!$usedBlocked) {
                    swaapin_sitemap_url($base . $usedPath, '0.6', 'daily', $lastmod);
                    if (!isset($indexed[$usedPath])) {
                        $newly[] = $usedPath;
                    }
                }
            }
        }
        // مقصد تأییدشدهٔ نقشهٔ ۳۰۱ در سطح سراسری (‎/iran/{leaf}) مستقل از آستانه ایندکس‌پذیر است.
        $isLegacyDest = $locSlug === 'iran'
            && function_exists('swaapin_is_legacy_destination_slug')
            && swaapin_is_legacy_destination_slug($catSlug);
        if (!swaapin_sitemap_has_inventory($count, $minIndex, isset($indexed[$path]), $isLegacyDest)) {
            continue;
        }
        // قاعدهٔ ضد-تکرار صفحهٔ استان+دسته: صفحهٔ استان تا رسیدن سایر شهرها به ≥۶ آگهی
        // یکتا (خارج از بزرگ‌ترین شهر) noindex است و نباید در سایت‌مپ بیاید.
        if ((string) ($loc['level'] ?? '') === 'province'
            && !isset($indexed[$path])
            && function_exists('swaapin_sitemap_province_city_counts')
            && function_exists('seo_province_duplicate_blocked')) {
            $perCity = swaapin_sitemap_province_city_counts($cityCat, $cities, $scopes[$catId] ?? [$catId]);
            if (seo_province_duplicate_blocked($perCity)) {
                continue;
            }
        }
        swaapin_sitemap_url($base . $path, '0.7', 'daily', $lastmod);
        if (!isset($indexed[$path])) {
            $newly[] = $path;
        }
    }
}
swaapin_sitemap_close();

swaapin_sitemap_mark($newly);
