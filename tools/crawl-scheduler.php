<?php
/**
 * سواپین — زمان‌بند کرال دوره‌ای داده‌ی بازار (دیجیتال / خودرو / املاک)
 *
 * هدف:
 *   هر ۲ تا ۳ روز، از منابع دیوار + شیپور + ترب (برچین) داده بگیرد و
 *   وارد دیتابیس کند تا به‌مرور `market_comps` (و در صورت فعال بودن، `listings_norm`) غنی‌تر شود.
 *
 * زنجیره (برای هر منبع):
 *   ۱) market-collect.php  → storage/market_raw/{source}/...
 *   ۲) market-import.php   → جدول market_comps
 *   ۳) (اختیاری) estimate-backfill.php → listings_norm
 *
 * پیش‌فرض «برآورد» است و کردیت/DB تغییر نمی‌کند. اجرای واقعی فقط با `--run`.
 *
 * نمونه‌ها:
 *   php tools/crawl-scheduler.php
 *   php tools/crawl-scheduler.php --run
 *   php tools/crawl-scheduler.php --run --force
 *   php tools/crawl-scheduler.php --sources=divar,sheypoor --run
 *   php tools/crawl-scheduler.php --run --backfill --backup=/path/to/swaapin_market.sql.gz
 *
 * پیشنهاد cron:
 *   15 3 * * * cd /path/to/swaapin && php tools/crawl-scheduler.php --run >> storage/logs/crawl-scheduler.log 2>&1
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

$ROOT = dirname(__DIR__);
$php  = PHP_BINARY !== '' ? PHP_BINARY : 'php';

/** تعریف منابع پشتیبانی‌شده */
$SOURCE_DEFS = [
    'divar' => [
        'label'      => 'دیوار',
        'actor'      => 'divar-scraper',
        'source'     => 'divar',
        'categories' => ['mobile-phones', 'cars', 'real-estate'],
        'uses_city'  => true,
    ],
    'sheypoor' => [
        'label'      => 'شیپور',
        'actor'      => 'sheypoor-scraper',
        'source'     => 'sheypoor',
        'categories' => ['mobile-phones', 'cars', 'real-estate'],
        'uses_city'  => true,
    ],
    'torob' => [
        'label'      => 'ترب',
        'actor'      => 'torob-scraper',
        'source'     => 'torob',
        // ترب فعلاً فقط موبایل و خودرو نگاشت دارد (املاک در اکتور/کانفیگ نیست).
        'categories' => ['mobile-phones', 'cars'],
        'uses_city'  => false,
    ],
];

$cfg = [
    'run'            => false,
    'force'          => false,
    'backfill'       => false,
    'intervalHours'  => 60,
    'sources'        => 'divar,sheypoor,torob',
    'categories'     => 'mobile-phones,cars,real-estate',
    'city'           => 'tehran',
    'allCities'      => false,
    'items'          => 20,
    'rounds'         => 2,   // کمتر از قبل تا فشار روی دیوار کمتر شود
    'roundDelay'     => 120, // فاصله بین دورها
    'categoryDelay'  => 90,  // فاصله بین دسته‌ها داخل یک منبع
    'sourceDelay'    => 180, // فاصله بین منابع (دیوار → شیپور → ترب)
    'retry'          => 3,
    'retryDelay'     => 180, // پایهٔ انتظار بعد از rate-limit
    'continueOnError'=> true,
    'backup'         => (string) (getenv('ESTIMATE_BACKFILL_BACKUP') ?: ''),
    'confirmProd'    => false,
    'state'          => $ROOT . '/storage/private/crawl-scheduler.state.json',
    'lock'           => $ROOT . '/storage/private/crawl-scheduler.lock',
    'skipCollect'    => false,
    'skipImport'     => false,
];

/** نگاشت دستهٔ کانونی → زیردستهٔ تخمین برای backfill */
$BACKFILL_MAP = [
    'mobile-phones' => ['subcategory' => 'mobile',     'label' => 'دیجیتال/موبایل'],
    'cars'          => ['subcategory' => 'car',        'label' => 'خودرو'],
    'real-estate'   => ['subcategory' => 'apartment',  'label' => 'املاک'],
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        print_help(array_keys($SOURCE_DEFS));
        exit(0);
    }
    if ($arg === '--run') { $cfg['run'] = true; continue; }
    if ($arg === '--force') { $cfg['force'] = true; continue; }
    if ($arg === '--backfill') { $cfg['backfill'] = true; continue; }
    if ($arg === '--all-cities') { $cfg['allCities'] = true; continue; }
    if ($arg === '--skip-collect') { $cfg['skipCollect'] = true; continue; }
    if ($arg === '--skip-import') { $cfg['skipImport'] = true; continue; }
    if ($arg === '--i-confirm-production') { $cfg['confirmProd'] = true; continue; }

    if (preg_match('/^--([a-zA-Z0-9-]+)(?:=(.*))?$/s', $arg, $m)) {
        $key = $m[1];
        $val = $m[2] ?? '1';
        switch ($key) {
            case 'interval-hours': $cfg['intervalHours'] = max(1, (int) $val); break;
            case 'sources':
            case 'source':         $cfg['sources'] = trim($val); break;
            case 'category':
            case 'categories':     $cfg['categories'] = trim($val); break;
            case 'city':           $cfg['city'] = trim($val); break;
            case 'items':          $cfg['items'] = max(1, min(100, (int) $val)); break;
            case 'rounds':         $cfg['rounds'] = max(1, min(50, (int) $val)); break;
            case 'round-delay':    $cfg['roundDelay'] = max(5, (int) $val); break;
            case 'category-delay': $cfg['categoryDelay'] = max(0, (int) $val); break;
            case 'source-delay':   $cfg['sourceDelay'] = max(0, (int) $val); break;
            case 'retry':          $cfg['retry'] = max(0, min(5, (int) $val)); break;
            case 'retry-delay':    $cfg['retryDelay'] = max(10, (int) $val); break;
            case 'backup':         $cfg['backup'] = trim($val); break;
            case 'state':          $cfg['state'] = $val; break;
            case 'lock':           $cfg['lock'] = $val; break;
            default:
                fwrite(STDERR, "گزینه‌ی ناشناخته: --{$key}" . PHP_EOL);
                exit(2);
        }
        continue;
    }

    fwrite(STDERR, "آرگومان نامعتبر: {$arg}" . PHP_EOL);
    exit(2);
}

$wantedSources = array_values(array_filter(array_map('trim', explode(',', $cfg['sources'])), static fn($s) => $s !== ''));
$wantedCats    = array_values(array_filter(array_map('trim', explode(',', $cfg['categories'])), static fn($c) => $c !== ''));

if ($wantedSources === []) {
    fwrite(STDERR, "هیچ منبعی مشخص نشده است." . PHP_EOL);
    exit(2);
}
if ($wantedCats === []) {
    fwrite(STDERR, "هیچ دسته‌ای مشخص نشده است." . PHP_EOL);
    exit(2);
}

/** @var list<array{key:string,label:string,actor:string,source:string,categories:list<string>,uses_city:bool}> $jobs */
$jobs = [];
foreach ($wantedSources as $srcKey) {
    if (!isset($SOURCE_DEFS[$srcKey])) {
        fwrite(STDERR, "منبع ناشناخته: {$srcKey} (مجاز: " . implode(', ', array_keys($SOURCE_DEFS)) . ')' . PHP_EOL);
        exit(2);
    }
    $def = $SOURCE_DEFS[$srcKey];
    $cats = array_values(array_intersect($def['categories'], $wantedCats));
    if ($cats === []) {
        echo "⚠ منبع {$def['label']}: هیچ دسته‌ی مشترک با درخواست شما ندارد؛ رد شد." . PHP_EOL;
        continue;
    }
    $jobs[] = [
        'key'        => $srcKey,
        'label'      => $def['label'],
        'actor'      => $def['actor'],
        'source'     => $def['source'],
        'categories' => $cats,
        'uses_city'  => (bool) $def['uses_city'],
    ];
}

if ($jobs === []) {
    fwrite(STDERR, "هیچ job قابل اجرایی ساخته نشد." . PHP_EOL);
    exit(2);
}

ensure_dir(dirname($cfg['state']));
ensure_dir(dirname($cfg['lock']));

$state = load_state($cfg['state']);
$now   = time();
$last  = (int) ($state['last_success_at'] ?? 0);
$ageH  = $last > 0 ? round(($now - $last) / 3600, 1) : null;

echo 'سواپین — کرال دوره‌ای بازار' . PHP_EOL;
echo str_repeat('─', 64) . PHP_EOL;
echo 'حالت        : ' . ($cfg['run'] ? 'اجرای واقعی' : 'برآورد (بدون کردیت/نوشتن DB)') . PHP_EOL;
echo 'منابع       : ' . implode(', ', array_map(static fn($j) => $j['label'] . '/' . $j['source'], $jobs)) . PHP_EOL;
echo 'دسته‌ها     : ' . implode(', ', $wantedCats) . PHP_EOL;
echo 'بازهٔ هدف   : هر ' . $cfg['intervalHours'] . ' ساعت (~' . round($cfg['intervalHours'] / 24, 1) . ' روز)' . PHP_EOL;
echo 'آخرین موفقیت: ' . ($last > 0 ? date('Y-m-d H:i:s', $last) . " ({$ageH} ساعت پیش)" : 'هرگز') . PHP_EOL;
echo 'جمع‌آوری    : items=' . $cfg['items'] . ' rounds=' . $cfg['rounds'] . ' city=' . ($cfg['allCities'] ? 'all' : $cfg['city']) . PHP_EOL;
echo 'فاصله‌ها    : category=' . $cfg['categoryDelay'] . 's  round=' . $cfg['roundDelay'] . 's  source=' . $cfg['sourceDelay'] . 's  retry=' . $cfg['retryDelay'] . 's×n' . PHP_EOL;
echo 'بک‌فیل norm : ' . ($cfg['backfill'] ? 'فعال' : 'خاموش (فقط market_comps)') . PHP_EOL;
echo str_repeat('─', 64) . PHP_EOL;

if (!$cfg['force'] && $last > 0 && ($now - $last) < ($cfg['intervalHours'] * 3600)) {
    $remain = $cfg['intervalHours'] * 3600 - ($now - $last);
    echo '⏭ هنوز زود است. حدود ' . round($remain / 3600, 1) . ' ساعت تا اجرای بعدی.' . PHP_EOL;
    echo 'برای اجبار: --force' . PHP_EOL;
    exit(0);
}

if (!$cfg['run']) {
    echo PHP_EOL . 'برآورد مراحل:' . PHP_EOL;
    $n = 0;
    foreach ($jobs as $job) {
        $n++;
        echo "  [{$job['label']}]" . PHP_EOL;
        if (!$cfg['skipCollect']) {
            echo '    ۱) collect  → ' . collect_cmd($php, $ROOT, $cfg, $job, false) . PHP_EOL;
        }
        if (!$cfg['skipImport']) {
            foreach ($job['categories'] as $cat) {
                echo '    ۲) import   → ' . import_cmd($php, $ROOT, $job['source'], $cat, false) . PHP_EOL;
            }
        }
        if ($cfg['backfill']) {
            foreach ($job['categories'] as $cat) {
                if (!isset($BACKFILL_MAP[$cat])) {
                    continue;
                }
                echo '    ۳) backfill → ' . $BACKFILL_MAP[$cat]['label'] . " ({$cat} / {$job['source']})" . PHP_EOL;
            }
        }
    }
    echo PHP_EOL . 'برای اجرای واقعی «--run» را اضافه کنید.' . PHP_EOL;
    exit(0);
}

$lockFp = acquire_lock($cfg['lock']);
if ($lockFp === null) {
    fwrite(STDERR, 'قفل فعال است؛ اجرای دیگری در جریان است.' . PHP_EOL);
    exit(3);
}

$report = [
    'started_at' => date('c'),
    'sources'    => array_column($jobs, 'source'),
    'steps'      => [],
    'ok'         => true,
];

try {
    $jobIndex = 0;
    foreach ($jobs as $job) {
        $jobIndex++;
        if ($jobIndex > 1 && (int) $cfg['sourceDelay'] > 0) {
            $sd = (int) $cfg['sourceDelay'];
            echo PHP_EOL . "⏳ فاصله بین منابع: {$sd}s..." . PHP_EOL;
            sleep($sd);
        }

        echo PHP_EOL . str_repeat('═', 64) . PHP_EOL;
        echo "منبع: {$job['label']} ({$job['source']} / {$job['actor']})" . PHP_EOL;
        echo 'دسته‌ها: ' . implode(', ', $job['categories']) . PHP_EOL;
        echo str_repeat('═', 64) . PHP_EOL;

        $jobOk = true;

        // ── ۱) جمع‌آوری ────────────────────────────────────────────────────
        if (!$cfg['skipCollect']) {
            echo PHP_EOL . '▶ جمع‌آوری (market-collect)' . PHP_EOL;
            $cmd = collect_cmd($php, $ROOT, $cfg, $job, true);
            $rc = run_cmd($cmd);
            $report['steps'][$job['source']]['collect'] = ['cmd' => $cmd, 'exit' => $rc];
            if ($rc !== 0) {
                $jobOk = false;
                $report['ok'] = false;
                fwrite(STDERR, "جمع‌آوری {$job['label']} ناموفق (exit={$rc})" . PHP_EOL);
                if (!$cfg['continueOnError']) {
                    throw new RuntimeException("جمع‌آوری {$job['label']} ناموفق بود.");
                }
                continue; // بدون دادهٔ خام، ایمپورت این منبع را رد کن
            }
        }

        // ── ۲) ایمپورت ─────────────────────────────────────────────────────
        if (!$cfg['skipImport']) {
            echo PHP_EOL . '▶ ایمپورت به market_comps' . PHP_EOL;
            foreach ($job['categories'] as $cat) {
                $cmd = import_cmd($php, $ROOT, $job['source'], $cat, true);
                echo "  · {$cat}" . PHP_EOL;
                $rc = run_cmd($cmd);
                $report['steps'][$job['source']]['import'][$cat] = ['cmd' => $cmd, 'exit' => $rc];
                if ($rc !== 0) {
                    $jobOk = false;
                    $report['ok'] = false;
                    fwrite(STDERR, "  ایمپورت {$job['source']}/{$cat} ناموفق (exit={$rc})" . PHP_EOL);
                    if (!$cfg['continueOnError']) {
                        throw new RuntimeException("ایمپورت {$job['source']}/{$cat} ناموفق بود.");
                    }
                }
            }
        }

        // ── ۳) بک‌فیل اختیاری ──────────────────────────────────────────────
        if ($cfg['backfill']) {
            echo PHP_EOL . '▶ بک‌فیل به listings_norm' . PHP_EOL;
            if ($cfg['backup'] === '') {
                throw new RuntimeException('بک‌فیل بدون --backup یا ENV ESTIMATE_BACKFILL_BACKUP مجاز نیست.');
            }
            foreach ($job['categories'] as $cat) {
                if (!isset($BACKFILL_MAP[$cat])) {
                    echo "  · {$cat}: نگاشت backfill ندارد؛ رد شد." . PHP_EOL;
                    continue;
                }
                $sub = $BACKFILL_MAP[$cat]['subcategory'];
                $cmd = backfill_cmd($php, $ROOT, $cfg, $job['source'], $cat, $sub);
                echo '  · ' . $BACKFILL_MAP[$cat]['label'] . " (group={$cat}, source={$job['source']})" . PHP_EOL;
                $rc = run_cmd($cmd);
                $report['steps'][$job['source']]['backfill'][$cat] = ['cmd' => $cmd, 'exit' => $rc];
                if ($rc !== 0) {
                    $jobOk = false;
                    $report['ok'] = false;
                    fwrite(STDERR, "  بک‌فیل {$job['source']}/{$cat} ناموفق (exit={$rc})" . PHP_EOL);
                    if (!$cfg['continueOnError']) {
                        throw new RuntimeException("بک‌فیل {$job['source']}/{$cat} ناموفق بود.");
                    }
                }
            }
        }

        $report['steps'][$job['source']]['ok'] = $jobOk;
        echo ($jobOk ? '✓' : '⚠') . " پایان {$job['label']}" . PHP_EOL;
    }

    if (!$report['ok']) {
        throw new RuntimeException('حداقل یک منبع/مرحله ناموفق بود. جزئیات در خروجی بالا.');
    }

    $state['last_success_at'] = time();
    $state['last_report'] = $report;
    $state['last_sources'] = array_column($jobs, 'source');
    save_state($cfg['state'], $state);

    echo PHP_EOL . str_repeat('─', 64) . PHP_EOL;
    echo '✓ کرال دوره‌ای تمام شد (دیوار + شیپور + ترب طبق تنظیم).' . PHP_EOL;
    echo 'داده در market_comps' . ($cfg['backfill'] ? ' و listings_norm' : '') . ' به‌روز شد.' . PHP_EOL;
    echo 'اجرای بعدی roughly بعد از ' . $cfg['intervalHours'] . ' ساعت.' . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    $report['error'] = $e->getMessage();
    $report['finished_at'] = date('c');
    $state['last_failure_at'] = time();
    $state['last_report'] = $report;
    save_state($cfg['state'], $state);
    fwrite(STDERR, PHP_EOL . '✗ خطا: ' . $e->getMessage() . PHP_EOL);
    exit(1);
} finally {
    release_lock($lockFp, $cfg['lock']);
}

// ───────────────────────────── helpers ──────────────────────────────────────

/**
 * @param array{actor:string,categories:list<string>,uses_city:bool,source:string} $job
 */
function collect_cmd(string $php, string $root, array $cfg, array $job, bool $real): string
{
    $parts = [
        escapeshellarg($php),
        escapeshellarg($root . '/tools/market-collect.php'),
        '--actor=' . escapeshellarg($job['actor']),
        '--source=' . escapeshellarg($job['source']),
        '--category=' . escapeshellarg(implode(',', $job['categories'])),
        '--items=' . (int) $cfg['items'],
        '--rounds=' . (int) $cfg['rounds'],
        '--round-delay=' . (int) $cfg['roundDelay'],
        '--category-delay=' . (int) $cfg['categoryDelay'],
        '--retry=' . (int) $cfg['retry'],
        '--retry-delay=' . (int) $cfg['retryDelay'],
    ];
    if (!empty($cfg['continueOnError'])) {
        $parts[] = '--continue-on-error';
    }
    if (!empty($job['uses_city'])) {
        if (!empty($cfg['allCities'])) {
            $parts[] = '--all-cities';
        } else {
            $parts[] = '--city=' . escapeshellarg((string) $cfg['city']);
        }
    }
    if ($real) {
        $parts[] = '--run';
    }
    return implode(' ', $parts);
}

function import_cmd(string $php, string $root, string $source, string $category, bool $real): string
{
    $parts = [
        escapeshellarg($php),
        escapeshellarg($root . '/tools/market-import.php'),
        '--source=' . escapeshellarg($source),
        '--category=' . escapeshellarg($category),
    ];
    if ($real) {
        $parts[] = '--apply';
    }
    return implode(' ', $parts);
}

function backfill_cmd(string $php, string $root, array $cfg, string $source, string $group, string $subcategory): string
{
    $parts = [
        escapeshellarg($php),
        escapeshellarg($root . '/tools/estimate-backfill.php'),
        '--execute',
        '--group=' . escapeshellarg($group),
        '--subcategory=' . escapeshellarg($subcategory),
        '--source=' . escapeshellarg($source),
        '--backup=' . escapeshellarg((string) $cfg['backup']),
    ];
    if (!empty($cfg['confirmProd'])) {
        $parts[] = '--i-confirm-production';
    }
    return implode(' ', $parts);
}

function run_cmd(string $cmd): int
{
    echo '  $ ' . $cmd . PHP_EOL;
    passthru($cmd, $code);
    return (int) $code;
}

function ensure_dir(string $dir): void
{
    if ($dir === '' || $dir === '.' || $dir === DIRECTORY_SEPARATOR) {
        return;
    }
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('ساخت پوشه ناموفق: ' . $dir);
    }
}

/** @return array<string,mixed> */
function load_state(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

/** @param array<string,mixed> $state */
function save_state(string $path, array $state): void
{
    $state['updated_at'] = date('c');
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents($path, $json . PHP_EOL) === false) {
        throw new RuntimeException('نوشتن state ناموفق: ' . $path);
    }
}

/** @return resource|null */
function acquire_lock(string $path)
{
    $fp = fopen($path, 'c+');
    if ($fp === false) {
        return null;
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return null;
    }
    ftruncate($fp, 0);
    fwrite($fp, (string) getmypid() . PHP_EOL . date('c') . PHP_EOL);
    fflush($fp);
    return $fp;
}

/** @param resource|null $fp */
function release_lock($fp, string $path): void
{
    if (!is_resource($fp)) {
        return;
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    @unlink($path);
}

/** @param list<string> $allowedSources */
function print_help(array $allowedSources): void
{
    $srcList = implode(',', $allowedSources);
    echo <<<TXT
زمان‌بند کرال دوره‌ای بازار (دیوار + شیپور + ترب)

استفاده:
  php tools/crawl-scheduler.php [گزینه‌ها]

گزینه‌ها:
  --run                 اجرای واقعی (جمع‌آوری با کردیت + ایمپورت DB)
  --force               نادیده گرفتن فاصلهٔ زمانی
  --interval-hours=N    حداقل فاصله بین دو اجرای موفق (پیش‌فرض ۶۰ ≈ ۲٫۵ روز)
  --sources={$srcList}
                        پیش‌فرض: هر سه منبع
  --categories=a,b,c    پیش‌فرض: mobile-phones,cars,real-estate
  --city=tehran         شهر (برای دیوار/شیپور؛ پیش‌فرض tehran)
  --all-cities          کل کشور (دیوار/شیپور)
  --items=N             سقف آگهی هر دور هر دسته (پیش‌فرض ۲۰)
  --rounds=N            تعداد دور جمع‌آوری (پیش‌فرض ۲)
  --round-delay=N       فاصله دورها به ثانیه (پیش‌فرض ۱۲۰)
  --category-delay=N    فاصله بین دسته‌ها به ثانیه (پیش‌فرض ۹۰)
  --source-delay=N      فاصله بین منابع به ثانیه (پیش‌فرض ۱۸۰)
  --retry=N             تلاش مجدد محدودیت نرخ (پیش‌فرض ۳)
  --retry-delay=N       پایهٔ انتظار بعد از rate-limit (پیش‌فرض ۱۸۰؛ هر تلاش ×n)
  --backfill            بعد از ایمپورت، نرمال‌سازی به listings_norm
  --backup=PATH         بکاپ الزامی برای --backfill
  --i-confirm-production  اگر سرور production است برای backfill
  --skip-collect        فقط ایمپورت/بک‌فیل
  --skip-import         فقط جمع‌آوری
  --help                همین راهنما

پوشش دسته‌ها:
  دیوار   → موبایل + خودرو + املاک
  شیپور   → موبایل + خودرو + املاک
  ترب     → موبایل + خودرو  (املاک فعلاً نگاشت ندارد)

TXT;
}
