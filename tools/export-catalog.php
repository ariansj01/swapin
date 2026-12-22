<?php
/**
 * سواپین — برون‌برد کامل برند/مدل/تیپ کاتالوگ و فیلدهای جزئیات دسته‌ها (JSON).
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/export-catalog.php > /tmp/swaapin-catalog-export.json
 *   php tools/export-catalog.php --root=/var/www/swapin-staging > /tmp/staging-catalog.json
 *
 * خروجی JSON شامل:
 *   categories     : همهٔ دسته‌ها (id/slug/name/parent_id/is_active)
 *   catalog        : برندها → مدل‌ها → تیپ‌ها، گروه‌بندی‌شده بر اساس اسلاگ دسته
 *   detail_fields   : فیلدهای جزئیات هر زیردسته (از includes/category_fields.php)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

$root = dirname(__DIR__);
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--root=')) {
        $root = rtrim(substr($a, 7), '/');
    }
}

$loadEnv = $root . '/includes/load_env.php';
if (is_file($loadEnv)) {
    require_once $loadEnv;
    load_env($root . '/.env');
}

$host = getenv('SWAPIN_DB_HOST') ?: 'localhost';
$dbn  = getenv('SWAPIN_DB_NAME') ?: 'kala_b_kala';
$dbu  = getenv('SWAPIN_DB_USER') ?: 'root';
$dbp  = getenv('SWAPIN_DB_PASS');
if ($dbp === false) {
    $dbp = '';
}

try {
    $pdo = new PDO("mysql:host={$host};dbname={$dbn};charset=utf8mb4", $dbu, $dbp, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'اتصال به دیتابیس ناموفق بود: ' . $e->getMessage() . "\n");
    exit(1);
}

$cats = $pdo->query('SELECT id, slug, name, parent_id, is_active FROM categories ORDER BY parent_id, id')->fetchAll();
$slugById = [];
foreach ($cats as $c) {
    $slugById[(int) $c['id']] = (string) $c['slug'];
}

$nodes = [];
try {
    $nodes = $pdo->query('SELECT id, category_id, parent_id, level, name, slug, is_active FROM catalog_nodes ORDER BY category_id, parent_id, name')->fetchAll();
} catch (Throwable $e) {
    fwrite(STDERR, "جدول catalog_nodes خوانده نشد (خالی فرض شد).\n");
}

$brands   = [];
$brandPos = [];
$modelPos = [];

foreach ($nodes as $n) {
    if ((string) $n['level'] !== 'brand') {
        continue;
    }
    $cid = (int) $n['category_id'];
    $key = $slugById[$cid] ?? ('cat-' . $cid);
    $brands[$key] ??= ['category_id' => $cid, 'category_slug' => $key, 'brands' => []];
    $brands[$key]['brands'][] = [
        'id'        => (int) $n['id'],
        'name'      => (string) $n['name'],
        'slug'      => (string) $n['slug'],
        'is_active' => (int) $n['is_active'],
        'models'    => [],
    ];
    $brandPos[(int) $n['id']] = [$key, count($brands[$key]['brands']) - 1];
}

foreach ($nodes as $n) {
    if ((string) $n['level'] !== 'model') {
        continue;
    }
    $pid = (int) $n['parent_id'];
    if (!isset($brandPos[$pid])) {
        continue;
    }
    [$key, $i] = $brandPos[$pid];
    $brands[$key]['brands'][$i]['models'][] = [
        'id'        => (int) $n['id'],
        'name'      => (string) $n['name'],
        'slug'      => (string) $n['slug'],
        'is_active' => (int) $n['is_active'],
        'trims'     => [],
    ];
    $modelPos[(int) $n['id']] = [$key, $i, count($brands[$key]['brands'][$i]['models']) - 1];
}

foreach ($nodes as $n) {
    if ((string) $n['level'] !== 'trim') {
        continue;
    }
    $pid = (int) $n['parent_id'];
    if (!isset($modelPos[$pid])) {
        continue;
    }
    [$key, $i, $j] = $modelPos[$pid];
    $brands[$key]['brands'][$i]['models'][$j]['trims'][] = [
        'id'        => (int) $n['id'],
        'name'      => (string) $n['name'],
        'slug'      => (string) $n['slug'],
        'is_active' => (int) $n['is_active'],
    ];
}

$detail = [];
$cf     = $root . '/includes/category_fields.php';
if (is_file($cf)) {
    require_once $cf;
    if (function_exists('category_detail_schema')) {
        $detail = category_detail_schema();
    }
}

echo json_encode([
    'generated_at'  => date('c'),
    'counts'        => [
        'categories'    => count($cats),
        'catalog_nodes' => count($nodes),
        'brand_groups'  => count($brands),
        'detail_groups' => count($detail),
    ],
    'categories'    => array_map(
        static fn($c) => [
            'id'        => (int) $c['id'],
            'slug'      => (string) $c['slug'],
            'name'      => (string) $c['name'],
            'parent_id' => (int) $c['parent_id'],
            'is_active' => (int) $c['is_active'],
        ],
        $cats
    ),
    'catalog'       => $brands,
    'detail_fields' => $detail,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
