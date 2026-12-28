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
