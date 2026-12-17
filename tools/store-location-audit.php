<?php
/**
 * سواپین — Match Maker «شهر فروشگاه در برابر آدرس/توضیحات» (خواندنی، بدون تغییر)
 *
 * مشکل: «شهر» فروشگاه از ستون کنترل‌شدهٔ users.city (یا store_city) می‌آید و در
 * کپشن هدر و عنوان مرورگر نمایش داده می‌شود، اما «آدرس» متن آزادِ users.store_address
 * است. این دو منبع مستقل می‌توانند ناسازگار شوند (مثلاً شهر=زنجان ولی آدرس=اصفهان).
 *
 * این ابزار فقط تشخیص می‌دهد و هیچ داده‌ای را تغییر نمی‌دهد: با قاعدهٔ جنرالِ
 * includes/locations.php (swaapin_store_location_conflict) مکان‌های ذکرشده در آدرس و
 * توضیحات را با شهر اعلام‌شده مقایسه می‌کند و موارد ناسازگار را گزارش می‌دهد.
 *
 * گزینه‌ها:
 *   --id=50          فقط همین شناسهٔ کاربر.
 *   --slug=ava-music فقط همین اسلاگ فروشگاه.
 *   --limit=2000     حداکثر تعداد فروشگاه بررسی‌شده (پیش‌فرض ۲۰۰۰).
 *   --all            همهٔ فروشگاه‌ها (حتی بدون ناسازگاری) را نمایش بده.
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/store-location-audit.php
 *   php tools/store-location-audit.php --id=50
 *   php tools/store-location-audit.php --all
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');
require_once __DIR__ . '/../includes/store_orders.php'; // iran_provinces / iran_cities_by_province
require_once __DIR__ . '/../includes/locations.php';    // قاعدهٔ تطبیق مکان

$args    = array_slice($argv, 1);
$showAll = in_array('--all', $args, true);

$idFilter   = 0;
$slugFilter = '';
$limit      = 2000;
foreach ($args as $a) {
    if (str_starts_with($a, '--id=')) {
        $idFilter = (int) substr($a, 5);
    } elseif (str_starts_with($a, '--slug=')) {
        $slugFilter = trim(substr($a, 7));
    } elseif (str_starts_with($a, '--limit=')) {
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

// ستون‌های موجود در جدول users (ممکن است همه‌جا یکسان نباشند)
$cols = [];
foreach ($pdo->query('SHOW COLUMNS FROM users') as $c) {
    $cols[(string) $c['Field']] = true;
}
$hasStoreCity = isset($cols['store_city']);
$hasStoreDesc = isset($cols['store_description']);
$hasSellerType = isset($cols['seller_type']);
$hasStoreName  = isset($cols['store_name']);
$hasStoreSlug  = isset($cols['store_slug']);

$select = ['id', 'name', 'city', 'store_address'];
if ($hasStoreName) { $select[] = 'store_name'; }
if ($hasStoreSlug) { $select[] = 'store_slug'; }
if ($hasStoreCity) { $select[] = 'store_city'; }
if ($hasStoreDesc) { $select[] = 'store_description'; }

$where  = [];
$params = [];
if ($hasSellerType) {
    $where[] = "(seller_type = 'store' OR " . ($hasStoreName ? "(store_name IS NOT NULL AND store_name <> '')" : '0') . ')';
} elseif ($hasStoreName) {
    $where[] = "(store_name IS NOT NULL AND store_name <> '')";
} else {
    $where[] = '1 = 1';
}
if ($idFilter > 0) {
    $where[]  = 'id = ?';
    $params[] = $idFilter;
}
if ($slugFilter !== '' && $hasStoreSlug) {
    $where[]  = 'store_slug = ?';
    $params[] = $slugFilter;
}

$sql = 'SELECT ' . implode(', ', $select) . ' FROM users WHERE ' . implode(' AND ', $where)
    . ' ORDER BY id ASC LIMIT ' . (int) $limit;
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

echo "Match Maker «شهر ↔ آدرس/توضیحات فروشگاه» — حالت خواندنی (بدون تغییر)\n";
echo 'بررسی ' . count($rows) . " فروشگاه...\n\n";

$conflictCount = 0;
$unguessedCount = 0;

foreach ($rows as $row) {
    $id    = (int) $row['id'];
    $storeName = trim((string) ($row['store_name'] ?? '')) ?: trim((string) ($row['name'] ?? ''));
    $slug  = (string) ($row['store_slug'] ?? '');

    $cityRaw    = trim((string) ($row['city'] ?? ''));
    $storeCity  = $hasStoreCity ? trim((string) ($row['store_city'] ?? '')) : '';
    $declaredRaw = $storeCity !== '' ? $storeCity : $cityRaw;

    $address = trim((string) ($row['store_address'] ?? ''));
    $desc    = $hasStoreDesc ? trim((string) ($row['store_description'] ?? '')) : '';

    $addrRes = swaapin_store_location_conflict($declaredRaw, $address);
    $descRes = swaapin_store_location_conflict($declaredRaw, $desc);

    $hasConflict = !$addrRes['ok'] || !$descRes['ok'];
    $judged      = $addrRes['judged'] || $descRes['judged'];

    // ناسازگاری داخلیِ خودِ ستون‌ها (شهر شهر فروشگاه ≠ شهر پروفایل)
    $cityMismatch = ($hasStoreCity && $storeCity !== '' && $cityRaw !== ''
        && swaapin_location_match_normalize($storeCity) !== swaapin_location_match_normalize($cityRaw));

    if (!$hasConflict && !$showAll && !$cityMismatch) {
        continue;
    }

    if ($hasConflict) {
        $conflictCount++;
    } elseif (!$judged) {
        $unguessedCount++;
    }

    $label = $storeName . ($slug !== '' ? " ({$slug})" : '');
    echo "[#{$id}] «{$label}»\n";
    echo '    شهر اعلام‌شده (کپشن/عنوان): ' . ($declaredRaw !== '' ? $declaredRaw : '—')
        . ' | city=' . ($cityRaw !== '' ? $cityRaw : '—')
        . ($hasStoreCity ? ' | store_city=' . ($storeCity !== '' ? $storeCity : '—') : '') . "\n";

    if ($cityMismatch) {
        echo "    ⚠ ناسازگاری داخلی: store_city («{$storeCity}») با city («{$cityRaw}») یکی نیست.\n";
    }

    if ($address !== '') {
        echo '    آدرس: ' . mb_substr($address, 0, 70) . (mb_strlen($address) > 70 ? '…' : '') . "\n";
    }

    if (!$judged) {
        echo "    ! قضاوت ممکن نیست (شهر اعلام‌شده شناخته‌نشده/خالی است).\n";
    }

    if (!$addrRes['ok']) {
        echo '    ✗ آدرس با شهر نمی‌خواند → مکان‌های متناقض: ' . implode('، ', array_map(
            static fn(array $m): string => $m['name'] . ' (' . $m['province'] . ')',
            $addrRes['conflicts']
        )) . "\n";
    } elseif ($judged && $address !== '') {
        echo "    ✓ آدرس با شهر می‌خواند.\n";
    }

    if ($desc !== '' && !$descRes['ok']) {
        echo '    ✗ توضیحات با شهر نمی‌خواند → مکان‌های متناقض: ' . implode('، ', array_map(
            static fn(array $m): string => $m['name'] . ' (' . $m['province'] . ')',
            $descRes['conflicts']
        )) . "\n";
    }

    echo "\n";
}

echo "──\n";
echo "فروشگاه‌های دارای ناسازگاری: {$conflictCount}\n";
echo "مورد غیرقابل‌قضاوت (شهر ناشناخته): {$unguessedCount}\n";
echo "برای دیدن همه (حتی سازگار): php tools/store-location-audit.php --all\n";
