<?php
/**
 * سواپین — تست واحد classifier زیردسته‌ی موبایل (فقط‌خواندنی / بدون DB).
 *
 * چه چیزی را می‌سنجد:
 *   ۱) item_type برای ≥۴۰ عنوان واقعی (برگرفته از database/seed/market-import/ads.json)
 *      به‌همراه موارد دشوار: «قاب آیفون ۱۴ پرومکس»، «آیفون ۱۷ پرومکس طرح اصلی قسطی»،
 *      «باتری LG»، «گوشی ورتو»، «تبلت GLX».
 *   ۲) idempotent بودن: اجرای دو مرحله‌ی پردازش خالص؛ ردیف‌های لایه‌ی norm باید بدون
 *      تغییر و بدون تکرار (UPSERT بر پایه‌ی raw_id) باقی بمانند.
 *   ۳) attributes_map: نگاشت «حافظهٔ داخلی» (ZWNJ)، ی/ک عربی و ارقام فارسی.
 *
 * اجرا:
 *   php tools/estimate-classifier-test.php
 *   php tools/estimate-classifier-test.php --verbose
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

// بارگذاری و اعتبارسنجی ماژول (قرارداد + انطباق با config).
$manifest = estimate_module_load('mobile');
$classify = $manifest['classifier'];

// ── عنوان‌های تست: ۳۶ عنوان واقعی + موارد دشوار درخواستی ─────────────────────
$cases = [
    // [عنوان, item_type موردانتظار]
    ['ایفون ۱۴ پرو مکس اقساطی با چک و دیجی پی', 'device_original'],
    ['ایفون ۱۳ پرومکس اقساط بدون چک وضامن', 'device_original'],
    ['گوشی اچ تی سی ویندوز ۸ کارکرده', 'device_original'],
    ['گوشی هواوی', 'device_original'],
    ['گوشی شیائومی redmi17 حافظه ۲۵۶ مشکی', 'device_original'],
    ['Samsung a17 4 128 Vietnam black', 'device_original'],
    ['هواوی', 'device_original'],
    ['iphone 12 pro 256g Zaa b77', 'device_original'],
    ['17مکس سیلور سالم', 'device_original'],
    ['سامسونگ A55 5G', 'device_original'],
    ['گوشی موبایل', 'bundle_or_generic'],
    ['ایفون 16نرمال بدون مشابه', 'device_original'],
    ['17 pro', 'device_original'],
    ['آیفون ۱۶ نرمال-باطری۱۰۰-ریجستر شرکتی', 'device_original'],
    ['رودکی نت ۹اس ۶۴گیگ در حد آک بدون نقطه فوری فوری', 'device_original'],
    ['16 پرو مصوب', 'device_original'],
    ['آیفون 17مینی فول کپی خود آیفون', 'device_replica'],
    ['آیفون ۶ بسیار تمیز و مثل آکبند', 'device_original'],
    ['شرایط خریدسامسونگs26اولترا با سفته پرداخت ماهانه', 'device_original'],
    ['آیفون duoبا شرایط پرداخت مرحله ای', 'device_original'],
    ['آیفون ۱۷پرومکس', 'device_original'],
    ['redmi k100 pro max', 'device_original'],
    ['سامسونگ A51', 'device_original'],
    ['آفر ویژه 11 12 14 15 17 / pro /Max', 'bundle_or_generic'],
    ['a17 نوی نو', 'device_original'],
    ['ایفون 13 نر مال', 'device_original'],
    ['آیفون ۱۵پرومکس نچرال بسیار نو درجه یک', 'device_original'],
    ['آیفون ۱۷ پرومکس نقره ای سفید ۲۵۶ رجیستر گارانتی', 'device_original'],
    ['iphone 13 normal zda', 'device_original'],
    ['آیفون ۱۵ نرمال صورتی اقساط آسان و ویژه', 'device_original'],
    ['آیفون ۱۳ نرمال ۱۲۸ گیگ اقساط آسان و ویژه', 'device_original'],
    ['ایفون ۱۶پرومکس', 'device_original'],
    ['ایفون ۱۳ پرو', 'device_original'],
    ['آیفون ۱۱ نرمال ۱۲۸ گیگ اقساط آسان و ویژه', 'device_original'],
    ['گوشی اننفینکس هات ده تی ۱۲۸ گیگ', 'device_original'],
    ['ایفون ۱۷پرومکس فول کپی درجه یک', 'device_replica'],

    // ── موارد دشوار درخواستی کاربر ──
    ['قاب آیفون ۱۴ پرومکس', 'accessory'],            // لوازم جانبی، نه دستگاه
    ['آیفون ۱۷ پرومکس طرح اصلی قسطی', 'device_replica'], // «طرح اصلی» = کپی
    ['باتری LG', 'part'],                              // قطعه، نه دستگاه
    ['گوشی ورتو', 'device_original'],                 // برند لوکس
    ['تبلت GLX', 'device_original'],                  // تبلت (دستگاه)

    // ── موارد تکمیلی (نرمال‌سازی/لوازم/قطعه) ──
    ['قاب محافظ سامسونگ A55', 'accessory'],
    ['گلس ایفون ۱۵ پرو مکس', 'accessory'],
    ['کابل شارژر آیفون ۱۵', 'accessory'],
    ['نمایشگر آیفون ۱۳ اورجینال', 'part'],

    // ── موارد افزوده‌ی مرحله ۴ (اصلاح قاعده‌ی باندل + دستگاه معیوب) ──
    // قالب: [عنوان, item_type, excluded_reason اختیاری]
    ['انواع سری‌های آیفون ۱۷ ۱۶ ۱۵', 'bundle_or_generic', 'bundle_or_generic'], // چند-مدلی (بدون برند هم)
    ['گوشی LG', 'device_original', ''],                                          // دستگاه در برابر «باتری LG»
    ['گوشی با صفحه شکسته', 'device_original', 'defective'],                      // معیوب → خارج از آمار
    ['فقط برد گوشی', 'device_original', 'defective'],                            // فقط برد → معیوب
    ['گوشی با قاب و گارد', 'bundle_or_generic', 'bundle_or_generic'],            // دستگاه بدون برند/مدل

    // ── موارد افزوده‌ی مرحله ۶.۲ (اصلاح «شمارش» → عدد پیش از «عدد» مدل نیست) ──
    ['3 عدد کابل تایپ سی ترانیو درجه یک', 'accessory'],      // لوازم؛ عدد۳ تعداد است نه مدل
    ['4 عدد کابل میکرو اندروید', 'accessory'],
    ['6 عدد کابل تایپ سی کیفیت خوب', 'accessory'],
    ['2 عدد شارژر 20 وات', 'accessory'],
    ['3 عدد گلس فول آیفون 6', 'accessory'],                 // «گلس» لوازم است
];

// بررسی توزیع انواع آیتم در config (تست انطباق)
$schemaTypes = $manifest['schema']()['item_types'];

$pass = 0;
$fail = 0;
$errors = [];
$rows = [];

foreach ($cases as $i => $case) {
    $title = $case[0];
    $expect = $case[1];
    $hasExcl = array_key_exists(2, $case);
    $expectExcl = $hasExcl ? $case[2] : null;

    $got = $classify(['title' => $title]);
    $ok = ($got['item_type'] === $expect);
    if ($hasExcl && ($got['excluded_reason'] ?? '') !== $expectExcl) {
        $ok = false;
    }
    if ($ok) {
        $pass++;
    } else {
        $fail++;
        $errors[] = [
            'title'  => $title,
            'expect' => $expect . ($hasExcl ? ' / excl=' . ($expectExcl === '' ? '(خالی)' : $expectExcl) : ''),
            'got'    => $got['item_type'] . ($hasExcl ? ' / excl=' . ($got['excluded_reason'] === '' ? '(خالی)' : $got['excluded_reason']) : ''),
        ];
    }
    $rows[] = [
        'title'  => $title,
        'expect' => $expect,
        'got'    => $got,
        'ok'     => $ok,
    ];
}

/**
 * ساختِ شبیه‌سازی‌شده‌ی یک ردیف لایه‌ی norm (بدون DB).
 * این تابع خودش بخشی از محصول نیست؛ فقط برای اثبات idempotent بودن UPSERT.
 */
$buildNormRow = static function (int $rawId, string $title, ?int $price = null) use ($classify): array {
    $titleNorm = estimate_text_normalize($title);
    $c = $classify(['title' => $title]);
    return [
        'raw_id'          => $rawId,
        'dedup_key'       => sha1($titleNorm . '|swaapin|' . $rawId),
        'cross_dup_key'   => sha1($titleNorm . '|' . (string) $price),
        'norm_version'    => (string) swaapin_estimate_cfg('core.norm_version', ''),
        'item_type'       => $c['item_type'],
        'accessory_kind'  => $c['accessory_kind'],
        'canonical_title' => $titleNorm,
    ];
};

// ── تست idempotent بودن: دو مرحله‌ی پردازش، UPSERT بر پایه‌ی raw_id ───────────
$store = [];
foreach ($cases as $i => [$title]) {
    $store[$i] = $buildNormRow($i, $title, 1000000 + $i); // مرحله ۱
}
$firstPass = $store;
foreach ($cases as $i => [$title]) {
    $store[$i] = $buildNormRow($i, $title, 1000000 + $i); // مرحله ۲ (بازپردازش = UPSERT)
}
$idempotent = ($store === $firstPass) && (count($store) === count($cases));

// ── تست نرمال‌سازی متغیرها (ZWNJ / ی-ک عربی / ارقام فارسی) ───────────────────
$zwnjA = 'حافظهٔ داخلی';   // ZWNJ + ۀ
$zwnjB = 'حافظه داخلی';    // بدون نیم‌فاصله
$normSame = estimate_text_normalize($zwnjA) === estimate_text_normalize($zwnjB);
$persianDigits = estimate_text_normalize('۲۵۶') === '256';

// تست یکسان‌بودن dedup_key برای دو نگارش یک عنوان (فایده‌ی نرمال‌سازی)
$dedupSame = $buildNormRow(1, 'گوشی آیفون ۱۵ حافظهٔ داخلی ۲۵۶')['dedup_key']
    === $buildNormRow(1, 'گوشی ایفون 15 حافظه داخلی 256')['dedup_key'];

// ── تست attributes_map ──────────────────────────────────────────────────────
$attrChecks = [
    ['حافظهٔ داخلی', 'field', 'storage_gb'],   // کلید واقعی با ZWNJ
    ['حافظه داخلی',  'field', 'storage_gb'],
    ['ظرفیت',        'field', 'storage_gb'],
    ['سلامت باتری',  'field', 'battery_health'],
    ['وضعيت',        'field', 'body_condition'], // ی عربی
    ['گارنتي',       'field', 'warranty'],       // ی عربی
    ['ریجستر',       'field', 'registered'],
    ['رنگ',          'target', 'features'],
];
$attrPass = 0;
$attrFail = 0;
$attrErrors = [];
foreach ($attrChecks as [$key, $prop, $expect]) {
    $spec = estimate_mobile_attribute_lookup($key);
    $gotVal = $spec[$prop] ?? null;
    if ($gotVal === $expect) {
        $attrPass++;
    } else {
        $attrFail++;
        $attrErrors[] = "کلید «{$key}» → '{$prop}' انتظار «{$expect}»، دریافت «" . ($gotVal ?? 'null') . '»';
    }
}

// ── چاپ گزارش ───────────────────────────────────────────────────────────────
$line = str_repeat('─', 78);
echo $line . PHP_EOL;
echo "تست واحد classifier موبایل" . PHP_EOL;
echo $line . PHP_EOL;

if ($verbose) {
    foreach ($rows as $i => $r) {
        printf(
            "%2d %s %-18s %-18s %s\n",
            $i + 1,
            $r['ok'] ? '✓' : '✗',
            $r['got']['item_type'],
            $r['expect'],
            $r['title']
        );
    }
    echo $line . PHP_EOL;
}

echo "تعداد عنوان‌های تست (واقعی + دشوار + مرحله ۴): " . count($cases) . PHP_EOL;
echo "درست: {$pass} | نادرست: {$fail}" . PHP_EOL;
echo $line . PHP_EOL;

// جدول خطاها
echo "جدول خطاها (طبقه‌بندی نادرست):" . PHP_EOL;
if ($errors === []) {
    echo "  — خالی (هیچ عنوانی اشتباه طبقه‌بندی نشد)." . PHP_EOL;
} else {
    printf("  %-24s %-18s %-18s\n", 'عنوان', 'انتظار', 'دریافت‌شده');
    foreach ($errors as $e) {
        printf("  %-24s %-18s %-18s\n", mb_strimwidth($e['title'], 0, 24, '…'), $e['expect'], $e['got']);
    }
}
echo $line . PHP_EOL;

// ناحیه‌ی خاکستری: اطمینان پایین (نیازمند بازبینی LLM/دستی)
echo "ناحیه‌ی خاکستری (اطمینان < 0.6 — برای بازبینی LLM/دستی):" . PHP_EOL;
$grayCount = 0;
foreach ($rows as $r) {
    if ($r['got']['classify_confidence'] < 0.6) {
        $grayCount++;
        printf(
            "  %-26s → %-18s (اطمینان %.2f)\n",
            mb_strimwidth($r['title'], 0, 26, '…'),
            $r['got']['item_type'],
            $r['got']['classify_confidence']
        );
    }
}
if ($grayCount === 0) {
    echo "  — خالی." . PHP_EOL;
}
echo $line . PHP_EOL;

// idempotent
echo "تست idempotent بودن (دو مرحله پردازش، UPSERT بر پایه raw_id): " . ($idempotent ? 'PASS' : 'FAIL') . PHP_EOL;
echo "  ردیف‌ها بعد از اجرای دوم: " . count($store) . " (بدون تکرار)" . PHP_EOL;
echo $line . PHP_EOL;

// نرمال‌سازی
echo "تست نرمال‌سازی متن:" . PHP_EOL;
echo "  ZWNJ «حافظهٔ داخلی» == «حافظه داخلی»: " . ($normSame ? 'PASS' : 'FAIL') . PHP_EOL;
echo "  ارقام فارسی «۲۵۶» → «256»: " . ($persianDigits ? 'PASS' : 'FAIL') . PHP_EOL;
echo "  dedup_key یکسان برای دو نگارش عنوان: " . ($dedupSame ? 'PASS' : 'FAIL') . PHP_EOL;
echo $line . PHP_EOL;

// attributes_map
echo "تست attributes_map (ZWNJ / ی-ک عربی / ارقام فارسی): PASS={$attrPass} FAIL={$attrFail}" . PHP_EOL;
foreach ($attrErrors as $ae) {
    echo "  ✗ {$ae}" . PHP_EOL;
}
echo $line . PHP_EOL;

$allOk = ($fail === 0) && $idempotent && $normSame && $persianDigits && $dedupSame && ($attrFail === 0);
echo "نتیجه‌ی نهایی: " . ($allOk ? 'PASS' : 'FAIL') . PHP_EOL;
echo $line . PHP_EOL;

exit($allOk ? 0 : 1);
