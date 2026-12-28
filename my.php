<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

$user = require_auth();
$uid = (int)$user['id'];
$devices = [];
if (device_enabled()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['forget_device'])) {
        csrf_verify_or_fail();
        rate_limit_ip_or_fail('forget_device', 20, 900);
        $family = (string)$_POST['forget_device'];
        $current = $_SESSION['device_family'] ?? '';
        if (defined('DEVICE_READ_UID') && $family !== $current) {
            header('Location: '.APP_URL.'/auth/login?reauth=1&redirect=%2Fmy', true, 303);
            exit;
        }
        if ($family === 'all') {
            DB::query('UPDATE remembered_devices SET revoked_at=UNIX_TIMESTAMP()
                       WHERE user_id=? AND revoked_at IS NULL', [$uid]);
        } elseif (preg_match('/^[a-f0-9]{32}$/D', $family)) {
            device_revoke($family,$uid);
        }
        if ($current !== '' && ($family === $current || $family === 'all')) {
            logout_user();
            header('Location: '.APP_URL.'/',true,303);
            exit;
        }
        header('Location: '.APP_URL.'/my',true,303);
        exit;
    }
    $devices = DB::fetchAll('SELECT family,issued_at FROM remembered_devices WHERE user_id=?
        AND revoked_at IS NULL AND idle_end>UNIX_TIMESTAMP() AND absolute_end>UNIX_TIMESTAMP()
        ORDER BY issued_at DESC LIMIT 5',[$uid]);
}
$isStore      = is_store_seller($user);
$providerType = user_provider_type($user);
$nav          = panel_nav_items($user);

render_head('حساب من', '', ['robots' => 'noindex, nofollow']);
render_panel_styles();
render_navbar($user);

// یک ردیف منو (آیکون سمت راست، شورون سمت چپ — مثل دیوار)
$renderRow = function (string $href, string $label, string $icon, string $sub = '', int $badge = 0): void {
    echo '<a class="my-row" href="' . h($href) . '">';
    echo '<span class="my-row__icon"><i class="bi ' . h($icon) . '"></i></span>';
    echo '<span class="my-row__body">';
    echo '<span class="my-row__title">' . h($label) . '</span>';
    if ($sub !== '') {
        echo '<span class="my-row__sub">' . h($sub) . '</span>';
    }
    echo '</span>';
    if ($badge > 0) {
        echo '<span class="my-row__badge">' . fmt_num($badge) . '</span>';
    }
    echo '<i class="bi bi-chevron-left my-row__chev"></i>';
    echo '</a>';
};

// رندر ردیف‌های یک یا چند آیتم منوی پنل (کلیدهای ناموجود نادیده گرفته می‌شوند)
$renderRows = function (array $keys) use ($nav, $renderRow): void {
    foreach ($keys as $key) {
        if (!isset($nav[$key])) {
            continue;
        }
        [$href, $label, $icon, $badge] = $nav[$key];
        $renderRow($href, $label, $icon, '', (int)$badge);
    }
};

// رندر یک گروه (کارت) از آیتم‌ها — گروه خالی نمایش داده نمی‌شود
$renderGroup = function (array $keys) use ($renderRows): void {
    ob_start();
    $renderRows($keys);
    $rows = ob_get_clean();
    if ($rows !== '') {
        echo '<div class="my-group">' . $rows . '</div>';
    }
};

$phone = (string)($user['phone'] ?? '');
?>

<div class="my-page">
  <h1 class="my-title">حساب من</h1>

  <div class="my-tabs" role="tablist">
    <button type="button" class="my-tab is-active" role="tab" aria-selected="true" data-my-tab="personal">حساب شخصی</button>
    <?php if ($isStore): ?>
    <button type="button" class="my-tab" role="tab" aria-selected="false" data-my-tab="store">فروشگاه</button>
    <?php endif; ?>
  </div>

  <!-- ========== تب حساب شخصی ========== -->
  <div class="my-panel is-active" data-my-panel="personal">

    <div class="my-group">
      <a class="my-row" href="<?= APP_URL ?>/profile">
        <span class="my-row__icon"><i class="bi bi-person"></i></span>
        <span class="my-row__body">
          <span class="my-row__title"><?= h($user['name']) ?></span>
          <?php if ($phone !== ''): ?>
          <span class="my-row__sub"><?= h(persian_digits($phone)) ?></span>
          <?php endif; ?>
        </span>
        <i class="bi bi-chevron-left my-row__chev"></i>
      </a>
      <?php $renderRows(['settings']); ?>
    </div>

    <?php $renderGroup(['wallet', 'my']); ?>

    <?php $renderGroup(['saved', 'trades', 'chat', 'iso']); ?>

    <?php $renderGroup(['promote', 'subscription', 'clubs', 'store_offers']); ?>

    <?php $renderGroup(['support']); ?>

  </div>

  <?php if ($isStore): ?>
  <!-- ========== تب فروشگاه ========== -->
  <div class="my-panel" data-my-panel="store">
    <div class="my-group">
      <?php
      foreach (store_panel_tabs($providerType) as $tab) {
          $href = $tab['id'] === 'dashboard'
              ? APP_URL . '/store'
              : APP_URL . '/store?tab=' . $tab['id'];
          $renderRow($href, $tab['label'], $tab['icon'], '', (int)($tab['badge'] ?? 0));
      }
      ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="my-group">
    <?php
    $renderRow(APP_URL . '/fraud-prevention', 'مقابله با مزاحمت و کالا‌برداری', 'bi-shield-exclamation');
    $renderRow(APP_URL . '/about', 'دربارهٔ سواَپین', 'bi-info-circle');
    $renderRow(APP_URL . '/blog/', 'مرکز اخبار و شفافیت', 'bi-newspaper');
    $renderRow(APP_URL . '/app', 'دریافت برنامه', 'bi-download');
    ?>
  </div>

  <?php if ($devices): ?>
    <details class="my-group">
      <summary class="my-row">دستگاه‌های به خاطر سپرده‌شده</summary>
      <form method="post" action="<?= APP_URL ?>/my">
        <?= csrf_field() ?>
        <?php foreach ($devices as $device): ?>
          <?php $here = $device['family'] === ($_SESSION['device_family'] ?? ''); ?>
          <div class="my-row">
            <span class="my-row__body"><?= $here ? 'این دستگاه' : 'ورود در' ?>
              <bdi><?= h(persian_digits(date('Y/m/d H:i', (int)$device['issued_at']))) ?></bdi>
            </span>
            <?php if (!$here && !defined('DEVICE_READ_UID')): ?>
              <button type="submit" class="btn btn-outline" name="forget_device" value="<?= h($device['family']) ?>">لغو دسترسی</button>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        <?php if (defined('DEVICE_READ_UID')): ?>
          <a class="my-row" href="<?= APP_URL ?>/auth/login?reauth=1&amp;redirect=%2Fmy">ورود دوباره برای مدیریت دستگاه‌ها</a>
        <?php else: ?>
          <button type="submit" class="my-row my-row--danger" name="forget_device" value="all"
                  onclick="return confirm('دسترسی همه دستگاه‌های به خاطر سپرده‌شده لغو شود؟')">لغو دسترسی همه دستگاه‌های ذخیره‌شده</button>
        <?php endif; ?>
      </form>
    </details>
  <?php endif; ?>
  <form method="POST" action="<?= APP_URL ?>/auth/logout" class="my-logout">
    <?= csrf_field() ?>
    <button type="submit" class="my-row my-row--danger">
      <span class="my-row__icon"><i class="bi bi-box-arrow-right"></i></span>
      <span class="my-row__body"><span class="my-row__title">خروج</span></span>
      <i class="bi bi-chevron-left my-row__chev"></i>
    </button>
  </form>
</div>

<script>
(function () {
  var tabs = document.querySelectorAll('.my-tab');
  if (!tabs.length) return;

  function activate(name) {
    tabs.forEach(function (btn) {
      var on = btn.dataset.myTab === name;
      btn.classList.toggle('is-active', on);
      btn.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    document.querySelectorAll('[data-my-panel]').forEach(function (panel) {
      panel.classList.toggle('is-active', panel.dataset.myPanel === name);
    });
  }

  tabs.forEach(function (btn) {
    btn.addEventListener('click', function () { activate(btn.dataset.myTab); });
  });

  if (window.location.hash === '#store') activate('store');
})();
</script>

<?php render_footer(); ?>
