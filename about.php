<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/layout.php';

$user = auth_user();
render_head('درباره سواَپین | پلتفرم مبادله کالا', 'با سواَپین - بزرگترین پلتفرم هوشمند مبادله کالا با کالا در ایران - آشنا شوید.', [
    'canonical' => APP_URL . '/about',
    'json_ld'   => seo_json_ld_organization(),
]);
render_navbar($user);
?>

<main id="main-content" class="section-sm">
  <div class="container-md">

    <div style="text-align:center;padding:var(--sp-10) 0 var(--sp-8)">
      <div style="display:inline-flex;align-items:center;justify-content:center;width:72px;height:72px;border-radius:50%;background:var(--primary);margin-bottom:var(--sp-5)">
        <i class="bi bi-arrow-left-right" style="font-size:2rem;color:#fff"></i>
      </div>
      <h1 class="content-page-title" style="--desktop-title:2rem">درباره <?= APP_NAME ?></h1>
      <p style="font-size:1.125rem;color:var(--text-secondary);max-width:540px;margin:0 auto;line-height:1.7">
          بازار هوشمند مبادله که به مردم امکان می‌دهد کالا و خدمات را مستقیماً با هم معاوضه کنند - بدون نیاز به پول نقد.
        </p>
    </div>

    <!-- Story -->
    <div class="card mb-6">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.25rem;margin-bottom:var(--sp-4)">
          <i class="bi bi-lightbulb" style="color:var(--accent-dark)"></i> داستان ما
        </h2>
        <p style="color:var(--text-secondary);line-height:1.8;margin-bottom:var(--sp-4)">
          <?= APP_NAME ?> از دو جریان قدرتمند الهام گرفت: تجربه جهانی پلتفرم‌های موفق مبادله کالا با کالا مانند Bunz و حقیقت بزرگی که در بحران‌ها آشکار شد.

وقتی سیستم‌های بانکی سنتی در جریان جنگ روسیه و اوکراین مختل شدند، مردم در پلتفرم‌هایی مثل OLX و شبکه‌های اجتماعی شروع به مبادله مستقیم کالا کردند. در آنجا دیدیم که چطور معاوضه دوباره به روشی قدرتمند و انسانی برای برآوردن نیازها بدون پول نقد تبدیل شد—همان مسیری که پلتفرم‌هایی نظیر Bunz سال‌هاست با موفقیت در سطح جهان دنبال می‌کنند.

ما سواَپین را ساختیم تا به این تبادل طبیعی و مدرن، خانه‌ای اختصاصی و امن بدهیم: بازاری ساختاریافته با تطبیق هوشمند، اقتصاد اعتباری و زیرساخت اعتماد، تا معاوضه به خوبی (یا حتی بهتر از) تجارت نقدی کار کند.
        </p>
        <p style="color:var(--text-secondary);line-height:1.8;margin:0">
          ما <?= APP_NAME ?> را ساختیم تا به این تبادل طبیعی خانه‌ای مناسب بدهیم: بازاری ساختاریافته با تطبیق هوشمند،
          اقتصاد اعتباری و زیرساخت اعتماد - تا معاوضه به خوبی (یا بهتر از) تجارت نقدی کار کند.
        </p>
      </div>
    </div>

    <!-- How it works -->
    <div class="card mb-6">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.25rem;margin-bottom:var(--sp-6)">
          <i class="bi bi-diagram-3" style="color:var(--primary)"></i> چگونه کار می‌کند
        </h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:var(--sp-6)">
          <?php
          $steps = [
            ['bi-plus-circle',   'primary',    '۱. ثبت آگهی',    'آنچه دارید - کالا یا خدمات - را ثبت کنید. ارزش تقریبی تعیین کنید و بگویید در ازای آن چه می‌خواهید.'],
            ['bi-search',        'accent-dark', '۲. جستجو و کشف', 'هزاران آگهی را جستجو کنید. بر اساس دسته، شهر یا نوع مبادله فیلتر کنید تا گزینه مناسب را پیدا کنید.'],
            ['bi-chat-dots',     'success',     '۳. ارسال پیشنهاد',     'کالای خود را پیشنهاد دهید، برای تعادل ارزش اعتبار ' . CREDIT_UNIT . ' اضافه کنید و برای مذاکره پیام بفرستید.'],
            ['bi-check2-all',    'primary',     '۴. مبادله و امتیاز',      'هر دو طرف مبادله را تأیید می‌کنند. امتیازدهی اعتماد را برای مبادلات آینده می‌سازد.'],
          ];
          foreach ($steps as [$icon, $color, $title, $desc]):
          ?>
          <div>
            <div style="width:48px;height:48px;border-radius:var(--radius);background:rgba(26,107,74,.08);display:flex;align-items:center;justify-content:center;margin-bottom:var(--sp-3)">
              <i class="bi <?= $icon ?>" style="font-size:1.375rem;color:var(--<?= $color ?>)"></i>
            </div>
            <h3 style="font-size:1rem;margin:0 0 var(--sp-2)"><?= $title ?></h3>
            <p class="fs-sm" style="color:var(--text-secondary);line-height:1.6;margin:0"><?= $desc ?></p>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- Wallet Credits -->
    <div class="card mb-6" style="border-left:4px solid var(--primary)">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.25rem;margin-bottom:var(--sp-4)">
          <i class="bi bi-wallet2" style="color:var(--primary)"></i> <?= CREDIT_UNIT ?> — اعتبار <?= APP_NAME ?>
        </h2>
        <p style="color:var(--text-secondary);line-height:1.8;margin-bottom:var(--sp-5)">
          هر معاوضه‌ای دقیقاً برابر ارزش نیست. اعتبار <?= CREDIT_UNIT ?> این فاصله را پر می‌کند — اگر کالای شما کمی کمتر ارزش دارد
          از آنچه می‌خواهید، می‌توانید اعتبار اضافه کنید تا معامله برای هر دو طرف منصفانه شود.
        </p>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:var(--sp-4)">
          <div style="background:var(--bg);border-radius:var(--radius);padding:var(--sp-4)">
            <div style="font-weight:600;margin-bottom:var(--sp-2)"><i class="bi bi-arrow-down-circle" style="color:var(--success)"></i> کسب اعتبار</div>
            <p class="fs-sm" style="color:var(--text-muted);margin:0;line-height:1.6">وقتی طرف مقابل در معامله اعتبار اضافه می‌کند <?= CREDIT_UNIT ?> دریافت کنید، یا مستقیماً از درگاه پرداخت واریز کنید.</p>
          </div>
          <div style="background:var(--bg);border-radius:var(--radius);padding:var(--sp-4)">
            <div style="font-weight:600;margin-bottom:var(--sp-2)"><i class="bi bi-arrow-up-circle" style="color:var(--primary)"></i> خرج اعتبار</div>
            <p class="fs-sm" style="color:var(--text-muted);margin:0;line-height:1.6"><?= CREDIT_UNIT ?> به پیشنهاد خود اضافه کنید تا فاصله ارزش را ببندید و پیشنهاد را برای طرف دیگر جذاب‌تر کنید.</p>
          </div>
        </div>
      </div>
    </div>

    <!-- Trust -->
    <div class="card mb-8">
      <div class="card-body" style="padding:var(--sp-8)">
        <h2 style="font-size:1.25rem;margin-bottom:var(--sp-6)">
          <i class="bi bi-shield-check" style="color:var(--success)"></i> اعتماد و امنیت
        </h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:var(--sp-5)">
          <?php
          $trust = [
            ['bi-star-fill',        'accent-dark', 'امتیاز و نظرات',  'هر مبادله تکمیل‌شده قابل امتیازدهی است و امتیاز اعتماد قابل مشاهده می‌سازد.'],
            ['bi-patch-check-fill', 'primary',     'حساب‌های تأیید‌شده',  'سطح تأیید تلفن و هویت در هر پروفایل نمایش داده می‌شود.'],
            ['bi-clock-history',    'info',        'تاریخچه مبادله',      'تاریخچه کامل مبادله در پروفایل کاربران برای شفافیت قابل مشاهده است.'],
            ['bi-chat-left-dots',   'success',     'پیام‌رسانی مستقیم',   'پیام‌رسانی داخلی برای بحث جزئیات قبل از تعهد به مبادله.'],
          ];
          foreach ($trust as [$icon, $color, $title, $desc]):
          ?>
          <div style="display:flex;gap:var(--sp-3);align-items:flex-start">
            <i class="bi <?= $icon ?>" style="font-size:1.25rem;color:var(--<?= $color ?>);flex-shrink:0;margin-top:2px"></i>
            <div>
              <div style="font-weight:600;margin-bottom:4px"><?= $title ?></div>
              <p class="fs-xs" style="color:var(--text-muted);margin:0;line-height:1.6"><?= $desc ?></p>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- CTA -->
    <div style="text-align:center;padding-bottom:var(--sp-10)">
        <h2 style="font-size:1.375rem;margin-bottom:var(--sp-3)">آماده شروع مبادله هستید؟</h2>
        <p style="color:var(--text-muted);margin-bottom:var(--sp-6)">به هزاران نفری بپیوندید که هر روز هوشمندانه‌تر مبادله می‌کنند.</p>
      <div style="display:flex;gap:var(--sp-3);justify-content:center;flex-wrap:wrap">
        <?php if ($user): ?>
        <a href="<?= APP_URL ?>/listings/create" class="btn btn-primary btn-lg"><i class="bi bi-plus-lg"></i> ثبت آگهی</a>
        <a href="<?= APP_URL ?>/" class="btn btn-outline btn-lg">مرور آگهی‌ها</a>
        <?php else: ?>
        <a href="<?= APP_URL ?>/auth/login" class="btn btn-primary btn-lg"><i class="bi bi-person-plus"></i> ورود / ثبت‌نام</a>
        <a href="<?= APP_URL ?>/" class="btn btn-outline btn-lg">مرور آگهی‌ها</a>
        <?php endif; ?>
      </div>
    </div>

  </div>
</main>

<?php render_footer(); ?>
