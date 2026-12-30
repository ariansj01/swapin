<?php
/**
 * سواپین — غنی‌سازی آگهی‌های دیوار (پیش از دیپلوی)
 *
 * دو کار انجام می‌دهد (فعلاً فقط روی آگهی‌های منبع «divar»):
 *   ۱) ویژگی‌های الزامی هر دسته را تضمین می‌کند و در صورت نبود، از روی
 *      عنوان/مسیر دسته/توضیح استخراج و پر می‌کند (بدون جعل داده).
 *   ۲) متن «در ازای این کالا به دنبال چه چیزی هستم» را با تمپلیت‌های متنوع و
 *      انتخاب تصادفیِ پایدار (بر اساس ad_id) می‌سازد.
 *
 * خروجی: به‌صورت پیش‌فرض روی همان فایل ورودی به‌روزرسانی می‌شود و به هر رکورد
 * این کلیدها اضافه می‌کند (idempotent):
 *   - site_attrs    : ویژگی‌ها با کلیدهای استاندارد سایت (brand/model/…)
 *   - condition     : کد وضعیت کالا (new/like_new/good/fair/poor)
 *   - want_in_return: متن خواسته‌ی معاوضه
 *   - enrich        : { required_filled: [...], required_missing: [...] }
 *
 * اجرا (از ریشه‌ی پروژه):
 *   php tools/market-enrich.php                       # پیش‌نمایش (dry-run)
 *   php tools/market-enrich.php --apply               # اعمال روی فایل
 *   php tools/market-enrich.php --source=divar        # فقط دیوار (پیش‌فرض)
 *   php tools/market-enrich.php --all-sources         # همه‌ی منابع
 *   php tools/market-enrich.php --in=market_deploy/market_data.json --apply
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

$ROOT = dirname(__DIR__);

// منبع حقیقت اسکیمای ویژگی‌ها و برچسب‌ها (تا کلیدهای بی‌برچسب تولید نشوند).
require_once $ROOT . '/includes/category_fields.php';
require_once $ROOT . '/includes/store.php';

$cfg = [
    'apply'   => false,
    'in'      => $ROOT . '/market_deploy/market_data.json',
    'out'     => '',
    'source'  => 'divar',
    'dump'    => 0,
    'emit'    => '',   // پوشه‌ی خروجی seed آماده‌ی ایمپورت به listings (ads.json + users.json)
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo 'استفاده: php tools/market-enrich.php [--apply] [--all-sources] [--source=divar] [--in=مسیر] [--out=مسیر] [--emit-dir=مسیر] [--dump=N]' . PHP_EOL;
        exit(0);
    }
    if ($arg === '--apply')       { $cfg['apply'] = true;  continue; }
    if ($arg === '--all-sources') { $cfg['source'] = '';   continue; }
    if (preg_match('/^--([a-zA-Z-]+)=(.*)$/s', $arg, $m)) {
        $k = $m[1]; $v = $m[2];
        if ($k === 'in')   { $cfg['in']  = $v; continue; }
        if ($k === 'out')  { $cfg['out'] = $v; continue; }
        if ($k === 'source'){ $cfg['source'] = trim($v); continue; }
        if ($k === 'dump') { $cfg['dump'] = max(0, (int) $v); continue; }
        if ($k === 'emit-dir') { $cfg['emit'] = rtrim(trim($v), "/\\"); continue; }
        fwrite(STDERR, "گزینه‌ی ناشناخته: --$k" . PHP_EOL);
        exit(2);
    }
    fwrite(STDERR, "آرگومان ناشناخته: $arg" . PHP_EOL);
    exit(2);
}

if (!is_file($cfg['in'])) {
    fwrite(STDERR, 'فایل ورودی پیدا نشد: ' . $cfg['in'] . PHP_EOL);
    exit(1);
}
if ($cfg['out'] === '') { $cfg['out'] = $cfg['in']; }

// ── پیکربندی: ویژگی‌های الزامی هر زیردسته (کلید استاندارد سایت) ──────────────────
// فقط ویژگی‌های «لازم»؛ موارد اپشنال (مثل سیستم‌عامل) اجباری نیستند.
$REQUIRED_SLUG = [
    'mobile-phones' => ['brand', 'model'],
    'tablet'        => ['brand', 'model'],
    'car'           => ['brand', 'model', 'car_year'],
    'apartment'     => ['area_sqm'],
    'villa'         => ['area_sqm'],
    'land'          => ['area_sqm'],
    'commercial'    => ['area_sqm'],
];

// کلید «نوع» در اسکیمای هر زیردسته (مقدار از نام دسته پر می‌شود تا بدون آن،
// ردیف نوع خالی بماند). کلیدها دقیقاً همان کلیدهای category_detail_schema هستند.
$TYPE_KEY = [
    'mobile-accessories'   => 'accessory_type',
    'audio-video'          => 'av_type',
    'camera'               => 'camera_type',
    'computer'             => 'computer_type',
    'game-consoles'        => 'console_type',
    'simcards'             => 'sim_type',
    'furniture'            => 'furniture_type',
    'carpet'               => 'carpet_type',
    'home-appliances'      => 'appliance_type',
    'kitchenware'          => 'kitchen_type',
    'watches'              => 'watch_type',
    'jewellery'            => 'jewel_type',
    'beauty'               => 'beauty_type',
    'accessories'          => 'acc_type',
    'toys'                 => 'toy_type',
    'books'                => 'book_type',
    'sports'               => 'sport_type',
    'bicycles'             => 'bike_type',
    'musical-instruments'  => 'instrument_type',
    'pets'                 => 'pet_type',
    'plants'               => 'plant_type',
    'art-collectibles'     => 'art_type',
    'building-materials'   => 'material_type',
    'tools'                => 'tool_type',
    'industrial-equipment' => 'equip_type',
    'services'             => 'service_type',
    'jobs'                 => 'job_title',
];

// نگاشت کلیدهای فارسی → کلید استاندارد سایت (فقط کلیدهایی که در اسکیمای سواپین
// وجود دارند؛ بقیه دور ریخته می‌شوند تا در بخش «ویژگی‌ها» برچسب انگلیسی ظاهر نشود).
$ALIAS = [
    // کالای دیجیتال
    'رنگ'                 => 'color',
    'حافظهٔ داخلی'       => 'storage',
    'حافظه داخلی'         => 'storage',
    'ظرفیت حافظه'         => 'storage',
    'مقدار رم'            => 'ram',
    'حافظه رم'            => 'ram',
    'سلامت باتری'         => 'battery_health',
    'گارانتی'             => 'warranty',
    'ضمانت'               => 'warranty',
    'اندازه صفحه‌نمایش' => 'screen_size',
    'اپراتور'             => 'operator',
    'نوع سیم‌کارت'      => 'sim_type',
    'نوع شماره'           => 'number_type',
    // وسایل نقلیه
    'وضعیت بدنه'          => 'body_status',
    'گیربکس'              => 'gearbox',
    'نوع سوخت'            => 'fuel',
    'کارکرد'              => 'mileage_km',
    'کیلومتر'             => 'mileage_km',
    'نوع قطعه'            => 'part_type',
    'برند خودرو'          => 'car_brand',
    'اصالت'               => 'origin',
    // املاک
    'متراژ'               => 'area_sqm',
    'متراژ ویلا'          => 'area_sqm',
    'متراژ زمین'          => 'area_sqm',
    'اتاق'                => 'rooms',
    'تعداد اتاق'          => 'rooms',
    'طبقه'                => 'floor',
    'طبقه ملک'            => 'floor',
    'پارکینگ'             => 'parking',
    'سند'                 => 'deed',
    // عمومی
    'نوع اسباب‌بازی'    => 'toy_type',
    'نوع ابزار'           => 'tool_type',
    'نوع مصالح و تجهیزات' => 'material_type',
    'جنس'                 => 'material',
    'سایز'                => 'size',
    'برند'                => 'brand',
    'مدل'                 => 'model',
];

// کلیدهای نشانگر «وضعیت» برای استخراج کد condition
$CONDITION_KEYS = ['وضعیت کالا', 'وضعیت'];
$CONDITION_MAP = [
    'نو'          => 'new',
    'آکبند'       => 'new',
    'پلمپ'        => 'new',
    'در حد نو'    => 'like_new',
    'درحدنو'      => 'like_new',
    'کارکرده'     => 'good',
    'خوب'         => 'good',
    'سالم'        => 'good',
    'نیاز به تعمیر' => 'fair',
    'متوسط'       => 'fair',
    'ضربه‌خورده' => 'fair',
    'ضعیف'        => 'poor',
];

// ── تمپلیت‌های متن «به دنبال چه چیزی» (متنوع و طبیعی) ──────────────────────────
// نکته: در متن‌ها از کاما («،» یا «,») استفاده نشده؛ چون listings/view.php متن را
// با کاما به چند «چیپ» تقسیم می‌کند و کاما باعث تکه‌تکه شدن جمله می‌شود.
$WANT_TPL = [
    'mobile-phones' => [
        'دنبال یه گوشی هم‌رده و سالم می‌گردم؛ بدون خط و خش باشه بهتره.',
        'به دنبال گوشی مشابه یا یه مدل بالاتر هستم.',
        'دنبال {brand} در همین رده می‌گردم؛ ترجیحاً با گارانتی.',
        'یه گوشی تمیز و بی‌خط‌وخش در همین رده می‌خوام.',
        'به دنبال گوشی با حافظه‌ی بیشتر هستم.',
        'دنبال گوشی مناسب کار روزمره می‌گردم.',
        'با گوشی هم‌ارزش یا یه مدل بالاتر معاوضه می‌کنم.',
        'دنبال گوشی مشابه با باتری سالم هستم.',
        'اگه گوشی هم‌رده‌ای داری پیشنهاد بده.',
        'به دنبال گوشی رجیستر‌شده و تمیز در همین رده هستم.',
        'یه گوشی در حد و اندازه‌ی همین می‌خوام؛ ترجیحاً با کارتن.',
        'دنبال گوشی هم‌رده می‌گردم؛ مدلش فرقی نمی‌کنه فقط سالم باشه.',
        'اگه یه گوشی تمیز و بی‌سروصدا داری بگو.',
        'دنبال گوشی‌ای هستم که کارکردش مثل همین باشه.',
        'ترجیح می‌دم با یه گوشی هم‌قیمت معاوضه کنم.',
        'به دنبال گوشی با دوربین بهتر در همین رده هستم.',
        'دنبال یه گوشی نو یا در حد نو می‌گردم.',
        'یه گوشی با رم و حافظه‌ی مشابه می‌خوام.',
    ],
    'cars' => [
        'دنبال یه خودروی اقتصادی‌تر یا موتور می‌گردم.',
        'به دنبال خودروی سالم در همین رده هستم.',
        'دنبال {brand} یا یه گزینه‌ی هم‌رده می‌گردم.',
        'خودرویی با کارکرد کمتر در همین حد می‌خوام.',
        'به دنبال معاوضه با خودروی اتوماتیک هستم.',
        'دنبال یه ماشین مناسب کار روزمره می‌گردم.',
        'با خودروی هم‌ارزش یا یه پله بالاتر معاوضه می‌کنم.',
        'دنبال خودرویی با بدنه‌ی سالم و فنی بی‌مشکل هستم.',
        'حاضرم با خودروی هم‌رده یا موتور معاوضه کنم.',
        'دنبال خودروی بی‌حادثه در همین رده می‌گردم.',
        'یه ماشین تمیز و بی‌معایب در همین حد می‌خوام.',
        'دنبال خودروی هم‌رده می‌گردم؛ فرقی نمی‌کنه فقط فنی سالم باشه.',
        'اگه یه ماشین هم‌قیمت داری پیشنهاد بده.',
        'ترجیح می‌دم با یه خودروی هم‌رده معاوضه کنم.',
        'دنبال خودرویی با کارکرد کمتر می‌گردم.',
        'به دنبال معاوضه با یه ماشین اتوماتیک و تمیز هستم.',
        'یه خودرو در حد همین می‌خوام؛ مدلش مهم نیست سالم باشه.',
        'دنبال سواری هم‌رده یا یه پله بالاتر هستم.',
    ],
    'real-estate' => [
        'دنبال ملک یا واحدی در همین محدوده می‌گردم.',
        'به دنبال معاوضه با ملک یا مغازه هستم.',
        'دنبال واحدی با متراژ مشابه هستم.',
        'دنبال ملک مناسب سرمایه‌گذاری می‌گردم.',
        'دنبال زمین یا واحد در همین رده هستم.',
        'با ملک هم‌ارزش در همین منطقه معاوضه می‌کنم.',
        'دنبال واحد یا ملکی با شرایط مشابه هستم.',
        'دنبال ملک یا مغازه‌ای در همین حدود می‌گردم.',
        'حاضرم با ملک یا واحد هم‌ارزش معاوضه کنم.',
        'دنبال ملکی با موقعیت مشابه هستم.',
        'یه واحد در همین محدوده و متراژ می‌خوام.',
        'دنبال ملک هم‌رده می‌گردم؛ کلید نخورده باشه بهتره.',
        'اگه ملک یا واحدی در همین حد داری بگو.',
        'ترجیح می‌دم با یه ملک هم‌قیمت معاوضه کنم.',
        'دنبال واحد یا مغازه‌ای با موقعیت مشابه می‌گردم.',
        'به دنبال معاوضه با ملک مسکونی در همین منطقه هستم.',
        'یه ملک هم‌رده در همین محله می‌خوام.',
        'دنبال واحد یا زمینی در همین حدود هستم.',
    ],
    'electronics' => [
        'دنبال یه وسیله‌ی دیجیتال هم‌ارزش می‌گردم.',
        'به دنبال یه گجت مشابه هستم.',
        'دنبال لوازم دیجیتال سالم در همین رده می‌گردم.',
        'با گجت یا لوازم جانبی هم‌ارزش معاوضه می‌کنم.',
        'دنبال یه گزینه‌ی هم‌رده در دنیای دیجیتال هستم.',
        'به دنبال یه گجت یا وسیله‌ی دیجیتال تمیز هستم.',
        'دنبال یه وسیله‌ی دیجیتال سالم با شرایط مشابه می‌گردم.',
        'با وسیله‌ی دیجیتال هم‌ارزش معاوضه می‌کنم.',
        'دنبال چیزی در همین رده‌ی دیجیتال هستم.',
        'یه گجت هم‌رده با کیفیت مشابه می‌خوام.',
        'به دنبال یه گجت سالم و کاربردی در همین رده هستم.',
        'دنبال یه وسیله‌ی برقی هم‌رده می‌گردم.',
        'اگه یه گجت هم‌قیمت داری پیشنهاد بده.',
        'ترجیح می‌دم با یه وسیله‌ی دیجیتال هم‌رده معاوضه کنم.',
        'دنبال لوازم جانبی دیجیتال در همین رده می‌گردم.',
        'یه گجت یا لوازم برقی در همین حد می‌خوام.',
        'به دنبال یه گزینه‌ی دیجیتال مشابه هستم.',
        'دنبال چیزی تو مایه‌های همین می‌گردم.',
    ],
    'home-kitchen' => [
        'دنبال وسیله‌ی مشابه برای خونه می‌گردم.',
        'به دنبال یه وسیله‌ی هم‌ارزش برای خونه هستم.',
        'دنبال لوازم خونه در همین رده می‌گردم.',
        'با وسیله‌ی خونه‌ی هم‌ارزش معاوضه می‌کنم.',
        'یه گزینه‌ی هم‌رده برای خونه می‌خوام.',
        'دنبال لوازم خانگی سالم در همین حدود می‌گردم.',
        'به دنبال یه وسیله‌ی تمیز با کارکرد خوب هستم.',
        'با لوازم خونه یا آشپزخانه معاوضه می‌کنم.',
        'دنبال وسیله‌ای مشابه برای خونه هستم.',
        'یه وسیله‌ی خونه‌ی هم‌رده می‌خوام.',
        'دنبال یه وسیله‌ی خونه‌ی سالم می‌گردم.',
        'به دنبال لوازم برقی خونه در همین رده هستم.',
        'اگه یه وسیله‌ی خونه‌ی هم‌قیمت داری بگو.',
        'ترجیح می‌دم با لوازم خونه‌ی هم‌رده معاوضه کنم.',
        'دنبال چیزی برای خونه در همین رده می‌گردم.',
        'یه وسیله‌ی خانگی هم‌رده می‌خوام.',
        'دنبال لوازم خونه در حد همین می‌گردم.',
        'به دنبال یه گزینه‌ی دیگه برای خونه هستم.',
    ],
    'personal-items' => [
        'دنبال وسیله‌ی مشابه می‌گردم.',
        'به دنبال یه گزینه‌ی هم‌ارزش هستم.',
        'دنبال یه وسیله در همین رده می‌گردم.',
        'با کالای هم‌ارزش معاوضه می‌کنم.',
        'یه وسیله‌ی هم‌رده می‌خوام.',
        'دنبال یه وسیله‌ی سالم و تمیز هستم.',
        'به دنبال کالای مشابه در همین رده هستم.',
        'با وسیله‌ی هم‌ارزش معاوضه می‌کنم؛ پیشنهاد بده.',
        'دنبال چیزی در همین رده می‌گردم.',
        'یه گزینه‌ی هم‌ارزش می‌خوام.',
        'دنبال یه وسیله‌ی تمیز در همین حد هستم.',
        'به دنبال کالای هم‌رده می‌گردم.',
        'اگه یه وسیله‌ی هم‌قیمت داری پیشنهاد بده.',
        'ترجیح می‌دم با یه وسیله‌ی هم‌رده معاوضه کنم.',
        'دنبال یه کالای مشابه و سالم می‌گردم.',
        'یه وسیله در همین رده می‌خوام.',
        'به دنبال گزینه‌ای در همین حد هستم.',
        'دنبال یه وسیله‌ی دیگه در همین رده می‌گردم.',
    ],
    'leisure-hobbies' => [
        'دنبال یه گزینه‌ی تفریحی هم‌ارزش می‌گردم.',
        'به دنبال لوازم سرگرمی مشابه هستم.',
        'دنبال یه وسیله‌ی سرگرمی در همین رده می‌گردم.',
        'با لوازم تفریحی هم‌ارزش معاوضه می‌کنم.',
        'یه گزینه‌ی هم‌رده برای اوقات فراغت می‌خوام.',
        'دنبال چیز مشابه در همین رده می‌گردم.',
        'به دنبال یه وسیله‌ی هم‌ارزش برای سرگرمی هستم.',
        'با چیزی هم‌ارزش در همین رده معاوضه می‌کنم.',
        'دنبال یه گزینه‌ی تفریحی دیگه می‌گردم.',
        'یه چیز هم‌رده برای سرگرمی می‌خوام.',
        'دنبال لوازم تفریحی و سرگرمی می‌گردم.',
        'به دنبال یه وسیله‌ی سرگرمی هم‌رده هستم.',
        'اگه یه وسیله‌ی تفریحی هم‌قیمت داری بگو.',
        'ترجیح می‌دم با لوازم سرگرمی هم‌رده معاوضه کنم.',
        'دنبال یه گزینه برای اوقات فراغت در همین رده می‌گردم.',
        'یه وسیله‌ی سرگرمی هم‌رده می‌خوام.',
        'به دنبال چیزی برای تفریح در همین حد هستم.',
        'دنبال یه وسیله‌ی هم‌رده سرگرمی می‌گردم.',
    ],
    'tools-equipment' => [
        'دنبال ابزار یا تجهیزات هم‌ارزش می‌گردم.',
        'به دنبال یه ابزار مشابه هستم.',
        'دنبال ابزاری در همین رده می‌گردم.',
        'با ابزار یا تجهیزات هم‌ارزش معاوضه می‌کنم.',
        'یه ابزار هم‌رده می‌خوام.',
        'دنبال یه ابزار سالم و کاربردی هستم.',
        'به دنبال تجهیزات مشابه در همین رده هستم.',
        'با ابزار هم‌ارزش معاوضه می‌کنم؛ پیشنهاد بده.',
        'دنبال یه ابزار یا تجهیزات هم‌رده می‌گردم.',
        'یه ابزار مشابه می‌خوام.',
        'دنبال یه ابزار کاربردی در همین حد می‌گردم.',
        'به دنبال تجهیزات هم‌رده هستم.',
        'اگه یه ابزار هم‌قیمت داری پیشنهاد بده.',
        'ترجیح می‌دم با ابزار یا تجهیزات هم‌رده معاوضه کنم.',
        'دنبال یه ابزار سالم در همین رده می‌گردم.',
        'یه تجهیزات هم‌رده می‌خوام.',
        'به دنبال ابزار یا تجهیزات مشابه هستم.',
        'دنبال یه ابزار هم‌رده و کاربردی می‌گردم.',
    ],
    'jobs-services' => [
        'به دنبال همکاری یا خدمت متقابل هستم.',
        'دنبال معاوضه‌ی خدمت هستم.',
        'آماده‌ی ارائه‌ی خدمت در ازای کالا یا خدمت مشابه هستم.',
        'دنبال مشتری یا همکار در همین زمینه می‌گردم.',
        'خدمتم را با خدمت یا کالای هم‌ارزش معاوضه می‌کنم.',
        'آماده‌ی همکاری در ازای کالا یا خدمت هستم.',
        'دنبال معاوضه‌ی خدمت با کالای هم‌ارزش هستم.',
        'برای همین کار دنبال همکار یا مشتری می‌گردم.',
        'خدمت من در ازای کالا یا خدمت مشابه؛ پیشنهاد بده.',
        'دنبال همکاری یا معاوضه‌ی خدمت در همین زمینه هستم.',
        'این خدمت را با کالا یا خدمت هم‌ارزش معاوضه می‌کنم.',
        'دنبال یه همکار یا مشتری در همین حرفه می‌گردم.',
        'اگه کالا یا خدمت هم‌ارزشی داری پیشنهاد بده.',
        'آماده‌ام خدمتم را با چیزی هم‌ارزش معاوضه کنم.',
        'دنبال معاوضه یا همکاری در همین زمینه هستم.',
        'خدمتم را با خدمت یا کالای هم‌رده عوض می‌کنم.',
        'به دنبال همکاری یا مشتری در همین کار هستم.',
        'دنبال یه معاوضه‌ی خدمت منصفانه هستم.',
    ],
    '_default' => [
        'دنبال کالای هم‌ارزش می‌گردم.',
        'به دنبال معاوضه با کالای مشابه هستم.',
        'دنبال چیزی در همین رده می‌گردم؛ پیشنهاد بده.',
        'با کالای هم‌ارزش معاوضه می‌کنم.',
        'یه گزینه‌ی هم‌ارزش می‌خوام.',
        'به دنبال کالای مشابه در همین رده هستم.',
        'با چیزی هم‌ارزش معاوضه می‌کنم؛ پیشنهاد بده.',
        'دنبال گزینه‌ی هم‌رده‌ای هستم.',
        'دنبال یه کالای مشابه و سالم می‌گردم.',
        'به دنبال یه گزینه‌ی هم‌ارزش در همین رده هستم.',
        'یه کالای هم‌رده می‌خوام.',
        'دنبال چیزی هم‌ارزش در همین رده می‌گردم.',
        'اگه کالای هم‌ارزشی داری پیشنهاد بده.',
        'ترجیح می‌دم با یه کالای هم‌رده معاوضه کنم.',
        'دنبال یه گزینه در همین رده می‌گردم.',
        'به دنبال کالای هم‌ارزش هستم.',
        'یه گزینه‌ی مشابه می‌خوام.',
        'دنبال کالای مشابهی در همین حد می‌گردم.',
    ],
];

// ── جمله‌های «ترجیحات» وابسته به خودِ آگهی ─────────────────────────────────────
// به هر متن یک جملهٔ دوم اضافه می‌شود که به داده‌ی همان آگهی اشاره می‌کند
// (برند/مدل/سال ساخت/شهر) تا متن‌ها تکراری و ماشینی به‌نظر نرسند. قالب‌هایی که
// توکن‌شان در آگهی موجود نیست، هنگام انتخاب رد می‌شوند.
$WANT_TAIL = [
    'mobile-phones' => [
        'ترجیحاً سالم و بی‌خط‌وخش باشه',
        'اگه {brand} داری پیشنهاد بده',
        'با باتری سالم و کارکرد خوب بهتره',
        'ترجیحاً {brand} یا یه مدل هم‌رده',
        'مدلش مهم نیست فقط سالم باشه',
        'حافظه‌ی بیشتر امتیاز داره',
        'اگه گارانتی داره بهتره',
        'ترجیحاً با کارتن و متعلقات',
        'اگه {brand} {model} داری بگو',
        'با رجیستر سالم مشکلی ندارم',
    ],
    'cars' => [
        'ترجیحاً فنی سالم و بی‌نیاز به تعمیر باشه',
        'اگه {brand} داری پیشنهاد بده',
        'کارکرد کمتر امتیاز داره',
        'ترجیحاً اتوماتیک',
        'اگه بدنه بی‌خط‌وخش باشه بهتره',
        'ترجیحاً مدل {year} به بالا',
        'اگه {brand} {model} داری بگو',
        'فرقی نمی‌کنه فقط فنی سالم باشه',
        'با موتور یا خودروی هم‌رده هم اوکی‌ام',
        'اگه بی‌حادثه باشه بهتره',
    ],
    'real-estate' => [
        'ترجیحاً کلید نخورده باشه',
        'اگه در {city} باشه بهتره',
        'متراژ مشابه امتیاز داره',
        'ترجیحاً سنددار و آماده',
        'اگه واحد نوساز باشه بهتره',
        'موقعیت مکانی مهمه',
        'اگه پارکینگ داشته باشه بهتره',
        'فرقی نمی‌کنه فقط شرایطش مشابه باشه',
        'با مغازه یا واحد اداری هم اوکی‌ام',
        'اگه در همین محدوده باشه پیشنهاد بده',
    ],
    'electronics' => [
        'ترجیحاً سالم و بی‌عیب باشه',
        'اگه {brand} داری پیشنهاد بده',
        'اگه کارکرد خوبی داره بهتره',
        'ترجیحاً {brand} یا یه برند هم‌رده',
        'فرقی نمی‌کنه فقط سالم باشه',
        'اگه متعلقاتش کامل باشه بهتره',
        'اگه گارانتی داره بهتره',
        'اگه {brand} {model} داری بگو',
        'با یه گجت هم‌رده هم اوکی‌ام',
    ],
    'home-kitchen' => [
        'ترجیحاً سالم و بی‌عیب باشه',
        'اگه {brand} داری پیشنهاد بده',
        'اگه کارکرد خوبی داره بهتره',
        'فرقی نمی‌کنه فقط سالم باشه',
        'ترجیحاً تمیز و بدون خط‌وخش',
        'اگه متعلقاتش کامل باشه بهتره',
        'با یه وسیله‌ی خونه‌ی هم‌رده هم اوکی‌ام',
        'اگه نو یا در حد نو باشه بهتره',
        'اگه برند معتبر باشه امتیاز داره',
    ],
    'personal-items' => [
        'ترجیحاً سالم و تمیز باشه',
        'اگه {brand} داری پیشنهاد بده',
        'فرقی نمی‌کنه فقط سالم باشه',
        'اگه نو یا در حد نو باشه بهتره',
        'اگه کیفیت خوبی داره بهتره',
        'با یه وسیله‌ی هم‌ارزش هم اوکی‌ام',
        'اگه کامل و بی‌عیب باشه بهتره',
        'اگه برند خوبی باشه امتیاز داره',
    ],
    'leisure-hobbies' => [
        'ترجیحاً سالم و کامل باشه',
        'اگه {brand} داری پیشنهاد بده',
        'فرقی نمی‌کنه فقط سالم باشه',
        'اگه متعلقاتش کامل باشه بهتره',
        'اگه نو یا در حد نو باشه بهتره',
        'با یه وسیله‌ی تفریحی هم‌رده هم اوکی‌ام',
        'اگه کیفیت خوبی داره بهتره',
        'ترجیحاً تمیز و بی‌عیب',
    ],
    'tools-equipment' => [
        'ترجیحاً سالم و کارآمد باشه',
        'اگه {brand} داری پیشنهاد بده',
        'فرقی نمی‌کنه فقط سالم باشه',
        'اگه کارکرد خوبی داره بهتره',
        'اگه کامل و بی‌عیب باشه بهتره',
        'با یه ابزار هم‌رده هم اوکی‌ام',
        'ترجیحاً در حد نو',
        'اگه برند معتبری باشه امتیاز داره',
    ],
    'jobs-services' => [
        'اگه کالا یا خدمت هم‌ارزشی داری پیشنهاد بده',
        'در همین زمینه آماده‌ی همکاری‌ام',
        'اگه خدمت مشابهی داری در تماس باش',
        'با کالای هم‌ارزش هم اوکی‌ام',
        'فرقی نمی‌کنه فقط منصفانه باشه',
    ],
    '_default' => [
        'ترجیحاً سالم و تمیز باشه',
        'اگه {brand} داری پیشنهاد بده',
        'فرقی نمی‌کنه فقط سالم باشه',
        'اگه در حد نو باشه بهتره',
        'اگه کیفیت خوبی داره بهتره',
        'با چیزی هم‌ارزش هم اوکی‌ام',
        'اگه کامل و بی‌عیب باشه بهتره',
    ],
];

// ── اجرا ─────────────────────────────────────────────────────────────────────
$data = json_decode((string) file_get_contents($cfg['in']), true);
if (!is_array($data) || !isset($data['records']) || !is_array($data['records'])) {
    fwrite(STDERR, 'ساختار فایل ورودی نامعتبر است (کلید records پیدا نشد).' . PHP_EOL);
    exit(1);
}

echo 'ورودی: ' . $cfg['in'] . PHP_EOL;
echo 'حالت: ' . ($cfg['apply'] ? 'اجرای واقعی' : 'پیش‌نمایش (dry-run)')
    . '   |   منبع: ' . ($cfg['source'] !== '' ? $cfg['source'] : 'همه') . PHP_EOL;

$byGroup = [];
$touched = 0;
$totalMissing = 0;

foreach ($data['records'] as &$r) {
    if ($cfg['source'] !== '' && (string) ($r['source'] ?? '') !== $cfg['source']) {
        continue;
    }
    $group = (string) ($r['category_group'] ?? '');
    $slug  = map_site_slug($group, (string) ($r['category_name'] ?? ''), (string) ($r['category_path'] ?? ''));
    $out = enrich_record($r, $group, $slug, $ALIAS, $CONDITION_KEYS, $CONDITION_MAP, $REQUIRED_SLUG, $TYPE_KEY, $WANT_TPL, $WANT_TAIL);
    $touched++;
    $byGroup[$slug]['n']            = ($byGroup[$slug]['n'] ?? 0) + 1;
    $byGroup[$slug]['filled']       = ($byGroup[$slug]['filled'] ?? 0) + ($out['filled'] !== [] ? 1 : 0);
    $byGroup[$slug]['missing']      = ($byGroup[$slug]['missing'] ?? 0) + count($out['missing']);
    $byGroup[$slug]['filled_keys']  = array_merge($byGroup[$slug]['filled_keys'] ?? [], $out['filled']);
    $byGroup[$slug]['missing_keys'] = array_merge($byGroup[$slug]['missing_keys'] ?? [], $out['missing']);
    $totalMissing += count($out['missing']);

    $r['site_slug']      = $slug;
    $r['site_attrs']     = $out['site_attrs'];
    $r['condition']      = $out['condition'];
    $r['want_in_return'] = $out['want_in_return'];
    $r['enrich']         = ['required_filled' => $out['filled'], 'required_missing' => $out['missing']];
}
unset($r);

// ── گزارش ────────────────────────────────────────────────────────────────────
echo PHP_EOL . 'رکوردهای پردازش‌شده: ' . $touched . PHP_EOL;
ksort($byGroup);
foreach ($byGroup as $g => $s) {
    $fk = array_count_values($s['filled_keys'] ?? []);
    $mk = array_count_values($s['missing_keys'] ?? []);
    $fkStr = $fk ? implode(', ', array_map(fn($k, $v) => "$k:$v", array_keys($fk), $fk)) : '—';
    $mkStr = $mk ? implode(', ', array_map(fn($k, $v) => "$k:$v", array_keys($mk), $mk)) : '—';
    printf("▶ %-16s %2d آگهی | نیازمند تکمیل: %d | پرشده: %s | باقی‌مانده: %s\n",
        $g, $s['n'], $s['filled'], $fkStr, $mkStr);
}
echo 'جمع کل ویژگی‌های باقی‌مانده (قابل استخراج نبود): ' . $totalMissing . PHP_EOL;

// نمونه‌ی متن‌ها
$shown = 0;
foreach ($data['records'] as $r) {
    if (($cfg['source'] !== '' && (string) ($r['source'] ?? '') !== $cfg['source'])) { continue; }
    if (!isset($r['want_in_return'])) { continue; }
    if ($shown >= ($cfg['dump'] > 0 ? $cfg['dump'] : 0)) { break; }
    echo '   • [' . $r['category_group'] . '] ' . mb_substr((string) $r['title'], 0, 40)
        . '  →  ' . $r['want_in_return'] . PHP_EOL;
    $shown++;
}

if ($cfg['apply']) {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (file_put_contents($cfg['out'], $json) === false) {
        fwrite(STDERR, 'نوشتن خروجی ناموفق بود: ' . $cfg['out'] . PHP_EOL);
        exit(1);
    }
    echo PHP_EOL . '✓ ذخیره شد: ' . $cfg['out'] . '  (' . round(strlen($json) / 1048576, 2) . ' MB)' . PHP_EOL;

    // خروجی seed آماده‌ی ایمپورت به جدول listings سایت (ads.json + users.json).
    if ($cfg['emit'] !== '') {
        emit_listings_seed($cfg['emit'], $data['records'], $cfg['source'], $ROOT);
    }
} else {
    echo PHP_EOL . '(پیش‌نمایش؛ برای اعمال «--apply» بدهید)' . PHP_EOL;
}

// ── توابع ────────────────────────────────────────────────────────────────────

/** غنی‌سازی یک رکورد. */
function enrich_record(array $r, string $group, string $slug, array $alias, array $condKeys, array $condMap, array $requiredSlug, array $typeKey, array $wantTpl, array $wantTail): array
{
    $raw = $r['attributes'] ?? [];
    if ($raw instanceof stdClass) { $raw = (array) $raw; }
    if (!is_array($raw)) { $raw = []; }

    // ۱) نگاشت کلیدهای فارسی → کلیدهای استاندارد سایت
    $site = [];
    foreach ($raw as $k => $v) {
        $k = trim((string) $k);
        $v = is_scalar($v) ? trim((string) $v) : '';
        if ($k === '' || $v === '') { continue; }
        $std = $alias[$k] ?? '';
        if ($std !== '') { $site[$std] = $v; }
    }

    // ۲) برند و مدل
    $brand = '';
    $model = '';
    if (!empty($site['brand'])) { $brand = $site['brand']; }
    if (!empty($site['model'])) { $model = $site['model']; }
    $combined = (string) ($raw['برند و مدل'] ?? '');
    if ($combined !== '' && ($brand === '' || $model === '')) {
        [$b, $m] = split_brand_model($combined);
        if ($brand === '') { $brand = $b; }
        if ($model === '') { $model = $m; }
    }
    // fallback از نام دسته برای کالاهای دیجیتال
    if (in_array($slug, ['mobile-phones', 'tablet', 'laptop'], true) && ($brand === '' || $model === '')) {
        [$b, $m] = split_brand_model((string) ($r['category_name'] ?? ''));
        if ($brand === '') { $brand = $b; }
        if ($model === '') { $model = $m; }
    }
    // fallback از مسیر دسته برای خودرو
    if ($slug === 'car' && ($brand === '' || $model === '')) {
        $seg = path_segments((string) ($r['category_path'] ?? ''));
        // مثل: وسایل نقلیه / خودرو / خودرو سواری و وانت / بنز / کلاس C / C200 معمولی
        if (count($seg) >= 3) {
            if ($brand === '') { $brand = $seg[count($seg) - 3]; }
            if ($model === '') { $model = $seg[count($seg) - 1]; }
        }
    }
    if ($brand !== '') { $site['brand'] = $brand; }
    if ($model !== '') { $site['model'] = $model; }

    // ۳) پرشدن ویژگی‌های الزامی همان زیردسته
    $need    = required_keys_for_slug($slug, $requiredSlug, $typeKey);
    $filled  = [];
    $missing = [];
    foreach ($need as $key) {
        if (!empty($site[$key])) { continue; }
        $val = fill_required_value($key, $r, $raw, $site);
        if ($val !== '') {
            $site[$key] = $val;
            $filled[] = $key;
        } else {
            $missing[] = $key;
        }
    }

    // ۴) کد وضعیت کالا
    $condition = derive_condition($raw, $r, $condKeys, $condMap);
    if ($condition !== '') { $site['condition'] = $condition; }

    // ۵) متن «به دنبال چه چیزی» (تمپلیت‌ها بر اساس گروه دسته)
    $want = make_want($group, $r, $site, $wantTpl, $wantTail);

    return [
        'site_attrs'     => $site,
        'condition'      => $condition !== '' ? $condition : null,
        'want_in_return' => $want,
        'filled'         => $filled,
        'missing'        => $missing,
    ];
}

/** ویژگی‌های الزامی یک زیردسته بر اساس اسلاگ. */
function required_keys_for_slug(string $slug, array $requiredSlug, array $typeKey): array
{
    if (isset($requiredSlug[$slug])) { return $requiredSlug[$slug]; }
    if (!empty($typeKey[$slug])) { return [$typeKey[$slug]]; }
    return [];
}

/** تقسیم «برند و مدل» به برند و مدل. */
function split_brand_model(string $s): array
{
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    if ($s === '') { return ['', '']; }
    $parts = preg_split('/\s+/u', $s, 2) ?: [];
    return [$parts[0] ?? '', $parts[1] ?? ''];
}

/** قطعه‌های مسیر دسته. */
function path_segments(string $path): array
{
    $parts = preg_split('/[>|\/]+/u', $path) ?: [];
    return array_values(array_filter(array_map('trim', $parts), static fn($x) => $x !== ''));
}

/** مقدار یک ویژگی الزامی را از روی داده/عنوان/مسیر استخراج می‌کند. */
function fill_required_value(string $key, array $r, array $raw, array $site): string
{
    $title = (string) ($r['title'] ?? '');
    $desc  = (string) ($r['description'] ?? '');
    $cat   = (string) ($r['category_name'] ?? '');

    if ($key === 'item_type') {
        // نوع کالا: نام برگ دسته؛ اگر خالی بود، از عنوان
        if ($cat !== '') { return $cat; }
        return mb_substr($title, 0, 40);
    }
    if ($key === 'car_year') {
        foreach (['سال تولید', 'مدل (سال تولید)', 'سال ساخت', 'مدل'] as $k) {
            if (!empty($raw[$k])) { return (string) $raw[$k]; }
        }
        // از عنوان: ۱۳۹۶ / 2014 / مدل ۲۰۱۴
        if (preg_match('/(1[34][0-9]{2})/u', $title, $m)) { return $m[1]; }
        if (preg_match('/(19|20)\d{2}/u', $title, $m)) { return $m[0]; }
        return '';
    }
    if ($key === 'area_sqm') {
        foreach (['متراژ', 'متراژ ویلا', 'متراژ زمین'] as $k) {
            if (!empty($raw[$k])) { return (string) $raw[$k]; }
        }
        if (preg_match('/(\d{2,4})\s*متر/u', $title, $m)) { return $m[1]; }
        return '';
    }
    if ($key === 'brand') {
        [$b,] = split_brand_model((string) ($raw['برند و مدل'] ?? $cat));
        return $b;
    }
    if ($key === 'model') {
        [, $m] = split_brand_model((string) ($raw['برند و مدل'] ?? $cat));
        return $m;
    }
    // کلیدهای «نوع» (furniture_type، tool_type، job_title و ...): از نام برگ دسته.
    if ($cat !== '') { return $cat; }
    return mb_substr($title, 0, 40);
}

/** استخراج کد وضعیت کالا. */
function derive_condition(array $raw, array $r, array $condKeys, array $condMap): string
{
    foreach ($condKeys as $ck) {
        $v = trim((string) ($raw[$ck] ?? ''));
        if ($v === '') { continue; }
        if (isset($condMap[$v])) { return $condMap[$v]; }
        foreach ($condMap as $needle => $code) {
            if (mb_strpos($v, $needle) !== false) { return $code; }
        }
    }
    // از عنوان
    $title = (string) ($r['title'] ?? '');
    foreach (['آکبند' => 'new', 'نو' => 'new', 'در حد نو' => 'like_new', 'کارکرده' => 'good'] as $needle => $code) {
        if (mb_strpos($title, $needle) !== false) { return $code; }
    }
    return '';
}

/** آیا همهٔ توکن‌های موجود در یک قالب، مقدار متناظرشان در آگهی موجود است؟ */
function want_tokens_ok(string $tpl, array $tokOk): bool
{
    foreach ($tokOk as $tk => $ok) {
        if (str_contains($tpl, $tk) && !$ok) { return false; }
    }
    return true;
}

/** پاک‌سازی متن: کاما → « و » (تا در listings/view.php به چند چیپ شکسته نشود). */
function clean_want_text(string $s): string
{
    $s = str_replace(['،', ','], ' و ', $s);
    $s = preg_replace('/\s{2,}/u', ' ', $s) ?? $s;
    $s = str_replace([' و  و ', '؛ ،'], [' و ', '؛'], $s);
    return trim($s);
}

/**
 * آیا جملهٔ ترجیح، واژه‌ی محتوایی مشترکی با جملهٔ پایه دارد؟ (برای پرهیز از
 * تکرار مثل «بی‌حادثه … بی‌حادثه» که لحن را ماشینی می‌کند.)
 */
function want_redundant(string $base, string $tail): bool
{
    static $stop = [
        'ترجیحا' => 1, 'ترجیح' => 1, 'بهتره' => 1, 'باشه' => 1, 'باشه' => 1,
        'داری' => 1, 'پیشنهاد' => 1, 'بگو' => 1, 'فرقی' => 1, 'نمیکنه' => 1,
        'همرده' => 1, 'همارزش' => 1, 'همقیمت' => 1, 'درحد' => 1, 'همین' => 1,
        'میگردم' => 1, 'میخوام' => 1, 'دنبال' => 1, 'اوکیام' => 1, 'امتیاز' => 1,
        'داره' => 1, 'حدودی' => 1, 'بیشتر' => 1,
    ];
    $clean = static fn(string $s): string => (string) preg_replace('/[\x{064B}-\x{0652}]/u', '', $s);
    $tailC = $clean($tail);
    $baseC = $clean($base);
    if (!preg_match_all('/[\x{0600}-\x{06FF}]{4,}/u', $tailC, $m)) { return false; }
    foreach ($m[0] as $w) {
        if (isset($stop[$w])) { continue; }
        if (mb_strpos($baseC, $w) !== false) { return true; }
    }
    return false;
}

/**
 * ساخت متن «به دنبال چه چیزی» — یک جملهٔ پایه (چرخش پایدار) + یک جملهٔ ترجیحِ
 * وابسته به خودِ آگهی (برند/مدل/سال/شهر). ترکیب این دو، متن‌ها را متنوع و
 * طبیعی می‌کند و از یکنواختیِ ماشینی جلوگیری می‌کند.
 */
function make_want(string $group, array $r, array $site, array $templates, array $tails): string
{
    static $seq = [];   // group => فهرست بُر‌خوردهٔ پایدار جمله‌های پایه
    static $pos = [];   // group => اندیس بعدی جملهٔ پایه
    static $tseq = [];  // group => فهرست بُر‌خوردهٔ پایدار جمله‌های ترجیح
    static $tpos = [];  // group => اندیس بعدی جملهٔ ترجیح

    $brand = (string) ($site['brand'] ?? '');
    $model = (string) ($site['model'] ?? '');
    $year  = (string) ($site['car_year'] ?? '');
    $city  = trim((string) ($r['city'] ?? ''));

    $repl = [
        '{brand}'     => $brand,
        '{item_type}' => (string) ($site['item_type'] ?? (string) ($r['category_name'] ?? '')),
        '{model}'     => $model,
        '{year}'      => $year,
        '{city}'      => $city,
    ];
    $tokOk = [
        '{brand}' => $brand !== '',
        '{model}' => $model !== '',
        // فقط سالِ تمیز (۲ تا ۴ رقم، فارسی یا لاتین)؛ بازه/متنِ نامرتب رد می‌شود.
        '{year}'  => (bool) preg_match('/^[0-9۰-۹]{2,4}$/u', $year),
        '{city}'  => $city !== '',
    ];

    // ── جملهٔ پایه: چرخش پایدار تا آگهی‌های پشت‌سرهم متن یکسان نگیرند ──
    $list = $templates[$group] ?? $templates['_default'];
    if (!isset($seq[$group])) {
        $l = array_values($list);
        $n = count($l);
        mt_srand(crc32('want:' . $group) & 0x7fffffff);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$l[$i], $l[$j]] = [$l[$j], $l[$i]];
        }
        $seq[$group] = $l;
        $pos[$group] = 0;
    }
    $l = $seq[$group];
    $n = count($l);
    $tpl = '';
    for ($t = 0; $t < $n; $t++) {
        $i = ($pos[$group] + $t) % $n;
        if (!want_tokens_ok($l[$i], $tokOk)) { continue; }
        $tpl = $l[$i];
        $pos[$group] = $i + 1;
        break;
    }
    if ($tpl === '') { $tpl = $l[$pos[$group] % $n]; $pos[$group]++; }

    $base = clean_want_text(strtr($tpl, $repl));

    // توکن‌هایی که جملهٔ پایه از آن‌ها استفاده کرده (تا در جملهٔ دوم تکرار نشوند).
    $used = [];
    foreach ($tokOk as $tk => $ok) { if (str_contains($tpl, $tk)) { $used[$tk] = true; } }

    // ── جملهٔ ترجیح: برای بیشتر آگهی‌ها اضافه می‌شود ولی نه همه (تنوع بیشتر) ──
    $tlist = $tails[$group] ?? $tails['_default'];
    if (!isset($tseq[$group])) {
        $tl = array_values($tlist);
        $tn = count($tl);
        mt_srand(crc32('wanttail:' . $group) & 0x7fffffff);
        for ($i = $tn - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$tl[$i], $tl[$j]] = [$tl[$j], $tl[$i]];
        }
        $tseq[$group] = $tl;
        $tpos[$group] = 0;
    }
    $adId = (string) ($r['ad_id'] ?? '');
    $addTail = (crc32('wtail-on:' . $adId) % 100) < 72;

    if ($addTail && !empty($tseq[$group])) {
        $tl = $tseq[$group];
        $tn = count($tl);
        for ($t = 0; $t < $tn; $t++) {
            $i = ($tpos[$group] + $t) % $tn;
            $cand = $tl[$i];
            if (!want_tokens_ok($cand, $tokOk)) { continue; }
            $dup = false;
            foreach ($used as $tk => $_) { if (str_contains($cand, $tk)) { $dup = true; break; } }
            if ($dup) { continue; }
            $tail = clean_want_text(strtr($cand, $repl));
            if (want_redundant($base, $tail)) { continue; }
            $sep = preg_match('/[.!؟?]$/u', $base) ? ' ' : '. ';
            $base = $base . $sep . $tail;
            $tpos[$group] = $i + 1;
            break;
        }
    }

    return trim($base);
}

/** تولید seed آماده‌ی ایمپورت به listings: ads.json + users.json در پوشه‌ی مقصد. */
function emit_listings_seed(string $dir, array $records, string $source, string $root): void
{
    @mkdir($dir, 0775, true);

    $ads = [];
    foreach ($records as $r) {
        if ($source !== '' && (string) ($r['source'] ?? '') !== $source) { continue; }
        if (!isset($r['site_attrs'])) { continue; } // فقط رکوردهای غنی‌شده
        $adId = (string) ($r['ad_id'] ?? '');
        if ($adId === '') { continue; }

        $group = (string) ($r['category_group'] ?? '');
        $slug  = (string) ($r['site_slug'] ?? '');
        if ($slug === '') {
            $slug = map_site_slug($group, (string) ($r['category_name'] ?? ''), (string) ($r['category_path'] ?? ''));
        }

        // مسیر تصاویر: حذف پیشوند «images/» تا listings-import با ($dir/images/<rel>) بخواند.
        $imgs = [];
        foreach ((array) ($r['local_images'] ?? []) as $rel) {
            $rel = (string) $rel;
            if (str_starts_with($rel, 'images/')) { $rel = substr($rel, 7); }
            if ($rel !== '') { $imgs[] = $rel; }
        }

        $price = $r['price'] ?? null;
        $ads[] = [
            'ad_id'           => $adId,
            'source'          => (string) ($r['source'] ?? ''),
            'group'           => $group,
            'category_slug'   => $slug,
            'title'           => (string) ($r['title'] ?? ''),
            'description'     => (string) ($r['description'] ?? ''),
            'condition'       => (string) ($r['condition'] ?? ''),
            'price'           => $price,
            'rent'            => $r['rent'] ?? null,
            'deposit'         => $r['deposit'] ?? null,
            'estimated_value' => $price,
            'city'            => (string) ($r['city'] ?? ''),
            'lat'             => $r['lat'] ?? null,
            'lng'             => $r['lng'] ?? null,
            'attrs'           => $r['site_attrs'],
            'posted_at'       => iso_to_dt($r['posted_at'] ?? null),
            'images'          => $imgs,
            'want_in_return'  => (string) ($r['want_in_return'] ?? ''),
        ];
    }

    $adsFile = $dir . '/ads.json';
    file_put_contents($adsFile, json_encode([
        'generated_at' => date('c'),
        'password'     => 'Swaapin@1404',
        'ads'          => $ads,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

    // کاربران نمونه: بازاستفاده از seed موجود (در صورت وجود).
    $usersSrc = $root . '/database/seed/market-import/users.json';
    $usersOut = $dir . '/users.json';
    if (is_file($usersSrc)) {
        copy($usersSrc, $usersOut);
    } elseif (!is_file($usersOut)) {
        file_put_contents($usersOut, json_encode(['password' => 'Swaapin@1404', 'users' => []], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    echo PHP_EOL . '✓ seed آماده‌ی listings: ' . $adsFile . '  (' . count($ads) . ' آگهی)' . PHP_EOL;
    echo '  کاربران: ' . $usersOut . '   |   تصاویر در: ' . $dir . '/images/...' . PHP_EOL;
}

/** ISO8601 → «Y-m-d H:i:s» (UTC) برای listings.created_at. */
function iso_to_dt(mixed $iso): ?string
{
    if (!is_string($iso) || trim($iso) === '') { return null; }
    $clean = preg_replace('/\.\d+/', '', $iso);
    $ts = strtotime($clean);
    return $ts === false ? null : gmdate('Y-m-d H:i:s', $ts);
}

/** نگاشت گروه/نام/مسیر دسته‌ی خام به اسلاگ زیردسته‌ی سایت. */
function map_site_slug(string $group, string $name, string $path): string
{
    $hay = ' ' . $name . ' ' . $path . ' ';

    // ۱) قواعد اختصاصی گروه (تا کلیدواژه‌های مشترک، دسته را اشتباه نکنند).
    $groupRules = [
        // «خدمات مالی، حقوقی و اداری» نباید به «ملک اداری» نگاشت شود.
        'jobs-services' => ['خدمات' => 'services', 'استخدام' => 'jobs', 'شغلی' => 'jobs', 'کاریابی' => 'jobs'],
        'real-estate'   => [
            'ویلا' => 'villa', 'زمین' => 'land', 'کلنگی' => 'land',
            'مغازه' => 'commercial', 'تجاری' => 'commercial', 'اداری' => 'commercial',
            'دفتر کار' => 'commercial', 'انبار' => 'commercial', 'غرفه' => 'commercial',
        ],
    ];
    foreach ($groupRules[$group] ?? [] as $needle => $slug) {
        if (mb_strpos($hay, $needle) !== false) { return $slug; }
    }

    // ۲) قواعد عمومی
    $rules = [
        'قطعات' => 'car-parts',
        // کالای دیجیتال
        'سیم‌کارت' => 'simcards', 'سیم کارت' => 'simcards',
        'تبلت' => 'tablet',
        'لپ‌تاپ' => 'laptop', 'لپ تاپ' => 'laptop',
        'رایانه' => 'computer', 'کامپیوتر' => 'computer',
        'کنسول' => 'game-consoles',
        'دوربین' => 'camera',
        'صوتی' => 'audio-video', 'هدفون' => 'audio-video', 'اسپیکر' => 'audio-video',
        'تلویزیون' => 'audio-video', 'پروژکتور' => 'audio-video',
        'لوازم جانبی' => 'mobile-accessories',
        'موبایل' => 'mobile-phones', 'گوشی' => 'mobile-phones',
        // لوازم خانه و آشپزخانه
        'مبلمان' => 'furniture', 'کمد' => 'furniture', 'دراور' => 'furniture',
        'میز و صندلی' => 'furniture', 'تختخواب' => 'furniture', 'میز عسلی' => 'furniture',
        'فرش' => 'carpet', 'موکت' => 'carpet', 'گلیم' => 'carpet', 'تابلوفرش' => 'carpet',
        'ظروف' => 'kitchenware', 'آشپزخانه' => 'kitchenware',
        'لوازم خانگی' => 'home-appliances', 'یخچال' => 'home-appliances',
        'لباسشویی' => 'home-appliances', 'جارو' => 'home-appliances',
        'پکیج' => 'home-appliances', 'آبگرمکن' => 'home-appliances', 'شوفاژ' => 'home-appliances',
        'کولر' => 'home-appliances', 'تهویه' => 'home-appliances',
        // لوازم شخصی
        'زیبایی' => 'beauty', 'آرایشی' => 'beauty', 'بهداشتی' => 'beauty',
        'ساعت' => 'watches',
        'طلا' => 'jewellery', 'جواهر' => 'jewellery', 'زیورآلات' => 'jewellery',
        'کیف' => 'accessories', 'چرم' => 'accessories',
        'کفش' => 'shoes',
        'پوشاک زنانه' => 'women-clothing', 'لباس زنانه' => 'women-clothing',
        'پوشاک مردانه' => 'men-clothing', 'لباس مردانه' => 'men-clothing',
        // سرگرمی و فراغت
        'اسباب‌بازی' => 'toys', 'اسباب بازی' => 'toys', 'سرگرمی' => 'toys',
        'کتاب' => 'books',
        'ورزشی' => 'sports', 'بدنسازی' => 'sports',
        'دوچرخه' => 'bicycles',
        'آلات موسیقی' => 'musical-instruments', 'موسیقی' => 'musical-instruments',
        'حیوانات' => 'pets', 'حیوان' => 'pets', 'پرندگان' => 'pets',
        'گیاه' => 'plants', 'گل و گیاه' => 'plants',
        'عتیقه' => 'art-collectibles', 'کلکسیون' => 'art-collectibles', 'آثار هنری' => 'art-collectibles',
        // مصالح، ابزار و تجهیزات
        'مصالح' => 'building-materials',
        'تجهیزات کسب‌وکار' => 'industrial-equipment',
        'تجهیزات صنعتی' => 'industrial-equipment', 'صنعتی' => 'industrial-equipment',
        'ابزار' => 'tools',
        // کلیدواژه‌های ملکی (ویلا/زمین/مغازه/اداری/…) فقط در گروه real-estate اعمال
        // می‌شوند (بخش ۱)؛ در قواعد عمومی آورده نمی‌شوند تا دسته‌هایی مثل «تجهیزات
        // کسب‌وکار / فروشگاه و مغازه» اشتباهاً به ملک تجاری نگاشت نشوند.
        // خدمات و استخدام
        'خدمات' => 'services', 'استخدام' => 'jobs', 'شغلی' => 'jobs',
    ];
    // تطبیق از برگ به ریشه تا کلیدواژه‌های سطح بالاتر (مثل «موبایل و تبلت») گمراه نکنند.
    $tokens = array_merge(path_segments($path), [trim($name)]);
    for ($i = count($tokens) - 1; $i >= 0; $i--) {
        $seg = ' ' . $tokens[$i] . ' ';
        foreach ($rules as $needle => $slug) {
            if (mb_strpos($seg, $needle) !== false) { return $slug; }
        }
    }
    $def = [
        'cars' => 'car', 'mobile-phones' => 'mobile-phones', 'real-estate' => 'apartment',
        'electronics' => 'computer', 'home-kitchen' => 'furniture', 'personal-items' => 'accessories',
        'leisure-hobbies' => 'sports', 'tools-equipment' => 'tools', 'jobs-services' => 'services',
    ];
    return $def[$group] ?? 'accessories';
}
