<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

$user = auth_user();

$metaTitle = 'سواپین چگونه کار می‌کند؟ | راهنمای مبادله کالا و پیشنهاد معاوضه';
$metaDesc  = 'در این راهنما مرحله‌به‌مرحله می‌بینید سواپین چگونه کار می‌کند: ثبت آگهی، پیدا کردن کالای دلخواه، فرستادن پیشنهاد مبادله و ادامه دادن معامله در اتاق امن.';
$canonical = APP_URL . '/how-swapin-works';

$jsonLd = [
    '@context'    => 'https://schema.org',
    '@type'       => 'WebPage',
    'name'        => $metaTitle,
    'description' => $metaDesc,
    'url'         => $canonical,
    'publisher'   => [
        '@type' => 'Organization',
        'name'  => APP_NAME,
        'logo'  => ['@type' => 'ImageObject', 'url' => LOGO_URL],
    ],
];

$faqs = [
    [
        'q' => 'اگر ارزش دو کالا یکسان نباشد چه می‌شود؟',
        'a' => 'اگر هر دو طرف روی مبلغ اختلاف توافق کنند، مابه‌التفاوت را در اتاق امن تسویه می‌کنند. اگر اختلافی نباشد، این مرحله رد می‌شود.',
    ],
    [
        'q' => 'چطور کالا را به طرف مقابل تحویل بدهم؟',
        'a' => 'روش تحویل را با هم مشخص می‌کنید. اگر ارسال با پست، وجود دارد، کد رهگیری را در اتاق معامله ثبت می‌کنید.',
    ],
    [
        'q' => 'از کجا بفهمم معامله تمام شده است؟',
        'a' => 'وضعیت معامله را در اتاق امن ببینید. بعد از دریافت کالا، تأیید کنید. امتیاز دادن به طرف مقابل اختیاری است.',
    ],
];

$faqJsonLd = [
    '@context'   => 'https://schema.org',
    '@type'      => 'FAQPage',
    'mainEntity' => array_map(function ($f) {
        return [
            '@type'          => 'Question',
            'name'           => $f['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']],
        ];
    }, $faqs),
];

render_head($metaTitle, $metaDesc, [
    'canonical' => $canonical,
    'json_ld'   => [$jsonLd, $faqJsonLd],
]);
render_navbar($user);
?>
<style>
/* ── صفحه «سواپین چگونه کار می‌کند» ─────────────────────────────────── */
.howx-page {
  --howx-navy: #0E1B3A;
  --howx-navy-2: #16294F;
  --howx-blue: #0066FF;
  --howx-orange: #FF6600;
  --howx-soft: #F1F5F9;
  --howx-line: #E2E8F0;
  background: #fff;
  color: var(--text-primary);
  padding-bottom: var(--sp-12);
}
.howx-wrap { max-width: 1180px; margin: 0 auto; padding: 0 var(--sp-5); }

/* ── Hero ─────────────────────────────────────────────────────────── */
.howx-hero-wrap { background: linear-gradient(180deg, #F1F5FF 0%, #FFFFFF 78%); }
.howx-hero {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.05fr);
  gap: clamp(24px, 4vw, 64px);
  align-items: center;
  padding: clamp(30px, 5vw, 66px) 0 clamp(24px, 3vw, 44px);
}
.howx-hero__badge {
  display: inline-flex; align-items: center; gap: 8px;
  background: #FEF3C7; border: 1px solid #FCD34D; color: #92400E;
  font-size: .8rem; font-weight: 700; border-radius: 999px; padding: 6px 14px;
}
.howx-hero__badge i { font-size: .95rem; }
.howx-hero h1 {
  font-size: clamp(1.75rem, 3.7vw, 2.75rem);
  line-height: 1.42; margin: 18px 0 16px; font-weight: 800; color: var(--howx-navy);
  letter-spacing: -.5px;
}
.howx-hero h1 span { color: var(--howx-blue); display: block; }
.howx-hero__lead {
  font-size: 1.0625rem; line-height: 2; color: var(--text-secondary);
  margin: 0 0 26px; max-width: 46ch;
}
.howx-hero__actions { display: flex; gap: 12px; flex-wrap: wrap; }

.howx-btn {
  display: inline-flex; align-items: center; justify-content: center; gap: 8px;
  height: 50px; padding: 0 26px; border-radius: 14px;
  font-weight: 700; font-size: .98rem; text-decoration: none;
  border: 1.5px solid transparent; transition: .18s ease; white-space: nowrap; cursor: pointer;
}
.howx-btn--accent { background: var(--accent); color: var(--howx-navy); border-color: var(--accent-dark); }
.howx-btn--accent:hover { background: var(--accent-dark); color: var(--howx-navy); }
.howx-btn--ghost { background: #fff; color: var(--howx-navy); border-color: var(--howx-line); }
.howx-btn--ghost:hover { border-color: var(--howx-navy); color: var(--howx-navy); }
.howx-btn--onDark { background: transparent; color: #fff; border-color: rgba(255,255,255,.35); }
.howx-btn--onDark:hover { border-color: #fff; background: rgba(255,255,255,.08); color: #fff; }

/* نمونه کارت مبادله */
.howx-demo {
  position: relative; overflow: hidden; border-radius: 28px;
  background: radial-gradient(circle at 50% 10%, #1A2F5C 0%, #0E1B3A 62%);
  padding: clamp(26px, 4vw, 42px) clamp(18px, 3vw, 36px);
  box-shadow: 0 24px 60px -30px rgba(14,27,58,.6);
}
.howx-demo::before {
  content: ""; position: absolute; inset: 0; pointer-events: none;
  background: repeating-radial-gradient(circle at 50% 40%, rgba(255,255,255,.045) 0 1px, transparent 1px 48px);
}
.howx-demo__tag { position: relative; display: flex; justify-content: center; margin-bottom: clamp(20px, 3vw, 34px); }
.howx-demo__tag span {
  display: inline-flex; align-items: center; gap: 8px;
  background: rgba(255,255,255,.06); border: 1px solid rgba(255,255,255,.14);
  color: #E2E8F0; font-size: .78rem; font-weight: 600; border-radius: 999px; padding: 6px 14px;
}
.howx-demo__tag span::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: var(--howx-orange); }
.howx-demo__row { position: relative; display: flex; align-items: center; justify-content: center; gap: clamp(10px, 2vw, 18px); }
.howx-demo__card { border-radius: 18px; padding: 20px 22px; text-align: center; min-width: clamp(108px, 16vw, 150px); }
.howx-demo__card--have { background: #FFF3D6; border: 2px solid #FCD98A; }
.howx-demo__card--want { background: #DCE9FF; border: 2px solid #B9D2FF; }
.howx-demo__card i { font-size: 1.7rem; display: block; margin-bottom: 8px; }
.howx-demo__card--have i { color: #B45309; }
.howx-demo__card--want i { color: #1D4ED8; }
.howx-demo__card strong { display: block; font-size: .95rem; color: var(--howx-navy); }
.howx-demo__card small { display: block; font-size: .72rem; color: #64748B; margin-top: 2px; }
.howx-demo__swap {
  flex-shrink: 0; width: 46px; height: 46px; border-radius: 14px;
  background: var(--howx-orange); color: #fff;
  display: flex; align-items: center; justify-content: center; font-size: 1.25rem;
  box-shadow: 0 8px 20px -6px rgba(255,102,0,.7);
}
.howx-demo__note {
  position: relative; display: flex; align-items: center; justify-content: center; gap: 8px;
  margin-top: clamp(20px, 3vw, 32px); color: #CBD5E1; font-size: .82rem;
}
.howx-demo__note i { color: #4ADE80; }

/* ── تیتر بخش‌ها ──────────────────────────────────────────────────── */
.howx-section { padding: clamp(30px, 5vw, 60px) 0; }
.howx-eyebrow { display: block; font-size: .82rem; font-weight: 700; color: var(--howx-blue); margin-bottom: 8px; }
.howx-h2 { font-size: clamp(1.35rem, 2.4vw, 1.9rem); font-weight: 800; color: var(--howx-navy); margin: 0 0 12px; }
.howx-sub { font-size: 1rem; line-height: 2; color: var(--text-secondary); margin: 0; }
.howx-head--right { text-align: right; margin-bottom: 30px; }

/* ── سه قدم ───────────────────────────────────────────────────────── */
.howx-cards { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 20px; }
.howx-card {
  background: var(--howx-soft); border: 1px solid var(--howx-line);
  border-radius: 20px; padding: 26px 24px;
}
.howx-card__icon {
  width: 52px; height: 52px; border-radius: 14px; background: #fff; border: 1px solid var(--howx-line);
  display: flex; align-items: center; justify-content: center; font-size: 1.4rem;
  color: var(--howx-navy); margin-bottom: 18px;
}
.howx-card h3 { font-size: 1.1rem; font-weight: 800; color: var(--howx-navy); margin: 0 0 10px; }
.howx-card p { font-size: .92rem; line-height: 1.95; color: var(--text-secondary); margin: 0; }

/* ── اتاق امن ─────────────────────────────────────────────────────── */
.howx-room {
  background: linear-gradient(160deg, #EEF4FF 0%, #E6F0FF 45%, #F4F8FF 100%);
  border: 1px solid #DCE8FF; border-radius: 28px;
  padding: clamp(28px, 4vw, 52px);
  display: grid; grid-template-columns: minmax(0, .85fr) minmax(0, 1.15fr);
  gap: clamp(24px, 4vw, 52px); align-items: center;
}
.howx-room__icon {
  width: 64px; height: 64px; border-radius: 18px; background: var(--howx-navy); color: #fff;
  display: flex; align-items: center; justify-content: center; font-size: 1.8rem; margin-bottom: 20px;
}
.howx-room__list { display: flex; flex-direction: column; gap: 14px; }
.howx-room__item {
  display: flex; align-items: center; gap: 16px; background: #fff;
  border: 1px solid #E3ECFB; border-radius: 16px; padding: 16px 20px;
  box-shadow: 0 8px 22px -18px rgba(14,27,58,.35);
}
.howx-room__num {
  flex-shrink: 0; width: 40px; height: 40px; border-radius: 12px;
  background: #E8F0FF; color: #1D4ED8; font-weight: 800;
  display: flex; align-items: center; justify-content: center;
}
.howx-room__text { flex: 1; text-align: right; }
.howx-room__text h4 { margin: 0 0 4px; font-size: .98rem; font-weight: 800; color: var(--howx-navy); }
.howx-room__text p { margin: 0; font-size: .85rem; color: var(--text-muted); line-height: 1.7; }

/* ── پرسش‌های متداول ──────────────────────────────────────────────── */
.howx-faq { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr); gap: clamp(24px, 4vw, 56px); align-items: start; }
.howx-faq__head { text-align: right; }
.howx-faq__list { display: flex; flex-direction: column; gap: 14px; }
.howx-faq__item { background: var(--howx-soft); border: 1px solid var(--howx-line); border-radius: 16px; overflow: hidden; transition: box-shadow .2s; }
.howx-faq__q {
  width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 14px;
  padding: 18px 22px; border: 0; background: none; cursor: pointer; font: inherit; text-align: right;
  font-weight: 700; font-size: .98rem; color: var(--howx-navy);
}
.howx-faq__q i { color: var(--text-muted); transition: transform .25s ease; flex-shrink: 0; }
.howx-faq__panel { display: grid; grid-template-rows: 0fr; transition: grid-template-rows .3s ease; }
.howx-faq__panel > div { overflow: hidden; padding: 0 22px 18px; color: var(--text-secondary); line-height: 1.95; font-size: .92rem; }
.howx-faq__item.is-open { box-shadow: 0 6px 18px rgba(10,37,64,.07); }
.howx-faq__item.is-open .howx-faq__panel { grid-template-rows: 1fr; }
.howx-faq__item.is-open .howx-faq__q i { transform: rotate(180deg); }

/* ── CTA ──────────────────────────────────────────────────────────── */
.howx-cta {
  display: flex; align-items: center; justify-content: space-between; gap: 24px; flex-wrap: wrap;
  background: radial-gradient(circle at 12% 18%, #1A2F5C, #0E1B3A 72%);
  border-radius: 26px; padding: clamp(26px, 4vw, 44px) clamp(24px, 4vw, 52px);
  box-shadow: 0 24px 60px -34px rgba(14,27,58,.75);
}
.howx-cta__text { display: flex; align-items: center; gap: 18px; }
.howx-cta__icon {
  width: 56px; height: 56px; border-radius: 16px; background: var(--howx-orange); color: #fff;
  display: flex; align-items: center; justify-content: center; font-size: 1.5rem; flex-shrink: 0;
}
.howx-cta h2 { color: #fff; font-size: clamp(1.2rem, 2.2vw, 1.6rem); margin: 0 0 6px; font-weight: 800; }
.howx-cta p { color: #CBD5E1; margin: 0; font-size: .95rem; }
.howx-cta__actions { display: flex; gap: 12px; flex-wrap: wrap; }

/* ── موبایل ───────────────────────────────────────────────────────── */
@media (max-width: 900px) {
  .howx-hero { grid-template-columns: 1fr; text-align: center; }
  .howx-hero__lead { margin-inline: auto; }
  .howx-hero__actions { justify-content: center; }
  .howx-head--right { text-align: center; }
  .howx-cards { grid-template-columns: 1fr; }
  .howx-room { grid-template-columns: 1fr; }
  .howx-faq { grid-template-columns: 1fr; }
  .howx-faq__head { text-align: center; }
  .howx-cta { flex-direction: column; align-items: stretch; text-align: center; }
  .howx-cta__text { justify-content: center; }
  .howx-cta__actions { justify-content: center; }
}
</style>

<main id="main-content" class="howx-page">

  <!-- ── Hero ─────────────────────────────────────────────────────── -->
  <div class="howx-hero-wrap">
    <div class="howx-wrap">
      <section class="howx-hero">
        <div>
          <span class="howx-hero__badge"><i class="bi bi-book"></i> راهنمای مبادله در سواپین</span>
          <h1>سواپین چگونه کار می‌کند؟ <span>کمتر بخر، بیشتر مبادله کن باشه.</span></h1>
          <p class="howx-hero__lead">کالایی رو که دیگه به اون نیاز نداری رو آگهی کن، چیزی را که می‌خواهی پیدا کن و پیشنهاد مبادله بفرست.</p>
          <div class="howx-hero__actions">
            <a href="<?= APP_URL ?>/listings/create" class="howx-btn howx-btn--accent"><i class="bi bi-plus-lg"></i> ثبت آگهی</a>
            <a href="#howx-steps" class="howx-btn howx-btn--ghost"><i class="bi bi-arrow-left"></i> دیدن مراحل مبادله</a>
          </div>
        </div>

        <div class="howx-demo" aria-hidden="true">
          <div class="howx-demo__tag"><span>یک نمونه از ساده</span></div>
          <div class="howx-demo__row">
            <div class="howx-demo__card howx-demo__card--have">
              <i class="bi bi-controller"></i>
              <strong>کنسول بازی</strong>
              <small>جوری که داری</small>
            </div>
            <div class="howx-demo__swap"><i class="bi bi-arrow-left-right"></i></div>
            <div class="howx-demo__card howx-demo__card--want">
              <i class="bi bi-laptop"></i>
              <strong>لپ‌تاپ</strong>
              <small>جوری که می‌خواهی</small>
            </div>
          </div>
          <div class="howx-demo__note"><i class="bi bi-check-circle-fill"></i> اگر هر دو موافق نباشند، مبادله صرف‌نظر می‌شود.</div>
        </div>
      </section>
    </div>
  </div>

  <div class="howx-wrap">

    <!-- ── مبادله در سه قدم ───────────────────────────────────────── -->
    <section class="howx-section" id="howx-steps">
      <div class="howx-head--right">
        <span class="howx-eyebrow">از کجا تا توافق</span>
        <h2 class="howx-h2">مبادله در سه قدم</h2>
        <p class="howx-sub">از کالایی که داری شروع کن و به چیزی برس که به آن نیاز داری.</p>
      </div>
      <?php
      $steps = [
          ['icon' => 'bi-pencil-square', 'title' => 'آگهی ثبت کن',              'desc' => 'از کالایی که داری، یک آگهی ساده بساز. عکس و توضیح کوتاه کافی است تا بقیه ببینند چه چیزی پیشنهاد می‌کنی.'],
          ['icon' => 'bi-search',        'title' => 'کالای دلخواهت را پیدا کن', 'desc' => 'آگهی‌ها را جستجو کن یا پیشنهادهای مرتبط را ببین. توضیحات و شرایط آگهی را قبل از ارسال پیشنهاد بخوان.'],
          ['icon' => 'bi-send',          'title' => 'پیشنهاد مبادله بفرست',    'desc' => 'کالای خودت را برای کالای مورد نظر پیشنهاد بده. اگر طرف مقابل بپذیرد، ادامه معامله در اتاق امن انجام می‌شود.'],
      ];
      ?>
      <div class="howx-cards">
        <?php foreach ($steps as $s): ?>
        <article class="howx-card">
          <div class="howx-card__icon"><i class="bi <?= $s['icon'] ?>"></i></div>
          <h3><?= h($s['title']) ?></h3>
          <p><?= h($s['desc']) ?></p>
        </article>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- ── اتاق امن معامله ────────────────────────────────────────── -->
    <section class="howx-section">
      <div class="howx-room">
        <div>
          <div class="howx-room__icon"><i class="bi bi-shield-check"></i></div>
          <span class="howx-eyebrow">بعد از پذیرش پیشنهاد</span>
          <h2 class="howx-h2">اتاق امن معامله</h2>
          <p class="howx-sub">وقتی دو طرف روی پیشنهاد توافق کنند، ادامه مبادله در یک اتاق مشترک انجام می‌شود. آنجا می‌توانید وضعیت معامله و کارهایی که هر کس باید انجام دهد را ببینید.</p>
        </div>
        <?php
        $roomSteps = [
            ['آماده‌سازی',      'پذیرش نهایی مبادله و پرداخت کارمزد'],
            ['مابه‌التفاوت',    'تسویه تفاضل در صورت اختلاف ارزش کالاها'],
            ['ارسال یا تحویل', 'توافق بر روش تحویل و ثبت اطلاعات ارسال'],
            ['دریافت و پایان', 'تأیید دریافت و اتمام‌شدن اختیاری'],
        ];
        $roomDigits = ['۱', '۲', '۳', '۴'];
        ?>
        <div class="howx-room__list">
          <?php foreach ($roomSteps as $i => [$title, $desc]): ?>
          <div class="howx-room__item">
            <span class="howx-room__num"><?= $roomDigits[$i] ?></span>
            <div class="howx-room__text">
              <h4><?= h($title) ?></h4>
              <p><?= h($desc) ?></p>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <!-- ── پرسش‌های متداول ────────────────────────────────────────── -->
    <section class="howx-section">
      <div class="howx-faq">
        <div class="howx-faq__head">
          <span class="howx-eyebrow">بیش از شروع</span>
          <h2 class="howx-h2">پرسش‌های متداول</h2>
          <p class="howx-sub">پاسخ به سوال‌های رایج درباره اختلاف قیمت، تحویل کالا و پایان معامله.</p>
        </div>
        <div class="howx-faq__list">
          <?php foreach ($faqs as $i => $faq): ?>
          <div class="howx-faq__item is-open" id="howx-faq-<?= $i ?>">
            <button type="button" class="howx-faq__q" aria-expanded="true" onclick="howxFaq(<?= $i ?>)">
              <span><?= h($faq['q']) ?></span>
              <i class="bi bi-chevron-down"></i>
            </button>
            <div class="howx-faq__panel">
              <div><?= h($faq['a']) ?></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <!-- ── CTA ────────────────────────────────────────────────────── -->
    <section class="howx-section">
      <div class="howx-cta">
        <div class="howx-cta__text">
          <div class="howx-cta__icon"><i class="bi bi-arrow-up-right"></i></div>
          <div>
            <h2>اولین مبادلات را شروع کن</h2>
            <p>با آگهی کردن کالایی شروع کن که دیگه به اون نیاز نداری.</p>
          </div>
        </div>
        <div class="howx-cta__actions">
          <a href="<?= APP_URL ?>/listings/create" class="howx-btn howx-btn--accent"><i class="bi bi-plus-lg"></i> ثبت اولین آگهی</a>
          <a href="<?= APP_URL ?>/iran" class="howx-btn howx-btn--onDark"><i class="bi bi-arrow-left"></i> دیدن آگهی‌ها</a>
        </div>
      </div>
    </section>

  </div>
</main>

<script>
function howxFaq(index) {
  var item = document.getElementById('howx-faq-' + index);
  if (!item) return;
  var btn  = item.querySelector('.howx-faq__q');
  var open = item.classList.toggle('is-open');
  btn.setAttribute('aria-expanded', open ? 'true' : 'false');
}
</script>

<?php render_footer(); ?>
