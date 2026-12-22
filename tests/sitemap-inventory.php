<?php
require __DIR__ . '/../includes/sitemap_lib.php';
$counts = ['city' => ['a' => [1 => 2, 2 => 3], 'b' => [2 => 1, 3 => 9]]];
$counts['neighborhood']['block']['a'] = [1 => 1];
if (swaapin_sitemap_sum_counts($counts, ['a'], [1], 'block') !== 1
    || swaapin_sitemap_sum_counts($counts, ['a'], [1], 'absent') !== 0
    || swaapin_sitemap_sum_counts($counts, ['a','b'], [1,2]) !== 6
    || swaapin_sitemap_sum_counts($counts, ['missing'], [1]) !== 0
    || swaapin_sitemap_sum_counts($counts, ['a'], [3]) !== 0) exit(1);
foreach ([[0,true,true,false],[0,true,false,false],[0,false,true,false],
          [1,false,true,true],[1,true,false,true],[5,false,false,false],[6,false,false,true]] as [$n,$old,$dest,$expected]) {
    if (swaapin_sitemap_has_inventory($n,6,$old,$dest) !== $expected) exit(1);
}
echo "PASS inventory and legacy destination rules\n";

// The listing page uses the effective child category, even if the parent is stale.
function swaapin_listing_leaf_id_sql(string $alias): string {
    return "COALESCE(NULLIF($alias.subcategory_id, 0), $alias.category_id)";
}
function swaapin_real_listing_sql(string $alias): string { return "$alias.active=1"; }
function swaapin_real_listing_dedup_key_sql(string $alias): string { return "$alias.id"; }
class DB {
    public static function fetchAll(string $sql): array {
        $leaf = swaapin_listing_leaf_id_sql('l');
        if (!str_contains($sql, "$leaf AS cat") || !str_ends_with(trim($sql), $leaf)) {
            throw new RuntimeException('Inventory and category page use different keys');
        }
        return [['c'=>'a','cat'=>17,'nb'=>'block','n'=>1]];
    }
}
$byLeaf = swaapin_sitemap_city_category_counts();
if (swaapin_sitemap_sum_counts($byLeaf, ['a'], [17]) !== 1
    || swaapin_sitemap_sum_counts($byLeaf, ['a'], [17], 'block') !== 1
    || swaapin_sitemap_sum_counts($byLeaf, ['a'], [8]) !== 0) exit(1);
echo "PASS effective child inventory\n";
