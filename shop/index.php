<?php

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';

$user = auth_user();

$slug = normalize_shop_slug((string)($_GET['slug'] ?? ''));

if ($slug === '') {
    http_response_code(404);
    include __DIR__ . '/../404.php';
    exit;
}

// ۴۱۰ Gone — فروشگاه تستی (نقشهٔ ۳۰۱ / Q05)
if (store_is_blocked_slug($slug)) {
    require __DIR__ . '/../410.php';
    exit;
}

$hasStoreTypeCol = db_has_column('users', 'store_type');
$storeUser = DB::fetch(
    'SELECT id, store_name, store_description, store_banner, avatar, store_address, store_phone,
            store_website, store_instagram, store_telegram, store_opening_hours, store_lat, store_lng,
            name, rating AS seller_rating, rating_count AS seller_rating_count, city AS seller_city, created_at, seller_type'
    . ($hasStoreTypeCol ? ', store_type' : '')
    . ' FROM users
     WHERE store_slug = ? AND (seller_type = "store" OR (store_name IS NOT NULL AND store_name != ""))
     LIMIT 1',
    [$slug]
);

if (!$storeUser) {
    // نگاشت نام فارسی قدیمی فروشگاه → slug کانونیکال (نقشهٔ ۳۰۱ — ۸ مورد ۴۰۴ در سرچ کنسول)
    $byName = DB::fetch(
        'SELECT store_slug FROM users
         WHERE store_name = ? AND store_slug IS NOT NULL AND store_slug != ""
         LIMIT 1',
        [$slug]
    );
    if ($byName && (string)$byName['store_slug'] !== '') {
        header('Location: ' . APP_URL . '/shop/' . rawurlencode((string)$byName['store_slug']), true, 301);
        exit;
    }
    http_response_code(404);
    include __DIR__ . '/../404.php';
    exit;
}

$listings = DB::fetchAll(
    'SELECT l.*, u.name AS seller_name, u.rating AS seller_rating, u.city AS seller_city,
            c.name AS cat_name, c.slug AS cat_slug,
            (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb
     FROM listings l
     JOIN users u ON u.id = l.user_id
     JOIN categories c ON c.id = l.category_id
     WHERE l.user_id = ? AND l.status = "active" AND l.review_status = "approved"
     ORDER BY (l.vip_until > NOW()) DESC, (l.featured_until > NOW()) DESC, (l.bump_until > NOW()) DESC, l.created_at DESC, l.id DESC',
    [(int)$storeUser['id']]
);

$storeListingCount = count($listings);

// موجودی واقعی فروشگاه برای تصمیم ایندکس (سند — تغییر ۱): seed حذف و نسخه‌های تکراری
// یک فروشنده برای همان کالا یک‌بار شمرده می‌شوند.
$storeRealCount = $storeListingCount;
if (function_exists('swaapin_real_listing_sql') && function_exists('swaapin_real_listing_dedup_key_sql')) {
    try {
        $rc = DB::fetch(
            'SELECT COUNT(DISTINCT ' . swaapin_real_listing_dedup_key_sql('l') . ') AS c
             FROM listings l WHERE ' . swaapin_real_listing_sql('l') . ' AND l.user_id = ?',
            [(int) $storeUser['id']]
        );
        $storeRealCount = (int) ($rc['c'] ?? 0);
    } catch (Throwable $e) {
        $storeRealCount = $storeListingCount;
    }
}

// سئو: قالب صفحه فروشگاه طبق شیت «قالب تایتل و H1» — Title: «فروشگاه {نام} در {شهر}»،
// H1: نام کامل فروشگاه؛ در نبود مکان، قالب کوتاه استفاده میشود و متن وسط کلمه بریده نمیشود.
$storeName = trim((string)($storeUser['store_name'] ?? '')) ?: trim((string)($storeUser['name'] ?? ''));
$storeCity = trim((string)($storeUser['seller_city'] ?? ''));
$storeLocPhrase = $storeCity !== '' ? 'در ' . $storeCity : '';

$fitMeta = static function (array $candidates, int $max): string {
    $first = '';
    foreach ($candidates as $cand) {
        $cand = trim((string) $cand);
        if ($cand === '') { continue; }
        if ($first === '') { $first = $cand; }
        if (mb_strlen($cand) <= $max) { return $cand; }
    }
    return $first;
};

$title = $fitMeta([
    $storeLocPhrase !== '' ? 'فروشگاه ' . $storeName . ' ' . $storeLocPhrase : '',
    'فروشگاه ' . $storeName,
], 60);
$h1 = $storeName;
if ($storeListingCount > 0) {
    $descLead = $storeLocPhrase !== '' ? 'آگهیهای ' . $storeName . ' ' . $storeLocPhrase : 'آگهیهای ' . $storeName;
    $desc = $fitMeta([
        $descLead . ': ' . fmt_num($storeListingCount) . ' کالا برای فروش و معاوضه.',
        $descLead . ' در سواپین.',
    ], 150);
} else {
    $desc = $fitMeta([
        $storeLocPhrase !== '' ? 'اطلاعات فروشگاه ' . $storeName . ' ' . $storeLocPhrase . ' را در سواپین ببینید.' : '',
        'اطلاعات فروشگاه ' . $storeName . ' را در سواپین ببینید.',
    ], 150);
}
$canonical = APP_URL . '/shop/' . $slug;

// قانون A11: فروشگاه فقط با حداقل ۶ آگهی فعال ایندکس می‌شود؛ پس از اولین ایندکس
// همیشه ایندکس می‌ماند (ثبت تاریخ اولین ایندکس در listing_index_status).
$storeIndexable = function_exists('seo_list_page_indexable')
    ? seo_list_page_indexable($canonical, $storeRealCount)
    : ($storeRealCount >= SWAAPIN_MIN_LISTINGS_FOR_INDEX);
$robotsMeta = $storeIndexable ? 'index, follow' : 'noindex, follow';

$ogImage = LOGO_URL;
if (!empty($storeUser['store_banner'])) {
    $ogImage = UPLOAD_URL . $storeUser['store_banner'];
} elseif (!empty($storeUser['avatar'])) {
    $isExternal = preg_match('#^https?://#i', $storeUser['avatar']) === 1 || str_starts_with($storeUser['avatar'], '//');
    $ogImage = $isExternal ? $storeUser['avatar'] : UPLOAD_URL . $storeUser['avatar'];
}

// امتیاز ساختاریافته فقط با امتیاز واقعی (دارای تعداد نظرات) و مقدار در بازهٔ معتبر ۱ تا ۵ ثبت میشود.
// فروشگاه بدون امتیاز واقعی هیچ aggregateRating نمیگیرد تا خطای «Review snippets» ندهد.
$storeRatingCount = (int)($storeUser['seller_rating_count'] ?? 0);
$storeRatingValue = (float)($storeUser['seller_rating'] ?? 0);
$storeAggregateRating = null;
if ($storeRatingCount > 0 && $storeRatingValue > 0) {
    $storeAggregateRating = [
        '@type'       => 'AggregateRating',
        'ratingValue' => round(max(1.0, min(5.0, $storeRatingValue)), 1),
        'bestRating'  => 5,
        'worstRating' => 1,
        'ratingCount' => $storeRatingCount,
    ];
}

$storeJsonLd = [
    '@context' => 'https://schema.org',
    '@type'    => 'Store',
    'name'     => $storeUser['store_name'] ?? $storeUser['name'],
    'description' => $storeUser['store_description'] ?? '',
    'url'      => $canonical,
    'telephone' => $storeUser['store_phone'] ?? '',
    'address'   => $storeUser['store_address'] ?? '',
    'image'     => $ogImage,
    'geo'       => (!empty($storeUser['store_lat']) && !empty($storeUser['store_lng'])) ? [
        '@type'     => 'GeoCoordinates',
        'latitude'  => (float)$storeUser['store_lat'],
        'longitude' => (float)$storeUser['store_lng'],
    ] : null,
    'openingHours' => $storeUser['store_opening_hours'] ?? '',
];
if ($storeAggregateRating !== null) {
    $storeJsonLd['aggregateRating'] = $storeAggregateRating;
}

render_head($title, $desc, [
    'canonical' => $canonical,
    'robots'    => $robotsMeta,
    'og_type'   => 'profile',
    'og_image'  => $ogImage,
    'json_ld'   => $storeJsonLd,
]);

render_navbar($user);

$bannerUrl = '';
if (!empty($storeUser['store_banner'])) {
    $bannerUrl = UPLOAD_URL . $storeUser['store_banner'];
}
?>

<main id="main-content">
    <?php if ($bannerUrl): ?>
    <div class="store-banner-wrapper">
        <img src="<?= h($bannerUrl) ?>" alt="<?= h($storeUser['store_name'] ?? $storeUser['name']) ?>" class="store-banner-img">
    </div>
    <?php else: ?>
    <div class="store-banner-wrapper store-banner--placeholder">
        <div class="store-banner-placeholder-inner">
            <i class="bi bi-shop-window"></i>
        </div>
    </div>
    <?php endif; ?>

    <section class="section-sm store-profile-section">
        <div class="container">
            <div class="store-profile-header">
                <div class="store-profile-header__avatar">
                    <?php if (!empty($storeUser['store_banner'])): ?>
                      <img src="<?= h(UPLOAD_URL . $storeUser['store_banner']) ?>" alt="<?= h($storeUser['store_name'] ?? $storeUser['name']) ?>" class="avatar avatar--lg" style="object-fit:cover;border:3px solid var(--surface, #fff)">
                    <?php else: ?>
                      <?= avatar_html($storeUser['avatar'] ?? null, $storeUser['store_name'] ?? $storeUser['name'], 'lg') ?>
                    <?php endif; ?>
                </div>
                <div class="store-profile-header__info">
                    <div class="d-flex align-center gap-2 flex-wrap mb-2">
                        <h1 class="store-profile__name mb-0"><?= h($h1) ?></h1>
                        <?php if (is_store_seller($storeUser)): ?>
                        <span class="badge badge-success" title="فروشنده تاییدشده">
                            <i class="bi bi-patch-check-fill"></i> تاییدشده
                        </span>
                        <?php endif; ?>
                    </div>
                    <div class="store-profile-header__meta d-flex align-center gap-3 flex-wrap">
                        <?php if (!empty($storeUser['seller_city'])): ?>
                        <span><i class="bi bi-geo-alt"></i> <?= h($storeUser['seller_city']) ?></span>
                        <?php endif; ?>
                        <?php if (!empty($storeUser['seller_rating'])): ?>
                        <span class="store-rating">
                            <i class="bi bi-star-fill"></i>
                            <span><?= number_format((float)$storeUser['seller_rating'], 1) ?></span>
                            <span class="text-muted fs-xs">از ۵</span>
                        </span>
                        <?php endif; ?>
                        <span class="text-muted fs-xs">
                            <i class="bi bi-calendar3"></i>
                            عضو از <?= h(timeago($storeUser['created_at'])) ?>
                        </span>
                    </div>
                </div>
            </div>

            <div class="store-grid">
                <aside class="store-sidebar">
                    <div class="card store-contact-card">
                        <h3 class="store-sidebar__title mb-4"><i class="bi bi-info-circle"></i> اطلاعات فروشگاه</h3>

                        <ul class="store-contact-list">
                            <?php if (!empty($storeUser['store_phone'])): ?>
                            <li>
                                <i class="bi bi-telephone"></i>
                                <span class="store-contact__label">تلفن:</span>
                                <a href="tel:<?= h($storeUser['store_phone']) ?>" dir="ltr"><?= h($storeUser['store_phone']) ?></a>
                            </li>
                            <?php endif; ?>

                            <?php if (!empty($storeUser['store_address'])): ?>
                            <li>
                                <i class="bi bi-geo-alt-fill"></i>
                                <span class="store-contact__label">آدرس:</span>
                                <span><?= h($storeUser['store_address']) ?></span>
                            </li>
                            <?php endif; ?>

                            <?php if (!empty($storeUser['store_website'])): ?>
                            <li>
                                <i class="bi bi-globe"></i>
                                <span class="store-contact__label">وب‌سایت:</span>
                                <?php
                                $ws = $storeUser['store_website'];
                                if (!preg_match('#^https?://#i', $ws)) $ws = 'https://' . $ws;
                                ?>
                                <a href="<?= h($ws) ?>" target="_blank" rel="noopener noreferrer" dir="ltr"><?= h($storeUser['store_website']) ?></a>
                            </li>
                            <?php endif; ?>

                            <?php if (!empty($storeUser['store_instagram'])): ?>
                            <li>
                                <i class="bi bi-instagram"></i>
                                <span class="store-contact__label">اینستاگرام:</span>
                                <?php
                                $ig = $storeUser['store_instagram'];
                                if (!preg_match('#^https?://#i', $ig)) {
                                    $ig = preg_replace('#^@#', '', $ig);
                                    $ig = 'https://instagram.com/' . $ig;
                                }
                                ?>
                                <a href="<?= h($ig) ?>" target="_blank" rel="noopener noreferrer" dir="ltr"><?= h($storeUser['store_instagram']) ?></a>
                            </li>
                            <?php endif; ?>

                            <?php if (!empty($storeUser['store_telegram'])): ?>
                            <li>
                                <i class="bi bi-telegram"></i>
                                <span class="store-contact__label">تلگرام:</span>
                                <?php
                                $tg = $storeUser['store_telegram'];
                                if (!preg_match('#^https?://#i', $tg)) {
                                    $tg = preg_replace('#^@#', '', $tg);
                                    $tg = 'https://t.me/' . $tg;
                                }
                                ?>
                                <a href="<?= h($tg) ?>" target="_blank" rel="noopener noreferrer" dir="ltr"><?= h($storeUser['store_telegram']) ?></a>
                            </li>
                            <?php endif; ?>

                            <?php if (!empty($storeUser['store_opening_hours'])): ?>
                            <li>
                                <i class="bi bi-clock"></i>
                                <span class="store-contact__label">ساعات کاری:</span>
                                <span><?= h($storeUser['store_opening_hours']) ?></span>
                            </li>
                            <?php endif; ?>
                        </ul>

                        <?php if (!empty($storeUser['store_lat']) && !empty($storeUser['store_lng'])): ?>
                        <div class="store-map-placeholder mt-4">
                            <i class="bi bi-geo-alt"></i>
                            <div>
                                <strong>موقعیت روی نقشه</strong>
                                <div class="fs-xs text-muted mt-1">
                                    lat: <?= h($storeUser['store_lat']) ?> , lng: <?= h($storeUser['store_lng']) ?>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </aside>

                <section class="store-main">
                    <?php if (!empty($storeUser['store_description'])): ?>
                    <div class="card mb-5 p-4" style="padding: 15px;">
                        <h3 class="store-sidebar__title mb-3"><i class="bi bi-file-text"></i> درباره فروشگاه</h3>
                        <div class="store-description">
                            <?= nl2br(h($storeUser['store_description'])) ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="d-flex align-center justify-between mb-4">
                        <h2 class="mb-0">
                            <i class="bi bi-box-seam"></i>
                            محصولات فروشگاه
                            <span class="badge badge-primary ml-2"><?= fmt_num(count($listings)) ?></span>
                        </h2>
                    </div>

                    <?php if (empty($listings)): ?>
                    <div class="empty-state">
                        <i class="bi bi-box-seam"></i>
                        <h3>هنوز محصولی ثبت نشده</h3>
                        <p>این فروشگاه هنوز محصولی در سواَپین ثبت نکرده است.</p>
                    </div>
                    <?php else: ?>
                    <div class="all-listings-grid">
                        <?php listing_card_prefetch($listings); ?>
                        <?php foreach ($listings as $l): ?>
                        <div class="all-page-listing-card">
                            <?php include __DIR__ . '/../includes/listing_card.php'; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>
    </section>
</main>

<style>
.store-banner-wrapper {
    width: 100%;
    max-height: 320px;
    overflow: hidden;
    background: linear-gradient(135deg, var(--primary) 0%, var(--accent) 100%);
    position: relative;
}
.store-banner-img {
    width: 100%;
    height: 320px;
    object-fit: cover;
    display: block;
}
.store-banner--placeholder .store-banner-placeholder-inner {
    height: 220px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: rgba(255,255,255,0.3);
}
.store-banner--placeholder .store-banner-placeholder-inner i {
    font-size: 6rem;
}
.store-profile-section {
    margin-top: -80px;
    position: relative;
    z-index: 2;
}
.store-profile-header {
    background: var(--bg-card, #fff);
    border-radius: 16px;
    padding: 1.5rem 2rem;
    box-shadow: 0 4px 20px rgba(0,0,0,0.06);
    display: flex;
    align-items: flex-end;
    gap: 1.5rem;
    margin-bottom: 2rem;
    flex-wrap: wrap;
}
.store-profile-header__avatar .avatar {
    width: 120px;
    height: 120px;
    border: 4px solid #fff;
    box-shadow: 0 4px 12px rgba(0,0,0,0.1);
    background: var(--bg-card, #fff);
}
.store-profile__name {
    font-size: 1.75rem;
    font-weight: 800;
}
.store-profile-header__meta span {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
.store-rating i {
    color: #f59e0b;
}
.store-grid {
    display: grid;
    grid-template-columns: 320px 1fr;
    gap: 1.5rem;
}
@media (max-width: 991px) {
    .store-grid {
        grid-template-columns: 1fr;
    }
    .store-banner-img {
        height: 260px;
    }
    .store-profile-header__avatar .avatar {
        width: 90px;
        height: 90px;
    }
    .store-profile-section {
        margin-top: -50px;
    }
}
.store-sidebar__title {
    font-size: 1.1rem;
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.store-contact-card {
    padding: 1.5rem;
    position: sticky;
    top: 1rem;
}
.store-contact-list {
    list-style: none;
    padding: 0;
    margin: 0;
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
}
.store-contact-list li {
    display: flex;
    align-items: flex-start;
    gap: 0.65rem;
    font-size: 0.925rem;
}
.store-contact-list li i {
    color: var(--primary);
    margin-top: 2px;
    font-size: 1rem;
    width: 20px;
    flex-shrink: 0;
}
.store-contact__label {
    color: var(--text-muted);
    font-size: 0.85rem;
    min-width: 70px;
    display: inline-block;
}
.store-contact-list a {
    color: var(--text);
    text-decoration: none;
}
.store-contact-list a:hover {
    color: var(--primary);
}
.store-map-placeholder {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    padding: 1rem;
    background: var(--bg-muted, #f6f8fb);
    border-radius: 10px;
    border: 1px dashed var(--border-color, #e1e1e1);
}
.store-map-placeholder > i {
    font-size: 1.5rem;
    color: var(--primary);
}
.store-description {
    line-height: 1.9;
    color: var(--text-secondary);
}
</style>

<?php render_footer(); ?>
