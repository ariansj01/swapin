<?php
/**
 * سواپین — تست جامع لایه‌ی Normalization (مرحله ۵) — فقط‌خواندنی / بدون DB.
 *
 * چه چیزی را می‌سنجد (طبق بخش هشتم مسیر):
 *   ۱) نرمال‌سازی عنوان فارسی/انگلیسی (ی/ک عربی، ZWNJ، ارقام فارسی) و یکسان‌شدن مدل کانونیک.
 *   ۲) تشخیص برند و مدل + تفکیک مدل‌های مشابه اما متفاوت (pro ≠ pro max، ۱۳ ≠ ۱۴).
 *   ۳) تفکیک «ظرفیت حافظه» از «RAM» (RAM فقط با ذکر صریح؛ هرگز حدس نزن).
 *   ۴) قیمت اقساطی/نقدی: وجود «اقساطی» بدون قیمت نقدی مستقل → غیرقابل‌استفاده.
 *   ۵) قیمت توافقی و نمادین و مشکوک‌به‌واحد.
 *   ۶) تشخیص آگهی تکراری و «جلوگیری از حذف آگهی‌های مستقل مشابه».
 *   ۷) مدیریت Unknown (نباید حذف فیزیکی شود؛ باید دلیل داشته باشد).
 *   ۸) محاسبه‌ی Data Quality Score (۰..۱ و مستقل از confidence تخمین).
 *   ۹) Idempotency (اجرای دوباره‌ی پایپ‌لاین = خروجی یکسان؛ تغییر قیمت = dedup_key ثابت).
 *
 * اجرا:
 *   php tools/estimate-norm-test.php
 *   php tools/estimate-norm-test.php --verbose
 *
 * این ابزار هیچ‌چیز را تغییر نمی‌دهد و به دیتابیس وصل نمی‌شود.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/module.php';

$verbose = in_array('--verbose', array_slice($argv, 1), true);
$manifest = estimate_module_load('mobile');

// پایپ‌لاین کامل نرمال‌سازی: cleaner → classifier → normalizer (خالص، بدون DB).
$process = static fn (array $raw): array => estimate_module_process('mobile', $raw);

// ── چارچوب تست ───────────────────────────────────────────────────────────────
$pass = 0;
$fail = 0;
$errors = [];
$checks = [];

$check = static function (string $label, bool $ok, string $detail = '') use (&$pass, &$fail, &$errors, &$checks): void {
    $checks[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail];
    if ($ok) {
        $pass++;
    } else {
        $fail++;
        $errors[] = $label . ($detail !== '' ? ' → ' . $detail : '');
    }
};

// ── ۱) نرمال‌سازی متن (فارسی/انگلیسی) ────────────────────────────────────────
$normFa = estimate_text_normalize('آیفون ۱۵ پرومکس');
$normEn = estimate_text_normalize('iphone 15 promax');
$check('۱. نرمال‌سازی: «۱۵» فارسی = «15»', $normFa === 'ایفون 15 پرومکس', $normFa);
$check('۱. نرمال‌سازی: ZWNJ/ۀ یکسان می‌شود',
    estimate_text_normalize('حافظهٔ داخلی') === estimate_text_normalize('حافظه داخلی'));
$check('۱. نرمال‌سازی: ی/ک عربی یکسان می‌شود',
    estimate_text_normalize('وضعيت و گارنتي') === estimate_text_normalize('وضعیت و گارنتی'),
    estimate_text_normalize('وضعيت و گارنتي'));

// ── ۲) تشخیص برند/مدل + مدل‌های مشابه اما متفاوت ─────────────────────────────
$rowA = $process([
    'ad_id' => 't1', 'source' => 'divar',
    'title' => 'ایفون ۱۴ پرو مکس اقساطی با چک و دیجی پی',
    'description' => 'خرید نقد و اقساط از نگین اپل. مبلغ نقدی مشخص است.',
    'price' => 242500000, 'city' => 'تهران',
    'posted_at' => '2026-12-04 10:09:00', '_now' => strtotime('2026-12-07 12:00:00'),
    'attrs' => [
        'برند و مدل'   => 'اپل iphone 14 Pro Max',
        'حافظهٔ داخلی' => '۲۵۶ گیگابایت',
        'رم'           => '۸',
        'سلامت باتری'  => '۷۹ درصد',
        'وضعیت'        => 'کارکرده',
    ],
]);
$check('۲. برند کانونیک = apple', $rowA['brand'] === 'apple', (string) $rowA['brand']);
$check('۲. مدل کانونیک بدون ظرفیت = apple|14-pro-max',
    $rowA['canonical_model_key'] === 'apple|14-pro-max', (string) $rowA['canonical_model_key']);

// مدل‌های مشابه اما متفاوت باید کلید کانونیک متفاوت بسازند.
$key = static function (string $title, string $modelAttr) use ($process): string {
    return (string) $process([
        'ad_id' => 'k', 'source' => 'divar', 'title' => $title, 'price' => 100000000,
        'attrs' => ['برند و مدل' => $modelAttr],
    ])['canonical_model_key'];
};
$kProMax = $key('ایفون ۱۳ پرومکس', 'اپل iPhone 13 Pro Max');
$kPro    = $key('ایفون ۱۳ پرو', 'اپل iPhone 13 Pro');
$k14     = $key('آیفون ۱۴', 'اپل iPhone 14');
$k15     = $key('آیفون ۱۵', 'اپل iPhone 15');
$check('۲. pro ≠ pro max', $kPro !== $kProMax, "{$kPro} vs {$kProMax}");
$check('۲. ۱۴ ≠ ۱۵', $k14 !== $k15, "{$k14} vs {$k15}");

// یکسان‌شدن نگارش فارسی/انگلیسی یک مدل.
$kFa = $key('آیفون ۱۵ پرومکس', 'اپل آیفون ۱۵ پرومکس');
$kEn = $key('iphone 15 pro max', 'apple iphone 15 pro max');
$check('۲. نگارش فارسی/انگلیسی یک مدل = یک کلید', $kFa === $kEn, "{$kFa} vs {$kEn}");

// ── ۳) تفکیک ظرفیت حافظه از RAM ──────────────────────────────────────────────
$check('۳. ظرفیت حافظه = 256', $rowA['storage_gb'] === 256, (string) $rowA['storage_gb']);
$check('۳. RAM = 8 (با ذکر صریح)', $rowA['ram_gb'] === 8, (string) $rowA['ram_gb']);
$check('۳. ظرفیت وارد کلید مدل نشود',
    !str_contains($rowA['canonical_model_key'], '256'), $rowA['canonical_model_key']);
// بدون ذکر صریح RAM، نباید از عدد برهنه حدس زد.
$rowNoRam = $process([
    'ad_id' => 't-ram', 'source' => 'divar', 'title' => 'ایفون ۱۳ حافظه ۱۲۸ گیگ',
    'price' => 90000000, 'attrs' => ['برند و مدل' => 'اپل iPhone 13', 'حافظهٔ داخلی' => '۱۲۸ گیگابایت'],
]);
$check('۳. بدون ذکر RAM → ram_gb خالی (حدس نزن)', $rowNoRam['ram_gb'] === null, var_export($rowNoRam['ram_gb'], true));
$check('۳. ظرفیت از متن/attrs = 128', $rowNoRam['storage_gb'] === 128, (string) $rowNoRam['storage_gb']);

// ── ۴) قیمت اقساطی/نقدی ─────────────────────────────────────────────────────
$check('۴. نقدی مستقل + واژه‌ی اقساطی → price_flag=ok',
    $rowA['price_flag'] === 'ok', $rowA['price_flag']);
$check('۴. ردیف معتبر وارد آمار شود (include_in_stats=1)',
    (int) $rowA['include_in_stats'] === 1, (string) $rowA['include_in_stats']);

$rowInstallment = $process([
    'ad_id' => 't-inst', 'source' => 'divar',
    'title' => 'آیفون ۱۵ نرمال اقساط آسان و ویژه', 'price' => null,
    'attrs' => ['برند و مدل' => 'اپل iPhone 15'],
]);
$check('۴. اقساطی بدون قیمت نقدی → price_flag=installment',
    $rowInstallment['price_flag'] === 'installment', $rowInstallment['price_flag']);
$check('۴. اقساطی → خارج از آمار (include_in_stats=0)',
    (int) $rowInstallment['include_in_stats'] === 0, (string) $rowInstallment['include_in_stats']);

// ── ۵) توافقی / نمادین / مشکوک به واحد ──────────────────────────────────────
$flagOf = static function (?int $price, string $title, array $attrs = []) use ($process): string {
    return (string) $process([
        'ad_id' => 'f', 'source' => 'divar', 'title' => $title, 'price' => $price, 'attrs' => $attrs,
    ])['price_flag'];
};
$check('۵. توافقی بدون قیمت → negotiable',
    $flagOf(null, 'آیفون ۱۳ توافقی قابل مذاکره', ['برند و مدل' => 'اپل iPhone 13']) === 'negotiable');
$check('۵. مبلغ نمادین (۱٬۵۰۰٬۰۰۰) → symbolic',
    $flagOf(1500000, 'آیفون ۱۳', ['برند و مدل' => 'اپل iPhone 13']) === 'symbolic');
$check('۵. مبلغ مشکوک به ریال (۵ میلیارد) → unit_suspect',
    $flagOf(5000000000, 'ایفون ۱۶', ['برند و مدل' => 'اپل iPhone 16']) === 'unit_suspect');
$check('۵. قیمت صفر → invalid',
    $flagOf(0, 'ایفون ۱۳', ['برند و مدل' => 'اپل iPhone 13']) === 'invalid');

// ── ۶) تشخیص تکراری + حفظ آگهی‌های مستقل ─────────────────────────────────────
$dupRows = [
    // تکرار همان آگهی: همان منبع، عنوان یکسان، همان قیمت → تکرار.
    ['source' => 'divar', 'source_id' => 'x1', 'title_norm' => 'ایفون 13', 'cross_dup_key' => 'K1', 'price' => 100],
    ['source' => 'divar', 'source_id' => 'x2', 'title_norm' => 'ایفون 13', 'cross_dup_key' => 'K1', 'price' => 100],
    // آگهی مستقل مشابه: منابع/عنوان متفاوت، همان مدل+قیمت → نباید تکرار شمرده شود.
    ['source' => 'divar',    'source_id' => 'y1', 'title_norm' => 'ایفون 13 در حد نو تهران', 'cross_dup_key' => 'K2', 'price' => 100],
    ['source' => 'sheypoor', 'source_id' => 'z1', 'title_norm' => 'ایفون 13 کارکرده مشهد', 'cross_dup_key' => 'K2', 'price' => 100],
];
$dups = estimate_dup_find_groups($dupRows);
$check('۶. یک تکرار واقعی شناسایی شد', $dups['duplicates'] === 1, (string) $dups['duplicates']);
$check('۶. یک گروه «مستقل مشابه» حفظ شد', $dups['independent_groups'] === 1, (string) $dups['independent_groups']);

// ── ۷) مدیریت Unknown ───────────────────────────────────────────────────────
$rowUnknown = $process([
    'ad_id' => 't-unk', 'source' => 'divar', 'title' => 'جنس فروشی و ارزان', 'price' => 50000000,
]);
$check('۷. رکورد ناشناس حذف نمی‌شود (خروجی موجود است)', is_array($rowUnknown));
$check('۷. item_type = unknown', $rowUnknown['item_type'] === 'unknown', (string) $rowUnknown['item_type']);
$check('۷. دلیل unknown ثبت شده', $rowUnknown['unknown_reason'] !== '', (string) $rowUnknown['unknown_reason']);
$check('۷. رکورد ناشناس وارد آمار نمی‌شود', (int) $rowUnknown['include_in_stats'] === 0);

// ── ۸) Data Quality Score ───────────────────────────────────────────────────
$dqsA = (float) $rowA['data_quality_score'];
$dqsU = (float) $rowUnknown['data_quality_score'];
$check('۸. امتیاز کیفیت در بازه‌ی ۰..۱', $dqsA >= 0.0 && $dqsA <= 1.0, (string) $dqsA);
$check('۸. ردیف کامل > ردیف ناشناس/ناقص', $dqsA > $dqsU, "{$dqsA} > {$dqsU}");
$check('۸. امتیاز کیفیت ≠ confidence طبقه‌بندی (مستقل محاسبه می‌شوند)',
    $dqsA !== (float) $rowA['classify_confidence']);

// ── ۹) Idempotency ──────────────────────────────────────────────────────────
$rawA = [
    'ad_id' => 't1', 'source' => 'divar',
    'title' => 'ایفون ۱۴ پرو مکس اقساطی با چک و دیجی پی', 'description' => 'خرید نقد و اقساط',
    'price' => 242500000, 'city' => 'تهران', 'posted_at' => '2026-12-04 10:09:00',
    '_now' => strtotime('2026-12-07 12:00:00'),
    'attrs' => ['برند و مدل' => 'اپل iphone 14 Pro Max', 'حافظهٔ داخلی' => '۲۵۶ گیگابایت', 'رم' => '۸'],
];
$run1 = $process($rawA);
$run2 = $process($rawA);
$check('۹. اجرای دوباره‌ی پایپ‌لاین = خروجی یکسان', $run1 === $run2);

// تغییر قیمت نباید dedup_key را عوض کند (برای UPSERT idempotent).
$withPriceA = $process(array_merge($rawA, ['price' => 242500000]));
$withPriceB = $process(array_merge($rawA, ['price' => 199000000]));
$check('۹. dedup_key با تغییر قیمت ثابت می‌ماند',
    $withPriceA['dedup_key'] === $withPriceB['dedup_key']);
$check('۹. cross_dup_key با تغییر قیمت تغییر می‌کند (امضای محتوایی)',
    $withPriceA['cross_dup_key'] !== $withPriceB['cross_dup_key']);

// ── ۱۰) مدل کانونیک بدون «مشخصات» (اصلاح مرحله ۶.۲) ─────────────────────────
$modelOf = static function (string $title, array $attrs = []) use ($process): string {
    return (string) $process([
        'ad_id' => 'm', 'source' => 'divar', 'title' => $title, 'price' => 100000000, 'attrs' => $attrs,
    ])['canonical_model_key'];
};
$check('۱۰. «سامسونگ a07 دو سیم کارت رم 4» → samsung|a07',
    $modelOf('سامسونگ a07 دو سیم کارت رم 4') === 'samsung|a07',
    $modelOf('سامسونگ a07 دو سیم کارت رم 4'));
$check('۱۰. «شیائومی a7 pro رم 4» → xiaomi|a7-pro',
    $modelOf('شیائومی a7 pro رم 4') === 'xiaomi|a7-pro',
    $modelOf('شیائومی a7 pro رم 4'));
$check('۱۰. عدد واقعی مدل A07 حفظ می‌شود (حذف نمی‌شود)',
    str_contains($modelOf('سامسونگ A07'), 'a07'), $modelOf('سامسونگ A07'));
$check('۱۰. «note 4» حفظ می‌شود و فقط «رم 3» حذف می‌شود',
    $modelOf('سامسونگ نوت 4 رم 3') === 'samsung|note-4',
    $modelOf('سامسونگ نوت 4 رم 3'));

// ── ۱۱) جداسازی قیمت نمادین (خارج از محاسبات آماری) ─────────────────────────
$rowSymbolic = $process([
    'ad_id' => 'sym', 'source' => 'divar', 'title' => 'ایفون ۱۳',
    'price' => 1500000, 'attrs' => ['برند و مدل' => 'اپل iPhone 13'],
]);
$check('۱۱. قیمت نمادین → price_flag=symbolic',
    $rowSymbolic['price_flag'] === 'symbolic', (string) $rowSymbolic['price_flag']);
$check('۱۱. price_reason نمادین ثبت شده',
    (string) ($rowSymbolic['price_reason'] ?? '') !== '', (string) ($rowSymbolic['price_reason'] ?? ''));
$check('۱۱. قیمت نمادین از آمار خارج می‌شود (include_in_stats=0)',
    (int) $rowSymbolic['include_in_stats'] === 0, (string) $rowSymbolic['include_in_stats']);
$check('۱۱. داده‌ی قیمت خام نمادین حفظ شده',
    $rowSymbolic['price_toman'] === 1500000, (string) $rowSymbolic['price_toman']);

// ── ۱۲) وزن‌دهی DQS: نبود باتری/بدنه (که در بازار معمولاً غایب‌اند) ─────────
$dqBase = (float) $process([
    'ad_id' => 'dq1', 'source' => 'divar', 'title' => 'ایفون ۱۳', 'price' => 100000000,
    'attrs' => ['برند و مدل' => 'اپل iPhone 13', 'حافظهٔ داخلی' => '۱۲۸ گیگابایت'],
])['data_quality_score'];
$dqWith = (float) $process([
    'ad_id' => 'dq2', 'source' => 'divar', 'title' => 'ایفون ۱۳', 'price' => 100000000,
    'attrs' => ['برند و مدل' => 'اپل iPhone 13', 'حافظهٔ داخلی' => '۱۲۸ گیگابایت', 'سلامت باتری' => '۹۰ درصد'],
])['data_quality_score'];
$check('۱۲. افزودن سلامت باتری امتیاز کیفیت را بالا می‌برد', $dqWith > $dqBase, "{$dqWith} > {$dqBase}");
$check('۱۲. فقدان باتری/بدنه امتیاز را بی‌جهت افت نمی‌دهد (اثر وزن کم)',
    ($dqWith - $dqBase) < 0.10, (string) round($dqWith - $dqBase, 4));

// ── گزارش ───────────────────────────────────────────────────────────────────
$line = str_repeat('─', 78);
echo $line . PHP_EOL;
echo 'تست جامع لایه‌ی Normalization (مرحله ۵ + اصلاح ۶.۲) — زیردسته: mobile' . PHP_EOL;
echo 'نسخه‌ی نرمال‌سازی: ' . (string) swaapin_estimate_cfg('core.norm_version', '') . PHP_EOL;
echo $line . PHP_EOL;

if ($verbose) {
    foreach ($checks as $c) {
        printf("  %s %s%s\n", $c['ok'] ? '✓' : '✗', $c['label'], $c['ok'] ? '' : '  [' . $c['detail'] . ']');
    }
    echo $line . PHP_EOL;
}

echo 'مجموع بررسی‌ها: ' . count($checks) . ' | درست: ' . $pass . ' | نادرست: ' . $fail . PHP_EOL;
if ($errors !== []) {
    echo $line . PHP_EOL . 'جزئیات خطاها:' . PHP_EOL;
    foreach ($errors as $e) {
        echo '  ✗ ' . $e . PHP_EOL;
    }
}
echo $line . PHP_EOL;
$allOk = ($fail === 0);
echo 'نتیجه‌ی نهایی: ' . ($allOk ? 'PASS' : 'FAIL') . PHP_EOL;
echo $line . PHP_EOL;

exit($allOk ? 0 : 1);
