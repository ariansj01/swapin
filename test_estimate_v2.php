<?php
/**
 * تست اعتبارسنجی موتور تخمین چنددسته‌ای (مرحله ۸).
 * بخش A بدون DB است.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/estimate/config.php';
require_once __DIR__ . '/includes/estimate/core/features.php';
require_once __DIR__ . '/includes/estimate/public.php';
require_once __DIR__ . '/includes/estimate/core/pricing.php';

$failed = 0;
$passed = 0;

function assert_true(string $name, bool $ok, string $detail = ''): void
{
    global $failed, $passed;
    if ($ok) {
        $passed++;
        echo "  OK  $name\n";
        return;
    }
    $failed++;
    echo "  FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

echo "A) Config + Feature Engine (no DB)\n";

$cats = ['digital', 'vehicle', 'real_estate', 'personal_items', 'construction', 'services', 'recruitment', 'entertainment'];
foreach ($cats as $cat) {
    $w = estimate_features_get_weights($cat);
    $sum = array_sum($w);
    assert_true("weights sum ~1.0 ($cat)", abs($sum - 1.0) < 0.001, 'sum=' . $sum);
    $g = estimate_features_get_groups($cat);
    assert_true("feature_groups present ($cat)", $g !== []);
}

$compEmpty = estimate_features_evaluate_completeness('vehicle', []);
assert_true('incomplete vehicle has missing mandatory', $compEmpty['missing_mandatory'] !== []);
assert_true('incomplete vehicle completeness < 1', $compEmpty['score'] < 1.0);

$compFull = estimate_features_evaluate_completeness('vehicle', [
    'brand' => 'peugeot', 'model' => '206', 'year' => 1395, 'mileage_km' => 120000, 'condition' => 'used',
]);
assert_true('vehicle mandatory filled', $compFull['missing_mandatory'] === []);

$matchSame = estimate_features_match_score('vehicle', [
    'brand' => 'peugeot', 'model' => '206', 'year' => 1395, 'mileage_km' => 120000,
], [
    'brand' => 'peugeot', 'model' => '206', 'year' => 1395, 'mileage_km' => 120000,
]);
assert_true('identical vehicle match is high', $matchSame['score'] >= 0.99, 'score=' . $matchSame['score']);

$matchOther = estimate_features_match_score('vehicle', [
    'brand' => 'peugeot', 'model' => '206',
], [
    'brand' => 'saipa', 'model' => 'pride',
]);
assert_true('different brand/model match is low', $matchOther['score'] < 0.5, 'score=' . $matchOther['score']);

$unit = estimate_pricing_sample_numeric([
    'price' => 8500000000,
    'features_json' => json_encode(['area' => 85], JSON_UNESCAPED_UNICODE),
], 'area');
assert_true('unit-price reads area from features_json', $unit === 85.0, 'got=' . var_export($unit, true));

$priced = estimate_price_engine_calculate([
    'level_used' => 2,
    'query' => ['subcategory' => 'apartment', 'area' => 80, 'features' => ['area' => 80]],
    'results' => [
        ['raw_id' => '1', 'price' => 8000000000, 'price_flag' => 'ok', 'include_in_stats' => 1, 'item_type' => 'apartment', 'dqs' => 0.8, 'similarity_score' => 90, 'features' => ['area' => 80]],
        ['raw_id' => '2', 'price' => 9000000000, 'price_flag' => 'ok', 'include_in_stats' => 1, 'item_type' => 'apartment', 'dqs' => 0.8, 'similarity_score' => 88, 'features' => ['area' => 90]],
        ['raw_id' => '3', 'price' => 10000000000, 'price_flag' => 'ok', 'include_in_stats' => 1, 'item_type' => 'apartment', 'dqs' => 0.8, 'similarity_score' => 85, 'features' => ['area' => 100]],
        ['raw_id' => '4', 'price' => 7000000000, 'price_flag' => 'ok', 'include_in_stats' => 1, 'item_type' => 'apartment', 'dqs' => 0.7, 'similarity_score' => 80, 'features' => ['area' => 70]],
        ['raw_id' => '5', 'price' => 8500000000, 'price_flag' => 'ok', 'include_in_stats' => 1, 'item_type' => 'apartment', 'dqs' => 0.75, 'similarity_score' => 82, 'features' => ['area' => 85]],
    ],
], ['min_samples' => 3]);
assert_true(
    'unit-price method applied',
    str_contains((string) ($priced['calculation_method'] ?? ''), 'unit_price_logic'),
    (string) ($priced['calculation_method'] ?? '')
);
assert_true('unit-price base is positive', is_int($priced['base_price'] ?? null) && $priced['base_price'] > 0);

$car = estimate_public_extract_rules('پژو ۲۰۶ مدل ۱۳۹۵ کارکرد ۱۹۷ هزار', '', 'used');
assert_true('rules detect car subcategory', ($car['subcategory'] ?? '') === 'car', json_encode($car, JSON_UNESCAPED_UNICODE));
assert_true('rules extract mileage', (int) ($car['features']['mileage_km'] ?? 0) === 197000, json_encode($car['features'] ?? []));

$apt = estimate_public_extract_rules('آپارتمان ۸۵ متر ۲ خوابه تهران', '', 'used');
assert_true('rules detect apartment', ($apt['subcategory'] ?? '') === 'apartment', json_encode($apt, JSON_UNESCAPED_UNICODE));
assert_true('rules extract area', (int) ($apt['features']['area'] ?? 0) === 85, json_encode($apt['features'] ?? []));

$san = estimate_public_sanitize_input([
    'subcategory' => 'car',
    'brand' => 'peugeot',
    'model' => '206',
    'features' => ['year' => 1395, 'mileage_km' => 120000, 'city' => 'تهران'],
]);
assert_true('sanitize promotes year', ($san['year'] ?? null) === 1395, json_encode($san));
assert_true('sanitize keeps city', ($san['city'] ?? '') === 'تهران');

$mobile = estimate_public_sanitize_input([
    'subcategory' => 'mobile',
    'brand' => 'apple',
    'model' => '13',
    'storage_gb' => 128,
    'condition' => 'used',
]);
assert_true('sanitize keeps mobile API shape', ($mobile['subcategory'] ?? '') === 'mobile' && ($mobile['storage_gb'] ?? 0) === 128);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
