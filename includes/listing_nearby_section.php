<?php
/** Nearby listings + smart swap suggestions block for listing view. */
$nearbyListingId = (int) ($nearbyListingId ?? 0);
if ($nearbyListingId <= 0) {
    return;
}

$nearbyDefaultRadius = listing_nearby_default_radius_km();
$nearbyMaxRadius = listing_nearby_max_radius_km();
$radiusOptions = [5, 10, 15, 25, 50];

// رندر سمت سرور: آگهی‌های اطراف پیش از اجرای JS در HTML اولیه حاضرند تا لینک‌های
// آگهی‌به‌آگهی برای کراولر قابل‌مشاهده باشند (راه دائمی جایگزین Allow در robots.txt).
$nearbyItems = [];
if (function_exists('listing_nearby_fetch')) {
    $nearbyResult = listing_nearby_fetch($nearbyListingId, $nearbyDefaultRadius, 4, 'relevant');
    if (!empty($nearbyResult['ok']) && !empty($nearbyResult['listings'])) {
        $nearbyItems = $nearbyResult['listings'];
    }
}
?>
<section class="lv-nearby-section" data-listing-id="<?= $nearbyListingId ?>" aria-label="آگهی‌های اطراف">
  <div class="lv-nearby-section__head">
    <h2 class="lv-nearby-section__title"><i class="bi bi-geo-alt"></i> آگهی‌های اطراف</h2>
  </div>

  <div class="lv-nearby-smart-msg" data-nearby-smart-msg hidden></div>

  <div class="lv-nearby-loading" data-nearby-loading>در حال بارگذاری نقشه و آگهی‌های اطراف…</div>

  <div class="lv-nearby-map-wrap">
    <div class="lv-nearby-map" aria-label="نقشه آگهی‌های اطراف"></div>
    <aside class="lv-nearby-panel" data-nearby-panel hidden aria-label="جزئیات آگهی انتخاب‌شده"></aside>
  </div>

  <?php if (!empty($nearbyDesktop) && !empty($nearbyStoreCard)): ?>
  <a class="lv-nearby-store-card" href="<?= h($nearbyStoreCard['url']) ?>">
    <span class="lv-nearby-store-card__icon" aria-hidden="true">🏪</span>
    <span class="lv-nearby-store-card__info">
      <span class="lv-nearby-store-card__name"><?= h($nearbyStoreCard['name']) ?></span>
      <span class="lv-nearby-store-card__meta"><?= h(fmt_num((int) ($nearbyStoreCard['count'] ?? 0))) ?> آگهی فعال</span>
    </span>
    <span class="lv-nearby-store-card__all">همه آگهی‌ها <i class="bi bi-chevron-left"></i></span>
  </a>
  <?php endif; ?>
  <div class="lv-nearby-list" data-nearby-list>
    <?php foreach ($nearbyItems as $nearbyItem): ?>
    <?php
      $nearbyItemId = (string) ($nearbyItem['listing_id'] ?? '');
      $nearbyThumb  = (string) ($nearbyItem['thumb_url'] ?? '');
    ?>
    <article class="lv-nearby-item" data-nearby-item-id="<?= h($nearbyItemId) ?>" tabindex="0" role="button" aria-pressed="false">
      <?php if ($nearbyThumb !== ''): ?>
      <img src="<?= h($nearbyThumb) ?>" alt="" class="lv-nearby-item__thumb" loading="lazy" decoding="async">
      <?php else: ?>
      <div class="lv-nearby-item__thumb lv-nearby-item__thumb--empty"><i class="bi bi-image"></i></div>
      <?php endif; ?>
      <div class="lv-nearby-item__body">
        <p class="lv-nearby-item__title"><?= h((string) ($nearbyItem['title'] ?? '')) ?></p>
        <div class="lv-nearby-item__meta">
          <?php if (!empty($nearbyItem['distance_fmt'])): ?><span class="lv-nearby-item__distance"><?= h((string) $nearbyItem['distance_fmt']) ?></span><?php endif; ?>
          <?php if (!empty($nearbyItem['nearby_score'])): ?><span class="lv-nearby-item__score"><?= h(fmt_num((int) $nearbyItem['nearby_score'])) ?>٪ مرتبط</span><?php endif; ?>
          <?php if (!empty($nearbyItem['cat_name'])): ?><span><?= h((string) $nearbyItem['cat_name']) ?></span><?php endif; ?>
          <?php if (!empty($nearbyItem['value_fmt'])): ?><span><?= h((string) $nearbyItem['value_fmt']) ?></span><?php endif; ?>
        </div>
      </div>
      <a href="<?= h((string) ($nearbyItem['url'] ?? '#')) ?>" class="lv-nearby-item__link" data-nearby-item-link aria-label="مشاهده آگهی"><i class="bi bi-chevron-left"></i></a>
    </article>
    <?php endforeach; ?>
  </div>

  <div class="lv-nearby-sheet" data-nearby-sheet hidden aria-hidden="true">
    <button type="button" class="lv-nearby-sheet__backdrop" data-nearby-sheet-close aria-label="بستن"></button>
    <div class="lv-nearby-sheet__body" data-nearby-sheet-body role="dialog" aria-modal="true" aria-label="جزئیات آگهی"></div>
  </div>

  <div class="lv-nearby-empty" data-nearby-empty hidden></div>
</section>
