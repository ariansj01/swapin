<?php
/**
 * سواپین — اصلاح دستهٔ آگهی‌های جابه‌جا بر پایهٔ «دادهٔ خود آگهی» (General rule)
 *
 * این ابزار دیگر نگاشت دستی «id آگهی → برگ» ندارد؛ دستهٔ درستِ هر آگهی از روی
 * عنوان و توضیحاتِ خود آگهی و با نگاشت کلیدواژهٔ مشترک (includes/category_rules.php)
 * استنتاج می‌شود و اگر با دستهٔ فعلی آگهی اختلاف داشت، پیشنهاد/اعمال جابه‌جایی می‌شود.
 *
 * نگاشت کلیدواژه منبع حقیقت واحد است؛ برای افزودن/اصلاح دسته فقط همان فایل به‌روز می‌شود.
 *
 * پیش‌فرض «dry-run» است و هیچ چیزی تغییر نمی‌کند. برای اعمال واقعی «--apply».
 *
 * گزینه‌ها:
 *   --apply            اعمال واقعی تغییرات (بدون آن فقط پیش‌نمایش).
 *   --ids=1328,263     فقط بررسی همین شناسه‌ها (اختیاری).
 *   --limit=5000       حداکثر تعداد آگهی بررسی‌شده (پیش‌فرض ۵۰۰۰).
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/listings-category-fix.php
 *   php tools/listings-category-fix.php --ids=1328
 *   php tools/listings-category-fix.php --apply
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');
require_once __DIR__ . '/../includes/category_rules.php';

$args  = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);

$idsFilter = [];
foreach ($args as $a) {
    if (str_starts_with($a, '--ids=')) {
        foreach (explode(',', substr($a, 6)) as $piece) {
            $piece = (int) trim($piece);
            if ($piece > 0) {
                $idsFilter[] = $piece;
            }
        }
    }
}
$limit = 5000;
foreach ($args as $a) {
    if (str_starts_with($a, '--limit=')) {
        $limit = max(1, min(50000, (int) substr($a, 8)));
    }
}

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
    fwrite(STDERR, "اتصال به دیتابیس ناموفق بود: " . $e->getMessage() . "\n");
    exit(1);
}

// ── خواندن درخت دسته: نگاشت id → [slug,parent_id,is_active] و slug → id ──────
$byId   = [];
$leafId = []; // slug برگ (parent_id != 0) → id
foreach ($pdo->query('SELECT id, slug, parent_id, is_active FROM categories') as $r) {
    $id     = (int) $r['id'];
    $parent = (int) ($r['parent_id'] ?? 0);
    $slug   = (string) $r['slug'];
    $active = (int) ($r['is_active'] ?? 0);
    $byId[$id] = ['slug' => $slug, 'parent_id' => $parent, 'is_active' => $active];
    if ($parent !== 0 && $active === 1 && $slug !== '') {
        $leafId[$slug] = $id;
    }
}

$validSlugs = function_exists('swaapin_category_keyword_map')
    ? array_keys(swaapin_category_keyword_map())
    : [];
$missingLeaves = array_values(array_diff($validSlugs, array_keys($leafId)));

echo $apply
    ? "حالت اعمال (--apply)\n"
    : "حالت آزمایشی (dry-run) — برای اعمال «--apply» بزنید\n";
echo 'قاعدهٔ دستهٔ برگ‌های شناخته‌شده: ' . count($validSlugs) . " برگ\n";
if ($missingLeaves !== []) {
    echo 'هشدار: این برگ‌ها در دیتابیس فعال نیستند و نادیده گرفته می‌شوند: '
        . implode('، ', $missingLeaves) . "\n";
}
echo "\n";

// ── انتخاب آگهی‌های هدف ──────────────────────────────────────────────────────
$where  = ["l.status <> 'deleted'"];
$params = [];
if ($idsFilter !== []) {
    $ph = implode(',', array_fill(0, count($idsFilter), '?'));
    $where[] = "l.id IN ($ph)";
    $params  = $idsFilter;
}
$sql = 'SELECT l.id, l.title, l.description, l.category_id, l.subcategory_id,
               c.slug AS cat_slug, sc.slug AS sub_slug
          FROM listings l
          LEFT JOIN categories c  ON c.id  = l.category_id
          LEFT JOIN categories sc ON sc.id = l.subcategory_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY l.id DESC
         LIMIT ' . (int) $limit;
$rows = $pdo->prepare($sql);
$rows->execute($params);
$rows = $rows->fetchAll();

$upd = $pdo->prepare('UPDATE listings SET category_id = ?, subcategory_id = ? WHERE id = ?');

$planned = 0;
$applied = 0;
$skipped = 0;
$noInfer = 0;
$badRows = [0, []];

echo 'بررسی ' . count($rows) . " آگهی...\n\n";

foreach ($rows as $row) {
    $id = (int) $row['id'];

    // برگ فعلی آگهی: اول subcategory_id، در نبودش category_id
    $currentLeaf = '';
    $subId = (int) ($row['subcategory_id'] ?? 0);
    if ($subId > 0 && isset($byId[$subId]) && $byId[$subId]['parent_id'] !== 0) {
        $currentLeaf = (string) $byId[$subId]['slug'];
    } else {
        $catId = (int) ($row['category_id'] ?? 0);
        $currentLeaf = (string) ($row['cat_slug'] ?? '');
        if ($currentLeaf === '' && isset($byId[$catId])) {
            $currentLeaf = (string) $byId[$catId]['slug'];
        }
    }

    $detail = swaapin_listing_infer_category_detail($row);
    $inferred = $detail['slug'];

    if ($inferred === null) {
        $noInfer++;
        continue;
    }
    if ($inferred === $currentLeaf) {
        $skipped++;
        continue;
    }
    if (!isset($leafId[$inferred])) {
        $badRows[0]++;
        $badRows[1][] = "آگهی {$id}: برگ استنتاج‌شده «{$inferred}» در دیتابیس فعال نیست.";
        continue;
    }

    $leafDbId = $leafId[$inferred];
    $rootDbId = (int) ($byId[$leafDbId]['parent_id'] ?? 0);
    $title    = mb_substr((string) ($row['title'] ?? ''), 0, 48);
    $matched  = implode('، ', $detail['matched']);

    echo sprintf(
        "[%s] #%d «%s» → %s (امتیاز %d | کلیدواژه: %s)\n",
        $apply ? 'MOVE' : 'PLAN',
        $id,
        $title,
        $inferred,
        (int) $detail['score'],
        $matched
    );

    $planned++;
    if ($apply) {
        $upd->execute([$rootDbId, $leafDbId, $id]);
        $applied++;
    }
}

echo "\n";
echo $apply
    ? "منتقل‌شده: {$applied} | بدون‌تغییر: {$skipped} | بدون‌استنتاج: {$noInfer}\n"
    : "پیشنهاد انتقال: {$planned} | بدون‌تغییر: {$skipped} | بدون‌استنتاج: {$noInfer}\n";

if ($badRows[0] > 0) {
    echo "\nموارد ردشده ({$badRows[0]}):\n";
    foreach ($badRows[1] as $b) {
        echo "  - {$b}\n";
    }
}

if (!$apply) {
    echo "\nاین فقط پیش‌نمایش است؛ برای اعمال واقعی «--apply» را اضافه کنید.\n";
    echo "برای بررسی یک آگهی مشخص: php tools/listings-category-fix.php --ids=1328\n";
}
