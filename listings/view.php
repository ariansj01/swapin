<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/geo.php';
require_once __DIR__ . '/../includes/iso.php';
require_once __DIR__ . '/../includes/multi_trade.php';

// کش صفحه (آگهی) — فقط برای درخواست GET و بازدیدکنندهٔ بدون سشن (Googlebot).
page_cache_try_serve('listing', 300);

$user = auth_user();
$id   = (int)($_GET['id'] ?? 0);

$isoReverseMatches = [];
$myIsoForListing = [];

$usersCols = db_table_columns('users');
$selectStoreCols = '';
if (in_array('store_name', $usersCols)) $selectStoreCols .= ', u.store_name';
if (in_array('store_slug', $usersCols)) $selectStoreCols .= ', u.store_slug';
if (in_array('seller_type', $usersCols)) $selectStoreCols .= ', u.seller_type';

$listing = DB::fetch(
    'SELECT l.*, u.name AS seller_name, u.avatar AS seller_avatar, u.rating AS seller_rating, u.rating_count AS seller_rating_count,
            u.city AS seller_city, u.credit_balance AS seller_credits, u.verification_level,
            u.created_at AS seller_since, c.name AS cat_name, c.slug AS cat_slug,
            wc.name AS want_cat_name,
            t.id AS trade_id, t.status AS trade_status, t.user_a_id, t.user_b_id' . $selectStoreCols . '
     FROM listings l
     JOIN users u ON u.id = l.user_id
     JOIN categories c ON c.id = ' . swaapin_listing_leaf_id_sql('l') . '
     LEFT JOIN categories wc ON wc.id = l.want_category_id
     LEFT JOIN trades t ON (t.listing_a_id = l.id OR t.listing_b_id = l.id) AND t.status IN (\'in_progress\', \'user_a_confirmed\', \'user_b_confirmed\')
     WHERE l.id = ?',
    [$id]
);

$isOwner = $user && $listing && (int)$user['id'] === (int)$listing['user_id'];
$isAdmin = $user && is_admin_user($user);

if ($listing && db_has_table('iso_requests') && ($listing['status'] ?? '') === 'active') {
    $isoReverseMatches = iso_find_reverse_matches_for_listing($id, 8);
    if ($isOwner) {
        $myIsoForListing = iso_listing_has_active_requests($id, (int)$user['id']);
    }
}

if (!$listing) {
    http_response_code(404);
    render_head('آگهی یافت نشد', '', ['robots' => 'noindex, nofollow']);
    render_navbar($user);
    echo '<main id="main-content" class="section"><div class="container"><div class="empty-state"><i class="bi bi-exclamation-circle"></i><h1>آگهی یافت نشد</h1><p>این آگهی ممکن است حذف یا معامله شده باشد.</p><a href="' . APP_URL . '/" class="btn btn-primary">مرور آگهی‌ها</a></div></div></main>';
    render_footer();
    exit;
}

$reviewStatus = $listing['review_status'] ?? 'approved';
$listingNoindex = false;
// آگهی غیرفعال (منقضی/فروخته/معاوضه‌شده): پاسخ ۲۰۰+noindex تا ۳۰ روز، سپس ۴۱۰/۳۰۱ (سند — Q17).
$listingInactive = swaapin_listing_is_inactive_status((string) $listing['status']);

// آدرس کانونیکال آگهی: /{fa-slug}/{id} (بدون پیشوند /v/ طبق معماری سئو)
$_listingSlug = listing_slug((string) ($listing['title'] ?? ''));
$listingPath  = $_listingSlug !== '' ? '/' . $_listingSlug . '/' . $id : '/' . $id;

if (!$isOwner && !$isAdmin) {

    // آگهی رد‌شده یا حذف‌شده → 410 Gone (حذف سریع از ایندکس گوگل؛ هم‌راستا با Q17/Q01).
    if ($reviewStatus === 'rejected' || $listing['status'] === 'deleted') {
        require __DIR__ . '/../410.php';
        exit;
    }

    // آگهی در انتظار تأیید → 404 (هنوز منتشر نشده است).
    if ($reviewStatus !== 'approved') {
        require __DIR__ . '/../404.php';
        exit;
    }

    // آگهی غیرفعال (منقضی/فروخته/معاوضه‌شده) — سرنوشت URL طبق Q17:
    // تا ۳۰ روز از تغییر وضعیت: ۲۰۰ + noindex (با حفظ تجربهٔ کاربر)؛
    // پس از ۳۰ روز: ۴۱۰، مگر مقصد ۳۰۱ تأییدشده‌ای ثبت شده باشد.
    if ($listingInactive) {
        if (swaapin_listing_in_inactive_window($listing)) {
            $listingNoindex = true;
        } else {
            $redirectTarget = swaapin_listing_redirect_target((int) $listing['id']);
            if ($redirectTarget !== null) {
                header('Location: ' . $redirectTarget, true, 301);
                exit;
            }
            require __DIR__ . '/../410.php';
            exit;
        }
    }
} elseif ($listingInactive) {
    // مالک/ادمین: نمایش برای مدیریت، اما صفحه نباید ایندکس شود.
    $listingNoindex = true;
}

// زمینه رفتار (فاز ۱): ثبت بازدید آگهی از سمت کلاینت با ابعاد ساختاریافته
$GLOBALS['swaapin_behavior_context'] = [
    'page_type'     => 'listing',
    'default_event' => 'view_listing',
    'listing_id'    => (int)$listing['id'],
    'category_id'   => (int)($listing['category_id'] ?? 0),
    'brand_id'      => (int)($listing['brand_id'] ?? 0),
    'model_id'      => (int)($listing['model_id'] ?? 0),
];

// Increment views
DB::query('UPDATE listings SET views = views + 1 WHERE id = ?', [$id]);

// Images
$images = DB::fetchAll('SELECT * FROM listing_images WHERE listing_id = ? ORDER BY is_primary DESC, sort_order', [$id]);

// Existing offers from current user
$myOffer = $user ? DB::fetch(
    'SELECT * FROM trade_offers
     WHERE listing_id = ? AND from_user_id = ? AND (flow_type IS NULL OR flow_type = "user_to_user")
       AND status = "pending" LIMIT 1',
    [$id, $user['id']]
) : null;

$myStoreOffer = null;
if ($user && store_swap_flow_enabled()) {
    $activeStatuses = store_swap_active_statuses();
    $statusPh = implode(',', array_fill(0, count($activeStatuses), '?'));
    $myStoreOffer = DB::fetch(
        "SELECT * FROM trade_offers
         WHERE listing_id = ? AND from_user_id = ? AND flow_type = 'user_to_store'
           AND status IN ({$statusPh}) LIMIT 1",
        array_merge([$id, $user['id']], $activeStatuses)
    );
}

$hasPendingOffer = $myOffer || $myStoreOffer;

// User's active listings for offer
$myListings = $user ? DB::fetchAll(
    'SELECT l.id, l.title, l.condition, l.estimated_value, i.filename AS thumb
     FROM listings l
     LEFT JOIN listing_images i ON i.listing_id = l.id AND i.is_primary = 1
     WHERE l.user_id = ? AND l.status = "active" AND l.review_status = "approved" AND l.id != ?
     ORDER BY l.created_at DESC',
    [$user['id'], $id]
) : [];

// Saved?
$isSaved = $user ? (bool)DB::fetch(
    'SELECT 1 FROM saved_listings WHERE user_id = ? AND listing_id = ?', [$user['id'], $id]
) : false;

// Multi-trade check
$mtListingRoom = multi_trade_open_rooms_by_listing()[(int)$listing['id']] ?? null;

// آگهی‌های مشابه: دقیق‌ترین سطح موجود (سند — A12 + A03.1)
// دستهٔ برگ + برند/مدل + محله → دسته + برند/مدل در شهر → دسته در شهر → دسته در کل کشور.
$related = [];
if (function_exists('swaapin_related_listings_tiered')) {
    $related = swaapin_related_listings_tiered($listing, 4);
} else {
    $related = DB::fetchAll(
        'SELECT l.*, u.name AS seller_name, u.avatar AS seller_avatar, u.rating AS seller_rating,
                c.name AS cat_name,
                (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb' . $selectStoreCols . '
         FROM listings l
         JOIN users u ON u.id = l.user_id
         JOIN categories c ON c.id = l.category_id
         WHERE l.category_id = ? AND l.id != ? AND l.status = "active" AND l.review_status = "approved"
         ORDER BY l.created_at DESC LIMIT 4',
        [$listing['category_id'], $id]
    );
}

// تکمیل «آگهی‌های مشابه» با همان منطق پر کردن صفحه‌های لیستی (سند — ۶-۵ و Q17):
// اگر آگهی کافی در دقیق‌ترین سطح نبود، از سطوح بالاتر مکان و سپس دسته پر می‌شود.
if (count($related) < 4 && function_exists('swaapin_fallback_listings')) {
    $relLocRow = null;
    if (!empty($listing['city']) && function_exists('swaapin_location_by_name')) {
        $relLocRow = swaapin_location_by_name((string) $listing['city'], 'city')
            ?? swaapin_location_by_name((string) $listing['city'], 'province')
            ?? swaapin_location_by_name((string) $listing['city'], 'region')
            ?? swaapin_location_by_name((string) $listing['city'], 'neighborhood');
    }
    $relCatRow  = DB::fetch('SELECT id, name, parent_id FROM categories WHERE id = ? LIMIT 1', [(int) $listing['category_id']]);
    $relExclude = array_merge([(int) $listing['id']], array_map(static fn($r) => (int) $r['id'], $related));
    $relFill    = swaapin_fallback_listings($relLocRow, $relCatRow, $relExclude, 4 - count($related));
    foreach ($relFill['rows'] as $r) {
        $related[] = $r;
    }
}

// لینک «مشاهده همهٔ آگهی‌های …» → دقیق‌ترین مقصد لیستی ایندکس‌پذیر مرتبط (سند — Q17).
$relatedTarget = function_exists('swaapin_listing_related_target') ? swaapin_listing_related_target($listing) : null;

// Handle offer submission
$offerError   = '';
$offerSuccess = '';
require_once __DIR__ . '/../includes/listing_offer_input.php';
$creditDigits = 0;
if ($user && $myListings && !$mtListingRoom) {
    try {
        $creditColumn = DB::fetch("SHOW COLUMNS FROM trade_offers WHERE Field = 'offer_credit'");
        $creditDigits = listing_credit_digits((string)($creditColumn['Type'] ?? ''));
    } catch (Throwable) {
        // Unverified precision blocks cash differences, not viewing or item-only offers.
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    csrf_verify_or_fail();
    rate_limit_ip_or_fail('listing_action', 40, 900);
    if (!$user) {
        header('Location: ' . APP_URL . '/auth/login?redirect=' . urlencode($listingPath)); exit;
    }
    if ($_POST['action'] === 'make_offer') {
        if ($listing['user_id'] == $user['id']) {
            $offerError = 'نمی‌توانید برای آگهی خودتان پیشنهاد بدهید.';
        } elseif ($listingInactive) {
            $offerError = 'این آگهی غیرفعال است و امکان ارسال پیشنهاد برای آن وجود ندارد.';
        } elseif ($hasPendingOffer) {
            $offerError = 'شما از قبل یک پیشنهاد فعال برای این آگهی دارید.';
        } else {
            $fields = listing_offer_fields($_POST, $creditDigits);
            [$offerType, $offerListingId, $offerCredit] = $fields ?? [null, null, 0];
            $message = clean($_POST['message'] ?? '');
            if (!$fields) {
                $offerError = 'نوع پیشنهاد، کالا یا مبلغ اختلاف قیمت معتبر نیست.';
            }

            if ($offerType === 'item') {
                if (!$myListings) {
                    $offerError = 'شما کالایی ندارید. ابتدا کالای خود را ثبت کنید.';
                } elseif (!$offerListingId) {
                    $offerError = 'لطفاً یکی از کالاهای خود را انتخاب کنید.';
                } elseif (!DB::fetch(
                    'SELECT id FROM listings WHERE id = ? AND user_id = ? AND status = "active" AND review_status = "approved"',
                    [$offerListingId, $user['id']]
                )) {
                    $offerError = 'آگهی انتخاب‌شده برای پیشنهاد معتبر نیست یا متعلق به شما نیست.';
                }
            } elseif ($offerType === 'message') {
                if (empty($message)) {
                    $offerError = 'برای ارسال پیشنهاد بدون کالا، لطفاً پیامی وارد کنید.';
                }
            }
            


            if (!$offerError) {
                $offerListing = $offerListingId
                    ? DB::fetch('SELECT estimated_value FROM listings WHERE id = ?', [$offerListingId])
                    : null;
                $tradeValue = kyc_trade_value_from_listings(
                    $listing,
                    $offerListing
                );
                if ($kycErr = kyc_check_trade($user, $tradeValue)) {
                    $offerError = $kycErr;
                }
            }

            if (!$offerError) {
                $offerTypeInsert = 'item';
                if ($offerType === 'message') {
                    $offerTypeInsert = 'message';
                } elseif ($offerType === 'swap' || $offerListingId) {
                    $offerTypeInsert = 'swap';
                } elseif ($offerType === 'buy') {
                    $offerTypeInsert = 'buy';
                }
                $newOfferId = DB::insert('trade_offers', [
                    'listing_id'       => $id,
                    'from_user_id'     => $user['id'],
                    'offer_listing_id' => $offerListingId,
                    'offer_type'       => $offerTypeInsert,
                    'offer_credit'     => $offerCredit,
                    'message'          => $message ?: null,
                    'status'           => 'pending',
                ]);
                require_once __DIR__ . '/../includes/behavior.php';
                behavior_record_business_event('offer_create', (int)$user['id'], 'offer', (int)$newOfferId, [
                    'category_id' => (int)$listing['category_id'],
                    'meta' => ['listing_id' => (int)$id],
                ]);
                // Notify listing owner via message
                $threadId = 'offer_' . uniqid();
                $offerBody = $message ?: 'برای آگهی «' . $listing['title'] . '» پیشنهاد دادم.';

                DB::insert('messages', [
                    'thread_id'    => $threadId,
                    'from_user_id' => $user['id'],
                    'to_user_id'   => $listing['user_id'],
                    'offer_id'     => $newOfferId,
                    'body'         => $offerBody,
                ]);
                $offerSuccess = 'پیشنهاد ارسال شد! فروشنده مطلع می‌شود.';
                if ((int)($_POST['as_group'] ?? 0) === 1 && multi_trade_enabled()) {
                    $res = multi_trade_request_on_offer($newOfferId, (int)$user['id']);
                    if (!isset($res['error'])) {
                        $offerSuccess = 'پیشنهاد ارسال شد و درخواست مبادله چندنفره ثبت شد.';
                    }
                }
                $myOffer = DB::fetch('SELECT * FROM trade_offers WHERE listing_id = ? AND from_user_id = ? ORDER BY id DESC LIMIT 1', [$id, $user['id']]);
            }
        }
    } elseif ($_POST['action'] === 'buy_now') {
        $offerError = 'خرید مستقیم در سواَپین غیرفعال است؛ فقط معاوضه مجاز است.';
    } elseif ($_POST['action'] === 'request_inspection') {
        if (!$user || (int)$listing['user_id'] !== (int)$user['id']) {
            $offerError = 'فقط صاحب آگهی می‌تواند بازرسی درخواست کند.';
        } else {
            $result = request_expert_inspection($id, $user['id']);
            if (isset($result['error'])) {
                $offerError = $result['error'];
            } else {
                $offerSuccess = 'درخواست بازرسی کارشناس ثبت شد! تیم با شما تماس می‌گیرد.';
                $listing = DB::fetch(
                    'SELECT l.*, u.name AS seller_name, u.avatar AS seller_avatar, u.rating AS seller_rating, u.rating_count AS seller_rating_count,
                            u.city AS seller_city, u.credit_balance AS seller_credits, u.verification_level,
                            u.created_at AS seller_since, c.name AS cat_name, c.slug AS cat_slug' . $selectStoreCols . '
                     FROM listings l JOIN users u ON u.id = l.user_id JOIN categories c ON c.id = l.category_id WHERE l.id = ?',
                    [$id]
                );
            }
        }
    } elseif ($_POST['action'] === 'request_group') {
        $offerId = (int)($_POST['offer_id'] ?? 0);
        if ($offerId) {
            $res = multi_trade_request_on_offer($offerId, $user['id']);
            if (isset($res['error'])) {
                $offerError = $res['error'];
            } else {
                $offerSuccess = 'درخواست مبادله چندنفره ثبت شد و به طرف مقابل اطلاع داده شد.';
            }
            $myOffer = DB::fetch(
                'SELECT * FROM trade_offers
                 WHERE listing_id = ? AND from_user_id = ? AND (flow_type IS NULL OR flow_type = "user_to_user")
                   AND status = "pending" LIMIT 1',
                [$id, $user['id']]
            );
        }
    } elseif ($_POST['action'] === 'mt_join_request') {
        $roomId = (int)($_POST['room_id'] ?? 0);
        $offerListingId = (int)($_POST['offer_listing_id'] ?? 0);
        if (!$roomId) {
            $offerError = 'اتاق معتبر یافت نشد.';
        } elseif (!$offerListingId) {
            $offerError = 'لطفاً یکی از کالاهای خود را انتخاب کنید.';
        } else {
            $res = multi_trade_join_request($roomId, $user['id'], $offerListingId);
            if (isset($res['error'])) {
                $offerError = $res['error'];
            } else {
                $offerSuccess = 'درخواست پیوستن شما ثبت شد و به اعضای اتاق اطلاع داده شد.';
            }
        }
    } elseif ($_POST['action'] === 'save_listing') {
        if ($isSaved) {
            $changed = DB::query('DELETE FROM saved_listings WHERE user_id = ? AND listing_id = ?', [$user['id'], $id])->rowCount() > 0;
            if ($changed) {
                behavior_record_business_event('unsave_listing', (int)$user['id'], 'listing', $id);
            }
            $isSaved = false;
        } else {
            $changed = DB::query('INSERT IGNORE INTO saved_listings (user_id, listing_id) VALUES (?,?)', [$user['id'], $id])->rowCount() > 0;
            if ($changed) {
                behavior_record_business_event('save_listing', (int)$user['id'], 'listing', $id);
            }
            $isSaved = true;
        }
    } elseif ($_POST['action'] === 'report_listing') {
        require_once __DIR__ . '/../includes/support.php';
        $reportReasonMap = [
            'fake'      => 'آگهی جعلی یا تلاش برای کلاهبرداری',
            'wrong'     => 'اطلاعات یا دسته‌بندی نادرست',
            'sold'      => 'کالا فروخته یا معاوضه شده است',
            'duplicate' => 'آگهی تکراری',
            'offensive' => 'محتوای نامناسب یا توهین‌آمیز',
            'other'     => 'سایر موارد',
        ];
        $reportReason = clean($_POST['report_reason'] ?? 'other');
        if (!isset($reportReasonMap[$reportReason])) {
            $reportReason = 'other';
        }
        $reportNote = clean($_POST['report_note'] ?? '');
        $reportMsg  = 'گزارش آگهی #' . $id . ' — دلیل: ' . $reportReasonMap[$reportReason];
        if ($reportNote !== '') {
            $reportMsg .= ' — ' . $reportNote;
        }
        $reportRes = submit_error_report(
            $user ? (int) $user['id'] : null,
            $reportMsg,
            '',
            listing_url($listing)
        );
        if (isset($reportRes['errors'])) {
            $offerError = 'ثبت گزارش ناموفق بود. لطفاً دوباره تلاش کنید.';
        } else {
            $offerSuccess = 'گزارش شما ثبت شد. از همکاری شما سپاسگزاریم.';
        }
    }
}

$canBuy  = listing_can_cash_buy($listing, $user);
$buyPrice = $canBuy ? (float)$listing['sell_price'] : 0;
$isStoreSwappable = listing_is_store_swappable($listing);
$hasBothBuySwap = $canBuy && $isStoreSwappable;
// نوع معامله (منبع واحد: listing_mode). «فقط فروش» قابل معاوضه نیست.
$listingMode   = (string)($listing['listing_mode'] ?? 'swap');
if ($listingMode === '') { $listingMode = 'swap'; }
$isSwappable   = ($listingMode !== 'sell');
// مبلغ نمایشی هم‌سان با کارت آگهی: قیمت فروش و در نبود آن ارزش تخمینی.
// فقط آگهی‌های قابل‌فروش (فروش یا معاوضه‌یافروش) برچسب «قیمت» می‌گیرند؛ آگهی تک‌معاوضه قیمت ندارد.
$sellPriceVal  = (float)($listing['sell_price'] ?? 0);
$estimatedVal  = (float)($listing['estimated_value'] ?? 0);
$displayPrice  = $sellPriceVal > 0 ? $sellPriceVal : $estimatedVal;
$showSellPrice = ($displayPrice > 0 && $listingMode !== 'swap');
$inspectionLabels = ['requested' => 'درخواست‌شده', 'pending' => 'در انتظار', 'approved' => 'تأیید‌شده', 'rejected' => 'رد شده'];
$sellerSwapScore    = compute_swap_score((int)$listing['user_id']);

$listingUrl = listing_url($listing);
$ogImage    = $images ? UPLOAD_URL . $images[0]['filename'] : LOGO_URL;
$seoTitle   = seo_listing_title($listing);
$metaDesc   = seo_listing_description($listing);

$_catChainSlugs = get_category_ancestors((string)$listing['cat_slug']);
// مکان آگهی برای آدرس‌های مکان-محور بردکرامب (سند — بخش ۱۰)
$_listingLoc = null;
if (function_exists('swaapin_location_by_name') && !empty($listing['city'])) {
    $_listingLoc = swaapin_location_by_name((string) $listing['city'], 'city');
}
$_listingLocBase = $_listingLoc ? rtrim(swaapin_location_url($_listingLoc), '/') : rtrim(APP_URL, '/') . '/iran';
$_catChain = [];
foreach ($_catChainSlugs as $_cs) {
    $_crow = DB::fetch('SELECT slug, name FROM categories WHERE slug = ? AND is_active = 1 LIMIT 1', [$_cs]);
    if ($_crow) {
        $_catChain[] = [
            'slug' => $_crow['slug'],
            'name' => category_label($_crow['slug'], $_crow['name']),
            'url'  => $_listingLocBase . '/' . rawurlencode((string) $_crow['slug']),
        ];
    }
}

// زنجیرهٔ برند/مدل/تیپ آگهی — هر سطح به سطح بعد لینک می‌شود (سند — بخش ۱۰ بند ۲ و ۵)
$_catalogCrumbs = [];
$_catId = (int) ($listing['category_id'] ?? 0);
if ($_catId > 0 && function_exists('swaapin_catalog_node_by_id')) {
    $_catRow = ['slug' => (string) ($listing['cat_slug'] ?? '')];
    $_chainNodes = [];
    $_brandId = (int) ($listing['brand_id'] ?? 0);
    $_modelId = (int) ($listing['model_id'] ?? 0);
    $_trimId  = (int) ($listing['trim_id'] ?? 0);
    if ($_brandId > 0) {
        $_bn = swaapin_catalog_node_by_id($_brandId, $_catId, 'brand');
        if ($_bn) {
            $_chainNodes[] = $_bn;
            if ($_modelId > 0) {
                $_mn = swaapin_catalog_node_by_id($_modelId, $_catId, 'model');
                if ($_mn) {
                    $_chainNodes[] = $_mn;
                    if ($_trimId > 0) {
                        $_tn = swaapin_catalog_node_by_id($_trimId, $_catId, 'trim');
                        if ($_tn) { $_chainNodes[] = $_tn; }
                    }
                }
            }
        }
    }
    if ($_chainNodes && function_exists('swaapin_catalog_url')) {
        $_partialNodes = [];
        foreach ($_chainNodes as $_node) {
            $_partialNodes[] = $_node;
            $_catalogCrumbs[] = [
                'name' => (string) $_node['name'],
                'url'  => swaapin_catalog_url($_listingLoc, $_catRow, $_partialNodes),
            ];
        }
    }
}

// زنجیرهٔ کامل بردکرامب صفحهٔ آگهی: خانه › مکان › دسته‌ها › برند/مدل
$_breadcrumbItems = [['name' => 'خانه', 'url' => rtrim(APP_URL, '/') . '/']];
if ($_listingLoc && function_exists('swaapin_location_breadcrumb_trail')) {
    foreach (swaapin_location_breadcrumb_trail($_listingLoc) as $_la) {
        $_laName = (string) $_la['name'];
        if ((string) ($_la['level'] ?? '') === 'province') {
            $_laName = 'استان ' . $_laName; // تمایز از شهرِ هم‌نام
        }
        $_breadcrumbItems[] = ['name' => $_laName, 'url' => swaapin_location_url($_la)];
    }
}
foreach ($_catChain as $_cc) {
    $_breadcrumbItems[] = ['name' => $_cc['name'], 'url' => $_cc['url']];
}
foreach ($_catalogCrumbs as $_ccrumb) {
    $_breadcrumbItems[] = $_ccrumb;
}

// بلوک لینک‌های معاوضهٔ مرتبط (جایگزین «آگهی‌های مشابه» در دسکتاپ — تا ۷ لینک).
// «مرتبط» = همهٔ لندینگ‌های هم‌خانواده با دستهٔ آگهی؛ یعنی دستهٔ ریشهٔ لندینگ (یا مقصدش)
// با دستهٔ ریشهٔ آگهی یکی باشد (مثلاً آپارتمان ⇒ خانوادهٔ «املاک»).
$swapLandingLinks = [];
$swapFamilySlug   = '';
if (function_exists('swaapin_category_tree')) {
    $_slugRoot = [];
    foreach (swaapin_category_tree() as $_topSlug => $_topNode) {
        $_topSlug = strtolower(trim((string) $_topSlug));
        $_slugRoot[$_topSlug] = $_topSlug;
        foreach ((array) ($_topNode['children'] ?? []) as $_l2) {
            $_s2 = strtolower(trim((string) ($_l2['slug'] ?? '')));
            if ($_s2 !== '') { $_slugRoot[$_s2] = $_topSlug; }
            foreach ((array) ($_l2['children'] ?? []) as $_l3) {
                $_s3 = strtolower(trim((string) ($_l3['slug'] ?? '')));
                if ($_s3 !== '') { $_slugRoot[$_s3] = $_topSlug; }
            }
        }
    }
    $_listingCatSlug = strtolower(trim((string) ($listing['cat_slug'] ?? '')));
    $swapFamilySlug  = $_slugRoot[$_listingCatSlug] ?? '';
}

if ($swapFamilySlug !== '' && function_exists('swaapin_swap_landings_active') && function_exists('swaapin_swap_landing_indexable')) {
    $_listingLocSlug = $_listingLoc ? strtolower((string) $_listingLoc['slug']) : 'iran';
    $_swapSeenKeys   = [];
    // دو پاس: اول لندینگ شهرِ آگهی، سپس سطح کشور (عمومی) — تا نسخهٔ شهری بر نسخهٔ کشوری ترجیح یابد.
    foreach (array_unique([$_listingLocSlug, 'iran']) as $_passLoc) {
        if ($_passLoc === '') { continue; }
        foreach (swaapin_swap_landings_active() as $_landRow) {
            if (count($swapLandingLinks) >= 7) { break 2; }
            if (strtolower(trim((string) ($_landRow['location_slug'] ?? ''))) !== $_passLoc) { continue; }
            $_catS = strtolower(trim((string) ($_landRow['category_slug'] ?? '')));
            $_tgtS = ((string) ($_landRow['target_kind'] ?? '') === 'category')
                ? strtolower(trim((string) ($_landRow['target_slug'] ?? ''))) : '';
            $_catRoot = $_catS !== '' ? ($_slugRoot[$_catS] ?? '') : '';
            $_tgtRoot = $_tgtS !== '' ? ($_slugRoot[$_tgtS] ?? '') : '';
            if ($_catRoot !== $swapFamilySlug && $_tgtRoot !== $swapFamilySlug) { continue; }
            if (!swaapin_swap_landing_indexable($_landRow)) { continue; }
            $_ctx = swaapin_swap_landing_context($_landRow);
            $_x   = trim((string) ($_ctx['x'] ?? ''));
            $_y   = trim((string) ($_ctx['y'] ?? ''));
            if ($_x === '') { continue; }
            // پرهیز از ترکیب‌های تکراری مثل «املاک با املاک»
            if ($_y !== '' && mb_strtolower($_x) === mb_strtolower($_y)) { continue; }
            $_key = mb_strtolower($_x) . '|' . mb_strtolower($_y);
            if (isset($_swapSeenKeys[$_key])) { continue; }
            $_swapSeenKeys[$_key] = true;
            $_label = 'مشاهده آگهی‌های معاوضه ' . $_x;
            if ($_y !== '') { $_label .= ' با ' . $_y; }
            $_locName = trim((string) ($_ctx['location'] ?? ''));
            if ($_locName !== '') { $_label .= ' در ' . $_locName; }
            $swapLandingLinks[] = ['url' => swaapin_swap_landing_url($_landRow), 'label' => $_label];
        }
    }
}

$wantChips = array_values(array_filter(array_map(
    'trim',
    preg_split('/[,،]+/u', (string)($listing['want_in_return'] ?? ''))
)));
$tradeAccepted = $user && $listing['trade_id']
    && ((int)$user['id'] === (int)$listing['user_a_id'] || (int)$user['id'] === (int)$listing['user_b_id']);
$canOfferMobile = !$isOwner && $listing['status'] === 'active' && !$hasPendingOffer && !$tradeAccepted;
$storeSwapUrl = APP_URL . '/store-offers/create?listing_id=' . $id;
$storeOfferViewUrl = $myStoreOffer ? APP_URL . '/store-offers/view?id=' . (int) $myStoreOffer['id'] : '';
$chatUrl = APP_URL . '/chat/view?listing_id=' . $id;
$showNearbySection = listing_has_coordinates($listing);
$showSwapSuggestions = $showNearbySection;

// کارت فروشگاه این آگهی — نمایش زیر نقشه در نسخه دسکتاپ
$nearbyStoreCard = null;
$listingStoreSlug = trim((string) ($listing['store_slug'] ?? ''));
if ($listingStoreSlug !== '' && !store_is_blocked_slug($listingStoreSlug) && listing_is_store_listing($listing)) {
    $storeActiveCount = 0;
    try {
        $storeActiveCount = (int) DB::fetch(
            'SELECT COUNT(*) AS c FROM listings WHERE user_id = ? AND status = "active" AND review_status = "approved"',
            [(int) $listing['user_id']]
        )['c'];
    } catch (Throwable $e) {
    }
    $nearbyStoreCard = [
        'url'   => shop_url($listingStoreSlug),
        'name'  => trim((string) ($listing['store_name'] ?? '')) ?: (string) ($listing['seller_name'] ?? 'فروشگاه'),
        'count' => $storeActiveCount,
    ];
}
$swapCanOffer = $isOwner && listing_swap_offer_listing_swappable($listing);
$swapSourceTitle = (string) ($listing['title'] ?? '');
$listingIsReserved = ($listing['status'] ?? '') === 'reserved';

// فاز ۱: هر آدرس غیرکانونیکال آگهی (مثل /listings/view?id= یا اسلاگ قدیمی) → 301 به /{fa-slug}/{id}
// طبق سند معماری (A09.2)، شناسه (ID) منبع حقیقت است.
$requestedPath = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
$_appBasePath  = rtrim((string) parse_url(APP_URL, PHP_URL_PATH), '/');
if ($_appBasePath !== '' && str_starts_with($requestedPath, $_appBasePath)) {
    $requestedPath = substr($requestedPath, strlen($_appBasePath));
}

// نرمال‌سازی برای مقایسه دقیق (حذف اسلش‌های طرفین و تبدیل به حروف کوچک)
$normRequested = mb_strtolower(trim($requestedPath, '/'), 'UTF-8');
$normCanonical = mb_strtolower(trim($listingPath, '/'), 'UTF-8');

if ($normRequested !== $normCanonical) {
    parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $_qs);
    // پارامترهای داخلی مسیریابی نباید به آدرس مقصد منتقل شوند
    unset($_qs['id'], $_qs['slug_path'], $_qs['redirect_slugs']);
    // پارامترهای معنادار فیلتر (q, want, sort, page, ...) حفظ می‌شوند
    header('Location: ' . $listingUrl . ($_qs ? '?' . http_build_query($_qs) : ''), true, 301);
    exit;
}

$headOpts = [
    'canonical' => $listingUrl,
    'og_type'   => 'product',
    'og_image'  => $ogImage,
    'og_title'  => $seoTitle,
    'keywords'  => implode(', ', array_filter([$listing['cat_name'], $listing['city'], 'معاوضه', 'مبادله کالا', APP_NAME])),
    'body_class' => 'page-listing',
];
// آگهی غیرفعال: ۲۰۰ با noindex در پنجرهٔ ۳۰روزه (رفع ریسک soft 404) و حذف Product schema.
$headJsonLd = [];
if (!$listingNoindex && !swaapin_listing_is_inactive_status((string) $listing['status'])) {
    $headJsonLd[] = seo_json_ld_product($listing, $ogImage, $listingUrl);
}
$headJsonLd[] = seo_json_ld_breadcrumbs(array_merge(
    $_breadcrumbItems,
    [['name' => $listing['title']]]
));
$headOpts['json_ld'] = array_values(array_filter($headJsonLd));
if ($listingNoindex) {
    $headOpts['robots'] = 'noindex, follow';
}

render_head($seoTitle, $metaDesc, $headOpts);
render_navbar($user);
?>
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-view-mobile.css?v=<?= filemtime(__DIR__ . '/../src/css/listing-view-mobile.css') ?>">
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-view-desktop-new.css?v=<?= filemtime(__DIR__ . '/../src/css/listing-view-desktop-new.css') ?>">
<?php if ($showNearbySection): ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<?php endif; ?>
<?php if ($showSwapSuggestions || $showNearbySection): ?>
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-nearby.css?v=<?= filemtime(__DIR__ . '/../src/css/listing-nearby.css') ?>">
<?php endif; ?>

<?php if (isset($_GET['pending']) || $reviewStatus === 'pending'): ?>
<div class="alert alert-warning" style="border-radius:0;border-inline-start:0;border-inline-end:0">
  <div class="container"><i class="bi bi-hourglass-split"></i> آگهی شما ثبت شد و در انتظار تأیید تیم <?= APP_NAME ?> است. پس از بررسی، در لیست آگهی‌ها نمایش داده می‌شود.</div>
</div>
<?php elseif ($reviewStatus === 'rejected'): ?>
<div class="alert alert-danger" style="border-radius:0;border-inline-start:0;border-inline-end:0">
  <div class="container"><i class="bi bi-x-circle"></i> این آگهی رد شده است.
    <?php if (!empty($listing['review_note'])): ?> دلیل: <?= h($listing['review_note']) ?><?php endif; ?>
    — <a href="<?= APP_URL ?>/listings/edit?id=<?= $id ?>">ویرایش و ارسال مجدد</a>
  </div>
</div>
<?php endif; ?>

<!-- ── Mobile layout ─────────────────────────────────────────────────────── -->
<main id="main-content" class="lv-mobile" data-listing-id="<?= $id ?>">

  <?php if ($offerError): ?>
  <div class="lv-alert-mobile lv-alert-mobile--error"><i class="bi bi-exclamation-circle"></i> <?= h($offerError) ?></div>
  <?php endif; ?>
  <?php if ($offerSuccess): ?>
  <div class="lv-alert-mobile lv-alert-mobile--success"><i class="bi bi-check-circle"></i> <?= h($offerSuccess) ?></div>
  <?php endif; ?>

  <!-- Gallery -->
  <div class="lv-gallery" aria-label="گالری تصاویر">
    <div class="lv-gallery__toolbar">
      <button type="button" class="lv-gallery__btn lv-gallery__btn--back" aria-label="بازگشت">
        <i class="bi bi-arrow-right"></i>
      </button>
      <div class="lv-gallery__actions">
        <button type="button" id="lv-share-btn" class="lv-gallery__btn" data-title="<?= h($listing['title']) ?>" aria-label="اشتراک‌گذاری">
          <i class="bi bi-share"></i>
        </button>
        <button type="button"
                class="lv-gallery__btn <?= $isSaved ? 'lv-gallery__btn--saved' : '' ?>"
                data-save-toggle="<?= $isSaved ? 'true' : 'false' ?>"
                data-listing-id="<?= $id ?>"
                aria-label="<?= $isSaved ? 'حذف از علاقه‌مندی‌ها' : 'افزودن به علاقه‌مندی‌ها' ?>">
          <i class="bi bi-<?= $isSaved ? 'heart-fill' : 'heart' ?>"></i>
        </button>
      </div>
    </div>

    <?php if ($images): ?>
    <div class="lv-gallery__track">
      <?php foreach ($images as $i => $img): ?>
      <div class="lv-gallery__slide" style="cursor: zoom-in;" onclick="openImageLightbox('<?= UPLOAD_URL . h($img['filename']) ?>')">
        <img src="<?= UPLOAD_URL . h($img['filename']) ?>" alt="<?= h($listing['title']) ?>" width="400" height="300" decoding="async" <?= $i === 0 ? 'loading="eager" fetchpriority="high"' : 'loading="lazy"' ?>>
      </div>
      <?php endforeach; ?>
    </div>
    <?php if (count($images) > 1): ?>
    <div class="lv-gallery__counter" aria-live="polite">۱ از <?= count($images) ?></div>
    <?php endif; ?>
    <?php else: ?>
    <div class="lv-gallery__empty"><i class="bi bi-image"></i></div>
    <?php endif; ?>
  </div>

  <div class="lv-body">
    <div class="lv-header-mobile">
      <div class="lv-header-content">
        <nav class="lv-breadcrumb-mobile" aria-label="مسیر صفحه">
          <?php foreach ($_breadcrumbItems as $_bcIdx => $_bc): ?>
          <?php if ($_bcIdx > 0): ?><span class="breadcrumb-separator">›</span><?php endif; ?>
          <a href="<?= h($_bc['url']) ?>"><?= h($_bc['name']) ?></a>
          <?php endforeach; ?>
        </nav>

        <h1 class="lv-title"><?= h($listing['title']) ?></h1>

        <div class="lv-meta-mobile">
          <span class="lv-meta-item seller-label">فروشنده:</span>
          <span class="lv-meta-item seller-name"><?= h($listing['seller_name']) ?></span>
        </div>

        <?php if ($showSellPrice): ?>
        <div class="lv-price-badge-row">
          <div class="lv-price-col">
            <span class="lv-price-label">قیمت</span>
            <span class="lv-price"><?= fmt_credit($displayPrice) ?></span>
          </div>
        </div>
        <?php endif; ?>
      </div>
      <button type="button" class="lv-note-btn" data-disclaimer-open aria-label="اطلاعیه مهم" title="اطلاعیه مهم">!</button>
    </div>

    <?= render_listing_specs($listing) ?>

    <button type="button" class="lv-risk-link" data-risk-open>
      <i class="bi bi-exclamation-triangle-fill"></i> زنگ خطرهای قبل از معامله
    </button>

    <!-- Description -->
    <section class="lv-section">
      <h2 class="lv-section__title">درباره کالا</h2>
      <div class="lv-section__card">
        <p class="lv-desc" id="description-mobile"><?= h(mask_contact_numbers((string)$listing['description'])) ?></p>
        <button type="button" class="lv-read-more" hidden aria-controls="description-mobile" aria-expanded="false"><span>مشاهده کامل توضیحات</span> <i aria-hidden="true" class="bi bi-chevron-down"></i></button>
      </div>
    </section>

    <!-- Wants -->
    <?php 
    $wantText = $listing['want_in_return'] ?? '';
    if (!empty($listing['want_cat_name'])) {
        $wantText = $listing['want_cat_name'] . (!empty($listing['want_in_return']) ? ' (' . $listing['want_in_return'] . ')' : '');
    }
    ?>
    <?php if (!empty($wantText)): ?>
    <section class="lv-want-section">
      <h2 class="lv-section__title"><?= h($listing['seller_name']) ?> در ازای این کالا به دنبال چه چیزی هست؟</h2>
      <div class="lv-chips">
          <span class="lv-chip lv-chip--gold"><?= h($wantText) ?></span>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($showSwapSuggestions): ?>
    <div class="container lv-swap-cta-wrap">
      <?php $swapListingId = $id; include __DIR__ . '/../includes/listing_swap_suggestions_section.php'; ?>
    </div>
    <?php endif; ?>

    <?php if ($isOwner): ?>
    <section class="lv-section">
      <div class="lv-section__card">
        <p class="fs-sm mb-3" style="color:var(--text-muted)"><i class="bi bi-info-circle"></i> این آگهی متعلق به شماست.</p>
        <a href="<?= APP_URL ?>/listings/edit?id=<?= $id ?>" class="btn btn-outline w-100 mb-2"><i class="bi bi-pencil"></i> ویرایش</a>
        <a href="<?= APP_URL ?>/listings/offers?id=<?= $id ?>" class="btn btn-primary w-100"><i class="bi bi-inbox"></i> پیشنهادها</a>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <?php if ($showNearbySection): ?>
  <div class="container lv-nearby-mobile" style="padding-bottom:var(--sp-4)">
    <?php $nearbyListingId = $id; $nearbyDesktop = false; include __DIR__ . '/../includes/listing_nearby_section.php'; ?>
  </div>
  <?php endif; ?>

  <!-- Bottom bar -->
  <?php
  $lvViewerActive = !$isOwner && $listing['status'] === 'active';
  $lvBuy  = (bool) ($canBuy && $lvViewerActive);
  $lvSwap = (bool) ($isSwappable && $canOfferMobile);
  $lvChat = (bool) $canOfferMobile;
  ?>
  <?php if ($lvBuy && $lvSwap): ?>
  <!-- خرید نقدی + درخواست معاوضه -->
  <div class="lv-bottom-bar lv-bottom-bar--dual">
    <?php if ($user): ?>
    <a href="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>" class="lv-bottom-bar__btn lv-bottom-bar__btn--buy" data-navigate="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>">
      <i class="bi bi-cart-check"></i> خرید نقدی
    </a>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn lv-bottom-bar__btn--buy" data-auth-gate>
      <i class="bi bi-cart-check"></i> ورود برای خرید
    </button>
    <?php endif; ?>
    <?php if ($isStoreSwappable): ?>
    <?php if ($user): ?>
    <a href="<?= $storeSwapUrl ?>" class="lv-bottom-bar__btn" data-navigate="<?= $storeSwapUrl ?>" data-trade-gate>
      <i class="bi bi-arrow-left-right"></i> درخواست معاوضه
    </a>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn" data-auth-gate data-trade-gate>
      <i class="bi bi-arrow-left-right"></i> درخواست معاوضه
    </button>
    <?php endif; ?>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn" id="lv-open-offer" data-trade-gate <?= !$user ? 'data-login-required' : '' ?>>
      <i class="bi bi-arrow-left-right"></i> درخواست معاوضه
    </button>
    <?php endif; ?>
  </div>
  <?php elseif ($lvBuy && $lvChat): ?>
  <!-- چت + خرید نقدی -->
  <div class="lv-bottom-bar lv-bottom-bar--dual">
    <?php if ($user): ?>
    <a href="<?= h($chatUrl) ?>" class="lv-bottom-bar__btn lv-bottom-bar__btn--chat" data-navigate="<?= h($chatUrl) ?>" data-trade-gate>
      <i class="bi bi-chat-dots"></i> چت با آگهی دهنده
    </a>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn lv-bottom-bar__btn--chat" data-auth-gate data-trade-gate>
      <i class="bi bi-chat-dots"></i> چت با آگهی دهنده
    </button>
    <?php endif; ?>
    <?php if ($user): ?>
    <a href="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>" class="lv-bottom-bar__btn lv-bottom-bar__btn--buy" data-navigate="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>">
      <i class="bi bi-cart-check"></i> خرید نقدی
    </a>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn lv-bottom-bar__btn--buy" data-auth-gate>
      <i class="bi bi-cart-check"></i> ورود برای خرید
    </button>
    <?php endif; ?>
  </div>
  <?php elseif ($lvBuy): ?>
  <!-- فقط خرید نقدی -->
  <div class="lv-bottom-bar">
    <?php if ($user): ?>
    <a href="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>" class="lv-bottom-bar__btn lv-bottom-bar__btn--buy" data-navigate="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>">
      <i class="bi bi-cart-check"></i> خرید نقدی
    </a>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn lv-bottom-bar__btn--buy" data-auth-gate>
      <i class="bi bi-cart-check"></i> ورود برای خرید
    </button>
    <?php endif; ?>
  </div>
  <?php elseif ($lvChat): ?>
  <!-- چت + درخواست معاوضه -->
  <div class="lv-bottom-bar<?= $lvSwap ? ' lv-bottom-bar--dual' : '' ?>">
    <?php if ($user): ?>
    <a href="<?= h($chatUrl) ?>" class="lv-bottom-bar__btn lv-bottom-bar__btn--chat" data-navigate="<?= h($chatUrl) ?>" data-trade-gate>
      <i class="bi bi-chat-dots"></i> چت با آگهی دهنده
    </a>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn lv-bottom-bar__btn--chat" data-auth-gate data-trade-gate>
      <i class="bi bi-chat-dots"></i> چت با آگهی دهنده
    </button>
    <?php endif; ?>
    <?php if ($lvSwap): ?>
    <?php if ($isStoreSwappable): ?>
    <?php if ($user): ?>
    <a href="<?= $storeSwapUrl ?>" class="lv-bottom-bar__btn" data-navigate="<?= $storeSwapUrl ?>" data-trade-gate>
      <i class="bi bi-arrow-left-right"></i> درخواست معاوضه
    </a>
    <?php else: ?>
    <button type="button" class="lv-bottom-bar__btn" data-auth-gate data-trade-gate>
      <i class="bi bi-arrow-left-right"></i> درخواست معاوضه
    </button>
    <?php endif; ?>
    <?php elseif (!$user): ?>
    <button type="button" class="lv-bottom-bar__btn" id="lv-open-offer" data-login-required data-trade-gate>
      <i class="bi bi-arrow-left-right"></i> درخواست معاوضه
    </button>
    <?php elseif ($myListings): ?>
    <button type="button" class="lv-bottom-bar__btn" id="lv-open-offer" data-trade-gate>
      <i class="bi bi-arrow-left-right"></i> درخواست معاوضه
    </button>
    <?php else: ?>
    <a href="<?= APP_URL ?>/listings/create" class="lv-bottom-bar__btn" style="text-decoration:none" data-navigate="<?= APP_URL ?>/listings/create">
      <i class="bi bi-plus-circle"></i> ثبت کالا برای معاوضه
    </a>
    <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php elseif ($myStoreOffer): ?>
  <div class="lv-bottom-bar">
    <a href="<?= $storeOfferViewUrl ?>" class="lv-bottom-bar__btn" style="text-decoration:none" data-navigate="<?= $storeOfferViewUrl ?>">
      <i class="bi bi-hourglass-split"></i> مشاهده پیشنهاد معاوضه
    </a>
  </div>
  <?php elseif ($myOffer): ?>
  <div class="lv-bottom-bar">
    <div class="lv-bottom-bar__status"><i class="bi bi-check-circle"></i> پیشنهاد شما در انتظار پاسخ فروشنده است</div>
  </div>
  <?php elseif ($tradeAccepted): ?>
  <div class="lv-bottom-bar">
    <a href="<?= APP_URL ?>/trades?trade=<?= $listing['trade_id'] ?>" class="lv-bottom-bar__btn" style="text-decoration:none">
      <i class="bi bi-arrow-left-right"></i> مشاهده معامله
    </a>
  </div>
  <?php endif; ?>

  <?php if ($related): ?>
  <section class="lv-related" aria-label="آگهی‌های مشابه">
    <h2 class="lv-section__title" style="padding-inline:16px">آگهی‌های مشابه</h2>
    <div class="listings-grid">
      <?php listing_card_prefetch($related); $cardLayout = 'horizontal'; foreach ($related as $l): ?>
      <?php include __DIR__ . '/../includes/listing_card.php'; ?>
      <?php endforeach; unset($cardLayout); ?>
    </div>
  </section>
  <?php endif; ?>
</main>

<!-- Offer sheet modal -->
<div class="lv-sheet" id="lv-offer-sheet" role="dialog" aria-modal="true" aria-labelledby="lv-sheet-title">
  <div class="lv-sheet__backdrop"></div>
  <div class="lv-sheet__panel">
    <div class="lv-sheet__header">
      <div class="lv-sheet__header-top">
        <button type="button" class="lv-sheet__close" aria-label="بستن">&times;</button>
        <h2 class="lv-sheet__title" id="lv-sheet-title">ارسال پیشنهاد برای <?= h($listing['seller_name']) ?></h2>
      </div>
      <p class="lv-sheet__subtitle"><?= $mtListingRoom ? 'با انتخاب کالای خود، درخواست پیوستن به مبادله چندنفره را ارسال کنید.' : 'شما در ازای این کالا چه پیشنهادی دارید؟' ?></p>
    </div>

    <form method="POST" id="lv-offer-form" class="lv-sheet__form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $mtListingRoom ? 'mt_join_request' : 'make_offer' ?>">
      <?php if ($mtListingRoom): ?>
        <input type="hidden" name="room_id" value="<?= (int)$mtListingRoom ?>">
      <?php endif; ?>
      <input type="hidden" name="offer_type" value="item">
      <input type="hidden" name="credit_amount" value="">

      <div class="lv-sheet__body">
        <div class="lv-sheet__section">
          <h3 class="lv-sheet__section-title">انتخاب کالای پیشنهادی</h3>
          <?php if ($myListings): ?>
          <div class="lv-offer-items">
            <?php foreach ($myListings as $i => $ml): ?>
            <label class="lv-offer-item<?= $i === 0 ? ' is-selected' : '' ?>" data-listing-id="<?= $ml['id'] ?>">
              <input type="radio" class="lv-offer-item__radio" name="offer_listing_id"
                     value="<?= $ml['id'] ?>" <?= $i === 0 ? 'checked' : '' ?>>
              <?php if ($ml['thumb']): ?>
              <img src="<?= UPLOAD_URL . h($ml['thumb']) ?>" alt="" class="lv-offer-item__thumb">
              <?php else: ?>
              <div class="lv-offer-item__thumb lv-offer-item__thumb--empty"><i class="bi bi-image"></i></div>
              <?php endif; ?>
              <div class="lv-offer-item__info">
                <div class="lv-offer-item__title"><?= h($ml['title']) ?></div>
                <div class="lv-offer-item__meta">
                  <span><?= condition_label($ml['condition']) ?></span>
                  <?php if ((float)$ml['estimated_value'] > 0): ?>
                  <span class="lv-offer-item__price"> · <?= fmt_credit((float)$ml['estimated_value']) ?></span>
                  <?php endif; ?>
                </div>
              </div>
            </label>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <div class="lv-empty-offer">
            <p><i class="bi bi-box-seam"></i> برای ارسال پیشنهاد، ابتدا یک کالا ثبت کنید.</p>
            <a href="<?= APP_URL ?>/listings/create" class="btn btn-primary">ثبت کالا</a>
          </div>
          <?php endif; ?>
        </div>

        <div class="lv-sheet__section">
          <h3 class="lv-sheet__section-title">آیا مایل به پرداخت یا دریافت اختلاف قیمت هستید؟</h3>
          <div class="lv-radio-group">
            <div class="lv-radio-option">
              <input type="radio" name="credit_direction" id="lv-credit-pay" value="pay">
              <label for="lv-credit-pay">پرداخت می‌کنم</label>
            </div>
            <div class="lv-radio-option">
              <input type="radio" name="credit_direction" id="lv-credit-receive" value="receive">
              <label for="lv-credit-receive">دریافت می‌کنم</label>
            </div>
            <div class="lv-radio-option">
              <input type="radio" name="credit_direction" id="lv-credit-none" value="none" checked>
              <label for="lv-credit-none">بدون اختلاف قیمت</label>
            </div>
          </div>
          <div class="lv-credit-amount">
            <input type="text" class="form-control" id="lv-credit-amount" inputmode="numeric"
                   placeholder="مبلغ به تومان" autocomplete="off">
            <p class="lv-credit-amount__hint">مبلغ اختلاف قیمت را وارد کنید</p>
          </div>
        </div>

        <div class="lv-sheet__section">
          <h3 class="lv-sheet__section-title">توضیحات (اختیاری)</h3>
          <textarea class="lv-sheet__textarea" name="message" rows="4"
                    placeholder="پیام خود را برای فروشنده بنویسید..."></textarea>
        </div>
        <?php if (!$mtListingRoom && multi_trade_enabled()): ?>
        <div class="lv-sheet__section">
          <label class="form-check" style="display:flex;align-items:flex-start;gap:8px;margin:0">
            <input type="checkbox" name="as_group" value="1" class="form-check-input" style="margin-top:3px">
            <span style="font-size:13px;line-height:1.6">این معامله به‌صورت <b>مبادله چندنفره</b> (۳ تا ۵ نفر) انجام شود</span>
          </label>
        </div>
        <?php endif; ?>
      </div>

      <div class="lv-sheet__footer">
        <button type="submit" class="lv-sheet__submit" <?= $myListings ? '' : 'disabled' ?>>
          <i class="bi bi-send"></i> ارسال پیشنهاد
        </button>
      </div>
    </form>
  </div>
</div>

<main id="main-content-desktop" class="lv-desktop">
  <div class="container">
    <nav class="lv-breadcrumb" aria-label="مسیر صفحه">
      <?php foreach ($_breadcrumbItems as $_bcIdx => $_bc): ?>
      <?php if ($_bcIdx > 0): ?><i class="bi bi-chevron-left"></i><?php endif; ?>
      <a href="<?= h($_bc['url']) ?>"><?= h($_bc['name']) ?></a>
      <?php endforeach; ?>
      <i class="bi bi-chevron-left"></i>
      <span><?= h(mb_strimwidth($listing['title'], 0, 40, '…')) ?></span>
    </nav>

    <div class="lv-main-grid">
      <div class="lv-content-col">

        <?php if ($offerError): ?>
        <div class="lv-desk-alert lv-desk-alert--error"><i class="bi bi-exclamation-circle"></i> <?= h($offerError) ?></div>
        <?php endif; ?>
        <?php if ($offerSuccess): ?>
        <div class="lv-desk-alert lv-desk-alert--success"><i class="bi bi-check-circle"></i> <?= h($offerSuccess) ?></div>
        <?php endif; ?>

        <section class="lv-details-section">
          <div class="lv-title-row">
            <div class="lv-title"><?= h($listing['title']) ?></div>
            <button type="button" class="lv-note-btn" data-disclaimer-open aria-label="اطلاعیه مهم" title="اطلاعیه مهم">!</button>
          </div>

          <?php
          $_lvLocParts = [];
          if (!empty($listing['city'])) { $_lvLocParts[] = (string) $listing['city']; }
          if ($_listingLoc && !empty($_listingLoc['name']) && (string) $_listingLoc['name'] !== (string) ($listing['city'] ?? '')) {
              $_lvLocParts[] = (string) $_listingLoc['name'];
          }
          $_lvPostedAt = function_exists('listing_published_at') ? listing_published_at($listing) : ($listing['created_at'] ?? null);
          ?>
          <div class="lv-subline">
            <?php if ($_lvPostedAt && function_exists('timeago')): ?>
            <span class="lv-subline__time"><?= h(timeago((string) $_lvPostedAt)) ?></span>
            <span class="lv-subline__sep">·</span>
            <?php endif; ?>
            <span class="lv-subline__seller">فروشنده: <?= h($listing['seller_name']) ?></span>
            <?php if ($_lvLocParts): ?>
            <span class="lv-subline__sep">·</span>
            <span class="lv-subline__loc"><i class="bi bi-geo-alt"></i> <?= h(implode('، ', $_lvLocParts)) ?></span>
            <?php endif; ?>
          </div>

          <?php if ($showSellPrice): ?>
          <div class="lv-price-desk">
            <span class="lv-price-desk__label">قیمت</span>
            <span class="lv-price-desk__value"><?= fmt_credit($displayPrice) ?></span>
          </div>
          <?php endif; ?>

          <button type="button" class="lv-risk-link" data-risk-open>
            <i class="bi bi-exclamation-triangle-fill"></i> زنگ خطرهای قبل از معامله
          </button>

          <div class="lv-action-row">
            <?php if ($canBuy && !$isOwner && $listing['status'] === 'active'): ?>
              <?php if ($user): ?>
              <a href="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>" class="lv-row-btn lv-row-btn--primary" data-navigate="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>">
                <i class="bi bi-cart-check"></i> خرید با قیمت <?= fmt_credit($buyPrice) ?>
              </a>
              <?php else: ?>
              <button type="button" class="lv-row-btn lv-row-btn--primary" data-auth-gate data-trade-gate><i class="bi bi-box-arrow-in-left"></i> ورود برای خرید</button>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($isSwappable && $canOfferMobile): ?>
              <?php if ($isStoreSwappable): ?>
                <?php if ($user): ?>
                <a href="<?= $storeSwapUrl ?>" class="lv-row-btn lv-row-btn--swap" data-navigate="<?= $storeSwapUrl ?>" data-trade-gate><i class="bi bi-arrow-left-right"></i> درخواست معامله</a>
                <?php else: ?>
                <button type="button" class="lv-row-btn lv-row-btn--swap" data-auth-gate data-trade-gate><i class="bi bi-arrow-left-right"></i> درخواست معامله</button>
                <?php endif; ?>
              <?php elseif ($user): ?>
              <button type="button" class="lv-row-btn lv-row-btn--swap" data-offer-open data-trade-gate><i class="bi bi-arrow-left-right"></i> درخواست معامله</button>
              <?php else: ?>
              <button type="button" class="lv-row-btn lv-row-btn--swap" data-auth-gate data-trade-gate><i class="bi bi-arrow-left-right"></i> درخواست معامله</button>
              <?php endif; ?>
            <?php endif; ?>

            <?php if (!$isOwner && $listing['status'] === 'active' && !$canBuy): ?>
              <?php if ($user): ?>
              <a href="<?= h($chatUrl) ?>" class="lv-row-btn lv-row-btn--outline" data-navigate="<?= h($chatUrl) ?>" data-trade-gate><i class="bi bi-chat-dots"></i> چت</a>
              <?php else: ?>
              <button type="button" class="lv-row-btn lv-row-btn--outline" data-auth-gate data-trade-gate><i class="bi bi-chat-dots"></i> چت</button>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($isOwner): ?>
            <a href="<?= APP_URL ?>/listings/edit?id=<?= $id ?>" class="lv-row-btn lv-row-btn--primary" data-navigate="<?= APP_URL ?>/listings/edit?id=<?= $id ?>"><i class="bi bi-pencil"></i> ویرایش آگهی</a>
            <?php elseif ($tradeAccepted): ?>
            <a href="<?= APP_URL ?>/trades?trade=<?= (int) $listing['trade_id'] ?>" class="lv-row-btn lv-row-btn--primary"><i class="bi bi-arrow-left-right"></i> مشاهده معامله</a>
            <?php elseif ($myStoreOffer): ?>
            <a href="<?= $storeOfferViewUrl ?>" class="lv-row-btn lv-row-btn--outline" data-navigate="<?= $storeOfferViewUrl ?>"><i class="bi bi-hourglass-split"></i> مشاهده پیشنهاد معاوضه</a>
            <?php elseif ($myOffer): ?>
            <span class="lv-row-note"><i class="bi bi-check-circle"></i> پیشنهاد شما در انتظار پاسخ فروشنده است</span>
            <?php elseif ($listingIsReserved): ?>
            <span class="lv-row-note"><i class="bi bi-lock-fill"></i> این کالا رزرو شده است</span>
            <?php elseif ($listing['status'] !== 'active'): ?>
              <?php if (!empty($relatedTarget)): ?>
              <a class="lv-row-btn lv-row-btn--outline" href="<?= h($relatedTarget['url']) ?>"><?= h($relatedTarget['label']) ?> <i class="bi bi-arrow-left"></i></a>
              <?php else: ?>
              <span class="lv-row-note"><i class="bi bi-exclamation-triangle"></i> این آگهی فعلاً در دسترس نیست</span>
              <?php endif; ?>
            <?php endif; ?>

            <button type="button" id="share-listing-btn" class="lv-icon-btn" aria-label="اشتراک‌گذاری" title="اشتراک‌گذاری">
              <i class="bi bi-share"></i>
            </button>
            <button type="button"
                    class="lv-icon-btn <?= $isSaved ? 'is-saved' : '' ?>"
                    data-save-toggle="<?= $isSaved ? 'true' : 'false' ?>"
                    data-listing-id="<?= $id ?>"
                    aria-pressed="<?= $isSaved ? 'true' : 'false' ?>"
                    aria-label="<?= $isSaved ? 'حذف از علاقه‌مندی‌ها' : 'افزودن به علاقه‌مندی‌ها' ?>"
                    title="ذخیره">
              <i class="bi bi-<?= $isSaved ? 'heart-fill' : 'heart' ?>"></i>
            </button>
          </div>

          <?= render_listing_specs($listing) ?>

          <div class="lv-divider"></div>
          <h3 class="lv-section-title">توضیحات</h3>
          <div class="lv-description" id="description-desktop"><?= h(mask_contact_numbers((string)$listing['description'])) ?></div>
          <button type="button" class="lv-read-more" hidden aria-controls="description-desktop" aria-expanded="false"><span>مشاهده کامل توضیحات</span> <i aria-hidden="true" class="bi bi-chevron-down"></i></button>

          <?php 
          $wantText = $listing['want_in_return'] ?? '';
          if (!empty($listing['want_cat_name'])) {
              $wantText = $listing['want_cat_name'] . (!empty($listing['want_in_return']) ? ' (' . $listing['want_in_return'] . ')' : '');
          }
          ?>
          <?php if ($isSwappable && !empty($wantText)): ?>
          <div class="lv-divider"></div>
          <div class="lv-wants">
            <div class="lv-wants-label"><i class="bi bi-stars"></i> <?= h($listing['seller_name']) ?> در ازای این کالا به دنبال چه چیزی است؟</div>
            <div class="lv-chips">
              <span class="lv-chip lv-chip--gold"><?= h($wantText) ?></span>
            </div>
          </div>
          <?php endif; ?>

          <!-- <div class="lv-divider"></div>
          <div class="lv-valuation-cta">
            <i class="bi bi-cpu"></i>
            می‌خواهی بدانی کالای تو چقدر می‌ارزد؟ با <a href="<?= APP_URL ?>/valuation">قیمت‌گذاری هوشمند کالا</a> ارزش تقریبی کالایت را رایگان و در چند ثانیه ببین.
          </div> -->
        </section>

        <!-- ── فرم پیشنهاد / وضعیت معامله ───────────────────────────────── -->
        <?php if ($isOwner): ?>
        <section class="lv-offer-card">
          <h3 class="lv-offer-title"><i class="bi bi-gear"></i> مدیریت آگهی</h3>
          <div class="lv-seller-actions">
            <a href="<?= APP_URL ?>/listings/edit?id=<?= $id ?>" class="lv-btn lv-btn--outline"><i class="bi bi-pencil"></i> ویرایش آگهی</a>
            <a href="<?= APP_URL ?>/listings/promote?id=<?= $id ?>" class="lv-btn lv-btn--outline"><i class="bi bi-rocket"></i> ارتقای آگهی</a>
            <?php if (($listing['inspection_status'] ?? 'none') === 'none'): ?>
            <form method="POST" onsubmit="return confirm('بازرسی کارشناس با هزینه <?= fmt_credit(INSPECTION_KBC) ?> درخواست شود؟')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="request_inspection">
              <button type="submit" class="lv-btn lv-btn--outline"><i class="bi bi-search"></i> درخواست بازرسی</button>
            </form>
            <?php endif; ?>
            <a href="<?= APP_URL ?>/listings/offers?id=<?= $id ?>" class="lv-btn lv-btn--primary"><i class="bi bi-inbox"></i> مشاهده پیشنهادها</a>
            <a href="<?= APP_URL ?>/iso/create?listing_id=<?= $id ?>" class="lv-btn lv-btn--outline"><i class="bi bi-search-heart"></i> بگو در ازای این آگهی چه می‌خواهی</a>
            <?php if (!empty($myIsoForListing)): ?>
            <a href="<?= APP_URL ?>/iso/view?id=<?= (int)$myIsoForListing[0]['id'] ?>" class="lv-btn lv-btn--outline" style="border-color:var(--accent);color:var(--accent)">
              <i class="bi bi-stars"></i> مشاهده پیشنهادهای معاوضه
              <span class="badge badge-accent" style="margin-inline-start:6px"><?= fmt_num(count($myIsoForListing)) ?></span>
            </a>
            <?php endif; ?>
            <?php if (!empty($isoReverseMatches)): ?>
            <div class="alert alert-info" style="margin:12px 0 0;padding:10px 14px">
              <i class="bi bi-search-heart"></i>
              <strong><?= fmt_num(count($isoReverseMatches)) ?> کاربر</strong> دنبال کالای شبیه این هستند!
              <a href="#iso-reverse-matches" style="color:inherit;font-weight:700;text-decoration:underline;display:inline-block;margin-inline-start:6px">مشاهده</a>
            </div>
            <?php endif; ?>
          </div>
        </section>
        <?php elseif ($tradeAccepted): ?>
        <section class="lv-offer-card">
          <h3 class="lv-offer-title"><i class="bi bi-check-circle"></i> وضعیت پیشنهاد</h3>
          <div class="alert alert-success" style="margin:0">
            پیشنهاد شما پذیرفته شده است.
            <a href="<?= APP_URL ?>/trades?trade=<?= $listing['trade_id'] ?>" class="alert-link">مشاهده معامله</a>
          </div>
        </section>
        <?php elseif ($myStoreOffer): ?>
        <section class="lv-offer-card">
          <h3 class="lv-offer-title"><i class="bi bi-hourglass-split"></i> پیشنهاد معاوضه با فروشگاه</h3>
          <div class="alert alert-success" style="margin:0">
            <?= h(store_swap_offer_status_label((string) $myStoreOffer['status'])) ?>
            <a href="<?= $storeOfferViewUrl ?>" class="alert-link">مشاهده پیشنهاد</a>
          </div>
        </section>
        <?php elseif ($myOffer):
          $requestedBy = (int)($myOffer['group_requested_by'] ?? 0);
        ?>
        <section class="lv-offer-card">
          <h3 class="lv-offer-title"><i class="bi bi-hourglass-split"></i> وضعیت پیشنهاد</h3>
          <?php if ($offerSuccess): ?>
          <div class="alert alert-success" style="margin-bottom:12px"><i class="bi bi-check-circle"></i> <?= h($offerSuccess) ?></div>
          <?php else: ?>
          <div class="alert alert-success" style="margin-bottom:12px">پیشنهاد شما در انتظار پاسخ فروشنده است.</div>
          <?php endif; ?>
          <?php if ($requestedBy === 0): ?>
          <?php if (multi_trade_enabled()): ?>
          <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="request_group">
            <input type="hidden" name="offer_id" value="<?= (int)$myOffer['id'] ?>">
            <button type="submit" class="lv-btn lv-btn--outline w-100" style="border-color:#FFC928;color:#071A33;">
              <i class="bi bi-people-fill"></i> درخواست مبادله چندنفره
            </button>
          </form>
          <?php endif; ?>
          <?php elseif ($requestedBy === (int)$user['id']): ?>
          <div class="alert alert-info py-2 px-3" style="font-size:13px;margin:0">
            <i class="bi bi-people-fill"></i> درخواست مبادله چندنفره ثبت شد. در انتظار پاسخ طرف مقابل هستید.
          </div>
          <?php else: ?>
          <div class="alert alert-warning py-2 px-3" style="font-size:13px;margin:0">
            <i class="bi bi-people-fill"></i> طرف مقابل درخواست مبادله چندنفره داده است.
          </div>
          <?php endif; ?>
        </section>
        <?php elseif ($listingIsReserved): ?>
        <section class="lv-offer-card">
          <h3 class="lv-offer-title"><i class="bi bi-lock-fill" style="color:#ca8a04"></i> این کالا رزرو شده است</h3>
          <div class="alert alert-warning" style="margin:0">این کالا در حال حاضر برای یک معامله رزرو شده و تا پایان فرآیند معامله، در دسترس عموم قرار ندارد.</div>
        </section>
        <?php elseif ($listing['status'] !== 'active'): ?>
        <?php $_inactiveWord = function_exists('seo_listing_status_word') ? seo_listing_status_word($listing) : ''; ?>
        <section class="lv-offer-card">
          <h3 class="lv-offer-title"><i class="bi bi-exclamation-triangle"></i> وضعیت آگهی</h3>
          <div class="alert alert-warning" style="margin:0">
            <?php if ($_inactiveWord !== ''): ?>
            این آگهی <?= h($_inactiveWord) ?> است؛ خرید، گفت‌وگو و پیشنهاد برای آن غیرفعال شده است.
            <?php else: ?>
            این آگهی فعلاً برای معامله در دسترس نیست.
            <?php endif; ?>
          </div>
          <?php if (!empty($relatedTarget)): ?>
          <a class="lv-btn lv-btn--outline w-100" style="margin-top:12px" href="<?= h($relatedTarget['url']) ?>"><?= h($relatedTarget['label']) ?> <i class="bi bi-arrow-left"></i></a>
          <?php endif; ?>
        </section>
        <?php else: ?>
        <?php if ($canBuy): ?>
        <section class="lv-offer-card">
          <h3 class="lv-offer-title"><i class="bi bi-cart-check" style="color:var(--lv-navy)"></i> خرید نقدی</h3>
          <p class="fs-sm mb-4" style="color:var(--text-muted)">پرداخت آنلاین و ثبت آدرس ارسال — پیگیری مرحله‌به‌مرحله مثل فروشگاه‌های آنلاین.</p>
          <?php if ($user): ?>
          <a href="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>" class="lv-btn lv-btn--primary w-100" data-navigate="<?= APP_URL ?>/orders/checkout?listing_id=<?= $id ?>">
            <i class="bi bi-credit-card"></i> خرید با قیمت <?= fmt_credit($buyPrice) ?>
          </a>
          <?php else: ?>
          <button type="button" class="lv-btn lv-btn--primary w-100" data-auth-gate><i class="bi bi-box-arrow-in-left"></i> ورود برای خرید</button>
          <?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (!$isStoreSwappable): ?>
        <?php
          $isoFromListingId = (int)($_GET['iso_from'] ?? 0);
          $isoBannerShown = false;
        ?>
        <div class="lv-report-modal lv-offer-modal" id="lv-offer-modal" role="dialog" aria-modal="true" aria-labelledby="lv-offer-modal-title"<?= ((($_GET['iso_from'] ?? 0) > 0) || ($offerError && ($_POST['action'] ?? '') === 'make_offer')) ? ' data-auto-open' : '' ?>>
          <div class="lv-report-modal__backdrop" data-offer-close></div>
          <div class="lv-report-modal__panel">
          <div class="lv-offer-modal__head">
            <h3 class="lv-offer-title" id="lv-offer-modal-title"><i class="bi bi-send" style="color:var(--lv-gold)"></i> ارسال پیشنهاد</h3>
            <button type="button" class="lv-report-modal__cancel lv-offer-modal__close" data-offer-close>بستن</button>
          </div>

          <?php if ($user && $isoFromListingId > 0): ?>
            <?php
              $isoBannerShown = true;
              $isoFromOwned = false;
              foreach ($myListings as $mlCheck) {
                  if ((int)$mlCheck['id'] === $isoFromListingId) { $isoFromOwned = true; break; }
              }
            ?>
            <?php if ($isoFromOwned): ?>
            <div class="alert alert-success mb-4" style="margin-top:0">
              <i class="bi bi-search-heart"></i>
              شما از طریق یکی از نیازهایتان به این صفحه آمده‌اید. کالای مبدا شما به‌صورت خودکار در فرم پیشنهاد انتخاب شده است.
            </div>
            <?php endif; ?>
          <?php endif; ?>

          <?php if (!$user): ?>
          <p class="fs-sm mb-4" style="color:var(--text-muted)">برای ارسال پیشنهاد وارد شوید.</p>
          <button type="button" class="lv-btn lv-btn--outline lv-btn--swap" data-auth-gate data-trade-gate><i class="bi bi-box-arrow-in-left"></i> ورود برای پیشنهاد</button>
          <?php else: ?>
          <?php if ($offerError): ?>
          <div class="alert alert-danger mb-4"><i class="bi bi-exclamation-circle"></i> <?= h($offerError) ?></div>
          <?php endif; ?>
          <?php if ($offerSuccess): ?>
          <div class="alert alert-success mb-4"><i class="bi bi-check-circle"></i> <?= h($offerSuccess) ?></div>
          <?php endif; ?>

          <form method="POST" id="offer-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $mtListingRoom ? 'mt_join_request' : 'make_offer' ?>">
            <?php if ($mtListingRoom): ?>
              <input type="hidden" name="room_id" value="<?= (int)$mtListingRoom ?>">
            <?php endif; ?>
            <input type="hidden" name="offer_type" id="lv-offer-type-input" value="<?= ($mtListingRoom || $myListings) ? 'item' : 'message' ?>">

            <?php if ($mtListingRoom): ?>
            <div class="alert alert-info mb-4" style="font-size:13px; border:1px solid var(--lv-blue); background:rgba(0,102,255,.05);">
              <i class="bi bi-people-fill"></i>
              این کالا در یک <b>مبادله چندنفره</b> حضور دارد. با انتخاب کالای خود، درخواست پیوستن به این گروه را ارسال می‌کنید.
            </div>
            <?php endif; ?>

            <?php if (!$mtListingRoom): ?>
            <div class="lv-offer-types">
              <button type="button" class="lv-offer-type<?= $myListings ? ' active' : '' ?>" data-type="item">
                <div class="lv-offer-icon"><i class="bi bi-box-seam"></i></div>
                <div class="lv-offer-type-info">
                  <div class="lv-offer-type-title">کالا دارم</div>
                  <p class="lv-offer-type-desc">یک کالای ثبت‌شده را برای معاوضه انتخاب کنید</p>
                </div>
              </button>
              <button type="button" class="lv-offer-type<?= !$myListings ? ' active' : '' ?>" data-type="message">
                <div class="lv-offer-icon"><i class="bi bi-chat-dots"></i></div>
                <div class="lv-offer-type-info">
                  <div class="lv-offer-type-title">کالا جهت معاوضه ندارم</div>
                  <p class="lv-offer-type-desc">اگر کالایی ندارید، مستقیم پیام بگذارید</p>
                </div>
              </button>
            </div>
            <?php endif; ?>

            <div id="lv-offer-item-section">
              <?php if ($myListings): ?>
              <select class="form-control lv-offer-select" name="offer_listing_id" id="offer-listing">
                <option value="">یکی از کالاهای خود را انتخاب کنید</option>
                <?php foreach ($myListings as $ml): ?>
                <option value="<?= $ml['id'] ?>"<?= $isoFromListingId === (int)$ml['id'] ? ' selected' : '' ?>><?= h(mb_strimwidth($ml['title'], 0, 50, '…')) ?></option>
                <?php endforeach; ?>
              </select>
              <?php else: ?>
              <div class="alert alert-info mb-3">
                <i class="bi bi-box-seam"></i> هنوز کالایی برای پیشنهاد ندارید.
                <a href="<?= APP_URL ?>/listings/create" class="btn btn-primary btn-sm" style="margin-top:8px">ثبت کالا</a>
              </div>
              <?php endif; ?>
            </div>

            <div class="form-group" style="margin-top:12px">
              <label class="form-label">پیام</label>
              <textarea class="lv-offer-textarea" name="message" id="lv-offer-message" placeholder="در مورد پیشنهادتان کمی توضیح بدهید..."></textarea>
            </div>

            <?php if (!$mtListingRoom && multi_trade_enabled()): ?>
            <div class="form-check" style="margin:12px 0">
              <input type="checkbox" name="as_group" value="1" id="lv-as-group" class="form-check-input">
              <label class="form-check-label" for="lv-as-group" style="font-size:13px;">
                این معامله به‌صورت <b>مبادله چندنفره</b> (۳ تا ۵ نفر) انجام شود
              </label>
            </div>
            <?php endif; ?>

            <button type="submit" class="lv-btn lv-btn--outline lv-btn--swap" data-trade-gate>
              <i class="bi bi-send"></i> ارسال پیشنهاد
            </button>
          </form>
          <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($showSwapSuggestions): ?>
        <?php $swapListingId = $id; include __DIR__ . '/../includes/listing_swap_suggestions_section.php'; ?>
        <?php endif; ?>

        <?php if (!empty($isoReverseMatches)): ?>
        <section id="iso-reverse-matches" class="lv-related-section" aria-label="کاربرانی که دنبال این کالا هستند">
          <h3 class="lv-related-title">
            <i class="bi bi-search-heart" style="color:var(--accent)"></i>
            کاربرانی که دنبال کالای شبیه این هستند
            <span class="badge badge-accent" style="margin-inline-start:8px;font-size:.7rem"><?= fmt_num(count($isoReverseMatches)) ?> مورد</span>
          </h3>
          <div style="color:var(--text-muted);font-size:.85rem;margin:8px 0 16px;padding-inline:4px">
            این کاربران کالایی مشابه با این آگهی را در لیست نیازهایشان ثبت کرده‌اند. می‌توانید با مراجعه به آگهی آن‌ها، پیشنهاد معاوضه بدهید.
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:var(--sp-4)">
          <?php foreach ($isoReverseMatches as $rm):
            $rScore = (int)($rm['match_score'] ?? 0);
          ?>
            <div class="card" style="margin:0;overflow:hidden;display:flex;flex-direction:column">
              <a href="<?= h(listing_url($rm['listing_id'], $rm['title'] ?? '')) ?>" style="display:block">
                <div style="position:relative;aspect-ratio:16/9;background:var(--border);overflow:hidden">
                  <?php
                    $rmThumb = DB::fetch('SELECT filename FROM listing_images WHERE listing_id = ? AND is_primary = 1 LIMIT 1', [(int)$rm['listing_id']]);
                  ?>
                  <?php if (!empty($rmThumb['filename'])): ?>
                    <img src="<?= UPLOAD_URL . h($rmThumb['filename']) ?>" alt="<?= h($rm['source_listing_title'] ?? $rm['title']) ?>" style="width:100%;height:100%;object-fit:cover">
                  <?php else: ?>
                    <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:var(--text-muted)"><i class="bi bi-image" style="font-size:2.5rem"></i></div>
                  <?php endif; ?>
                  <div style="position:absolute;top:10px;inset-inline-end:10px">
                    <span class="match-score-pill match-score-pill--<?= $rScore >= 80 ? 'excellent' : ($rScore >= 60 ? 'good' : 'possible') ?>">
                      <?= $rScore ?>٪
                    </span>
                  </div>
                </div>
              </a>
              <div style="padding:var(--sp-4);display:flex;flex-direction:column;gap:6px;flex:1">
                <div class="fs-xs" style="color:var(--text-muted);display:flex;align-items:center;gap:4px;flex-wrap:wrap">
                  <i class="bi bi-person"></i> <?= h($rm['iso_user_name'] ?? 'کاربر') ?>
                  <?php if (!empty($rm['city'])): ?> · <i class="bi bi-geo-alt"></i> <?= h($rm['city']) ?><?php endif; ?>
                  <?php if (!empty($rm['distance_km'])): ?> · <?= fmt_num($rm['distance_km']) ?>km<?php endif; ?>
                </div>
                <div style="font-size:.85rem;color:var(--text-secondary);display:flex;gap:4px;align-items:flex-start">
                  <i class="bi bi-arrow-left-right" style="color:var(--accent);flex-shrink:0;margin-top:2px"></i>
                  <span>
                    من <strong style="color:var(--primary)"><?= h(mb_strimwidth($rm['source_listing_title'] ?? '', 0, 50, '…')) ?></strong> رو دارم
                  </span>
                </div>
                <div style="font-size:.85rem;display:flex;gap:4px;align-items:flex-start">
                  <i class="bi bi-search-heart" style="color:var(--accent-dark);flex-shrink:0;margin-top:2px"></i>
                  <span>
                    دنبال <strong><?= h(mb_strimwidth($rm['title'], 0, 50, '…')) ?></strong> می‌گردم
                  </span>
                </div>
                <?php if (!empty($rm['match_reason'])): ?>
                <div class="match-reason-box" style="margin-top:auto;font-size:.75rem"><?= h($rm['match_reason']) ?></div>
                <?php endif; ?>
                <div style="margin-top:8px">
                  <a href="<?= h(listing_url($rm['listing_id'], $rm['title'] ?? '')) ?>" class="btn btn-sm" style="width:100%;background:var(--accent);color:#fff;border:1px solid var(--accent)">
                    <i class="bi bi-eye"></i> مشاهده آگهی <?= h($rm['iso_user_name'] ?? 'او') ?>
                  </a>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>

        <?php if ($swapLandingLinks): ?>
        <section class="lv-related-section" aria-label="آگهی‌های معاوضه مرتبط">
          <h3 class="lv-related-title">آگهی‌های معاوضه مرتبط</h3>
          <div class="lv-swap-links">
            <?php foreach ($swapLandingLinks as $_lnk): ?>
            <a class="lv-chip lv-chip--gold lv-swap-link" href="<?= h($_lnk['url']) ?>"><i class="bi bi-arrow-left-right"></i> <?= h($_lnk['label']) ?></a>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>
      </div>

      <!-- ── ستون رسانه (گالری، یادداشت، نقشه، گزارش) ─────────────────── -->
      <aside class="lv-media-col" aria-label="تصاویر و اطلاعات مکانی آگهی">
        <?php if ($images): ?>
        <div class="lv-gallery-section">
          <div class="lv-gallery-main" id="lv-gallery-main" onclick="openImageLightbox('<?= UPLOAD_URL . h($images[0]['filename']) ?>')">
            <img id="lv-gallery-main-img" src="<?= UPLOAD_URL . h($images[0]['filename']) ?>" alt="<?= h($listing['title']) ?>" width="800" height="500" loading="eager" fetchpriority="high" decoding="async">
          </div>
          <?php if (count($images) > 1): ?>
          <div class="lv-gallery-thumbs" id="lv-gallery-thumbs">
            <?php foreach ($images as $i => $img): ?>
            <img class="lv-gallery-thumb<?= $i === 0 ? ' active' : '' ?>" src="<?= UPLOAD_URL . h($img['filename']) ?>" alt="" width="80" height="60" loading="lazy" decoding="async" data-full="<?= UPLOAD_URL . h($img['filename']) ?>">
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="lv-gallery-section">
          <div class="lv-gallery-main lv-gallery-main--empty"><i class="bi bi-image"></i></div>
        </div>
        <?php endif; ?>

        <?php if ($showNearbySection): ?>
        <div class="lv-nearby-col">
          <?php $nearbyListingId = $id; $nearbyDesktop = true; include __DIR__ . '/../includes/listing_nearby_section.php'; ?>
        </div>
        <?php endif; ?>

        <button type="button" class="lv-report-link" data-report-open>
          <i class="bi bi-flag"></i> گزارش آگهی
        </button>
      </aside>
    </div>
  </div>
</main>

<?php
$reportReasons = [
    'fake'      => 'آگهی جعلی یا تلاش برای کلاهبرداری',
    'wrong'     => 'اطلاعات یا دسته‌بندی نادرست',
    'sold'      => 'کالا فروخته یا معاوضه شده است',
    'duplicate' => 'آگهی تکراری',
    'offensive' => 'محتوای نامناسب یا توهین‌آمیز',
    'other'     => 'سایر موارد',
];
?>
<!-- Report listing modal -->
<div class="lv-report-modal" id="lv-report-modal" role="dialog" aria-modal="true" aria-labelledby="lv-report-title">
  <div class="lv-report-modal__backdrop" data-report-close></div>
  <div class="lv-report-modal__panel">
    <h2 class="lv-report-modal__title" id="lv-report-title">گزارش آگهی</h2>
    <p class="lv-report-modal__lead">دلیل گزارش این آگهی را انتخاب کنید. گزارش شما برای بررسی به تیم <?= h(APP_NAME) ?> ارسال می‌شود.</p>
    <form method="POST" class="lv-report-modal__form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="report_listing">
      <div class="lv-report-modal__reasons">
        <?php foreach ($reportReasons as $_rk => $_rv): ?>
        <label class="lv-report-modal__reason">
          <input type="radio" name="report_reason" value="<?= h($_rk) ?>"<?= $_rk === 'other' ? ' checked' : '' ?>>
          <span><?= h($_rv) ?></span>
        </label>
        <?php endforeach; ?>
      </div>
      <textarea name="report_note" class="lv-report-modal__note" rows="3" maxlength="500" placeholder="توضیحات بیشتر (اختیاری)"></textarea>
      <div class="lv-report-modal__actions">
        <button type="button" class="lv-report-modal__cancel" data-report-close>انصراف</button>
        <button type="submit" class="lv-report-modal__submit"><i class="bi bi-flag"></i> ثبت گزارش</button>
      </div>
    </form>
  </div>
</div>

<script>
/* ── گالری دسکتاپ: تغییر تصویر اصلی با انتخاب بندانگشتی ─────────────────── */
(function () {
  var mainImg = document.getElementById('lv-gallery-main-img');
  var thumbs  = document.getElementById('lv-gallery-thumbs');
  if (!mainImg || !thumbs) return;
  thumbs.querySelectorAll('.lv-gallery-thumb').forEach(function (thumb) {
    thumb.addEventListener('click', function () {
      var full = thumb.getAttribute('data-full');
      if (!full) return;
      mainImg.src = full;
      var main = document.getElementById('lv-gallery-main');
      if (main) main.setAttribute('onclick', "openImageLightbox('" + full + "')");
      thumbs.querySelectorAll('.lv-gallery-thumb').forEach(function (t) { t.classList.remove('active'); });
      thumb.classList.add('active');
    });
  });
})();

/* ── مودال گزارش آگهی ───────────────────────────────────────────────────── */
(function () {
  var modal = document.getElementById('lv-report-modal');
  if (!modal) return;
  document.querySelectorAll('[data-report-open]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      modal.classList.add('is-open');
      document.body.classList.add('lv-modal-open');
    });
  });
  modal.querySelectorAll('[data-report-close]').forEach(function (el) {
    el.addEventListener('click', function () { modal.classList.remove('is-open'); document.body.classList.remove('lv-modal-open'); });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.classList.contains('is-open')) { modal.classList.remove('is-open'); document.body.classList.remove('lv-modal-open'); }
  });
})();

/* ── مودال ارسال پیشنهاد (دسکتاپ) ───────────────────────────────────────── */
(function () {
  var modal = document.getElementById('lv-offer-modal');
  if (!modal) return;
  function open() { modal.classList.add('is-open'); document.body.classList.add('lv-modal-open'); }
  function close() { modal.classList.remove('is-open'); document.body.classList.remove('lv-modal-open'); }
  document.querySelectorAll('[data-offer-open]').forEach(function (btn) {
    btn.addEventListener('click', function (e) { e.preventDefault(); open(); });
  });
  modal.querySelectorAll('[data-offer-close]').forEach(function (el) { el.addEventListener('click', close); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.classList.contains('is-open')) close();
  });
  if (modal.hasAttribute('data-auto-open')) open();
})();

const offerTypeInput = document.getElementById('lv-offer-type-input');
const offerItemSection = document.getElementById('lv-offer-item-section');
const offerTypeButtons = document.querySelectorAll('.lv-offer-type');

document.querySelectorAll('[data-navigate]').forEach(function (el) {
  el.addEventListener('click', function (e) {
    const url = el.getAttribute('data-navigate');
    if (!url) return;
    e.preventDefault();
    window.location.href = url;
  });
});

function lvSetOfferType(type) {
  if (!offerTypeInput) return;
  offerTypeInput.value = type;
  offerTypeButtons.forEach(function (button) {
    button.classList.toggle('active', button.dataset.type === type);
  });
  if (offerItemSection) {
    offerItemSection.style.display = type === 'item' ? '' : 'none';
  }
}

offerTypeButtons.forEach(function (button) {
  button.addEventListener('click', function () {
    lvSetOfferType(button.dataset.type || 'message');
  });
});

if (offerTypeInput) {
  lvSetOfferType(offerTypeInput.value || 'message');
}

document.getElementById('offer-form')?.addEventListener('submit', function (e) {
  const type = offerTypeInput?.value || 'message';
  const message = document.getElementById('lv-offer-message')?.value.trim() || '';
  if (type === 'item') {
    const listing = document.getElementById('offer-listing');
    if (!listing || !listing.value) {
      e.preventDefault();
      showToast('لطفاً یکی از کالاهای خود را انتخاب کنید.', 'error');
      return;
    }
  }
  if (type === 'message' && !message) {
    e.preventDefault();
    showToast('برای ارسال پیشنهاد بدون کالا، پیام لازم است.', 'error');
  }
});

document.getElementById('share-listing-btn')?.addEventListener('click', function () {
  const title = '<?= addslashes($listing['title']) ?>';
  if (navigator.share) {
    navigator.share({ title, url: location.href }).catch(() => {});
  } else {
    navigator.clipboard.writeText(location.href).then(() => showToast('لینک کپی شد!', 'success'));
  }
});

document.querySelectorAll('.lv-specs__toggle').forEach(function (btn) {
  btn.addEventListener('click', function () {
    const more = btn.previousElementSibling;
    if (!more || !more.classList.contains('lv-specs__more')) return;
    const isOpen = btn.getAttribute('aria-expanded') === 'true';
    btn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
    more.hidden = isOpen;
  });
});
</script>
<?php if ($offerError && ($_POST['action'] ?? '') === 'make_offer' && ($_POST['offer_type'] ?? '') === 'item'): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  if (!window.matchMedia('(max-width: 768px)').matches) return;
  var sheet = document.getElementById('lv-offer-sheet');
  if (sheet) {
    sheet.classList.add('is-open');
    document.body.classList.add('lv-modal-open');
  }
});
</script>
<?php endif; ?>
<!-- Trade disclaimer modal -->
<div class="trade-note" id="trade-note" role="dialog" aria-modal="true" aria-labelledby="trade-note-title">
  <div class="trade-note__backdrop" data-trade-note-close></div>
  <div class="trade-note__panel">
    <div class="trade-note__icon"><i class="bi bi-exclamation"></i></div>
    <h2 class="trade-note__title" id="trade-note-title">اطلاعیه مهم</h2>
    <p class="trade-note__text">
      سواَپین صرفاً بستر انتشار آگهی و ایجاد ارتباط میان کاربران است و در معاملات هیچ‌گونه دخالتی ندارد. مسئولیت صحت اطلاعات، شرایط تهاتر، ارزش‌گذاری و اجرای توافقات بر عهده کاربران می‌باشد. لطفاً پیش از هرگونه توافق، نسبت به بررسی دقیق آگهی، احراز هویت طرف مقابل و اطمینان از شرایط معامله اقدام نمایید. انجام معاملات آگاهانه و بررسی کامل، از بروز مشکلات احتمالی جلوگیری خواهد کرد.
    </p>
    <button type="button" class="trade-note__cancel" data-trade-note-close>انصراف</button>
    <button type="button" class="trade-note__ok" data-trade-note-confirm>متوجه شدم</button>
  </div>
</div>

<!-- Risk warning modal (زنگ خطرهای قبل از معامله) -->
<div class="trade-note" id="risk-note" role="dialog" aria-modal="true" aria-labelledby="risk-note-title">
  <div class="trade-note__backdrop" data-risk-close></div>
  <div class="trade-note__panel trade-note__panel--risk">
    <div class="trade-note__icon"><i class="bi bi-exclamation-triangle-fill"></i></div>
    <h2 class="trade-note__title" id="risk-note-title">زنگ خطرهای قبل از معامله</h2>
    <div class="risk-note__body">
      <p class="risk-note__heading">روش‌های رایج کلاهبرداری</p>
      <ul class="risk-note__list">
        <li>دریافت بیعانه</li>
        <li>دریافت پول به بهانهٔ هزینهٔ ارسال</li>
        <li>تحویل کالای تقلبی یا معیوب</li>
        <li>درخواست اطلاعات بانکی یا هویتی</li>
        <li>درخواست «کد تأییدِ ۶ رقمی ورود به حساب سواپین»</li>
      </ul>
      <p class="risk-note__heading">در این موارد به شدت احتیاط کنید</p>
      <ul class="risk-note__list risk-note__list--alert">
        <li>آگهی‌گذار درخواست بیعانه دارد</li>
        <li>قیمت کالا پایین و وسوسه‌کننده است</li>
      </ul>
    </div>
    <button type="button" class="trade-note__ok" data-risk-close>متوجه شدم</button>
  </div>
</div>

<!-- Image Lightbox Modal -->
<div id="image-lightbox" class="image-lightbox" onclick="closeImageLightbox()" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.9);z-index:9999;justify-content:center;align-items:center;cursor:zoom-out;">
  <button type="button" onclick="event.stopPropagation();closeImageLightbox()" style="position:absolute;top:20px;right:20px;background:none;border:none;color:white;font-size:2rem;cursor:pointer;">
    <i class="bi bi-x-lg"></i>
  </button>
  <img id="lightbox-img" src="" style="max-width:90%;max-height:90%;object-fit:contain;">
</div>

<script>
function openImageLightbox(imgSrc) {
  const lightbox = document.getElementById('image-lightbox');
  const img = document.getElementById('lightbox-img');
  img.src = imgSrc;
  lightbox.style.display = 'flex';
  document.body.style.overflow = 'hidden';
}

function closeImageLightbox() {
  const lightbox = document.getElementById('image-lightbox');
  lightbox.style.display = 'none';
  document.body.style.overflow = '';
}

// Close lightbox on escape key
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    closeImageLightbox();
  }
});
</script>
<script src="<?= APP_URL ?>/src/js/listing-view-mobile.js?v=<?= filemtime(__DIR__ . '/../src/js/listing-view-mobile.js') ?>"></script>
<?php if ($showNearbySection): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<?php endif; ?>
<?php if ($showSwapSuggestions || $showNearbySection): ?>
<script src="<?= APP_URL ?>/src/js/listing-nearby.js?v=<?= filemtime(__DIR__ . '/../src/js/listing-nearby.js') ?>"></script>
<?php endif; ?>

<?php render_footer(); ?>
