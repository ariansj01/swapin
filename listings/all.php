<?php
// SWAPIN_DIRECT_ALL_PHP_301
if (!defined('SKIP_301') && isset($_SERVER["REQUEST_URI"]) && preg_match("#^/listings/(?:all|all\.php)(?:/|\?|$)#", $_SERVER["REQUEST_URI"])) {
    $query = $_SERVER["QUERY_STRING"] ?? "";
    header("Location: /iran" . ($query ? "?" . $query : ""), true, 301);
    exit;
}
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/geo.php';
require_once __DIR__ . '/../includes/ai_category_keywords.php';

// کش صفحه (دسته/مکان) — فقط برای درخواست GET و بازدیدکنندهٔ بدون سشن (Googlebot).
page_cache_try_serve('category', 600);

$user = auth_user();

try {
    swaapin_ensure_category_tree();
} catch (Throwable $e) {
    swapin_debug_log('listings_all_cat_tree_skip', ['msg' => $e->getMessage()]);
}

// فیلترها
$search    = clean($_GET['q']          ?? '');
$catSlug   = clean($_GET['cat']        ?? '');
$cityFilter = clean($_GET['city']       ?? '');
$city      = $cityFilter ?: 'تهران';
$locMode   = clean($_GET['loc']        ?? '');
$nearbyCitiesRaw = clean($_GET['nearby_cities'] ?? '');
$nearbyCitiesList = ($locMode === 'nearby') ? parse_nearby_cities_param($nearbyCitiesRaw) : [];
$wantType  = clean($_GET['want']  ?? '');
$wantCatId = (int)($_GET['want_category_id'] ?? 0);
$dealType  = clean($_GET['deal_type'] ?? '');
$condition = clean($_GET['condition']  ?? '');
$pmin      = (int)($_GET['price_min']  ?? 0);
$pmax      = (int)($_GET['price_max']  ?? 0);
$sort      = in_array($_GET['sort'] ?? '', ['new','old','value']) ? $_GET['sort'] : 'new';
$page      = max(1, (int)($_GET['page'] ?? 1));
// مقدار خام page برای اعتبارسنجی (page=abc / page=0 / page=-1 / page[]=x → ۴۰۴)
$pageRaw   = array_key_exists('page', $_GET) ? (is_scalar($_GET['page']) ? (string) $_GET['page'] : '') : null;
$timeAgo   = in_array($_GET['time_ago'] ?? '', ['3h','12h','1d','3d','1w']) ? $_GET['time_ago'] : '';
// دکمهٔ «فقط معاوضه» (کارت A16.2 — بند ۴): فیلتر پارامتری ?deal=swap برای لندینگ ثبت‌نشده
$dealSwap  = (clean($_GET['deal'] ?? '') === 'swap');
// لندینگ «کارکرده» (سند — ساختار /{location}/{category}/used): همهٔ وضعیت‌های کارکرده.
// پرچم از روتر (category/index.php) ست می‌شود و آدرس تمیز مستقل (کانونیکال/ایندکس) دارد.
$used      = (clean($_GET['used'] ?? '') === '1');
// فیلتر «نو» (سند — ساختار /{location}/{category}/new): فقط آگهی‌های نو.
// لندینگ مستقل سئو نیست: همیشه noindex,follow و بدون کانونیکال اختصاصی/سایت‌مپ.
$newOnly   = !$used && (clean($_GET['new'] ?? '') === '1');
// فیلتر «آگهی‌های ویژه» (دکمهٔ مشاهده همهٔ بخش ویژهٔ خانه): ?promo=featured
$promoFilter = clean($_GET['promo'] ?? '');

if ($locMode === 'nearby' && $nearbyCitiesList === []) {
    $locMode = '';
    $nearbyCitiesRaw = '';
}

// فاز ۲: مکان ساختاریافته — /{location} و /{location}/{category} (بدون پیشوند /s/)
$locSlug    = clean($_GET['loc_slug'] ?? '');
$locRow     = $locSlug !== '' ? swaapin_location_by_slug($locSlug) : null;
$locName    = $locRow ? (string) $locRow['name'] : '';
$locCityNames    = [];
$locNeighborhood = '';
if ($locRow) {
    $locFilter       = swaapin_location_filter($locRow);
    $locCityNames    = $locFilter['cities'];
    $locNeighborhood = $locFilter['neighborhood'];
    if ($cityFilter === '') {
        $city = $locName;
    }
}

// لندینگ معاوضه (سند — بخش ۴): /list/swap، /list/swap-{cat}، /list/swap-{cat}-{model}، /list/swap-{X}-with-{Y}
$swapToken = clean($_GET['swap'] ?? '');
$swapInfo  = null;
if ($swapToken !== '' && function_exists('swaapin_swap_landing_resolve')) {
    $swapInfo = swaapin_swap_landing_resolve($swapToken);
    if ($swapInfo && !empty($swapInfo['category']) && $catSlug === '') {
        $catSlug = (string) $swapInfo['category']['slug'];
    }
}

// دسته‌بندی
$category = $catSlug ? DB::fetch('SELECT * FROM categories WHERE slug = ? AND is_active = 1', [$catSlug]) : null;
$catId    = $category ? (int)$category['id'] : null;
$catScopeIds = [];
if ($catId > 0) {
    $catScopeIds = swaapin_category_descendant_ids($catId);
}

// لندینگ معاوضه — strict routing (کارت A16.2 — بند ۳): فقط توکن ثبت‌شده در جدول
// `swap_landings` سرو می‌شود؛ لندینگ فقط از لیست کیورد تأییدشده ساخته می‌شود،
// نه از ترکیب خودکار فیلترها. توکن ثبت‌نشده/نامعتبر → ۴۰۴ (لندینگ وجود ندارد).
$swapLanding = null;
if ($swapToken !== '') {
    $swapRowLoc  = $locRow ? (string) $locRow['slug'] : 'iran';
    $swapLanding = ($swapInfo && function_exists('swaapin_swap_landing_find'))
        ? swaapin_swap_landing_find($swapRowLoc, $swapToken)
        : null;
    if ($swapLanding === null) {
        require __DIR__ . '/../404.php';
        exit;
    }
}

// برند/مدل/تیپ (سند — بخش ۱ و ۲): /{location}/{category}/{brand}[/{model}[/{trim}]]
$brandSlug    = clean($_GET['brand'] ?? '');
$modelSlug    = clean($_GET['model'] ?? '');
$trimSlug     = clean($_GET['trim']  ?? '');
$catalogChain = [];
if ($catId > 0 && $brandSlug !== '' && function_exists('swaapin_catalog_node')) {
    $bNode = swaapin_catalog_node($catId, 0, $brandSlug);
    if ($bNode) {
        $catalogChain[] = $bNode;
        if ($modelSlug !== '') {
            $mNode = swaapin_catalog_node($catId, (int) $bNode['id'], $modelSlug);
            if ($mNode) {
                $catalogChain[] = $mNode;
                if ($trimSlug !== '') {
                    $tNode = swaapin_catalog_node($catId, (int) $mNode['id'], $trimSlug);
                    if ($tNode) {
                        $catalogChain[] = $tNode;
                    }
                }
            }
        }
    }
}

// فیلتر متنی مدل برای لندینگ «swap-{category}-{model}» و مقصد «with-{Y}»
$swapModelName  = '';
$swapTargetName = '';
if ($swapInfo) {
    if (!empty($swapInfo['model'])) {
        $swapModelName = function_exists('swaapin_swap_model_name')
            ? (swaapin_swap_model_name((string) $swapInfo['model'], (int) $catId) ?: (string) $swapInfo['model'])
            : (string) $swapInfo['model'];
    }
    if (!empty($swapInfo['target_category'])) {
        $tcat = DB::fetch('SELECT name FROM categories WHERE slug = ? LIMIT 1', [(string) $swapInfo['target_category']]);
        $swapTargetName = $tcat ? (string) $tcat['name'] : '';
    } elseif (!empty($swapInfo['target_location']) && function_exists('swaapin_location_by_slug')) {
        $tloc = swaapin_location_by_slug((string) $swapInfo['target_location']);
        $swapTargetName = $tloc ? (string) $tloc['name'] : '';
    }
}

// ساخت شرط‌ها
// آگهی‌های «فقط فروش» در ویترین معاوضه نمایش داده نمی‌شوند؛ مقدار NULL/خالی معاوضه فرض می‌شود.
$whereClauses = [listing_public_sql('l'), "(l.listing_mode IS NULL OR l.listing_mode != 'sell')"];
$params       = [];

// قانون «فقط معاوضه» (کارت A16): هم در فیلتر پارامتری ?deal=swap روی صفحهٔ ویترین/دسته
// و هم در همهٔ لندینگ‌های /list/swap، آگهی‌های قابل معاوضه نمایش داده می‌شوند
// (حالت swap و «معاوضه یا فروش» both و مقدار خالی)؛ فقط آگهی‌های تک‌فروش کنار می‌روند.
// این هم‌ترازی جلوی ناپدیدشدن آگهی‌هایی را می‌گیرد که برچسب «معاوضه» دارند ولی مقدار
// listing_mode آن‌ها both یا خالی است.
if ($dealSwap || $swapInfo !== null) {
    $whereClauses[] = "(l.listing_mode IS NULL OR l.listing_mode = '' OR l.listing_mode IN ('swap','both'))";
}

$searchFilter = ['where' => '', 'where_params' => [], 'relevance' => '', 'relevance_params' => []];
if ($search) {
    $searchFilter = swaapin_search_filter($search, 'l', 'c');
    if ($searchFilter['where'] !== '') {
        $whereClauses[] = $searchFilter['where'];
        foreach ($searchFilter['where_params'] as $sp) { $params[] = $sp; }
    }
}
// فیلتر برند/مدل/تیپ (سند — بخش ۱ و ۲)
foreach ($catalogChain as $node) {
    if (!function_exists('swaapin_catalog_node_match_parts')) {
        continue;
    }
    // شرط مشترک با شمارنده/سایت‌مپ تا فهرست و آستانهٔ ایندکس همیشه یکسان بمانند.
    [$cparts, $cparams] = swaapin_catalog_node_match_parts($node, 'l');
    if ($cparts) {
        $whereClauses[] = '(' . implode(' OR ', $cparts) . ')';
        foreach ($cparams as $cp) {
            $params[] = $cp;
        }
    }
}
// لندینگ معاوضه — مدل خاص (سند — بخش ۴)
if ($swapModelName !== '') {
    $whereClauses[] = '(l.title LIKE ? OR l.listing_attrs LIKE ?)';
    $params[] = "%{$swapModelName}%";
    $params[] = "%{$swapModelName}%";
}
// لندینگ معاوضه — مقصد «with-{Y}» (سند — بخش ۴)
if ($swapTargetName !== '') {
    $whereClauses[] = 'l.want_in_return LIKE ?';
    $params[] = "%{$swapTargetName}%";
}
if (!empty($catScopeIds)) {
    $placeholders = implode(',', array_fill(0, count($catScopeIds), '?'));
    // قاعدهٔ جنرال: فیلتر دسته روی «برگ مؤثر» آگهی (subcategory_id یا category_id)
    // اعمال می‌شود تا آگهی در دستهٔ واقعیِ خودش دیده شود، نه ریشهٔ کهنه.
    $whereClauses[] = '(' . swaapin_listing_leaf_id_sql('l') . " IN ({$placeholders}))";
    foreach ($catScopeIds as $cid) { $params[] = (int)$cid; }
}
if ($locRow) {
    if (!empty($locCityNames)) {
        $locPlaceholders = implode(',', array_fill(0, count($locCityNames), '?'));
        $whereClauses[] = "l.city IN ({$locPlaceholders})";
        foreach ($locCityNames as $locCity) {
            $params[] = $locCity;
        }
    }
    if ($locNeighborhood !== '') {
        $whereClauses[] = 'l.neighborhood = ?';
        $params[] = $locNeighborhood;
    }
} elseif ($locMode === 'nearby' && $nearbyCitiesList !== []) {
    $cityPlaceholders = implode(',', array_fill(0, count($nearbyCitiesList), '?'));
    $whereClauses[] = "l.city IN ({$cityPlaceholders})";
    foreach ($nearbyCitiesList as $nearbyCity) {
        $params[] = $nearbyCity;
    }
} elseif ($city) {
    $isProvince = in_array($city, iran_provinces(), true);
    // اگر ورودی هم‌نام یک شهر باشد (مثل «تهران») اولویت به شهر داده می‌شود، نه کل استان
    $isCityName = $isProvince ? (bool) swaapin_location_by_name($city, 'city') : false;
    if ($isProvince && !$isCityName) {
        $provinceCities = iran_cities_by_province($city);
        if (!empty($provinceCities)) {
            $placeholders = implode(',', array_fill(0, count($provinceCities), '?'));
            $whereClauses[] = "l.city IN ($placeholders)";
            foreach ($provinceCities as $pc) {
                $params[] = $pc;
            }
        } else {
            $whereClauses[] = 'l.city = ?';
            $params[] = $city;
        }
    } else {
        $whereClauses[] = 'l.city = ?';
        $params[] = $city;
    }
}
if ($wantType) {
    $whereClauses[] = 'l.want_type = ?';
    $params[] = $wantType;
}
if ($wantCatId > 0) {
    $whereClauses[] = 'l.want_category_id = ?';
    $params[] = $wantCatId;
}
if ($dealType) {
    // منبع واحد حقیقت برای نوع معامله، ستون listing_mode است (ستون deal_type در اسکیما وجود ندارد).
    $whereClauses[] = 'l.listing_mode = ?';
    $params[] = $dealType;
}
if ($condition) {
    $whereClauses[] = 'l.condition = ?';
    $params[] = $condition;
}
// لندینگ «کارکرده»: فقط وضعیت‌های کارکرده (like_new/good/fair/poor) — سند «وضعیت کالا».
// وضعیت نامشخص (خالی/NULL) خودکار کارکرده حساب نمی‌شود و در این فهرست نیست.
if ($used) {
    $whereClauses[] = "l.condition IN ('like_new','good','fair','poor')";
}
// فیلتر «نو»: فقط آگهی‌های با وضعیت دقیقاً new.
if ($newOnly) {
    $whereClauses[] = "l.condition = 'new'";
}
// فیلتر قیمت روی «قیمت نمایشی» آگهی اعمال می‌شود: قیمت فروش (sell_price) در اولویت و در
// غیر آن ارزش تخمینی (estimated_value) — همان منطقی که در کارت و صفحهٔ جزئیات نمایش داده می‌شود.
// بازهٔ نامعتبر (حداکثر کوچک‌تر از حداقل) باعث خطای اعتبارسنجی می‌شود و هیچ فیلتری اعمال نمی‌گردد.
$priceRangeError = ($pmin > 0 && $pmax > 0 && $pmax < $pmin);
if (!$priceRangeError) {
    $priceExpr = '(CASE WHEN l.sell_price > 0 THEN l.sell_price ELSE l.estimated_value END)';
    if ($pmin > 0) {
        $whereClauses[] = "{$priceExpr} >= ?";
        $params[] = $pmin;
    }
    if ($pmax > 0) {
        $whereClauses[] = "{$priceExpr} <= ?";
        $params[] = $pmax;
    }
}
// فیلتر «آگهی‌های ویژه» (دکمهٔ مشاهده همهٔ بخش ویژهٔ خانه): همان تعریف بخش ویژهٔ صفحهٔ اصلی.
if ($promoFilter === 'featured') {
    $whereClauses[] = '(l.featured_until > NOW() OR l.bump_until > NOW() OR l.vip_until > NOW())';
}
if ($timeAgo) {
    $intervalMap = [
        '3h'  => '3 HOUR',
        '12h' => '12 HOUR',
        '1d'  => '1 DAY',
        '3d'  => '3 DAY',
        '1w'  => '7 DAY',
    ];
    $interval = $intervalMap[$timeAgo] ?? '3 HOUR';
    $whereClauses[] = "l.created_at >= DATE_SUB(NOW(), INTERVAL {$interval})";
}

$where   = 'WHERE ' . implode(' AND ', $whereClauses);
$orderBy = match($sort) {
    'old'   => listing_recency_order_sql('l', 'ASC'),
    'value' => 'l.estimated_value DESC, l.id DESC',
    default => listing_recency_order_sql('l', 'DESC'),
};
// رتبه‌بندی بر اساس تطبیق جستجو (عنوان > نام دسته > توضیحات)؛ مرتب‌سازی کاربر ثانویه می‌ماند.
if ($searchFilter['relevance'] !== '') {
    $orderBy = 'search_score DESC, ' . $orderBy;
}

// شمارش و دریافت داده
$totalRow = DB::fetch(
    "SELECT COUNT(*) AS c FROM listings l JOIN categories c ON c.id = l.category_id {$where}",
    $params
);
$total = (int)($totalRow['c'] ?? 0);

// موجودی واقعی صفحه برای «تصمیم ایندکس» (سند — تغییر ۱): آگهی seed و نسخه‌های تکراری
// یک فروشنده حذف/یک‌بار شمرده می‌شوند. آگهی تکمیلی سطح بالاتر (fallback) در این عدد نیست.
$realTotal = $total;
if (function_exists('swaapin_real_listing_sql') && function_exists('swaapin_real_listing_dedup_key_sql')) {
    $realWhereClauses    = $whereClauses;
    $realWhereClauses[0] = swaapin_real_listing_sql('l');
    try {
        $realRow = DB::fetch(
            'SELECT COUNT(DISTINCT ' . swaapin_real_listing_dedup_key_sql('l') . ') AS c
             FROM listings l JOIN categories c ON c.id = l.category_id WHERE ' . implode(' AND ', $realWhereClauses),
            $params
        );
        $realTotal = (int) ($realRow['c'] ?? 0);
    } catch (Throwable $e) {
        $realTotal = $total;
    }
}
$perPage = 16; // ۴ ردیف در دسکتاپ (۴ ستون در هر ردیف)
$pag = paginate($total, $perPage, $page);

// گارد صفحه‌بندی (کارت A10): صفحهٔ نامعتبر (page=0 / page=-1 / page=abc) یا صفحهٔ بعد از
// صفحهٔ آخر باید ۴۰۴ بدهد تا نسخهٔ تکراری با canonical سلف ساخته نشود. صفحهٔ ۲ فقط وقتی
// معتبر است که آگهی کافی برایش باشد.
if ($pageRaw !== null) {
    $pageInt   = (int) $pageRaw;
    $validPage = ($pageRaw !== '' && ctype_digit($pageRaw) && $pageInt >= 1);
    if (!$validPage || $pageInt > max(1, $pag['pages'])) {
        require __DIR__ . '/../404.php';
        exit;
    }
}

$selectCols = "l.*, u.name AS seller_name, u.rating AS seller_rating, u.city AS seller_city,
            c.name AS cat_name, c.slug AS cat_slug,
            wc.name AS want_cat_name,
            (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb";
$selectParams = [];
if ($searchFilter['relevance'] !== '') {
    $selectCols  .= ', (' . $searchFilter['relevance'] . ') AS search_score';
    $selectParams = $searchFilter['relevance_params'];
}
$listings = DB::fetchAll(
    "SELECT {$selectCols}
     FROM listings l
     JOIN users u ON u.id = l.user_id
     JOIN categories c ON c.id = " . swaapin_listing_leaf_id_sql('l') . "
     LEFT JOIN categories wc ON wc.id = l.want_category_id
     {$where}
     ORDER BY {$orderBy}
     LIMIT ? OFFSET ?",
    array_merge($selectParams, $params, [$perPage, $pag['offset']])
);
listing_card_prefetch($listings);

// Record the actual primary result count only after the search query succeeds.
// The browser uses the same opaque request ID for viewport impressions/clicks;
// a failed analytics write falls back to its observational search beacon.
if ($search !== '' && !behavior_is_bot() && !behavior_optout()) {
    try {
        $searchRequestId = bin2hex(random_bytes(16));
        $searchRecorded = false;
        $searchRecorded = behavior_log_events([[
            'event_type' => 'search',
            'category_id' => (int)($category['id'] ?? 0),
            'meta' => [
                'search_request_id' => $searchRequestId,
                'result_count' => $total,
            ],
        ]], $user ? (int)$user['id'] : null, behavior_anon_id(), true) > 0;
        $GLOBALS['swaapin_behavior_context'] = [
            'page_type' => 'listings',
            'search_active' => true,
            'search_request_id' => $searchRequestId,
            'search_recorded' => $searchRecorded,
        ];
    } catch (Throwable $e) {
        // Analytics must never interrupt a listing search.
    }
}

// دادهٔ نمایشی نقشه (لایهٔ JS): فقط آگهی‌های دارای مختصات. لینک آگهی‌ها بالاتر به‌صورت
// SSR در HTML آمده‌اند؛ این داده صرفاً برای رسم نشانگرها روی نقشه استفاده می‌شود.
$mapListings = [];
if ($total > 0) {
    $mapRows = DB::fetchAll(
        "SELECT l.id, l.title, l.latitude AS lat, l.longitude AS lng, l.estimated_value,
                (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb
         FROM listings l
         JOIN categories c ON c.id = " . swaapin_listing_leaf_id_sql('l') . "
         {$where}
         AND l.latitude IS NOT NULL AND l.longitude IS NOT NULL
         LIMIT 300",
        $params
    );
    foreach ($mapRows as $ml) {
        $mapListings[] = [
            'id'  => (int) $ml['id'],
            't'   => (string) $ml['title'],
            'lat' => (float) $ml['lat'],
            'lng' => (float) $ml['lng'],
            'v'   => (float) $ml['estimated_value'],
            'u'   => listing_url($ml),
            'img' => !empty($ml['thumb']) ? UPLOAD_URL . $ml['thumb'] : '',
        ];
    }
}

// متادیتا — طبق قوانین سئو سواَپین 
// الگو عنوان: معاوضه [عنوان] | در [شهر] | سواَپین  (حداکثر ۶۵ کاراکتر)
// الگو توضیحات: شامل دسته، شهر، عنوان و ارزش تخمینی (حداکثر ۱۶۰ کاراکتر)
// ── زنجیرهٔ بردکرامب (سند — بخش ۱۰): خانه › مکان › دسته › برند › مدل › تیپ ──
// آدرس هر سطح با مسیر کانونیکال صفحه یکسان است و به سطح بعد لینک می‌شود.
$locBase = $locRow ? rtrim(swaapin_location_url($locRow), '/') : rtrim(APP_URL, '/') . '/iran';
$catChainNames  = [];
$catChainCrumbs = [];
if ($category) {
    $chainSlugs = get_category_ancestors($category['slug']);
    foreach ($chainSlugs as $cs) {
        $crow = DB::fetch('SELECT name FROM categories WHERE slug = ? AND is_active = 1 LIMIT 1', [$cs]);
        if ($crow) {
            $catChainNames[]  = $crow['name'];
            $catChainCrumbs[] = ['name' => $crow['name'], 'url' => $locBase . '/' . rawurlencode($cs)];
        }
    }
}
$catDisplayName = !empty($catChainNames) ? implode(' › ', $catChainNames) : '';
// افزودن برند/مدل/تیپ به نام نمایشی و بردکرامب (سند — بخش ۱ و ۲)
$catalogBaseUrl = $locBase . ($category ? '/' . rawurlencode((string) $category['slug']) : '');
foreach ($catalogChain as $node) {
    $catalogBaseUrl  .= '/' . rawurlencode((string) $node['slug']);
    $catDisplayName   = ($catDisplayName !== '' ? $catDisplayName . ' › ' : '') . (string) $node['name'];
    $catChainCrumbs[] = ['name' => (string) $node['name'], 'url' => $catalogBaseUrl];
}

// ── فیلتر وضعیت کالا (سند): دو فیلتر «نو» و «کارکرده» — فقط برای دسته‌های کالا (نه خدمات) ──
// مسیر پایهٔ وضعیت = /{location}/{category}[/{brand}[/{model}[/{trim}]]] (بدون /used و /new).
// لندینگ /used فقط وقتی لینک داخلی می‌گیرد که طبق قواعد ایندکس واجد شرایط باشد؛ در غیر آن
// لینک با rel=nofollow رندر می‌شود تا کراول‌پذیر نباشد (سند — وضعیت کالا).
$statusBasePath       = '';
$usedLandingUrl       = '';
$newLandingUrl        = '';
$usedLandingIndexable = false;
if ($locRow && $category && !$swapInfo
    && function_exists('swaapin_category_is_goods') && swaapin_category_is_goods($category)) {
    $statusBasePath = rtrim($catalogBaseUrl, '/');
    $usedLandingUrl = $statusBasePath . '/used';
    $newLandingUrl  = $statusBasePath . '/new';
    // فقط صفحهٔ بدون فیلترِ دیگر (نه /new) وضعیت ایندکس لندینگ /used را تعیین می‌کند تا
    // ثبت «ایندکس‌شده» بر اساس شمارش ناقص (زیرمجموعهٔ فیلترشده) اشتباه نشود.
    $statusFiltersClean = !($search || $cityFilter !== '' || $locMode === 'nearby' || $wantType || $condition
        || $pmin > 0 || $pmax > 0 || $sort !== 'new' || $timeAgo !== '' || $dealSwap || $promoFilter !== '' || $newOnly);
    if ($statusFiltersClean && function_exists('seo_list_page_indexable')) {
        if ($used) {
            $usedLandingIndexable = seo_list_page_indexable($usedLandingUrl, $realTotal);
        } else {
            // شمارش آگهی‌های کارکردهٔ همین دامنه (مکان × دسته × برند/مدل) برای تصمیم ایندکس/لینک.
            // مبنای شمارش دقیقاً همان مبنای «موجودی واقعی» صفحه است ($whereClauses با شرط آگهی واقعی)
            // تا تصمیم ایندکس/سایت‌مپ با چیزی که صفحه واقعاً نمایش می‌دهد یکی بماند.
            $usedWhereClauses    = $whereClauses;
            $usedWhereClauses[0] = swaapin_real_listing_sql('l');
            $usedWhereClauses[]  = "l.condition IN ('like_new','good','fair','poor')";
            try {
                $usedCountRow = DB::fetch(
                    'SELECT COUNT(DISTINCT ' . swaapin_real_listing_dedup_key_sql('l') . ') AS c
                     FROM listings l JOIN categories c ON c.id = l.category_id WHERE ' . implode(' AND ', $usedWhereClauses),
                    $params
                );
                $usedLandingCount = (int) ($usedCountRow['c'] ?? 0);
            } catch (Throwable $e) {
                $usedLandingCount = 0;
            }
            $usedLandingIndexable = seo_list_page_indexable($usedLandingUrl, $usedLandingCount);
        }
    }
}

// زنجیرهٔ نهاییِ بردکرامب: خانه › مکان › دسته‌ها › برند/مدل
$breadcrumbItems = [['name' => 'خانه', 'url' => rtrim(APP_URL, '/') . '/']];
if ($locRow && (string) ($locRow['level'] ?? '') !== 'country' && function_exists('swaapin_location_breadcrumb_trail')) {
    foreach (swaapin_location_breadcrumb_trail($locRow) as $ancestorLoc) {
        $crumbName = (string) $ancestorLoc['name'];
        if ((string) ($ancestorLoc['level'] ?? '') === 'province') {
            // تمایز صفحهٔ استان از شهرِ هم‌نام (تهران / استان تهران)
            $crumbName = 'استان ' . $crumbName;
        }
        $breadcrumbItems[] = ['name' => $crumbName, 'url' => swaapin_location_url($ancestorLoc)];
    }
}
foreach ($catChainCrumbs as $crumb) {
    $breadcrumbItems[] = $crumb;
}
// لندینگ «کارکرده»: افزودن قلم پایانی به بردکرامب (مقصد جاری، بدون لینک به خودش)
if ($used) {
    $breadcrumbItems[] = ['name' => 'کارکرده', 'url' => null];
}
// فیلتر «نو»: قلم پایانی بردکرامب (فقط فیلتر نمایش، مقصد جاری و بدون لینک)
if ($newOnly) {
    $breadcrumbItems[] = ['name' => 'نو', 'url' => null];
}

// ── سئو: تایتل/H1/متا طبق شیت «قالب تایتل و H1» (کارت A15) ──
// قاعده‌ها: بدون «معاوضه» در صفحه‌های دسته؛ بدون زنجیره‌ی بردکرامب در تایتل؛
// صفحه‌ی سراسری (iran) بدون «در {مکان}»؛ {مکان} نام فارسی؛ بدون نام برند در انتهای تایتل؛
// هیچ تایتلی با «…» بریده نمی‌شود.
$isGlobalLoc   = ($locRow && (string) ($locRow['level'] ?? '') === 'country');
$locTitleName  = $locRow ? (string) $locRow['name'] : '';
// صفحه‌ی استان باید از صفحه‌ی شهرِ هم‌نامش جدا شود: «در استان تهران» در برابر «در تهران» (کارت A03.1)
if ($locRow && (string) ($locRow['level'] ?? '') === 'province' && $locTitleName !== '') {
    $locTitleName = 'استان ' . $locTitleName;
}
$cityTitleName = '';
if ($city !== '') {
    $cityLoc = swaapin_location_by_name($city, 'city')
        ?? swaapin_location_by_name($city, 'province')
        ?? swaapin_location_by_slug($city);
    $cityTitleName = $cityLoc ? (string) $cityLoc['name'] : $city;
}
if ($isGlobalLoc) {
    $locTitleName = '';
} elseif ($locTitleName === '' && $cityFilter !== '') {
    $locTitleName = $cityTitleName;
}
$locSuffix     = $locTitleName !== '' ? ' در ' . $locTitleName : '';
// نام دسته در Title/H1 از ستون مصوب «نام در تایتل» خوانده می‌شود؛ یعنی همان `name`
// همگام‌شده‌ی جدول categories از درخت دسته (swaapin_ensure_category_tree).
// استفاده از category_label() اینجا باعث بازنویسیِ نام مصوب با برچسب کوتاه UI می‌شد
// و تایتل والد «وسایل نقلیه» را با برگ «خودرو» یکسان می‌کرد.
$catTitleName  = $category ? trim((string) $category['name']) : '';
if ($catTitleName === '' && $category) {
    $catTitleName = category_label((string) $category['slug'], '');
}
$brandNodeName = isset($catalogChain[0]) ? trim((string) $catalogChain[0]['name']) : '';
$modelNodeName = isset($catalogChain[1]) ? trim((string) $catalogChain[1]['name']) : '';
$trimNodeName  = isset($catalogChain[2]) ? trim((string) $catalogChain[2]['name']) : '';

// ── سقف طول متادیتا (شیت «قالب Title، H1 و Meta Description صفحات سواپین»):
// Title ≤ ۶۰ و Description ≤ ۱۵۰ نویسه، پس از جای‌گذاری مقادیر و با احتساب فاصله/علائم.
// اگر خروجی بلند شد، «قالب کوتاه» استفاده می‌شود (حذف {مکان} از Title و حذف جمله‌ی
// جزئیات اختیاری از Description)؛ بریدن وسط کلمه یا جمله ممنوع است.
$fitMeta = static function (array $candidates, int $max): string {
    $first = '';
    foreach ($candidates as $cand) {
        $cand = trim((string) $cand);
        if ($cand === '') { continue; }
        if ($first === '') { $first = $cand; }
        if (mb_strlen($cand) <= $max) { return $cand; }
    }
    // اگر هیچ قالبی جا نشد، در مرز کلمه کوتاه می‌شود (بدون بریدن وسط کلمه و بدون «…»)
    return $first === '' ? '' : seo_clean_text($first, $max);
};

$title = '';
$h1    = '';
$desc  = '';
$catSlugForTitle = $category ? (string) $category['slug'] : '';
if ($used && $usedLandingIndexable) {
    // لندینگ «کارکرده» واجد شرایط ایندکس (ساختار /{location}/{category}/used):
    // تایتل/H1/متا/کانونیکال اختصاصی. لندینگ‌های /used فاقد شرایط، سئوی اختصاصی نمی‌گیرند
    // (به تایتل/متای صفحهٔ پایهٔ دسته برمی‌گردند) و همیشه noindex می‌مانند.
    $usedSubject = trim(
        $catTitleName
        . ($brandNodeName !== '' ? ' ' . $brandNodeName : '')
        . ($modelNodeName !== '' ? ' ' . $modelNodeName : '')
        . ($trimNodeName !== '' ? ' ' . $trimNodeName : '')
    );
    if ($usedSubject === '') { $usedSubject = 'کالا'; }
    $title = $fitMeta([
        'خرید و فروش ' . $usedSubject . ' کارکرده' . $locSuffix,
        'خرید و فروش ' . $usedSubject . ' کارکرده',
    ], 60);
    $h1    = 'آگهی‌های ' . $usedSubject . ' کارکرده' . $locSuffix;
    $desc  = $fitMeta([
        'آگهی‌های ' . $usedSubject . ' کارکرده' . $locSuffix . ' را ببینید؛ همهٔ موارد غیرنو با قیمت و مشخصات کامل.',
        'آگهی‌های ' . $usedSubject . ' کارکرده' . $locSuffix . ' را ببینید.',
    ], 150);
} elseif ($swapInfo) {
    // لندینگ معاوضه (کارت A16.2 — تایتل و H1 نهایی از پنل لندینگ‌ها قابل بازنویسی است)
    if ($swapLanding) {
        $title = swaapin_swap_landing_title($swapLanding);
        $h1    = swaapin_swap_landing_h1($swapLanding);
    } else {
        $title = 'معاوضه و مبادله کالا' . $locSuffix;
        $h1    = 'آگهی‌های معاوضه کالا' . $locSuffix;
    }
    $swapLabel = $catTitleName !== '' ? $catTitleName : $swapModelName;
    $desc = $fitMeta([
        $swapLabel !== ''
            ? 'آگهی‌های معاوضه ' . $swapLabel . $locSuffix . ' را مرور کنید و شرایط مبادله هر آگهی را بررسی کنید.'
            : 'آگهی‌های معاوضه کالا' . $locSuffix . ' را ببینید و شرایط مبادله پیشنهادی هر آگهی را بررسی کنید.',
    ], 150);
} elseif ($trimNodeName !== '' || $modelNodeName !== '') {
    // مدل یا تیپ (شیت — «قیمت و خرید {برند مدل تیپ} {مکان}»)
    $modelFull = trim($brandNodeName . ' ' . $modelNodeName . ' ' . $trimNodeName);
    $title = $fitMeta(['قیمت و خرید ' . $modelFull . $locSuffix, 'قیمت و خرید ' . $modelFull], 60);
    $h1    = 'آگهی‌های ' . $modelFull . $locSuffix;
    $desc  = $fitMeta([
        'آگهی‌های ' . $modelFull . $locSuffix . ' را مرور کنید و مشخصات و قیمت‌های اعلام‌شده را بررسی کنید.',
        'آگهی‌های ' . $modelFull . $locSuffix . ' را مرور کنید.',
    ], 150);
} elseif ($brandNodeName !== '') {
    // برند در یک دسته (شیت — «خرید و فروش {دسته} {برند} {مکان}»)
    $brandFull = trim($catTitleName . ' ' . $brandNodeName);
    $title = $fitMeta(['خرید و فروش ' . $brandFull . $locSuffix, 'خرید و فروش ' . $brandFull], 60);
    $h1    = 'آگهی‌های ' . trim($catTitleName . ' برند ' . $brandNodeName) . $locSuffix;
    $desc  = $fitMeta([
        'آگهی‌های ' . trim($catTitleName . ' برند ' . $brandNodeName) . $locSuffix . ' را ببینید و جزئیات مدل‌های موجود را بررسی کنید.',
        'آگهی‌های ' . trim($catTitleName . ' برند ' . $brandNodeName) . $locSuffix . ' را ببینید.',
    ], 150);
} elseif ($catTitleName !== '') {
    // دسته والد یا برگ + دسته‌های استثنا (شیت) — «معاوضه» در متادیتای دسته نمی‌آید
    if ($catSlugForTitle === 'apartment-rent' || $catSlugForTitle === 'villa-rent') {
        // اجاره آپارتمان یا ویلا
        $title = $fitMeta([$catTitleName . $locSuffix . '؛ آگهی‌های اجاره', $catTitleName . $locSuffix], 60);
        $h1    = 'آگهی‌های ' . $catTitleName . $locSuffix;
        $desc  = $fitMeta([
            'آگهی‌های ' . $catTitleName . $locSuffix . ' را مرور کنید و شرایط هر مورد را در صفحه آگهی ببینید.',
            'آگهی‌های ' . $catTitleName . $locSuffix . ' را مرور کنید.',
        ], 150);
    } elseif ($catSlugForTitle === 'jobs') {
        // استخدام
        $title = $fitMeta(['آگهی استخدام' . $locSuffix . '؛ فرصت‌های شغلی', 'آگهی استخدام' . $locSuffix], 60);
        $h1    = 'فرصت‌های شغلی' . $locSuffix;
        $desc  = $fitMeta([
            'آگهی‌های استخدام' . $locSuffix . ' را مرور کنید و شرایط و جزئیات هر فرصت شغلی را ببینید.',
            'آگهی‌های استخدام' . $locSuffix . ' را مرور کنید.',
        ], 150);
    } elseif ($catSlugForTitle === 'services') {
        // خدمات
        $title = $fitMeta(['خدمات' . $locSuffix . '؛ آگهی ارائه خدمات', 'خدمات' . $locSuffix], 60);
        $h1    = 'آگهی‌های خدمات' . $locSuffix;
        $desc  = $fitMeta([
            'آگهی‌های خدمات' . $locSuffix . ' را ببینید و جزئیات و شرایط ارائه هر خدمت را بررسی کنید.',
            'آگهی‌های خدمات' . $locSuffix . ' را ببینید.',
        ], 150);
    } else {
        // دسته عمومی
        $title = $fitMeta(['خرید و فروش ' . $catTitleName . $locSuffix, 'خرید و فروش ' . $catTitleName], 60);
        $h1    = 'آگهی‌های ' . $catTitleName . $locSuffix;
        $desc  = $fitMeta([
            'آگهی‌های خرید و فروش ' . $catTitleName . $locSuffix . ' را ببینید و جزئیات گزینه‌های موجود را بررسی کنید.',
            'آگهی‌های خرید و فروش ' . $catTitleName . $locSuffix . ' را ببینید.',
        ], 150);
    }
} elseif ($locMode === 'nearby' && !empty($nearbyCitiesList)) {
    $title = 'آگهی‌های خرید و فروش کالا در شهرهای نزدیک';
    $h1    = 'همه آگهی‌ها در شهرهای نزدیک';
    $desc  = 'آگهی‌های خرید و فروش کالا در شهرهای نزدیک را مرور کنید.';
} elseif ($isGlobalLoc) {
    // صفحه‌ی سراسری (iran) — بدون «در {مکان}» (شیت — همه شهرها)
    $title = 'آگهی‌های خرید و فروش کالا در سراسر ایران';
    $h1    = 'همه آگهی‌ها';
    $desc  = 'آگهی‌های خرید و فروش کالا در سراسر ایران را مرور کنید. دسته موردنظرتان را انتخاب کنید و جزئیات آگهی‌ها را ببینید.';
} else {
    // صفحه‌ی مکان — شهر یا استان (شیت — «شهر یا استان»)
    $title = 'آگهی‌های خرید و فروش کالا' . $locSuffix;
    $h1    = 'همه آگهی‌ها' . $locSuffix;
    $desc  = 'آگهی‌های خرید و فروش کالا' . $locSuffix . ' را مرور کنید. دسته موردنظرتان را انتخاب کنید و جزئیات آگهی‌ها را ببینید.';
}

// جستجو و فیلترهای noindex: Title سئویی اختصاصی یا Meta Description تولید نمی‌شود؛
// همان تایتل/توضیحات صفحه‌ی پایه (مکان/دسته) استفاده می‌شود و فقط برای کاربر است.

// صفحه‌بندی (شیت — «{موضوع کوتاه صفحه}؛ صفحه {n}»؛ H1 بدون تغییر می‌ماند)
if ($page > 1) {
    $pageNo    = fmt_num($page);
    $baseTitle = $title;
    $title = $fitMeta([$baseTitle . '؛ صفحه ' . $pageNo, $baseTitle], 60);
    $desc  = $fitMeta([
        'صفحه ' . $pageNo . ' از ' . $baseTitle . '. آگهی‌ها یا مطالب همین صفحه را مرور کنید.',
        'صفحه ' . $pageNo . ' از ' . $baseTitle . '.',
    ], 150);
}

// Canonical: بدون پارامترها؛ صفحه‌بندی Self-canonical (طبق سند پارامترها و صفحه‌بندی)
$categorySlugPath = trim((string)($_GET['slug_path'] ?? ''), '/');
$requestCanonicalPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);

if ($locRow) {
    // صفحه مکان: کانونیکال به آدرس تمیز /{location}[/{category}[/{brand}[/{model}[/{trim}]]]]
    $baseCanonical = swaapin_location_url($locRow);
    if ($category) {
        $baseCanonical .= '/' . $category['slug'];
    }
    foreach ($catalogChain as $node) {
        $baseCanonical .= '/' . $node['slug'];
    }
    // لندینگ «کارکرده»: کانونیکال مستقل /{location}/{category}[/…]/used (سند — لندینگ اختصاصی)
    if ($used) {
        $baseCanonical .= '/used';
    }
} elseif ($categorySlugPath !== '' && $requestCanonicalPath !== '') {
    $baseCanonical = APP_URL . rtrim($requestCanonicalPath, '/');
} else {
    $baseCanonical = APP_URL . '/iran';
}
// فیلترهای پارامتری (sort/q/min_price/city/...) → noindex,follow و کانونیکال به صفحه بدون پارامتر.
// فیلتر «نو» (/new) همیشه فیلتر است: noindex,follow و کانونیکال به صفحهٔ پایه (صفحهٔ دسته).
$hasOtherFilters = $search || $cityFilter !== '' || $locMode === 'nearby' || $wantType || $condition
    || $pmin > 0 || $pmax > 0 || $sort !== 'new' || $timeAgo !== '' || $dealSwap || $promoFilter !== ''
    || $newOnly;
if (!$locRow && $category && !$hasOtherFilters && empty($catalogChain)) {
    $baseCanonical = category_url($category['slug']);
}
// لندینگ معاوضه — کانونیکال اختصاصی (سند — بخش ۴)
if ($swapInfo) {
    $swapBase = $locRow ? rtrim(swaapin_location_url($locRow), '/') : APP_URL;
    $baseCanonical = $swapBase . '/list/' . $swapInfo['token'];
}
$canonical = $baseCanonical;
if (!$hasOtherFilters && $page > 1) {
    // صفحه‌بندی Self-canonical: هر صفحه به خودش اشاره می‌کند، نه به صفحه اول
    $canonical = rtrim($baseCanonical, '/') . '?page=' . $page;
}
// لندینگ /used فاقد شرایط ایندکس: کانونیکال مستقل ندارد و به صفحهٔ پایهٔ دسته اشاره می‌کند
// (همیشه noindex,follow؛ لینک داخلی کراول‌پذیر و ورود به سایت‌مپ هم ندارد).
if ($used && !$usedLandingIndexable && $statusBasePath !== '') {
    $canonical = $statusBasePath;
}

// مسیر تمیز جاری (بدون پارامتر) برای ساخت لینک‌های جستجو/فیلتر — طبق ساختار فاز ۲.
// مکان و دسته از خودِ مسیر گرفته می‌شود؛ دیگر پارامتر ?city=/?cat= تولید نمی‌شود.
$cleanPath = APP_URL . '/iran';
if ($locRow) {
    $cleanPath = swaapin_location_url($locRow);
    if ($category) { $cleanPath .= '/' . $category['slug']; }
    foreach ($catalogChain as $node) { $cleanPath .= '/' . $node['slug']; }
    if ($used) { $cleanPath .= '/used'; }
    elseif ($newOnly) { $cleanPath .= '/new'; }
} elseif ($category) {
    $cleanPath = category_url($category['slug']);
}
// قاعدهٔ ضد-تکرار صفحهٔ استان+دسته (سند — بخش ۳ و ۷):
// اگر همهٔ آگهی‌های فعال استان در یک دسته در یک شهر متمرکز باشند و سایر شهرها
// مجموعاً کمتر از ۶ آگهی یکتا داشته باشند، صفحهٔ استان تکرارِ صفحهٔ آن شهر است و
// noindex می‌ماند؛ با رسیدن سایر شهرها به ≥۶ آگهی یکتا این مانع برداشته می‌شود.
$provinceDuplicate = false;
if (!$hasOtherFilters && !$swapModelName && $category && $locRow
    && (string) ($locRow['level'] ?? '') === 'province'
    && !empty($locCityNames) && !empty($catScopeIds)
    && function_exists('seo_province_category_city_counts')
    && function_exists('seo_province_duplicate_blocked')) {
    $cityCounts = seo_province_category_city_counts($locCityNames, $catScopeIds);
    $alreadyIndexed = function_exists('seo_page_indexed_at') && seo_page_indexed_at($baseCanonical) !== null;
    $provinceDuplicate = seo_province_duplicate_blocked($cityCounts) && !$alreadyIndexed;
}
// قاعده حداقل ۶ آگهی فعال برای ایندکس صفحات مکان/دسته/برند/مدل (سند — بخش ۷)
// لندینگ معاوضه: وضعیت ایندکس از ردیف پنل (index/noindex/auto) تعیین می‌شود.
$pageIndexable = null;
if ($swapLanding && function_exists('swaapin_swap_landing_indexable')) {
    $pageIndexable = swaapin_swap_landing_indexable($swapLanding);
    if ($pageIndexable && function_exists('swaapin_swap_landing_mark_indexed')) {
        swaapin_swap_landing_mark_indexed($swapLanding, $realTotal);
    }
} elseif (!$provinceDuplicate && !$hasOtherFilters && !$swapModelName && ($locRow || $category) && function_exists('seo_list_page_indexable')) {
    $pageIndexable = seo_list_page_indexable($baseCanonical, $realTotal);
}
$robotsMeta = ($hasOtherFilters || $provinceDuplicate || $pageIndexable === false) ? 'noindex, follow' : null;

// بخش ۱۰: آگهی‌های جایگزین در صفحات کم‌آگهی (رندر سمت سرور؛ بدون تغییر URL/Title/H1)
$fallbackTitle    = '';
$fallbackListings = [];
// فقط زمانی نمایش داده می‌شود که صفحه آگهی نداشته باشد یا کمتر از ۳ آگهی فعال داشته باشد
if ($page === 1 && !$hasOtherFilters && $total < 3
    && function_exists('swaapin_fallback_listings')) {
    $shownIds = array_map(static fn($l) => (int) $l['id'], $listings);
    // پر کردن بخش «سایر آگهی‌ها»: حداکثر ۸ آگهی (۲ ردیف در دسکتاپ)
    $need = 8;
    $fb = swaapin_fallback_listings($locRow, $category, $shownIds, $need);
    $fallbackListings = $fb['rows'];
    $fallbackTitle    = $fb['title'];
}

// سپر Soft 404 (کارت A16.2): لندینگ معاوضه‌ای که نه آگهی دارد و نه محتوای جایگزین، ۴۰۴ می‌شود.
if ($swapLanding && $total === 0 && empty($fallbackListings)) {
    require __DIR__ . '/../404.php';
    exit;
}

// BreadcrumbList — تقویت درک گوگل از ساختار (خانه › مکان › دسته › برند › مدل)
$jsonLd = [];
$bcItems = $breadcrumbItems;
if (count($bcItems) > 1 && !$hasOtherFilters) {
    // صفحهٔ جاری (آخرین قلم) در حالت صفحهٔ کانونیکال به خودش لینک نمی‌شود
    $bcItems[count($bcItems) - 1]['url'] = null;
}
if (count($bcItems) > 1) {
    $jsonLd[] = seo_json_ld_breadcrumbs($bcItems);
}

render_head($title, $desc, [
  'canonical' => $canonical,
  'og_type'   => 'website',
  'og_image'  => APP_URL . '/src/img/heropng.png',
  'json_ld'   => $jsonLd,
  'robots'    => $robotsMeta,
  'body_class' => 'page-listings',
]);
render_navbar($user);
?>
<style>
.breadcrumb-nav{display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:.8125rem;margin-bottom:14px;color:var(--text-muted)}
.breadcrumb-nav a{color:inherit;text-decoration:none}
.breadcrumb-nav a:hover{color:var(--primary);text-decoration:underline}
.breadcrumb-nav__sep{opacity:.6}
.breadcrumb-nav [aria-current="page"]{color:var(--text-muted);font-weight:600}
.all-listings-related-links{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.all-listings-map{margin-bottom:32px}
#listings-map{height:480px;width:100%;border-radius:12px;overflow:hidden;border:1px solid var(--border);z-index:1}
.map-marker-popup img{width:100%;height:90px;object-fit:cover;border-radius:8px;margin-bottom:6px}
.map-marker-popup strong{font-size:.875rem}
.map-marker-popup a{color:var(--primary);font-weight:600}
@media(max-width:768px){#listings-map{height:320px}}
</style>

<main class="section-sm">
  <!-- H1 بالای همه سکشن‌ها (الزام سئو — اولین هدینگ صفحه) -->
  <div class="container filter-allpage-container">
    <header class="all-listings-results__header d-flex align-center mb-5">
      <h1 class="all-listings-results__title">
        <?= h($h1 !== '' ? $h1 : $title) ?>
      </h1>
      <!-- <span class="badge badge-primary"><?= fmt_num($total) ?> آگهی</span> -->
    </header>
    <?php if (!empty($mapListings)): ?>
    <!-- نمای نقشه در دسکتاپ (کارت Q19): لایهٔ نمایشی JS — آدرس صفحه تغییر نمی‌کند و پارامتر کراولی اضافه نمی‌شود -->
    <!-- <div class="all-listings-map-toggle d-none d-lg-flex mb-4">
      <button type="button" class="js-toggle-listings-map btn btn-outline"
              aria-expanded="false" aria-controls="listings-map-wrap">
        <i class="bi bi-map"></i> نمایش روی نقشه
      </button>
    </div> -->
    <?php endif; ?>

    <!-- نوار ابزار موبایل: فیلترها | نمایش روی نقشه | مرتب‌سازی -->
    <div class="all-listings-toolbar d-lg-none mb-4">
      <button type="button" id="open-filter-modal" class="all-listings-toolbar__btn">
        <i class="bi bi-funnel" aria-hidden="true"></i> فیلترها
      </button>
      <?php if (!empty($mapListings)): ?>
      <button type="button" class="js-toggle-listings-map all-listings-toolbar__btn"
              aria-expanded="false" aria-controls="listings-map-wrap">
        <i class="bi bi-map" aria-hidden="true"></i> نمایش روی نقشه
      </button>
      <?php endif; ?>
      <button type="button" id="open-sort-sheet" class="all-listings-toolbar__btn"
              aria-expanded="false" aria-controls="sort-sheet" aria-haspopup="dialog">
        <i class="bi bi-arrow-down-up" aria-hidden="true"></i> مرتب‌سازی
      </button>
    </div>
  </div>

  <!-- شیت مرتب‌سازی (موبایل) -->
  <div id="sort-sheet-overlay" class="sort-sheet-overlay d-lg-none"></div>
  <div id="sort-sheet" class="sort-sheet d-lg-none" aria-label="مرتب‌سازی">
    <div class="sort-sheet__handle" aria-hidden="true"></div>
    <p class="sort-sheet__title">مرتب‌سازی</p>
    <?php
    $sortOptions = ['new' => 'جدیدترین', 'old' => 'قدیمی‌ترین', 'value' => 'بالاترین ارزش'];
    $sortBaseParams = array_filter([
        'q'             => $search !== '' ? $search : null,
        'loc'           => $locMode === 'nearby' ? 'nearby' : null,
        'nearby_cities' => $locMode === 'nearby' && $nearbyCitiesRaw !== '' ? $nearbyCitiesRaw : null,
        'want'          => $wantType !== '' ? $wantType : null,
        'condition'     => $condition !== '' ? $condition : null,
        'price_min'     => $pmin > 0 ? $pmin : null,
        'price_max'     => $pmax > 0 ? $pmax : null,
        'time_ago'      => $timeAgo !== '' ? $timeAgo : null,
    ]);
    foreach ($sortOptions as $sv => $sl):
        $sp = $sortBaseParams;
        if ($sv !== 'new') { $sp['sort'] = $sv; }
        $sq = http_build_query($sp);
    ?>
    <a class="sort-sheet__option<?= $sort === $sv ? ' is-active' : '' ?>" rel="nofollow"
       href="<?= h($cleanPath . ($sq !== '' ? '?' . $sq : '')) ?>"><?= h($sl) ?></a>
    <?php endforeach; ?>
  </div>

  <?php if (!empty($mapListings)): ?>
  <div class="container">
    <div id="listings-map-wrap" class="all-listings-map" hidden>
      <div id="listings-map"></div>
    </div>
  </div>
  <?php endif; ?>

  <div class="container all-listings-layout">
    <!-- Filter Modal Overlay (Mobile Only) -->
    <div id="filter-modal-overlay" class="filter-modal-overlay"></div>

    <?php ob_start(); // سکشن سایدبار در خروجی HTML بعد از سکشن لیست آگهی‌ها چاپ می‌شود (الزام ساختار سئو) ?>
    <!-- Sidebar / Filter Modal -->
    <aside aria-label="فیلترها" class="all-listings-sidebar" id="filter-modal" style="width: 85%;">
      <!-- Close Button (Mobile Only) -->
      <div class="filter-modal-header d-flex justify-between align-center d-lg-none mb-4">
        <p style="margin:0;font-size:1.5rem;font-weight:700;color:var(--text-primary)">فیلترها</p>
        <button type="button" id="close-filter-modal" class="btn btn-ghost" aria-label="بستن فیلترها">
          <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
      </div>
      <div class="card all-listings-filter-card">
        <!-- جستجو -->
        <div class="mb-5">
          <label class="fs-xs" for="q">جستجو در آگهی‌ها</label>
          <form method="GET" action="<?= APP_URL ?>/iran" class="d-flex gap-2 align-center">
            <input type="hidden" name="loc" value="<?= h($locMode) ?>">
            <input type="hidden" name="nearby_cities" value="<?= h($nearbyCitiesRaw) ?>">
            <input type="hidden" name="want" value="<?= h($wantType) ?>">
            <input type="hidden" name="condition" value="<?= h($condition) ?>">
            <input type="hidden" name="price_min" value="<?= $pmin > 0 ? (int)$pmin : '' ?>">
            <input type="hidden" name="price_max" value="<?= $pmax > 0 ? (int)$pmax : '' ?>">
            <input type="hidden" name="sort" value="<?= h($sort) ?>">
            <input type="hidden" name="time_ago" value="<?= h($timeAgo) ?>">
            <div class="flex-1 position-relative">
              <input type="search" id="q" name="q" class="form-control" value="<?= h($search) ?>" placeholder="جستجوی کالا..." dir="rtl">
            </div>
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-search"></i> جستجو
            </button>
          </form>
        </div>

        <?php
        // لینک‌ساز جستجو با حفظ فیلترهای فعلی — روی همان مسیر تمیز (بدون پارامتر ?city=/?cat=)
        $buildSearchLink = function (string $kw) use ($cleanPath, $locMode, $nearbyCitiesRaw, $wantType, $condition, $pmin, $pmax, $sort, $timeAgo): string {
            $params = array_filter([
                'q'              => $kw,
                'loc'            => $locMode === 'nearby' ? 'nearby' : null,
                'nearby_cities'  => $locMode === 'nearby' && $nearbyCitiesRaw !== '' ? $nearbyCitiesRaw : null,
                'want'           => $wantType !== '' ? $wantType : null,
                'condition'      => $condition !== '' ? $condition : null,
                'price_min'      => $pmin > 0 ? $pmin : null,
                'price_max'      => $pmax > 0 ? $pmax : null,
                'sort'           => $sort !== 'new' ? $sort : null,
                'time_ago'       => $timeAgo !== '' ? $timeAgo : null,
            ]);
            $qs = http_build_query($params);
            return $cleanPath . ($qs !== '' ? '?' . $qs : '');
        };

        if ($category):
            // جستجوی هوشمند: کلیدواژه‌های پیشنهادی هوش مصنوعی بر اساس آگهی‌های همین دسته
            aick_render_sidebar($category, $cleanPath, [
                'loc'           => $locMode === 'nearby' ? 'nearby' : null,
                'nearby_cities' => $locMode === 'nearby' ? $nearbyCitiesRaw : null,
                'want'          => $wantType,
                'condition'     => $condition,
                'price_min'     => $pmin > 0 ? $pmin : null,
                'price_max'     => $pmax > 0 ? $pmax : null,
                'sort'          => $sort !== 'new' ? $sort : null,
                'time_ago'      => $timeAgo,
            ], $usedLandingIndexable);
        else:
            // حالت بدون دسته: جستجوهای مرتبط آماده
            $relatedKeywords = [
                'موبایل', 'سامسونگ', 'آیفون', 'لپ تاپ', 'پلی استیشن',
                'تبلت', 'ساعت هوشمند', 'هدفون', 'دوربین', 'دوچرخه',
                'کنسول بازی', 'تلویزیون', 'یخچال', 'مبل', 'فرش',
            ];
            $relatedKeywords = array_values(array_unique($relatedKeywords));
        ?>
        <div class="related-searches">
          <p class="all-listings-sidebar__subtitle" style="margin-top:0"><i class="bi bi-search-heart"></i> جستجوهای مرتبط</p>
          <div class="related-searches__chips">
            <?php foreach ($relatedKeywords as $kw): ?>
            <a href="<?= h($buildSearchLink($kw)) ?>" class="filter-chip" rel="nofollow"><?= h($kw) ?></a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <p class="all-listings-sidebar__title">دسته‌بندی‌ها</p>
        <?php
        $allTopCats = DB::fetchAll('SELECT * FROM categories WHERE (parent_id IS NULL OR parent_id = 0) AND is_active = 1 ORDER BY sort_order');
        $activeChainIds = [];
        if ($catId > 0) {
            $activeChainIds = swaapin_category_descendant_ids($catId);
            $activeChainIds[] = $catId;
            $up = $catId;
            $s = 15;
            while ($up > 0 && $s-- > 0) {
                $parent = DB::fetch('SELECT id, parent_id FROM categories WHERE id = ? LIMIT 1', [$up]);
                if (!$parent) break;
                $activeChainIds[] = (int)$parent['id'];
                $pid = (int)($parent['parent_id'] ?? 0);
                if ($pid <= 0) break;
                $up = $pid;
            }
        }
        $buildFilterLink = function (string $slug) use ($locRow, $search, $locMode, $nearbyCitiesRaw, $wantType, $condition, $pmin, $pmax, $sort, $timeAgo): string {
            // آدرس تمیز دسته با حفظ مکانِ جاری: /{location}/{category} (بدون پارامتر ?city=/?cat=)
            $baseCatUrl = $locRow
                ? rtrim(swaapin_location_url($locRow), '/') . '/' . $slug
                : category_url($slug);
            $hasOtherFilters = $search || $locMode === 'nearby' || $wantType || $condition || $pmin > 0 || $pmax > 0 || $sort !== 'new' || $timeAgo !== '';
            if ($hasOtherFilters) {
                $params = array_filter([
                    'q' => $search !== '' ? $search : null,
                    'loc' => $locMode === 'nearby' ? 'nearby' : null,
                    'nearby_cities' => $locMode === 'nearby' && $nearbyCitiesRaw !== '' ? $nearbyCitiesRaw : null,
                    'want' => $wantType !== '' ? $wantType : null,
                    'condition' => $condition !== '' ? $condition : null,
                    'price_min' => $pmin > 0 ? $pmin : null,
                    'price_max' => $pmax > 0 ? $pmax : null,
                    'sort' => $sort !== 'new' ? $sort : null,
                    'time_ago' => $timeAgo !== '' ? $timeAgo : null,
                ]);
                $qs = http_build_query($params);
                return $baseCatUrl . ($qs !== '' ? '?' . $qs : '');
            }
            return $baseCatUrl;
        };
        ?>
        <div class="all-listings-categories cat-tree">
          <div class="cat-tree__item cat-tree__item--root">
            <a href="<?= APP_URL ?>/iran" class="cat-tree__link <?= $catSlug === '' ? 'is-active' : '' ?>"><i class="bi bi-grid"></i> همه دسته‌بندی‌ها</a>
          </div>
          <?php foreach ($allTopCats as $tc):
              $tcId = (int)$tc['id'];
              $tcSlug = (string)$tc['slug'];
              $topActive = $catSlug === $tcSlug;
              $hasActiveInside = in_array($tcId, $activeChainIds, true) || $topActive;
              $l2 = DB::fetchAll('SELECT * FROM categories WHERE parent_id = ? AND is_active = 1 ORDER BY sort_order, id', [$tcId]);
              $class = 'cat-tree__item' . ($hasActiveInside ? ' is-open' : '');
          ?>
          <div class="<?= $class ?>">
            <a href="<?= $buildFilterLink($tcSlug) ?>" class="cat-tree__link cat-tree__link--parent <?= $topActive ? 'is-active' : '' ?>">
              <?php if (!empty($l2)): ?><span class="cat-tree__toggle"><i class="bi bi-chevron-left"></i></span><?php endif; ?>
              <i class="<?= h($tc['icon']) ?>"></i> <?= h(category_label($tcSlug, $tc['name'])) ?>
            </a>
            <?php if (!empty($l2)): ?>
            <div class="cat-tree__sub">
              <?php foreach ($l2 as $lc):
                  $lcId = (int)$lc['id'];
                  $lcActive = ($catSlug === (string)$lc['slug']) || in_array($lcId, $activeChainIds, true);
                  $l3 = DB::fetchAll('SELECT * FROM categories WHERE parent_id = ? AND is_active = 1 ORDER BY sort_order, id', [$lcId]);
                  $class2 = 'cat-tree__item' . ($lcActive ? ' is-open' : '');
              ?>
              <div class="<?= $class2 ?>">
                <a href="<?= $buildFilterLink((string)$lc['slug']) ?>" class="cat-tree__link cat-tree__link--l2 <?= ($catSlug === (string)$lc['slug']) ? 'is-active' : '' ?>">
                  <?php if (!empty($l3)): ?><span class="cat-tree__toggle"><i class="bi bi-chevron-left"></i></span><?php endif; ?>
                  <?= h(category_label((string)$lc['slug'], $lc['name'])) ?>
                </a>
                <?php if (!empty($l3)): ?>
                <div class="cat-tree__sub">
                  <?php foreach ($l3 as $gc): ?>
                  <div class="cat-tree__item">
                    <a href="<?= $buildFilterLink((string)$gc['slug']) ?>" class="cat-tree__link cat-tree__link--l3 <?= ($catSlug === (string)$gc['slug']) ? 'is-active' : '' ?>">
                      <?= h(category_label((string)$gc['slug'], $gc['name'])) ?>
                    </a>
                  </div>
                  <?php endforeach; ?>
                </div>
                <?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>

        <p class="all-listings-sidebar__subtitle">فیلترهای دیگر</p>
        <form method="GET" action="<?= h($cleanPath) ?>" class="all-listings-filters" id="all-listings-filters">
          <?php if ($search): ?><input type="hidden" name="q" value="<?= h($search) ?>"><?php endif; ?>
          <input type="hidden" name="nearby_cities" id="nearby-cities" value="<?= h($nearbyCitiesRaw) ?>">
          <input type="hidden" name="time_ago" value="<?= h($timeAgo) ?>">

          <label class="fs-xs" for="loc-mode">مکان</label>
          <select id="loc-mode" name="loc" class="form-control">
            <option value="" <?= $locMode !== 'nearby' ? 'selected' : '' ?>>همه شهرها</option>
            <option value="nearby" <?= $locMode === 'nearby' ? 'selected' : '' ?>>شهرهای اطراف من 📍</option>
          </select>
          <div id="loc-filter-alert" class="alert alert-warning mt-2" role="alert" hidden></div>
          <?php if ($locMode === 'nearby' && $nearbyCitiesList !== []): ?>
          <p class="fs-xs text-muted mt-2 mb-0">
            <i class="bi bi-geo-alt"></i>
            نمایش آگهی‌های: <?= h(implode('، ', array_slice($nearbyCitiesList, 0, 5))) ?><?= count($nearbyCitiesList) > 5 ? ' و ...' : '' ?>
          </p>
          <?php endif; ?>

          <label class="fs-xs" for="city">شهر</label>
          <select id="city" name="city" class="form-control" <?= $locMode === 'nearby' ? 'disabled' : '' ?>>
            <option value="">همه شهرها</option>
            <?= render_city_options($city) ?>
          </select>

          <label class="fs-xs" for="want">نوع معامله</label>
          <select id="want" name="want" class="form-control">
            <option value="">همه</option>
            <option value="item"    <?= $wantType === 'item' ? 'selected' : '' ?>>کالا با کالا</option>
            <option value="service" <?= $wantType === 'service' ? 'selected' : '' ?>>خدمات</option>
            <option value="credit"  <?= $wantType === 'credit' ? 'selected' : '' ?>>اعتبار</option>
          </select>

          <div class="mb-4" style="margin-top: 10px;">
            <div class="filter-chip-group">
              <span class="filter-chip-group__label"><i class="bi bi-clock"></i> زمان انتشار:</span>
              <button type="button" class="filter-chip <?= $timeAgo === '' ? 'is-active' : '' ?>" data-filter="time_ago" data-value="">همه</button>
              <button type="button" class="filter-chip <?= $timeAgo === '3h' ? 'is-active' : '' ?>" data-filter="time_ago" data-value="3h">۳ ساعت</button>
              <button type="button" class="filter-chip <?= $timeAgo === '12h' ? 'is-active' : '' ?>" data-filter="time_ago" data-value="12h">۱۲ ساعت</button>
              <button type="button" class="filter-chip <?= $timeAgo === '1d' ? 'is-active' : '' ?>" data-filter="time_ago" data-value="1d">۱ روز</button>
              <button type="button" class="filter-chip <?= $timeAgo === '3d' ? 'is-active' : '' ?>" data-filter="time_ago" data-value="3d">۳ روز</button>
              <button type="button" class="filter-chip <?= $timeAgo === '1w' ? 'is-active' : '' ?>" data-filter="time_ago" data-value="1w">یک هفته</button>
            </div>
          </div>

          <label class="fs-xs" for="condition">وضعیت کالا</label>
          <?php if ($statusBasePath !== ''): ?>
          <div class="mb-4" style="margin-top:10px;">
            <div class="filter-chip-group">
              <span class="filter-chip-group__label"><i class="bi bi-tag"></i> وضعیت کلی:</span>
              <a href="<?= h($statusBasePath) ?>" class="filter-chip <?= (!$used && !$newOnly) ? 'is-active' : '' ?>">همه</a>
              <?php // فیلتر «نو»: /new هیچ‌وقت لندینگ سئو نیست → بدون لینک داخلی کراول‌پذیر (nofollow) ?>
              <a href="<?= h($newLandingUrl) ?>" class="filter-chip <?= $newOnly ? 'is-active' : '' ?>" rel="nofollow">نو</a>
              <?php // لندینگ /used فقط در صورت واجد شرایط بودن لینک داخلی کراول‌پذیر می‌گیرد ?>
              <a href="<?= h($usedLandingUrl) ?>" class="filter-chip <?= $used ? 'is-active' : '' ?>"<?= $usedLandingIndexable ? '' : ' rel="nofollow"' ?>>کارکرده</a>
            </div>
          </div>
          <?php endif; ?>
          <select id="condition" name="condition" class="form-control">
            <option value="">همه</option>
            <?php foreach (['new','like_new','good','fair','poor'] as $c): ?>
            <option value="<?= h($c) ?>" <?= $condition === $c ? 'selected' : '' ?>><?= h(condition_label($c)) ?></option>
            <?php endforeach; ?>
          </select>

          <div class="all-listings-price-grid">
            <div>
              <label class="fs-xs" for="price_min">حداقل قیمت</label>
              <input type="number" id="price_min" name="price_min" class="form-control<?= $priceRangeError ? ' is-invalid' : '' ?>" value="<?= $pmin > 0 ? (int)$pmin : '' ?>" min="0" step="1000" inputmode="numeric">
            </div>
            <div>
              <label class="fs-xs" for="price_max">حداکثر قیمت</label>
              <input type="number" id="price_max" name="price_max" class="form-control<?= $priceRangeError ? ' is-invalid' : '' ?>" value="<?= $pmax > 0 ? (int)$pmax : '' ?>" min="0" step="1000" inputmode="numeric">
            </div>
          </div>
          <?php if ($priceRangeError): ?>
          <p class="text-danger fs-xs" role="alert" style="color:#dc3545;margin:-8px 0 12px">حداکثر قیمت باید بزرگ‌تر از حداقل قیمت باشد.</p>
          <?php endif; ?>

          <div>
            <label class="fs-xs" for="sort">مرتب‌سازی</label>
            <select id="sort" name="sort" class="form-control">
              <option value="new"   <?= $sort === 'new'   ? 'selected' : '' ?>>جدیدترین</option>
              <option value="old"   <?= $sort === 'old'   ? 'selected' : '' ?>>قدیمی‌ترین</option>
              <option value="value" <?= $sort === 'value' ? 'selected' : '' ?>>بالاترین ارزش</option>
            </select>
          </div>

          <button type="submit" class="btn btn-primary w-100">
            <i class="bi bi-funnel"></i> اعمال فیلتر
          </button>
        </form>
      </div>
    </aside>
    <?php $allListingsSidebarHtml = ob_get_clean(); ?>

    <!-- Results -->
    <section aria-label="همه آگهی‌ها" class="all-listings-results">
      <?php if (count($bcItems) > 1): ?>
      <nav class="breadcrumb-nav" aria-label="مسیر صفحه">
        <?php foreach ($bcItems as $bcIdx => $bcItem): ?>
          <?php if ($bcIdx > 0): ?><span class="breadcrumb-nav__sep" aria-hidden="true">›</span><?php endif; ?>
          <?php if (!empty($bcItem['url'])): ?>
          <a href="<?= h($bcItem['url']) ?>"><?= h($bcItem['name']) ?></a>
          <?php else: ?>
          <span aria-current="page"><?= h($bcItem['name']) ?></span>
          <?php endif; ?>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>
      <?php if ($swapInfo): ?>
      <p class="all-listings-results__intro text-muted mb-5">
        <?= h($swapLanding && function_exists('swaapin_swap_landing_intro')
            ? swaapin_swap_landing_intro($swapLanding)
            : ('آگهی‌های معاوضه' . ($catDisplayName !== '' ? ' ' . $catDisplayName : '') . ($locName !== '' ? ' در ' . $locName : '') . '.')) ?>
      </p>
      <?php endif; ?>

      <?php
      $crossBase = $locRow ? rtrim(swaapin_location_url($locRow), '/') : APP_URL;
      // لینک متقابل (کارت A16.2 — بند ۵): صفحهٔ لندینگ به صفحهٔ دستهٔ همان مکان لینک می‌دهد
      $crossLink = null;
      if ($swapInfo && $category && empty($catalogChain)) {
          // متن لینک باید نام دستهٔ همان لندینگ و مکانش را داشته باشد (کارت A16.2 — بند ۵)
          $crossCatName = $catTitleName !== '' ? $catTitleName : (string) $category['name'];
          $crossLabel   = 'مشاهده همه آگهی‌های ' . $crossCatName . ($locName !== '' ? ' در ' . $locName : '');
          $crossLink    = ['url' => $crossBase . '/' . $category['slug'], 'label' => $crossLabel];
      }
      // دکمهٔ «فقط معاوضه» (کارت A16.2 — بند ۴)
      $swapDeal = null;
      if ($category && !$swapInfo && !$hasOtherFilters) {
          $swapDealLoc = $locRow ? (string) $locRow['slug'] : 'iran';
          $swapDealRow = function_exists('swaapin_swap_landing_for_category')
              ? swaapin_swap_landing_for_category($swapDealLoc, (string) $category['slug'])
              : null;
          if ($swapDealRow && function_exists('swaapin_swap_landing_indexable') && swaapin_swap_landing_indexable($swapDealRow)) {
              // لندینگ ایندکس‌پذیر است → لینک واقعی به لندینگ معاوضه
              $swapDeal = ['href' => swaapin_swap_landing_url($swapDealRow), 'label' => 'فقط معاوضه'];
          } else {
              // لندینگ ثبت/ایندکس نشده → دکمهٔ فیلتر (noindex، canonical به صفحهٔ دسته)
              $swapDealBase = $locRow ? ($crossBase . '/' . $category['slug']) : category_url((string) $category['slug']);
              $swapDeal = ['href' => null, 'filter' => $swapDealBase . '?deal=swap', 'label' => 'فقط معاوضه'];
          }
      }
      // لینک‌های متقابل (سند — بخش ۱۰ بند ۳): همان دسته در مکان‌های دیگر + سطح مکان بالاتر.
      // فقط مقصدهای ایندکس‌پذیر لینک می‌شوند (قاعدهٔ حداقل ۶ آگهی).
      $relatedCatLinks = [];
      if ($category && empty($catalogChain) && !$hasOtherFilters && !$swapInfo) {
          $linkCatName = $catTitleName !== '' ? $catTitleName : (string) $category['name'];
          $catSlugEnc  = rawurlencode((string) $category['slug']);
          // سطح مکان بالاتر (شهر → استان → سراسری) — فقط مقصدهای ایندکس‌پذیر
          if ($locRow && function_exists('swaapin_location_ancestors') && !empty($catScopeIds)) {
              $locAncestors = swaapin_location_ancestors($locRow);
              $locIdx = null;
              foreach ($locAncestors as $li => $la) {
                  if ((int) $la['id'] === (int) $locRow['id']) { $locIdx = $li; break; }
              }
              if ($locIdx !== null && $locIdx > 0) {
                  $parentLoc = $locAncestors[$locIdx - 1];
                  if ((string) ($parentLoc['level'] ?? '') === 'country') {
                      // صفحهٔ سراسری همان دسته (ناوبری اصلی دسته)
                      $relatedCatLinks[] = [
                          'url'   => rtrim(APP_URL, '/') . '/iran/' . $catSlugEnc,
                          'label' => $linkCatName . ' در ایران',
                      ];
                  } else {
                      $parentPath  = swaapin_location_url($parentLoc) . '/' . $catSlugEnc;
                      $parentCount = 0;
                      if (function_exists('swaapin_location_filter') && function_exists('seo_province_category_city_counts')) {
                          $pFilter = swaapin_location_filter($parentLoc);
                          $parentCount = (int) array_sum(seo_province_category_city_counts((array) ($pFilter['cities'] ?? []), $catScopeIds));
                      }
                      $parentIndexable = function_exists('seo_page_indexed_at') && seo_page_indexed_at($parentPath) !== null;
                      if (!$parentIndexable) {
                          $minIdx = function_exists('swaapin_min_listings_for_index') ? swaapin_min_listings_for_index() : SWAAPIN_MIN_LISTINGS_FOR_INDEX;
                          $parentIndexable = $parentCount >= $minIdx;
                      }
                      if ($parentIndexable) {
                          $relatedCatLinks[] = [
                              'url'   => $parentPath,
                              'label' => $linkCatName . ' در ' . (string) ($parentLoc['name'] ?? ''),
                          ];
                      }
                  }
              }
          }
          // همان دسته در شهرهای دیگر (فقط شهرهای واجد آستانهٔ ایندکس)
          if (!empty($catScopeIds) && function_exists('seo_category_top_cities')) {
              $currentCity = (string) ($locRow['name'] ?? ($city ?? ''));
              foreach (seo_category_top_cities($catScopeIds, 10) as $tc) {
                  if ($tc['city'] === $currentCity) { continue; }
                  $cityLoc = function_exists('swaapin_location_by_name') ? swaapin_location_by_name($tc['city'], 'city') : null;
                  if (!$cityLoc) { continue; }
                  $relatedCatLinks[] = [
                      'url'   => swaapin_location_url($cityLoc) . '/' . $catSlugEnc,
                      'label' => $linkCatName . ' در ' . $tc['city'],
                  ];
                  if (count($relatedCatLinks) >= 9) { break; }
              }
          }
      }
      ?>
      <?php if ($crossLink): ?>
      <p class="mb-5"><a href="<?= h($crossLink['url']) ?>" class="btn btn-ghost btn-sm"><i class="bi bi-arrow-left-right"></i> <?= h($crossLink['label']) ?></a></p>
      <?php endif; ?>
      <?php if ($swapDeal): ?>
        <?php if (!empty($swapDeal['href'])): ?>
        <p class="mb-5"><a href="<?= h($swapDeal['href']) ?>" class="btn btn-ghost btn-sm"><i class="bi bi-arrow-left-right"></i> <?= h($swapDeal['label']) ?></a></p>
        <?php else: ?>
        <p class="mb-5"><button type="button" class="btn btn-ghost btn-sm" onclick="location.href='<?= h($swapDeal['filter']) ?>'"><i class="bi bi-arrow-left-right"></i> <?= h($swapDeal['label']) ?></button></p>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($relatedCatLinks)): ?>
      <nav class="all-listings-related-links mb-5" aria-label="مکان‌های مرتبط">
        <span class="fs-xs text-muted">مشاهده در مکان‌های دیگر:</span>
        <?php foreach ($relatedCatLinks as $rcl): ?>
        <a href="<?= h($rcl['url']) ?>" class="btn btn-ghost btn-sm"><?= h($rcl['label']) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>

      <?php if (empty($listings)): ?>
      <?php
      // پیام اختصاصی صفحه‌های بدون آگهی (سند — بخش ۶-۵)
      $emptyScope = ($locName !== '' && ($locRow['level'] ?? '') !== 'country') ? ' در ' . $locName : '';
      if ($swapTargetName !== '') {
          $emptyScope = ' برای ' . $swapTargetName . $emptyScope;
      } elseif ($catDisplayName !== '') {
          $emptyScope = ' ' . $catDisplayName . $emptyScope;
      }
      ?>
      <div class="empty-state">
        <i class="bi bi-search"></i>
        <h3>فعلاً آگهی<?= h($emptyScope) ?> نداریم</h3>
        <p>فیلترها را تغییر دهید یا اولین نفری باشید که آگهی ثبت می‌کند!</p>
        <a href="<?= APP_URL ?>/listings/create" class="btn btn-primary">ثبت آگهی</a>
      </div>
      <?php else: ?>
      <div class="all-listings-grid">
        <?php foreach ($listings as $l): ?>
        <div class="all-page-listing-card">
          <?php include __DIR__ . '/../includes/listing_card.php'; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if (!empty($fallbackListings)): ?>
      <!-- بخش ۱۰: آگهی‌های جایگزین (سایر مناطق/دسته‌های نزدیک) -->
      <section class="fallback-listings mt-5" aria-label="آگهی‌های جایگزین">
        <h2 class="all-listings-sidebar__title"><?= h($fallbackTitle !== '' ? $fallbackTitle : 'آگهی‌های مشابه') ?></h2>
        <p class="fs-xs text-muted mb-4">این آگهی‌ها در منطقه یا دسته‌بندی نزدیک شما ثبت شده‌اند.</p>
        <div class="all-listings-grid">
          <?php foreach ($fallbackListings as $l): ?>
          <div class="all-page-listing-card">
            <?php include __DIR__ . '/../includes/listing_card.php'; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($pag['pages'] > 1): ?>
      <nav class="pagination" aria-label="صفحه‌بندی">
        <?php
        $currentPage = $pag['page'];
        $totalPages  = $pag['pages'];

        $qs = $_GET;

        $buildUrl = function($p) use ($qs, $categorySlugPath, $requestCanonicalPath, $hasOtherFilters, $locRow, $category, $catalogChain, $swapInfo, $used, $newOnly) {
            // پارامترهای فیلتر (مرتب‌سازی، جستجو، بازهٔ قیمت و ...) باید در همهٔ حالت‌های
            // صفحه‌بندی حفظ شوند؛ در غیر این صورت با رفتن به صفحهٔ ۲ مرتب‌سازی از دست می‌رفت.
            $keepKeys = ['q','want','want_category_id','condition','deal_type','price_min','price_max','sort','time_ago','deal','promo','loc','nearby_cities'];
            $extra = [];
            foreach ($keepKeys as $k) {
                if (isset($qs[$k]) && $qs[$k] !== '' && $qs[$k] !== null) {
                    $extra[$k] = $qs[$k];
                }
            }
            $extra['page'] = $p;
            // لندینگ معاوضه: صفحه‌بندی روی /[location/]list/swap...
            if ($swapInfo) {
                $swapBase = $locRow ? rtrim(swaapin_location_url($locRow), '/') : APP_URL;
                return $swapBase . '/list/' . $swapInfo['token'] . '?' . http_build_query($extra);
            }
            // صفحه مکان/دسته/برند/مدل: صفحه‌بندی روی آدرس تمیز
            if ($locRow) {
                $locBase = swaapin_location_url($locRow) . ($category ? '/' . $category['slug'] : '');
                foreach ($catalogChain as $node) {
                    $locBase .= '/' . $node['slug'];
                }
                // لندینگ «کارکرده»: حفظ سگمنت /used در صفحه‌بندی
                if ($used) {
                    $locBase .= '/used';
                }
                // فیلتر «نو»: حفظ سگمنت /new در صفحه‌بندی
                if ($newOnly) {
                    $locBase .= '/new';
                }
                return $locBase . '?' . http_build_query($extra);
            }
            // صفحه‌بندی روی مسیر تمیز دسته (Self-canonical) → بدون پارامترهای اضافی
            if ($categorySlugPath !== '' && $requestCanonicalPath !== '' && !$hasOtherFilters) {
                return APP_URL . rtrim($requestCanonicalPath, '/') . '?page=' . $p;
            }
            $qs['page'] = $p;
            unset($qs['slug_path']);
            $qsStr = http_build_query($qs);
            return APP_URL . '/iran' . ($qsStr !== '' ? '?' . $qsStr : '');
        };

        $isFirst = $currentPage === 1;
        $isLast  = $currentPage === $totalPages;
        ?>

        <a href="<?= $isFirst ? '#' : h($buildUrl($currentPage - 1)) ?>"
           class="page-link page-link__nav <?= $isFirst ? 'is-disabled' : '' ?>"
           aria-label="صفحه قبلی"
           <?= $isFirst ? 'tabindex="-1" aria-disabled="true"' : '' ?>>
          <i class="bi bi-chevron-right"></i>
        </a>

        <?php
        $range = 2;
        $start = max(1, $currentPage - $range);
        $end   = min($totalPages, $currentPage + $range);

        if ($start > 1) {
            $cls1 = 1 === $currentPage ? 'active' : '';
            echo '<a href="' . h($buildUrl(1)) . '" class="page-link ' . $cls1 . '">' . fmt_num(1) . '</a>';
            if ($start > 2) {
                echo '<span class="pagination__ellipsis">…</span>';
            }
        }

        for ($p = $start; $p <= $end; $p++):
            $href = h($buildUrl($p));
            $cls  = $p === $currentPage ? 'active' : '';
        ?>
          <a href="<?= $href ?>" class="page-link <?= $cls ?>" <?= $p === $currentPage ? 'aria-current="page"' : '' ?>><?= fmt_num($p) ?></a>
        <?php endfor;

        if ($end < $totalPages) {
            if ($end < $totalPages - 1) {
                echo '<span class="pagination__ellipsis">…</span>';
            }
            $clsN = $totalPages === $currentPage ? 'active' : '';
            echo '<a href="' . h($buildUrl($totalPages)) . '" class="page-link ' . $clsN . '">' . fmt_num($totalPages) . '</a>';
        }
        ?>

        <a href="<?= $isLast ? '#' : h($buildUrl($currentPage + 1)) ?>"
           class="page-link page-link__nav <?= $isLast ? 'is-disabled' : '' ?>"
           aria-label="صفحه بعدی"
           <?= $isLast ? 'tabindex="-1" aria-disabled="true"' : '' ?>>
          <i class="bi bi-chevron-left"></i>
        </a>
      </nav>
      <?php endif; ?>
    </section>
    <?= $allListingsSidebarHtml ?>
  </div>
</main>

<?php if (!empty($mapListings)): ?>
<script>
(function () {
  var btns = Array.prototype.slice.call(document.querySelectorAll('.js-toggle-listings-map'));
  var wrap = document.getElementById('listings-map-wrap');
  if (!btns.length || !wrap) { return; }
  var data = <?= json_encode($mapListings, JSON_UNESCAPED_UNICODE) ?>;
  var map = null, loaded = false;

  function loadLeaflet(cb) {
    if (window.L) { cb(); return; }
    if (!document.getElementById('leaflet-css')) {
      var css = document.createElement('link');
      css.id = 'leaflet-css'; css.rel = 'stylesheet';
      css.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
      document.head.appendChild(css);
    }
    var s = document.createElement('script');
    s.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    s.onload = cb;
    document.head.appendChild(s);
  }

  function initMap() {
    var L = window.L;
    map = L.map('listings-map', { zoomControl: true, scrollWheelZoom: true })
           .setView([35.6892, 51.3890], 11);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);
    var fmt = new Intl.NumberFormat('fa-IR');
    var markers = [];
    data.forEach(function (l) {
      if (!l.lat || !l.lng) { return; }
      var m = L.marker([parseFloat(l.lat), parseFloat(l.lng)]).addTo(map);
      var price = l.v > 0 ? '<span style="color:var(--accent)">' + fmt.format(l.v) + ' تومان</span>' : '';
      m.bindPopup('<div class="map-marker-popup">'
        + (l.img ? '<img src="' + l.img + '" alt="">' : '')
        + '<strong>' + l.t + '</strong><br>' + price
        + '<br><a href="' + l.u + '">مشاهده آگهی</a></div>');
      markers.push(m);
    });
    if (markers.length) {
      map.fitBounds(new L.featureGroup(markers).getBounds().pad(0.1));
    }
  }

  function syncMapButtons(open) {
    btns.forEach(function (b) {
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
      b.innerHTML = open
        ? '<i class="bi bi-x-lg"></i> بستن نقشه'
        : (b.classList.contains('all-listings-toolbar__btn')
            ? '<i class="bi bi-map" aria-hidden="true"></i> نمایش روی نقشه'
            : '<i class="bi bi-map"></i> نمایش روی نقشه');
    });
  }

  btns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (wrap.hasAttribute('hidden')) {
        wrap.removeAttribute('hidden');
        syncMapButtons(true);
        if (!loaded) {
          loadLeaflet(function () { loaded = true; initMap(); });
        } else if (map) {
          setTimeout(function () { map.invalidateSize(); }, 50);
        }
      } else {
        wrap.setAttribute('hidden', '');
        syncMapButtons(false);
      }
    });
  });
})();
</script>
<?php endif; ?>

<?php render_footer(); ?>
