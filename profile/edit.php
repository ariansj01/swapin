<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/dashboard_layout.php';

$user   = require_auth();
$errors = [];
$success = '';
$showOtpForm = false;
$redirectTo = clean($_GET['redirect'] ?? $_POST['redirect'] ?? '');
$safeRedirectUrl = '';
if ($redirectTo !== '' && filter_var($redirectTo, FILTER_VALIDATE_URL) === false) {
    $candidate = APP_URL . '/' . ltrim($redirectTo, '/');
    if (str_starts_with($candidate, APP_URL)) $safeRedirectUrl = $candidate;
}
if (!$safeRedirectUrl && $redirectTo !== '' && filter_var($redirectTo, FILTER_VALIDATE_URL)) {
    if (str_starts_with($redirectTo, APP_URL)) $safeRedirectUrl = $redirectTo;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    $action = clean($_POST['action'] ?? 'profile');

    if ($action === 'send_otp') {
        $phone = clean($_POST['phone'] ?? '');
        if (!is_valid_phone($phone)) {
            $errors['phone'] = 'لطفاً یک شماره تلفن معتبر وارد کنید.';
        } else {
            $existingUser = DB::fetch('SELECT id FROM users WHERE phone = ? AND id != ?', [$phone, $user['id']]);
            if ($existingUser) {
                $errors['phone'] = 'این شماره تلفن قبلاً ثبت شده است.';
            }
        }
        if (empty($errors)) {
            $_SESSION['otp_phone_raw'] = $phone;
            $_SESSION['otp_phone_intl'] = $phone;
            $otpCode = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $_SESSION['otp_code'] = $otpCode;
            $_SESSION['last_otp_send'] = time();
            if (send_otp_sms($phone, $otpCode)) {
                $showOtpForm = true;
            } else {
                $errors['phone'] = safe_sms_error(last_sms_error());
            }
        }
    } elseif ($action === 'verify_otp') {
        $otp = clean($_POST['otp'] ?? '');
        if (empty($_SESSION['otp_phone_raw']) || empty($_SESSION['otp_code'])) {
            $errors['otp'] = 'لطفاً ابتدا کد تأیید را درخواست کنید.';
            $showOtpForm = false;
        } elseif (time() - ($_SESSION['last_otp_send'] ?? 0) > OTP_EXPIRE) {
            $errors['otp'] = 'کد تأیید منقضی شده است. لطفاً دوباره درخواست کنید.';
            unset($_SESSION['otp_code'], $_SESSION['last_otp_send']);
            $showOtpForm = false;
        } elseif ($otp !== $_SESSION['otp_code']) {
            $errors['otp'] = 'کد تأیید اشتباه است.';
            $showOtpForm = true;
        } else {
            DB::update('users', [
                'phone'             => $_SESSION['otp_phone_raw'],
                'phone_verified_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$user['id']]);
            unset($_SESSION['otp_code'], $_SESSION['last_otp_send'], $_SESSION['otp_phone_raw'], $_SESSION['otp_phone_intl']);
            $success = 'شماره تلفن تأیید شد.';
            $user = DB::fetch('SELECT * FROM users WHERE id = ?', [$user['id']]);
            $showOtpForm = false;
        }
    } elseif ($action === 'profile') {
        $name = clean($_POST['name'] ?? '');
        $city = clean($_POST['city'] ?? '');
        $smsIsoAlerts = isset($_POST['sms_iso_alerts']) ? 1 : 0;

        if (mb_strlen($name) < 2) $errors['name'] = 'نام باید حداقل ۲ کاراکتر باشد';
        if (!$city || !in_array($city, iran_cities(), true)) {
            $errors['city'] = 'لطفاً شهر را از فهرست انتخاب کنید';
        }
        if (empty($errors)) {
            $updateData = [
                'name' => $name,
                'city' => $city ?: null,
            ];
            if (db_has_column('users', 'sms_iso_alerts')) {
                $updateData['sms_iso_alerts'] = $smsIsoAlerts;
            }
            DB::update('users', $updateData, 'id = ?', [$user['id']]);
            $user = DB::fetch('SELECT * FROM users WHERE id = ?', [$user['id']]);
            if (user_profile_is_complete($user)) {
                dismiss_profile_completion_notifications((int) $user['id']);
            }
            if ($safeRedirectUrl !== '' && user_profile_is_complete($user)) {
                header('Location: ' . $safeRedirectUrl);
                exit;
            }
            $success = 'پروفایل به‌روزرسانی شد.';
        }
    }

    if ($action === 'kyc') {
        // سطح ۲ — انتخاب یکی از دو مدرک (کارت ملی یا شناسنامه) و آپلود همان
        $docType   = ($_POST['doc_type'] ?? 'id_card') === 'birth_cert' ? 'birth_cert' : 'id_card';
        $idCard    = $user['id_card_image'] ?? null;
        $birthCert = $user['birth_cert_image'] ?? null;

        if (!empty($_FILES['kyc_document']['name'])) {
            $uploaded = upload_private_image($_FILES['kyc_document'], 'kyc');
            if ($uploaded) {
                if ($docType === 'birth_cert') {
                    $birthCert = $uploaded;
                    $idCard    = null;
                } else {
                    $idCard    = $uploaded;
                    $birthCert = null;
                }
            }
        }

        $kycErrors = submit_kyc($user['id'], [
            'name'             => $_POST['name'] ?? '',
            'national_id'      => $_POST['national_id'] ?? '',
            'birth_date'       => $_POST['birth_date'] ?? '',
            'bank_account'     => $_POST['bank_account'] ?? '',
            'seller_type'      => $_POST['seller_type'] ?? 'personal',
            'store_name'       => $_POST['store_name'] ?? '',
            'id_card_image'    => $idCard,
            'birth_cert_image' => $birthCert,
        ]);
        $errors = array_merge($errors, $kycErrors);
        if (empty($errors)) {
            $success = 'مدارک KYC ارسال شد — در انتظار بررسی.';
            $user = DB::fetch('SELECT * FROM users WHERE id = ?', [$user['id']]);
        }
    }
}

render_head('ویرایش پروفایل و KYC', '', ['body_class' => 'page-profile']);
render_panel_styles();
render_navbar($user);
render_user_panel_open($user, 'settings');
?>

  <div class="dash-panel settings-layout">
    <?php render_panel_page_header('پروفایل و KYC', 'برای فروش و دریافت پرداخت، احراز هویت را تکمیل کنید'); ?>
    <div class="dash-page-head__actions" style="justify-content:flex-end;margin-bottom:24px">
      <a href="<?= APP_URL ?>/dashboard" class="btn btn-outline btn-sm">
        <i class="bi bi-arrow-right"></i> بازگشت
      </a>
    </div>

    <?php if ($success): ?>
    <div class="alert alert-success mb-5"><i class="bi bi-check-circle"></i> <?= h($success) ?></div>
    <?php endif; ?>

    <?php if (!user_profile_is_complete($user)): ?>
    <div class="alert alert-info mb-5">
      <i class="bi bi-person-circle"></i>
      برای ثبت آگهی یا معامله، نام و شهر خود را در فرم زیر تکمیل کنید.
    </div>
    <?php endif; ?>

    <!-- KYC Status -->
    <?php
    $kycInfo = kyc_public_info($user);
    $tierBadge = match($kycInfo['status']) {
        'IDENTITY_VERIFIED', 'ADVANCED_VERIFIED' => 'success',
        'IDENTITY_PENDING', 'MANUAL_REVIEW' => 'warning',
        'IDENTITY_REJECTED' => 'danger',
        'PHONE_VERIFIED' => 'info',
        default => 'info',
    };
    ?>
    <div class="settings-kyc-bar">
        <div class="settings-kyc-bar__head">
          <i class="bi bi-shield-check"></i>
          <span class="fw-700">وضعیت احراز هویت</span>
        </div>
        <span class="badge badge-<?= $tierBadge ?>"><?= h($kycInfo['label']) ?></span>
    </div>

    <div class="settings-grid">

      <!-- Profile -->
      <div class="card">
        <div class="card-header"><h3 style="margin:0;font-size:1rem">پروفایل پایه</h3></div>
        <div class="card-body">
          <!-- Phone Verification Section -->
          <div style="margin-bottom: 32px;">
            <h4 style="font-size: 0.9rem; font-weight: 600; margin-bottom: 16px;">شماره تلفن</h4>
            <?php if (!empty($user['phone_verified_at'])): ?>
              <div style="display: flex; align-items: center; gap: 8px; padding: 12px; background: var(--success-light); border-radius: var(--radius); color: var(--success);">
                <i class="bi bi-check-circle-fill"></i>
                <span><strong><?= h($user['phone']) ?></strong> — تأیید شده</span>
              </div>
            <?php else: ?>
              <?php if (!$showOtpForm): ?>
                <form method="POST">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="send_otp">
                  <div class="form-group">
                    <label for="profile-phone" class="form-label">شماره تلفن <span class="required">*</span></label>
                    <input type="tel" id="profile-phone" name="phone" class="form-control <?= isset($errors['phone']) ? 'is-invalid' : '' ?>"
                           value="<?= h($_SESSION['otp_phone_raw'] ?? '') ?>" placeholder="مثال: 09123456789" autocomplete="tel" required>
                    <?php if (isset($errors['phone'])): ?><div class="invalid-feedback"><?= h($errors['phone']) ?></div><?php endif; ?>
                  </div>
                  <button type="submit" class="btn btn-outline">ارسال کد تأیید</button>
                </form>
              <?php else: ?>
                <form method="POST">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="verify_otp">
                  <div class="form-group">
                    <label for="profile-otp" class="form-label">کد تأیید <span class="required">*</span></label>
                    <input type="text" id="profile-otp" name="otp" class="form-control <?= isset($errors['otp']) ? 'is-invalid' : '' ?>"
                           placeholder="کد ۶ رقمی" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required>
                    <?php if (isset($errors['otp'])): ?><div class="invalid-feedback"><?= h($errors['otp']) ?></div><?php endif; ?>
                  </div>
                  <p class="fs-xs" style="color: var(--text-muted); margin-bottom: 12px;">
                    کد به شماره <strong><?= h($_SESSION['otp_phone_raw'] ?? '') ?></strong> ارسال شد.
                  </p>
                  <div style="display: flex; gap: 12px;">
                    <button type="submit" class="btn btn-primary">تأیید شماره</button>
                    <a href="<?= APP_URL ?>/profile/edit" class="btn btn-outline">انصراف</a>
                  </div>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </div>

          <!-- Profile Form -->
          <form method="POST">
          <?= csrf_field() ?>
            <input type="hidden" name="action" value="profile">
            <?php if ($safeRedirectUrl !== ''): ?><input type="hidden" name="redirect" value="<?= h($redirectTo) ?>"><?php endif; ?>
            <div class="settings-row-2">
              <div class="form-group">
                <label for="profile-name" class="form-label">نام کامل</label>
                <input type="text" id="profile-name" name="name" class="form-control <?= isset($errors['name']) ? 'is-invalid' : '' ?>"
                       value="<?= h($user['name']) ?>" required>
                <?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= h($errors['name']) ?></div><?php endif; ?>
              </div>
              <div class="form-group">
                <label class="form-label" for="city">شهر</label>
                <select id="city" name="city" class="form-control">
                  <option value="">انتخاب شهر</option>
                  <?= render_city_options($user['city'] ?? '') ?>
                </select>
              </div>
            </div>
            <?php if (db_has_column('users', 'sms_iso_alerts')): ?>
            <div class="form-check form-switch mb-3" style="padding:12px 16px;background:var(--bg);border:1px solid var(--border);border-radius:var(--radius-md);margin-bottom: 10px;">
              <input type="checkbox" id="sms_iso_alerts" name="sms_iso_alerts" class="form-check-input"
                     style="width:38px;height:22px;margin-inline-end:12px"
                     <?= !empty($user['sms_iso_alerts']) ? 'checked' : '' ?>>
              <label class="form-check-label fw-600" for="sms_iso_alerts">پیامک برای معاوضه‌های هم‌خوان</label>
              <p class="fs-xs mt-2 mb-0" style="color:var(--text-muted)">
                <i class="bi bi-info-circle"></i>
                اگر روشن باشد، هر بار کالای شما با درخواست معاوضه یک نفر هم‌خوانی داشته باشد، به شما پیامک می‌فرستیم.
              </p>
            </div>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary">ذخیره پروفایل</button>
          </form>
        </div>
      </div>

      <!-- KYC -->
      <?php
      $birthDateJalali = '';
      if (!empty($user['birth_date'])) {
          $bdTs = strtotime((string) $user['birth_date']);
          if ($bdTs) {
              [$bjy, $bjm, $bjd] = gregorian_to_jalali((int) date('Y', $bdTs), (int) date('m', $bdTs), (int) date('d', $bdTs));
              $birthDateJalali = sprintf('%04d/%02d/%02d', $bjy, $bjm, $bjd);
          }
      }
      $existingDocType = !empty($user['birth_cert_image']) ? 'birth_cert' : 'id_card';
      ?>
      <div class="card">
        <div class="card-header"><h3 style="margin:0;font-size:1rem">احراز هویت (KYC)</h3></div>
        <div class="card-body">
          <form method="POST" enctype="multipart/form-data" class="settings-kyc-form" style="display: flex; flex-wrap: wrap; gap: 20px;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="kyc">

            <h4 class="settings-kyc-section-title">سطح ۱ — اطلاعات هویتی</h4>
            <div class="settings-kyc-grid">
              <div class="form-group">
                <label for="profile-legal-name" class="form-label">نام و نام خانوادگی <span class="required">*</span></label>
                <input type="text" id="profile-legal-name" name="name" class="form-control <?= isset($errors['name']) ? 'is-invalid' : '' ?>"
                       value="<?= h($user['name'] ?? '') ?>" required>
                <?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= h($errors['name']) ?></div><?php endif; ?>
              </div>

              <div class="form-group">
                <label for="profile-national-id" class="form-label">کد ملی <span class="required">*</span></label>
                <input type="text" id="profile-national-id" name="national_id" class="form-control <?= isset($errors['national_id']) ? 'is-invalid' : '' ?>"
                       value="<?= h($user['national_id'] ?? '') ?>" maxlength="10" pattern="\d{10}" placeholder="0123456789">
                <?php if (isset($errors['national_id'])): ?><div class="invalid-feedback"><?= h($errors['national_id']) ?></div><?php endif; ?>
              </div>

              <div class="form-group">
                <label for="profile-birth-date" class="form-label">تاریخ تولد (شمسی) <span class="required">*</span></label>
                <input type="text" id="profile-birth-date" name="birth_date" class="form-control jalali-date-input <?= isset($errors['birth_date']) ? 'is-invalid' : '' ?>"
                       value="<?= h($birthDateJalali) ?>" data-jdp data-jdp-only-date placeholder="۱۳۷۰/۰۱/۰۱" autocomplete="off">
                <?php if (isset($errors['birth_date'])): ?><div class="invalid-feedback"><?= h($errors['birth_date']) ?></div><?php endif; ?>
              </div>
            </div>

            <h4 class="settings-kyc-section-title">اطلاعات فروش و تسویه</h4>
            <div class="settings-kyc-grid">
              <div class="form-group">
                <label for="profile-bank-account" class="form-label">حساب بانکی / شبا <span class="required">*</span></label>
                <input type="text" id="profile-bank-account" name="bank_account" class="form-control <?= isset($errors['bank_account']) ? 'is-invalid' : '' ?>"
                       value="<?= h($user['bank_account'] ?? '') ?>" placeholder="IR120000000000000000000000">
                <?php if (isset($errors['bank_account'])): ?><div class="invalid-feedback"><?= h($errors['bank_account']) ?></div><?php endif; ?>
              </div>

              <div class="form-group">
                <label for="seller-type" class="form-label">نوع فروشنده</label>
                <select name="seller_type" class="form-control" id="seller-type">
                  <option value="personal" <?= ($user['seller_type'] ?? 'personal') === 'personal' ? 'selected' : '' ?>>شخصی</option>
                  <option value="store" <?= ($user['seller_type'] ?? '') === 'store' ? 'selected' : '' ?>>فروشگاه / کسب‌وکار</option>
                </select>
              </div>

              <div class="form-group" id="store-name-group" style="<?= ($user['seller_type'] ?? '') === 'store' ? '' : 'display:none' ?>">
                <label for="profile-store-name" class="form-label">نام فروشگاه</label>
                <input type="text" id="profile-store-name" name="store_name" class="form-control" value="<?= h($user['store_name'] ?? '') ?>">
              </div>
            </div>

            <h4 class="settings-kyc-section-title">سطح ۲ — تصویر مدرک (اختیاری)</h4>
            <p class="fs-xs" style="width:100%;color:var(--text-muted);margin:-8px 0 0">
              برای معاملات بالای <?= number_format(KYC_VALUE_THRESHOLD) ?> تومان، یکی از دو مدرک زیر را آپلود کنید (کارت ملی <strong>یا</strong> شناسنامه).
            </p>

            <div class="settings-kyc-doctype">
              <label><input type="radio" name="doc_type" value="id_card" <?= $existingDocType === 'id_card' ? 'checked' : '' ?>> تصویر کارت ملی</label>
              <label><input type="radio" name="doc_type" value="birth_cert" <?= $existingDocType === 'birth_cert' ? 'checked' : '' ?>> تصویر شناسنامه</label>
            </div>

            <div class="form-group" style="width:100%">
              <label for="profile-kyc-document" class="form-label">تصویر مدرک انتخاب‌شده</label>
              <?php if (!empty($user['id_card_image'])): ?>
              <div class="mb-2">
                <img src="<?= private_media_url((int) $user['id']) ?>" alt="کارت ملی" style="max-height:80px;border-radius:var(--radius-sm);border:1px solid var(--border)">
              </div>
              <?php elseif (!empty($user['birth_cert_image'])): ?>
              <div class="mb-2">
                <img src="<?= private_media_url((int) $user['id'], 'birth_cert') ?>" alt="شناسنامه" style="max-height:80px;border-radius:var(--radius-sm);border:1px solid var(--border)">
              </div>
              <?php endif; ?>
              <input type="file" id="profile-kyc-document" name="kyc_document" class="form-control" accept="image/*">
            </div>

            <?php $kycLegacy = $user['kyc_status'] ?? 'none'; ?>
            <button type="submit" class="btn btn-accent w-100" <?= $kycLegacy === 'pending' ? 'disabled' : '' ?>>
              <i class="bi bi-shield-check"></i>
              <?= $kycLegacy === 'none' ? 'ارسال مدارک KYC' : 'به‌روزرسانی مدارک KYC' ?>
            </button>
          </form>
        </div>
      </div>

    </div>
  </div>
<?php render_user_panel_close(); ?>

<script>
document.getElementById('seller-type').addEventListener('change', function() {
  document.getElementById('store-name-group').style.display = this.value === 'store' ? '' : 'none';
});
</script>

<!-- Persian (Jalali) Date Picker -->
<link rel="stylesheet" href="https://unpkg.com/@majidh1/jalalidatepicker/dist/jalalidatepicker.min.css">
<script src="https://unpkg.com/@majidh1/jalalidatepicker/dist/jalalidatepicker.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
  if (typeof jalaliDatepicker !== 'undefined') {
    jalaliDatepicker.startWatch({
      maxDate: 'today',
      time: false,
      autoHide: true,
      separatorChars: { date: '/' },
      zIndex: 9999,
    });
  }
});
</script>

<?php render_panel_scripts(); ?>
<?php render_footer(); ?>
