<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/admin_layout.php';

$admin = require_admin();
admin_require_permission('trades');

$id     = (int)($_GET['id'] ?? 0);
$filter = clean($_GET['filter'] ?? 'all');

[$flash, $flashType] = admin_flash();

$statusLabels = [
    'in_progress'      => 'در جریان',
    'user_a_confirmed' => 'تأیید طرف اول',
    'user_b_confirmed' => 'تأیید طرف دوم',
    'completed'        => 'انجام‌شده',
    'disputed'         => 'اختلاف',
    'cancelled'        => 'لغو شده',
];

$statusBadge = [
    'completed'        => 'success',
    'in_progress'      => 'info',
    'user_a_confirmed' => 'warning',
    'user_b_confirmed' => 'warning',
    'disputed'         => 'danger',
    'cancelled'        => 'primary',
];

if (!function_exists('admin_trade_step_status')) {
    /** وضعیت هر مرحله از جریان معامله برای نمایش در پنل ادمین. */
    function admin_trade_step_status(int $step, array $t, ?array $c): string {
        $feePaid        = function_exists('trade_fees_fully_paid') ? trade_fees_fully_paid($t) : false;
        $diffPaid       = !empty($t['diff_paid']);
        $contractSigned = $c && !empty($c['user_a_signed']) && !empty($c['user_b_signed']);
        $shippingReady  = function_exists('trade_shipping_fully_scheduled') ? trade_shipping_fully_scheduled($t) : false;
        $delivered      = !empty($t['user_a_delivered']) && !empty($t['user_b_delivered']);
        $received       = !empty($t['user_a_received']) && !empty($t['user_b_received']);
        $prepareDone    = $feePaid && $contractSigned;
        $shippingDone   = $shippingReady && $delivered;

        if ($step <= 2) return 'done';
        if ($step === 3) return $prepareDone ? 'done' : 'current';
        if ($step === 4) return $diffPaid ? 'done' : ($prepareDone ? 'current' : 'locked');
        if ($step === 5) return $shippingDone ? 'done' : (($prepareDone && $diffPaid) ? 'current' : 'locked');
        if ($step === 6) return $received ? 'done' : ($shippingDone ? 'current' : 'locked');
        return 'locked';
    }
}

$stepTitles = [1 => 'ارسال پیشنهاد', 2 => 'پذیرش پیشنهاد', 3 => 'کارمزد و قرارداد', 4 => 'مابه‌التفاوت', 5 => 'ارسال و تحویل', 6 => 'تأیید دریافت'];

$stepBadgeClass = ['done' => 'badge-success', 'current' => 'badge-warning', 'locked' => 'badge-primary'];
$stepLabel      = ['done' => 'انجام‌شده', 'current' => 'در جریان', 'locked' => 'قفل'];

// ── جزئیات یک معامله ─────────────────────────────────────────────────────────
$trade = null;
$contract = null;
$imagesBy = [];
if ($id && db_has_table('trades')) {
    $trade = DB::fetch(
        'SELECT t.*,
                ua.name AS a_name, ua.phone AS a_phone, ua.email AS a_email,
                ub.name AS b_name, ub.phone AS b_phone, ub.email AS b_email,
                la.title AS a_title, lb.title AS b_title
         FROM trades t
         JOIN users ua ON ua.id = t.user_a_id
         JOIN users ub ON ub.id = t.user_b_id
         LEFT JOIN listings la ON la.id = t.listing_a_id
         LEFT JOIN listings lb ON lb.id = t.listing_b_id
         WHERE t.id = ?',
        [$id]
    );
    if ($trade) {
        if (db_has_table('trade_contracts')) {
            $contract = DB::fetch('SELECT * FROM trade_contracts WHERE trade_id = ? LIMIT 1', [$id]);
        }
        foreach ([$trade['listing_a_id'], $trade['listing_b_id']] as $lid) {
            $lid = (int)$lid;
            if ($lid <= 0) continue;
            $imagesBy[$lid] = DB::fetchAll(
                'SELECT * FROM listing_images WHERE listing_id = ? ORDER BY is_primary DESC, sort_order ASC',
                [$lid]
            );
        }
    }
}

// ── فهرست معاملات ────────────────────────────────────────────────────────────
$where  = '';
$params = [];
if (isset($statusLabels[$filter])) {
    $where  = 'WHERE t.status = ?';
    $params = [$filter];
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;

$total = 0;
$list  = [];
if (db_has_table('trades')) {
    $total = (int)(DB::fetch("SELECT COUNT(*) AS c FROM trades t {$where}", $params)['c'] ?? 0);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $list = DB::fetchAll(
        "SELECT t.*, ua.name AS a_name, ub.name AS b_name,
                la.title AS a_title, lb.title AS b_title
         FROM trades t
         JOIN users ua ON ua.id = t.user_a_id
         JOIN users ub ON ub.id = t.user_b_id
         LEFT JOIN listings la ON la.id = t.listing_a_id
         LEFT JOIN listings lb ON lb.id = t.listing_b_id
         {$where}
         ORDER BY t.id DESC LIMIT {$perPage} OFFSET {$offset}",
        $params
    );
}

ob_start();
?>
<?= admin_alert_html($flash, $flashType) ?>

<div class="admin-header">
  <div>
    <h1>معاملات</h1>
    <p class="fs-sm" style="color:var(--text-muted);margin:var(--sp-1) 0 0">بررسی معاوضه‌های دو‌طرفه بین کاربران — مجموع این فهرست: <?= number_format($total) ?></p>
  </div>
  <div class="admin-actions">
    <a href="?filter=all" class="btn btn-sm <?= $filter === 'all' ? 'btn-primary' : 'btn-outline' ?>">همه</a>
    <a href="?filter=in_progress" class="btn btn-sm <?= $filter === 'in_progress' ? 'btn-primary' : 'btn-outline' ?>">در جریان</a>
    <a href="?filter=completed" class="btn btn-sm <?= $filter === 'completed' ? 'btn-primary' : 'btn-outline' ?>">انجام‌شده</a>
    <a href="?filter=disputed" class="btn btn-sm <?= $filter === 'disputed' ? 'btn-primary' : 'btn-outline' ?>">اختلاف</a>
    <a href="?filter=cancelled" class="btn btn-sm <?= $filter === 'cancelled' ? 'btn-primary' : 'btn-outline' ?>">لغو شده</a>
  </div>
</div>

<?php if ($id && !$trade): ?>
<div class="alert alert-danger">معامله یافت نشد.</div>
<?php elseif ($trade): ?>
<div class="admin-detail-grid mb-6">
  <div class="card">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
      <h3 style="margin:0;font-size:1rem">معامله #<?= (int)$trade['id'] ?></h3>
      <span class="badge badge-<?= $statusBadge[$trade['status']] ?? 'primary' ?>"><?= h($statusLabels[$trade['status']] ?? $trade['status']) ?></span>
    </div>
    <div class="card-body">
      <div style="display:grid;gap:var(--sp-2)" class="fs-sm">
        <div><strong>تاریخ ایجاد:</strong> <?= persian_date($trade['created_at']) ?></div>
        <?php if (!empty($trade['completed_at'])): ?>
        <div><strong>تاریخ تکمیل:</strong> <?= persian_date($trade['completed_at']) ?></div>
        <?php endif; ?>
        <div><strong>مابه‌التفاوت:</strong> <?= (int)$trade['credit_diff'] > 0 ? 'طرف اول به دوم: ' . fmt_credit((float)$trade['credit_diff']) : ((int)$trade['credit_diff'] < 0 ? 'طرف دوم به اول: ' . fmt_credit((float)abs((int)$trade['credit_diff'])) : 'بدون مابه‌التفاوت') ?></div>
        <?php if (db_has_column('trades', 'escrow_status')): ?>
        <div><strong>وضعیت امانت:</strong> <?= h((string)($trade['escrow_status'] ?? '—')) ?><?php if (!empty($trade['escrow_amount'])): ?> — <?= fmt_credit((float)$trade['escrow_amount']) ?><?php endif; ?></div>
        <?php endif; ?>
      </div>

      <hr style="border-color:var(--border);margin:var(--sp-4) 0">
      <div class="fs-sm" style="display:grid;gap:var(--sp-2)">
        <div><strong>مرحله‌ها:</strong></div>
        <div style="display:flex;flex-wrap:wrap;gap:6px">
          <?php for ($s = 1; $s <= 6; $s++): $st = admin_trade_step_status($s, $trade, $contract); ?>
            <span class="badge <?= $stepBadgeClass[$st] ?>" title="<?= h($stepLabel[$st]) ?>"><?= $s ?>. <?= h($stepTitles[$s]) ?></span>
          <?php endfor; ?>
        </div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h3 style="margin:0;font-size:1rem"><i class="bi bi-people"></i> طرفین معامله</h3></div>
    <div class="card-body">
      <div class="fs-sm" style="display:grid;gap:var(--sp-2)">
        <div><strong>طرف اول (A):</strong> <?= h($trade['a_name']) ?></div>
        <div><strong>موبایل:</strong> <span dir="ltr"><?= h($trade['a_phone']) ?></span></div>
        <?php if (!empty($trade['a_email'])): ?><div><strong>ایمیل:</strong> <span dir="ltr"><?= h($trade['a_email']) ?></span></div><?php endif; ?>
        <div><a class="btn btn-sm btn-outline" href="<?= APP_URL ?>/admin/users.php?q=<?= urlencode((string)$trade['a_phone']) ?>">پروفایل کاربر</a></div>
        <hr style="border-color:var(--border);margin:var(--sp-2) 0">
        <div><strong>طرف دوم (B):</strong> <?= h($trade['b_name']) ?></div>
        <div><strong>موبایل:</strong> <span dir="ltr"><?= h($trade['b_phone']) ?></span></div>
        <?php if (!empty($trade['b_email'])): ?><div><strong>ایمیل:</strong> <span dir="ltr"><?= h($trade['b_email']) ?></span></div><?php endif; ?>
        <div><a class="btn btn-sm btn-outline" href="<?= APP_URL ?>/admin/users.php?q=<?= urlencode((string)$trade['b_phone']) ?>">پروفایل کاربر</a></div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h3 style="margin:0;font-size:1rem"><i class="bi bi-box-seam"></i> کالاها</h3></div>
    <div class="card-body">
      <?php foreach ([
          ['id' => (int)$trade['listing_a_id'], 'title' => $trade['a_title'], 'who' => 'طرف اول'],
          ['id' => (int)$trade['listing_b_id'], 'title' => $trade['b_title'], 'who' => 'طرف دوم'],
      ] as $side): ?>
        <div style="margin-bottom:var(--sp-4)">
          <div class="fs-sm"><strong><?= h($side['who']) ?>:</strong>
            <?php if ($side['id']): ?>
              <a href="<?= APP_URL ?>/admin/listings.php?id=<?= $side['id'] ?>"><?= h((string)($side['title'] ?: '—')) ?> (#<?= $side['id'] ?>)</a>
            <?php else: ?>
              —
            <?php endif; ?>
          </div>
          <?php if ($side['id'] && !empty($imagesBy[$side['id']])): ?>
          <div style="display:flex;gap:var(--sp-2);flex-wrap:wrap;margin-top:var(--sp-2)">
            <?php foreach ($imagesBy[$side['id']] as $img): ?>
              <a href="<?= UPLOAD_URL . h($img['filename']) ?>" target="_blank">
                <img src="<?= UPLOAD_URL . h($img['filename']) ?>" alt="" style="width:90px;height:70px;object-fit:cover;border-radius:var(--radius-md);border:1px solid var(--border)">
              </a>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h3 style="margin:0;font-size:1rem"><i class="bi bi-cash-coin"></i> کارمزد، ارسال و تحویل</h3></div>
    <div class="card-body">
      <div class="fs-sm" style="display:grid;gap:var(--sp-2)">
        <?php if (db_has_column('trades', 'user_a_fee_paid')): ?>
        <div><strong>کارمزد طرف اول:</strong> <?= !empty($trade['user_a_fee_paid']) ? 'پرداخت‌شده' : 'پرداخت‌نشده' ?></div>
        <div><strong>کارمزد طرف دوم:</strong> <?= !empty($trade['user_b_fee_paid']) ? 'پرداخت‌شده' : 'پرداخت‌نشده' ?></div>
        <?php endif; ?>
        <div><strong>قرارداد:</strong> <?= ($contract && !empty($contract['user_a_signed']) && !empty($contract['user_b_signed'])) ? 'امضاشده توسط هر دو طرف' : 'ناتمام' ?></div>
        <?php if (db_has_column('trades', 'diff_paid')): ?>
        <div><strong>مابه‌التفاوت:</strong> <?= !empty($trade['diff_paid']) ? 'پرداخت‌شده' : 'پرداخت‌نشده' ?></div>
        <?php endif; ?>
        <hr style="border-color:var(--border);margin:var(--sp-2) 0">
        <div><strong>ارسال طرف اول:</strong>
          <?= !empty($trade['user_a_shipping_date']) ? h(persian_date($trade['user_a_shipping_date'])) . ' ' . h(substr((string)($trade['user_a_shipping_time'] ?? ''), 0, 5)) : '—' ?>
        </div>
        <?php if (!empty($trade['tracking_code_a'])): ?>
        <div><strong>رهگیری طرف اول:</strong> <span dir="ltr" style="user-select:all"><?= h((string)$trade['tracking_code_a']) ?></span></div>
        <?php endif; ?>
        <div><strong>ارسال طرف دوم:</strong>
          <?= !empty($trade['user_b_shipping_date']) ? h(persian_date($trade['user_b_shipping_date'])) . ' ' . h(substr((string)($trade['user_b_shipping_time'] ?? ''), 0, 5)) : '—' ?>
        </div>
        <?php if (!empty($trade['tracking_code_b'])): ?>
        <div><strong>رهگیری طرف دوم:</strong> <span dir="ltr" style="user-select:all"><?= h((string)$trade['tracking_code_b']) ?></span></div>
        <?php endif; ?>
        <hr style="border-color:var(--border);margin:var(--sp-2) 0">
        <div><strong>تحویل:</strong> <?= !empty($trade['user_a_delivered']) ? 'طرف اول ✓' : 'طرف اول ✗' ?> — <?= !empty($trade['user_b_delivered']) ? 'طرف دوم ✓' : 'طرف دوم ✗' ?></div>
        <div><strong>تأیید دریافت:</strong> <?= !empty($trade['user_a_received']) ? 'طرف اول ✓' : 'طرف اول ✗' ?> — <?= !empty($trade['user_b_received']) ? 'طرف دوم ✓' : 'طرف دوم ✗' ?></div>
      </div>
    </div>
  </div>
</div>

<a href="?filter=<?= h($filter) ?>" class="btn btn-outline mb-6"><i class="bi bi-arrow-right"></i> بازگشت به فهرست</a>
<?php endif; ?>

<div class="card">
  <table class="admin-table">
    <thead>
      <tr>
        <th>#</th>
        <th>طرف اول</th>
        <th>طرف دوم</th>
        <th>کالاها</th>
        <th>مابه‌التفاوت</th>
        <th>وضعیت</th>
        <th>تاریخ</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($list)): ?>
      <tr><td colspan="8" style="text-align:center;color:var(--text-muted);padding:var(--sp-6)">موردی یافت نشد</td></tr>
      <?php else: foreach ($list as $t): ?>
      <tr>
        <td><?= (int)$t['id'] ?></td>
        <td><?= h($t['a_name']) ?></td>
        <td><?= h($t['b_name']) ?></td>
        <td class="fs-xs">
          <?= h(mb_strimwidth((string)($t['a_title'] ?? '—'), 0, 28, '…')) ?>
          <i class="bi bi-arrow-left-right"></i>
          <?= h(mb_strimwidth((string)($t['b_title'] ?? '—'), 0, 28, '…')) ?>
        </td>
        <td class="fs-xs"><?= (int)$t['credit_diff'] !== 0 ? fmt_credit((float)abs((int)$t['credit_diff'])) : '—' ?></td>
        <td><span class="badge badge-<?= $statusBadge[$t['status']] ?? 'primary' ?>"><?= h($statusLabels[$t['status']] ?? $t['status']) ?></span></td>
        <td class="fs-xs"><?= persian_date($t['created_at']) ?></td>
        <td style="text-align:left"><a href="?id=<?= (int)$t['id'] ?>" class="btn btn-sm btn-outline">بررسی</a></td>
      </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>

<?php if (isset($totalPages) && $totalPages > 1): ?>
<nav class="admin-actions" style="justify-content:center;flex-wrap:wrap;gap:6px;margin-top:var(--sp-4)" aria-label="صفحه‌بندی">
  <?php for ($p = 1; $p <= $totalPages; $p++): ?>
  <a href="?filter=<?= h($filter) ?>&page=<?= $p ?>" class="btn btn-sm <?= $p === $page ? 'btn-primary' : 'btn-outline' ?>"><?= $p ?></a>
  <?php endfor; ?>
</nav>
<?php endif; ?>

<?php
$content = ob_get_clean();
render_admin_head('معاملات');
render_admin_shell($admin, 'trades', $content);
render_admin_footer();
