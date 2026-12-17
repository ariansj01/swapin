<?php
/** Primary swap suggestions CTA for listing detail page. */
$swapListingId = (int) ($swapListingId ?? 0);
if ($swapListingId <= 0) {
    return;
}
$swapCanFeedback = !empty($user);
$swapCanOffer = !empty($swapCanOffer);
$swapSourceTitle = (string) ($swapSourceTitle ?? '');

// رندر سمت سرور: پیشنهادهای معاوضه بر اساس قواعد سیستم پیش از اجرای JS در HTML اولیه
// حاضر می‌شوند تا لینک‌های آگهی‌به‌آگهی برای کراولر قابل‌مشاهده باشند (راه دائمی جایگزین Allow در robots.txt).
$swapSuggestionItems = [];
if (function_exists('listing_nearby_load_source')
    && function_exists('listing_nearby_swap_candidates')
    && function_exists('listing_nearby_suggestions_from_rules')) {
    $swapSource = listing_nearby_load_source($swapListingId);
    if ($swapSource && ($swapSource['listing_mode'] ?? 'swap') !== 'sell') {
        $swapRadius = listing_nearby_parse_radius(null);
        $swapPool = function_exists('listing_swap_ai_pool_limit') ? listing_swap_ai_pool_limit() + 8 : 20;
        $swapLimit = function_exists('listing_swap_suggestions_limit') ? listing_swap_suggestions_limit() : 6;
        $swapCandidates = listing_nearby_swap_candidates($swapSource, $swapRadius, $swapPool);
        if ($swapCandidates !== []) {
            $swapSuggestionItems = listing_nearby_suggestions_from_rules($swapCandidates, $swapLimit, $swapSource);
        }
    }
}
?>
<section class="lv-swap-cta" data-swap-cta data-listing-id="<?= $swapListingId ?>" data-can-feedback="<?= $swapCanFeedback ? '1' : '0' ?>" data-can-offer="<?= $swapCanOffer ? '1' : '0' ?>" data-source-title="<?= h($swapSourceTitle) ?>" aria-label="پیشنهادهای معاوضه"<?= $swapSuggestionItems ? '' : ' hidden' ?>>
  <div class="lv-swap-cta__head">
    <h2 class="lv-swap-cta__title"><i class="bi bi-arrow-left-right"></i> بهترین معاوضه‌های پیشنهادی برای این آگهی</h2>
    <p class="lv-swap-cta__subtitle">سواَپین بر اساس نیاز، دسته، ارزش و موقعیت، مناسب‌ترین گزینه‌های معاوضه را پیشنهاد می‌دهد.</p>
  </div>
  <div class="lv-swap-cta__body" data-swap-suggestions>
    <?php if ($swapSuggestionItems): ?>
    <p class="lv-swap-cta__source">پیشنهاد بر اساس قوانین سیستم</p>
    <div class="lv-swap-cta__grid">
      <?php foreach ($swapSuggestionItems as $swapItem): ?>
      <?php
        $swapItemUrl   = (string) ($swapItem['url'] ?? '#');
        $swapItemThumb = !empty($swapItem['thumb']) ? UPLOAD_URL . $swapItem['thumb'] : '';
        $swapItemReasons = (!empty($swapItem['reasons']) && is_array($swapItem['reasons'])) ? $swapItem['reasons'] : [];
      ?>
      <article class="lv-swap-card">
        <?php if ($swapItemThumb !== ''): ?>
        <img src="<?= h($swapItemThumb) ?>" alt="" class="lv-swap-card__thumb" loading="lazy" decoding="async">
        <?php else: ?>
        <div class="lv-swap-card__thumb lv-swap-card__thumb--empty"><i class="bi bi-image"></i></div>
        <?php endif; ?>
        <div class="lv-swap-card__body">
          <div class="lv-swap-card__score"><?= h((string) ($swapItem['match_score_fmt'] ?? '')) ?></div>
          <h3 class="lv-swap-card__title">
            <a href="<?= h($swapItemUrl) ?>"><?= h((string) ($swapItem['title'] ?? '')) ?></a>
            <?php if (!empty($swapItem['mutual'])): ?><span class="lv-swap-card__badge">معاوضه دوطرفه</span><?php endif; ?>
          </h3>
          <?php if (!empty($swapItem['distance_fmt'])): ?>
          <div class="lv-swap-card__distance"><i class="bi bi-geo-alt"></i> فاصله: <strong><?= h((string) $swapItem['distance_fmt']) ?></strong></div>
          <?php endif; ?>
          <?php if (!empty($swapItem['reason'])): ?><p class="lv-swap-card__summary"><?= h((string) $swapItem['reason']) ?></p><?php endif; ?>
          <?php if ($swapItemReasons): ?>
          <ul class="lv-swap-card__reasons">
            <?php foreach ($swapItemReasons as $swapReason): ?><li><i class="bi bi-check2"></i> <?= h((string) $swapReason) ?></li><?php endforeach; ?>
          </ul>
          <?php endif; ?>
          <div class="lv-swap-card__meta">
            <?php if (!empty($swapItem['cat_name'])): ?><span><?= h((string) $swapItem['cat_name']) ?></span><?php endif; ?>
            <?php if (!empty($swapItem['value_fmt'])): ?><span><?= h((string) $swapItem['value_fmt']) ?></span><?php endif; ?>
            <?php if (!empty($swapItem['freshness_label']) && $swapItem['freshness_label'] !== 'قدیمی'): ?><span class="lv-freshness-label"><?= h((string) $swapItem['freshness_label']) ?></span><?php endif; ?>
          </div>
          <a href="<?= h($swapItemUrl) ?>" class="lv-swap-card__link">مشاهده آگهی <i class="bi bi-chevron-left"></i></a>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="lv-swap-cta__loading">در حال یافتن بهترین معاوضه‌ها…</div>
    <?php endif; ?>
  </div>
</section>
