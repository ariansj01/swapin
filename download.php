<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

$user = auth_user();

$directApkUrl = APP_URL . '/downloads/swaapin.apk';
// فایل APK در ریپو نگه‌داری نمی‌شود (به‌صورت دستی روی سرور آپلود می‌شود).
// اگر فایل موجود نباشد، کارت «دانلود مستقیم» رندر نمی‌شود تا هیچ لینک مستقیمی به ۴۰۴ نرود.
$apkAvailable = is_file(__DIR__ . '/downloads/swaapin.apk');
$bazaarUrl    = 'https://cafebazaar.ir/app/ir.swaapin.mobile';

render_head(
    'دانلود برنامه سواپین',
    'روش‌های نصب اپلیکیشن سواپین را ببینید و نسخه متناسب با دستگاهتان را انتخاب کنید.',
    ['canonical' => APP_URL . '/app']
);
render_navbar($user);
?>

<main id="main-content" class="section-sm">
  <div class="container" style="max-width:920px">

    <div style="text-align:center;padding:var(--sp-6) 0 var(--sp-5)">
      <div style="display:inline-flex;align-items:center;justify-content:center;width:72px;height:72px;border-radius:20px;background:linear-gradient(135deg,var(--primary),var(--accent));margin-bottom:var(--sp-3)">
        <i class="bi bi-phone" style="font-size:2rem;color:#fff"></i>
      </div>
      <h1 style="font-size:1.75rem;margin:0 0 var(--sp-2)">دانلود اپلیکیشن سواپین</h1>
      <p style="color:var(--text-muted);line-height:1.8;margin:0">
        اپلیکیشن سواَپین را از هر روشی که راحت‌ترید نصب کنید؛ تجربه‌ای سریع‌تر و روان‌تر برای معاوضه کالا.
      </p>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:var(--sp-5)">

      <?php if ($apkAvailable): ?>
      <div class="card" style="text-align:center">
        <div class="card-body" style="padding:var(--sp-6)">
          <div style="font-size:2.25rem;color:var(--primary);margin-bottom:var(--sp-3)"><i class="bi bi-download"></i></div>
          <h2 style="font-size:1.1rem;margin:0 0 var(--sp-2)">دانلود مستقیم (APK)</h2>
          <p style="color:var(--text-muted);font-size:.9rem;line-height:1.9;min-height:56px">
            دریافت فایل نصبی اندروید به‌صورت مستقیم از سرور سواَپین، بدون نیاز به فروشگاه.
          </p>
          <a href="<?= h($directApkUrl) ?>" class="btn btn-primary w-100" download>
            <i class="bi bi-download"></i> دانلود مستقیم
          </a>
        </div>
      </div>
      <?php endif; ?>

      <div class="card" style="text-align:center">
        <div class="card-body" style="padding:var(--sp-6)">
          <div style="font-size:2.25rem;color:var(--accent);margin-bottom:var(--sp-3)"><i class="bi bi-google-play"></i></div>
          <h2 style="font-size:1.1rem;margin:0 0 var(--sp-2)">دانلود از کافه‌بازار</h2>
          <p style="color:var(--text-muted);font-size:.9rem;line-height:1.9;min-height:56px">
            نصب و بروزرسانی خودکار از طریق کافه‌بازار، مطمئن‌ترین راه نصب روی اندروید.
          </p>
          <a href="<?= h($bazaarUrl) ?>" class="btn btn-outline w-100" target="_blank" rel="noopener">
            <i class="bi bi-bag"></i> کافه‌بازار
          </a>
        </div>
      </div>

      <div class="card" style="text-align:center">
        <div class="card-body" style="padding:var(--sp-6)">
          <div style="font-size:2.25rem;color:var(--primary);margin-bottom:var(--sp-3)"><i class="bi bi-globe2"></i></div>
          <h2 style="font-size:1.1rem;margin:0 0 var(--sp-2)">نسخه وب (PWA)</h2>
          <p style="color:var(--text-muted);font-size:.9rem;line-height:1.9;min-height:56px">
            بدون دانلود فایل، سواَپین را مثل یک اپلیکیشن روی صفحه‌خانه نصب کنید.
          </p>
          <button type="button" class="btn btn-outline w-100" onclick="if(window.SwaapinPWA){SwaapinPWA.showInstallPrompt();}">
            <i class="bi bi-plus-square"></i> نصب نسخه وب
          </button>
        </div>
      </div>

    </div>

  </div>
</main>

<style>
.pwa-guide-overlay{position:fixed;inset:0;background:rgba(10,20,40,.55);display:flex;align-items:flex-end;justify-content:center;z-index:2000;opacity:0;transition:opacity .25s}
.pwa-guide-overlay.is-open{opacity:1}
.pwa-guide{width:100%;max-width:480px;background:var(--surface,#fff);border-radius:18px 18px 0 0;padding:var(--sp-5) var(--sp-5) calc(var(--sp-5) + env(safe-area-inset-bottom));box-shadow:0 -12px 40px rgba(10,20,40,.25);transform:translateY(24px);transition:transform .28s}
.pwa-guide-overlay.is-open .pwa-guide{transform:translateY(0)}
.pwa-guide__title{font-size:1.05rem;font-weight:700;margin:0 0 var(--sp-3);text-align:center}
.pwa-guide__steps{list-style:none;margin:0 0 var(--sp-4);padding:0;display:flex;flex-direction:column;gap:var(--sp-3)}
.pwa-guide__steps li{display:flex;align-items:flex-start;gap:var(--sp-3);line-height:1.8;font-size:.92rem}
.pwa-guide__steps i{color:var(--primary);font-size:1.15rem;margin-top:.15rem}
@media(min-width:576px){.pwa-guide-overlay{align-items:center}.pwa-guide{border-radius:18px}}
</style>

<script>
(function () {
  function platform() {
    return (window.SwaapinPlatform && window.SwaapinPlatform.getPlatform()) || 'other';
  }
  function guideSteps() {
    var pf = platform();
    if (pf === 'ios') {
      return {
        title: 'نصب سواپین روی آیفون',
        steps: [
          ['bi-share-fill', 'روی دکمهٔ اشتراک‌گذاری (Share) در پایین مرورگر بزنید.'],
          ['bi-plus-square', 'گزینهٔ «افزودن به صفحه اصلی» (Add to Home Screen) را انتخاب کنید.'],
          ['bi-check2-square', 'روی «افزودن» بزنید تا آیکون سواپین روی صفحه‌خانه بیاید.'],
        ],
      };
    }
    if (pf === 'android') {
      return {
        title: 'نصب سواپین روی اندروید',
        steps: [
          ['bi-three-dots-vertical', 'اگر در مرورگر داخلی هستید، صفحه را در کروم یا سامسونگ اینترنت باز کنید.'],
          ['bi-list', 'روی دکمهٔ منوی مرورگر (سه‌نقطه یا خط‌ها) بزنید.'],
          ['bi-plus-square', 'گزینهٔ «افزودن به صفحه اصلی» / «نصب برنامه» را بزنید.'],
        ],
      };
    }
    return {
      title: 'نصب سواپین روی رایانه',
      steps: [
        ['bi-browser-chrome', 'در کروم یا اِج، آیکون «نصب» را در نوار آدرس ببینید و بزنید.'],
        ['bi-three-dots-vertical', 'یا از منوی مرورگر گزینهٔ «نصب سواپین» را انتخاب کنید.'],
        ['bi-check2-square', 'پنجرهٔ تأیید را بزنید تا سواپین مثل یک برنامه باز شود.'],
      ],
    };
  }
  function showGuide(customTitle) {
    if (document.querySelector('.pwa-guide-overlay')) return;
    var data = guideSteps();
    var overlay = document.createElement('div');
    overlay.className = 'pwa-guide-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    var items = data.steps.map(function (s) {
      return '<li><i class="bi ' + s[0] + '"></i><span>' + s[1] + '</span></li>';
    }).join('');
    overlay.innerHTML =
      '<div class="pwa-guide">' +
        '<h2 class="pwa-guide__title">' + (customTitle || data.title) + '</h2>' +
        '<ul class="pwa-guide__steps">' + items + '</ul>' +
        '<button type="button" class="btn btn-primary w-100 pwa-guide__close">باشه، متوجه شدم</button>' +
      '</div>';
    document.body.appendChild(overlay);
    requestAnimationFrame(function () { overlay.classList.add('is-open'); });
    function close() {
      overlay.classList.remove('is-open');
      setTimeout(function () { overlay.remove(); }, 280);
    }
    overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
    overlay.querySelector('.pwa-guide__close').addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); }, { once: true });
  }

  function bind() {
    if (!window.SwaapinPWA || typeof window.SwaapinPWA.on !== 'function') return;
    window.SwaapinPWA.on('install:manual-instructions', function () { showGuide(); });
    window.SwaapinPWA.on('install:already-installed', function () {
      showGuide('سواپین همین حالا روی دستگاه شما نصب است');
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind, { once: true });
  } else {
    bind();
  }
})();
</script>

<?php render_footer(); ?>
