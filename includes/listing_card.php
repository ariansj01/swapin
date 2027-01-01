<?php
// includes/listing_card.php
// Expects $l = listing row with seller/category data, $user = current auth user

/** @var array $l Listing row (injected by caller scope) */
/** @var array|null $user Current authenticated user (injected by caller scope) */

if (!isset($l) || !is_array($l) || empty($l['id'])) {
    return;
}

$listingMode = trim((string)($l['listing_mode'] ?? ''));
if ($listingMode === '') {
    $listingMode = 'swap';
}
$dealType = trim((string)($l['deal_type'] ?? $listingMode));
if ($listingMode === 'sell') $dealType = 'sell';
if ($dealType === '') {
    $dealType = 'swap';
}
$cardHref = listing_url($l);
$allPromotions = function_exists('listing_all_promotions_meta') ? listing_all_promotions_meta($l) : [];
$promotionMeta = $allPromotions[0] ?? null;
$promotionClass = $promotionMeta['card_class'] ?? '';
$hasPromo = !empty($allPromotions);

// چیدمان یکسان افقی برای همهٔ کارت‌های آگهی (تصویر چپ، محتوا راست)
$currentUser = $currentUser ?? auth_user();

// متن «مبادله با ...»
$wantText = $l['want_in_return'] ?? '';
if (!empty($l['want_cat_name'])) {
    $wantText = $l['want_cat_name'];
}

// مبلغ نمایشی (قیمت فروش یا ارزش تخمینی)
$cardPrice = 0.0;
if ($listingMode !== 'swap' && !empty($l['sell_price']) && (float)$l['sell_price'] > 0) {
    $cardPrice = (float)$l['sell_price'];
} elseif (!empty($l['estimated_value']) && (float)$l['estimated_value'] > 0) {
    $cardPrice = (float)$l['estimated_value'];
}
?>
<article class="listing-card lc-uni <?= h($promotionClass) ?>" style="cursor: pointer;" data-navigate="<?= h($cardHref) ?>" data-listing-id="<?= (int)$l['id'] ?>" data-category-id="<?= (int)($l['category_id'] ?? 0) ?>"<?= !empty($l['recommendation_log_id']) ? ' data-recommendation-log-id="' . (int)$l['recommendation_log_id'] . '"' : '' ?>>

  <!-- ========== IMAGE (LEFT) ========== -->
  <div class="lc-uni__media">
    <?php if (!empty($l['thumb'])): ?>
    <img src="<?= UPLOAD_URL . h($l['thumb']) ?>" alt="<?= h($l['title']) ?>" class="lc-uni__img" width="240" height="240" loading="lazy" decoding="async">
    <?php else: ?>
    <div class="lc-uni__placeholder">
      <i class="bi bi-image"></i>
    </div>
    <?php endif; ?>
  </div>

  <!-- ========== CONTENT (RIGHT) ========== -->
  <div class="lc-uni__body">

    <!-- Badges -->
    <div class="lc-uni__badges">
      <?php // بدج «نوع معامله» (معاوضه / فروش / معاوضه یا فروش) ?>
      <span class="lc-uni__badge lc-uni__badge--<?= h($dealType) ?>" title="نوع معامله">
        <i class="bi <?= h(deal_type_icon($dealType)) ?>"></i>
        <?= h(deal_type_label($dealType)) ?>
      </span>
      <?php if ($hasPromo): ?>
        <?php foreach ($allPromotions as $p): ?>
      <span class="lc-uni__badge lc-uni__badge--promo <?= h($p['badge_class'] ?? '') ?>">
        <i class="bi <?= h($p['icon'] ?? 'bi-star-fill') ?>"></i>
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
      $mtRoomId = $GLOBALS['lc_mt_rooms'][(int)$l['id']] ?? null;
      if ($mtRoomId && (int)($l['user_id'] ?? 0) !== (int)($currentUser['id'] ?? 0)):
      ?>
      <a class="lc-uni__badge lc-uni__badge--group"
         href="<?= h(multi_trade_room_url((int)$mtRoomId)) ?>"
         title="مبادله چندنفره — درخواست پیوستن"
         onclick="event.stopPropagation()">
        <i class="bi bi-people-fill"></i>
        مبادله چندنفره
      </a>
      <?php endif; ?>
    </div>

    <h3 class="lc-uni__title"><a href="<?= h($cardHref) ?>"><?= h($l['title']) ?></a></h3>


    <?php if ($dealType !== 'sell' && trim($wantText) !== ''): ?>
    <div class="lc-uni__info lc-uni__info--want">
      <i class="bi bi-arrow-left-right"></i>
      <span>مبادله با <?= h($wantText) ?></span>
    </div>
    <?php endif; ?>
    <?php if ($cardPrice > 0): ?>
    <div class="lc-uni__info lc-uni__info--price">
      <span class="lc-uni__price-label"><?= $listingMode !== 'swap' && (float)($l['sell_price'] ?? 0) > 0 ? 'قیمت' : 'ارزش تخمینی' ?></span>
      <span class="lc-uni__price-amount"><?= fmt_credit($cardPrice) ?></span>
    </div>
    <?php endif; ?>

    <!-- Meta (time + location) -->
    <div class="lc-uni__meta">
      <?php if (!empty($l['created_at'])): ?>
      <span><i class="bi bi-clock"></i> <?= timeago($l['created_at']) ?></span>
      <?php endif; ?>
      <?php if (!empty($l['city'])): ?>
      <span><i class="bi bi-geo-alt"></i> <?= h($l['city']) ?></span>
      <?php endif; ?>
    </div>
  </div>
</article>

<?php
// استایل کارت فقط یک‌بار در هر صفحه بارگذاری می‌شود (به‌جای تکرار برای هر کارت)
if (empty($GLOBALS['lc_card_assets_loaded'])):
    $GLOBALS['lc_card_assets_loaded'] = true;
    $lcCardCssVer = @filemtime(__DIR__ . '/../src/css/listing-card.css') ?: time();
?>
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-card.css?v=<?= $lcCardCssVer ?>">
<?php endif; ?>
