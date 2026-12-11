<?php
/**
 * Migration: بازنشانی اسلاگ شهرها بر اساس نقشهٔ دستی تصحیح‌شده.
 *
 * اجرای Dry-run (پیش‌فرض):
 *   php tools/fix-city-slugs.php
 *
 * اعمال تغییرات:
 *   php tools/fix-city-slugs.php --apply
 */

require __DIR__ . '/../includes/config.php';
require __DIR__ . '/../includes/store_orders.php';
require __DIR__ . '/../includes/locations.php';

$apply = in_array('--apply', $argv, true);

if (!swaapin_locations_table_exists()) {
    echo "جدول locations وجود ندارد.\n";
    exit(1);
}

// خواندن همهٔ شهرها از دیتابیس
$rows = DB::fetchAll("SELECT id, name, slug FROM locations WHERE level = 'city'");

$changes = [];
$collisions = [];

// اسلاگ‌های موجود برای جلوگیری از تداخل
$existingSlugs = [];
foreach ($rows as $r) {
    $existingSlugs[(string) $r['slug']] = (int) $r['id'];
}

foreach ($rows as $r) {
    $id    = (int) $r['id'];
    $name  = (string) $r['name'];
    $old   = (string) $r['slug'];
    $new   = swaapin_location_slug($name, 'city');

    if ($new === '' || $new === $old) {
        continue;
    }

    // بررسی تداخل با اسلاگ موجود (نه خودش)
    if (isset($existingSlugs[$new]) && $existingSlugs[$new] !== $id) {
        $collisions[] = ['id' => $id, 'name' => $name, 'old' => $old, 'new' => $new, 'taken_by' => $existingSlugs[$new]];
        continue;
    }

    $changes[] = ['id' => $id, 'name' => $name, 'old' => $old, 'new' => $new];
    // به‌روزرسانی نقشه برای بررسی‌های بعدی
    unset($existingSlugs[$old]);
    $existingSlugs[$new] = $id;
}

echo "=== Dry-run: " . count($changes) . " تغییر و " . count($collisions) . " تداخل ===\n\n";

if (!empty($changes)) {
    echo "--- تغییرات پیشنهادی ---\n";
    foreach ($changes as $c) {
        echo sprintf("  #%-5d %-22s  %-25s → %s\n", $c['id'], $c['name'], $c['old'], $c['new']);
    }
    echo "\n";
}

if (!empty($collisions)) {
    echo "--- تداخل‌ها (نادیده گرفته شدند) ---\n";
    foreach ($collisions as $c) {
        echo sprintf("  #%-5d %-22s  %-25s → %-25s (اشغال توسط #%d)\n",
            $c['id'], $c['name'], $c['old'], $c['new'], $c['taken_by']);
    }
    echo "\n";
}

if (!$apply) {
    echo "برای اعمال تغییرات: php tools/fix-city-slugs.php --apply\n";
    exit(0);
}

// ── اعمال تغییرات ──────────────────────────────────────────────────────
$updated = 0;
$swapUpdated = 0;

foreach ($changes as $c) {
    try {
        DB::query('UPDATE locations SET slug = ? WHERE id = ?', [$c['new'], $c['id']]);
        $updated++;

        // به‌روزرسانی swap_landings که از location_slug قدیمی استفاده می‌کنند
        $stmt = DB::query(
            'UPDATE swap_landings SET location_slug = ? WHERE location_slug = ?',
            [$c['new'], $c['old']]
        );
        $swapUpdated += $stmt->rowCount();
    } catch (Throwable $e) {
        echo sprintf("خطا در #%d (%s): %s\n", $c['id'], $c['name'], $e->getMessage());
    }
}

echo "\n=== اعمال شد ===\n";
echo "  locations:        $updated ردیف آپدیت شد\n";
echo "  swap_landings:    $swapUpdated ردیف آپدیت شد\n";
