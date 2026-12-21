<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/admin.php';
require_once __DIR__ . '/../includes/admin_layout.php';

$admin = require_admin();
if (!admin_has_permission('notify_admin', $admin)) {
    http_response_code(403);
    include __DIR__ . '/forbidden.php';
    exit;
}

$events    = notify_admin_events();
$redirect  = APP_URL . '/admin/notify.php';
$smsReady  = sms_is_enabled();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    $action = $_POST['action'] ?? 'save';

    if ($action === 'test') {
        $settings   = notify_admin_settings();
        $recipients = array_values(array_filter(array_map('trim', (array) ($settings['recipients'] ?? [])), static fn($v) => $v !== ''));
        if (!$recipients) {
            admin_set_flash('ابتدا شماره‌ای برای دریافت اطلاع‌رسانی ثبت کنید.', 'error');
        } elseif (!function_exists('send_simple_sms')) {
            admin_set_flash('سرویس پیامک در دسترس نیست.', 'error');
        } else {
            $ok = send_simple_sms($recipients, 'سواپین: پیامک آزمایشی اطلاع‌رسانی مدیران.');
            admin_set_flash(
                $ok ? 'پیامک آزمایشی ارسال شد.' : 'ارسال پیامک آزمایشی ناموفق بود: ' . last_sms_error(),
                $ok ? 'success' : 'error'
            );
        }
        header('Location: ' . $redirect);
        exit;
    }

    $rawNumbers = (string) ($_POST['recipients'] ?? '');
    $recipients = [];
    foreach (preg_split('/[\r\n,]+/', $rawNumbers) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '') {
            $recipients[] = $line;
        }
    }
    $recipients = array_values(array_unique($recipients));

    $newEvents = [];
    foreach ($events as $key => $def) {
        $template = trim((string) ($_POST['events'][$key]['template'] ?? ''));
        $newEvents[$key] = [
            'enabled'  => !empty($_POST['events'][$key]['enabled']),
            'template' => $template !== '' ? mb_substr($template, 0, 500) : $def['template'],
        ];
    }

    $settings = notify_admin_settings();
    $settings['enabled']    = !empty($_POST['enabled']);
    $settings['recipients'] = $recipients;
    $settings['events']     = $newEvents;

    if (notify_admin_settings_save($settings)) {
        admin_set_flash('تنظیمات اطلاع‌رسانی ذخیره شد.');
    } else {
        admin_set_flash('ذخیره تنظیمات ناموفق بود. دسترسی نوشتن پوشه storage را بررسی کنید.', 'error');
    }

    header('Location: ' . $redirect);
    exit;
}

[$flash, $flashType] = admin_flash();
$settings   = notify_admin_settings();
$recipients = implode("\n", (array) ($settings['recipients'] ?? []));

ob_start();
?>
<?= admin_alert_html($flash, $flashType) ?>

<?php if (!$smsReady): ?>
<div class="alert alert-warning mb-5">
  <i class="bi bi-exclamation-triangle"></i>
  سرویس پیامک فعال یا تنظیم نشده است. برای ارسال واقعی، مقادیر <code>sms_secrets.php</code> را بررسی کنید.
</div>
<?php endif; ?>

<div class="admin-header">
  <div>
    <h1>اطلاع‌رسانی</h1>
    <p class="fs-sm" style="color:var(--text-muted);margin:var(--sp-1) 0 0">
      تعیین شماره‌های دریافت‌کننده و متن پیامک برای رویدادهای مهم سایت.
    </p>
  </div>
</div>

<form method="POST">
  <?= csrf_field() ?>

  <div class="card mb-5">
    <div class="card-header"><strong>گیرندگان پیامک</strong></div>
    <div class="card-body">
      <div class="form-group" style="margin-bottom:var(--sp-3)">
        <label class="form-label">شماره‌های دریافت‌کننده</label>
        <textarea name="recipients" class="form-control" rows="4" dir="ltr"
                  placeholder="09120000000&#10;09121111111"><?= h($recipients) ?></textarea>
        <div class="fs-xs" style="color:var(--text-muted);margin-top:var(--sp-1)">
          هر شماره در یک خط. پیامک رویدادهای فعال برای همه این شماره‌ها ارسال می‌شود.
        </div>
      </div>
      <label class="admin-toggle">
        <input type="checkbox" name="enabled" value="1" <?= !empty($settings['enabled']) ? 'checked' : '' ?>>
        <span>
          <strong>اطلاع‌رسانی فعال باشد</strong>
          <small class="fs-xs" style="color:var(--text-muted)">با غیرفعال بودن، هیچ پیامکی ارسال نمی‌شود.</small>
        </span>
      </label>
    </div>
  </div>

  <div class="card mb-5">
    <div class="card-header"><strong>رویدادها</strong></div>
    <div class="card-body" style="display:grid;gap:var(--sp-4)">
      <?php foreach ($events as $key => $def): ?>
        <?php $ev = $settings['events'][$key] ?? ['enabled' => false, 'template' => $def['template']]; ?>
        <div style="border:1px solid var(--border);border-radius:var(--radius-md);padding:var(--sp-4)">
          <label class="admin-toggle" style="margin-bottom:var(--sp-3)">
            <input type="checkbox" name="events[<?= h($key) ?>][enabled]" value="1" <?= !empty($ev['enabled']) ? 'checked' : '' ?>>
            <span><strong><?= h($def['label']) ?></strong></span>
          </label>
          <label class="form-label fs-sm">متن پیامک</label>
          <textarea name="events[<?= h($key) ?>][template]" class="form-control" rows="2"
                    maxlength="500"><?= h((string) ($ev['template'] ?? $def['template'])) ?></textarea>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div style="display:flex;gap:var(--sp-3);flex-wrap:wrap">
    <button type="submit" name="action" value="save" class="btn btn-primary btn-lg"><i class="bi bi-check2"></i> ذخیره تنظیمات</button>
    <button type="submit" name="action" value="test" class="btn btn-outline btn-lg"
            onclick="return confirm('پیامک آزمایشی برای شماره‌های ذخیره‌شده ارسال شود؟');">
      <i class="bi bi-send"></i> ارسال پیامک آزمایشی
    </button>
  </div>
</form>
<?php
$content = ob_get_clean();
render_admin_head('اطلاع‌رسانی');
render_admin_shell($admin, 'notify_admin', $content);
render_admin_footer();
