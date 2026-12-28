<?php
/**
 * سواپین — جمع‌آوری آگهی‌های دیوار برای «داده‌ی مرجع قیمت» (اکتور برچین: divar-scraper)
 *
 * این ابزار سه دسته‌ی اصلی را از دیوار می‌گیرد و خروجی ساختاریافته را در
 * storage/market_raw ذخیره می‌کند تا بعداً به دیتابیس تخمین قیمت ایمپورت شود.
 *
 * اسلاگ دسته‌ها روی دیوار:
 *   دیجیتال → mobile-phones   |   خودرو → cars   |   املاک → real-estate
 *
 * پیش‌فرض «برآورد» است و هیچ کردیتی مصرف نمی‌شود. برای اجرای واقعی «--run».
 *
 * نمونه‌ها (از ریشه‌ی پروژه):
 *   php tools/market-collect.php
 *   php tools/market-collect.php --category=mobile-phones --city=tehran --items=20
 *   php tools/market-collect.php --items=20 --rounds=10 --round-delay=30 --retry=2 --run
 *   php tools/market-collect.php --category=cars --items=20 --rounds=15 --run
 *   php tools/market-collect.php --all-cities --category=cars --items=20 --rounds=10 --run
 *   php tools/market-collect.php --schema
 *
 * توجه: اکتور صفحه‌بندی ندارد و درخواست‌های بزرگ (مثلاً ۱۰۰ ردیف) با خطای
 * «divar_rate_limited» رد می‌شوند؛ بنابراین بچ‌های کوچک (~۲۰ ردیف) با تکرار
 * «--rounds» و فاصله‌ی «--round-delay» جمع‌آوری می‌شوند (هر دور آگهی‌های جدید می‌دهد).
 *
 * کلید در includes/barchin_secrets.php (کپی از barchin_secrets.example.php)
 * یا در متغیر محیطی BARCHIN_API_KEY قرار می‌گیرد.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/market/barchin.php';

$ROOT = dirname(__DIR__);

$cfg = [
    'run'        => false,
    'schema'     => false,
    'json'       => false,
    'actor'      => '',
    'source'     => '',
    'category'   => 'mobile-phones,cars,real-estate',
    'city'       => 'tehran',
    'allCities'  => false,
    'items'      => 50,
    'query'      => '',
    'listing'    => 'all',
    'status'     => 'active',
    'sort'       => 'ending_soon',
    'details'    => true,
    'images'     => false,
    'proxy'      => '',
    'wait'       => 90,
    'maxSeconds' => 900,
    'sleep'      => 4,
    'retry'      => 2,
    'retryDelay' => 180, // بعد از divar_rate_limited صبر طولانی‌تر
    'continueOnError' => false,
    'rounds'     => 1,
    'roundDelay' => 90,  // فاصله بین دورها
    'categoryDelay' => 60, // فاصله بین دسته‌ها در یک دور (کاهش rate-limit)
    'out'        => $ROOT . '/storage/market_raw',
    'country'    => 'ir',
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        print_help();
        exit(0);
    }
    if ($arg === '--run')       { $cfg['run'] = true;        continue; }
    if ($arg === '--schema')    { $cfg['schema'] = true;     continue; }
    if ($arg === '--json')      { $cfg['json'] = true;       continue; }
    if ($arg === '--all-cities'){ $cfg['allCities'] = true;  continue; }
    if ($arg === '--images')    { $cfg['images'] = true;     continue; }
    if ($arg === '--continue-on-error') { $cfg['continueOnError'] = true; continue; }

    if (preg_match('/^--([a-zA-Z-]+)(?:=(.*))?$/s', $arg, $m)) {
        $key = $m[1];
        $val = $m[2] ?? '1';
        switch ($key) {
            case 'actor':     $cfg['actor'] = trim($val); break;
            case 'source':    $cfg['source'] = trim($val); break;
            case 'category':  $cfg['category'] = trim($val); break;
            case 'city':      $cfg['city'] = trim($val); break;
            case 'items':     $cfg['items'] = max(1, min(1000, (int) $val)); break;
            case 'query':     $cfg['query'] = trim($val); break;
            case 'listing':   $cfg['listing'] = trim($val); break;
            case 'status':    $cfg['status'] = trim($val); break;
            case 'sort':      $cfg['sort'] = trim($val); break;
            case 'details':   $cfg['details'] = ($val !== '0'); break;
            case 'proxy':     $cfg['proxy'] = trim($val); break;
            case 'wait':      $cfg['wait'] = max(0, min(90, (int) $val)); break;
            case 'max-seconds': $cfg['maxSeconds'] = max(30, (int) $val); break;
            case 'sleep':     $cfg['sleep'] = max(1, (int) $val); break;
            case 'retry':     $cfg['retry'] = max(0, min(5, (int) $val)); break;
            case 'retry-delay': $cfg['retryDelay'] = max(10, (int) $val); break;
            case 'rounds':    $cfg['rounds'] = max(1, min(100, (int) $val)); break;
            case 'round-delay': $cfg['roundDelay'] = max(5, (int) $val); break;
            case 'category-delay': $cfg['categoryDelay'] = max(0, (int) $val); break;
            case 'out':       $cfg['out'] = rtrim($val, "/\\"); break;
            case 'country':   $cfg['country'] = trim($val); break;
            default:
                fwrite(STDERR, "گزینه‌ی ناشناخته: --$key" . PHP_EOL);
                exit(2);
        }
        continue;
    }

    fwrite(STDERR, "آرگومان نامعتبر: $arg" . PHP_EOL);
    exit(2);
}

$key = barchin_api_key();
if ($key === '') {
    fwrite(STDERR, "کلید برچین تنظیم نشده است." . PHP_EOL);
    fwrite(STDERR, "فایل includes/barchin_secrets.example.php را به includes/barchin_secrets.php کپی و کلید را در BARCHIN_API_KEY بگذارید." . PHP_EOL);
    fwrite(STDERR, "یا متغیر محیطی BARCHIN_API_KEY را تنظیم کنید." . PHP_EOL);
    exit(1);
}

$actor = $cfg['actor'] !== '' ? $cfg['actor'] : barchin_divar_actor();
$cfg['actor'] = $actor;
$source = $cfg['source'] !== '' ? $cfg['source'] : preg_replace('/-scraper$/', '', $actor);

if ($cfg['schema']) {
    $schema = barchin_actor_schema($actor);
    echo json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

$categories = array_values(array_filter(array_map('trim', explode(',', $cfg['category'])), static fn($c) => $c !== ''));
if ($categories === []) {
    fwrite(STDERR, 'دسته‌ای مشخص نشده است.' . PHP_EOL);
    exit(2);
}
$cities = array_values(array_filter(array_map('trim', explode(',', $cfg['city'])), static fn($c) => $c !== ''));

if (!$cfg['json']) {
    echo "اکتور: {$actor}   |   پایه: " . barchin_api_base() . PHP_EOL;
    echo $cfg['run']
        ? "حالت: اجرای واقعی (مصرف کردیت)" . PHP_EOL
        : "حالت: فقط برآورد (بدون مصرف کردیت) — برای اجرا «--run» را اضافه کنید" . PHP_EOL;
    echo str_repeat('─', 64) . PHP_EOL;
}

$summary = [];
$totalRounds = $cfg['run'] ? $cfg['rounds'] : 1; // در حالت برآورد، تک‌دور

for ($round = 1; $round <= $totalRounds; $round++) {
    if ($totalRounds > 1 && !$cfg['json']) {
        echo PHP_EOL . str_repeat('━', 64) . PHP_EOL;
        echo "دور {$round} از {$totalRounds}" . PHP_EOL;
    }

    $catIndex = 0;
    foreach ($categories as $category) {
        $catIndex++;
        // فاصله بین دسته‌ها تا دیوار rate-limit نزند (فقط در اجرای واقعی).
        if ($cfg['run'] && $catIndex > 1 && (int) $cfg['categoryDelay'] > 0) {
            $cd = (int) $cfg['categoryDelay'];
            if (!$cfg['json']) {
                echo "  ⏳ فاصله بین دسته‌ها: {$cd}s..." . PHP_EOL;
            }
            sleep($cd);
        }

        if (!isset($summary[$category])) {
            $summary[$category] = [
                'ok' => true,
                'run' => $cfg['run'],
                'rounds' => 0,
                'items' => 0,
                'credits' => 0,
                'files' => [],
                'errors' => [],
                'estimate' => null,
            ];
        }

        $input = build_input($cfg, $category, $cities);

        if (!$cfg['json']) {
            echo PHP_EOL . "▶ دسته: {$category}" . PHP_EOL;
            echo '  ورودی: ' . json_encode($input, JSON_UNESCAPED_UNICODE) . PHP_EOL;
        }

        // ۱) برآورد
        try {
            $estimate = barchin_actor_estimate($actor, $input);
        } catch (RuntimeException $e) {
            fwrite(STDERR, "  ✗ برآورد ناموفق: " . $e->getMessage() . PHP_EOL);
            $summary[$category]['ok'] = false;
            $summary[$category]['errors'][] = $e->getMessage();
            continue;
        }
        if ($summary[$category]['estimate'] === null) {
            $summary[$category]['estimate'] = $estimate;
        }

        if (!$cfg['json']) {
            printf(
                "  برآورد → auto_hold=%s  base_credits=%s  page_budget=%s  js=%s%s",
                (string) ($estimate['auto_hold'] ?? '?'),
                (string) ($estimate['base_credits'] ?? '?'),
                (string) ($estimate['page_budget'] ?? '?'),
                !empty($estimate['js_enabled']) ? 'yes' : 'no',
                PHP_EOL
            );
            if (!empty($estimate['pools']) && is_array($estimate['pools'])) {
                foreach ($estimate['pools'] as $p) {
                    printf("    - %s: %s کردیت/صفحه (رزرو %s)%s", (string) ($p['proxy'] ?? '?'), (string) ($p['credits_per_page'] ?? '?'), (string) ($p['credits_held'] ?? '?'), PHP_EOL);
                }
            }
        }

        if (!$cfg['run']) {
            $summary[$category]['rounds']++;
            continue;
        }

        $summary[$category]['rounds']++;

        // ۲) اجرای واقعی + پیگیری (با تلاش مجدد در برابر محدودیت نرخ دیوار)
        $result = null;
        $state = 'running';
        $code = '';
        $attempt = 0;
        $networkError = false;

        while (true) {
            $attempt++;
            if (!$cfg['json']) {
                echo $attempt === 1
                    ? "  اجرا در حال انجام..." . PHP_EOL
                    : "  ↻ تلاش مجدد {$attempt}" . ($cfg['retryDelay'] > 0 ? " (انتظار {$cfg['retryDelay']}s)" : '') . '...' . PHP_EOL;
            }

            try {
                $runOpts = ['wait' => $cfg['wait'], 'sleep' => $cfg['sleep']];
                // انتخاب استخر پروکسی (datacenter ارزان‌تر است: ۱ کردیت/صفحه).
                if ((string) $cfg['proxy'] !== '') {
                    $runOpts['proxy'] = (string) $cfg['proxy'];
                }
                // پارامتر country مخصوص اکتور دیوار است؛ برای اکتورهای دیگر ارسال نمی‌شود.
                if (str_contains($actor, 'divar')) {
                    $runOpts['country'] = $cfg['country'];
                }
                $result = barchin_actor_wait(
                    $actor,
                    $input,
                    $runOpts,
                    $cfg['maxSeconds']
                );
            } catch (RuntimeException $e) {
                fwrite(STDERR, "  ✗ اجرا ناموفق: " . $e->getMessage() . PHP_EOL);
                $summary[$category]['ok'] = false;
                $summary[$category]['errors'][] = $e->getMessage();
                $networkError = true;
                break;
            }

            $state = barchin_run_state($result);
            if ($state !== 'failed') {
                break;
            }

            $code = run_error_code($result);
            fwrite(STDERR, "  ✗ اجرا شکست خورد: " . ($code !== '' ? $code : 'failed') . PHP_EOL);

            // تنها محدودیت نرخ دیوار ارزش تلاش مجدد دارد.
            if ($code === 'divar_rate_limited' && $cfg['retry'] > 0 && $attempt <= $cfg['retry']) {
                // هر تلاش بعدی بیشتر صبر می‌کند (۹۰، ۱۸۰، ۲۷۰، … روی پایهٔ retryDelay).
                $waitSec = max(30, (int) $cfg['retryDelay'] * $attempt);
                if (!$cfg['json']) {
                    echo "  ⏳ rate-limit — انتظار {$waitSec}s قبل از تلاش مجدد..." . PHP_EOL;
                }
                sleep($waitSec);
                continue;
            }
            break;
        }

        if ($networkError) {
            continue;
        }

        // شکست نهایی دسته‌ی جاری
        if ($state === 'failed') {
            $summary[$category]['ok'] = false;
            $summary[$category]['errors'][] = $code !== '' ? $code : 'run failed';
            if ($code === 'divar_rate_limited' && !$cfg['continueOnError']) {
                fwrite(STDERR, '  ⚠ محدودیت نرخ دیوار شناسایی شد — پردازش دسته‌های بعدی متوقف شد.' . PHP_EOL);
                fwrite(STDERR, '    برای ادامه با وجود خطا: --continue-on-error' . PHP_EOL);
                break;
            }
            continue;
        }

        $items = barchin_run_items($result);

        $runId = (string) ($result['run_id'] ?? '');
        $file = save_dataset($cfg['out'], $source, $category, $runId, $result, $items, $actor);

        if (!$cfg['json']) {
            printf(
                "  ✓ انجام شد → %d ردیف | کردیت مصرف‌شده: %s | فایل: %s%s",
                count($items),
                (string) ($result['credits_charged'] ?? '?'),
                $file,
                PHP_EOL
            );
        }

        $summary[$category]['items'] += count($items);
        $summary[$category]['credits'] += (int) ($result['credits_charged'] ?? 0);
        $summary[$category]['files'][] = $file;
    }

    if ($round < $totalRounds) {
        if (!$cfg['json']) {
            echo "  ⏳ انتظار {$cfg['roundDelay']}s تا دور بعد..." . PHP_EOL;
        }
        sleep($cfg['roundDelay']);
    }
}

if ($cfg['json']) {
    echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

echo PHP_EOL . str_repeat('─', 64) . PHP_EOL;
echo $cfg['run'] ? "خلاصه‌ی اجرا:" . PHP_EOL : "برآورد انجام شد. برای اجرای واقعی «--run» را اضافه کنید." . PHP_EOL;
foreach ($summary as $cat => $s) {
    if (!empty($s['items'])) {
        echo "  - {$cat}: {$s['items']} ردیف در {$s['rounds']} دور | کردیت {$s['credits']}" . PHP_EOL;
    } elseif (!empty($s['estimate']) && !$s['run']) {
        echo "  - {$cat}: برآورد auto_hold=" . (string) ($s['estimate']['auto_hold'] ?? '?') . PHP_EOL;
    } else {
        $errs = array_values(array_unique($s['errors']));
        echo "  - {$cat}: خطا (" . ($errs !== [] ? implode('، ', $errs) : 'نامشخص') . ")" . PHP_EOL;
    }
}
exit(0);

/**
 * نگاشت «دسته‌ی کانونی سواپین» به اسلاگ اختصاصی هر اکتور.
 * (اسلاگ شیپور با دیوار تفاوت دارد.)
 */
function actor_category_slug(string $actor, string $group): string
{
    $map = [
        'divar-scraper' => [
            'mobile-phones'   => 'mobile-phones',
            'cars'            => 'cars',
            'real-estate'     => 'real-estate',
            'electronics'     => 'electronic-devices',
            'home-kitchen'    => 'home-kitchen',
            'personal-items'  => 'personal-goods',
            'leisure-hobbies' => 'sport',
            'tools-equipment' => 'tools-materials-equipment',
            'jobs-services'   => 'services',
        ],
        'sheypoor-scraper' => [
            'mobile-phones'   => 'mobile-tablet',
            'cars'            => 'vehicles',
            'real-estate'     => 'real-estate',
            'electronics'     => 'electronics',
            'home-kitchen'    => 'home',
            'personal-items'  => 'personal-stuff',
            'leisure-hobbies' => 'sports-games-hobbies',
            'tools-equipment' => 'industrial-commercial',
            'jobs-services'   => 'services',
        ],
        // ایسام با «نام دسته‌ی سطح‌بالا» کار می‌کند، نه اسلاگ.
        'esam-scraper' => [
            'mobile-phones' => 'موبایل و تبلت',
            'cars'          => 'خودرو',
            'real-estate'   => 'املاک',
        ],
    ][$actor] ?? [];
    return $map[$group] ?? $group;
}

/**
 * اکتورهای غیر دیوار/شیپور (ایسام) قرارداد ورودی/خروجی متفاوتی دارند.
 */
function is_esam_actor(array $cfg): bool
{
    return str_contains((string) $cfg['actor'], 'esam');
}

/**
 * اکتور ترب (فهرست محصولات) قرارداد متفاوتی دارد (categoryId/query/sort).
 */
function is_torob_actor(array $cfg): bool
{
    return str_contains((string) $cfg['actor'], 'torob');
}

/**
 * نگاشت «دسته‌ی کانونی سواپین» به شناسه‌ی عددی دسته در ترب (۰ = بدون نگاشت).
 * شناسه‌ها از torob.com/browse/{id}/ گرفته شده‌اند.
 */
function torob_category_id(string $group): int
{
    return [
        'mobile-phones' => 94,   // گوشی موبایل
        'cars'          => 167,  // خودرو
    ][$group] ?? 0;
}

/** نگاشت ترتیب نتایج به مقادیر مجاز ترب (popularity|price_asc|price_desc). */
function torob_sort(string $sort): string
{
    return in_array($sort, ['popularity', 'price_asc', 'price_desc'], true) ? $sort : 'popularity';
}

/**
 * اکتور مرور دسته‌ی باسلام (خروجی: پیشنهادهای تک‌فروشنده با قیمت/غرفه/شهر).
 */
function is_basalam_category_actor(array $cfg): bool
{
    return str_contains((string) $cfg['actor'], 'basalam-category-browser');
}

/** نگاشت «دسته‌ی کانونی سواپین» به کلیدواژه‌ی جست‌وجوی باسلام. */
function basalam_keyword(string $group): string
{
    return [
        'mobile-phones' => 'گوشی موبایل',
        'cars'          => 'خودرو',
    ][$group] ?? '';
}

/**
 * اکتور دیجی‌کالا (خروجی: محصول با قیمت/برند/مشخصات — اکثراً نو).
 */
function is_digikala_actor(array $cfg): bool
{
    return str_contains((string) $cfg['actor'], 'digikala');
}

/** نگاشت «دسته‌ی کانونی سواپین» به اسلاگ دسته‌ی دیجی‌کالا (خالی = بدون نگاشت). */
function digikala_category_slug(string $group): string
{
    return [
        'mobile-phones' => 'گوشی-موبایل',
    ][$group] ?? '';
}

/** نگاشت ترتیب نتایج به مقادیر مجاز دیجی‌کالا (default: bestselling). */
function digikala_sort(string $sort): string
{
    $allowed = ['relevance', 'newest', 'bestselling', 'price_asc', 'price_desc', 'most_viewed'];
    return in_array($sort, $allowed, true) ? $sort : 'bestselling';
}

/**
 * ساخت ورودی اکتور از تنظیمات خط فرمان.
 */
function build_input(array $cfg, string $category, array $cities): array
{
    if (is_digikala_actor($cfg)) {
        // دیجی‌کالا: categorySlug یا q (عبارت جست‌وجو) / sort / فقط کالاهای موجود.
        $input = [
            'maxItems'      => (int) $cfg['items'],
            'sort'          => digikala_sort((string) $cfg['sort']),
            'onlyAvailable' => true,
        ];
        if ($cfg['query'] !== '') {
            $input['query'] = (string) $cfg['query'];
        } else {
            $slug = digikala_category_slug($category);
            if ($slug !== '') { // فقط نگاشت‌های شناخته‌شده ارسال می‌شوند
                $input['categorySlug'] = $slug;
            }
        }
        return $input;
    }

    if (is_basalam_category_actor($cfg)) {
        // باسلام: keyword (عبارت جست‌وجو) / maxItems — بدون cities.
        $input = ['maxItems' => (int) $cfg['items']];
        $keyword = $cfg['query'] !== '' ? (string) $cfg['query'] : basalam_keyword($category);
        if ($keyword !== '') {
            $input['keyword'] = $keyword;
        }
        return $input;
    }

    if (is_torob_actor($cfg)) {
        // ترب: categoryId (شناسه‌ی عددی) / query / sort (popularity|price_asc|price_desc).
        $input = [
            'maxItems' => (int) $cfg['items'],
            'sort'     => torob_sort((string) $cfg['sort']),
        ];
        $cid = torob_category_id($category);
        if ($cid > 0) { // فقط نگاشت‌های شناخته‌شده ارسال می‌شوند
            $input['categoryId'] = $cid;
        }
        if ($cfg['query'] !== '') {
            $input['query'] = $cfg['query'];
        }
        return $input;
    }

    if (is_esam_actor($cfg)) {
        // ایسام: categories (نام فارسی) / query / listingType / status / sort — بدون cities.
        $input = [
            'maxItems'    => (int) $cfg['items'],
            'listingType' => (string) $cfg['listing'],
            'status'      => (string) $cfg['status'],
            'sort'        => (string) $cfg['sort'],
        ];
        $name = actor_category_slug((string) $cfg['actor'], $category);
        if ($name !== $category) { // فقط نگاشت‌های شناخته‌شده ارسال می‌شوند
            $input['categories'] = [$name];
        }
        if ($cfg['query'] !== '') {
            $input['query'] = $cfg['query'];
        }
        return $input;
    }

    $input = [
        'category' => actor_category_slug((string) $cfg['actor'], $category),
        'maxItems' => (int) $cfg['items'],
        'includeDetails' => (bool) $cfg['details'],
        'includeImages' => (bool) $cfg['images'],
    ];
    if ($cfg['query'] !== '') {
        $input['query'] = $cfg['query'];
    }
    if ($cfg['allCities']) {
        // دیوار پارامتر اختصاصی allCities دارد؛ بقیه (مثل شیپور) با خالی گذاشتن cities
        // کل کشور را برمی‌گردانند.
        if (str_contains((string) $cfg['actor'], 'divar')) {
            $input['allCities'] = true;
        }
    } elseif ($cities !== []) {
        $input['cities'] = $cities;
    }
    return $input;
}

/**
 * ذخیره‌ی نتیجه‌ی خام اجرا در storage/market_raw.
 */
function save_dataset(string $root, string $source, string $category, string $runId, array $result, array $items, string $actor = ''): string
{
    $dir = $root . '/' . $source . '/' . preg_replace('/[^a-z0-9_-]+/i', '-', $category);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('ساخت پوشه‌ی خروجی ناموفق بود: ' . $dir);
    }

    $stamp = date('Ymd-His');
    $short = $runId !== '' ? '-' . substr($runId, 0, 8) : '';
    $file = $dir . '/' . $stamp . $short . '.json';

    $payload = [
        'source' => $source,
        'actor' => $actor !== '' ? $actor : barchin_divar_actor(),
        'category' => $category,
        'run_id' => $runId,
        'fetched_at' => date('c'),
        'status' => $result['status'] ?? null,
        'credits_charged' => $result['credits_charged'] ?? null,
        'item_count' => count($items),
        'dataset' => $items,
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents($file, $json) === false) {
        throw new RuntimeException('نوشتن فایل خروجی ناموفق بود: ' . $file);
    }

    return $file;
}

/**
 * استخراج کد خطای یک اجرای ناموفق (مثل divar_rate_limited) به صورت رشته.
 */
function run_error_code(array $res): string
{
    $err = $res['error']['code'] ?? $res['error_code'] ?? null;
    if ($err === null && isset($res['error'])) {
        $err = $res['error'];
    }
    if ($err === null && isset($res['message'])) {
        $err = $res['message'];
    }
    if (is_string($err) && $err !== '') {
        return $err;
    }
    if (is_array($err)) {
        foreach (['code', 'message', 'type'] as $k) {
            if (isset($err[$k]) && is_string($err[$k]) && $err[$k] !== '') {
                return $err[$k];
            }
        }
        $j = json_encode($err, JSON_UNESCAPED_UNICODE);
        return $j !== false ? $j : 'run failed';
    }
    return '';
}

function print_help(): void
{
    echo <<<TXT
ابزار جمع‌آوری آگهی‌های دیوار (برچین — اکتور divar-scraper)

استفاده:
  php tools/market-collect.php [گزینه‌ها]

گزینه‌ها:
  --actor=اسلاگ     اسلاگ اکتور برچین (پیش‌فرض: divar-scraper؛ شیپور: sheypoor-scraper؛ ترب: torob-scraper)
  --source=نام      نام منبع برای پوشه/دیتابیس (پیش‌فرض: مشتق‌شده از اکتور: divar/sheypoor/torob)
  --category=a,b,c   دسته‌های کانونی (پیش‌فرض: mobile-phones,cars,real-estate)
  --city=tehran      شهرها با کاما (پیش‌فرض: tehran)
  --all-cities       جست‌وجو در کل کشور (جای --city)
  --items=N          حداکثر تعداد ردیف هر دسته (۱ تا ۱۰۰۰، پیش‌فرض ۵۰)
  --query=متن        عبارت جست‌وجو (اختیاری)
  --details=0|1      استخراج صفحه‌ی آگهی/ویژگی‌ها (پیش‌فرض ۱)
  --images           شامل تصاویر در خروجی (پیش‌فرض: خاموش)
  --run              اجرای واقعی و مصرف کردیت (پیش‌فرض: فقط برآورد)
  --wait=N           انتظار همگام تا N ثانیه (حداکثر ۹۰، پیش‌فرض ۹۰)
  --max-seconds=N    سقف کل انتظار برای هر دسته (پیش‌فرض ۹۰۰)
  --sleep=N          فاصله‌ی polling در ثانیه (پیش‌فرض ۴)
  --retry=N          تعداد تلاش مجدد در برابر محدودیت نرخ دیوار (۰ تا ۵، پیش‌فرض ۱)
  --retry-delay=N    فاصله‌ی انتظار بین تلاش‌ها به ثانیه (حداقل ۱۰، پیش‌فرض ۹۰)
  --continue-on-error  ادامه‌ی دسته‌های بعدی حتی پس از خطای محدودیت نرخ
  --rounds=N         تعداد دورهای تکرار جمع‌آوری (۱ تا ۱۰۰، پیش‌فرض ۱)
  --round-delay=N    فاصله‌ی انتظار بین دورها به ثانیه (حداقل ۵، پیش‌فرض ۹۰)
  --category-delay=N فاصله بین دسته‌ها در یک دور به ثانیه (پیش‌فرض ۶۰؛ ۰=بدون فاصله)
  --out=مسیر         پوشه‌ی خروجی (پیش‌فرض: storage/market_raw)
  --country=ir       کشور IP خروجی (پیش‌فرض: ir)
  --json             خروجی ماشین‌خوان
  --schema           فقط نمایش شِمای ورودی/خروجی اکتور
  --help             همین راهنما

اسلاگ دسته‌ها روی دیوار: mobile-phones (دیجیتال) | cars (خودرو) | real-estate (املاک)
اسلاگ دسته‌ها روی شیپور: mobile-tablet (دیجیتال) | vehicles (خودرو) | real-estate (املاک)
ترب (torob-scraper): categoryId موبایل=94 و خودرو=167؛ املاک فعلاً نگاشت ندارد.
(با --actor=sheypoor-scraper / --actor=torob-scraper دسته‌های کانونی به‌طور خودکار نگاشت می‌شوند.)

TXT;
}
