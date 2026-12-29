<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/admin_layout.php';

$admin = require_admin();
if (!admin_has_permission('ai_errors', $admin)) {
    http_response_code(403);
    include __DIR__ . '/forbidden.php';
    exit;
}

$redirect = APP_URL . '/admin/ai_errors.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    if (($_POST['action'] ?? '') === 'clear') {
        if (ai_failures_clear()) {
            admin_set_flash('لیست خطاهای هوش مصنوعی پاک شد.');
        } else {
            admin_set_flash('پاک‌سازی ناموفق بود. دسترسی نوشتن پوشه storage را بررسی کنید.', 'error');
        }
    }
    header('Location: ' . $redirect);
    exit;
}

[$flash, $flashType] = admin_flash();
$failures = ai_failures_read(200);
$latest   = $failures[0] ?? null;

/** ترجمهٔ وضعیت‌های تلاش برای نمایش. */
$attemptLabel = static function (array $a): string {
    if (!empty($a['skipped'])) {
        return 'رد شد (' . h((string) $a['skipped']) . ')';
    }
    if (!empty($a['rate_limited'])) {
        return 'محدودیت نرخ (429)';
    }
    if (!empty($a['transient_fail'])) {
        return 'خطای موقت';
    }
    if (!empty($a['success'])) {
        return 'موفق';
    }
    if (!empty($a['has_parsed'])) {
        return 'پاسخ دریافت شد';
    }
    return 'ناموفق';
};

ob_start();
?>
<?= admin_alert_html($flash, $flashType) ?>

<div class="admin-header mb-5">
  <div>
    <h1>خطاهای هوش مصنوعی</h1>
    <p class="fs-sm" style="color:var(--text-muted);margin:var(--sp-1) 0 0">
      هر بار که ارتباط همه سرویس‌های هوش مصنوعی ناموفق باشد، اینجا با ذکر علت ثبت می‌شود.
    </p>
  </div>
  <?php if ($failures): ?>
  <form method="POST" onsubmit="return confirm('همه خطاهای ثبت‌شده پاک شوند؟');" style="margin:0">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="clear">
    <button type="submit" class="btn btn-outline btn-sm"><i class="bi bi-trash"></i> پاک‌سازی لیست</button>
  </form>
  <?php endif; ?>
</div>

<?php if (!$failures): ?>
<div class="card">
  <div class="card-body" style="text-align:center;padding:var(--sp-10)">
    <i class="bi bi-check2-circle" style="font-size:2.5rem;color:#059669"></i>
    <p style="margin:var(--sp-3) 0 0;color:var(--text-muted)">خطایی ثبت نشده است.</p>
  </div>
</div>
<?php else: ?>

<?php if ($latest): ?>
<div class="alert alert-warning mb-5">
  <div style="display:flex;gap:var(--sp-3);align-items:flex-start">
    <i class="bi bi-exclamation-triangle" style="font-size:1.3rem"></i>
    <div>
      <strong>آخرین خطا — <?= h((string) ($latest['feature'] ?? '')) ?></strong>
      <div class="fs-sm" style="margin-top:4px"><?= h((string) ($latest['summary'] ?? '')) ?></div>
      <div class="fs-xs" style="margin-top:4px;opacity:.85"><?= h((string) ($latest['hint'] ?? '')) ?></div>
      <div class="fs-xs" style="margin-top:4px;opacity:.7"><?= persian_datetime((int) ($latest['time'] ?? time())) ?></div>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-body" style="padding:0;overflow-x:auto">
    <table class="admin-table" style="min-width:800px">
      <thead>
        <tr>
          <th>زمان</th>
          <th>ویژگی</th>
          <th>علت</th>
          <th>راهنمای رفع</th>
          <th>جزئیات تلاش‌ها</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($failures as $i => $f): ?>
        <tr>
          <td class="fs-xs" style="white-space:nowrap;color:var(--text-muted)">
            <?= persian_datetime((int) ($f['time'] ?? 0)) ?>
          </td>
          <td class="fs-sm" style="font-weight:700;white-space:nowrap"><?= h((string) ($f['feature'] ?? '')) ?></td>
          <td class="fs-sm"><?= h((string) ($f['summary'] ?? '')) ?></td>
          <td class="fs-xs" style="color:var(--text-muted)"><?= h((string) ($f['hint'] ?? '')) ?></td>
          <td>
            <details>
              <summary class="fs-xs" style="cursor:pointer;color:var(--color-primary)">نمایش</summary>
              <div class="fs-xs" style="margin-top:6px;line-height:1.9">
                <div>سرویس‌های فعال:
                  <?php $providers = (array) ($f['providers'] ?? []); ?>
                  <?= $providers ? h(implode(', ', array_map('strval', $providers))) : '—' ?>
                </div>
                <div>واسط (Proxy): <?= !empty($f['proxy']) ? 'فعال' : 'غیرفعال' ?></div>
                <div>دلیل داخلی: <code dir="ltr"><?= h((string) ($f['reason'] ?? '')) ?></code></div>
                <?php $attempts = (array) ($f['attempts'] ?? []); ?>
                <?php if ($attempts): ?>
                <table class="admin-table" style="margin-top:6px;background:transparent">
                  <thead>
                    <tr><th>سرویس</th><th>تلاش</th><th>کد HTTP</th><th>وضعیت</th></tr>
                  </thead>
                  <tbody>
                  <?php foreach ($attempts as $a): ?>
                    <tr>
                      <td class="fs-xs"><?= h((string) ($a['provider'] ?? '')) ?></td>
                      <td class="fs-xs"><?= h((string) ($a['attempt'] ?? '')) ?></td>
                      <td class="fs-xs" dir="ltr"><?= h((string) ($a['http_code'] ?? '')) ?></td>
                      <td class="fs-xs"><?= $attemptLabel((array) $a) ?></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
                <?php else: ?>
                <div style="color:var(--text-muted)">تلاشی ثبت نشده است.</div>
                <?php endif; ?>
              </div>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
<?php
$content = ob_get_clean();
render_admin_head('خطاهای هوش مصنوعی');
render_admin_shell($admin, 'ai_errors', $content);
render_admin_footer();
