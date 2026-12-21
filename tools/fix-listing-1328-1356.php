<?php
/**
 * سواپین — اصلاح دو آگهی گزارش‌شده (dry-run پیش‌فرض)
 *
 *   ۱) آگهی ۱۳۲۸ («شیرآلات و تجهیزات بهداشتی ساختمانی، نو»)
 *      دستهٔ اشتباه: خانه / خودرو / موتورسیکلت / شیرآلات ساختمانی
 *      دستهٔ درست: بر پایهٔ درخت مشترک (includes/i18n.php — swaapin_category_tree):
 *        ریشه  = tools-equipment  («مصالح، ابزار و تجهیزات»)
 *        برگ   = building-materials («مصالح ساختمانی»)
 *      برگ از «slug» در جدول categories پیدا می‌شود (نه id هاردکد) تا روی هر دیتابیس درست کار کند.
 *
 *   ۲) قیمت آگهی ۱۳۵۶ → ۲۳٬۰۰۰٬۰۰۰٬۰۰۰ تومان (۲۳ میلیارد)
 *      ستونی که به‌روزرسانی می‌شود همان ستونِ نمایش‌داده‌شده است (قاعدهٔ نمایش در
 *      includes/category_fields.php): اگر listing_mode='sell' و sell_price>0 → sell_price،
 *      وگرنه estimated_value. عدد جعلی ساخته نمی‌شود؛ فقط همین مقدار اعلام‌شده نوشته می‌شود.
 *
 * پیش‌فرض «dry-run» است و چیزی تغییر نمی‌کند. برای اعمال واقعی «--apply».
 *
 * گزینه‌ها:
 *   --apply                 اعمال واقعی تغییرات (بدون آن فقط پیش‌نمایش).
 *   --price=23000000000     مقدار قیمت آگهی ۱۳۵۶ (پیش‌فرض ۲۳٬۰۰۰٬۰۰۰٬۰۰۰ تومان).
 *   --leaf=building-materials  برگ هدف آگهی ۱۳۲۸ (پیش‌فرض همان).
 *   --root=tools-equipment  ریشهٔ هدف آگهی ۱۳۲۸ (پیش‌فرض همان).
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/fix-listing-1328-1356.php          # پیش‌نمایش
 *   php tools/fix-listing-1328-1356.php --apply  # اعمال واقعی
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$args       = array_slice($argv, 1);
$apply      = in_array('--apply', $args, true);
$price      = 23000000000;
$leafSlug   = 'building-materials';
$rootSlug   = 'tools-equipment';
const CATEGORY_LISTING_ID = 1328;
const PRICE_LISTING_ID    = 1356;

foreach ($args as $a) {
    if (str_starts_with($a, '--price=')) {
        $price = (int) preg_replace('/\D/', '', substr($a, 8));
    } elseif (str_starts_with($a, '--leaf=')) {
        $leafSlug = trim(substr($a, 7));
    } elseif (str_starts_with($a, '--root=')) {
        $rootSlug = trim(substr($a, 7));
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

$fmt = static fn($n): string => number_format((float) $n, 0, '.', ',');

echo $apply
    ? "حالت اعمال (--apply)\n"
    : "حالت آزمایشی (dry-run) — برای اعمال «--apply» بزنید\n";
echo 'زمان: ' . date('Y-m-d H:i') . " | DB: {$dbName}\n\n";

// ── یافتن شناسهٔ ریشه و برگ از slug ──────────────────────────────────────────
$catStmt = $pdo->prepare('SELECT id, name, parent_id, is_active FROM categories WHERE slug = ? LIMIT 1');

$catStmt->execute([$rootSlug]);
$rootRow = $catStmt->fetch();
$catStmt->execute([$leafSlug]);
$leafRow = $catStmt->fetch();

if (!$rootRow || !$leafRow) {
    $missingSlugs = [];
    if (!$rootRow) { $missingSlugs[] = $rootSlug; }
    if (!$leafRow) { $missingSlugs[] = $leafSlug; }
    fwrite(STDERR, 'دسته(های) یافت‌نشده در جدول categories: ' . implode('، ', $missingSlugs) . "\n");
    exit(1);
}

$rootId = (int) $rootRow['id'];
$leafId = (int) $leafRow['id'];

echo "── [۱] دستهٔ آگهی " . CATEGORY_LISTING_ID . " ─────────────────────────────\n";
echo "  ریشه: «{$rootRow['name']}» (slug={$rootSlug}, id={$rootId})\n";
echo "  برگ : «{$leafRow['name']}» (slug={$leafSlug}, id={$leafId})\n";

$listingStmt = $pdo->prepare(
    'SELECT id, title, category_id, subcategory_id, listing_mode, sell_price, estimated_value
       FROM listings WHERE id = ?'
);
$listingStmt->execute([CATEGORY_LISTING_ID]);
$catListing = $listingStmt->fetch();

if (!$catListing) {
    fwrite(STDERR, 'آگهی ' . CATEGORY_LISTING_ID . " یافت نشد.\n");
    exit(1);
}

$catTitle = mb_substr((string) ($catListing['title'] ?? ''), 0, 48);
echo "  عنوان: «{$catTitle}»\n";
echo '  دستهٔ فعلی: category_id=' . (int) $catListing['category_id']
    . ' | subcategory_id=' . (int) $catListing['subcategory_id'] . "\n";
echo "  دستهٔ جدید: category_id={$rootId} | subcategory_id={$leafId}\n";

$catNeeded = ((int) $catListing['category_id'] !== $rootId) || ((int) $catListing['subcategory_id'] !== $leafId);
echo '  وضعیت: ' . ($catNeeded ? "نیازمند اصلاح\n" : "از قبل درست است\n") . "\n";

echo "── [۲] قیمت آگهی " . PRICE_LISTING_ID . " ────────────────────────────────\n";

$listingStmt->execute([PRICE_LISTING_ID]);
$priceListing = $listingStmt->fetch();

if (!$priceListing) {
    fwrite(STDERR, 'آگهی ' . PRICE_LISTING_ID . " یافت نشد.\n");
    exit(1);
}

$priceTitle = mb_substr((string) ($priceListing['title'] ?? ''), 0, 48);
$mode       = (string) ($priceListing['listing_mode'] ?? 'swap');
$targetCol  = ($mode === 'sell' && (float) $priceListing['sell_price'] > 0) ? 'sell_price' : 'estimated_value';

echo "  عنوان: «{$priceTitle}» | mode={$mode}\n";
echo '  قبل: sell_price=' . $fmt($priceListing['sell_price'])
    . ' | estimated_value=' . $fmt($priceListing['estimated_value']) . "\n";
echo '  ستونِ نمایش‌داده‌شده: ' . $targetCol . "\n";
echo '  بعد: ' . $targetCol . '=' . $fmt($price) . "\n";

$priceNeeded = (float) $priceListing[$targetCol] !== (float) $price;
echo '  وضعیت: ' . ($priceNeeded ? "نیازمند اصلاح\n" : "از قبل همین مقدار است\n") . "\n";

if (!$apply) {
    echo str_repeat('=', 78) . "\n";
    echo "DRY-RUN: هیچ تغییری اعمال نشد. برای اعمال:\n";
    echo "  php tools/fix-listing-1328-1356.php --apply\n";
    echo str_repeat('=', 78) . "\n";
    exit(0);
}

// ── اعمال ────────────────────────────────────────────────────────────────────
echo "── [۳] اعمال تغییرات ──────────────────────────────────────────────────────\n";
$applied = 0;
try {
    $pdo->beginTransaction();

    if ($catNeeded) {
        $pdo->prepare('UPDATE listings SET category_id = ?, subcategory_id = ? WHERE id = ?')
            ->execute([$rootId, $leafId, CATEGORY_LISTING_ID]);
        $applied++;
        echo '  دستهٔ آگهی ' . CATEGORY_LISTING_ID
            . " اصلاح شد: ({$rootId}, {$leafId})\n";
    }

    if ($priceNeeded) {
        $pdo->prepare("UPDATE listings SET {$targetCol} = ? WHERE id = ?")
            ->execute([$price, PRICE_LISTING_ID]);
        $applied++;
        echo '  قیمت آگهی ' . PRICE_LISTING_ID . ' اصلاح شد: '
            . $targetCol . ' = ' . $fmt($price) . "\n";
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "خطا در اعمال تغییرات (همه‌چیز برگردانده شد): " . $e->getMessage() . "\n");
    exit(1);
}

// بازخوانی برای تأیید
$listingStmt->execute([CATEGORY_LISTING_ID]);
$catAfter = $listingStmt->fetch();
$listingStmt->execute([PRICE_LISTING_ID]);
$priceAfter = $listingStmt->fetch();

echo "\n── تأیید ─────────────────────────────────────────────────────────────────\n";
if ($catAfter) {
    echo '  آگهی ' . CATEGORY_LISTING_ID . ': category_id=' . (int) $catAfter['category_id']
        . ' | subcategory_id=' . (int) $catAfter['subcategory_id']
        . ((int) $catAfter['category_id'] === $rootId && (int) $catAfter['subcategory_id'] === $leafId ? " ✓\n" : " ✗\n");
}
if ($priceAfter) {
    echo '  آگهی ' . PRICE_LISTING_ID . ': ' . $targetCol . '=' . $fmt($priceAfter[$targetCol])
        . ((float) $priceAfter[$targetCol] === (float) $price ? " ✓\n" : " ✗\n");
}

echo "\nاعمال‌شده: {$applied} تغییر.\n";
echo "برای پاک‌شدن کش صفحات، منتظر انقضای کش بمان یا کش را یک‌بار پاک کن.\n";
