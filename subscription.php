<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/dashboard_layout.php';
require_once __DIR__ . '/includes/sep_payment.php';

$user    = require_auth();
require_complete_profile($user);
$success = '';
$error   = '';

$plans = DB::fetchAll('SELECT * FROM subscription_plans ORDER BY price_month ASC');
// foreach ($plans as &$p) {
//     if ($p['slug'] === 'bronze') {
//         $p['price_month'] = 1000;
//     }
// }
// unset($p);
$activeSub = get_active_subscription($user);
$activeCount = (int)(DB::fetch('SELECT COUNT(*) AS c FROM listings WHERE user_id = ? AND status = "active"', [$user['id']])['c'] ?? 0);
$showDiscount = discount_codes_available();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    rate_limit_ip_or_fail('subscription', 10, 3600);
    $plan   = clean($_POST['plan'] ?? '');
    $months = max(1, (int)($_POST['months'] ?? 1));
    $paymentMethod = clean($_POST['payment_method'] ?? 'wallet');

    $selectedPlan = null;
    foreach ($plans as $p) {
        if ($p['slug'] === $plan) {
            $selectedPlan = $p;
            break;
        }
    }

    if (!$selectedPlan) {
        $error = 'پلن انتخاب‌شده نامعتبر است';
    } else {
        $price = (int)($selectedPlan['price_month'] * $months);

        $discountCode = discount_code_normalize((string)($_POST['discount_code'] ?? ''));
        $discountResult = null;
        if ($discountCode !== '') {
            $discountResult = discount_code_validate($discountCode, $price);
            if (!$discountResult['ok']) {
                $error = $discountResult['error'];
            }
        }

        if (!$error) {
            $discount  = (int)($discountResult['discount'] ?? 0);
            $payAmount = $price - $discount;

            if ($payAmount <= 0) {
                // Fully covered by the discount code — activate without gateway
                $result = subscribe_to_plan((int)$user['id'], $plan, $months, true);
                if (!empty($result['success'])) {
                    if ($discountResult) {
                        discount_code_mark_used((int)$discountResult['row']['id']);
                    }
                    $user = DB::fetch('SELECT * FROM users WHERE id = ?', [$user['id']]);
                    $success = 'اشتراک شما با موفقیت فعال شد!';
                } else {
                    $error = $result['error'] ?? 'خطا در فعال‌سازی اشتراک';
                }
            } else {
                // SEP payment
                try {
                    $resNum = SEPPayment::generateResNum();
                    $metaArr = [
                        'subscription_plan' => $plan,
                        'months' => $months,
                    ];
                    if ($discount > 0 && $discountResult) {
                        $metaArr = array_merge($metaArr, discount_meta_from_result($discountResult, $price));
                    }

                    DB::insert('payments', [
                        'user_id' => $user['id'],
                        'type' => 'subscription_purchase',
                        'amount' => $payAmount,
                        'res_num' => $resNum,
                        'status' => 'pending',
                        'meta' => json_encode($metaArr, JSON_UNESCAPED_UNICODE),
                    ]);

                    $redirectUrl = APP_URL . '/payment_callback';
                    $tokenResult = SEPPayment::getToken($payAmount, $resNum, $redirectUrl, $user['phone'] ?? null);

                    if ($tokenResult && isset($tokenResult['token'])) {
                        echo SEPPayment::getPaymentForm($tokenResult['token']);
                        exit;
                    } else {
                        $error = 'خطا در اتصال به درگاه پرداخت';
                    }
                } catch (Throwable $e) {
                    $error = 'خطایی در فرآیند پرداخت: ' . $e->getMessage();
                }
            }
        }
    }
}
render_head('پلن‌های اشتراک');
render_panel_styles();
render_navbar($user);
?>

<?php render_user_panel_open($user, 'subscription'); ?>
  <div class="dash-panel dash-panel--subscription">
    <?php render_panel_page_header('پلن‌های اشتراک', 'آگهی بیشتر، اعتبار بالا بردن و ابزارهای کسب‌وکار'); ?>
    <div class="dash-page-head__actions" style="justify-content:flex-end;margin-bottom:24px">
      <a href="<?= APP_URL ?>/dashboard" class="btn btn-outline btn-sm">
        <i class="bi bi-arrow-right"></i> بازگشت
      </a>
    </div>

    <?php if ($success): ?><div class="alert alert-success mb-5"><i class="bi bi-check-circle"></i> <?= h($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger mb-5"><i class="bi bi-exclamation-circle"></i> <?= h($error) ?></div><?php endif; ?>

    <div class="alert alert-info mb-6">
      <i class="bi bi-info-circle"></i>
      <div>
        پلن فعلی: <strong><?= $activeSub ? h($activeSub['name']) : 'رایگان' ?></strong>
        — <?= fmt_num($activeCount) ?> / <?= fmt_num(get_listing_limit($user)) ?> آگهی فعال
        <?php if (!empty($user['subscription_until'])): ?>
        — انقضا: <?= persian_date($user['subscription_until']) ?>
        <?php endif; ?>
      </div>
    </div>

    <div class="plans-picker" data-plans-picker>
      <label class="plans-picker__label" for="sub-plans-picker-select">انتخاب پلن</label>
      <div class="plans-picker__field">
        <select id="sub-plans-picker-select" class="plans-picker__select" data-plans-picker-select>
          <?php foreach ($plans as $plan): ?>
          <option value="<?= h($plan['slug']) ?>"><?= h($plan['name']) ?> — <?= fmt_credit((float)$plan['price_month']) ?> / ماه</option>
          <?php endforeach; ?>
        </select>
        <i class="bi bi-chevron-down plans-picker__chevron" aria-hidden="true"></i>
      </div>
    </div>

    <div class="sub-plans-grid" data-plans-list>
      <?php foreach ($plans as $plan):
        $isCurrent = ($user['subscription_plan'] ?? 'none') === $plan['slug'] && $activeSub;
        $isPopular = $plan['slug'] === 'gold';
        $planIcon  = ['bronze' => '🚀', 'silver' => '💎', 'gold' => '👑'][$plan['slug']] ?? '⭐';
        $features = [
            fmt_num($plan['listings_max']) . ' آگهی فعال',
            fmt_num($plan['bump_credits']) . ' اعتبار بالا بردن رایگان/ماه',
        ];
        if ($plan['has_reports']) $features[] = 'گزارش فروش';
        if ($plan['has_panel'])   $features[] = 'پنل کسب‌وکار';
        if ($plan['has_api'])     $features[] = 'دستیار هوشمند';
      ?>
      <article class="sub-card<?= $isPopular ? ' sub-card--popular' : '' ?><?= $isCurrent ? ' sub-card--current' : '' ?>" data-plan-key="<?= h($plan['slug']) ?>">
        <?php if ($isPopular): ?>
        <span class="sub-card__ribbon"><i class="bi bi-star-fill"></i> محبوب‌ترین پلن</span>
        <?php endif; ?>
        <div class="sub-card__icon" aria-hidden="true"><?= $planIcon ?></div>
        <h3 class="sub-card__name"><?= h($plan['name']) ?></h3>
        <div class="sub-card__price">
          <span class="sub-card__amount"><?= fmt_num((float)$plan['price_month'], 0) ?></span>
          <span class="sub-card__unit"><?= CREDIT_UNIT ?> / ماه</span>
        </div>
        <ul class="sub-card__features" data-features-list>
          <?php foreach ($features as $fIdx => $f): ?>
          <li<?= $fIdx >= 3 ? ' class="is-extra"' : '' ?>><i class="bi bi-check-circle-fill"></i> <?= h($f) ?></li>
          <?php endforeach; ?>
        </ul>
        <?php if (count($features) > 3): ?>
        <button type="button" class="plan-features-more" data-features-more aria-expanded="false">
          <span class="plan-features-more__label">مشاهده بیشتر</span>
          <i class="bi bi-chevron-down"></i>
        </button>
        <?php endif; ?>
        <?php if ($isCurrent): ?>
        <button class="sub-card__btn sub-card__btn--current" disabled><i class="bi bi-check2"></i> پلن فعلی</button>
        <?php else: ?>
        <form method="POST" class="sub-card__form"<?= $showDiscount ? ' data-discount-form' : '' ?>>
          <?= csrf_field() ?>
          <input type="hidden" name="plan" value="<?= h($plan['slug']) ?>">
          <?php if ($showDiscount): ?>
          <input type="hidden" name="discount_code" value="">
          <input type="hidden" data-discount-amount-input value="<?= (int)$plan['price_month'] ?>">
          <?php endif; ?>
          <label class="sub-card__duration">
            <span>مدت اشتراک</span>
            <select name="months" class="sub-card__select"
                    <?= $showDiscount ? 'onchange="this.form.querySelector(\'[data-discount-amount-input]\').value = this.value * ' . (int)$plan['price_month'] . '"' : '' ?>>
              <?php foreach ([1,3,6,12] as $m): ?>
              <option value="<?= $m ?>"><?= fmt_num($m) ?> ماه — <?= fmt_credit((float)$plan['price_month'] * $m) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <input type="hidden" name="payment_method" value="wallet" class="payment-method-input">
          <button type="submit" class="sub-card__btn <?= $isPopular ? 'sub-card__btn--popular' : 'sub-card__btn--default' ?>">
            <?php if ($isPopular): ?>
            خرید اشتراک <i class="bi bi-arrow-left"></i>
            <?php else: ?>
            <i class="bi bi-check2-circle"></i> انتخاب پلن
            <?php endif; ?>
          </button>
        </form>
        <?php endif; ?>
      </article>
      <?php endforeach; ?>
    </div>

  </div>
<?php render_user_panel_close(); ?>
<?php if ($showDiscount): ?>
<?= render_discount_modal() ?>
<?php render_discount_assets(); ?>
<?php endif; ?>
<?php render_panel_scripts($showDiscount ? ['src/js/discount.js'] : []); ?>
<?php render_footer(); ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
  const paymentMethodRadios = document.querySelectorAll('input[name="payment_method_option"]');
  const allForms = document.querySelectorAll('.dash-panel form');

  function updatePaymentMethod() {
    const selectedValue = document.querySelector('input[name="payment_method_option"]:checked').value;
    allForms.forEach(form => {
      const hiddenInput = form.querySelector('.payment-method-input');
      if (hiddenInput) {
        hiddenInput.value = selectedValue;
      }
    });
  }

  paymentMethodRadios.forEach(radio => {
    radio.addEventListener('change', updatePaymentMethod);
  });

  // Initial update on load
  updatePaymentMethod();
});
</script>
