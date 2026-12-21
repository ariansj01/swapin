<?php
/**
 * موجودی واقعی صفحات لیستی + اسنپ‌شات روزانه + فهرست بازبینی (سند — تغییر ۱ و ۳).
 *
 * • «موجودی واقعی» هر صفحه از توابع مشترک listing_validator.php محاسبه می‌شود
 *   (فعال + تأییدشده + غیرفروشی + غیر-seed، با شمارش یک‌بارهٔ نسخه‌های تکراری).
 * • اسنپ‌شات روزانه در جدول `seo_inventory_snapshots` نگه داشته می‌شود تا «مدت افت
 *   موجودی» (تعداد روزهای متوالی زیر آستانه) قابل محاسبه باشد.
 * • فهرست بازبینی صفحات ایندکس‌پذیرِ کم‌آگهی از این داده ساخته می‌شود؛ تصمیم نهایی
 *   (noindex / canonical به والد / حفظ صفحه) توسط تیم سئو و بر اساس شمارش واقعی ثبت می‌شود.
 *
 * این فایل مستقل از ترتیب لود seo.php نوشته شده؛ برای شمارش دامنه‌های برند/شهر×دسته
 * به توابع sitemap_lib.php نیاز دارد (در ابزارها صریحاً لود می‌شود).
 */

if (!function_exists('swaapin_inventory_table_exists')) {
    function swaapin_inventory_table_exists(): bool {
        return function_exists('db_has_table') && db_has_table('seo_inventory_snapshots');
    }
}

if (!function_exists('swaapin_ensure_inventory_table')) {
    function swaapin_ensure_inventory_table(): void {
        if (swaapin_inventory_table_exists()) {
            return;
        }
        try {
            DB::query(
                "CREATE TABLE IF NOT EXISTS `seo_inventory_snapshots` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `snap_date` DATE NOT NULL,
                    `path` VARCHAR(255) NOT NULL,
                    `real_count` INT NOT NULL DEFAULT 0,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uniq_date_path` (`snap_date`, `path`),
                    KEY `idx_path_date` (`path`, `snap_date`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } catch (Throwable $e) {
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('inventory-table-create-failed', ['msg' => $e->getMessage()]);
            }
        }
    }
}

/**
 * فهرست همهٔ مسیرهای لیستی سایت با «موجودی واقعی» هرکدام.
 * خروجی: [path => realCount]
 * شامل: مکان‌ها، مکان×دسته، برند/مدل، فروشگاه‌ها و لندینگ‌های معاوضه.
 * بدون اعمال آستانه — تصمیم ایندکس جداگانه گرفته می‌شود.
 */
if (!function_exists('swaapin_inventory_list_paths')) {
    function swaapin_inventory_list_paths(): array {
        $out = [];

        // ۱) مکان‌ها
        $locs = [];
        try {
            $locs = DB::fetchAll('SELECT id, parent_id, level, name, slug FROM locations WHERE is_active = 1');
        } catch (Throwable $e) {
            $locs = [];
        }
        foreach ($locs as $loc) {
            $slug = (string) ($loc['slug'] ?? '');
            if ($slug === '' || !function_exists('swaapin_location_active_listing_count')) {
                continue;
            }
            $out['/' . $slug] = swaapin_location_active_listing_count($loc);
        }

        // ۲) مکان × دسته
        if (function_exists('swaapin_sitemap_city_category_counts')
            && function_exists('swaapin_sitemap_location_cities')
            && function_exists('swaapin_sitemap_category_scopes')
            && function_exists('swaapin_sitemap_sum_counts')) {
            $cats = [];
            try {
                $cats = DB::fetchAll('SELECT id, slug FROM categories WHERE is_active = 1');
            } catch (Throwable $e) {
                $cats = [];
            }
            $cityCat   = swaapin_sitemap_city_category_counts();
            $allCities = array_keys($cityCat['city']);
            $scopes    = swaapin_sitemap_category_scopes($cats);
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
                    $path = '/' . $locSlug . '/' . $catSlug;
                    $out[$path] = swaapin_sitemap_sum_counts($cityCat, $cities, $scopes[$catId] ?? [$catId], $neighborhood);
                }
            }
        }

        // ۳) برند / مدل (کاتالوگ)
        if (function_exists('swaapin_catalog_table_exists') && swaapin_catalog_table_exists()
            && function_exists('swaapin_catalog_active_listing_count')) {
            try {
                $catSlugById = [];
                foreach (DB::fetchAll('SELECT id, slug FROM categories WHERE is_active = 1') as $cr) {
                    $catSlugById[(int) $cr['id']] = (string) $cr['slug'];
                }
                $catIdsWithBrand = DB::fetchAll(
                    "SELECT DISTINCT category_id FROM catalog_nodes WHERE level = 'brand' AND is_active = 1"
                );
                foreach ($catIdsWithBrand as $rc) {
                    $catId = (int) $rc['category_id'];
                    if (!isset($catSlugById[$catId])) {
                        continue;
                    }
                    $brands = DB::fetchAll(
                        "SELECT * FROM catalog_nodes WHERE category_id = ? AND parent_id = 0 AND level = 'brand' AND is_active = 1",
                        [$catId]
                    );
                    foreach ($brands as $brand) {
                        $brandPath = '/iran/' . $catSlugById[$catId] . '/' . $brand['slug'];
                        $out[$brandPath] = swaapin_catalog_active_listing_count([$brand], $catId);
                        $models = DB::fetchAll(
                            "SELECT * FROM catalog_nodes WHERE category_id = ? AND parent_id = ? AND level = 'model' AND is_active = 1",
                            [$catId, (int) $brand['id']]
                        );
                        foreach ($models as $model) {
                            $out[$brandPath . '/' . $model['slug']] = swaapin_catalog_active_listing_count([$brand, $model], $catId);
                        }
                    }
                }
            } catch (Throwable $e) {
                // نادیده — کاتالوگ ممکن است مهاجرت نشده باشد.
            }
        }

        // ۴) فروشگاه‌ها
        try {
            $where = ['is_active = 1'];
            if (db_has_column('users', 'seller_type')) {
                $where[] = '(seller_type = "store" OR (store_name IS NOT NULL AND store_name != ""))';
            } else {
                $where[] = '(store_name IS NOT NULL AND store_name != "")';
            }
            $where[] = 'store_slug IS NOT NULL AND store_slug != ""';
            if (function_exists('store_not_blocked_sql')) {
                $where[] = store_not_blocked_sql('store_slug');
            }
            $shops = DB::fetchAll('SELECT id, store_slug FROM users WHERE ' . implode(' AND ', $where));
            $countByUser = [];
            $key = swaapin_real_listing_dedup_key_sql('l');
            foreach (DB::fetchAll(
                "SELECT l.user_id AS uid, COUNT(DISTINCT {$key}) AS n FROM listings l WHERE " . swaapin_real_listing_sql('l')
                . ' AND l.user_id IS NOT NULL GROUP BY l.user_id'
            ) as $r) {
                $countByUser[(int) $r['uid']] = (int) $r['n'];
            }
            foreach ($shops as $s) {
                $slug = (string) ($s['store_slug'] ?? '');
                if ($slug === '' || (function_exists('normalize_shop_slug') && normalize_shop_slug($slug) === '')) {
                    continue;
                }
                $out['/shop/' . $slug] = $countByUser[(int) ($s['id'] ?? 0)] ?? 0;
            }
        } catch (Throwable $e) {
            // نادیده
        }

        // ۵) لندینگ‌های معاوضه
        if (function_exists('swaapin_swap_landings_all') && function_exists('swaapin_swap_landing_url')
            && function_exists('swaapin_swap_landing_count')) {
            try {
                foreach (swaapin_swap_landings_all() as $row) {
                    $url  = swaapin_swap_landing_url($row);
                    $path = (string) parse_url($url, PHP_URL_PATH);
                    if ($path === '') {
                        continue;
                    }
                    $out[$path] = swaapin_swap_landing_count($row);
                }
            } catch (Throwable $e) {
                // نادیده
            }
        }

        return $out;
    }
}

/**
 * ثبت اسنپ‌شات روزانهٔ موجودی واقعی (UPSERT بر اساس تاریخ+مسیر).
 * @param array<string,int> $pathCounts
 * @return int تعداد ردیف‌های نوشته‌شده
 */
if (!function_exists('swaapin_inventory_record')) {
    function swaapin_inventory_record(array $pathCounts, ?string $date = null): int {
        swaapin_ensure_inventory_table();
        if (!swaapin_inventory_table_exists()) {
            return 0;
        }
        $date = $date ?: date('Y-m-d');
        $n = 0;
        foreach ($pathCounts as $path => $count) {
            $path = (string) $path;
            if ($path === '' || strlen($path) > 255) {
                continue;
            }
            try {
                DB::query(
                    'INSERT INTO seo_inventory_snapshots (snap_date, path, real_count) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE real_count = VALUES(real_count)',
                    [$date, $path, (int) $count]
                );
                $n++;
            } catch (Throwable $e) {
                if (function_exists('swapin_debug_log')) {
                    swapin_debug_log('inventory-record-failed', ['path' => $path, 'msg' => $e->getMessage()]);
                }
            }
        }
        return $n;
    }
}

/** آخرین موجودی واقعی ثبت‌شدهٔ هر مسیر: [path => ['real_count'=>int,'snap_date'=>string]]. */
if (!function_exists('swaapin_inventory_latest')) {
    function swaapin_inventory_latest(): array {
        if (!swaapin_inventory_table_exists()) {
            return [];
        }
        try {
            $rows = DB::fetchAll(
                'SELECT s.path, s.real_count, s.snap_date FROM seo_inventory_snapshots s
                 JOIN (SELECT path, MAX(snap_date) AS md FROM seo_inventory_snapshots GROUP BY path) t
                   ON t.path = s.path AND t.md = s.snap_date'
            );
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['path']] = [
                'real_count' => (int) $r['real_count'],
                'snap_date'  => (string) $r['snap_date'],
            ];
        }
        return $out;
    }
}

/**
 * تعداد روزهای «متوالی» اخیر که موجودی واقعی مسیر کمتر از آستانه بوده است.
 * از آخرین اسنپ‌شات به عقب شمرده می‌شود و با اولین روزِ ≥ آستانه متوقف می‌شود.
 */
if (!function_exists('swaapin_inventory_low_streak')) {
    function swaapin_inventory_low_streak(string $path, int $threshold, int $capDays = 180): int {
        if (!swaapin_inventory_table_exists() || $path === '') {
            return 0;
        }
        try {
            $rows = DB::fetchAll(
                'SELECT real_count FROM seo_inventory_snapshots WHERE path = ? ORDER BY snap_date DESC LIMIT ' . max(1, $capDays),
                [$path]
            );
        } catch (Throwable $e) {
            return 0;
        }
        $streak = 0;
        foreach ($rows as $r) {
            if ((int) $r['real_count'] >= $threshold) {
                break;
            }
            $streak++;
        }
        return $streak;
    }
}
