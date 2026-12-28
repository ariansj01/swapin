<?php
/**
 * سواپین — ایمپورت آگهی‌های نمونه (دیجیتال + املاک) روی دیتابیس سایت
 *
 * داده‌ی خودکفا و کامیت‌شده را می‌خواند: database/seed/market-import/
 *   ads.json    — فهرست آگهی‌ها (عنوان، توضیح، شهر، دسته، تصاویر، ...)
 *   users.json  — کاربران واقعی‌نما برای مالکیت آگهی‌ها
 *   images/...  — تصاویر آگهی‌ها
 *
 * کارها:
 *   ۱) کاربران را (بر اساس ایمیل/موبایل) در جدول users می‌سازد اگر نبودند.
 *   ۲) هر آگهی را در جدول listings درج می‌کند (category_id از اسلاگ برگ).
 *   ۳) تصاویر را با نام‌گذاری سایت به uploads/ کپی و در listing_images ثبت می‌کند.
 *
 * پیش‌فرض «dry-run» است و چیزی تغییر نمی‌کند. برای اعمال واقعی «--apply».
 * برای جلوگیری از درج تکراری، نگاشت ad_id → listing_id در
 * storage/listings_import_map.json نگه داشته می‌شود و در اجرای بعدی رد می‌شود.
 *
 * عمداً includes/config.php لود نمی‌شود تا مایگریشن‌های خودکار CLI اجرا نشوند.
 *
 * اجرا (روی سرور، از ریشه‌ی پروژه):
 *   php tools/listings-import.php                 # پیش‌نمایش (dry-run)
 *   php tools/listings-import.php --apply         # ساخت کاربران + درج آگهی‌ها
 *   php tools/listings-import.php --apply --users-only
 *   php tools/listings-import.php --apply --group=mobile-phones
 *   php tools/listings-import.php --apply --limit=5
 *   php tools/listings-import.php --reset --apply # حذف آگهی‌های ایمپورت‌شده و درج مجدد
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$ROOT       = dirname(__DIR__);
$SEED_DIR   = $ROOT . '/database/seed/market-import';
$UPLOAD_DIR = $ROOT . '/uploads';
$MAP_FILE   = $ROOT . '/storage/listings_import_map.json';

$apply      = false;
$usersOnly  = false;
$listingsOnly = false;
$reset      = false;
$force      = false;
$dir        = $SEED_DIR;
$groups     = [];
$limit      = 0;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') { print_help(); exit(0); }
    if ($arg === '--apply')         { $apply = true; continue; }
    if ($arg === '--users-only')    { $usersOnly = true; continue; }
    if ($arg === '--listings-only') { $listingsOnly = true; continue; }
    if ($arg === '--reset')         { $reset = true; continue; }
    if ($arg === '--force')         { $force = true; continue; }
    if (preg_match('/^--([a-zA-Z-]+)(?:=(.*))?$/s', $arg, $m)) {
        $val = $m[2] ?? '';
        switch ($m[1]) {
            case 'dir':    $dir = rtrim($val, "/\\"); break;
            case 'group':  $groups = array_values(array_filter(array_map('trim', explode(',', $val)))); break;
            case 'limit':  $limit = max(0, (int)$val); break;
            default:
                fwrite(STDERR, "گزینه‌ی ناشناخته: --{$m[1]}" . PHP_EOL);
                exit(2);
        }
        continue;
    }
    fwrite(STDERR, "آرگومان نامعتبر: $arg" . PHP_EOL);
    exit(2);
}

// ── اتصال دیتابیس ────────────────────────────────────────────────────────────
$dbHost = getenv('SWAPIN_DB_HOST');
$dbName = getenv('SWAPIN_DB_NAME');
$dbUser = getenv('SWAPIN_DB_USER');
$dbPass = getenv('SWAPIN_DB_PASS');
$dbHost = ($dbHost !== false && $dbHost !== '') ? $dbHost : 'localhost';
$dbName = ($dbName !== false && $dbName !== '') ? $dbName : 'kala_b_kala';
$dbUser = ($dbUser !== false && $dbUser !== '') ? $dbUser : 'root';
$dbPass = ($dbPass === false) ? '' : $dbPass;

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'اتصال به دیتابیس ناموفق بود: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// ── ستون‌های موجود (برای سازگاری با مایگریشن‌های متفاوت) ─────────────────────
function t_cols(PDO $pdo, string $table): array {
    static $cache = [];
    if (!isset($cache[$table])) {
        $cache[$table] = array_column($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(), 'Field');
    }
    return $cache[$table];
}
function has_col(PDO $pdo, string $table, string $col): bool {
    return in_array($col, t_cols($pdo, $table), true);
}

// ── ورودی‌ها ─────────────────────────────────────────────────────────────────
$adsFile   = $dir . '/ads.json';
$usersFile = $dir . '/users.json';
if (!is_file($adsFile) || !is_file($usersFile)) {
    fwrite(STDERR, "فایل‌های seed یافت نشد در: $dir" . PHP_EOL);
    exit(1);
}
$adsData   = json_decode((string)file_get_contents($adsFile), true);
$usersData = json_decode((string)file_get_contents($usersFile), true);
$ads   = $adsData['ads'] ?? [];
$users = $usersData['users'] ?? [];
$defaultPassword = (string)($adsData['password'] ?? $usersData['password'] ?? 'Swaapin@1404');

// فیلتر گروه/تعداد
if ($groups !== []) {
    $ads = array_values(array_filter($ads, fn($a) => in_array((string)($a['group'] ?? ''), $groups, true)));
}
if ($limit > 0) {
    $ads = array_slice($ads, 0, $limit);
}

// نگاشت اجرای قبلی
$map = ['users' => [], 'listings' => []];
if (is_file($MAP_FILE)) {
    $j = json_decode((string)file_get_contents($MAP_FILE), true);
    if (is_array($j)) $map = array_merge($map, $j);
}

echo 'محیط: ' . ($apply ? 'اعمال واقعی' : 'فقط پیش‌نمایش (dry-run)') . '   |   دیتابیس: ' . $dbName . PHP_EOL;
echo 'آگهی‌ها: ' . count($ads) . '   |   کاربران: ' . count($users) . '   |   seed: ' . $dir . PHP_EOL;

// پیش‌بررسی تصاویر: آیا فایل‌ها روی همین مسیر seed موجودند؟
$imgRefs = 0;
$imgFound = 0;
foreach ($ads as $a) {
    foreach ((array)($a['images'] ?? []) as $rel) {
        $imgRefs++;
        if (is_file($dir . '/images/' . $rel)) $imgFound++;
    }
}
echo "تصاویر ارجاع‌شده: {$imgRefs}   |   یافت‌شده روی دیسک: {$imgFound}" . PHP_EOL;
if ($imgRefs > 0 && $imgFound === 0) {
    echo '⚠ هیچ تصویری یافت نشد؛ مطمئن شوید پوشه‌ی images کنار ads.json روی سرور کپی شده است.' . PHP_EOL;
}
echo str_repeat('─', 68) . PHP_EOL;

// ── ۱) کاربران ───────────────────────────────────────────────────────────────
$ownerIds = [];
$uCreated = 0;
$uFound   = 0;

if (!$listingsOnly) {
    foreach ($users as $u) {
        $name  = trim((string)($u['name'] ?? ''));
        $email = trim((string)($u['email'] ?? ''));
        $phone = trim((string)($u['phone'] ?? ''));
        if ($name === '' || ($email === '' && $phone === '')) continue;

        $existing = null;
        if ($email !== '') {
            $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $st->execute([$email]);
            $existing = $st->fetchColumn() ?: null;
        }
        if (!$existing && $phone !== '') {
            $st = $pdo->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
            $st->execute([$phone]);
            $existing = $st->fetchColumn() ?: null;
        }

        if ($existing) {
            $ownerIds[] = (int)$existing;
            $uFound++;
            echo "  ↺ کاربر موجود: $name (#$existing)" . PHP_EOL;
            continue;
        }

        if (!$apply) {
            $ownerIds[] = 0;
            echo "  + کاربر جدید: $name <$email> $phone" . PHP_EOL;
            continue;
        }

        $uid = insert_user($pdo, $u, $defaultPassword);
        $ownerIds[] = $uid;
        $uCreated++;
        echo "  ✓ کاربر ساخته شد: $name (#$uid)" . PHP_EOL;
    }
    echo str_repeat('─', 68) . PHP_EOL;
}

if ($usersOnly) {
    echo "کاربران → ساخته‌شده: $uCreated   موجود: $uFound" . PHP_EOL;
    if ($apply && $uCreated > 0) save_map($MAP_FILE, $map);
    exit(0);
}

// در حالت پیش‌نمایش، برای نمایش مالک از شناسه‌ی کاربران موجود/فرضی استفاده می‌کنیم
if ($ownerIds === []) {
    $st = $pdo->query('SELECT id FROM users ORDER BY id LIMIT 5');
    $ownerIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
$ownerIds = array_values(array_filter($ownerIds));

// ── ۲) ریست (حذف آگهی‌های ایمپورت‌شده‌ی قبلی) ─────────────────────────────────
if ($reset && !empty($map['listings'])) {
    $resetCount = 0;
    $imgCount = 0;
    foreach ($map['listings'] as $adId => $rec) {
        $lid = (int)($rec['listing_id'] ?? 0);
        if ($lid <= 0) continue;
        if ($apply) {
            $st = $pdo->prepare('SELECT filename FROM listing_images WHERE listing_id = ?');
            $st->execute([$lid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $fn) {
                $p = $UPLOAD_DIR . '/' . $fn;
                if (is_file($p)) { @unlink($p); $imgCount++; }
            }
            $pdo->prepare('DELETE FROM listing_images WHERE listing_id = ?')->execute([$lid]);
            $pdo->prepare('DELETE FROM listings WHERE id = ?')->execute([$lid]);
        }
        $resetCount++;
    }
    echo ($apply ? '✓' : '•') . " ریست آگهی‌های ایمپورت‌شده: $resetCount" . ($apply ? " (تصاویر حذف‌شده: $imgCount)" : '') . PHP_EOL;
    if ($apply) {
        $map['listings'] = [];
        save_map($MAP_FILE, $map);
    }
    echo str_repeat('─', 68) . PHP_EOL;
    if (!$apply) {
        echo 'برای حذف واقعی «--apply» را اضافه کنید.' . PHP_EOL;
        exit(0);
    }
}

// ── ۳) درج آگهی‌ها ───────────────────────────────────────────────────────────
if (!is_dir($UPLOAD_DIR)) @mkdir($UPLOAD_DIR, 0775, true);

$mapListings   = $map['listings'];
$idx           = 0;
$created       = 0;
$skipped       = 0;
$failed        = 0;
$imagesCopied  = 0;
$catCache      = [];
$missingSlugs  = [];

foreach ($ads as $ad) {
    $adId  = (string)($ad['ad_id'] ?? '');
    $title = trim((string)($ad['title'] ?? ''));
    $slug  = (string)($ad['category_slug'] ?? '');
    if ($adId === '' || $title === '') continue;

    if (!$force && isset($mapListings[$adId])) {
        $skipped++;
        echo "  ↷ رد (قبلاً ایمپورت‌شده): $title  → #{$mapListings[$adId]['listing_id']}" . PHP_EOL;
        continue;
    }

    if (!isset($catCache[$slug])) {
        $st = $pdo->prepare('SELECT id, parent_id FROM categories WHERE slug = ? AND is_active = 1 LIMIT 1');
        $st->execute([$slug]);
        $row = $st->fetch();
        if (!$row) {
            $st = $pdo->prepare('SELECT id, parent_id FROM categories WHERE slug = ? LIMIT 1');
            $st->execute([$slug]);
            $row = $st->fetch();
        }
        $catCache[$slug] = $row
            ? ['leaf' => (int)$row['id'], 'parent' => (int)($row['parent_id'] ?? 0)]
            : ['leaf' => 0, 'parent' => 0];
    }
    $categoryId = $catCache[$slug]['leaf'];
    $parentId   = $catCache[$slug]['parent'];

    $owner = $ownerIds[$idx % max(1, count($ownerIds))] ?? 0;
    $idx++;

    $imgs = is_array($ad['images'] ?? null) ? $ad['images'] : [];
    $imgCount = count($imgs);

    if ($categoryId <= 0 || (!$apply && $owner <= 0 && $ownerIds === [])) {
        $failed++;
        $missingSlugs[$slug] = ($missingSlugs[$slug] ?? 0) + 1;
        echo "  ✗ ناموفق (دسته «{$slug}» یافت نشد): $title" . PHP_EOL;
        continue;
    }

    if (!$apply) {
        echo sprintf(
            "  • %s  [%s]  شهر=%s  تصویر=%d  کاربر=#%s",
            $title, $slug, (string)($ad['city'] ?? '-'), $imgCount, $owner > 0 ? (string)$owner : '?'
        ) . PHP_EOL;
        continue;
    }

    try {
        $pdo->beginTransaction();
        $listingId = insert_listing($pdo, $ad, $categoryId, $parentId, $owner);

        $copied = [];
        $primarySet = false;
        $sort = 0;
        foreach ($imgs as $rel) {
            $src = $dir . '/images/' . $rel;
            if (!is_file($src)) continue;
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if ($ext === '') $ext = 'jpg';
            $fname = 'listing_' . uniqid('', true) . '_' . time() . '.' . $ext;
            $dest  = $UPLOAD_DIR . '/' . $fname;
            if (!@copy($src, $dest)) continue;
            @chmod($dest, 0644);

            $pdo->prepare('INSERT INTO listing_images (listing_id, filename, is_primary, sort_order) VALUES (?, ?, ?, ?)')
                ->execute([$listingId, $fname, $primarySet ? 0 : 1, $sort]);
            $primarySet = true;
            $copied[] = $fname;
            $sort++;
        }

        $pdo->commit();

        $mapListings[$adId] = ['listing_id' => $listingId, 'images' => $copied];
        $imagesCopied += count($copied);
        $created++;
        echo sprintf("  ✓ %s  #%d  (تصویر: %d)", $title, $listingId, count($copied)) . PHP_EOL;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $failed++;
        echo "  ✗ خطا در «{$title}»: " . $e->getMessage() . PHP_EOL;
    }
}

// ── گزارش ────────────────────────────────────────────────────────────────────
echo str_repeat('─', 68) . PHP_EOL;
if ($apply) {
    $map['listings'] = $mapListings;
    save_map($MAP_FILE, $map);
    printf("درج‌شده: %d   تصاویر کپی‌شده: %d   رد‌شده: %d   ناموفق: %d%s",
        $created, $imagesCopied, $skipped, $failed, PHP_EOL);
    if ($missingSlugs !== []) {
        echo 'اسلاگ‌های دسته‌ی یافت‌نشده: ' . implode(', ', array_keys($missingSlugs)) . PHP_EOL;
        echo 'راه‌حل: ابتدا «php tools/category-migrate.php --apply» را اجرا کنید.' . PHP_EOL;
    }
    echo 'نگاشت ذخیره شد: ' . $MAP_FILE . PHP_EOL;
} else {
    echo 'پیش‌نمایش انجام شد. برای اعمال واقعی «--apply» را اضافه کنید.' . PHP_EOL;
}
exit($failed > 0 ? 1 : 0);

// ── توابع ────────────────────────────────────────────────────────────────────
function insert_user(PDO $pdo, array $u, string $password): int
{
    $data = [
        'name'               => (string)$u['name'],
        'email'              => (string)($u['email'] ?? ''),
        'phone'              => ($u['phone'] ?? '') !== '' ? (string)$u['phone'] : null,
        'city'               => ($u['city'] ?? '') !== '' ? (string)$u['city'] : null,
        'bio'                => ($u['bio'] ?? '') !== '' ? (string)$u['bio'] : null,
        'password_hash'      => password_hash($password, PASSWORD_BCRYPT),
        'role'               => 'user',
        'seller_type'        => 'personal',
        'kyc_status'         => 'none',
        'subscription_plan'  => 'none',
        'verification_level' => 2,
        'is_active'          => 1,
    ];
    $data = array_filter($data, fn($k) => has_col($pdo, 'users', $k), ARRAY_FILTER_USE_KEY);
    $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($data)));
    $ph   = implode(', ', array_fill(0, count($data), '?'));
    $pdo->prepare("INSERT INTO users ($cols) VALUES ($ph)")->execute(array_values($data));
    return (int)$pdo->lastInsertId();
}

function insert_listing(PDO $pdo, array $ad, int $leafId, int $parentId, int $ownerId): int
{
    $price   = isset($ad['price']) && $ad['price'] !== null ? (int)$ad['price'] : null;
    $est     = (float)($ad['estimated_value'] ?? ($price ?? 0));
    $group   = (string)($ad['group'] ?? '');

    // متن «به دنبال چه چیزی» از خود آگهی (در صورت وجود) وگرنه متن پیش‌فرض.
    $wantText = trim((string)($ad['want_in_return'] ?? ''));
    if ($wantText === '') {
        $wantText = $group === 'real-estate'
            ? 'معاوضه با ملک مشابه یا فروش'
            : 'معاوضه با کالای مشابه یا قیمت توافقی';
    }

    $data = [
        'user_id'         => $ownerId,
        'category_id'     => $parentId > 0 ? $parentId : $leafId,
        'title'           => mb_substr((string)$ad['title'], 0, 200),
        'description'     => (string)($ad['description'] ?? ''),
        'condition'       => in_array($ad['condition'] ?? 'good', ['new', 'like_new', 'good', 'fair', 'poor'], true) ? $ad['condition'] : 'good',
        'estimated_value' => $est,
        'want_in_return'  => $wantText,
        'want_type'       => 'any',
        'city'            => ($ad['city'] ?? '') !== '' ? (string)$ad['city'] : null,
        'status'          => 'active',
        'review_status'   => 'approved',
        'is_featured'     => 0,
        'views'           => random_int(3, 120),
    ];

    // زیردستهٔ برگ (مثل «گوشی موبایل» یا «خودرو»): بدون آن، بخش «ویژگی‌ها» رندر نمی‌شود.
    if ($parentId > 0 && has_col($pdo, 'listings', 'subcategory_id')) {
        $data['subcategory_id'] = $leafId;
    }

    if (($ad['posted_at'] ?? null) !== null && $ad['posted_at'] !== '') {
        $data['created_at'] = (string)$ad['posted_at'];
    }

    if (has_col($pdo, 'listings', 'listing_mode')) {
        $data['listing_mode'] = $price !== null ? 'both' : 'swap';
    }
    // منبع آگهی = import (seed): در شمارش موجودی واقعی، آستانهٔ ایندکس و سایت‌مپ شمرده نمی‌شود.
    if (has_col($pdo, 'listings', 'source')) {
        $data['source'] = 'import';
    }
    if (has_col($pdo, 'listings', 'sell_price')) {
        $data['sell_price'] = $price ?? 0;
    }
    if (has_col($pdo, 'listings', 'published_at')) {
        $data['published_at'] = $data['created_at'] ?? date('Y-m-d H:i:s');
    }
    if (has_col($pdo, 'listings', 'latitude') && isset($ad['lat']) && $ad['lat'] !== null) {
        $data['latitude'] = (float)$ad['lat'];
    }
    if (has_col($pdo, 'listings', 'longitude') && isset($ad['lng']) && $ad['lng'] !== null) {
        $data['longitude'] = (float)$ad['lng'];
    }
    if (has_col($pdo, 'listings', 'listing_attrs') && !empty($ad['attrs'])) {
        $attrs = $ad['attrs'];
        if (is_array($attrs) && $attrs !== []) {
            $data['listing_attrs'] = json_encode($attrs, JSON_UNESCAPED_UNICODE);
        }
    }

    $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($data)));
    $ph   = implode(', ', array_fill(0, count($data), '?'));
    $pdo->prepare("INSERT INTO listings ($cols) VALUES ($ph)")->execute(array_values($data));
    return (int)$pdo->lastInsertId();
}

function save_map(string $file, array $map): void
{
    @file_put_contents($file, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function print_help(): void
{
    echo <<<TXT
ایمپورت آگهی‌های نمونه (دیجیتال + املاک) روی دیتابیس سایت

استفاده:
  php tools/listings-import.php [گزینه‌ها]

گزینه‌ها:
  --apply            اعمال واقعی (پیش‌فرض: فقط پیش‌نمایش)
  --users-only       فقط ساخت کاربران
  --listings-only    فقط درج آگهی‌ها (بدون دست‌زدن به کاربران)
  --group=a,b        فقط گروه‌های مشخص (real-estate, mobile-phones)
  --limit=N          فقط N آگهی اول
  --reset            حذف آگهی‌های ایمپورت‌شده‌ی قبلی (از روی نگاشت) — همراه --apply اعمال می‌شود
  --force            نادیده‌گرفتن نگاشت و درج مجدد
  --dir=مسیر          مسیر پوشه‌ی seed (پیش‌فرض: database/seed/market-import)
  --help             همین راهنما

تنظیمات اتصال از .env خوانده می‌شود: SWAPIN_DB_HOST / SWAPIN_DB_NAME / SWAPIN_DB_USER / SWAPIN_DB_PASS
رمز عبور پیش‌فرض کاربران ساخته‌شده در فایل users.json ذخیره شده است.

TXT;
}
