<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';

if (auth_user()) {
    header('Location: ' . APP_URL . '/'); exit;
}

$error         = (string) ($_SESSION['auth_error'] ?? '');
$googleClientId = google_client_id();
$redir         = safe_redirect_path(clean($_GET['redirect'] ?? ''));
$step          = $_GET['step'] ?? 'phone';
$phone         = $_SESSION['otp_phone_raw'] ?? '';
$cooldownSecs  = 0;
$rememberEnabled = device_enabled();
$rememberChoice = $step === 'otp' && !empty($_SESSION['remember_choice']);

unset($_SESSION['auth_error']);

// Rate limits: 3 requests then 10min ban (600s), and 90s cooldown between requests
define('MAX_OTP_REQUESTS', 3);
define('OTP_BAN_SECONDS', 600);
define('OTP_COOLDOWN_SECONDS', app_is_production() ? 90 : 2);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    $action = clean($_POST['action'] ?? '');

    if ($action === 'resume_device') {
        rate_limit_ip_or_fail('resume_device', 10, 900);
        if (!device_request_allowed()) {
            http_response_code(403);
            exit('برای ادامه از دکمه ورود استفاده کنید.');
        }
        try {
            if (device_resume()) {
                header('Location: '.APP_URL.'/my', true, 303);
                exit;
            }
        } catch (Throwable) {
            error_log('remember_device_resume_failed');
        }
        $error = 'برای ادامه دوباره با کد تأیید یا گوگل وارد شوید.';
    } elseif ($action === 'send_otp') {
        // محدودیت کلی: ۳ درخواست در ۱۰ دقیقه برای هر IP
        $overallStatus = rate_limit_ip_status('otp_request', MAX_OTP_REQUESTS, OTP_BAN_SECONDS);
        if (!$overallStatus['allowed']) {
            $error = 'تعداد درخواست‌های شما بیش از حد زیاد است! لطفاً ' . max(1, ceil($overallStatus['retry_after'] / 60)) . ' دقیقه دیگر دوباره تلاش کنید.';
        } else {
            // فاصله اجباری بین درخواست‌ها
            if (isset($_SESSION['last_otp_send']) && (time() - (int)$_SESSION['last_otp_send'] < OTP_COOLDOWN_SECONDS)) {
                $cooldownSecs = OTP_COOLDOWN_SECONDS - (time() - (int)$_SESSION['last_otp_send']);
                $error = 'لطفاً ' . $cooldownSecs . ' ثانیه دیگر دوباره تلاش کنید!';
            } else {
                $phoneRaw = preg_replace('/\D+/', '', normalize_digits(clean($_POST['phone'] ?? '')));
                
                if (!$phoneRaw || !preg_match('/^09[0-9]{9}$/', $phoneRaw)) {
                    $error = 'لطفاً یک شماره تلفن معتبر وارد کنید (مثل 09123456789)';
                } else {
                    // Convert to international format for DB
                    $phoneIntl = '+' . preg_replace('/[^0-9]/', '', '98' . substr($phoneRaw, 1));
                    
                    // افزایش شمارنده محدودیت نرخ
                    rate_limit_ip('otp_request', MAX_OTP_REQUESTS, OTP_BAN_SECONDS);
                    
                    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    DB::query('DELETE FROM otp_codes WHERE phone = ?', [$phoneIntl]);
                    
                    // Use DB DATE_ADD() to avoid time zone mismatches!
                    DB::query(
                        "INSERT INTO otp_codes (phone, code, expires_at, created_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())",
                        [$phoneIntl, password_hash($code, PASSWORD_BCRYPT), OTP_EXPIRE]
                    );
                    
                    // در پروداکشن، کد OTP هرگز در لاگ ثبت نمی‌شود (جلوگیری از افشای کد)
                    swapin_debug_log('otp-code-generated', ['phone' => sms_mask_phone($phoneIntl)]);
                    
                    $smsSent = send_otp_sms($phoneIntl, $code);
                    $_SESSION['otp_phone_raw'] = $phoneRaw;
                    $_SESSION['otp_phone_intl'] = $phoneIntl;
                    $_SESSION['remember_choice'] = $rememberEnabled && ($_POST['remember_device'] ?? '') === '1';
                    $_SESSION['last_otp_send'] = time();
                    
                    if (!$smsSent) {
                        swapin_debug_log('otp-send-failed', [
                            'phone' => sms_mask_phone($phoneIntl),
                            'reason' => last_sms_error(),
                        ]);
                        
                        // In dev mode, show OTP code on page directly
                        if (!app_is_production()) {
                            $error = "ارسال پیامک با خطا مواجه شد. کد تأیید شما: <strong>{$code}</strong> (این پیام فقط در حالت توسعه نمایش داده می‌شود)";
                        } else {
                            $error = safe_sms_error(last_sms_error());
                        }
                    }
                    
                    // Always go to OTP step, even if SMS failed (dev fallback)
                    header('Location: ?step=otp' . ($redir ? '&redirect=' . urlencode($redir) : '')); exit;
                }
            }
        }
    } elseif ($action === 'verify_otp') {
        rate_limit_ip_or_fail('otp_verify', 15, 900);
        $phoneIntl = $_SESSION['otp_phone_intl'] ?? '';
        $code  = preg_replace('/\D+/', '', normalize_digits(clean($_POST['code']  ?? '')));
        
        if (!$phoneIntl) {
            header('Location: ?step=phone'); exit;
        }
        
        $row = DB::fetch(
            'SELECT * FROM otp_codes WHERE phone = ? AND used = 0 AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1',
            [$phoneIntl]
        );
        
        if ($row && password_verify($code, $row['code'])) {
            swapin_debug_log('otp-verify-success', [
                'phone' => sms_mask_phone($phoneIntl),
            ]);
            if (DB::query('UPDATE otp_codes SET used = 1 WHERE id = ? AND used = 0 AND expires_at > NOW()', [$row['id']])->rowCount() !== 1) {
                $_SESSION['auth_error'] = 'کد نامعتبر یا منقضی شده است.';
                header('Location: ?step=phone', true, 303);
                exit;
            }
            
            $user = DB::fetch('SELECT id, name, city, phone_verified_at, is_active FROM users WHERE phone = ? LIMIT 1', [$phoneIntl]);
            if ($user && (int)$user['is_active'] !== 1) {
                swapin_debug_log('otp-login-inactive-account', [
                    'phone' => sms_mask_phone($phoneIntl),
                ]);
                $error = 'حساب کاربری شما غیرفعال شده است. برای پیگیری با پشتیبانی تماس بگیرید.';
            } elseif ($user) {
                if (empty($user['phone_verified_at'])) {
                    DB::update('users', [
                        'phone_verified_at' => date('Y-m-d H:i:s'),
                    ], 'id = ?', [(int)$user['id']]);
                }
                $_SESSION['auth_via_phone_otp'] = true;
                login_user((int)$user['id'], ($_POST['link_current_session'] ?? '') === '1');
                device_after_login((int)$user['id'], $rememberChoice && ($_POST['remember_device'] ?? '') === '1');
                unset($_SESSION['otp_phone_raw'], $_SESSION['otp_phone_intl'], $_SESSION['last_otp_send']);
                $dest = $redir ? APP_URL . $redir : APP_URL . '/';
                if (!user_profile_is_complete($user)) {
                    $dest = APP_URL . '/auth/complete-name' . ($redir ? '?redirect=' . urlencode($redir) : '');
                }
                header('Location: ' . $dest); exit;
            } else {
                $uid = register_phone_user($phoneIntl);
                $_SESSION['auth_via_phone_otp'] = true;
                login_user($uid, ($_POST['link_current_session'] ?? '') === '1');
                device_after_login($uid, $rememberChoice && ($_POST['remember_device'] ?? '') === '1');
                notify_profile_completion($uid);
                unset($_SESSION['otp_phone_raw'], $_SESSION['otp_phone_intl'], $_SESSION['last_otp_send']);
                $dest = APP_URL . '/auth/complete-name' . ($redir ? '?redirect=' . urlencode($redir) : '');
                header('Location: ' . $dest); exit;
            }
        } else {
            swapin_debug_log('otp-verify-failed', [
                'phone' => sms_mask_phone($phoneIntl),
                'has_active_row' => (bool) $row,
                'code_length' => strlen($code),
            ]);
            $error = 'کد نامعتبر یا منقضی شده است. لطفاً دوباره تلاش کنید.';
        }
    }
}

render_head('ورود / ثبت‌نام | سواَپین', 'ورود یا ثبت‌نام در سواَپین با شماره تلفن', [
    'canonical' => APP_URL . '/auth/login',
    'robots'    => 'noindex, follow',
]);
render_navbar(null);
?>

<main class="auth-login-page">
  <div class="container-sm auth-login-container">
    <div class="card auth-login-card">
        <div class="card-body auth-login-card__body">

          <div class="text-center auth-login-heading">
            <img src="<?= LOGO_URL ?>" alt="<?= APP_NAME ?>" class="brand-logo auth-login-logo">
            <h2>ورود / ثبت‌نام</h2>
            <p class="auth-login-description">
              <?php if ($step === 'phone'): ?>
              شماره تلفن خود را وارد کنید
              <?php else: ?>
              کد تأیید را وارد کنید
              <?php endif; ?>
            </p>
          </div>

          <?php if ($error): ?>
          <div class="alert alert-danger mb-6" role="alert">
            <i class="bi bi-exclamation-circle"></i> 
            <?php if (strpos($error, 'کد تأیید شما:') !== false): ?>
            <!-- Allow HTML for dev OTP display message -->
            <?= $error ?>
            <?php else: ?>
            <?= h($error) ?>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <div class="auth-login-content">
          <?php if ($step === 'phone'): ?>
          <!-- Phone Entry -->
          <?php if ($rememberEnabled && device_present() && empty($_SESSION['remembered_uid']) && !isset($_GET['reauth'])): ?>
          <form method="post" class="device-resume">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-primary w-100" name="action" value="resume_device">ادامه روی این دستگاه</button>
          </form>
          <?php elseif (!empty($_SESSION['remembered_uid'])): ?>
          <p role="status">برای دسترسی کامل، دوباره وارد شوید.</p>
          <?php endif; ?>
          <form method="POST" id="phoneForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="send_otp">
            <div class="form-group">
              <label class="form-label" for="login-phone">شماره تلفن</label>
              <input type="tel" id="login-phone" class="form-control login-input-tall" name="phone" placeholder="09123456789"
                     autocomplete="tel" inputmode="numeric" maxlength="11" pattern="09[0-9]{9}" required
                     <?= $rememberEnabled && device_present() ? '' : 'autofocus' ?>
                     value="<?= isset($_POST['phone']) ? h($_POST['phone']) : '' ?>"
                     >
            </div>
            <button type="submit" class="btn btn-primary w-100 btn-lg" id="sendBtn">ارسال کد</button>
            <?php if ($rememberEnabled): ?>
            <label class="device-choice">
              <input id="rememberDevice" type="checkbox" name="remember_device" value="1" autocomplete="off">
              <span>مرا در این دستگاه به خاطر بسپار</span>
            </label>
            <?php endif; ?>
          </form>

          <?php if ($googleClientId !== ''): ?>
          <div style="display:flex;align-items:center;gap:12px;margin:20px 0;">
            <span style="flex:1;height:1px;background:var(--border);"></span>
            <span style="color:var(--text-muted);font-size:.92rem;">یا</span>
            <span style="flex:1;height:1px;background:var(--border);"></span>
          </div>

          <form method="POST" action="<?= APP_URL ?>/auth/google-login" id="googleLoginForm">
            <?= csrf_field() ?>
            <?php if ($redir): ?>
            <input type="hidden" name="redirect" value="<?= h($redir) ?>">
            <?php endif; ?>
            <input type="hidden" name="credential" id="googleCredentialInput" value="">
            <input type="hidden" name="remember_device" value="0">
          </form>

          <button type="button" class="btn btn-lg w-100 auth-login-google" id="googleSigninTrigger">
            <svg class="google-logo" width="18" height="18" viewBox="0 0 48 48" aria-hidden="true" focusable="false" style="flex-shrink:0">
              <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
              <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
              <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
              <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
            </svg>
            <span>ورود با گوگل</span>
          </button>

          <div id="googleWidgetFallback" style="display:none;justify-content:center;margin-top:12px;"></div>
          <?php endif; ?>
          <?php elseif ($step === 'otp'): ?>
          <!-- OTP Entry -->
          <form method="POST" id="otpForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="verify_otp">
            <?php if ($rememberChoice): ?>
            <input type="hidden" name="remember_device" value="1">
            <?php endif; ?>
            <input type="hidden" name="code" value="">
            <div class="form-group">
              <label class="form-label" id="login-otp-label">کد تأیید</label>
              <div class="otp-group" data-target="code" data-mode="digits" id="loginOtpGroup" role="group" aria-labelledby="login-otp-label">
                <?php for ($i = 0; $i < 6; $i++): ?>
                  <input
                    type="text"
                    class="otp-group__digit"
                    maxlength="1"
                    inputmode="numeric"
                    pattern="[0-9]"
                    aria-label="رقم <?= ($i + 1) ?>"
                    autocomplete="<?= $i === 0 ? 'one-time-code' : 'off' ?>"
                    <?php if ($i === 0) echo 'autofocus'; ?>
                  >
                <?php endfor; ?>
              </div>
              <p class="form-hint text-center mt-4">
                کد ۶ رقمی به <strong><?= h($phone) ?></strong> ارسال شد
              </p>
            </div>
            <button type="submit" class="btn btn-primary w-100 btn-lg">تأیید و ادامه</button>
            <p class="text-center fs-sm mt-6" style="color:var(--text-muted)" id="resendArea">
              دریافت نکردید؟
              <a href="?step=phone<?= $redir ? '&redirect=' . urlencode($redir) : '' ?>" id="resendLink">ارسال مجدد کد</a>
            </p>
          </form>
          <?php endif; ?>
          </div>

      </div>
    </div>
  </div>
</main>

<?php if ($googleClientId !== '' && $step === 'phone'): ?>
<script src="https://accounts.google.com/gsi/client" async defer></script>
<?php endif; ?>
<script>
<?php if ($step === 'otp' && isset($_SESSION['last_otp_send'])): ?>
    let cooldownSeconds = <?= OTP_COOLDOWN_SECONDS - (time() - (int)$_SESSION['last_otp_send']) ?>;
    const resendLink = document.getElementById('resendLink');
    const resendArea = document.getElementById('resendArea');

    function updateCooldown() {
        if (cooldownSeconds <= 0) {
            resendLink.textContent = 'ارسال مجدد کد';
            resendLink.style.pointerEvents = 'auto';
            resendLink.style.opacity = '1';
            resendLink.style.color = 'var(--primary)';
            return;
        }

        resendLink.textContent = `ارسال مجدد (${cooldownSeconds} ثانیه)`;
        resendLink.style.pointerEvents = 'none';
        resendLink.style.opacity = '0.6';
        cooldownSeconds--;
        setTimeout(updateCooldown, 1000);
    }

    updateCooldown();
<?php endif; ?>

    function normalizeDigits(value) {
        return value.replace(/[۰-۹٠-٩]/g, function (digit) {
            const map = {
                '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4',
                '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
                '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4',
                '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9'
            };
            return map[digit] || digit;
        });
    }

    const phoneInput = document.querySelector('input[name="phone"]');
    const otpGroup = document.getElementById('loginOtpGroup');

    // Login viewport: some keyboards resize both viewports, others only the visual one.
    let loginFrame = 0;
    function syncLoginKeyboard() {
        cancelAnimationFrame(loginFrame);
        loginFrame = requestAnimationFrame(positionLoginControls);
    }
    function positionLoginControls() {
        const viewport = window.visualViewport;
        const active = document.activeElement;
        const form = active?.closest('#phoneForm, #otpForm');
        const mobile = matchMedia('(max-width: 991px)').matches;
        const height = viewport?.height ?? innerHeight;
        const offset = viewport?.offsetTop ?? 0;
        const editing = mobile && form && active.matches('input:not([type="hidden"])');
        const keyboard = editing && (innerHeight - height > 120 || height < 510);
        document.body.classList.toggle('auth-login-keyboard-open', !!keyboard);
        // A tall layout viewport may otherwise have no scroll range above the keyboard.
        const page = document.querySelector('.auth-login-page');
        page.style.paddingBottom = keyboard ? Math.max(0, innerHeight - height) + 'px' : '';
        if (!editing || viewport?.scale > 1) return;

        const field = (otpGroup || phoneInput).getBoundingClientRect();
        const label = form.querySelector('.form-label').getBoundingClientRect();
        const submit = form.querySelector('button[type="submit"]').getBoundingClientRect();
        const top = Math.max(offset, document.querySelector('.navbar-top')?.getBoundingClientRect().bottom || 0) + 8;
        let bottom = offset + height - 10;
        for (const element of document.querySelectorAll('.mobile-bottom-nav, #support-widget-toggle')) {
            if (getComputedStyle(element).visibility === 'visible' && element.getClientRects().length) {
                bottom = Math.min(bottom, element.getBoundingClientRect().top - 10);
            }
        }
        const secondary = document.querySelector('#googleSigninTrigger, #resendArea')?.getBoundingClientRect();
        const start = submit.bottom - label.top <= bottom - top ? label.top : field.top;
        const end = secondary && secondary.bottom - start <= bottom - top ? secondary.bottom : submit.bottom;
        const delta = Math.min(start - top, Math.max(0, end - bottom));
        if (Math.abs(delta) > 1) window.scrollBy({top: delta, behavior: 'instant'});
    }
    document.addEventListener('focusin', syncLoginKeyboard);
    document.addEventListener('focusout', () => setTimeout(syncLoginKeyboard, 80));
    window.addEventListener('resize', syncLoginKeyboard);
    window.addEventListener('pageshow', syncLoginKeyboard);
    window.visualViewport?.addEventListener('resize', syncLoginKeyboard);
    document.fonts.ready.then(syncLoginKeyboard);
    syncLoginKeyboard();

    if (phoneInput) {
        phoneInput.addEventListener('input', function () {
            this.value = normalizeDigits(this.value).replace(/\D+/g, '').slice(0, 11);
        });
    }

    function showLoginError(message) {
        let errorBox = document.querySelector('.alert.alert-danger');
        if (!errorBox) {
            errorBox = document.createElement('div');
            errorBox.className = 'alert alert-danger mb-6';
            errorBox.setAttribute('role', 'alert');
            const target = document.querySelector('.auth-login-heading');
            if (target && target.parentNode) {
                target.insertAdjacentElement('afterend', errorBox);
            }
        }
        errorBox.innerHTML = '<i class="bi bi-exclamation-circle"></i> ' + message;
        // Shake OTP group if shown
        if (otpGroup) otpGroup.dispatchEvent(new CustomEvent('otp-shake'));
    }

    let googleSigninReady = false;

    function setGoogleSigninReady(isReady) {
        const trigger = document.getElementById('googleSigninTrigger');
        if (!trigger) {
            return;
        }
        trigger.disabled = !isReady;
        trigger.style.opacity = isReady ? '1' : '0.75';
        trigger.style.cursor = isReady ? 'pointer' : 'wait';
    }

    function handleGoogleCredential(response) {
        const credentialInput = document.getElementById('googleCredentialInput');
        const googleForm = document.getElementById('googleLoginForm');

        if (!credentialInput || !googleForm || !response || !response.credential) {
            showLoginError('ورود با گوگل کامل نشد. لطفاً دوباره تلاش کنید.');
            return;
        }

        credentialInput.value = response.credential;
        googleForm.elements.remember_device.value = document.getElementById('rememberDevice')?.checked ? '1' : '0';
        googleForm.submit();
    }

    function initGoogleSignin(attempt = 0) {
        if (googleSigninReady) {
            return true;
        }

        if (!(window.google && google.accounts && google.accounts.id)) {
            if (attempt < 12) {
                window.setTimeout(function () {
                    initGoogleSignin(attempt + 1);
                }, 400);
            }
            return false;
        }

        google.accounts.id.initialize({
            client_id: '<?= h($googleClientId) ?>',
            callback: handleGoogleCredential,
            auto_select: false,
            itp_support: true,
            cancel_on_tap_outside: false
        });

        const fallback = document.getElementById('googleWidgetFallback');
        if (fallback) {
            fallback.innerHTML = '';
            google.accounts.id.renderButton(fallback, {
                type: 'standard',
                theme: 'outline',
                size: 'large',
                shape: 'pill',
                text: 'signin_with',
                logo_alignment: 'right',
                width: 340
            });
        }

        googleSigninReady = true;
        setGoogleSigninReady(true);
        return true;
    }

    const googleSigninTrigger = document.getElementById('googleSigninTrigger');
    if (googleSigninTrigger) {
        setGoogleSigninReady(false);
        googleSigninTrigger.addEventListener('click', function () {
            if (!initGoogleSignin()) {
                showLoginError('دکمه گوگل هنوز آماده نشده است. چند ثانیه دیگر دوباره تلاش کنید.');
                return;
            }

            const fallback = document.getElementById('googleWidgetFallback');
            if (fallback) {
                fallback.style.display = 'flex';
            }

            try {
                google.accounts.id.prompt(function (notification) {
                    if (!notification) {
                        return;
                    }
                    if (
                        (typeof notification.isNotDisplayed === 'function' && notification.isNotDisplayed()) ||
                        (typeof notification.isSkippedMoment === 'function' && notification.isSkippedMoment())
                    ) {
                        if (fallback) {
                            fallback.style.display = 'flex';
                        }
                    }
                });
            } catch (error) {
                if (fallback) {
                    fallback.style.display = 'flex';
                }
            }
        });

        initGoogleSignin();
    }

    window.handleGoogleCredential = handleGoogleCredential;
</script>

<?php render_footer(); ?>
