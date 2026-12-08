<?php
/**
 * سواپین — زمان‌بند کرال دوره‌ای داده‌ی بازار (دیجیتال / خودرو / املاک)
 *
 * هدف:
 *   هر ۲ تا ۳ روز، با همان زنجیره‌ی موجود، آگهی تازه از دیوار (برچین) بگیرد و
 *   وارد دیتابیس کند تا به‌مرور `market_comps` (و در صورت فعال بودن، `listings_norm`) غنی‌تر شود.
 *
 * زنجیره:
 *   ۱) market-collect.php  → storage/market_raw
 *   ۲) market-import.php   → جدول market_comps
 *   ۳) (اختیاری) estimate-backfill.php → listings_norm
 *
 * پیش‌فرض «برآورد» است و کردیت/DB تغییر نمی‌کند. اجرای واقعی فقط با `--run`.
 *
 * نمونه‌ها:
 *   php tools/crawl-scheduler.php
 *   php tools/crawl-scheduler.php --run
 *   php tools/crawl-scheduler.php --run --force
 *   php tools/crawl-scheduler.php --run --backfill --backup=/path/to/swaapin_market.sql.gz
 *   php tools/crawl-scheduler.php --interval-hours=48 --items=20 --rounds=3 --run
 *
 * پیشنهاد cron (هر روز چک؛ خود اسکریپت فاصلهٔ ۲–۳ روز را رعایت می‌کند):
 *   15 3 * * * cd /path/to/swaapin && php tools/crawl-scheduler.php --run >> storage/logs/crawl-scheduler.log 2>&1
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

$ROOT = dirname(__DIR__);
$php  = PHP_BINARY !== '' ? PHP_BINARY : 'php';

$cfg = [
    'run'            => false,
    'force'          => false,
    'backfill'       => false,
    'intervalHours'  => 60, // وسط بازهٔ ۲–۳ روز
    'categories'     => 'mobile-phones,cars,real-estate',
    'city'           => 'tehran',
    'allCities'      => false,
    'items'          => 20,
    'rounds'         => 3,
    'roundDelay'     => 30,
    'retry'          => 2,
    'continueOnError'=> true,
    'source'         => 'divar',
    'backup'         => (string) (getenv('ESTIMATE_BACKFILL_BACKUP') ?: ''),
    'confirmProd'    => false,
    'state'          => $ROOT . '/storage/private/crawl-scheduler.state.json',
    'lock'           => $ROOT . '/storage/private/crawl-scheduler.lock',
    'skipCollect'    => false,
    'skipImport'     => false,
];

/** نگاشت دستهٔ دیوار → زیردستهٔ تخمین برای backfill */
$BACKFILL_MAP = [
    'mobile-phones' => ['subcategory' => 'mobile',     'label' => 'دیجیتال/موبایل'],
    'cars'          => ['subcategory' => 'car',        'label' => 'خودرو'],
    'real-estate'   => ['subcategory' => 'apartment',  'label' => 'املاک'],
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        print_help();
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
            case 'category':
            case 'categories':     $cfg['categories'] = trim($val); break;
            case 'city':           $cfg['city'] = trim($val); break;
            case 'items':          $cfg['items'] = max(1, min(100, (int) $val)); break;
            case 'rounds':         $cfg['rounds'] = max(1, min(50, (int) $val)); break;
            case 'round-delay':    $cfg['roundDelay'] = max(5, (int) $val); break;
            case 'retry':          $cfg['retry'] = max(0, min(5, (int) $val)); break;
            case 'source':         $cfg['source'] = trim($val); break;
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

$categories = array_values(array_filter(array_map('trim', explode(',', $cfg['categories'])), static fn($c) => $c !== ''));
if ($categories === []) {
    fwrite(STDERR, "هیچ دسته‌ای مشخص نشده است." . PHP_EOL);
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
echo 'دسته‌ها     : ' . implode(', ', $categories) . PHP_EOL;
echo 'بازهٔ هدف   : هر ' . $cfg['intervalHours'] . ' ساعت (~' . round($cfg['intervalHours'] / 24, 1) . ' روز)' . PHP_EOL;
echo 'آخرین موفقیت: ' . ($last > 0 ? date('Y-m-d H:i:s', $last) . " ({$ageH} ساعت پیش)" : 'هرگز') . PHP_EOL;
echo 'جمع‌آوری    : items=' . $cfg['items'] . ' rounds=' . $cfg['rounds'] . ' city=' . ($cfg['allCities'] ? 'all' : $cfg['city']) . PHP_EOL;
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
    if (!$cfg['skipCollect']) {
        echo '  ۱) collect  → ' . collect_cmd($php, $ROOT, $cfg, $categories, false) . PHP_EOL;
    }
    if (!$cfg['skipImport']) {
        foreach ($categories as $cat) {
            echo '  ۲) import   → ' . import_cmd($php, $ROOT, $cfg, false, $cat) . PHP_EOL;
        }
    }
    if ($cfg['backfill']) {
        foreach ($categories as $cat) {
            if (!isset($BACKFILL_MAP[$cat])) {
                continue;
            }
            echo '  ۳) backfill → ' . $BACKFILL_MAP[$cat]['label'] . ' (' . $cat . ')' . PHP_EOL;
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
    'categories' => $categories,
    'steps'      => [],
    'ok'         => true,
];

try {
    // ── ۱) جمع‌آوری خام ────────────────────────────────────────────────────
    if (!$cfg['skipCollect']) {
        echo PHP_EOL . '▶ مرحله ۱: جمع‌آوری (market-collect)' . PHP_EOL;
        $cmd = collect_cmd($php, $ROOT, $cfg, $categories, true);
        $rc = run_cmd($cmd);
        $report['steps']['collect'] = ['cmd' => $cmd, 'exit' => $rc];
        if ($rc !== 0) {
            $report['ok'] = false;
            throw new RuntimeException("جمع‌آوری ناموفق بود (exit={$rc}).");
        }
    } else {
        echo PHP_EOL . '⏭ جمع‌آوری رد شد (--skip-collect)' . PHP_EOL;
    }

    // ── ۲) ایمپورت به market_comps ──────────────────────────────────────────
    if (!$cfg['skipImport']) {
        echo PHP_EOL . '▶ مرحله ۲: ایمپورت به market_comps' . PHP_EOL;
        $importOk = true;
        foreach ($categories as $cat) {
            $cmd = import_cmd($php, $ROOT, $cfg, true, $cat);
            echo '  · دسته ' . $cat . PHP_EOL;
            $rc = run_cmd($cmd);
            $report['steps']['import'][$cat] = ['cmd' => $cmd, 'exit' => $rc];
            if ($rc !== 0) {
                $importOk = false;
                $report['ok'] = false;
                fwrite(STDERR, "  ایمپورت {$cat} ناموفق (exit={$rc})" . PHP_EOL);
            }
        }
        if (!$importOk) {
            throw new RuntimeException('حداقل یک ایمپورت ناموفق بود.');
        }
    } else {
        echo PHP_EOL . '⏭ ایمپورت رد شد (--skip-import)' . PHP_EOL;
    }

    // ── ۳) بک‌فیل اختیاری به listings_norm ──────────────────────────────────
    if ($cfg['backfill']) {
        echo PHP_EOL . '▶ مرحله ۳: بک‌فیل به listings_norm' . PHP_EOL;
        if ($cfg['backup'] === '') {
            throw new RuntimeException('بک‌فیل بدون --backup یا ENV ESTIMATE_BACKFILL_BACKUP مجاز نیست.');
        }
        foreach ($categories as $cat) {
            if (!isset($BACKFILL_MAP[$cat])) {
                echo "  · {$cat}: نگاشت backfill ندارد؛ رد شد." . PHP_EOL;
                continue;
            }
            $sub = $BACKFILL_MAP[$cat]['subcategory'];
            $cmd = backfill_cmd($php, $ROOT, $cfg, $cat, $sub);
            echo '  · ' . $BACKFILL_MAP[$cat]['label'] . " (group={$cat}, sub={$sub})" . PHP_EOL;
            $rc = run_cmd($cmd);
            $report['steps']['backfill'][$cat] = ['cmd' => $cmd, 'exit' => $rc];
            if ($rc !== 0) {
                $report['ok'] = false;
                throw new RuntimeException("بک‌فیل {$cat} ناموفق بود (exit={$rc}).");
            }
        }
    }

    $state['last_success_at'] = time();
    $state['last_report'] = $report;
    $state['last_categories'] = $categories;
    save_state($cfg['state'], $state);

    echo PHP_EOL . str_repeat('─', 64) . PHP_EOL;
    echo '✓ کرال دوره‌ای تمام شد. داده در market_comps' . ($cfg['backfill'] ? ' و listings_norm' : '') . ' به‌روز شد.' . PHP_EOL;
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

/** @param list<string> $categories */
function collect_cmd(string $php, string $root, array $cfg, array $categories, bool $real): string
{
    $parts = [
        escapeshellarg($php),
        escapeshellarg($root . '/tools/market-collect.php'),
        '--category=' . escapeshellarg(implode(',', $categories)),
        '--items=' . (int) $cfg['items'],
        '--rounds=' . (int) $cfg['rounds'],
        '--round-delay=' . (int) $cfg['roundDelay'],
        '--retry=' . (int) $cfg['retry'],
    ];
    if (!empty($cfg['continueOnError'])) {
        $parts[] = '--continue-on-error';
    }
    if (!empty($cfg['allCities'])) {
        $parts[] = '--all-cities';
    } else {
        $parts[] = '--city=' . escapeshellarg((string) $cfg['city']);
    }
    if ($real) {
        $parts[] = '--run';
    }
    return implode(' ', $parts);
}

function import_cmd(string $php, string $root, array $cfg, bool $real, ?string $category = null): string
{
    $parts = [
        escapeshellarg($php),
        escapeshellarg($root . '/tools/market-import.php'),
        '--source=' . escapeshellarg((string) $cfg['source']),
    ];
    if ($category !== null && $category !== '') {
        $parts[] = '--category=' . escapeshellarg($category);
    }
    if ($real) {
        $parts[] = '--apply';
    }
    return implode(' ', $parts);
}

function backfill_cmd(string $php, string $root, array $cfg, string $group, string $subcategory): string
{
    $parts = [
        escapeshellarg($php),
        escapeshellarg($root . '/tools/estimate-backfill.php'),
        '--execute',
        '--group=' . escapeshellarg($group),
        '--subcategory=' . escapeshellarg($subcategory),
        '--source=' . escapeshellarg((string) $cfg['source']),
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

function print_help(): void
{
    echo <<<TXT
زمان‌بند کرال دوره‌ای بازار (دیجیتال + خودرو + املاک)

استفاده:
  php tools/crawl-scheduler.php [گزینه‌ها]

گزینه‌ها:
  --run                 اجرای واقعی (جمع‌آوری با کردیت + ایمپورت DB)
  --force               نادیده گرفتن فاصلهٔ زمانی
  --interval-hours=N    حداقل فاصله بین دو اجرای موفق (پیش‌فرض ۶۰ ≈ ۲٫۵ روز)
  --categories=a,b,c    پیش‌فرض: mobile-phones,cars,real-estate
  --city=tehran         شهر (پیش‌فرض tehran)
  --all-cities          کل کشور
  --items=N             سقف آگهی هر دور هر دسته (پیش‌فرض ۲۰)
  --rounds=N            تعداد دور جمع‌آوری (پیش‌فرض ۳)
  --round-delay=N       فاصله دورها به ثانیه (پیش‌فرض ۳۰)
  --retry=N             تلاش مجدد محدودیت نرخ (پیش‌فرض ۲)
  --source=divar        نام منبع برای ایمپورت
  --backfill            بعد از ایمپورت، نرمال‌سازی به listings_norm
  --backup=PATH         بکاپ الزامی برای --backfill (یا ENV ESTIMATE_BACKFILL_BACKUP)
  --i-confirm-production  اگر سرور production است برای backfill
  --skip-collect        فقط ایمپورت/بک‌فیل (بدون کرال تازه)
  --skip-import         فقط جمع‌آوری (بدون نوشتن DB)
  --help                همین راهنما

نکته:
  کرال زندهٔ لحظه‌ای تخمین (External Fetch) داده را در DB ذخیره نمی‌کند.
  این زمان‌بند همان مسیر market-collect → market-import است که DB را غنی می‌کند.

TXT;
}
