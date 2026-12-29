<?php
/**
 * Migration: تغییر نام نمایشی کاربرانِ فروشنده.
 *
 * نامی که روی آگهی‌ها/صفحهٔ آگهی نمایش داده می‌شود از `users.name` خوانده می‌شود
 * (آگهی‌های ثبت‌شده توسط ادمین با user_id خودِ ادمین ذخیره می‌شوند).
 *
 * Dry-run (پیش‌فرض):
 *   php tools/rename-seller-names.php
 *
 * اعمال تغییرات:
 *   php tools/rename-seller-names.php --apply
 */

require __DIR__ . '/../includes/config.php';

$apply = in_array('--apply', $argv, true);

// نقشهٔ «نام قدیمی → نام جدید» (مقایسه پس از trim و lowercase)
$renameMap = [
    'یکتا ثانی'    => 'نیلوفر محمدی پور',
    'آرین سیدی'    => 'کیان رضایی',
    'arian seyedi' => 'کیان رضایی',
    'arian sayadi' => 'کیان رضایی',
];

$norm = static function (string $s): string {
    return mb_strtolower(trim($s), 'UTF-8');
};

// کلید نرمال‌شده برای جستجو
$lookup = [];
foreach ($renameMap as $old => $new) {
    $lookup[$norm($old)] = $new;
}
$oldNames = array_keys($lookup);

$placeholders = implode(', ', array_fill(0, count($oldNames), '?'));
$rows = DB::fetchAll(
    "SELECT u.id, u.name,
            (SELECT COUNT(*) FROM listings l WHERE l.user_id = u.id) AS listings_count
       FROM users u
      WHERE LOWER(TRIM(u.name)) IN ($placeholders)",
    $oldNames
);

echo "=== Dry-run: تطبیق نام فروشنده‌ها ===\n\n";

if (empty($rows)) {
    echo "هیچ کاربری با نام‌های هدف پیدا نشد.\n";
    exit(0);
}

$changes = [];
foreach ($rows as $r) {
    $id  = (int) $r['id'];
    $old = (string) $r['name'];
    $new = $lookup[$norm($old)] ?? null;
    if ($new === null || $new === $old) {
        continue;
    }
    $changes[] = [
        'id'       => $id,
        'old'      => $old,
        'new'      => $new,
        'listings' => (int) $r['listings_count'],
    ];
}

foreach ($changes as $c) {
    printf("کاربر #%d | «%s» → «%s» | %d آگهی\n", $c['id'], $c['old'], $c['new'], $c['listings']);
}

echo "\nمجموع کاربران قابل تغییر: " . count($changes) . "\n";

if (!$apply) {
    echo "\n(حالت Dry-run — برای اعمال: php tools/rename-seller-names.php --apply)\n";
    exit(0);
}

$done = 0;
foreach ($changes as $c) {
    DB::update('users', ['name' => $c['new']], 'id = ?', [$c['id']]);
    $done++;
}

echo "\n✅ اعمال شد: {$done} کاربر تغییر نام یافت.\n";
