<?php
/**
 * سواپین — درون‌ریزی برند/مدل/تیپ از فایل «category.json» به جدول catalog_nodes.
 *
 * چرا لازم است؟ انتخابگر برند/مدلِ مرحله ۳ فرم ثبت آگهی از جدول catalog_nodes
 * می‌خواند (api/catalog.php → swaapin_catalog_brands). دسته ی «دیجیتال» هیچ‌وقت
 * داده‌ای در این جدول نداشت، پس فقط برندهای خودساخته از آگهی‌ها را نشان می‌داد
 * (یک برند و بدون مدل). این ابزار همان برند/مدل‌هایی را که در category.json
 * تکمیل کرده‌ای، در دیتابیس می‌نویسد.
 *
 * نگاشت گره‌ها:
 *   {"<key>": {"category_id": N, "category_slug": "slug", "brands": [
 *      {id, name, slug, is_active, models: [ {id, name, slug, is_active, trims: [ {id,name,slug,is_active} ]} ]}
 *   ]}}
 *   • id عددی  → همان گره به‌روزرسانی می‌شود.
 *   • id = null → گره جدید درج می‌شود (یا اگر با همان اسلاگ وجود داشت، به‌روزرسانی).
 *   • دسته با «category_slug» در جدول categories پیدا می‌شود؛ اگر نبود از «category_id».
 *
 * پاک‌سازی: برندهایی که در فایل JSON نیستند و هیچ مدلی هم ندارند (برندهای
 * خودساختهٔ ناشی از آگهی‌ها) غیرفعال می‌شوند تا فهرست تمیز بماند. این کار
 * برگشت‌پذیر است (is_active = 0) و به آگهی‌های موجود آسیبی نمی‌زند (نام برند
 * داخل خود آگهی ذخیره شده است).
 *
 * پیش‌فرض «dry-run» است و در پایان همه‌چیز برگردانده می‌شود. برای اعمال واقعی «--apply».
 *
 * گزینه‌ها:
 *   --apply            اعمال واقعی (بدون آن فقط پیش‌نمایش).
 *   --only=electronics فقط همین دسته(ها) را درون‌ریزی کن (با کاما: --only=car,mobile-phones).
 *   --file=path        مسیر فایل JSON (پیش‌فرض: category.json در ریشهٔ پروژه).
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/catalog-import.php                       # پیش‌نمایش همه
 *   php tools/catalog-import.php --only=electronics    # پیش‌نمایش فقط دیجیتال
 *   php tools/catalog-import.php --apply               # اعمال واقعی همه
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$only  = null;
$file  = dirname(__DIR__) . '/category.json';
foreach ($args as $a) {
    if (str_starts_with($a, '--only=')) {
        $only = array_filter(array_map('trim', explode(',', substr($a, 7))));
    } elseif (str_starts_with($a, '--file=')) {
        $file = trim(substr($a, 7));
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

$line = static fn(string $ch = '─', int $n = 78): string => str_repeat($ch, $n);

echo $line('=') . "\n";
echo 'سواپین — درون‌ریزی کاتالوگ برند/مدل (' . ($apply ? 'APPLY — تغییر می‌دهد' : 'DRY-RUN — فقط پیش‌نمایش') . ")\n";
echo 'زمان: ' . date('Y-m-d H:i') . " | DB: {$dbName} | فایل: {$file}\n";
echo $line('=') . "\n\n";

if (!is_file($file)) {
    fwrite(STDERR, "فایل پیدا نشد: {$file}\n");
    exit(1);
}
$data = json_decode((string) file_get_contents($file), true);
if (!is_array($data)) {
    fwrite(STDERR, "JSON نامعتبر است: {$file}\n");
    exit(1);
}

// جدول باید موجود باشد (اگر نبود، اول catalog-seed یا خودِ اپ آن را می‌سازد)
if (!$pdo->query('SHOW TABLES LIKE "catalog_nodes"')->fetchColumn()) {
    fwrite(STDERR, "جدول catalog_nodes وجود ندارد. اول یک‌بار سایت را باز کن یا «php tools/catalog-seed.php --apply» را اجرا کن.\n");
    exit(1);
}

// نگاشت اسلاگ دسته ⇒ شناسه
$catBySlug = [];
foreach ($pdo->query('SELECT id, slug FROM categories') as $c) {
    $catBySlug[(string) $c['slug']] = (int) $c['id'];
}

$findBySlug = $pdo->prepare('SELECT id FROM catalog_nodes WHERE category_id = ? AND parent_id = ? AND slug = ? LIMIT 1');
$findById   = $pdo->prepare('SELECT id FROM catalog_nodes WHERE id = ? LIMIT 1');
$upd = $pdo->prepare('UPDATE catalog_nodes SET category_id = ?, parent_id = ?, level = ?, name = ?, slug = ?, sort_order = ?, is_active = ? WHERE id = ?');
$ins = $pdo->prepare('INSERT INTO catalog_nodes (category_id, parent_id, level, name, slug, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)');
$deact = $pdo->prepare('UPDATE catalog_nodes SET is_active = 0 WHERE id = ?');
$strayBrands = $pdo->prepare(
    "SELECT n.id, n.name, n.slug FROM catalog_nodes n
     WHERE n.category_id = ? AND n.parent_id = 0 AND n.level = 'brand' AND n.is_active = 1
       AND NOT EXISTS (SELECT 1 FROM catalog_nodes c WHERE c.parent_id = n.id)"
);

$stats = ['brand' => ['ins' => 0, 'upd' => 0, 'deact' => 0], 'model' => ['ins' => 0, 'upd' => 0], 'trim' => ['ins' => 0, 'upd' => 0]];

/** درج یا به‌روزرسانی یک گره و برگرداندن شناسهٔ آن. */
$upsert = function (int $catId, int $parentId, string $level, array $node, int $order) use ($pdo, $findBySlug, $findById, $upd, $ins, &$stats): int {
    $id    = (int) ($node['id'] ?? 0);
    $name  = trim((string) ($node['name'] ?? ''));
    $slug  = trim((string) ($node['slug'] ?? ''));
    $activ = array_key_exists('is_active', $node) ? (int) $node['is_active'] : 1;
    if ($name === '' || $slug === '') {
        return 0;
    }

    $existing = 0;
    if ($id > 0) {
        $findById->execute([$id]);
        $existing = (int) $findById->fetchColumn();
    }
    if ($existing === 0) {
        $findBySlug->execute([$catId, $parentId, $slug]);
        $existing = (int) $findBySlug->fetchColumn();
    }

    if ($existing > 0) {
        $upd->execute([$catId, $parentId, $level, $name, $slug, $order, $activ, $existing]);
        $stats[$level]['upd']++;
        return $existing;
    }

    $ins->execute([$catId, $parentId, $level, $name, $slug, $order, $activ]);
    $stats[$level]['ins']++;
    return (int) $pdo->lastInsertId();
};

try {
    $pdo->beginTransaction(); // در dry-run در پایان rollback می‌شود تا شناسه‌های موقت هم درست کار کنند

    foreach ($data as $key => $group) {
        if (!is_array($group) || !isset($group['brands']) || !is_array($group['brands'])) {
            continue;
        }
        $slug = (string) ($group['category_slug'] ?? $key);
        if ($only !== null && !in_array($slug, $only, true)) {
            continue;
        }
        $catId = $catBySlug[$slug] ?? (int) ($group['category_id'] ?? 0);
        if ($catId <= 0) {
            echo "• «{$slug}»: شناسهٔ دسته پیدا نشد — رد شد.\n";
            continue;
        }

        $brandTotal = 0;
        $jsonBrandSlugs = [];
        foreach ($group['brands'] as $bi => $brand) {
            if (!is_array($brand)) {
                continue;
            }
            $brandId = $upsert($catId, 0, 'brand', $brand, (int) $bi);
            if ($brandId === 0) {
                continue;
            }
            $brandTotal++;
            $bslug = trim((string) ($brand['slug'] ?? ''));
            if ($bslug !== '') {
                $jsonBrandSlugs[$bslug] = true;
            }
            foreach (($brand['models'] ?? []) as $mi => $model) {
                if (!is_array($model)) {
                    continue;
                }
                $modelId = $upsert($catId, $brandId, 'model', $model, (int) $mi);
                if ($modelId === 0) {
                    continue;
                }
                foreach (($model['trims'] ?? []) as $ti => $trim) {
                    if (is_array($trim)) {
                        $upsert($catId, $modelId, 'trim', $trim, (int) $ti);
                    }
                }
            }
        }
        echo "• «{$slug}» (category_id={$catId}): {$brandTotal} برند پردازش شد.\n";

        // پاک‌سازی برندهای خودساخته (خارج از JSON و بدون مدل)
        if ($jsonBrandSlugs !== []) {
            $strayBrands->execute([$catId]);
            foreach ($strayBrands->fetchAll() as $stray) {
                if (isset($jsonBrandSlugs[(string) $stray['slug']])) {
                    continue;
                }
                $deact->execute([(int) $stray['id']]);
                $stats['brand']['deact']++;
                echo "   ↳ غیرفعال شد: «{$stray['name']}» (id={$stray['id']}) — برند خودساخته و بدون مدل.\n";
            }
        }
    }

    echo "\n" . $line('─') . "\n";
    foreach (['brand' => 'برند', 'model' => 'مدل', 'trim' => 'تیپ'] as $lvl => $fa) {
        echo "  {$fa}: درج={$stats[$lvl]['ins']} | به‌روزرسانی={$stats[$lvl]['upd']}";
        if ($lvl === 'brand') {
            echo " | غیرفعال‌شده={$stats[$lvl]['deact']}";
        }
        echo "\n";
    }
    echo $line('─') . "\n";

    if ($apply) {
        $pdo->commit();
        echo "APPLY: تغییرات ثبت شد.\n";
    } else {
        $pdo->rollBack();
        echo "DRY-RUN: هیچ تغییری ثبت نشد (همه برگردانده شد).\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "خطا (همه برگردانده شد): " . $e->getMessage() . "\n");
    exit(1);
}

echo $line('=') . "\n";
if (!$apply) {
    echo "برای اعمال واقعی:\n";
    echo "  php tools/catalog-import.php --apply\n";
} else {
    echo "حالا در فرم ثبت آگهی، برند/مدل دستهٔ «دیجیتال» به‌درستی نمایش داده می‌شود.\n";
}
