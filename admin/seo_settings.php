<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/admin_layout.php';

$admin = require_admin();
admin_require_permission('seo_settings');
[$flash, $flashType] = admin_flash();

$errors = [];

$keys = [
    'seo_min_listings_for_index'      => ['label' => 'حداقل آگهی واقعی برای ایندکس', 'min' => 1, 'max' => 100, 'def' => defined('SWAAPIN_MIN_LISTINGS_FOR_INDEX') ? (int) SWAAPIN_MIN_LISTINGS_FOR_INDEX : 6],
    'seo_low_listing_real_threshold'  => ['label' => 'آستانهٔ «آگهی واقعی کم» در بازبینی', 'min' => 1, 'max' => 50, 'def' => 2],
    'seo_low_listing_review_min_days' => ['label' => 'کف بازهٔ بازبینی (روز)', 'min' => 1, 'max' => 365, 'def' => 60],
    'seo_low_listing_review_max_days' => ['label' => 'سقف بازهٔ بازبینی (روز)', 'min' => 1, 'max' => 365, 'def' => 90],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();

    $values = [];
    foreach ($keys as $key => $meta) {
        $raw = trim((string) ($_POST[$key] ?? ''));
        if ($raw === '' || !ctype_digit($raw)) {
            $errors[] = 'مقدار «' . $meta['label'] . '» باید یک عدد صحیح مثبت باشد.';
            continue;
        }
        $num = (int) $raw;
        if ($num < $meta['min'] || $num > $meta['max']) {
            $errors[] = 'مقدار «' . $meta['label'] . '» باید بین ' . $meta['min'] . ' و ' . $meta['max'] . ' باشد.';
            continue;
        }
        $values[$key] = $num;
    }

    if (isset($values['seo_low_listing_review_min_days'], $values['seo_low_listing_review_max_days'])
        && $values['seo_low_listing_review_max_days'] < $values['seo_low_listing_review_min_days']) {
        $errors[] = 'سقف بازهٔ بازبینی نباید کمتر از کف آن باشد.';
    }

    if (!$errors) {
        foreach ($values as $key => $num) {
            swaapin_setting_set($key, (string) $num);
        }
        admin_set_flash('تنظیمات سئو ذخیره شد.');
        header('Location: ' . APP_URL . '/admin/seo_settings.php');
        exit;
    }
}

$current = [];
foreach ($keys as $key => $meta) {
    $current[$key] = swaapin_setting_int($key, $meta['def']);
}

ob_start();
?>
<?= admin_alert_html($flash, $flashType) ?>
<?php if ($errors): ?>
<div class="alert alert-danger mb-5"><i class="bi bi-exclamation-triangle"></i> <?= h(implode(' ', $errors)) ?></div>
<?php endif; ?>

<div class="admin-header">
  <div>
    <h1>تنظیمات سئو</h1>
    <p class="fs-sm" style="color:var(--text-muted);margin:var(--sp-1) 0 0">
      آستانهٔ ایندکس بر پایهٔ «موجودی واقعی» (آگهی فعال، تأییدشده و یکتا) اعمال می‌شود؛
      آگهی seed و نسخه‌های تکراری یک فروشنده در این شمارش نمی‌آیند.
    </p>
  </div>
</div>

<form method="POST" class="card" style="padding:var(--sp-6);display:grid;gap:var(--sp-5);max-width:640px">
  <?= csrf_field() ?>

  <div class="form-group">
    <label class="form-label" for="seo_min_listings_for_index"><?= h($keys['seo_min_listings_for_index']['label']) ?></label>
    <input type="number" id="seo_min_listings_for_index" name="seo_min_listings_for_index" class="form-control"
           min="<?= $keys['seo_min_listings_for_index']['min'] ?>" max="<?= $keys['seo_min_listings_for_index']['max'] ?>"
           value="<?= (int) $current['seo_min_listings_for_index'] ?>" required>
    <p class="fs-xs" style="color:var(--text-muted);margin:6px 0 0">
      صفحات لیستی زیر این تعداد (بر پایهٔ موجودی واقعی) noindex می‌شوند. پیش‌فرض: <?= (int) $keys['seo_min_listings_for_index']['def'] ?>.
      معافیت مصوب دسته‌های قدیمی (نقشهٔ ۳۰۱) از این آستانه مستقل می‌ماند.
    </p>
  </div>

  <div class="form-group">
    <label class="form-label" for="seo_low_listing_real_threshold"><?= h($keys['seo_low_listing_real_threshold']['label']) ?></label>
    <input type="number" id="seo_low_listing_real_threshold" name="seo_low_listing_real_threshold" class="form-control"
           min="<?= $keys['seo_low_listing_real_threshold']['min'] ?>" max="<?= $keys['seo_low_listing_real_threshold']['max'] ?>"
           value="<?= (int) $current['seo_low_listing_real_threshold'] ?>" required>
    <p class="fs-xs" style="color:var(--text-muted);margin:6px 0 0">
      صفحاتی که موجودی واقعی‌شان کمتر از این عدد است وارد «فهرست بازبینی کم‌آگهی» می‌شوند. پیش‌فرض: <?= (int) $keys['seo_low_listing_real_threshold']['def'] ?>.
    </p>
  </div>

  <div class="form-group">
    <label class="form-label" for="seo_low_listing_review_min_days"><?= h($keys['seo_low_listing_review_min_days']['label']) ?></label>
    <input type="number" id="seo_low_listing_review_min_days" name="seo_low_listing_review_min_days" class="form-control"
           min="<?= $keys['seo_low_listing_review_min_days']['min'] ?>" max="<?= $keys['seo_low_listing_review_min_days']['max'] ?>"
           value="<?= (int) $current['seo_low_listing_review_min_days'] ?>" required>
    <p class="fs-xs" style="color:var(--text-muted);margin:6px 0 0">
      کمترین مدت افت متوالی موجودی (روز) برای ورود جدی به بازبینی. پیش‌فرض: <?= (int) $keys['seo_low_listing_review_min_days']['def'] ?>.
    </p>
  </div>

  <div class="form-group">
    <label class="form-label" for="seo_low_listing_review_max_days"><?= h($keys['seo_low_listing_review_max_days']['label']) ?></label>
    <input type="number" id="seo_low_listing_review_max_days" name="seo_low_listing_review_max_days" class="form-control"
           min="<?= $keys['seo_low_listing_review_max_days']['min'] ?>" max="<?= $keys['seo_low_listing_review_max_days']['max'] ?>"
           value="<?= (int) $current['seo_low_listing_review_max_days'] ?>" required>
    <p class="fs-xs" style="color:var(--text-muted);margin:6px 0 0">
      بیشترین مدت افت (روز) که پیش از آن تصمیم noindex/canonical بررسی می‌شود. پیش‌فرض: <?= (int) $keys['seo_low_listing_review_max_days']['def'] ?>.
    </p>
  </div>

  <div>
    <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> ذخیرهٔ تنظیمات</button>
  </div>
</form>

<div class="card" style="padding:var(--sp-6);margin-top:var(--sp-6);max-width:640px">
  <h3 style="margin:0 0 8px">ابزارهای بازبینی موجودی</h3>
  <p class="fs-sm" style="color:var(--text-muted);margin:0 0 8px">
    این تنظیمات در شمارش موجودی صفحات لیستی، آستانهٔ ایندکس و سایت‌مپ اعمال می‌شوند (کش ندارند و بلافاصله اثر می‌گذارند).
  </p>
  <ul class="fs-sm" style="margin:0;padding-inline-start:18px;line-height:2">
    <li><code dir="ltr">php tools/seo-inventory-snapshot.php --apply</code> — ثبت روزانهٔ موجودی واقعی همهٔ صفحات لیستی</li>
    <li><code dir="ltr">php tools/seo-low-listing-review.php --gsc=storage/gsc-pages.csv</code> — ساخت فهرست بازبینی کم‌آگهی</li>
    <li><code dir="ltr">php tools/seo-seed-mark.php --apply</code> — علامت‌گذاری آگهی‌های seed با source=import</li>
  </ul>
</div>

<?php
$content = (string) ob_get_clean();
render_admin_head('تنظیمات سئو');
render_admin_shell($admin, 'seo_settings', $content);
render_admin_footer();
