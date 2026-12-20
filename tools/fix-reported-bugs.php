<?php
/**
 * سواپین — رفع ایرادهای گزارش‌شده‌ی آگهی و بردکرامب (dry-run پیش‌فرض)
 *
 * چهار ایراد گزارش‌شده و روش برخورد (همه قاعده‌محور و داده‌محور، بدون هاردکد مقادیر جعلی):
 *   ۱) مکان آگهی ۱۲۴۹ («زمین مسکونی ۸۰۰ متر هشتگرد») که شهرش اشتباه «اصفهان» است:
 *      قاعده — اگر «شهر اعلام‌شده» در عنوان/توضیحات ذکر نشده باشد ولی دقیقاً یک شهرِ
 *      شناخته‌شده در متن آمده باشد، شهر آگهی به همان شهر اصلاح می‌شود. (منبع تطبیق:
 *      includes/locations.php — همان قاعده‌ی مشترک فروشگاه‌ها)
 *   ۲) قیمت آگهی ۱۳۴۸ («آپارتمان مبله…») که مقدار جعلیِ ۱۰۰۰ دارد («قیمت هر شب»):
 *      این ابزار مقداری جعل نمی‌کند؛ فقط هشدار می‌دهد و در صورت تمایل با
 *      «--value-1348=مبلغ» مقدار واقعی را می‌نویسد.
 *   ۳) گروه قیمت (آگهی ۱۳۵۶) با قاعده‌ی کلیِ نمایش در includes/category_fields.php
 *      اصلاح شده است؛ این ابزار فقط برای اطلاع، کلیدهای قیمتیِ تکراری را فهرست می‌کند.
 *   ۴) بردکرامب آگهی ۱۳۲۸ («شیرآلات ساختمانی») که والدِ «مصالح ساختمانی» در دیتابیس
 *      اشتباه است: درخت دسته از «swaapin_category_tree()» بازسازی و والدها اصلاح می‌شوند
 *      (مصالح ساختمانی → مصالح، ابزار و تجهیزات).
 *
 * گزینه‌ها:
 *   --apply             اعمال واقعی تغییرات (بدون آن فقط پیش‌نمایش).
 *   --ids=1249,1348,1356  فقط همین شناسه‌ها را بررسی/اصلاح کن (پیش‌فرض).
 *   --all               همه‌ی آگهی‌ها را با قاعده‌ی مکان بررسی کن (فقط‌خواندنی برای بقیه).
 *   --value-1348=مبلغ   اگر مقدار جدید قیمت آگهی ۱۳۴۸ را می‌دانی، همان را بنویس (تومان).
 *   --set-city=ID:Name  شهر آگهی را دستی و قطعی عوض کن (مثال: --set-city=1356:تهران).
 *
 * اجرا روی سرور (از ریشه‌ی پروژه):
 *   php tools/fix-reported-bugs.php                 # پیش‌نمایش
 *   php tools/fix-reported-bugs.php --apply         # اعمال اصلاح‌های قطعی
 *   php tools/fix-reported-bugs.php --value-1348=5000000 --apply
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.');
}

require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');

$args    = array_slice($argv, 1);
$apply   = in_array('--apply', $args, true);
$scanAll = in_array('--all', $args, true);
$ids     = [1249, 1348, 1356];
$idsSet  = false;
$value1348 = null;
$setCity = []; // id => نام شهر (تنظیم دستی و قطعی)

foreach ($args as $a) {
    if (str_starts_with($a, '--ids=')) {
        $ids = [];
        foreach (explode(',', substr($a, 6)) as $piece) {
            $n = (int) trim($piece);
            if ($n > 0) {
                $ids[] = $n;
            }
        }
        $idsSet = true;
        $ids    = array_values(array_unique($ids));
    } elseif (str_starts_with($a, '--value-1348=')) {
        $value1348 = (float) preg_replace('/[^\d.]/', '', substr($a, 13));
    } elseif (str_starts_with($a, '--set-city=')) {
        $pair = substr($a, 11);
        if (str_contains($pair, ':')) {
            [$cid, $cname] = explode(':', $pair, 2);
            $cid   = (int) trim($cid);
            $cname = trim($cname);
            if ($cid > 0 && $cname !== '') {
                $setCity[$cid] = $cname;
            }
        }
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

// ── شبیه‌سازی کلاس DB تا توابع مشترک (i18n/locations) بدون config.php کار کنند ──
if (!class_exists('DB')) {
    class CliDb
    {
        public static ?PDO $pdo = null;

        public static function query(string $sql, array $params = []): PDOStatement
        {
            $stmt = self::$pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }

        public static function fetch(string $sql, array $params = []): ?array
        {
            $row = self::query($sql, $params)->fetch();
            return $row ?: null;
        }

        public static function fetchAll(string $sql, array $params = []): array
        {
            return self::query($sql, $params)->fetchAll();
        }

        public static function lastId(): int
        {
            return (int)self::$pdo->lastInsertId();
        }
    }
    class_alias(CliDb::class, 'DB');
    CliDb::$pdo = $pdo;
}

if (!function_exists('swapin_debug_log')) {
    function swapin_debug_log($message, $context = null): void {}
}

if (!function_exists('db_has_table')) {
    function db_has_table(string $table): bool
    {
        $t = preg_replace('/[^a-z0-9_]/i', '', $table);
        try {
            $stmt = DB::query(
                'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$t]
            );
            return (int)$stmt->fetchColumn() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

require_once __DIR__ . '/../includes/i18n.php';         // swaapin_ensure_category_tree / category tree
require_once __DIR__ . '/../includes/store_orders.php'; // iran_provinces / iran_cities_by_province
require_once __DIR__ . '/../includes/locations.php';    // swaapin_location_text_mentions و…

// ── کمکی‌ها ─────────────────────────────────────────────────────────────────
function rb_line(string $ch = '─', int $n = 78): string
{
    return str_repeat($ch, $n);
}

function rb_fa_to_en_digits(string $s): string
{
    return str_replace(
        ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
        ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        $s
    );
}

function rb_money(float $n): string
{
    return number_format($n, 0, '.', ',');
}

/**
 * آیا همهٔ رخدادهای «$needle» در متن، در بافت آدرس (خیابان/کوچه/گذر/منطقه…) هستند؟
 * اگر بله، آن نام یک شهرِ واقعی نیست (مثل «فردوس» که در «فردوس عقیل» نام محله است)
 * و نباید به‌عنوان شهر آگهی استفاده شود.
 */
function rb_all_in_address_context(string $normText, string $needle): bool
{
    if ($needle === '' || $normText === '') {
        return false;
    }
    $tokens = ['خیابان', 'کوچه', 'گذر', 'بلوار', 'میدان', 'فلکه', 'جاده', 'بزرگراه', 'منطقه', 'ناحیه', 'محله', 'شهرک', 'کوی', 'مجتمع', 'برج', 'بلوک', 'پلاک', 'نبش', 'تقاطع', 'شرق', 'غرب', 'شمال', 'جنوب'];
    $needleLen = mb_strlen($needle);
    $pos = 0;
    $found = false;
    while (($p = mb_strpos($normText, $needle, $pos)) !== false) {
        $found = true;
        $before = mb_substr($normText, max(0, $p - 16), min(16, $p));
        $after  = mb_substr($normText, $p + $needleLen, 12);
        $ctx = $before . ' ' . $after;
        $isAddr = false;
        foreach ($tokens as $tok) {
            if (mb_strpos($ctx, $tok) !== false) {
                $isAddr = true;
                break;
            }
        }
        if (!$isAddr) {
            return false; // حداقل یک رخداد در بافت غیرِ آدرس → نام قابل اعتماد است
        }
        $pos = $p + $needleLen;
    }
    return $found;
}

echo rb_line('=') . "\n";
echo "سواپین — رفع ایرادهای گزارش‌شده (" . ($apply ? 'APPLY — تغییر می‌دهد' : 'DRY-RUN — فقط گزارش') . ")\n";
echo "زمان: " . date('Y-m-d H:i') . " | DB: {$dbName} | PHP: " . PHP_VERSION . "\n";
echo rb_line('=') . "\n\n";

// ── انتخاب آگهی‌های هدف ─────────────────────────────────────────────────────
if ($scanAll) {
    $rows = $pdo->query('SELECT id FROM listings ORDER BY id')->fetchAll();
    $ids  = array_map(static fn($r) => (int) $r['id'], $rows);
} elseif (!$idsSet) {
    // پیش‌فرض: شناسه‌های گزارش‌شده (فقط همان‌هایی که وجود دارند).
    $ids = [1249, 1348, 1356];
}

if ($ids === []) {
    echo "هیچ آگهی‌ای برای بررسی پیدا نشد.\n";
    exit(0);
}

// ── ۱و۲و۳) بررسی آگهی‌ها ────────────────────────────────────────────────────
$columns = [];
foreach ($pdo->query('SHOW COLUMNS FROM listings') as $c) {
    $columns[(string) $c['Field']] = true;
}
$hasAttrs = isset($columns['listing_attrs']);

$select = $pdo->prepare(
    'SELECT id, title, description, city, listing_mode, sell_price, estimated_value'
    . ($hasAttrs ? ', listing_attrs' : '')
    . ' FROM listings WHERE id = ?'
);
$updateCity  = $pdo->prepare('UPDATE listings SET city = ? WHERE id = ?');
$updateValue = $pdo->prepare('UPDATE listings SET estimated_value = ? WHERE id = ?');

$cityFixes  = [];
$valueFixes = [];
$missingIds = [];

echo "[۱] بررسی مکان (شهر آگهی در برابر متن)\n";
foreach ($ids as $id) {
    $select->execute([$id]);
    $row = $select->fetch();
    if (!$row) {
        $missingIds[] = $id;
        continue;
    }
    $declared = trim((string) ($row['city'] ?? ''));
    $title    = mb_substr((string) ($row['title'] ?? ''), 0, 42);
    $text     = trim((string) ($row['title'] ?? '') . ' ' . (string) ($row['description'] ?? ''));

    // تنظیم دستی و قطعی: --set-city=ID:Name (برای مواردی که قاعده خودکار تشخیص نمی‌دهد)
    if (isset($setCity[$id])) {
        $want = (string) $setCity[$id];
        if ($want !== '' && $want !== $declared) {
            echo "  [#{$id}] «{$title}»\n";
            echo "      تنظیم دستی شهر: «{$declared}» → «{$want}»\n";
            $cityFixes[$id] = ['target' => $want, 'from' => $declared];
        }
        continue;
    }

    $declaredN = function_exists('swaapin_location_match_normalize')
        ? swaapin_location_match_normalize($declared)
        : $declared;

    $mentions = function_exists('swaapin_location_text_mentions')
        ? swaapin_location_text_mentions($text)
        : [];

    $mentionNames = array_column($mentions, 'name');
    $declaredMentioned = $declaredN !== '' && in_array($declaredN, $mentionNames, true);

    $cityMentions = array_values(array_filter(
        $mentions,
        static fn($m) => ($m['level'] ?? '') === 'city'
    ));

    if ($declaredMentioned || count($cityMentions) !== 1) {
        continue; // شهر اعلام‌شده در متن هست یا ابهام وجود دارد → دست نزن
    }

    $target = (string) $cityMentions[0]['name'];
    // نام کانونیکال از جدول locations (اگر موجود باشد)
    $loc = function_exists('swaapin_location_by_name') ? swaapin_location_by_name($target, 'city') : null;
    if ($loc && !empty($loc['name'])) {
        $target = (string) $loc['name'];
    }
    if ($target === '' || $target === $declared) {
        continue;
    }

    // اگر نام شهر تنها در بافت آدرس آمده باشد (خیابان/محله/گذر…)، شهرِ واقعی آگهی نیست.
    // نمونه: «فردوس» در «گذر ۱۲ فردوس شرق عقیل» نام محلهٔ تهران است، نه شهرِ فردوس.
    $needleNorm = function_exists('swaapin_location_match_normalize')
        ? swaapin_location_match_normalize($target)
        : $target;
    $textNorm = function_exists('swaapin_location_match_normalize')
        ? swaapin_location_match_normalize($text)
        : $text;
    if (rb_all_in_address_context($textNorm, $needleNorm)) {
        echo "  [#{$id}] «{$title}»\n";
        echo "      «{$target}» فقط در بافت آدرس آمده (محله/گذر/خیابان) → شهر «{$declared}» درست است و دست‌نخورده می‌ماند.\n";
        continue;
    }

    echo "  [#{$id}] «{$title}»\n";
    echo "      شهر فعلی: «{$declared}» — در متن نیامده؛ تنها شهرِ ذکرشده: «{$target}»\n";
    echo "      → پیشنهاد: city → «{$target}»\n";
    $cityFixes[$id] = ['target' => $target, 'from' => $declared];
}

if ($missingIds !== []) {
    echo "  آگهی‌های یافت‌نشده: " . implode('، ', $missingIds) . "\n";
}
if ($cityFixes === []) {
    echo "  موردی برای اصلاح مکان پیدا نشد.\n";
}
echo "\n";

echo "[۲] بررسی قیمت\n";
$dupKeys = [];
foreach ($ids as $id) {
    $select->execute([$id]);
    $row = $select->fetch();
    if (!$row) {
        continue;
    }
    $title = mb_substr((string) ($row['title'] ?? ''), 0, 42);
    $val   = (float) ($row['estimated_value'] ?? 0);
    $price = (float) ($row['sell_price'] ?? 0);

    // کلیدهای قیمتیِ تکراری در attrs (اطلاعی؛ نمایشش با قاعده‌ی کد اصلاح شده است)
    $dupKeys = [];
    if ($hasAttrs) {
        $attrs = function_exists('listing_attrs_decode')
            ? listing_attrs_decode($row['listing_attrs'] ?? null)
            : (array) json_decode((string) ($row['listing_attrs'] ?? ''), true);
        $primary = $val > 0 ? $val : $price;
        foreach ($attrs as $k => $v) {
            $k = (string) $k;
            $v = (string) $v;
            if (mb_stripos($k, 'قیمت') === false || mb_stripos($v, 'تومان') === false) {
                continue;
            }
            $num = (float) preg_replace('/[^\d]/', '', rb_fa_to_en_digits($v));
            if ($primary > 0 && $num > 0 && abs($num - $primary) / max($primary, 1) < 0.02) {
                $dupKeys[] = $k . ' = ' . $v;
            }
        }
    }

    $isPlaceholder = ($val > 0 && $val < 50000); // مبلغ غیرواقعی برای املاک/کالا
    if (!$isPlaceholder && $dupKeys === []) {
        continue;
    }

    echo "  [#{$id}] «{$title}»\n";
    echo '      sell_price=' . rb_money($price) . ' | estimated_value=' . rb_money($val) . "\n";
    if ($isPlaceholder) {
        echo "      ⚠ مقدار قیمت جعلی/placeholder به‌نظر می‌رسد (< ۵۰٬۰۰۰).\n";
        if ($id === 1348 && $value1348 !== null) {
            echo '      → پیشنهاد: estimated_value → ' . rb_money($value1348) . "\n";
            $valueFixes[1348] = $value1348;
        } elseif ($id === 1348) {
            echo "      → برای نوشتن مقدار واقعی: --value-1348=مبلغ (مقدار جعل نمی‌شود).\n";
        }
    }
    if ($dupKeys !== []) {
        echo "      ردیف(های) قیمت تکراری در attrs (با قاعده‌ی نمایش مخفی شدند):\n";
        foreach ($dupKeys as $d) {
            echo "        - {$d}\n";
        }
    }
}
if ($cityFixes === [] && $valueFixes === [] && $dupKeys === []) {
    // پیام کوتاه وقتی هیچ چیز قیمتی گزارش نشد
    echo "  مورد قیمتی نیازمند اصلاح پیدا نشد.\n";
}
echo "\n";

// ── ۴) درخت دسته (بردکرامب) ────────────────────────────────────────────────
echo "[۳] درخت دسته‌بندی (بردکرامب)\n";
$bmBefore = $pdo->query("SELECT id, parent_id, name FROM categories WHERE slug = 'building-materials' LIMIT 1")->fetch();
$teBefore = $pdo->query("SELECT id, name FROM categories WHERE slug = 'tools-equipment' LIMIT 1")->fetch();
if ($bmBefore && $teBefore) {
    $parentOk = (int) $bmBefore['parent_id'] === (int) $teBefore['id'];
    echo "  building-materials.parent_id = {$bmBefore['parent_id']} | tools-equipment.id = {$teBefore['id']}\n";
    echo '  وضعیت بردکرامب: ' . ($parentOk ? 'درست' : 'اشتباه (باید به tools-equipment وصل شود)') . "\n";
} else {
    echo "  (یکی از دسته‌های building-materials/tools-equipment در دیتابیس نیست)\n";
}
echo "\n";

// ── اعمال ───────────────────────────────────────────────────────────────────
if (!$apply) {
    echo rb_line('=') . "\n";
    echo "DRY-RUN: هیچ تغییری اعمال نشد. برای اعمال:\n";
    echo "  php tools/fix-reported-bugs.php --apply\n";
    echo "  php tools/fix-reported-bugs.php --value-1348=مبلغ --apply\n";
    echo rb_line('=') . "\n";
    exit(0);
}

echo "[۴] اعمال تغییرات\n";
$applied = 0;
try {
    $pdo->beginTransaction();

    foreach ($cityFixes as $id => $f) {
        $updateCity->execute([$f['target'], $id]);
        $applied++;
        echo "  مکان اصلاح شد: [#{$id}] «{$f['from']}» → «{$f['target']}»\n";
    }
    foreach ($valueFixes as $id => $v) {
        $updateValue->execute([$v, $id]);
        $applied++;
        echo "  قیمت اصلاح شد: [#{$id}] estimated_value → " . rb_money($v) . "\n";
    }

    // بازسازی درخت دسته (والدها، نام و فعال‌سازی بر پایه‌ی swaapin_category_tree)
    swaapin_ensure_category_tree();
    echo "  درخت دسته بازسازی شد (والد/نام/فعال‌بودن دسته‌ها اصلاح شد).\n";

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "خطا در اعمال تغییرات (همه‌چیز برگردانده شد): " . $e->getMessage() . "\n");
    exit(1);
}

// بازخوانی برای تأیید بردکرامب
$bmAfter = $pdo->query("SELECT parent_id FROM categories WHERE slug = 'building-materials' LIMIT 1")->fetch();
$teAfter = $pdo->query("SELECT id FROM categories WHERE slug = 'tools-equipment' LIMIT 1")->fetch();
if ($bmAfter && $teAfter) {
    echo '  بردکرامب اکنون: ' . ((int) $bmAfter['parent_id'] === (int) $teAfter['id'] ? 'درست ✓' : 'هنوز اشتباه ✗') . "\n";
}

echo "\nاعمال‌شده: {$applied} تغییر داده.\n";
echo "برای پاک‌شدن کش صفحات، سواپین را یک‌بار وادار به ساخت مجدد کش کن یا منتظر انقضای کش بمان.\n";
echo rb_line('=') . "\n";
