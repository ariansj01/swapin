<?php
/**
 * سواپین — تشخیص و رفع «آگهی تأییدشده‌ای که روی سایت دیده نمی‌شود» (dry-run پیش‌فرض)
 *
 * قانونِ نمایش عمومی آگهی (includes/listing_validator.php — listing_public_sql):
 *     status = 'active' AND review_status = 'approved'
 * پس آگهی تأییدشده‌ای که status آن 'expired' (یا هر وضعیت غیرِ active) شده باشد،
 * از سایت پنهان می‌ماند. علتِ رایج: انقضای خودکارِ ۶۰روزه در includes/config.php
 * (auto_expire_listings) که پیش‌تر مبنا را created_at می‌گرفت؛ آگهیِ قدیمی بلافاصله
 * بعد از تأییدِ ادمین دوباره منقضی می‌شد.
 *
 * این ابزار ابتدا وضعیت واقعیِ آگهی را گزارش می‌کند و می‌گوید کدام شرط مانعِ نمایش
 * است؛ سپس با «--apply» آگهی را دوباره منتشر می‌کند (status=active، review_status=approved،
 * published_at=NOW، status_changed_at=NULL) — همان کاری که دکمهٔ «تأیید» ادمین انجام می‌دهد.
 *
 * گزینه‌ها:
 *   --id=1413       شناسهٔ آگهی هدف (پیش‌فرض ۱۴۱۳).
 *   --scan          علاوه بر آگهی هدف، همهٔ آگهی‌های «تأییدشدهٔ پنهان» را هم فهرست کن.
 *   --apply         اعمال واقعی (بدون آن فقط پیش‌نمایش).
 *   --clear-cache   کش صفحهٔ سمت سرور را (storage/page_cache) پاک کن.
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/listing-visibility-fix.php               # پیش‌نمایش آگهی ۱۴۱۳
 *   php tools/listing-visibility-fix.php --scan        # + فهرست بقیهٔ موارد پنهان
 *   php tools/listing-visibility-fix.php --apply       # اعمال اصلاح
 *   php tools/listing-visibility-fix.php --clear-cache # پاک‌کردن کش صفحه‌ها
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$args  = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$scan  = in_array('--scan', $args, true);
$id    = 1413;
foreach ($args as $a) {
    if (str_starts_with($a, '--id=')) {
        $id = (int) trim(substr($a, 5));
    }
}

// ── پاک‌کردن کش صفحه (اختیاری؛ پیش از اتصال DB تا مستقل کار کند) ─────────────
if (in_array('--clear-cache', $args, true)) {
    $cacheDir = __DIR__ . '/../storage/page_cache';
    $removed  = 0;
    foreach (['*.html', '*.tmp'] as $pattern) {
        foreach ((array) @glob($cacheDir . '/' . $pattern) as $f) {
            if (@unlink($f)) {
                $removed++;
            }
        }
    }
    echo "کش صفحه پاک شد: {$removed} فایل حذف شد ({$cacheDir}).\n\n";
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
    fwrite(STDERR, 'اتصال به دیتابیس ناموفق بود: ' . $e->getMessage() . "\n");
    exit(1);
}

// ── ستون‌های موجود جدول listings ────────────────────────────────────────────
$cols = [];
foreach ($pdo->query('SHOW COLUMNS FROM listings') as $c) {
    $cols[(string) $c['Field']] = true;
}
$hasStatusChanged = isset($cols['status_changed_at']);
$hasPublished     = isset($cols['published_at']);
$hasMode          = isset($cols['listing_mode']);

$line = static fn(string $ch = '─', int $n = 78): string => str_repeat($ch, $n);

echo $line('=') . "\n";
echo 'سواپین — رفع پنهان‌بودن آگهی (' . ($apply ? 'APPLY — تغییر می‌دهد' : 'DRY-RUN — فقط گزارش') . ")\n";
echo 'زمان: ' . date('Y-m-d H:i') . " | DB: {$dbName} | PHP: " . PHP_VERSION . "\n";
echo $line('=') . "\n\n";

$selectCols = 'id, title, user_id, category_id, status, review_status'
    . ($hasMode ? ', listing_mode' : '')
    . ($hasPublished ? ', published_at' : '')
    . ($hasStatusChanged ? ', status_changed_at' : '')
    . ', created_at';
$sel = $pdo->prepare("SELECT {$selectCols} FROM listings WHERE id = ?");

/** چرا آگهی نمایش داده نمی‌شود؟ خروجی: [blocked:bool, reason:string] */
$diagnose = static function (array $row): array {
    $status = (string) ($row['status'] ?? '');
    $review = (string) ($row['review_status'] ?? '');
    if ($status === 'deleted') {
        return [true, 'وضعیت status=deleted است (آگهی حذف‌شده).'];
    }
    if ($review === 'rejected') {
        return [true, 'وضعیت review_status=rejected است (رد‌شده توسط ادمین).'];
    }
    if ($review !== 'approved') {
        return [true, "review_status={$review} است (هنوز تأیید نشده)."];
    }
    if ($status !== 'active') {
        return [true, "status={$status} است درحالی‌که نمایش عمومی به status=active نیاز دارد (احتمالاً انقضای خودکار ۶۰روزه)."];
    }
    return [false, 'وضعیت برای نمایش عمومی درست است (status=active و review_status=approved).'];
};

$fmtRow = static function (array $row) use ($hasPublished, $hasStatusChanged): string {
    $s = '  id=' . (int) $row['id']
        . ' | status=' . (string) $row['status']
        . ' | review_status=' . (string) $row['review_status'];
    if ($hasPublished) {
        $s .= ' | published_at=' . ($row['published_at'] ?? 'NULL');
    }
    if ($hasStatusChanged) {
        $s .= ' | status_changed_at=' . ($row['status_changed_at'] ?? 'NULL');
    }
    $s .= ' | created_at=' . (string) ($row['created_at'] ?? '');
    return $s . "\n";
};

// ── [۱] آگهی هدف ────────────────────────────────────────────────────────────
echo "[۱] آگهی هدف (id={$id})\n";
$sel->execute([$id]);
$target = $sel->fetch();
if (!$target) {
    fwrite(STDERR, "  آگهی {$id} یافت نشد.\n");
    exit(1);
}

$title = mb_substr((string) ($target['title'] ?? ''), 0, 50);
echo "  عنوان: «{$title}»\n";
echo $fmtRow($target);

[$blocked, $reason] = $diagnose($target);
echo '  نتیجه: ' . ($blocked ? "پنهان است → {$reason}" : $reason) . "\n";

// وضعیت نوع معامله: آگهی «فروش» از فهرست‌های معاوضهٔ خانه/دسته حذف می‌شود
// (فقط در صفحهٔ خودِ آگهی و لندینگ فروش دیده می‌شود) — علتِ رایجِ «دیده نمی‌شود».
if ($hasMode && !$blocked) {
    $mode = (string) ($target['listing_mode'] ?? '');
    if ($mode === 'sell') {
        echo "  توجه: listing_mode=sell است؛ آگهی فروش در فهرست‌های معاوضه (خانه/دسته) نمایش\n"
            . "        داده نمی‌شود و فقط در صفحهٔ خودِ آگهی دیده می‌شود. اگر باید در فهرست‌ها\n"
            . "        دیده شود، نوع معامله را به «معاوضه» یا «معاوضه یا فروش» تغییر بده.\n";
    } elseif ($mode === '') {
        echo "  توجه: listing_mode خالی/NULL است؛ برای نمایش در فهرست‌های معاوضه باید ست شود.\n";
    }
}

// تعداد تصاویر (اطلاعی؛ نبودِ تصویر مانع نمایش نیست اما بی‌کیفیت است)
try {
    $imgCount = (int) $pdo->query('SELECT COUNT(*) FROM listing_images WHERE listing_id = ' . (int) $id)->fetchColumn();
    echo "  تعداد تصاویر: {$imgCount}\n";
} catch (Throwable $e) {
    // جدول تصاویر در دسترس نیست — نادیده
}
echo "\n";

// ── [۲] پیمایش همهٔ آگهی‌های «تأییدشدهٔ پنهان» ──────────────────────────────
$hidden = [];
if ($scan || !$blocked) {
    $scanSql = "SELECT {$selectCols} FROM listings
                WHERE review_status = 'approved' AND status <> 'active'
                ORDER BY id DESC LIMIT 200";
    $hidden = $pdo->query($scanSql)->fetchAll();
    echo "[۲] آگهی‌های تأییدشده‌ای که وضعیت آن‌ها active نیست: " . count($hidden) . "\n";
    foreach ($hidden as $h) {
        $t = mb_substr((string) ($h['title'] ?? ''), 0, 42);
        echo "  - id=" . (int) $h['id'] . " | status=" . (string) $h['status'] . " | «{$t}»\n";
    }
    if ($hidden === []) {
        echo "  موردی پیدا نشد.\n";
    }
    echo "\n";
}

if (!$blocked) {
    echo $line('=') . "\n";
    echo "آگهی از نظر وضعیت درست است؛ اگر روی سایت دیده نمی‌شود احتمالاً کش صفحه است.\n";
    echo "  راه‌حل: کش سواپین را یک‌بار پاک کن یا منتظر انقضای کش بمان.\n";
    echo $line('=') . "\n";
    if (!$apply) {
        exit(0);
    }
}

if (!$apply) {
    echo $line('=') . "\n";
    echo "DRY-RUN: هیچ تغییری اعمال نشد. برای اعمال:\n";
    echo "  php tools/listing-visibility-fix.php --apply\n";
    echo $line('=') . "\n";
    exit(0);
}

// ── [۳] اعمال ───────────────────────────────────────────────────────────────
echo "[۳] اعمال اصلاح\n";
$setParts = ['status = ?', 'review_status = ?', 'updated_at = NOW()'];
$params   = ['active', 'approved'];
if ($hasPublished) {
    $setParts[] = 'published_at = NOW()';
}
if ($hasStatusChanged) {
    $setParts[] = 'status_changed_at = NULL';
}
$params[] = $id;

$applied = 0;
try {
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE listings SET ' . implode(', ', $setParts) . ' WHERE id = ?')
        ->execute($params);
    $applied++;
    echo "  آگهی {$id} دوباره منتشر شد: status=active، review_status=approved"
        . ($hasPublished ? '، published_at=NOW()' : '')
        . ($hasStatusChanged ? '، status_changed_at=NULL' : '') . "\n";
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "خطا در اعمال تغییر (برگردانده شد): " . $e->getMessage() . "\n");
    exit(1);
}

// ── تأیید ───────────────────────────────────────────────────────────────────
$sel->execute([$id]);
$after = $sel->fetch();
echo "\n" . $line('─') . "\n";
echo "تأیید پس از اصلاح:\n";
echo $fmtRow($after);
[$stillBlocked, $afterReason] = $diagnose($after);
echo '  نتیجه: ' . ($stillBlocked ? "✗ {$afterReason}" : "✓ قابل نمایش است") . "\n";
echo "\nاعمال‌شده: {$applied} تغییر.\n";
echo "برای پاک‌شدن کش صفحات، کش را یک‌بار پاک کن یا منتظر انقضای کش بمان.\n";
echo $line('=') . "\n";
