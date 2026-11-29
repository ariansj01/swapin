<?php
/**
 * repos/catalog.php — دسترسی به داده دسته‌بندی، شهر و آگهی (خواندن/جستجو/ثبت).
 * از توابع و قراردادهای هسته سایت استفاده می‌کند تا نتیجه با وب یکسان باشد.
 */

if (!function_exists('bot_public_clause')) {
    /** شرط نمایش عمومی آگهی (هم‌راستا با listing_public_sql). */
    function bot_public_clause(string $alias = 'l'): string
    {
        return "{$alias}.status = 'active' AND {$alias}.review_status = 'approved'";
    }
}

/* ─────────────────────────── دسته‌بندی ─────────────────────────── */

if (!function_exists('bot_category_roots')) {
    function bot_category_roots(): array
    {
        return DB::fetchAll(
            'SELECT id, name, parent_id FROM categories
             WHERE is_active = 1 AND (parent_id IS NULL OR parent_id = 0)
             ORDER BY sort_order ASC, name ASC'
        );
    }
}

if (!function_exists('bot_category_children')) {
    function bot_category_children(int $parentId): array
    {
        return DB::fetchAll(
            'SELECT id, name, parent_id FROM categories
             WHERE is_active = 1 AND parent_id = ?
             ORDER BY sort_order ASC, name ASC',
            [$parentId]
        );
    }
}

if (!function_exists('bot_category_get')) {
    function bot_category_get(int $id): ?array
    {
        return DB::fetch(
            'SELECT id, name, parent_id FROM categories WHERE id = ? AND is_active = 1 LIMIT 1',
            [$id]
        );
    }
}

/* ─────────────────────────── شهر ─────────────────────────── */

if (!function_exists('bot_city_valid')) {
    function bot_city_valid(string $name): bool
    {
        $name = trim($name);
        return $name !== '' && in_array($name, iran_cities(), true);
    }
}

if (!function_exists('bot_city_guess')) {
    /** تطبیق تقریبی نام شهر از ورودی کاربر. */
    function bot_city_guess(string $input): ?string
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }
        foreach (iran_cities() as $city) {
            if ($city === $input) {
                return $city;
            }
        }
        foreach (iran_cities() as $city) {
            if (mb_strpos($city, $input, 0, 'UTF-8') !== false || mb_strpos($input, $city, 0, 'UTF-8') !== false) {
                return $city;
            }
        }
        return null;
    }
}

/* ─────────────────────────── آگهی: جستجو ─────────────────────────── */

if (!function_exists('bot_listings_search')) {
    /**
     * جستجوی آگهی‌های عمومی.
     *
     * @param array $f category_id, city, price_min, price_max, q, trade_mode, exclude_id, sort
     */
    function bot_listings_search(array $f, int $page = 1, int $perPage = 12): array
    {
        $where = [bot_public_clause('l')];
        $params = [];

        if (!empty($f['category_id'])) {
            $ids = swaapin_category_descendant_ids((int) $f['category_id']);
            if ($ids) {
                $where[] = 'l.category_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                foreach ($ids as $cid) {
                    $params[] = $cid;
                }
            }
        }
        if (!empty($f['city'])) {
            $where[] = 'l.city = ?';
            $params[] = (string) $f['city'];
        }
        if (!empty($f['price_min'])) {
            $where[] = 'l.estimated_value >= ?';
            $params[] = (float) $f['price_min'];
        }
        if (!empty($f['price_max'])) {
            $where[] = 'l.estimated_value <= ?';
            $params[] = (float) $f['price_max'];
        }
        if (!empty($f['trade_mode']) && in_array($f['trade_mode'], ['swap', 'sell', 'both'], true)) {
            $where[] = 'l.listing_mode = ?';
            $params[] = $f['trade_mode'];
        }
        if (!empty($f['q'])) {
            $where[] = '(l.title LIKE ? OR l.description LIKE ? OR l.want_in_return LIKE ?)';
            $like = '%' . $f['q'] . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if (!empty($f['exclude_id'])) {
            $where[] = 'l.id <> ?';
            $params[] = (int) $f['exclude_id'];
        }

        $whereSql = implode(' AND ', $where);
        $orderBy = ($f['sort'] ?? 'new') === 'value' ? 'l.estimated_value DESC' : 'l.created_at DESC';

        $total = (int) (DB::fetch(
            "SELECT COUNT(*) AS c FROM listings l JOIN users u ON u.id = l.user_id WHERE $whereSql",
            $params
        )['c'] ?? 0);

        $pg = paginate($total, $perPage, $page);

        $rows = DB::fetchAll(
            "SELECT l.id, l.title, l.category_id, l.estimated_value, l.sell_price, l.listing_mode,
                    l.condition, l.city, l.created_at,
                    u.name AS seller_name, u.rating AS seller_rating,
                    c.name AS cat_name, c.slug AS cat_slug,
                    (SELECT filename FROM listing_images WHERE listing_id = l.id ORDER BY is_primary DESC, sort_order ASC LIMIT 1) AS thumb
               FROM listings l
               JOIN users u ON u.id = l.user_id
               JOIN categories c ON c.id = l.category_id
              WHERE $whereSql
              ORDER BY $orderBy
              LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, $pg['offset']])
        );

        return [
            'rows'  => $rows,
            'ids'   => array_map(fn($r) => (int) $r['id'], $rows),
            'total' => $total,
            'page'  => $pg['page'],
            'pages' => $pg['pages'],
        ];
    }
}

/* ─────────────────────────── آگهی: دریافت ─────────────────────────── */

if (!function_exists('bot_listing_get')) {
    function bot_listing_get(int $id, bool $publicOnly = true): ?array
    {
        $extra = $publicOnly ? ' AND ' . bot_public_clause('l') : '';
        return DB::fetch(
            "SELECT l.*, u.name AS seller_name, u.rating AS seller_rating, u.city AS seller_city,
                    c.name AS cat_name, c.slug AS cat_slug
               FROM listings l
               JOIN users u ON u.id = l.user_id
               JOIN categories c ON c.id = l.category_id
              WHERE l.id = ?$extra
              LIMIT 1",
            [$id]
        );
    }
}

if (!function_exists('bot_listing_images')) {
    function bot_listing_images(int $id): array
    {
        return DB::fetchAll(
            'SELECT filename FROM listing_images WHERE listing_id = ? ORDER BY is_primary DESC, sort_order ASC',
            [$id]
        );
    }
}

if (!function_exists('bot_listing_related')) {
    function bot_listing_related(int $id, int $categoryId, ?string $city, int $limit = 6): array
    {
        $where = [bot_public_clause('l'), 'l.id <> ?', 'l.category_id = ?'];
        $params = [$id, $categoryId];
        if (!empty($city)) {
            $where[] = 'l.city = ?';
            $params[] = $city;
        }
        $params[] = $limit;
        return DB::fetchAll(
            "SELECT l.id, l.title, l.estimated_value, l.sell_price, l.listing_mode, l.city, l.created_at,
                    (SELECT filename FROM listing_images WHERE listing_id = l.id ORDER BY is_primary DESC, sort_order ASC LIMIT 1) AS thumb
               FROM listings l
              WHERE " . implode(' AND ', $where) . "
              ORDER BY l.created_at DESC
              LIMIT ?",
            $params
        );
    }
}

/* ─────────────────────────── آگهی‌های من ─────────────────────────── */

if (!function_exists('bot_listings_mine')) {
    function bot_listings_mine(int $userId, int $limit = 10, int $offset = 0): array
    {
        return DB::fetchAll(
            "SELECT l.id, l.title, l.status, l.review_status, l.estimated_value, l.sell_price,
                    l.listing_mode, l.city, l.views, l.created_at,
                    (SELECT filename FROM listing_images WHERE listing_id = l.id ORDER BY is_primary DESC, sort_order ASC LIMIT 1) AS thumb
               FROM listings l
              WHERE l.user_id = ? AND l.status <> 'deleted'
              ORDER BY l.created_at DESC
              LIMIT ? OFFSET ?",
            [$userId, $limit, $offset]
        );
    }
}

if (!function_exists('bot_listings_mine_count')) {
    function bot_listings_mine_count(int $userId): int
    {
        return (int) (DB::fetch(
            "SELECT COUNT(*) AS c FROM listings WHERE user_id = ? AND status <> 'deleted'",
            [$userId]
        )['c'] ?? 0);
    }
}

/* ─────────────────────────── آگهی: ثبت و تغییر وضعیت ─────────────────────────── */

if (!function_exists('bot_listing_create')) {
    /**
     * ثبت آگهی از ربات. حداقل یک تصویر الزامی است.
     *
     * @param array $data title, category_id, want_category_id, description, condition,
     *                    estimated_value, sell_price, listing_mode, city, want_in_return
     * @return array{ok:bool,id?:int,error?:string}
     */
    function bot_listing_create(int $userId, array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $categoryId = (int) ($data['category_id'] ?? 0);

        if (mb_strlen($title) < 5) {
            return ['ok' => false, 'error' => 'عنوان باید حداقل ۵ کاراکتر باشد.'];
        }
        if (mb_strlen($title) > 200) {
            return ['ok' => false, 'error' => 'عنوان باید کمتر از ۲۰۰ کاراکتر باشد.'];
        }
        if ($categoryId <= 0 || !bot_category_get($categoryId)) {
            return ['ok' => false, 'error' => 'دسته‌بندی نامعتبر است.'];
        }
        if (mb_strlen($description) < 20) {
            return ['ok' => false, 'error' => 'توضیحات باید حداقل ۲۰ کاراکتر باشد.'];
        }

        $mode = (string) ($data['listing_mode'] ?? 'swap');
        if (!in_array($mode, ['swap', 'sell', 'both'], true)) {
            $mode = 'swap';
        }
        $sellPrice = (float) ($data['sell_price'] ?? 0);
        if (in_array($mode, ['sell', 'both'], true) && $sellPrice <= 0) {
            return ['ok' => false, 'error' => 'برای فروش، وارد کردن قیمت الزامی است.'];
        }
        if (!in_array($mode, ['sell', 'both'], true)) {
            $sellPrice = 0;
        }

        $row = [
            'user_id'          => $userId,
            'category_id'      => $categoryId,
            'want_category_id' => !empty($data['want_category_id']) ? (int) $data['want_category_id'] : null,
            'title'            => $title,
            'description'      => $description,
            'condition'        => in_array($data['condition'] ?? '', ['new', 'like_new', 'good', 'fair', 'poor'], true) ? $data['condition'] : 'good',
            'estimated_value'  => (float) ($data['estimated_value'] ?? 0),
            'want_in_return'   => trim((string) ($data['want_in_return'] ?? '')),
            'want_type'        => 'any',
            'listing_mode'     => $mode,
            'deal_type'        => $mode,
            'sell_price'       => $sellPrice,
            'needs_inspection' => 0,
            'city'             => !empty($data['city']) ? (string) $data['city'] : null,
            'status'           => 'active',
            'review_status'    => 'pending',
        ];
        $row = db_filter_row('listings', $row);

        try {
            $id = DB::insert('listings', $row);
        } catch (Throwable $e) {
            bot_error('listing_create_failed', ['msg' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'ثبت آگهی ناموفق بود. لطفاً بعداً تلاش کنید.'];
        }
        return ['ok' => true, 'id' => $id];
    }
}

if (!function_exists('bot_listing_add_images')) {
    /**
     * افزودن تصاویر ذخیره‌شده به آگهی.
     *
     * @param array<int,array> $files آرایه فایل‌های سازگار با upload_image (name, tmp_name, error, size)
     * @return int تعداد تصاویر ثبت‌شده
     */
    function bot_listing_add_images(int $listingId, array $files): int
    {
        $added = 0;
        foreach ($files as $file) {
            if ($added >= BOT_MAX_IMAGES) {
                break;
            }
            $filename = upload_image($file, 'listing');
            if ($filename) {
                DB::insert('listing_images', [
                    'listing_id' => $listingId,
                    'filename'   => $filename,
                    'is_primary' => $added === 0 ? 1 : 0,
                    'sort_order' => $added,
                ]);
                $added++;
            }
        }
        return $added;
    }
}

if (!function_exists('bot_listing_set_status')) {
    function bot_listing_set_status(int $listingId, int $userId, string $status): bool
    {
        if (!in_array($status, ['active', 'traded', 'expired', 'deleted'], true)) {
            return false;
        }
        $row = DB::fetch('SELECT id FROM listings WHERE id = ? AND user_id = ? LIMIT 1', [$listingId, $userId]);
        if (!$row) {
            return false;
        }
        DB::update('listings', ['status' => $status], 'id = ? AND user_id = ?', [$listingId, $userId]);
        return true;
    }
}

if (!function_exists('bot_listing_owner_id')) {
    function bot_listing_owner_id(int $listingId): ?int
    {
        $row = DB::fetch('SELECT user_id FROM listings WHERE id = ? LIMIT 1', [$listingId]);
        return $row ? (int) $row['user_id'] : null;
    }
}
