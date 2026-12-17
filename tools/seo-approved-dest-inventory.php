<?php
/**
 * Read-only, independent inventory for the four approved /iran/{category} 301 destinations.
 * Deliberately avoids config.php, sitemap helpers, rendered page counts and robots metadata.
 * Output: slug<TAB>distinct real listing count. Errors fail closed without credentials.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(2);
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

try {
    $host = getenv('SWAPIN_DB_HOST');
    $name = getenv('SWAPIN_DB_NAME');
    $user = getenv('SWAPIN_DB_USER');
    $pass = getenv('SWAPIN_DB_PASS');
    if (!$host || !$name || !$user || $pass === false) {
        throw new RuntimeException('database configuration unavailable');
    }
    $pdo = new PDO(
        'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4',
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
         PDO::ATTR_EMULATE_PREPARES => false]
    );
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();

    $categories = $pdo->query('SELECT id,parent_id,slug FROM categories WHERE is_active = 1')->fetchAll();
    $bySlug = [];
    $children = [];
    foreach ($categories as $row) {
        $id = (int)$row['id'];
        $bySlug[(string)$row['slug']] = $id;
        $children[(int)$row['parent_id']][] = $id;
    }
    $column = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'listings' AND COLUMN_NAME = ?"
    );
    $column->execute([$name, 'source']);
    $hasSource = (int)$column->fetchColumn() > 0;
    $column->execute([$name, 'subcategory_id']);
    $hasLeaf = (int)$column->fetchColumn() > 0;
    if (!$hasLeaf) {
        throw new RuntimeException('effective category column unavailable');
    }

    // Independent SQL mirrors the real-listing contract: active, approved,
    // nonsell, nonseed and distinct owner/category/normalized title.
    $normalTitle = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(l.title),"
        . " ' ', ''), CHAR(226,128,140), ''), CHAR(226,128,141), ''),"
        . " 'ي', 'ی'), 'ك', 'ک'), 'ـ', ''))";
    $dedupe = "CONCAT(COALESCE(l.user_id,0),'|',l.category_id,'|',{$normalTitle})";
    $leaf = 'COALESCE(NULLIF(l.subcategory_id,0),l.category_id)';
    $real = "l.status='active' AND l.review_status='approved' AND l.listing_mode!='sell'";
    if ($hasSource) {
        $real .= " AND (l.source IS NULL OR l.source NOT IN ('import','seed'))";
    }
    foreach (['building-materials', 'shoes', 'jewellery', 'bicycles'] as $slug) {
        if (!isset($bySlug[$slug])) {
            throw new RuntimeException('approved destination category unavailable');
        }
        $scope = [$bySlug[$slug]];
        for ($i = 0; $i < count($scope) && $i < 2000; $i++) {
            foreach ($children[$scope[$i]] ?? [] as $child) {
                if (!in_array($child, $scope, true)) {
                    $scope[] = $child;
                }
            }
        }
        if ($i >= 2000) {
            throw new RuntimeException('category tree exceeds safety limit');
        }
        $placeholders = implode(',', array_fill(0, count($scope), '?'));
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT {$dedupe}) FROM listings l JOIN categories c ON c.id=l.category_id WHERE {$real} AND {$leaf} IN ({$placeholders})");
        $stmt->execute($scope);
        echo $slug . "\t" . (int)$stmt->fetchColumn() . "\n";
    }
    $pdo->rollBack();
} catch (Throwable $e) {
    // Do not surface DSNs, SQL parameter values, or credentials in logs.
    fwrite(STDERR, "SEO inventory guard could not read independent database inventory.\n");
    exit(1);
}
