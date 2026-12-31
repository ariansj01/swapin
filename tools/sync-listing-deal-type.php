<?php
/**
 * سواپین — همگام‌سازی ستون «نوع معامله» (deal_type) با منبع حقیقت (listing_mode)
 *
 * چرا لازم است؟
 *   • کد ثبت/ویرایش آگهی (listings/create.php و listings/edit.php) هنگام درج، هم
 *     listing_mode و هم deal_type را می‌نویسد.
 *   • اسکیمای کانونیکال (database/swaapin_complete.sql) فقط listing_mode را دارد و
 *     ستون deal_type در آن تعریف نشده است. اگر سروری با این اسکیما بالا آمده باشد،
 *     درج آگهی با خطای «Unknown column 'deal_type'» شکست می‌خورد و برچسب نوع معامله
 *     روی کارت‌ها ناهماهنگ می‌شود.
 *
 * کاری که این ابزار می‌کند (idempotent — اجرای دوباره بی‌خطر است):
 *   ۱) اگر ستون deal_type نبود، آن را به‌صورت enum('swap','sell','both') می‌سازد.
 *   ۲) هر ردیفی که deal_type آن خالی/NULL است را از listing_mode پر می‌کند.
 *   ۳) هر ردیفی که listing_mode آن خالی/NULL است را از deal_type پر می‌کند.
 *   ۴) مقادیر نامعتبر (خارج از swap/sell/both) را گزارش می‌کند (بدون حدس زدن).
 *
 * پیش‌فرض «dry-run» است و هیچ تغییری نمی‌دهد. برای اعمال واقعی «--apply».
 *
 * اجرا روی سرور (از ریشه‌ی پروژه):
 *   php tools/sync-listing-deal-type.php            # پیش‌نمایش
 *   php tools/sync-listing-deal-type.php --apply    # اعمال
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$apply = in_array('--apply', array_slice($argv, 1), true);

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

function sd_line(string $ch = '─', int $n = 78): string
{
    return str_repeat($ch, $n);
}

function sd_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

echo sd_line('=') . "\n";
echo "سواپین — همگام‌سازی deal_type/listing_mode (" . ($apply ? 'APPLY — تغییر می‌دهد' : 'DRY-RUN — فقط گزارش') . ")\n";
echo "زمان: " . date('Y-m-d H:i') . " | DB: {$dbName} | PHP: " . PHP_VERSION . "\n";
echo sd_line('=') . "\n\n";

$hasMode     = sd_column_exists($pdo, 'listings', 'listing_mode');
$hasDealType = sd_column_exists($pdo, 'listings', 'deal_type');

echo "[۱] وضعیت ستون‌ها\n";
echo '  listing_mode: ' . ($hasMode ? 'موجود' : 'موجود نیست') . "\n";
echo '  deal_type   : ' . ($hasDealType ? 'موجود' : 'موجود نیست') . "\n";

if (!$hasMode) {
    fwrite(STDERR, "\nستون listing_mode (منبع حقیقت) وجود ندارد؛ این ابزار بدون آن قابل اجرا نیست.\n");
    exit(1);
}

if (!$hasDealType) {
    if ($apply) {
        $pdo->exec("ALTER TABLE `listings` ADD COLUMN `deal_type` ENUM('swap','sell','both') NULL DEFAULT NULL AFTER `listing_mode`");
        echo "  → ستون deal_type ساخته شد (enum swap/sell/both).\n";
        $hasDealType = true;
    } else {
        echo "  → باید ساخته شود: ALTER TABLE listings ADD COLUMN deal_type ENUM('swap','sell','both') NULL DEFAULT NULL AFTER listing_mode;\n";
    }
}
echo "\n";

if (!$hasDealType) {
    echo sd_line('=') . "\n";
    echo "DRY-RUN: ابتدا ستون deal_type باید ساخته شود. برای اعمال:\n";
    echo "  php tools/sync-listing-deal-type.php --apply\n";
    echo sd_line('=') . "\n";
    exit(0);
}

// ── آمار و اعتبارسنجی ───────────────────────────────────────────────────────
$total      = (int) $pdo->query('SELECT COUNT(*) FROM listings')->fetchColumn();
$dealEmpty  = (int) $pdo->query("SELECT COUNT(*) FROM listings WHERE deal_type IS NULL OR deal_type = ''")->fetchColumn();
$modeEmpty  = (int) $pdo->query("SELECT COUNT(*) FROM listings WHERE listing_mode IS NULL OR listing_mode = ''")->fetchColumn();
$dealFixed  = (int) $pdo->query("SELECT COUNT(*) FROM listings WHERE (deal_type IS NULL OR deal_type = '') AND listing_mode IN ('swap','sell','both')")->fetchColumn();
$modeFixed  = (int) $pdo->query("SELECT COUNT(*) FROM listings WHERE (listing_mode IS NULL OR listing_mode = '') AND deal_type IN ('swap','sell','both')")->fetchColumn();
$invalid    = (int) $pdo->query("SELECT COUNT(*) FROM listings WHERE deal_type NOT IN ('swap','sell','both') AND deal_type IS NOT NULL AND deal_type != ''")->fetchColumn();

echo "[۲] آمار\n";
echo "  کل آگهی‌ها: {$total}\n";
echo "  deal_type خالی: {$dealEmpty}\n";
echo "  listing_mode خالی: {$modeEmpty}\n";
echo "  قابل پر شدن deal_type از listing_mode: {$dealFixed}\n";
echo "  قابل پر شدن listing_mode از deal_type: {$modeFixed}\n";
echo "  مقادیر نامعتبر deal_type (بدون حدس، دست‌نخورده می‌مانند): {$invalid}\n";
echo "\n";

if (!$apply) {
    echo sd_line('=') . "\n";
    echo "DRY-RUN: هیچ تغییری اعمال نشد. برای اعمال:\n";
    echo "  php tools/sync-listing-deal-type.php --apply\n";
    echo sd_line('=') . "\n";
    exit(0);
}

echo "[۳] اعمال\n";
try {
    $pdo->beginTransaction();

    $n1 = $pdo->exec(
        "UPDATE listings SET deal_type = listing_mode
         WHERE (deal_type IS NULL OR deal_type = '') AND listing_mode IN ('swap','sell','both')"
    );
    echo "  deal_type پر شد از listing_mode: " . (int) $n1 . " ردیف\n";

    $n2 = $pdo->exec(
        "UPDATE listings SET listing_mode = deal_type
         WHERE (listing_mode IS NULL OR listing_mode = '') AND deal_type IN ('swap','sell','both')"
    );
    echo "  listing_mode پر شد از deal_type: " . (int) $n2 . " ردیف\n";

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "خطا در اعمال تغییرات (برگردانده شد): " . $e->getMessage() . "\n");
    exit(1);
}

$dealEmptyAfter = (int) $pdo->query("SELECT COUNT(*) FROM listings WHERE deal_type IS NULL OR deal_type = ''")->fetchColumn();
echo "  deal_type خالی پس از اعمال: {$dealEmptyAfter}\n";
echo "\n" . sd_line('=') . "\n";
echo "پایان. برای پاک‌شدن کش صفحات، کش سواپین را بازسازی کن یا منتظر انقضا بمان.\n";
echo sd_line('=') . "\n";
