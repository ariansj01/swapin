<?php
// includes/listing_card.php
// Expects $l = listing row with seller/category data, $user = current auth user

/** @var array $l Listing row (injected by caller scope) */
/** @var array|null $user Current authenticated user (injected by caller scope) */

if (!isset($l) || !is_array($l) || empty($l['id'])) {
    return;
}

static $_savedListingIds = null;
if ($_savedListingIds === null) {
    $_savedListingIds = [];
    $currentUser = $user ?? auth_user();
    if (!empty($currentUser['id'])) {
        $_savedListingIds = array_map('intval', array_column(
            DB::fetchAll('SELECT listing_id FROM saved_listings WHERE user_id = ?', [(int)$currentUser['id']]),
            'listing_id'
        ));
    }
}

// نقشه‌ی فروشگاه‌ها؛ توسط listing_card_prefetch() پر می‌شود تا کوئری per-card حذف شود
$GLOBALS['lc_store_map'] = $GLOBALS['lc_store_map'] ?? [];

$storeName = null;
$storeSlug = null;
if (isset($l['store_name']) && isset($l['store_slug'])) {
    $storeName = trim((string)$l['store_name']);
    $storeSlug = trim((string)$l['store_slug']);
}
if ((!$storeName || !$storeSlug) && !empty($l['user_id'])) {
    $uid = (int)$l['user_id'];
    if (!array_key_exists($uid, $GLOBALS['lc_store_map'])) {
        $usersCols = db_table_columns('users');
        $cols = [];
        if (in_array('store_name', $usersCols)) $cols[] = 'store_name';
        if (in_array('store_slug', $usersCols)) $cols[] = 'store_slug';
        if ($cols) {
            $row = DB::fetch('SELECT ' . implode(', ', $cols) . ' FROM users WHERE id = ?', [$uid]);
            $GLOBALS['lc_store_map'][$uid] = $row ? [
                'name' => trim((string)($row['store_name'] ?? '')),
                'slug' => trim((string)($row['store_slug'] ?? '')),
            ] : ['name' => '', 'slug' => ''];
        } else {
            $GLOBALS['lc_store_map'][$uid] = ['name' => '', 'slug' => ''];
        }
    }
    if (empty($storeName)) $storeName = $GLOBALS['lc_store_map'][$uid]['name'];
    if (empty($storeSlug)) $storeSlug = $GLOBALS['lc_store_map'][$uid]['slug'];
}
$hasStore = $storeName && $storeSlug;

$listingMode = trim((string)($l['listing_mode'] ?? ''));
if ($listingMode === '') {
    $listingMode = 'swap';
}
$dealType = trim((string)($l['deal_type'] ?? $listingMode));
if ($dealType === '') {
    $dealType = 'swap';
}
$hasSwapCta = in_array($listingMode, ['swap', 'both'], true);
$hasSellCta = $hasStore && in_array($listingMode, ['sell', 'both'], true);
$isSaved  = isset($l['id']) && in_array((int)$l['id'], $_savedListingIds, true);
$cardHref = listing_url($l);
$cardPath = (string) parse_url($cardHref, PHP_URL_PATH);

// آگهی‌های حالت «فروش»: به‌جای «پیشنهاد معاوضه» دکمه «خرید» (مستقیم به صفحه پرداخت)
$cardBuyUrl = null;
if ($listingMode === 'sell') {
    require_once __DIR__ . '/store_orders.php';
    $cardViewer = $user ?? auth_user();
    if (function_exists('listing_can_cash_buy') && listing_can_cash_buy($l, $cardViewer)) {
        $cardCheckoutPath = '/orders/checkout?listing_id=' . (int)$l['id'];
        $cardBuyUrl = !empty($cardViewer['id'])
            ? APP_URL . $cardCheckoutPath
            : APP_URL . '/auth/login?redirect=' . urlencode($cardCheckoutPath);
    }
}
$allPromotions = function_exists('listing_all_promotions_meta') ? listing_all_promotions_meta($l) : [];
$promotionMeta = $allPromotions[0] ?? null;
$promotionClass = $promotionMeta['card_class'] ?? '';
$hasPromo = !empty($allPromotions);

$cardLayout = isset($cardLayout) ? $cardLayout : 'vertical';
$isHorizontal = $cardLayout === 'horizontal';
$isPremiumHorizontal = $cardLayout === 'premium-horizontal';
?>
<article class="listing-card listing-card--v2 <?= $isHorizontal ? 'listing-card--horizontal' : '' ?> <?= $isPremiumHorizontal ? 'listing-card--premium-horizontal' : '' ?> <?= h($promotionClass) ?>" style="cursor: pointer;" data-navigate="<?= $cardHref ?>" data-listing-id="<?= (int)$l['id'] ?>" data-category-id="<?= (int)($l['category_id'] ?? 0) ?>"<?= !empty($l['recommendation_log_id']) ? ' data-recommendation-log-id="' . (int)$l['recommendation_log_id'] . '"' : '' ?>>

  <!-- ========== IMAGE SECTION (TOP) ========== -->
  <div class="lc-media-wrapper">
    <?php if (!empty($l['thumb'])): ?>
    <img src="<?= UPLOAD_URL . h($l['thumb']) ?>" alt="<?= h($l['title']) ?>" class="listing-card__media-img" width="360" height="230" loading="lazy" decoding="async">
    <?php else: ?>
    <div class="listing-card__media-placeholder">
      <i class="bi bi-image"></i>
    </div>
    <?php endif; ?>

    <!-- Badges Row on Image - Top Right -->
    <div class="lc-badges-row"
         style="display:flex !important; visibility:visible !important; opacity:1 !important; pointer-events:auto !important;">
      <?php // بدج «نوع معامله» (معاوضه / فروش / معاوضه یا فروش) ?>
      <span class="lc-badge lc-badge--deal lc-badge--deal-<?= h($dealType) ?>"
            style="display:inline-flex !important; visibility:visible !important; opacity:1 !important;"
            title="نوع معامله">
        <i class="bi <?= h(deal_type_icon($dealType)) ?>"></i>
        <?= h(deal_type_label($dealType)) ?>
      </span>
      <?php if ($hasPromo): ?>
        <?php foreach ($allPromotions as $p): ?>
      <span class="lc-badge lc-badge--promo <?= $p['badge_class'] ?? '' ?>"
            style="display:inline-flex !important; visibility:visible !important; opacity:1 !important;">
        <i class="bi <?= $p['icon'] ?? 'bi-star-fill' ?>"></i>
        <?= h($p['label'] ?? 'پلن ویژه') ?>
      </span>
        <?php endforeach; ?>
      <?php endif; ?>
      <?php
      // بدج «مبادله چندنفره» — نقطه ورود برای درخواست پیوستن به اتاق گروهی در حال تشکیل
      if (!isset($GLOBALS['lc_mt_rooms'])) {
          require_once __DIR__ . '/multi_trade.php';
          $GLOBALS['lc_mt_rooms'] = multi_trade_open_rooms_by_listing();
      }
      $mtRoomId     = $GLOBALS['lc_mt_rooms'][(int)$l['id']] ?? null;
      $mtBadgeUser  = $currentUser ?? auth_user();
      if ($mtRoomId && (int)($l['user_id'] ?? 0) !== (int)($mtBadgeUser['id'] ?? 0)):
      ?>
      <a class="lc-badge lc-badge--group"
         style="display:inline-flex !important; visibility:visible !important; opacity:1 !important;"
         href="<?= h(multi_trade_room_url((int)$mtRoomId)) ?>"
         title="مبادله چندنفره — درخواست پیوستن"
         onclick="event.stopPropagation()">
        <i class="bi bi-people-fill"></i>
        مبادله چندنفره
      </a>
      <?php endif; ?>
    </div>

    <!-- Favorite Button - Top Left (Only for standard vertical) -->
    <?php if (!$isHorizontal && !$isPremiumHorizontal): ?>
    <?php $currentUser = $currentUser ?? auth_user(); ?>
    <?php if (!empty($currentUser['id'])): ?>
    <!-- <button type="button"
            class="lc-fav-btn<?= $isSaved ? ' is-saved' : '' ?>"
            style="display:inline-flex !important; visibility:visible !important; opacity:1 !important; pointer-events:auto !important;"
            data-save-toggle="<?= $isSaved ? 'true' : 'false' ?>"
            data-listing-id="<?= (int)$l['id'] ?>"
            aria-label="<?= $isSaved ? 'حذف از علاقه‌مندی‌ها' : 'افزودن به علاقه‌مندی‌ها' ?>"
            aria-pressed="<?= $isSaved ? 'true' : 'false' ?>"
            onclick="event.stopPropagation()">
      <i class="bi bi-<?= $isSaved ? 'heart-fill' : 'heart' ?>"></i>
    </button> -->
    <?php else: ?>
    <a href="<?= APP_URL ?>/auth/login?redirect=<?= urlencode($cardPath) ?>"
       class="lc-fav-btn"
       style="display:inline-flex !important; visibility:visible !important; opacity:1 !important; pointer-events:auto !important;"
       aria-label="ورود برای ذخیره"
       onclick="event.stopPropagation()">
      <i class="bi bi-heart"></i>
    </a>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  <!-- ========== CONTENT SECTION ========== -->
  <div class="lc-content">
    <?php if ($isPremiumHorizontal): ?>
      <h3 class="lc-title"><?= h($l['title']) ?></h3>
      
      <!-- Want in Return Box -->
      <?php 
      $wantText = $l['want_in_return'] ?? '';
      if (!empty($l['want_cat_name'])) {
          $wantText = $l['want_cat_name'] . (!empty($l['want_in_return']) ? ' (' . $l['want_in_return'] . ')' : '');
      }
      ?>
      <?php if (!empty($wantText)): ?>
      <div class="lc-want-box">
        <span class="lc-want-arrow"><i class="bi bi-arrow-left-right"></i></span>
        <span class="lc-want-text" style="text-align: start;">مبادله با <?= h($wantText) ?></span>
      </div>
      <?php else: ?>
      <!-- فضای جایگزین نامرئی برای هم‌ترازی ردیف lc-meta با کارت‌های معاوضه -->
      <div class="lc-want-box" aria-hidden="true" style="visibility: hidden;">
        <span class="lc-want-arrow"><i class="bi bi-arrow-left-right"></i></span>
        <span class="lc-want-text" style="text-align: start;">مبادله با —</span>
      </div>
      <?php endif; ?>

      <!-- Value / Price Row -->
      <?php if (!empty($l['estimated_value']) && (float)$l['estimated_value'] > 0): ?>
      <div class="lc-value-row">
        <span class="lc-value-label">قیمت:</span>
        <span class="lc-value-amount"><?= fmt_credit((float)$l['estimated_value']) ?></span>
      </div>
      <?php endif; ?>

      <!-- Meta Row -->
      <div class="lc-meta">
        <?php if (!empty($l['created_at'])): ?>
        <span><i class="bi bi-clock"></i> <?= timeago($l['created_at']) ?></span>
        <?php endif; ?>
        <?php if (!empty($l['city'])): ?>
        <span><i class="bi bi-geo-alt"></i> <?= h($l['city']) ?></span>
        <?php endif; ?>
      </div>

      <!-- CTA Button (only shown on desktop) -->
      <div class="lc-cta lc-cta--premium">
        <?php if ($cardBuyUrl): ?>
        <a href="<?= h($cardBuyUrl) ?>" class="lc-btn lc-btn--buy" data-navigate="<?= h($cardBuyUrl) ?>" onclick="handleCardV2Click(event, this)">
          <i class="bi bi-cart-check"></i>
          <span>خرید</span>
        </a>
        <?php else: ?>
        <a href="<?= $cardHref ?>" class="lc-btn <?= $hasSwapCta ? 'lc-btn--swap' : 'lc-btn--view' ?>" onclick="handleCardV2Click(event, this)">
          <i class="bi <?= $hasSwapCta ? 'bi-arrow-left-right' : 'bi-eye' ?>"></i>
          <span><?= $hasSwapCta ? 'پیشنهاد معاوضه' : 'مشاهده آگهی' ?></span>
        </a>
        <?php endif; ?>
      </div>
    <?php elseif ($isHorizontal): ?>
    <!-- Horizontal Minimal Layout (Title -> Condition -> Price -> Time/Location) -->
    <h3 class="lc-title"><?php if (!empty($detailCard)): ?><a href="<?= h($cardHref) ?>"><?= h($l['title']) ?></a><?php else: ?><?= h($l['title']) ?><?php endif; ?></h3>
    
    <div class="lc-h-minimal-body">
      <?php if (!empty($l['condition'])): ?>
      <div class="lc-h-condition"><?= condition_label($l['condition']) ?></div>
      <?php endif; ?>

      <?php
        $hPrice = 0;
        if (!empty($l['sell_price']) && (float)$l['sell_price'] > 0) {
            $hPrice = (float)$l['sell_price'];
        } elseif (!empty($l['estimated_value']) && (float)$l['estimated_value'] > 0) {
            $hPrice = (float)$l['estimated_value'];
        }
      ?>
      <?php if ($hPrice > 0): ?>
      <div class="lc-h-price"><?= fmt_credit($hPrice, false) ?> <span class="lc-h-unit"><?= (string)CREDIT_UNIT ?></span></div>
      <?php endif; ?>

      <div class="lc-h-meta">
        <?= timeago($l['created_at']) ?>
        <?php if (!empty($l['city'])): ?>
        در <?= h($l['city']) ?><?= !empty($l['neighborhood']) ? ' (' . h($l['neighborhood']) . ')' : '' ?>
        <?php endif; ?>
      </div>
    </div>
    <?php else: ?>
    <!-- Vertical Layout (Existing) -->
    <h3 class="lc-title"><?= h($l['title']) ?></h3>

    <!-- Value / Price Row -->
    <?php if (!empty($l['estimated_value']) && (float)$l['estimated_value'] > 0): ?>
    <div class="lc-value-row">
      <span class="lc-value-label">قیمت:</span>
      <span class="lc-value-amount" style="font-size: 0.90rem;"><?= fmt_credit((float)$l['estimated_value']) ?></span>
    </div>
    <?php endif; ?>

    <!-- Want in Return Box -->
    <?php 
    $wantText = $l['want_in_return'] ?? '';
    if (!empty($l['want_cat_name'])) {
        $wantText = $l['want_cat_name'] . (!empty($l['want_in_return']) ? ' (' . $l['want_in_return'] . ')' : '');
    }
    ?>
    <?php if (!empty($wantText)): ?>
    <div class="lc-want-box">
      <span class="lc-want-arrow"><i class="bi bi-arrow-left-right"></i></span>
      <span class="lc-want-text" style="text-align: start;">مبادله با <?= h($wantText) ?></span>
    </div>
    <?php else: ?>
    <!-- فضای جایگزین نامرئی برای هم‌ترازی ردیف lc-meta با کارت‌های معاوضه -->
    <div class="lc-want-box" aria-hidden="true" style="visibility: hidden;">
      <span class="lc-want-arrow"><i class="bi bi-arrow-left-right"></i></span>
      <span class="lc-want-text" style="text-align: start;">مبادله با —</span>
    </div>
    <?php endif; ?>

    <!-- Meta Row -->
    <div class="lc-meta">
      <?php if (!empty($l['created_at'])): ?>
      <span><i class="bi bi-clock"></i> <?= timeago($l['created_at']) ?></span>
      <?php endif; ?>
      <!-- <?php $lcViews = (int)($l['views'] ?? 0); ?>
      <span><i class="bi bi-eye"></i> بازدید: <?= $lcViews > 5000 ? fmt_num(5000) . '+' : fmt_num($lcViews) ?></span> -->
      <?php if (!empty($l['city'])): ?>
      <span><i class="bi bi-geo-alt"></i> <?= h($l['city']) ?><?= !empty($l['neighborhood']) ? '، ' . h($l['neighborhood']) : '' ?></span>
      <?php endif; ?>
    </div>

    <!-- CTA Button -->
    <div class="lc-cta">
      <?php if ($cardBuyUrl): ?>
      <a href="<?= h($cardBuyUrl) ?>" class="lc-btn lc-btn--buy" data-navigate="<?= h($cardBuyUrl) ?>" onclick="handleCardV2Click(event, this)">
        <i class="bi bi-cart-check"></i>
        <span>خرید</span>
      </a>
      <?php else: ?>
      <a href="<?= $cardHref ?>" class="lc-btn <?= $hasSwapCta ? 'lc-btn--swap' : 'lc-btn--view' ?>" onclick="handleCardV2Click(event, this)">
        <i class="bi <?= $hasSwapCta ? 'bi-arrow-left-right' : 'bi-eye' ?>"></i>
        <span><?= $hasSwapCta ? 'پیشنهاد معاوضه' : 'مشاهده آگهی' ?></span>
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</article>

<?php
// استایل و اسکریپت کارت فقط یک‌بار در هر صفحه بارگذاری می‌شود (به‌جای تکرار برای هر کارت)
if (empty($GLOBALS['lc_card_assets_loaded'])):
    $GLOBALS['lc_card_assets_loaded'] = true;
    $lcCardCssVer = @filemtime(__DIR__ . '/../src/css/listing-card.css') ?: time();
?>
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-card.css?v=<?= $lcCardCssVer ?>">
<script>
function handleCardV2Click(event, element) {
    event.stopPropagation();
    window.location.href = element.href;
}
</script>
<?php endif; ?>
