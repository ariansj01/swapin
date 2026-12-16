<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/dashboard_layout.php';
require_once __DIR__ . '/../includes/sep_payment.php';
require_once __DIR__ . '/../includes/promotion_service.php';

$user = require_auth();
require_complete_profile($user);
$uid  = (int)$user['id'];

$listingId = (int)($_GET['id'] ?? 0);
$userListings = DB::fetchAll(
    'SELECT id, title FROM listings WHERE user_id = ? AND status = "active" ORDER BY updated_at DESC, id DESC',
    [$uid]
);

$listing = DB::fetch(
    'SELECT l.*,
            (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb,
            (SELECT COUNT(*) FROM saved_listings WHERE listing_id = l.id) AS saved_count,
            (SELECT COUNT(*) FROM trade_offers WHERE listing_id = l.id) AS offers_count
     FROM listings l
     WHERE l.id = ? AND l.user_id = ? AND l.status = "active"',
    [$listingId, $uid]
);

if (!$listing) {
    header('Location: ' . APP_URL . '/listings/my');
    exit;
}

$planFeatures = [
    'نمایش در صفحه اول',
    'افزایش بازدید',
    'نمایش ویژه',
    'اولویت در جستجو',
];

$plans = promotion_ui_plans();
$showDiscount = discount_codes_available();

$success = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    rate_limit_ip_or_fail('listing_promotion', 10, 3600);

    $plan = clean($_POST['plan'] ?? '');
    $selectedDuration = (int)($_POST['duration'] ?? 24);
    $paymentMethod = clean($_POST['payment_method'] ?? 'wallet'); // wallet or sep
    
    if (!isset($plans[$plan])) {
        $error = 'پلن انتخاب‌شده نامعتبر است';
    } elseif ($paymentMethod === 'credit') {
        // ارتقای رایگان با اعتبار اشتراک (bump_credits)
        if (!db_has_column('users', 'bump_credits') || (int)($user['bump_credits'] ?? 0) <= 0) {
            $error = 'اعتبار ارتقای رایگان شما کافی نیست. برای دریافت اعتبار، یکی از پلن‌های اشتراک را تهیه کنید.';
        } else {
            $normalized = normalize_promotion_duration($plan, $selectedDuration);
            $selectedDuration = (int)$normalized['duration_hours'];
            try {
                apply_listing_promotion($listingId, $uid, $plan, $selectedDuration, 0.0);
                DB::query('UPDATE users SET bump_credits = bump_credits - 1 WHERE id = ? AND bump_credits > 0', [$uid]);
                $user['bump_credits'] = max(0, (int)$user['bump_credits'] - 1);
                $success = 'ارتقای آگهی با استفاده از اعتبار اشتراک شما فعال شد!';
            } catch (Throwable $e) {
                $error = 'خطا در فعال‌سازی ارتقا: ' . $e->getMessage();
            }
        }
    } else {
        $normalized = normalize_promotion_duration($plan, $selectedDuration);
        $planData = $normalized['plan'];
        $baseDuration = (int)$normalized['base_duration'];
        $selectedDuration = (int)$normalized['duration_hours'];
        $price = (int)$normalized['price'];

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
                apply_listing_promotion($listingId, $uid, $plan, $selectedDuration, (float)$price);
                if ($discountResult) {
                    discount_code_mark_used((int)$discountResult['row']['id']);
                }
                $success = 'ارتقای آگهی با موفقیت فعال شد!';
            } else {
                // SEP payment
                try {
                    $resNum = SEPPayment::generateResNum();
                    $metaArr = [
                        'listing_id' => $listingId,
                        'plan' => $plan,
                        'duration_hours' => $selectedDuration,
                    ];
                    if ($discount > 0 && $discountResult) {
                        $metaArr = array_merge($metaArr, discount_meta_from_result($discountResult, $price));
                    }

                    DB::insert('payments', [
                        'user_id' => $uid,
                        'type' => 'listing_promotion',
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

$bumpCredits = db_has_column('users', 'bump_credits') ? (int)($user['bump_credits'] ?? 0) : 0;

$activePromos = DB::fetchAll(
    'SELECT plan, ends_at FROM listing_promotions
     WHERE listing_id = ? AND ends_at > NOW()
     ORDER BY ends_at DESC',
    [$listingId]
);

ob_start();
?>

<div class="promote-page">

  <?php if ($success): ?>
  <div class="promote-alert promote-alert--success"><i class="bi bi-check-circle"></i> <?= h($success) ?></div>
  <?php endif; ?>
  <?php if ($error): ?>
  <div class="promote-alert promote-alert--error"><i class="bi bi-exclamation-circle"></i> <?= $error ?></div>
  <?php endif; ?>

  <?php if ($activePromos): ?>
  <div class="promote-alert promote-alert--success">
    <i class="bi bi-lightning-charge"></i>
    پلن‌های فعال:
    <?php foreach ($activePromos as $i => $ap): ?>
      <?= $i > 0 ? '، ' : '' ?><?= h($plans[$ap['plan']]['name'] ?? $ap['plan']) ?>
      (تا <?= persian_date($ap['ends_at']) ?>)
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <!-- Header -->
  <div class="promote-header">
    <div>
      <a href="<?= APP_URL ?>/listings/my" class="promote-back-link">
        <i class="bi bi-arrow-right"></i> بازگشت به آگهی‌های من
      </a>
      <h1 class="promote-header__title"><i class="bi bi-rocket-takeoff"></i> ارتقای آگهی</h1>
      <p class="promote-header__desc">
        با ارتقای آگهی «<?= h(mb_strimwidth($listing['title'], 0, 50, '…')) ?>» بازدید بیشتری بگیرید و سریع‌تر معامله کنید.
      </p>
    </div>
    <div class="promote-header__actions">
      <?php if (count($userListings) > 1): ?>
      <form method="GET" action="<?= APP_URL ?>/listings/promote" style="margin:0">
        <label for="promote-listing-switch" class="fs-xs" style="display:block;color:var(--text-muted);margin-bottom:6px">تغییر آگهی</label>
        <select id="promote-listing-switch" name="id" class="form-control" style="min-width:240px" onchange="this.form.submit()">
          <?php foreach ($userListings as $userListing): ?>
          <option value="<?= (int)$userListing['id'] ?>" <?= (int)$userListing['id'] === $listingId ? 'selected' : '' ?>>
            <?= h(mb_strimwidth($userListing['title'], 0, 45, '…')) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </form>
      <?php endif; ?>
      <span class="promote-wallet-chip">
        <i class="bi bi-wallet2"></i> <?= fmt_credit((float)$user['credit_balance']) ?>
      </span>
      <?php if ($bumpCredits > 0): ?>
      <span class="promote-credit-chip" title="اعتبار ارتقای رایگان اشتراک">
        <i class="bi bi-gem"></i> <?= fmt_num($bumpCredits) ?> اعتبار ارتقای رایگان
      </span>
      <?php endif; ?>
      <a href="<?= APP_URL ?>/support" class="promote-guide-btn">
        <i class="bi bi-book"></i> راهنمای ارتقا
      </a>
    </div>
  </div>

  <!-- Benefits -->
  <div class="promote-benefits">
    <div class="promote-benefits__grid">
      <div class="promote-benefit">
        <div class="promote-benefit__icon promote-benefit__icon--eye"><i class="bi bi-eye"></i></div>
        <h4>دیده شدن بیشتر</h4>
        <p>آگهی شما در جایگاه‌های برتر نمایش داده می‌شود</p>
      </div>
      <div class="promote-benefit">
        <div class="promote-benefit__icon promote-benefit__icon--rocket"><i class="bi bi-rocket"></i></div>
        <h4>فروش سریع‌تر</h4>
        <p>احتمال دریافت پیشنهاد تا ۷۰٪ افزایش می‌یابد</p>
      </div>
      <div class="promote-benefit">
        <div class="promote-benefit__icon promote-benefit__icon--shield"><i class="bi bi-shield-check"></i></div>
        <h4>اعتماد بیشتر</h4>
        <p>نشان ویژه اعتماد خریداران را جلب می‌کند</p>
      </div>
      <div class="promote-benefit">
        <div class="promote-benefit__icon promote-benefit__icon--chart"><i class="bi bi-bar-chart-line"></i></div>
        <h4>گزارش اختصاصی</h4>
        <p>آمار بازدید و عملکرد آگهی را دنبال کنید</p>
      </div>
    </div>
  </div>



  <!-- Plans -->
  <section>
    <h2 class="promote-section-title">روش‌های ارتقای آگهی</h2>
    <div class="plans-picker" data-plans-picker>
      <label class="plans-picker__label" for="promote-plans-picker-select">انتخاب پلن ارتقا</label>
      <div class="plans-picker__field">
        <select id="promote-plans-picker-select" class="plans-picker__select" data-plans-picker-select>
          <?php foreach ($plans as $key => $plan): ?>
          <option value="<?= h($key) ?>"><?= h($plan['name']) ?> — <?= fmt_credit((float)$plan['base_price']) ?></option>
          <?php endforeach; ?>
        </select>
        <i class="bi bi-chevron-down plans-picker__chevron" aria-hidden="true"></i>
      </div>
    </div>
    <div class="promote-plans" data-plans-list>
      <?php foreach ($plans as $key => $plan):
          $isGold = !empty($plan['featured']);
          $cardCls = 'promote-plan' . ($isGold ? ' promote-plan--gold' : '');
          $durationValues = array_values($plan['durations']);
          $baseDuration = max((int)$durationValues[0], 1);
      ?>
      <article class="<?= $cardCls ?>" data-plan-key="<?= h($key) ?>">
        <div class="promote-plan__header promote-plan__header--<?= h($plan['header']) ?>"></div>
        <div class="promote-plan__body">
          <div class="promote-plan__icon promote-plan__icon--<?= h($plan['color']) ?>">
            <i class="bi <?= h($plan['icon']) ?>"></i>
          </div>
          <h3 class="promote-plan__name"><?= h($plan['name']) ?></h3>
          <?php if ($plan['badge']): ?>
          <span class="promote-plan__badge promote-plan__badge--<?= h($plan['badge_class']) ?>"><?= h($plan['badge']) ?></span>
          <?php endif; ?>
          <p class="promote-plan__desc"><?= h($plan['description']) ?></p>

          <ul class="promote-plan__features" data-features-list>
            <?php foreach ($planFeatures as $fIdx => $feat): ?>
            <li<?= $fIdx >= 3 ? ' class="is-extra"' : '' ?>><i class="bi bi-check-circle-fill"></i> <?= h($feat) ?></li>
            <?php endforeach; ?>
          </ul>
          <?php if (count($planFeatures) > 3): ?>
          <button type="button" class="plan-features-more" data-features-more aria-expanded="false">
            <span class="plan-features-more__label">مشاهده بیشتر</span>
            <i class="bi bi-chevron-down"></i>
          </button>
          <?php endif; ?>

          <div class="promote-plan__divider"></div>

          <div class="promote-plan__duration">
            <label>مدت پلن</label>
            <select name="duration" class="form-control promote-duration-select" data-base-price="<?= h($plan['base_price']) ?>" data-plan-key="<?= h($key) ?>" style="text-align:center">
              <?php foreach ($plan['durations'] as $durationLabel => $durationHours): ?>
                <?php $durationPrice = (int)round($plan['base_price'] * ($durationHours / $baseDuration)); ?>
                <option value="<?= h($durationHours) ?>" data-price="<?= h($durationPrice) ?>" data-price-multiplier="<?= h($durationHours / $baseDuration) ?>"><?= h($durationLabel) ?> - <?= h(fmt_credit($durationPrice)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="promote-plan__price" id="price-<?= h($key) ?>"><?= fmt_credit($plan['base_price']) ?></div>

          <form method="POST" class="promote-plan__form"
                <?= $showDiscount ? 'data-discount-form' : '' ?>
                data-plan-name="<?= h($plan['name']) ?>"
                data-plan-price="<?= h(fmt_credit($plan['base_price'])) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="plan" value="<?= h($key) ?>">
            <input type="hidden" name="duration" class="promote-selected-duration" value="<?= h($baseDuration) ?>">
            <input type="hidden" name="payment_method" value="wallet" class="payment-method-input">
            <?php if ($showDiscount): ?>
            <input type="hidden" name="discount_code" value="">
            <?php endif; ?>
            <button type="submit" class="promote-plan__btn <?= $isGold ? 'promote-plan__btn--gold' : 'promote-plan__btn--default' ?>">
              <i class="bi bi-check2"></i> انتخاب
            </button>
          </form>
          <?php if ($bumpCredits > 0): ?>
          <form method="POST" class="promote-plan__credit-form"
                data-plan-name="<?= h($plan['name']) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="plan" value="<?= h($key) ?>">
            <input type="hidden" name="duration" class="promote-selected-duration" value="<?= h($baseDuration) ?>">
            <input type="hidden" name="payment_method" value="credit">
            <button type="submit" class="promote-plan__btn promote-plan__btn--credit">
              <i class="bi bi-gem"></i> ارتقای رایگان (۱ از <?= fmt_num($bumpCredits) ?> اعتبار)
            </button>
          </form>
          <?php endif; ?>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- Banner -->
  <div class="promote-banner">
    <div class="promote-banner__icon"><i class="bi bi-graph-up-arrow"></i></div>
    <p>با ارتقای آگهی، احتمال فروش کالای شما تا <strong>۷۰٪</strong> افزایش پیدا می‌کند.</p>
  </div>

  <!-- Bottom -->
  <div class="promote-bottom">
    <!-- Performance -->
    <div>
      <?php
      $perfListing = $listing;
      $perfListing['link_url'] = listing_url($listing);
      include __DIR__ . '/../includes/listing_performance_card.php';
      ?>
    </div>

    <!-- FAQ + Support -->
    <div>
      <div class="promote-card promote-faq">
        <h3 class="promote-card__title"><i class="bi bi-question-circle"></i> سوالات متداول</h3>
        <div class="promote-accordion">
          <div class="promote-accordion__item">
            <button type="button" class="promote-accordion__trigger">
              ارتقای آگهی چه تأثیری دارد؟
              <i class="bi bi-chevron-down"></i>
            </button>
            <div class="promote-accordion__body">
              آگهی ارتقا یافته در جایگاه‌های بالاتر نمایش داده می‌شود و بازدید و احتمال دریافت پیشنهاد را افزایش می‌دهد.
            </div>
          </div>
          <div class="promote-accordion__item">
            <button type="button" class="promote-accordion__trigger">
              پرداخت از کجا انجام می‌شود؟
              <i class="bi bi-chevron-down"></i>
            </button>
            <div class="promote-accordion__body">
              می‌توانید هزینه را از موجودی کیف پول پرداخت کنید یا مستقیماً از طریق درگاه بانک سامان پرداخت کنید.
            </div>
          </div>
          <div class="promote-accordion__item">
            <button type="button" class="promote-accordion__trigger">
              آیا می‌توانم چند پلن همزمان فعال کنم؟
              <i class="bi bi-chevron-down"></i>
            </button>
            <div class="promote-accordion__body">
              بله، می‌توانید پلن‌های مختلف را برای یک آگهی فعال کنید. پکیج طلایی شامل تمام امکانات است.
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

</div>

<?php
$content = ob_get_clean();

render_head('ارتقای آگهی', 'ارتقای آگهی و افزایش بازدید در سواَپین', ['robots' => 'noindex, nofollow']);
render_panel_styles();
render_navbar($user);
render_user_panel_open($user, 'promote', [
    'promote' => APP_URL . '/listings/promote?id=' . $listingId,
]);
echo $content;
render_user_panel_close();
?>
<script>
document.addEventListener('DOMContentLoaded', function() {
  const paymentMethodRadios = document.querySelectorAll('input[name="payment_method"]');
  const paymentMethodInputs = document.querySelectorAll('.payment-method-input');
  
  function updatePaymentMethod() {
    const selectedValue = document.querySelector('input[name="payment_method"]:checked').value;
    paymentMethodInputs.forEach(input => {
      input.value = selectedValue;
    });
  }
  
  paymentMethodRadios.forEach(radio => {
    radio.addEventListener('change', updatePaymentMethod);
  });
});
</script>
<?php
if ($showDiscount) {
    echo render_discount_modal();
    render_discount_assets();
}
$promoteScripts = ['src/js/promote.js'];
if ($showDiscount) {
    $promoteScripts[] = 'src/js/discount.js';
}
render_panel_scripts($promoteScripts);
render_footer();
