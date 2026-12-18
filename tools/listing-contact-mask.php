<?php
/**
 * سواپین — پنهان‌سازی شمارهٔ تماس در «توضیحات» آگهی‌های موجود
 *
 * هر شمارهٔ موبایل/ثابت پیدا‌شده در ستون description با «**» جایگزین می‌شود تا
 * شماره‌ای در متن آگهی نمایان نباشد. منطق تشخیص در includes/config.php
 * (mask_contact_numbers / find_contact_numbers) قرار دارد و همین تابع در
 * مسیر ثبت/ویرایش آگهی هم اعمال می‌شود؛ این ابزار فقط داده‌های قدیمی را پاک‌سازی می‌کند.
 *
 * پیش‌فرض «dry-run» است و چیزی تغییر نمی‌کند. برای اعمال واقعی «--apply».
 *
 * گزینه‌ها:
 *   --apply             اعمال واقعی (بدون آن فقط پیش‌نمایش).
 *   --include-want      پنهان‌سازی در ستون want_in_return را هم انجام بده.
 *   --id=1234           فقط یک آگهی مشخص (قابل تکرار).
 *   --batch=500         اندازهٔ هر دسته در پیمایش (پیش‌فرض ۵۰۰).
 *
 * اجرا روی سرور (از ریشهٔ پروژه):
 *   php tools/listing-contact-mask.php
 *   php tools/listing-contact-mask.php --apply
 *   php tools/listing-contact-mask.php --include-want --apply
 *   php tools/listing-contact-mask.php --id=1334 --apply
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');
require_once __DIR__ . '/../includes/config.php';

$args        = array_slice($argv, 1);
$apply       = in_array('--apply', $args, true);
$includeWant = in_array('--include-want', $args, true);
$onlyIds     = [];
$batch       = 500;

foreach ($args as $a) {
    if (str_starts_with($a, '--id=')) {
        $piece = (int) trim(substr($a, 5));
        if ($piece > 0) {
            $onlyIds[] = $piece;
        }
    } elseif (str_starts_with($a, '--batch=')) {
        $batch = max(50, min(5000, (int) substr($a, 8)));
    }
}
$onlyIds = array_values(array_unique($onlyIds));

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

echo $apply
    ? "حالت اعمال (--apply)\n"
    : "حالت آزمایشی (dry-run) — برای اعمال «--apply» بزنید\n";
if ($includeWant) {
    echo "شامل ستون «در ازای» (want_in_return) هم می‌شود.\n";
}
echo "\n";

$hitCount   = 0;   // آگهی‌هایی که شماره داشتند
$applyCount = 0;   // آگهی‌هایی که به‌روزرسانی شدند
$scanned    = 0;   // کل آگهی‌های بررسی‌شده

$processRow = static function (array $row) use ($apply, $includeWant, $pdo, &$hitCount, &$applyCount): void {
    $id    = (int) $row['id'];
    $title = mb_substr((string) ($row['title'] ?? ''), 0, 48);
    $desc  = (string) ($row['description'] ?? '');
    $want  = (string) ($row['want_in_return'] ?? '');

    $descNumbers = find_contact_numbers($desc);
    $wantNumbers = $includeWant ? find_contact_numbers($want) : [];

    if ($descNumbers === [] && $wantNumbers === []) {
        return;
    }

    $hitCount++;
    $status = (string) ($row['status'] ?? '') . '/' . (string) ($row['review_status'] ?? '');
    echo "[#{$id}] «{$title}» | {$status}\n";
    if ($descNumbers !== []) {
        echo '    توضیحات → ' . implode(' ، ', $descNumbers) . "\n";
    }
    if ($wantNumbers !== []) {
        echo '    در ازای → ' . implode(' ، ', $wantNumbers) . "\n";
    }

    $newDesc = $descNumbers !== [] ? mask_contact_numbers($desc) : $desc;
    $newWant = $wantNumbers !== [] ? mask_contact_numbers($want) : $want;

    echo '    نتیجه: ' . mb_substr(str_replace(["\r", "\n"], ' ', $newDesc), 0, 120) . "\n";

    if ($apply) {
        $fields = [];
        $params = [];
        if ($newDesc !== $desc) {
            $fields[] = 'description = ?';
            $params[] = $newDesc;
        }
        if ($includeWant && $newWant !== $want) {
            $fields[] = 'want_in_return = ?';
            $params[] = $newWant;
        }
        if ($fields !== []) {
            $params[] = $id;
            $pdo->prepare('UPDATE listings SET ' . implode(', ', $fields) . ' WHERE id = ?')
                ->execute($params);
            $applyCount++;
        }
    }
    echo "\n";
};

if ($onlyIds !== []) {
    $in = implode(',', array_fill(0, count($onlyIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT id, title, description, want_in_return, status, review_status
         FROM listings WHERE id IN ({$in})"
    );
    $stmt->execute($onlyIds);
    foreach ($stmt->fetchAll() as $row) {
        $scanned++;
        $processRow($row);
    }
} else {
    $lastId = 0;
    while (true) {
        $stmt = $pdo->prepare(
            'SELECT id, title, description, want_in_return, status, review_status
             FROM listings WHERE id > ? ORDER BY id ASC LIMIT ' . (int) $batch
        );
        $stmt->execute([$lastId]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $scanned++;
            $lastId = (int) $row['id'];
            $processRow($row);
        }
    }
}

echo "────────────────────────────────────────\n";
echo "بررسی‌شده: {$scanned} | دارای شماره: {$hitCount}";
echo $apply ? " | به‌روزرسانی‌شده: {$applyCount}\n" : "\n";

if (!$apply && $hitCount > 0) {
    echo "\nاین فقط پیش‌نمایش است؛ برای اعمال واقعی «--apply» را اضافه کنید.\n";
}
