<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/dashboard_layout.php';
require_once __DIR__ . '/includes/sep_payment.php';

$user = require_auth();
require_complete_profile($user);
$uid  = $user['id'];

$action  = clean($_GET['action'] ?? '');
$success = '';
$error   = '';

// Handle deposit (SEP Payment or mock IPG for dev)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['deposit_amount'])) {
    csrf_verify_or_fail();
    $paymentType = clean($_POST['payment_type'] ?? 'sep');

    $amount = (int)($_POST['deposit_amount'] ?? 0);
    $discountCode = discount_code_normalize((string)($_POST['discount_code'] ?? ''));
    $discountResult = null;
    if ($discountCode !== '') {
        $discountResult = discount_code_validate($discountCode, $amount);
    }

    if ($amount < 1000 || $amount > 100000000) {
        $error = 'مبلغ واریز باید بین ۱٬۰۰۰ تا ۱۰۰٬۰۰۰٬۰۰۰ ' . CREDIT_UNIT . ' باشد.';
    } elseif ($discountResult !== null && !$discountResult['ok']) {
        $error = $discountResult['error'];
    } elseif ($paymentType === 'demo' && WALLET_DEMO_DEPOSIT) {
        // Demo mode
        credit_transact($uid, 'deposit', $amount, 'واریز دستی (درگاه آزمایشی)', ['ref_type' => 'external']);
        $user = DB::fetch('SELECT * FROM users WHERE id = ?', [$uid]);
        $success = 'با موفقیت ' . fmt_credit($amount) . ' به کیف پول شما اضافه شد!';
    } else {
        // SEP payment
        $discount  = (int)($discountResult['discount'] ?? 0);
        $payAmount = $amount - $discount;
        try {
            if ($payAmount <= 0) {
                // Fully covered by the discount code — no gateway needed
                credit_transact($uid, 'deposit', $amount, 'شارژ کیف پول (کد تخفیف: ' . $discountCode . ')', ['ref_type' => 'external']);
                if ($discountResult) {
                    discount_code_mark_used((int)$discountResult['row']['id']);
                }
                $user = DB::fetch('SELECT * FROM users WHERE id = ?', [$uid]);
                $success = 'با موفقیت ' . fmt_credit($amount) . ' به کیف پول شما اضافه شد!';
            } elseif ($payAmount < 1000) {
                $error = 'مبلغ نهایی پس از تخفیف باید حداقل ۱٬۰۰۰ ' . CREDIT_UNIT . ' باشد.';
            } else {
                $resNum = SEPPayment::generateResNum();
                $meta = ($discount > 0 && $discountResult)
                    ? json_encode(discount_meta_from_result($discountResult, $amount), JSON_UNESCAPED_UNICODE)
                    : null;
                DB::insert('payments', [
                    'user_id' => $uid,
                    'type' => 'wallet_topup',
                    'amount' => $payAmount,
                    'res_num' => $resNum,
                    'status' => 'pending',
                    'meta' => $meta,
                ]);

                $redirectUrl = APP_URL . '/payment_callback';
                $tokenResult = SEPPayment::getToken($payAmount, $resNum, $redirectUrl, $user['phone'] ?? null);

                if ($tokenResult && isset($tokenResult['token'])) {
                    echo SEPPayment::getPaymentForm($tokenResult['token']);
                    exit;
                } else {
                    $error = 'خطا در اتصال به درگاه پرداخت';
                }
            }
        } catch (Throwable $e) {
            $error = 'خطایی در فرآیند پرداخت: ' . $e->getMessage();
        }
    }
}

// Pagination
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 8;
$total   = (int)(DB::fetch('SELECT COUNT(*) AS c FROM wallet_transactions WHERE user_id = ?', [$uid])['c'] ?? 0);
$pag     = paginate($total, $perPage, $page);

$transactions = DB::fetchAll(
    'SELECT * FROM wallet_transactions WHERE user_id = ? ORDER BY created_at DESC LIMIT ? OFFSET ?',
    [$uid, $perPage, $pag['offset']]
);

// Stats
$totalEarned = (float)(DB::fetch(
    'SELECT COALESCE(SUM(amount),0) AS s FROM wallet_transactions WHERE user_id = ? AND amount > 0', [$uid]
)['s'] ?? 0);
$totalSpent  = abs((float)(DB::fetch(
    'SELECT COALESCE(SUM(amount),0) AS s FROM wallet_transactions WHERE user_id = ? AND amount < 0', [$uid]
)['s'] ?? 0));

render_head('کیف پول من');
render_panel_styles();
render_navbar($user);
render_user_panel_open($user, 'wallet');
?>

  <div class="dash-panel">
    <?php render_panel_page_header('کیف پول', 'مدیریت موجودی و تراکنش‌ها'); ?>
    <div class="dash-page-head__actions" style="justify-content:flex-end;margin-bottom:24px">
      <a href="<?= APP_URL ?>/dashboard" class="btn btn-outline btn-sm">
        <i class="bi bi-arrow-right"></i> بازگشت
      </a>
    </div>

    <?php if ($success): ?>
    <div class="alert alert-success mb-5"><i class="bi bi-check-circle"></i> <?= h($success) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="alert alert-danger mb-5"><i class="bi bi-exclamation-circle"></i> <?= h($error) ?></div>
    <?php endif; ?>

    <!-- Balance Cards Row -->
    <div class="wallet-balance-grid" style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:var(--sp-4);margin-bottom:var(--sp-8)">

      <!-- Main Wallet Card -->
      <div class="wallet-card">
        <div class="wallet-card__label"><i class="bi bi-wallet2"></i> موجودی کل</div>
        <div class="wallet-card__balance"><?= persian_digits(number_format($user['credit_balance'], 0)) ?></div>
      </div>

      <div class="card">
        <div class="card-body" style="text-align:center;padding:var(--sp-5)">
          <i class="bi bi-arrow-down-circle" style="font-size:1.5rem;color:var(--success);margin-bottom:var(--sp-2);display:block"></i>
          <div style="font-size:1.25rem;font-weight:800;color:var(--success-ink)"><?= persian_digits(number_format($totalEarned, 0)) ?></div>
          <div class="fs-sm" style="color:var(--text-muted)">کل دریافتی</div>
        </div>
      </div>

      <div class="card">
        <div class="card-body" style="text-align:center;padding:var(--sp-5)">
          <i class="bi bi-arrow-up-circle" style="font-size:1.5rem;color:var(--danger);margin-bottom:var(--sp-2);display:block"></i>
          <div style="font-size:1.25rem;font-weight:800;color:var(--danger)"><?= persian_digits(number_format($totalSpent, 0)) ?></div>
          <div class="fs-sm" style="color:var(--text-muted)">کل خرج‌شده</div>
        </div>
      </div>

    </div>

    <div class="wallet-layout" style="display:grid;grid-template-columns:1fr 340px;gap:var(--sp-6);align-items:start">

      <!-- ── Transaction History ────────────────────────────────── -->
      <div class="wallet-layout__main">
        <div class="card">
          <div class="card-header">
            <h3 style="margin:0;font-size:1.0625rem">تاریخچه تراکنش‌ها</h3>
          </div>

          <?php if (empty($transactions)): ?>
          <div class="card-body">
            <div class="empty-state" style="padding:var(--sp-10) var(--sp-4)">
              <i class="bi bi-clock-history" style="font-size:3rem"></i>
              <h3>هنوز تراکنشی نیست</h3>
              <p>پس از شروع معامله، تاریخچه اعتبار شما اینجا نمایش داده می‌شود.</p>
            </div>
          </div>
          <?php else: ?>

          <?php
          foreach ($transactions as $tx):
            [$txIcon, $txLabel, $txColor] = tx_type_label($tx['type']);
            $isPos = (float)$tx['amount'] >= 0;
          ?>
          <div style="display:flex;align-items:flex-start;gap:var(--sp-4);padding:var(--sp-4) var(--sp-5);border-bottom:1px solid var(--border)">
            <div style="width:40px;height:40px;border-radius:50%;background:var(--<?= $txColor ?>-bg);display:flex;align-items:center;justify-content:center;flex-shrink:0">
              <i class="bi bi-<?= $txIcon ?>" style="color:var(--<?= $txColor ?>);font-size:1.1rem"></i>
            </div>
            <div style="flex:1;min-width:0">
              <div style="font-weight:600"><?= $txLabel ?></div>
              <?php if ($tx['note']): ?>
              <div class="fs-sm" style="color:var(--text-secondary)"><?= h($tx['note']) ?></div>
              <?php endif; ?>
              <div class="fs-xs" style="color:var(--text-muted)"><?= persian_datetime($tx['created_at']) ?></div>
              <div style="margin-top:var(--sp-2);display:flex;align-items:baseline;gap:var(--sp-2);flex-wrap:wrap">
                <span style="font-weight:800;font-size:1rem;color:var(--<?= $isPos ? 'success' : 'danger' ?>)">
                  <?= $isPos ? '+' : '' ?><?= fmt_credit((float)$tx['amount']) ?>
                </span>
                <span class="fs-xs" style="color:var(--text-muted)">مانده: <?= fmt_credit((float)$tx['balance_after'], false) ?></span>
              </div>
            </div>
          </div>
          <?php endforeach; ?>

          <!-- Pagination -->
          <?php if ($pag['pages'] > 1): ?>
          <div class="card-footer" style="display:flex;justify-content:space-between;align-items:center;gap:var(--sp-2);flex-wrap:wrap">
            <span style="display:flex;align-items:center;font-size:.875rem;color:var(--text-muted)">
              صفحه <?= $page ?> از <?= $pag['pages'] ?>
            </span>
            <div style="display:flex;gap:var(--sp-2)">
              <?php if ($pag['has_prev']): ?>
              <a href="?page=<?= $page-1 ?>" class="btn btn-outline btn-sm"><i class="bi bi-chevron-right"></i> قبلی</a>
              <?php endif; ?>
              <?php if ($pag['has_next']): ?>
              <a href="?page=<?= $page+1 ?>" class="btn btn-outline btn-sm">نمایش بیشتر <i class="bi bi-chevron-left"></i></a>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; ?>

          <?php endif; ?>
        </div>
      </div>

      <!-- ── Deposit Sidebar ───────────────────────────────────── -->
      <div class="wallet-layout__side">

        <!-- Deposit Card -->
        <div class="card mb-4" id="deposit-form-card">
          <div class="card-header">
            <h3 style="margin:0;font-size:1.0625rem"><i class="bi bi-plus-circle" style="color:var(--primary)"></i> افزودن اعتبار</h3>
          </div>
          <div class="card-body">
            <form method="POST">
            <?= csrf_field() ?>
              <div class="form-group">
                <label class="form-label">مبلغ (<?= CREDIT_UNIT ?>)</label>
                <input type="number" class="form-control" name="deposit_amount" id="deposit-amount-input"
                       placeholder="مثلاً ۵۰٬۰۰۰" min="1000" max="100000000" step="1000" required>
                <div id="deposit-amount-words" class="fs-xs" style="color:var(--text-muted);margin-top:6px;min-height:1em"></div>
              </div>

              <?= render_discount_box('[name=deposit_amount]') ?>

              <div class="form-group">
                <label class="form-label">درگاه پرداخت</label>
                <div class="payment-gateway-select">
                    <input type="radio" id="payment-sep" name="payment_type" value="sep" checked>
                    <label for="payment-sep">
                        <img src="<?= APP_URL ?>/src/img/sep-logo.svg" alt="Saman Bank">
                        <span>بانک سامان</span>
                    </label>
                </div>
            </div>

              <button type="submit" class="btn btn-primary w-100">
                <i class="bi bi-credit-card"></i> ادامه به پرداخت
              </button>
            </form>
          </div>
        </div>


        <!-- How Credits Work -->
        <div class="card" style="display:none;">
          <div class="card-header">
            <h3 style="margin:0;font-size:1rem"><i class="bi bi-question-circle"></i> <?= CREDIT_UNIT ?> چگونه کار می‌کند؟</h3>
          </div>
          <div class="card-body" style="font-size:.875rem">
            <?php
            $howItems = [
              ['stars',        'با ثبت‌نام ' . fmt_num(WELCOME_BONUS) . ' ' . CREDIT_UNIT . ' هدیه خوش‌آمدگویی دریافت می‌کنید'],
              ['arrow-down-circle', 'با معامله آگهی‌هایتان ' . CREDIT_UNIT . ' کسب کنید'],
              ['arrow-up-circle',   'برای افزودن ارزش به پیشنهادها ' . CREDIT_UNIT . ' خرج کنید'],
              ['percent',      persian_digits('2') . '٪ کارمزد پلتفرم روی هر معامله موفق (خودکار کسر می‌شود)'],
              ['shield-check', 'اعتبارها هرگز منقضی نمی‌شوند'],
            ];
            foreach ($howItems as [$icon, $text]):
            ?>
            <div style="display:flex;gap:var(--sp-3);align-items:flex-start;margin-bottom:var(--sp-4)">
              <i class="bi bi-<?= $icon ?>" style="color:var(--primary);margin-top:2px;flex-shrink:0"></i>
              <span style="color:var(--text-secondary)"><?= $text ?></span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>

      </div>
    </div>

  </div>
<?php render_user_panel_close(); ?>

<script>
// Auto-open deposit form if action=deposit
<?php if ($action === 'deposit'): ?>
document.getElementById('deposit-form-card').scrollIntoView({behavior:'smooth',block:'center'});
document.querySelector('[name=deposit_amount]')?.focus();
<?php endif; ?>

// نمایش مبلغ به حروف زیر فیلد
(function () {
  const input = document.getElementById('deposit-amount-input');
  const out   = document.getElementById('deposit-amount-words');
  const unit  = <?= json_encode(CREDIT_UNIT, JSON_UNESCAPED_UNICODE) ?>;
  if (!input || !out) return;

  const yekan  = ['', 'یک', 'دو', 'سه', 'چهار', 'پنج', 'شش', 'هفت', 'هشت', 'نه'];
  const dahgan = ['', '', 'بیست', 'سی', 'چهل', 'پنجاه', 'شصت', 'هفتاد', 'هشتاد', 'نود'];
  const dah    = ['ده', 'یازده', 'دوازده', 'سیزده', 'چهارده', 'پانزده', 'شانزده', 'هفده', 'هجده', 'نوزده'];
  const sadgan = ['', 'صد', 'دویست', 'سیصد', 'چهارصد', 'پانصد', 'ششصد', 'هفتصد', 'هشتصد', 'نهصد'];
  const scales = ['', 'هزار', 'میلیون', 'میلیارد'];

  function threeDigit(n) {
    const parts = [];
    const s = Math.floor(n / 100);
    const r = n % 100;
    if (s > 0) parts.push(sadgan[s]);
    if (r >= 10 && r < 20) {
      parts.push(dah[r - 10]);
    } else {
      const d = Math.floor(r / 10);
      const y = r % 10;
      if (d > 0) parts.push(dahgan[d]);
      if (y > 0) parts.push(yekan[y]);
    }
    return parts.join(' و ');
  }

  function toWords(num) {
    num = Math.floor(Math.abs(parseInt(num, 10)));
    if (!num) return '';
    const groups = [];
    let n = num, idx = 0;
    while (n > 0) {
      const chunk = n % 1000;
      if (chunk > 0) {
        let w = threeDigit(chunk);
        if (idx > 0) w += ' ' + scales[idx];
        groups.unshift(w);
      }
      n = Math.floor(n / 1000);
      idx++;
    }
    return groups.join(' و ');
  }

  function render() {
    const words = toWords(input.value);
    out.textContent = words ? words + ' ' + unit : '';
  }

  input.addEventListener('input', render);
  render();
})();
</script>

<?php render_discount_assets(); ?>
<?php render_panel_scripts(['src/js/discount.js']); ?>
<?php render_footer(); ?>
