<?php
// includes/seo.php — SEO helpers (JSON-LD, canonical)

function seo_canonical(?string $override = null): string {
    if ($override !== null && $override !== '') {
        return seo_resolve_canonical($override);
    }
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    return rtrim(APP_URL, '/') . $path;
}

function seo_is_valid_canonical_url(string $url): bool {
    $url = trim($url);
    if ($url === '') {
        return false;
    }
    if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
        return (bool) filter_var($url, FILTER_VALIDATE_URL);
    }

    return str_starts_with($url, '/');
}

/**
 * Return a safe canonical URL — ignore non-URL values (e.g. page titles stored by mistake).
 */
function seo_resolve_canonical(?string $override, ?string $fallback = null): string {
    $fallback ??= seo_canonical();
    $override = trim((string) $override);

    if ($override === '' || !seo_is_valid_canonical_url($override)) {
        return $fallback;
    }

    if (str_starts_with($override, '/')) {
        return rtrim(APP_URL, '/') . $override;
    }

    return $override;
}

/** Normalize canonical before persisting in CMS/admin forms. */
function seo_sanitize_stored_canonical(string $url): string {
    $url = trim($url);

    return ($url !== '' && seo_is_valid_canonical_url($url)) ? $url : '';
}

function seo_json_ld_website(): array {
    return [
        '@context'    => 'https://schema.org',
        '@type'       => 'WebSite',
        'name'        => APP_NAME,
        'alternateName' => APP_NAME_EN,
        'url'         => APP_URL . '/',
        'description' => 'بازار هوشمند مبادله کالا با کالا در ایران',
        'inLanguage'  => 'fa-IR',
        'potentialAction' => [
            '@type'       => 'SearchAction',
            'target'      => APP_URL . '/?q={search_term_string}',
            'query-input' => 'required name=search_term_string',
        ],
    ];
}

/**
 * SiteNavigationElement — اعلام صریح بخش‌های اصلی سایت به گوگل.
 * یکی از سیگنال‌های مؤثر در انتخاب لینک‌های Sitelinks برای کوئری برند.
 */
function seo_json_ld_site_navigation(): array {
    $items = [
        ['خانه', APP_URL . '/'],
        ['دسته‌بندی‌ها', APP_URL . '/iran'],
        ['فروشگاه‌ها', APP_URL . '/shops'],
        ['دستیار هوشمند', APP_URL . '/ai-assistant'],
        ['ثبت آگهی', APP_URL . '/listings/create'],
    ];

    $elements = [];
    foreach ($items as $i => [$name, $url]) {
        $elements[] = [
            '@type'    => 'SiteNavigationElement',
            'position' => $i + 1,
            'name'     => $name,
            'url'      => $url,
        ];
    }

    return [
        '@context'        => 'https://schema.org',
        '@type'           => 'ItemList',
        'itemListElement' => $elements,
    ];
}

function seo_json_ld_organization(): array {
    return [
        '@context' => 'https://schema.org',
        '@type'    => 'Organization',
        'name'     => APP_NAME,
        'url'      => APP_URL . '/',
        'logo'     => LOGO_URL,
        'contactPoint' => [
            '@type'       => 'ContactPoint',
            'telephone'   => '+98-998-153-4269',
            'contactType' => 'customer service',
            'email'       => 'info@swaapin.ir',
            'areaServed'  => 'IR',
            'availableLanguage' => 'Persian',
        ],
        'address' => [
            '@type'           => 'PostalAddress',
            'addressLocality' => 'تهران',
            'streetAddress'   => 'مرکز نوآوری اکباتان',
            'addressCountry'  => 'IR',
        ],
    ];
}

/**
 * داده ساختاریافته Product آگهی.
 *
 * گوگل «Product» بدون یکی از offers/review/aggregateRating را در گزارش Product snippets
 * خطا محسوب می‌کند؛ بنابراین:
 *  - آگهی فروش/هر دو با قیمت واقعی → Product + offers (priceCurrency=IRR، مبلغ ریالی،
 *    availability، itemCondition).
 *  - آگهی معاوضه (یا بدون قیمت واقعی) → هیچ Productی منتشر نمی‌شود (فقط BreadcrumbList می‌ماند).
 *
 * @return array|null null یعنی نباید بلوک Product منتشر شود.
 */
function seo_json_ld_product(array $listing, ?string $imageUrl, string $pageUrl): ?array {
    $mode = (string) ($listing['listing_mode'] ?? 'swap');

    // فقط آگهی فروش/هر دو Offer معتبر می‌گیرد؛ معاوضهٔ خالص Product نمی‌گیرد.
    if ($mode !== 'sell' && $mode !== 'both') {
        return null;
    }

    // قیمت واقعی اعلام‌شده (تومان)؛ اگر فروش/هر دو قیمت فروش نداشت، «قیمت» نمایش‌داده‌شدهٔ
    // آگهی (ارزش اعلام‌شده) مبنا قرار می‌گیرد تا با قیمت قابل‌مشاهده در صفحه هم‌خوان بماند.
    $priceToman = (float) ($listing['sell_price'] ?? 0);
    if ($priceToman <= 0) {
        $priceToman = (float) ($listing['estimated_value'] ?? 0);
    }
    if ($priceToman <= 0) {
        return null;
    }

    $schema = [
        '@context'    => 'https://schema.org',
        '@type'       => 'Product',
        'name'        => $listing['title'],
        'description' => mb_strimwidth(strip_tags($listing['description'] ?? ''), 0, 300),
        'url'         => $pageUrl,
        'category'    => $listing['cat_name'] ?? '',
        'offers'      => [
            '@type'         => 'Offer',
            'priceCurrency' => 'IRR',
            'price'         => (int) round($priceToman * 10), // تومان → ریال
            'availability'  => 'https://schema.org/InStock',
            'itemCondition' => 'https://schema.org/UsedCondition',
            'url'           => $pageUrl,
        ],
    ];

    if ($imageUrl) {
        $schema['image'] = $imageUrl;
    }

    // برند فقط در صورت وجود برند واقعی کالا؛ جدول listings فیلد برند ندارد، پس حذف می‌شود.

    return $schema;
}

function seo_json_ld_breadcrumbs(array $items): array {
    $list = [];
    foreach ($items as $i => $item) {
        $entry = [
            '@type'    => 'ListItem',
            'position' => $i + 1,
            'name'     => $item['name'],
        ];
        if (!empty($item['url'])) {
            $entry['item'] = $item['url'];
        }
        $list[] = $entry;
    }
    return [
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $list,
    ];
}

/**
 * ── ایندکس‌پذیری صفحات لیستی (سند معماری سئو — بخش ۷) ──────────────────────
 * قاعده: صفحات لیستی تنها با حداقل ۶ آگهی فعال ایندکس‌پذیر می‌شوند؛
 * پس از اولین ایندکس، حتی با کاهش موجودی، ایندکس باقی می‌ماند.
 */
if (!defined('SWAAPIN_MIN_LISTINGS_FOR_INDEX')) {
    define('SWAAPIN_MIN_LISTINGS_FOR_INDEX', 6);
}
// حداقل تعداد آگهی برای «نمایش» یک صفحه لیستی؛ زیر آن، آگهی‌های جایگزین از
// سطوح بالاتر مکان/دسته پر می‌شوند (سند — بخش ۶-۵ و ۱۰).
if (!defined('SWAAPIN_MIN_LISTINGS_DISPLAY')) {
    define('SWAAPIN_MIN_LISTINGS_DISPLAY', 12);
}

// توابع «موجودی واقعی» (swaapin_listings_has_source / swaapin_real_listing_sql /
// swaapin_real_listing_dedup_key_sql) در includes/listing_validator.php تعریف شده‌اند
// تا مستقل از ترتیب لود seo.php در همهٔ صفحات و سایتمپ‌ها در دسترس باشند.


function seo_index_status_table_exists(): bool {
    return function_exists('db_has_table') && db_has_table('listing_index_status');
}

function seo_ensure_index_status_table(): void {
    if (seo_index_status_table_exists()) {
        return;
    }
    try {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `listing_index_status` (
                `path` VARCHAR(191) NOT NULL,
                `is_indexed` TINYINT(1) NOT NULL DEFAULT 0,
                `indexed_at` DATETIME NULL,
                `last_count` INT NOT NULL DEFAULT 0,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`path`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        if (function_exists('swapin_debug_log')) {
            swapin_debug_log('index_status_create_fail', ['msg' => $e->getMessage()]);
        }
    }
}

/** نرمال‌سازی مسیر صفحات لیستی (حذف دامنه و پارامتر). */
function seo_normalize_index_path(string $path): string {
    $path = trim($path);
    if ($path === '') {
        return '';
    }
    $appPrefix = rtrim(APP_URL, '/');
    if ($appPrefix !== '' && str_starts_with($path, $appPrefix)) {
        $path = substr($path, strlen($appPrefix));
    }
    $parsed = parse_url($path, PHP_URL_PATH);
    if (is_string($parsed) && $parsed !== '') {
        $path = $parsed;
    }
    return '/' . trim($path, '/');
}

/** تاریخ اولین ایندکس یک مسیر؛ null اگر هنوز ایندکس نشده باشد. */
function seo_page_indexed_at(string $path): ?string {
    $path = seo_normalize_index_path($path);
    if ($path === '' || !seo_index_status_table_exists()) {
        return null;
    }
    try {
        $row = DB::fetch('SELECT is_indexed, indexed_at FROM listing_index_status WHERE path = ? LIMIT 1', [$path]);
    } catch (Throwable $e) {
        return null;
    }
    if ($row && (int) $row['is_indexed'] === 1) {
        return (string) ($row['indexed_at'] ?? '');
    }
    return null;
}

/** ثبت اولین ایندکس صفحه و تاریخ آن. */
function seo_mark_page_indexed(string $path, int $count): void {
    $path = seo_normalize_index_path($path);
    if ($path === '') {
        return;
    }
    seo_ensure_index_status_table();
    if (!seo_index_status_table_exists()) {
        return;
    }
    try {
        DB::query(
            'INSERT INTO listing_index_status (path, is_indexed, indexed_at, last_count) VALUES (?, 1, NOW(), ?)
             ON DUPLICATE KEY UPDATE is_indexed = 1, indexed_at = COALESCE(indexed_at, NOW()), last_count = VALUES(last_count)',
            [$path, $count]
        );
    } catch (Throwable $e) {
        if (function_exists('swapin_debug_log')) {
            swapin_debug_log('index_status_mark_fail', ['path' => $path, 'msg' => $e->getMessage()]);
        }
    }
}

/**
 * آیا مسیر یک «مقصد تأییدشدهٔ» نقشهٔ ۳۰۱ است؟ (مثل /iran/building-materials)
 * این صفحات طبق تصمیم سئو مستقل از آستانهٔ ۶ آگهی ایندکس‌پذیرند.
 */
function seo_is_legacy_destination_path(string $path): bool {
    $path = seo_normalize_index_path($path);
    // تطابق با /{location}/{category} یا /{location}
    // مقاصد نقشه ۳۰۱ (مثل /iran/laptop یا /tehran/car) مستقل از تعداد آگهی ایندکس می‌شوند.
    if (!preg_match('#^/([^/]+)(?:/([^/]+))?$#', $path, $m)) {
        return false;
    }
    $locSlug = $m[1];
    $catSlug = $m[2] ?? '';

    if (!function_exists('swaapin_is_legacy_destination_slug')) {
        return false;
    }

    // اگر فقط مکان باشد (مثل /iran)، معمولاً ایندکس است اما برای اطمینان چک می‌کنیم
    if ($catSlug === '') {
        return $locSlug === 'iran';
    }

    return swaapin_is_legacy_destination_slug(rawurldecode($catSlug));
}

/**
 * تعداد آگهی‌های فعال استان در یک دسته، به تفکیک شهر (فقط شهرهای دارای آگهی).
 * برای «قاعدهٔ ضد-تکرار صفحهٔ استان+دسته» استفاده می‌شود.
 */
function seo_province_category_city_counts(array $provinceCities, array $catScopeIds): array {
    $provinceCities = array_values(array_filter(array_map('strval', $provinceCities), static fn($c) => $c !== ''));
    $catScopeIds    = array_values(array_filter(array_map('intval', $catScopeIds), static fn($c) => $c > 0));
    if ($provinceCities === [] || $catScopeIds === []) {
        return [];
    }
    $cityPh = implode(',', array_fill(0, count($provinceCities), '?'));
    $catPh  = implode(',', array_fill(0, count($catScopeIds), '?'));
    $params = array_merge($provinceCities, $catScopeIds);
    $key    = swaapin_real_listing_dedup_key_sql('l');
    try {
        $rows = DB::fetchAll(
            'SELECT l.city AS c, COUNT(DISTINCT ' . $key . ') AS n FROM listings l'
            . ' WHERE ' . swaapin_real_listing_sql('l')
            . " AND l.city IN ({$cityPh}) AND " . swaapin_listing_leaf_id_sql('l') . " IN ({$catPh})"
            . ' GROUP BY l.city',
            $params
        );
    } catch (Throwable $e) {
        return [];
    }
    $counts = [];
    foreach ($rows as $r) {
        $counts[] = (int) $r['n'];
    }
    return $counts;
}

/**
 * قاعدهٔ ضد-تکرار صفحهٔ استان+دسته (سند — بخش ۳ و ۷):
 * اگر همهٔ آگهی‌های فعال استان در یک دسته در یک شهر متمرکز باشند (فهرست یکسان با
 * صفحهٔ آن شهر) یا سایر شهرهای استان مجموعاً کمتر از آستانه آگهی یکتا داشته باشند،
 * صفحهٔ استان تکرارِ صفحهٔ آن شهر تلقی و noindex می‌ماند. ورودی: تعداد آگهی هر شهر.
 */
function seo_province_duplicate_blocked(array $perCityCounts): bool {
    $counts = array_values(array_filter(array_map('intval', $perCityCounts)));
    if ($counts === []) {
        return true;
    }
    $min = function_exists('swaapin_min_listings_for_index') ? swaapin_min_listings_for_index() : SWAAPIN_MIN_LISTINGS_FOR_INDEX;
    return (array_sum($counts) - max($counts)) < $min;
}

/**
 * شهرهایی که در یک دسته (و زیرشاخه‌هایش) حداقل «min» آگهی فعال دارند.
 * برای لینک‌سازی متقابل «همان دسته در مکان‌های دیگر» (سند — بخش ۱۰ بند ۳):
 * فقط شهرهایی برگردانده می‌شوند که صفحهٔ آن‌ها واجد آستانهٔ ایندکس است.
 * خروجی: [['city' => name, 'n' => count], ...] مرتب‌شده نزولی.
 */
function seo_category_top_cities(array $catScopeIds, int $limit = 10, ?int $min = null): array {
    $catScopeIds = array_values(array_filter(array_map('intval', $catScopeIds), static fn($c) => $c > 0));
    if ($catScopeIds === []) {
        return [];
    }
    $limit = max(1, min(50, $limit));
    if ($min === null) {
        $min = function_exists('swaapin_min_listings_for_index') ? swaapin_min_listings_for_index() : SWAAPIN_MIN_LISTINGS_FOR_INDEX;
    }
    $min   = max(1, $min);
    $catPh = implode(',', array_fill(0, count($catScopeIds), '?'));
    $key   = swaapin_real_listing_dedup_key_sql('l');
    try {
        $rows = DB::fetchAll(
            'SELECT l.city AS c, COUNT(DISTINCT ' . $key . ') AS n FROM listings l'
            . ' WHERE ' . swaapin_real_listing_sql('l')
            . " AND l.city <> '' AND " . swaapin_listing_leaf_id_sql('l') . " IN ({$catPh})"
            . ' GROUP BY l.city HAVING n >= ' . $min . ' ORDER BY n DESC LIMIT ' . $limit,
            $catScopeIds
        );
    } catch (Throwable $e) {
        return [];
    }
    return array_map(static fn($r) => ['city' => (string) $r['c'], 'n' => (int) $r['n']], $rows);
}

/**
 * آیا صفحه لیستی با «count» آگهی مجاز به ایندکس است؟
 * موجودی صفر همیشه noindex است. با موجودی مثبت، سابقهٔ ایندکس یا مقصد
 * تأییدشدهٔ نقشهٔ ۳۰۱ از آستانه معاف است؛ صفحهٔ تازه تابع حداقل تعداد است.
 */
function seo_list_page_indexable(string $path, int $count, ?int $min = null): bool {
    $path = seo_normalize_index_path($path);
    if ($path === '') {
        return false;
    }
    if ($min === null) {
        $min = function_exists('swaapin_min_listings_for_index') ? swaapin_min_listings_for_index() : SWAAPIN_MIN_LISTINGS_FOR_INDEX;
    }
    // صفحهٔ خالی (صفر آگهی) هرگز ایندکس نمی‌شود — حتی اگر قبلاً ایندکس شده باشد
    if ($count === 0) {
        return false;
    }
    if (seo_page_indexed_at($path) !== null) {
        return true;
    }
    // مقصد تأییدشدهٔ نقشهٔ ۳۰۱: حتی با موجودی زیر آستانه هم ایندکس‌پذیر است.
    // (دستهٔ تازه‌ای که مقصد مهاجرت نبوده، همچنان تابع آستانه می‌ماند.)
    if (seo_is_legacy_destination_path($path)) {
        seo_mark_page_indexed($path, $count);
        return true;
    }
    if ($count >= $min) {
        seo_mark_page_indexed($path, $count);
        return true;
    }
    return false;
}

/** مسیرهای ثبت‌شده به‌عنوان ایندکس‌شده: path => indexed_at */
function seo_indexed_paths(): array {
    if (!seo_index_status_table_exists()) {
        return [];
    }
    try {
        $rows = DB::fetchAll('SELECT path, indexed_at FROM listing_index_status WHERE is_indexed = 1');
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[(string) $r['path']] = (string) ($r['indexed_at'] ?? '');
    }
    return $out;
}

/** ثبت گروهی اولین ایندکس صفحات. */
function seo_mark_pages_indexed(array $paths): void {
    $clean = [];
    foreach ($paths as $p) {
        $p = seo_normalize_index_path((string) $p);
        if ($p !== '') {
            $clean[$p] = true;
        }
    }
    $paths = array_keys($clean);
    if ($paths === []) {
        return;
    }
    seo_ensure_index_status_table();
    if (!seo_index_status_table_exists()) {
        return;
    }
    try {
        $values = implode(',', array_fill(0, count($paths), '(?, 1, NOW(), 0)'));
        DB::query(
            "INSERT INTO listing_index_status (path, is_indexed, indexed_at, last_count) VALUES {$values}
             ON DUPLICATE KEY UPDATE is_indexed = 1, indexed_at = COALESCE(indexed_at, NOW())",
            $paths
        );
    } catch (Throwable $e) {
        if (function_exists('swapin_debug_log')) {
            swapin_debug_log('index_status_bulk_fail', ['msg' => $e->getMessage()]);
        }
    }
}

function seo_clean_text(string $s, int $maxLen = 0): string {
    $s = preg_replace('/\s+/u', ' ', trim(strip_tags($s)));
    $s = preg_replace("/[«»\"'`]+/u", '', $s);
    if ($maxLen > 0 && mb_strlen($s) > $maxLen) {
        // بریدن وسط کلمه و «…» ممنوع — در نزدیک‌ترین مرز کلمه کوتاه می‌شود
        $cut = mb_substr($s, 0, $maxLen);
        $sp  = mb_strrpos($cut, ' ');
        $s   = ($sp !== false && $sp > 0) ? rtrim(mb_substr($cut, 0, $sp)) : $cut;
    }
    return $s;
}

/** وضعیت معامله آگهی برای تایتل/دیسکریپشن صفحات آگهی معامله‌شده یا منقضی (شیت — ردیف آگهی فروخته‌شده). */
function seo_listing_status_word(array $listing): string {
    $status = (string)($listing['status'] ?? 'active');
    if ($status === 'traded')  { return 'معاوضه‌شده'; }
    if ($status === 'sold')    { return 'فروخته‌شده'; }
    if ($status === 'expired') { return 'منقضی‌شده'; }
    return '';
}

/**
 * تایتل آگهی طبق شیت «قالب تایتل و H1»:
 * معاوضه → «معاوضه {عنوان} در {شهر}» · فروش → «فروش {عنوان} در {شهر}»
 * · هر دو → «فروش و معاوضه {عنوان} در {شهر}» · معامله‌شده/منقضی → «{عنوان}؛ {وضعیت}».
 * نام برند در انتهای تایتل نمی‌آید و «…» استفاده نمی‌شود؛ سقف طول ۶۰ کاراکتر است
 * و در صورت طولانی‌بودن ابتدا «در {شهر}» و سپس در مرز کلمه کوتاه می‌شود.
 */
function seo_listing_title(array $listing): string {
    $title   = seo_clean_text((string)($listing['title'] ?? ''));
    $catName = seo_clean_text((string)($listing['cat_name'] ?? ''));
    $city    = seo_clean_text((string)($listing['city'] ?? ''));
    $mode    = (string)($listing['listing_mode'] ?? 'swap');

    $subject = ($title !== '' && $title !== '0') ? $title : trim($catName . ' مناسب');

    $statusWord = seo_listing_status_word($listing);
    if ($statusWord !== '') {
        return seo_clean_text($subject . '؛ ' . $statusWord, 60);
    }

    if ($mode === 'sell') {
        $prefix = 'فروش ';
    } elseif ($mode === 'both') {
        $prefix = 'فروش و معاوضه ';
    } else {
        $prefix = 'معاوضه ';
    }
    $base = $prefix . $subject;

    if ($city !== '') {
        $withCity = $base . ' در ' . $city;
        if (mb_strlen($withCity) <= 60) {
            return $withCity;
        }
    }
    // اگر باز هم بلند است، ابتدا «در {شهر}» حذف و در نهایت در مرز کلمه کوتاه می‌شود
    return mb_strlen($base) <= 60 ? $base : seo_clean_text($base, 60);
}

function seo_listing_description(array $listing): string {
    $title   = seo_clean_text((string)($listing['title'] ?? ''));
    $catName = seo_clean_text((string)($listing['cat_name'] ?? ''));
    $city    = seo_clean_text((string)($listing['city'] ?? ''));
    $mode    = (string)($listing['listing_mode'] ?? 'swap');

    $short = ($title !== '' && $title !== '0') ? $title : ($catName !== '' ? $catName : 'کالا');
    $loc   = $city !== '' ? ' در ' . $city : '';

    $statusWord = seo_listing_status_word($listing);
    if ($statusWord !== '') {
        return seo_clean_text(
            'وضعیت آگهی ' . $short . ' (' . $statusWord . ') و جزئیات ثبت‌شده آن را ببینید. '
            . 'در صورت نمایش آگهی مشابه، آن را هم بررسی کنید.',
            150
        );
    }

    if ($mode === 'sell') {
        $deal = 'فروش';
    } elseif ($mode === 'both') {
        $deal = 'فروش و معاوضه';
    } else {
        $deal = 'معاوضه';
    }

    return seo_clean_text('جزئیات آگهی ' . $short . $loc . ' را ببینید و شرایط ' . $deal . ' را بررسی کنید.', 150);
}

/**
 * آگهی‌های جایگزین برای صفحات کم‌آگهی (سند — بخش ۱۰).
 *
 * ترتیب گسترش مکان: همان محله → سایر محله‌های شهر → استان → کشور
 * و در صورت نیاز یک سطح بالاتر در دسته‌بندی.
 * آگهی‌های جایگزین در محاسبه حداقل ۶ آگهی برای ایندکس شدن حساب نمی‌شوند.
 *
 * @param array|null $locationRow مکان فعلی صفحه
 * @param array|null $categoryRow دسته فعلی صفحه
 * @param int[]      $excludeIds  شناسه آگهی‌های اصلی (برای جلوگیری از تکرار)
 * @param int        $need        حداکثر تعداد آگهی جایگزین
 * @return array{rows: array, title: string}
 */
function swaapin_fallback_listings(?array $locationRow, ?array $categoryRow, array $excludeIds = [], int $need = 8): array {
    $need    = max(1, min(24, $need));
    $exclude = array_values(array_unique(array_map('intval', $excludeIds)));

    // نردبان مکان از نزدیک به دور
    $ladder = [];
    $cur    = $locationRow;
    $safety = 8;
    while ($cur && $safety-- > 0) {
        $ladder[] = [
            'filter' => swaapin_location_filter($cur),
            'name'   => (string) ($cur['name'] ?? ''),
        ];
        $pid = (int) ($cur['parent_id'] ?? 0);
        $cur = $pid > 0 ? (DB::fetch('SELECT * FROM locations WHERE id = ? LIMIT 1', [$pid]) ?: null) : null;
    }
    if (empty($ladder)) {
        $ladder[] = ['filter' => ['cities' => [], 'neighborhood' => ''], 'name' => ''];
    }

    // نردبان دسته: دسته فعلی، سپس یک سطح بالاتر، و در نهایت کل آگهی‌ها (سند — A12)
    $catRounds = [];
    if ($categoryRow) {
        $catRounds[] = ['id' => (int) $categoryRow['id'], 'name' => (string) ($categoryRow['name'] ?? '')];
        $parentId = (int) ($categoryRow['parent_id'] ?? 0);
        if ($parentId > 0) {
            $prow = DB::fetch('SELECT id, name FROM categories WHERE id = ? LIMIT 1', [$parentId]);
            if ($prow) {
                $catRounds[] = ['id' => (int) $prow['id'], 'name' => (string) $prow['name']];
            }
        }
        // لایه نهایی: اگر در دسته و والد آن آگهی نبود، از کل دسته‌ها پر کن
        $catRounds[] = ['id' => 0, 'name' => ''];
    } else {
        $catRounds[] = ['id' => 0, 'name' => ''];
    }

    $rows  = [];
    $seen  = $exclude ? array_fill_keys($exclude, true) : [];
    $title = '';

    foreach ($catRounds as $round) {
        $scopeIds = $round['id'] > 0 ? swaapin_category_descendant_ids((int) $round['id']) : [];
        foreach ($ladder as $step) {
            if (count($rows) >= $need) {
                break 2;
            }
            $where  = [swaapin_real_listing_sql('l')];
            $params = [];
            if (!empty($scopeIds)) {
                $where[] = 'l.category_id IN (' . implode(',', array_fill(0, count($scopeIds), '?')) . ')';
                foreach ($scopeIds as $cid) {
                    $params[] = (int) $cid;
                }
            }
            if (!empty($step['filter']['cities'])) {
                $where[] = 'l.city IN (' . implode(',', array_fill(0, count($step['filter']['cities']), '?')) . ')';
                foreach ($step['filter']['cities'] as $cn) {
                    $params[] = $cn;
                }
            }
            if (($step['filter']['neighborhood'] ?? '') !== '') {
                $where[]  = 'l.neighborhood = ?';
                $params[] = $step['filter']['neighborhood'];
            }
            if ($seen) {
                $where[] = 'l.id NOT IN (' . implode(',', array_fill(0, count($seen), '?')) . ')';
                foreach (array_keys($seen) as $eid) {
                    $params[] = (int) $eid;
                }
            }
            $params[] = $need - count($rows);
            try {
                $got = DB::fetchAll(
                    "SELECT l.*, u.name AS seller_name, u.rating AS seller_rating, u.city AS seller_city,
                            c.name AS cat_name, c.slug AS cat_slug,
                            (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb
                     FROM listings l
                     JOIN users u ON u.id = l.user_id
                     JOIN categories c ON c.id = l.category_id
                     WHERE " . implode(' AND ', $where) . "
                     ORDER BY l.created_at DESC, l.id DESC
                     LIMIT ?",
                    $params
                );
            } catch (Throwable $e) {
                $got = [];
            }
            foreach ($got as $g) {
                $gid = (int) $g['id'];
                if (isset($seen[$gid])) {
                    continue;
                }
                $seen[$gid] = true;
                $rows[]     = $g;
            }
            if (!empty($got) && $title === '') {
                $catPart = $round['name'] !== '' ? $round['name'] : 'آگهی‌ها';
                $locPart = $step['name'] !== '' ? (' در ' . $step['name']) : '';
                $title   = 'سایر ' . $catPart . $locPart;
            }
        }
    }

    if (!empty($rows)) {
        listing_card_prefetch($rows);
    }
    return ['rows' => $rows, 'title' => $title];
}

// ══════════════════════════════════════════════════════════════════════════════
// سئوی آگهی غیرفعال (سند — Q17 / ردیف «آگهی منقضی» شیت تایتل)
// منقضی/فروخته/معاوضه‌شده تا ۳۰ روز از تغییر وضعیت: پاسخ ۲۰۰ + noindex.
// پس از مهلت: ۴۱۰، مگر مقصد ۳۰۱ تأییدشده‌ای ثبت شده باشد.
// ══════════════════════════════════════════════════════════════════════════════

if (!defined('SWAAPIN_LISTING_INACTIVE_WINDOW_DAYS')) {
    define('SWAAPIN_LISTING_INACTIVE_WINDOW_DAYS', 30);
}

/** وضعیت‌هایی که وارد پنجرهٔ ۳۰روزهٔ «آگهی غیرفعال» می‌شوند (نه رد/حذف ادمین). */
function swaapin_listing_is_inactive_status(string $status): bool {
    return in_array($status, ['expired', 'traded', 'sold'], true);
}

/** زمان تقریبی تغییر وضعیت از active (ثانیه). در نبود status_changed_at از updated_at/created_at. */
function swaapin_listing_inactive_since(array $listing): int {
    foreach (['status_changed_at', 'updated_at', 'created_at'] as $col) {
        $ts = strtotime((string) ($listing[$col] ?? ''));
        if ($ts) {
            return (int) $ts;
        }
    }
    return 0;
}

/** آیا آگهی غیرفعال هنوز داخل پنجرهٔ ۳۰روزهٔ پاسخ ۲۰۰+noindex است؟ */
function swaapin_listing_in_inactive_window(array $listing): bool {
    $since = swaapin_listing_inactive_since($listing);
    if ($since <= 0) {
        // زمان نامشخص → محافظه‌کارانه در پنجره بمان تا ریدایرکت/۴۱۰ ناخواسته رخ ندهد.
        return true;
    }
    return (time() - $since) < (SWAAPIN_LISTING_INACTIVE_WINDOW_DAYS * 86400);
}

/** مقصد ۳۰۱ تأییدشدهٔ آگهی (Q17). خانه یا مقصد نامعتبر پذیرفته نمی‌شود. */
function swaapin_listing_redirect_target(int $listingId): ?string {
    if ($listingId <= 0 || !db_has_table('listing_redirects')) {
        return null;
    }
    try {
        $row = DB::fetch('SELECT target_url FROM listing_redirects WHERE listing_id = ? LIMIT 1', [$listingId]);
    } catch (Throwable $e) {
        return null;
    }
    $url = trim((string) ($row['target_url'] ?? ''));
    if ($url === '') {
        return null;
    }
    if (!(str_starts_with($url, '/') || str_starts_with($url, 'http://') || str_starts_with($url, 'https://'))) {
        return null;
    }
    // مقصد باید یک صفحهٔ مشخص (نه خانه) باشد؛ خانه/دستهٔ نامرتبط مجاز نیست.
    $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
    if ($path === '') {
        return null;
    }
    return $url;
}

/**
 * آیا مسیر یک صفحهٔ لیستی ایندکس‌پذیر است؟ (فقط بررسی، بدون ثبت ایندکس)
 */
function seo_list_path_indexable(string $path, int $count, ?int $min = null): bool {
    $path = seo_normalize_index_path($path);
    if ($path === '') {
        return false;
    }
    if ($min === null) {
        $min = function_exists('swaapin_min_listings_for_index') ? swaapin_min_listings_for_index() : SWAAPIN_MIN_LISTINGS_FOR_INDEX;
    }
    // Keep read-only indexability checks aligned with seo_list_page_indexable():
    // even a previously indexed URL is noindex while its real inventory is zero.
    if ($count === 0) {
        return false;
    }
    if (seo_page_indexed_at($path) !== null) {
        return true;
    }
    if (seo_is_legacy_destination_path($path)) {
        return true;
    }
    return $count >= $min;
}

/**
 * شمارش آگهی‌های «واقعی» یک دامنهٔ مکان+دسته (+برند) — برای سنجش ایندکس‌پذیری مقصد.
 * موجودی واقعی = فعال + تأییدشده + غیرفروشی + غیر-seed، با شمارش یک‌بارهٔ نسخه‌های تکراری.
 */
function swaapin_listing_scope_count(?array $locationRow, int $categoryId, ?array $brandNode = null): int {
    $where  = [swaapin_real_listing_sql('l')];
    $params = [];
    if ($categoryId > 0) {
        $scope = function_exists('swaapin_category_descendant_ids') ? swaapin_category_descendant_ids($categoryId) : [];
        if (empty($scope)) {
            $scope = [$categoryId];
        }
        $scope = array_values(array_unique(array_map('intval', $scope)));
        $where[] = swaapin_listing_leaf_id_sql('l') . ' IN (' . implode(',', array_fill(0, count($scope), '?')) . ')';
        foreach ($scope as $sid) {
            $params[] = $sid;
        }
    }
    if ($locationRow && function_exists('swaapin_location_filter')) {
        $filt = swaapin_location_filter($locationRow);
        if (!empty($filt['cities'])) {
            $where[] = 'l.city IN (' . implode(',', array_fill(0, count($filt['cities']), '?')) . ')';
            foreach ($filt['cities'] as $cityName) {
                $params[] = $cityName;
            }
        }
    }
    if ($brandNode && !empty($brandNode['id']) && db_has_column('listings', 'brand_id')) {
        $where[]  = 'l.brand_id = ?';
        $params[] = (int) $brandNode['id'];
    }
    try {
        $row = DB::fetch(
            'SELECT COUNT(DISTINCT ' . swaapin_real_listing_dedup_key_sql('l') . ') AS c FROM listings l WHERE ' . implode(' AND ', $where),
            $params
        );
        return (int) ($row['c'] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * دقیق‌ترین مقصد لیستی ایندکس‌پذیر مرتبط با آگهی برای لینک «مشاهده همهٔ آگهی‌های …».
 * ترتیب از دقیق به گسترده: برند+دسته در مکان → دسته در مکان → برند+دسته کشور → دسته کشور.
 * خروجی: ['url' => string, 'label' => string] یا null.
 */
function swaapin_listing_related_target(array $listing): ?array {
    $catSlug = trim((string) ($listing['cat_slug'] ?? ''));
    $catName = trim((string) ($listing['cat_name'] ?? ''));
    $catId   = (int) ($listing['category_id'] ?? 0);
    if ($catSlug === '' || $catId <= 0) {
        return null;
    }

    // نردبان مکان از نزدیک به دور: شهر ← استان (سلسله‌مراتب جدول مکان، A03.1)
    $ladder = [];
    $locRow = null;
    if (!empty($listing['city']) && function_exists('swaapin_location_by_name')) {
        $locRow = swaapin_location_by_name((string) $listing['city'], 'city')
            ?? swaapin_location_by_name((string) $listing['city'], 'province');
    }
    if ($locRow && function_exists('swaapin_location_ancestors')) {
        foreach (array_reverse(swaapin_location_ancestors($locRow)) as $anc) {
            $lvl = (string) ($anc['level'] ?? '');
            if ($lvl === 'city' || $lvl === 'province') {
                $ladder[] = $anc;
            }
        }
    }

    $brandNode = null;
    $brandId   = (int) ($listing['brand_id'] ?? 0);
    if ($brandId > 0 && function_exists('swaapin_catalog_node_by_id')) {
        $brandNode = swaapin_catalog_node_by_id($brandId, $catId, 'brand');
    }
    $catRow = ['slug' => $catSlug, 'name' => $catName];

    // ساخت کاندیدها از دقیق به گسترده
    $candidates = [];
    foreach ($ladder as $anc) {
        if ($brandNode && function_exists('swaapin_catalog_url')) {
            $candidates[] = ['url' => swaapin_catalog_url($anc, $catRow, [$brandNode]), 'loc' => $anc, 'brand' => true];
        }
        $candidates[] = [
            'url'   => rtrim(swaapin_location_url($anc), '/') . '/' . rawurlencode($catSlug),
            'loc'   => $anc,
            'brand' => false,
        ];
    }
    if ($brandNode && function_exists('swaapin_catalog_url')) {
        $candidates[] = ['url' => swaapin_catalog_url(null, $catRow, [$brandNode]), 'loc' => null, 'brand' => true];
    }
    $candidates[] = [
        'url'   => rtrim(APP_URL, '/') . '/iran/' . rawurlencode($catSlug),
        'loc'   => null,
        'brand' => false,
    ];

    foreach ($candidates as $cand) {
        $path  = (string) parse_url($cand['url'], PHP_URL_PATH);
        $count = swaapin_listing_scope_count($cand['loc'], $catId, $cand['brand'] ? $brandNode : null);
        if (seo_list_path_indexable($path, $count)) {
            $locName = $cand['loc'] ? (' در ' . (string) $cand['loc']['name']) : '';
            $label   = 'مشاهده همهٔ آگهی‌های ' . ($catName !== '' ? $catName : 'مرتبط') . $locName;
            return ['url' => $cand['url'], 'label' => $label];
        }
    }
    return null;
}

/**
 * آگهی‌های مشابه بر پایهٔ دقیق‌ترین سطح موجود (سند — A12 + A03.1):
 * دستهٔ برگ + برند/مدل + محله → دسته + برند/مدل در شهر → دسته در شهر → دسته در کل کشور.
 * آگهی‌های فعال و تأییدشدهٔ غیر از خودِ آگهی برگردانده می‌شوند.
 */
function swaapin_related_listings_tiered(array $listing, int $need = 4, array $excludeIds = []): array {
    $need  = max(1, min(12, $need));
    $catId = (int) ($listing['category_id'] ?? 0);
    if ($catId <= 0) {
        return [];
    }

    $scope = function_exists('swaapin_category_descendant_ids') ? swaapin_category_descendant_ids($catId) : [];
    if (empty($scope)) {
        $scope = [$catId];
    }
    $scope = array_values(array_unique(array_map('intval', $scope)));

    $brandId = (int) ($listing['brand_id'] ?? 0);
    $modelId = (int) ($listing['model_id'] ?? 0);
    $hood    = trim((string) ($listing['neighborhood'] ?? ''));

    // شهرهای مؤثر (A03.1): نام شهر آگهی یا فرزندان مکان اگر سطح بالاتر باشد
    $cityNames = [];
    if (!empty($listing['city']) && function_exists('swaapin_location_by_name')) {
        $loc = swaapin_location_by_name((string) $listing['city'], 'city')
            ?? swaapin_location_by_name((string) $listing['city'], 'province')
            ?? swaapin_location_by_name((string) $listing['city'], 'region');
        if ($loc && function_exists('swaapin_location_filter')) {
            $cityNames = swaapin_location_filter($loc)['cities'] ?? [];
        }
        if (empty($cityNames)) {
            $cityNames = [(string) $listing['city']];
        }
    }

    $tiers = [
        ['brand' => $brandId, 'model' => $modelId, 'cities' => [],         'hood' => $hood], // دقیق‌ترین
        ['brand' => $brandId, 'model' => $modelId, 'cities' => $cityNames, 'hood' => ''],
        ['brand' => 0,        'model' => 0,        'cities' => $cityNames, 'hood' => ''],
        ['brand' => 0,        'model' => 0,        'cities' => [],         'hood' => ''],
    ];

    $rows    = [];
    $seen    = [];
    $usedSig = [];
    foreach ($excludeIds as $eid) {
        $seen[(int) $eid] = true;
    }
    $seen[(int) ($listing['id'] ?? 0)] = true;

    foreach ($tiers as $tier) {
        if (count($rows) >= $need) {
            break;
        }
        $sig = implode('|', [$tier['brand'], $tier['model'], implode(',', $tier['cities']), $tier['hood']]);
        if (isset($usedSig[$sig])) {
            continue;
        }
        $usedSig[$sig] = true;

        $where  = [listing_public_sql('l')];
        $params = [];
        $where[] = 'l.category_id IN (' . implode(',', array_fill(0, count($scope), '?')) . ')';
        foreach ($scope as $sid) {
            $params[] = $sid;
        }
        if ($tier['brand'] > 0 && db_has_column('listings', 'brand_id')) {
            $where[]  = 'l.brand_id = ?';
            $params[] = $tier['brand'];
        }
        if ($tier['model'] > 0 && db_has_column('listings', 'model_id')) {
            $where[]  = 'l.model_id = ?';
            $params[] = $tier['model'];
        }
        if (!empty($tier['cities'])) {
            $where[] = 'l.city IN (' . implode(',', array_fill(0, count($tier['cities']), '?')) . ')';
            foreach ($tier['cities'] as $cityName) {
                $params[] = $cityName;
            }
        }
        if ($tier['hood'] !== '' && db_has_column('listings', 'neighborhood')) {
            $where[]  = 'l.neighborhood = ?';
            $params[] = $tier['hood'];
        }
        if ($seen) {
            $where[] = 'l.id NOT IN (' . implode(',', array_fill(0, count($seen), '?')) . ')';
            foreach (array_keys($seen) as $sid) {
                $params[] = (int) $sid;
            }
        }
        $params[] = $need - count($rows);
        try {
            $got = DB::fetchAll(
                'SELECT l.*, u.name AS seller_name, u.avatar AS seller_avatar, u.rating AS seller_rating,
                        u.city AS seller_city, c.name AS cat_name, c.slug AS cat_slug,
                        (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb
                 FROM listings l
                 JOIN users u ON u.id = l.user_id
                 JOIN categories c ON c.id = l.category_id
                 WHERE ' . implode(' AND ', $where) . '
                 ORDER BY l.created_at DESC, l.id DESC
                 LIMIT ?',
                $params
            );
        } catch (Throwable $e) {
            $got = [];
        }
        foreach ($got as $g) {
            $gid = (int) $g['id'];
            if (isset($seen[$gid])) {
                continue;
            }
            $seen[$gid] = true;
            $rows[]     = $g;
        }
    }

    if (!empty($rows)) {
        listing_card_prefetch($rows);
    }
    return $rows;
}
