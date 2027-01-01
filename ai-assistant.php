<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

$user = auth_user();
$metaTitle = 'دستیار هوشمند سواَپین';
$metaDesc = 'دستیار هوشمند سواَپین با هوش مصنوعی در ثبت آگهی، پیدا کردن معاوضه مناسب، پاسخ به سوالات و کمک به تصمیم‌گیری کنارت است تا مبادله کالا سریع، دقیق و مطمئن باشد.';
$canonical = APP_URL . '/ai-assistant';
$ogImage = APP_URL . '/uploads/photo_6017098746631491339_w.jpg';

$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'WebPage',
    'name' => $metaTitle,
    'description' => $metaDesc,
    'url' => $canonical,
    'image' => $ogImage,
    'publisher' => [
        '@type' => 'Organization',
        'name' => APP_NAME,
        'logo' => [
            '@type' => 'ImageObject',
            'url' => LOGO_URL,
        ],
    ],
];

$faqJsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'FAQPage',
    'mainEntity' => [
        [
            '@type' => 'Question',
            'name' => 'آیا استفاده از دستیار هوشمند رایگان است؟',
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text' => 'بله، امکانات پایه دستیار هوشمند برای کاربران سواَپین رایگان است.',
            ],
        ],
        [
            '@type' => 'Question',
            'name' => 'آیا قیمت اعلام‌شده قطعی است؟',
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text' => 'خیر. قیمت ارائه‌شده یک برآورد هوشمند است و قیمت نهایی با توافق طرفین معامله مشخص می‌شود.',
            ],
        ],
        [
            '@type' => 'Question',
            'name' => 'آیا دستیار هوشمند برای همه دسته‌بندی‌ها قابل استفاده است؟',
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text' => 'بله، دستیار هوشمند از دسته‌بندی‌های مختلف کالا پشتیبانی می‌کند و برای هر کالا متناسب با اطلاعات ثبت‌شده پیشنهاد ارائه می‌دهد.',
            ],
        ],
    ],
];

render_head($metaTitle, $metaDesc, [
    'canonical' => $canonical,
    'og_image'  => $ogImage,
    'og_type'   => 'website',
    'json_ld'   => [$jsonLd, $faqJsonLd],
]);
render_navbar($user);
?>

<style>
/* ── افکت ظهور تدریجی عناصر با اسکرول ───────────────── */
.ai-reveal { opacity: 0; translate: 0 28px; transition: opacity .6s cubic-bezier(.22,.61,.36,1), translate .6s cubic-bezier(.22,.61,.36,1), transform .2s ease, box-shadow .2s ease; }
.ai-reveal.is-visible { opacity: 1; translate: none; }
.ai-feature-card { transition: transform .2s, box-shadow .2s; }
.ai-feature-card:hover { transform: translateY(-4px); box-shadow: 0 8px 24px rgba(10,37,64,.08); }

/* ── اسلایدر محوشونده کارت‌های «چه کارهایی» (فقط موبایل) ───────────────── */
.ai-fade-nav { display: none; }
.ai-fade-nav__btn {
  width: 34px; height: 34px; border-radius: 50%;
  border: 1px solid var(--border); background: #fff; color: var(--text-secondary);
  display: inline-flex; align-items: center; justify-content: center;
  font-size: .85rem; cursor: pointer;
  transition: background .15s, color .15s, border-color .15s;
}
.ai-fade-nav__btn:hover { background: var(--primary); color: #fff; border-color: var(--primary); }
.ai-fade-dots { display: inline-flex; align-items: center; gap: 6px; }
.ai-fade-dot {
  width: 7px; height: 7px; border-radius: 50%;
  background: var(--border); border: 0; padding: 0; cursor: pointer;
  transition: background .2s, width .2s;
}
.ai-fade-dot.is-active { background: var(--primary); width: 18px; border-radius: 4px; }

@media (max-width: 767px) {
  .ai-features-slider.is-mobile { grid-template-columns: 1fr !important; }
  .ai-features-slider.is-mobile .ai-feature-card {
    grid-area: 1 / 1;
    opacity: 0; visibility: hidden; pointer-events: none;
    transition: opacity .4s ease, visibility 0s linear .4s;
  }
  .ai-features-slider.is-mobile .ai-feature-card.is-active {
    opacity: 1; visibility: visible; pointer-events: auto;
    transition: opacity .4s ease;
  }
  .ai-fade-nav { display: flex; align-items: center; justify-content: center; gap: 14px; margin-top: 18px; }
}

/* ── رودمپ عمودی «چگونه استفاده کنیم؟» ───────────────── */
.ai-roadmap { position: relative; display: flex; flex-direction: column; }
.ai-roadmap__step { position: relative; padding: 0 68px 28px 0; }
.ai-roadmap__step::before {
  content: ''; position: absolute; top: 60px; bottom: 0; right: 27px; width: 2px;
  background: linear-gradient(180deg, rgba(26,107,74,.5), rgba(26,107,74,.06));
}
.ai-roadmap__step:last-child { padding-bottom: 0; }
.ai-roadmap__step:last-child::before { display: none; }
.ai-roadmap__node {
  position: absolute; top: 0; right: 0; width: 56px; height: 56px; border-radius: 50%;
  background: linear-gradient(135deg, var(--primary), var(--accent-dark));
  display: flex; align-items: center; justify-content: center;
  font-size: 1.5rem; font-weight: 700; color: #fff;
  box-shadow: 0 6px 16px rgba(10,37,64,.16);
}
.ai-roadmap__step.is-visible .ai-roadmap__node { animation: ai-node-pop .5s cubic-bezier(.22,.61,.36,1) both; }
@keyframes ai-node-pop { from { transform: scale(.5); opacity: 0; } to { transform: scale(1); opacity: 1; } }
.ai-roadmap__step h3 { font-size: 1.0625rem; margin: 4px 0 6px; font-weight: 700; }
.ai-roadmap__step p { color: var(--text-secondary); line-height: 1.9; margin: 0; font-size: .9375rem; }
</style>
<noscript><style>.ai-reveal { opacity: 1 !important; translate: none !important; }</style></noscript>

<main id="main-content" class="section-sm">
  <div class="container-md">

    <div style="text-align:center;padding:var(--sp-6) 0 var(--sp-4)">
      <div style="margin-bottom:var(--sp-5);display: flex;justify-content: center;">
        <img src="<?= h($ogImage) ?>" alt="دستیار هوشمند سواَپین" style="max-width:100%;width:640px;height:auto;border-radius:24px;box-shadow:0 12px 40px rgba(10,37,64,.12)">
      </div>
      <div style="display:inline-flex;align-items:center;justify-content:center;width:72px;height:72px;border-radius:50%;background:linear-gradient(135deg,var(--primary),var(--accent-dark));margin-bottom:var(--sp-5)">
        <i class="bi bi-stars" style="font-size:2rem;color:#fff"></i>
      </div>
      <h1 class="content-page-title" style="--desktop-title:2.25rem;background:linear-gradient(135deg,var(--primary),var(--accent-dark));-webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text">دستیار هوشمند سواَپین</h1>
      <p style="font-size:1.25rem;color:var(--text-secondary);max-width:640px;margin:0 auto;line-height:1.8;font-weight:500">
        معامله هوشمندتر با کمک هوش مصنوعی
      </p>
    </div>

    <div class="card mb-6">
      <div class="card-body" style="padding:var(--sp-8)">
        <p style="color:var(--text-secondary);line-height:2;margin:0;font-size:1.0625rem">
          دستیار هوشمند سواَپین با هوش مصنوعی، مبادله کالا را ساده‌تر، سریع‌تر و دقیق‌تر می‌کند. چه قصد ثبت کالا و ارزش‌گذاری داشته باشید و چه پیدا کردن گزینه مناسب معاوضه، در تمام مراحل کنار شماست.
        </p>
      </div>
    </div>

    <div class="card mb-6">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.5rem;margin-bottom:var(--sp-6);text-align:center">
          دستیار هوشمند سواَپین چه کارهایی انجام می‌دهد؟
        </h2>
        <div class="ai-features-slider" data-fade-slider style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:var(--sp-5)">
          <?php
          $features = [
            [
              'icon'  => 'bi-tag-fill',
              'color' => 'primary',
              'title' => 'تحلیل کالا برای معامله بهتر',
              'desc'  => 'با بررسی نوع، برند، مدل و وضعیت کالا کمکت می‌کند معامله‌ی منطقی‌تری انجام دهی. برای برآورد قیمت، به <a href="' . APP_URL . '/valuation">صفحه قیمت‌گذاری هوشمند کالا</a> سر بزن.',
            ],
            [
              'icon'  => 'bi-arrow-left-right',
              'color' => 'accent-dark',
              'title' => 'پیشنهاد بهترین گزینه‌های معاوضه',
              'desc'  => 'اگر نمی‌دانی کالایت با چه چیزی ارزش مبادله دارد، پیشنهادهایی متناسب با ارزش و دسته‌بندی کالا ارائه می‌دهد تا گزینه مناسب را سریع‌تر پیدا کنی.',
            ],
            [
              'icon'  => 'bi-chat-dots-fill',
              'color' => 'info',
              'title' => 'پاسخ به سوالات شما',
              'desc'  => 'از ثبت کالا و ارسال پیشنهاد معاوضه تا قوانین و نکات معاملات، سوالاتت را بپرس و در کمترین زمان پاسخ بگیر.',
            ],
            [
              'icon'  => 'bi-clipboard-check-fill',
              'color' => 'success',
              'title' => 'راهنمای ثبت کالا',
              'desc'  => 'در انتخاب عنوان، توضیحات، دسته‌بندی و مشخصات کالا راهنماییت می‌کند تا آگهی‌ات بیشتر دیده شود.',
            ],
          ];
          foreach ($features as $f):
          ?>
          <div class="ai-feature-card" style="background:var(--bg);border-radius:20px;padding:var(--sp-5);border:1px solid var(--border)">
            <div style="width:56px;height:56px;border-radius:16px;background:rgba(26,107,74,.08);display:flex;align-items:center;justify-content:center;margin-bottom:var(--sp-4)">
              <i class="bi <?= $f['icon'] ?>" style="font-size:1.5rem;color:var(--<?= $f['color'] ?>)"></i>
            </div>
            <h3 style="font-size:1.125rem;margin:0 0 var(--sp-3);font-weight:700"><?= $f['title'] ?></h3>
            <p style="color:var(--text-secondary);line-height:1.8;margin:0;font-size:.9375rem"><?= $f['desc'] ?></p>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="card mb-6" style="border-right:4px solid var(--primary)">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.375rem;margin-bottom:var(--sp-5)">
          <i class="bi bi-lightbulb-fill" style="color:var(--primary)"></i> چرا از دستیار هوشمند سواَپین استفاده کنیم؟
        </h2>
        <div data-reveal-group style="display:flex;flex-direction:column;gap:var(--sp-3)">
          <?php
          $benefits = [
            'صرفه‌جویی در زمان',
            'تحلیل سریع کالا برای معامله بهتر',
            'پیشنهادهای هوشمند و متناسب با نیاز شما',
            'کاهش احتمال قیمت‌گذاری نادرست',
            'راهنمایی در تمام مراحل مبادله',
            'تجربه کاربری ساده و هوشمند',
          ];
          foreach ($benefits as $b):
          ?>
          <div class="ai-reveal" style="display:flex;gap:var(--sp-3);align-items:flex-start;padding:var(--sp-3) var(--sp-4);background:var(--bg);border-radius:12px">
            <i class="bi bi-check-circle-fill" style="color:var(--success);font-size:1.25rem;flex-shrink:0;margin-top:2px"></i>
            <span style="color:var(--text-secondary);font-weight:500;line-height:1.7"><?= $b ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="card mb-6">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.375rem;margin-bottom:var(--sp-6)">
          <i class="bi bi-list-stars" style="color:var(--accent-dark)"></i> چگونه از دستیار هوشمند استفاده کنیم؟
        </h2>
        <div class="ai-roadmap" data-reveal-group>
          <?php
          $guestLimit = ai_limit('CHAT_GUEST', 4);
          $steps = [
            ['num' => '۱', 'title' => 'باز کردن دستیار هوشمند', 'desc' => 'وارد بخش «دستیار هوشمند» شوید — بدون نیاز به ورود؛ مهمان تا ' . fmt_num($guestLimit) . ' پیام رایگان دارد.'],
            ['num' => '۲', 'title' => 'ثبت سوال یا اطلاعات', 'desc' => 'سوال خود را بنویسید یا اطلاعات کالای خود را وارد کنید.'],
            ['num' => '۳', 'title' => 'دریافت پیشنهادها', 'desc' => 'پیشنهادها و راهنمایی‌های هوشمند را دریافت کنید.'],
            ['num' => '۴', 'title' => 'ورود برای گفتگوی نامحدود', 'desc' => 'برای ادامهٔ گفتگو و دسترسی نامحدود، وارد حساب کاربری شوید.'],
            ['num' => '۵', 'title' => 'انجام معامله مطمئن', 'desc' => 'با اطمینان بیشتری معامله خود را انجام دهید.'],
          ];
          foreach ($steps as $s):
          ?>
          <div class="ai-roadmap__step ai-reveal">
            <div class="ai-roadmap__node"><?= $s['num'] ?></div>
            <h3><?= $s['title'] ?></h3>
            <p><?= $s['desc'] ?></p>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="card mb-6" style="background:linear-gradient(135deg,rgba(26,107,74,.04),rgba(59,130,108,.06));border:1px solid rgba(26,107,74,.12)">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.375rem;margin-bottom:var(--sp-4);text-align:center">
          جمع‌بندی
        </h2>
        <p style="color:var(--text-secondary);line-height:2;margin-bottom:var(--sp-4);font-size:1.0625rem;text-align:center">
          دستیار هوشمند سواَپین مبادله کالا را سریع‌تر، دقیق‌تر و مطمئن‌تر می‌کند تا با اطلاعات بیشتر و اطمینان بالاتر معاوضه کنید.
        </p>
        <p style="color:var(--text-secondary);line-height:2;margin:0;font-size:1.0625rem;text-align:center;font-weight:600">
          همین حالا مبادله‌ای هوشمند را تجربه کنید.
        </p>
        <div style="text-align:center;margin-top:var(--sp-6)">
          <a href="<?= APP_URL ?>/ai/chat" class="btn btn-primary btn-lg" style="max-width:100%;white-space:normal;text-align:center;padding:var(--sp-3) var(--sp-4);border-radius:var(--radius-lg)">
            <i class="bi bi-stars"></i> شروع استفاده از دستیار هوشمند
          </a>
        </div>
      </div>
    </div>

    <div class="card mb-8" id="faq">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.375rem;margin-bottom:var(--sp-6);text-align:center">
          <i class="bi bi-question-circle-fill" style="color:var(--info)"></i> سوالات متداول
        </h2>
        <div style="max-width:800px;margin:0 auto;display:flex;flex-direction:column;gap:var(--sp-3)">
          <?php
          $faqs = [
            [
              'q' => 'آیا استفاده از دستیار هوشمند رایگان است؟',
              'a' => 'بله، امکانات پایه دستیار هوشمند برای کاربران سواَپین رایگان است.',
            ],
            [
              'q' => 'آیا قیمت اعلام‌شده قطعی است؟',
              'a' => 'خیر. قیمت ارائه‌شده یک برآورد هوشمند است و قیمت نهایی با توافق طرفین معامله مشخص می‌شود.',
            ],
            [
              'q' => 'آیا دستیار هوشمند برای همه دسته‌بندی‌ها قابل استفاده است؟',
              'a' => 'بله، دستیار هوشمند از دسته‌بندی‌های مختلف کالا پشتیبانی می‌کند و برای هر کالا متناسب با اطلاعات ثبت‌شده پیشنهاد ارائه می‌دهد.',
            ],
          ];
          foreach ($faqs as $i => $faq):
              $itemId = 'faq-item-' . ($i + 1);
              $btnId  = 'faq-btn-' . ($i + 1);
              $panelId = 'faq-panel-' . ($i + 1);
          ?>
          <div class="faq-item" id="<?= $itemId ?>" style="border:1px solid var(--border);border-radius:16px;overflow:hidden;background:#fff;transition:box-shadow .2s">
            <button
              type="button"
              class="faq-toggle"
              id="<?= $btnId ?>"
              aria-expanded="false"
              aria-controls="<?= $panelId ?>"
              onclick="toggleFaq('<?= $itemId ?>','<?= $btnId ?>','<?= $panelId ?>')"
              style="width:100%;padding:var(--sp-4) var(--sp-5);border:0;background:none;display:flex;align-items:center;justify-content:space-between;gap:var(--sp-3);cursor:pointer;font:inherit;text-align:right"
            >
              <span style="font-weight:600;font-size:1rem;color:var(--text)"><?= h($faq['q']) ?></span>
              <i class="bi bi-chevron-down faq-icon" style="font-size:1.125rem;color:var(--text-muted);flex-shrink:0;transition:transform .25s ease"></i>
            </button>
            <div
              id="<?= $panelId ?>"
              role="region"
              aria-labelledby="<?= $btnId ?>"
              class="faq-panel"
              style="max-height:0;overflow:hidden;transition:max-height .3s ease,padding .3s ease"
            >
              <div style="padding:0 var(--sp-5) var(--sp-5);color:var(--text-secondary);line-height:1.9;font-size:.9375rem">
                <?= h($faq['a']) ?>
              </div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

  </div>
</main>

<script>
function toggleFaq(itemId, btnId, panelId) {
  const item  = document.getElementById(itemId);
  const btn   = document.getElementById(btnId);
  const panel = document.getElementById(panelId);
  const icon  = btn.querySelector('.faq-icon');
  const expanded = btn.getAttribute('aria-expanded') === 'true';

  if (expanded) {
    btn.setAttribute('aria-expanded', 'false');
    panel.style.maxHeight = panel.scrollHeight + 'px';
    requestAnimationFrame(() => {
      panel.style.maxHeight = '0';
    });
    item.style.boxShadow = '';
    if (icon) icon.style.transform = 'rotate(0deg)';
  } else {
    btn.setAttribute('aria-expanded', 'true');
    panel.style.maxHeight = panel.scrollHeight + 'px';
    item.style.boxShadow = '0 4px 16px rgba(10,37,64,.06)';
    if (icon) icon.style.transform = 'rotate(180deg)';
    panel.addEventListener('transitionend', function handler() {
      if (btn.getAttribute('aria-expanded') === 'true') {
        panel.style.maxHeight = 'none';
      }
      panel.removeEventListener('transitionend', handler);
    });
  }
}
</script>

<script>
/* ── ظهور تدریجی کارت‌ها و مراحل با اسکرول ───────────────── */
(function () {
  var reveal = function (el, delay) {
    el.style.transitionDelay = delay + 'ms';
    el.classList.add('is-visible');
  };

  if (!('IntersectionObserver' in window)) {
    document.querySelectorAll('.ai-reveal').forEach(function (el) { el.classList.add('is-visible'); });
    return;
  }

  var io = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      var kids = entry.target.querySelectorAll('.ai-reveal');
      kids.forEach(function (el, i) { reveal(el, i * 130); });
      io.unobserve(entry.target);
    });
  }, { threshold: 0.15, rootMargin: '0px 0px -50px 0px' });

  document.querySelectorAll('[data-reveal-group]').forEach(function (g) { io.observe(g); });
})();
</script>

<script>
/* ── اسلایدر محوشونده کارت‌های «چه کارهایی» (فقط موبایل، خودکار) ───────────────── */
(function () {
  var mq = window.matchMedia('(max-width: 767px)');

  document.querySelectorAll('.ai-features-slider').forEach(function (slider) {
    var slides = Array.prototype.slice.call(slider.querySelectorAll('.ai-feature-card'));
    if (slides.length < 2) return;

    var nav = document.createElement('div');
    nav.className = 'ai-fade-nav';
    var prevBtn = document.createElement('button');
    prevBtn.type = 'button';
    prevBtn.className = 'ai-fade-nav__btn';
    prevBtn.setAttribute('aria-label', 'قبلی');
    prevBtn.innerHTML = '<i class="bi bi-chevron-right"></i>';
    var nextBtn = document.createElement('button');
    nextBtn.type = 'button';
    nextBtn.className = 'ai-fade-nav__btn';
    nextBtn.setAttribute('aria-label', 'بعدی');
    nextBtn.innerHTML = '<i class="bi bi-chevron-left"></i>';
    var dotsWrap = document.createElement('div');
    dotsWrap.className = 'ai-fade-dots';
    nav.appendChild(prevBtn);
    nav.appendChild(dotsWrap);
    nav.appendChild(nextBtn);
    slider.parentNode.insertBefore(nav, slider.nextSibling);

    var dots = slides.map(function (s, i) {
      var d = document.createElement('button');
      d.type = 'button';
      d.className = 'ai-fade-dot';
      d.setAttribute('aria-label', 'رفتن به کارت ' + (i + 1));
      d.addEventListener('click', function () { go(i); startAuto(); });
      dotsWrap.appendChild(d);
      return d;
    });

    var idx = 0;
    var timer = null;

    function render() {
      slides.forEach(function (s, i) { s.classList.toggle('is-active', i === idx); });
      dots.forEach(function (d, i) { d.classList.toggle('is-active', i === idx); });
    }
    function go(i) { idx = (i + slides.length) % slides.length; render(); }
    function stopAuto() { if (timer) { clearInterval(timer); timer = null; } }
    function startAuto() {
      stopAuto();
      if (!mq.matches) return;
      timer = setInterval(function () { if (!document.hidden) { go(idx + 1); } }, 4000);
    }

    prevBtn.addEventListener('click', function () { go(idx - 1); startAuto(); });
    nextBtn.addEventListener('click', function () { go(idx + 1); startAuto(); });

    function onMq() {
      if (mq.matches) {
        slider.classList.add('is-mobile');
        idx = 0;
        render();
        startAuto();
      } else {
        stopAuto();
        slider.classList.remove('is-mobile');
        slides.forEach(function (s) { s.classList.remove('is-active'); });
        dots.forEach(function (d) { d.classList.remove('is-active'); });
      }
    }
    if (mq.addEventListener) { mq.addEventListener('change', onMq); }
    else if (mq.addListener) { mq.addListener(onMq); }
    onMq();
  });
})();
</script>

<?php render_footer(); ?>
