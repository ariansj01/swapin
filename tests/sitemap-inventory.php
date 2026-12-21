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
