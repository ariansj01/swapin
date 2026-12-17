<?php
/**
 * seo-inventory-acceptance-test.php — تست پذیرش «موجودی واقعی» صفحات لیستی.
 *
 * این ابزار معیارهای پذیرش سند اصلاح موجودی را روی کد واقعی می‌سنجد:
 *   A) صفحه با ۱ آگهی واقعی + ۵ آگهی تکمیلیِ سطح بالاتر (fallback) → موجودی واقعی ۱.
 *   B) آگهی seed و غیرفعال صفر شمرده شوند؛ نسخهٔ تکراری تأییدشدهٔ یک فروشنده برای
 *      «همان کالا» یک‌بار؛ دو آگهی متفاوت یک فروشنده جدا شمرده شوند.
 *   C) آستانهٔ ایندکس از تنظیمات (site_settings) خوانده شود و روی تصمیم ایندکس اثر بگذارد.
 *   D) معافیت «مقصد تأییدشدهٔ» دسته‌های قدیمی مستقل از آستانه بماند.
 *
 * اصل ایمنی: ردیف‌های آزمون با شهر یکتا و نشانگر یکتا درج و در پایان (حتی در خطا)
 * پاک می‌شوند. مقدار تنظیم آستانه پیش از آزمون اسنپ‌شات و در پایان بازگردانی می‌شود.
 * هیچ تغییری روی دادهٔ واقعی باقی نمی‌ماند.
 *
 * اجرا:
 *   php tools/seo-inventory-acceptance-test.php
 *
 * کد خروج: ۰ = همهٔ آزمون‌ها گذشت، ۱ = شکست، ۲ = آرگومان نامعتبر، ۳ = پیش‌نیاز نبود (skip).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/sitemap_lib.php';

// ─────────────────────────── چارچوب تست سبک ────────────────────────────────
$GLOBALS['__acc'] = ['passed' => 0, 'failed' => 0, 'skipped' => 0];

function acc_case(string $id, string $title): void
{
    echo PHP_EOL . "── [{$id}] {$title}" . PHP_EOL;
}

function acc_assert(string $label, bool $cond, string $detail = ''): void
{
    if ($cond) {
        $GLOBALS['__acc']['passed']++;
        echo "   [PASS] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
    } else {
        $GLOBALS['__acc']['failed']++;
        echo "   [FAIL] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
    }
}

function acc_skip(string $label, string $detail = ''): void
{
    $GLOBALS['__acc']['skipped']++;
    echo "   [SKIP] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
}

// ────────────────────────── پیش‌نیازها (DB و رکوردهای پایه) ──────────────────
acc_assert('شمارش sitemap ساختار city را می‌خواند',
    swaapin_sitemap_sum_counts(['city' => ['test-city' => [10 => 2]]], ['test-city'], [10]) === 2);
try {
    DB::pdo();
} catch (Throwable $e) {
    echo 'SKIP: اتصال به پایگاه‌داده برقرار نشد — ' . $e->getMessage() . PHP_EOL;
    exit(3);
}

if (!function_exists('swaapin_listing_scope_count') || !function_exists('seo_list_path_indexable')) {
    echo 'SKIP: توابع موجودی/ایندکس سئو در دسترس نیستند.' . PHP_EOL;
    exit(3);
}

$catRow = DB::fetch('SELECT id FROM categories WHERE is_active = 1 ORDER BY id LIMIT 1')
       ?? DB::fetch('SELECT id FROM categories ORDER BY id LIMIT 1');
$userRows = DB::fetchAll('SELECT id FROM users ORDER BY id LIMIT 2');

if (!$catRow || !$userRows) {
    echo 'SKIP: برای درج ردیف آزمون به حداقل یک دستهٔ فعال و یک کاربر نیاز است.' . PHP_EOL;
    exit(3);
}

$catId     = (int) $catRow['id'];
$user1     = (int) $userRows[0]['id'];
$user2     = isset($userRows[1]) ? (int) $userRows[1]['id'] : $user1;
$hasSource = function_exists('swaapin_listings_has_source') && swaapin_listings_has_source();

$stamp = date('YmdHis');
$pid   = getmypid();

// شهر یکتای هر سناریو تا دامنهٔ شمارش یکدیگر را آلوده نکنند.
$cityA  = "acc-a-{$stamp}-{$pid}";
$cityFb = "acc-fb-{$stamp}-{$pid}";
$cityB  = "acc-b-{$stamp}-{$pid}";

$GLOBALS['__acc_ids'] = [];

/**
 * درج یک ردیف آزمون در listings؛ شناسهٔ درج‌شده برای پاک‌سازی نهایی نگه داشته می‌شود.
 */
function acc_insert(array $over, int $catId, bool $hasSource): int
{
    $data = array_merge([
        'user_id'        => 0,
        'category_id'    => $catId,
        'title'          => 'acc',
        'description'    => 'acceptance-test',
        'want_in_return' => '',
        'status'         => 'active',
        'review_status'  => 'approved',
        'listing_mode'   => 'swap',
        'city'           => '',
        'created_at'     => date('Y-m-d H:i:s'),
    ], $over);
    if ($hasSource && !array_key_exists('source', $data)) {
        $data['source'] = 'user';
    }
    $id = DB::insert('listings', $data);
    if ($id > 0) {
        $GLOBALS['__acc_ids'][] = $id;
    }
    return $id;
}

/** موجودی واقعی یک شهر آزمون (بدون فیلتر دسته). */
function acc_scope_count(string $city): int
{
    return swaapin_listing_scope_count(['level' => 'city', 'name' => $city], 0);
}

$origThreshold = swaapin_setting_get('seo_min_listings_for_index', '__none__');
$syntheticIndexPath = '/acc-index-history-' . $stamp . '-' . $pid;

echo str_repeat('=', 78) . PHP_EOL;
echo 'تست پذیرش موجودی واقعی صفحات لیستی' . PHP_EOL;
echo 'دستهٔ آزمون: ' . $catId . '   |   کاربران: ' . $user1 . ($user2 !== $user1 ? ', ' . $user2 : '') . PHP_EOL;
echo 'ستون source: ' . ($hasSource ? 'موجود' : 'ناموجود') . PHP_EOL;
echo str_repeat('=', 78) . PHP_EOL;

try {
    // ── A) آگهی تکمیلی سطح بالاتر (fallback) در شمارش موجودی نمی‌آید ───────────
    acc_case('A', 'صفحه با ۱ آگهی واقعی + ۵ آگهی تکمیلی سطح بالاتر → موجودی واقعی ۱');
    acc_insert(['city' => $cityA, 'title' => 'acc-a-real-1', 'user_id' => $user1], $catId, $hasSource);
    for ($i = 1; $i <= 5; $i++) {
        acc_insert(['city' => $cityFb, 'title' => "acc-fb-{$i}", 'user_id' => $user1], $catId, $hasSource);
    }
    $nA = acc_scope_count($cityA);
    acc_assert('موجودی واقعی صفحه = ۱ (آگهی تکمیلیِ شهر دیگر شمرده نشد)', $nA === 1, "count={$nA}");
    $nFb = acc_scope_count($cityFb);
    acc_assert('موجودی شهر منبع تکمیلی = ۵ (مستقل از صفحهٔ هدف)', $nFb === 5, "count={$nFb}");

    // ── B) seed/غیرفعال/تأییدنشده و قاعدهٔ تکرار (افزایشی) ─────────────────────
    acc_case('B', 'آگهی seed و غیرفعال صفر، نسخهٔ تکراری یک‌بار، دو کالای متفاوت جدا');

    acc_insert(['city' => $cityB, 'title' => 'acc-b-alef', 'user_id' => $user1], $catId, $hasSource);
    $nB = acc_scope_count($cityB);
    acc_assert('۱ آگهی واقعی → ۱', $nB === 1, "count={$nB}");

    if ($hasSource) {
        acc_insert(['city' => $cityB, 'title' => 'acc-b-be', 'user_id' => $user1, 'source' => 'import'], $catId, $hasSource);
        $nB = acc_scope_count($cityB);
        acc_assert('آگهی seed (source=import) شمرده نشد', $nB === 1, "count={$nB}");
    } else {
        acc_skip('آگهی seed', 'ستون source موجود نیست');
    }

    acc_insert(['city' => $cityB, 'title' => 'acc-b-je', 'user_id' => $user1, 'status' => 'deleted'], $catId, $hasSource);
    $nB = acc_scope_count($cityB);
    acc_assert('آگهی غیرفعال (deleted) شمرده نشد', $nB === 1, "count={$nB}");

    acc_insert(['city' => $cityB, 'title' => 'acc-b-de', 'user_id' => $user1, 'review_status' => 'pending'], $catId, $hasSource);
    $nB = acc_scope_count($cityB);
    acc_assert('آگهی تأییدنشده (pending) شمرده نشد', $nB === 1, "count={$nB}");

    // نسخهٔ تکراری تأییدشدهٔ یک فروشنده برای همان کالا (فروشنده+دسته+عنوان نرمال‌شده).
    acc_insert(['city' => $cityB, 'title' => 'acc-b-he', 'user_id' => $user2], $catId, $hasSource);
    acc_insert(['city' => $cityB, 'title' => 'acc-b-he', 'user_id' => $user2], $catId, $hasSource);
    $nB = acc_scope_count($cityB);
    acc_assert('نسخهٔ تکراری یک فروشنده یک‌بار شمرده شد', $nB === 2, "count={$nB}");

    // دو آگهی متفاوتِ همان فروشنده باید جدا شمرده شوند.
    acc_insert(['city' => $cityB, 'title' => 'acc-b-vav', 'user_id' => $user2], $catId, $hasSource);
    $nB = acc_scope_count($cityB);
    acc_assert('دو آگهی متفاوت یک فروشنده جدا شمرده شدند', $nB === 3, "count={$nB}");

    // ── C) آستانه از تنظیمات خوانده می‌شود و بر تصمیم ایندکس اثر می‌گذارد ───────
    acc_case('C', 'تغییر آستانهٔ ایندکس از تنظیمات (site_settings)');
    $pTest = '/acc-threshold-' . $stamp . '-' . $pid;

    $defMin = swaapin_min_listings_for_index();
    acc_assert('آستانهٔ پیش‌فرض عدد معتبر است', $defMin >= 1, "min={$defMin}");

    swaapin_setting_set('seo_min_listings_for_index', '3');
    $min3 = swaapin_min_listings_for_index();
    acc_assert('آستانه از تنظیمات خوانده شد (۳)', $min3 === 3, "min={$min3}");
    acc_assert('با آستانهٔ ۳: count=3 ایندکس‌پذیر است', seo_list_path_indexable($pTest, 3) === true);
    acc_assert('با آستانهٔ ۳: count=2 غیرایندکس‌پذیر است', seo_list_path_indexable($pTest, 2) === false);

    swaapin_setting_set('seo_min_listings_for_index', '10');
    $min10 = swaapin_min_listings_for_index();
    acc_assert('تغییر مجدد آستانه به ۱۰ اعمال شد', $min10 === 10, "min={$min10}");
    acc_assert('با آستانهٔ ۱۰: count=5 غیرایندکس‌پذیر است', seo_list_path_indexable($pTest, 5) === false);
    acc_assert('با آستانهٔ ۱۰: count=10 ایندکس‌پذیر است', seo_list_path_indexable($pTest, 10) === true);

    // ── D) معافیت مقصدهای تأییدشدهٔ دسته‌های قدیمی (مستقل از آستانه) ───────────
    acc_case('D', 'معافیت مقصد تأییدشدهٔ دسته‌های قدیمی مستقل از آستانه');
    // آستانه هم‌اکنون ۱۰ است تا استقلال معافیت از آستانه اثبات شود.
    acc_assert('/iran به‌عنوان مقصد مکان شناسایی می‌شود', seo_is_legacy_destination_path('/iran') === true);

    $slugs = function_exists('swaapin_legacy_destination_slugs') ? swaapin_legacy_destination_slugs() : [];
    if ($slugs === []) {
        acc_skip('اسلاگ دستهٔ قدیمی', 'فهرست مقصدهای نقشهٔ ۳۰۱ خالی است');
    } else {
        $slug = (string) $slugs[0];
        $lp   = '/iran/' . rawurlencode($slug);
        acc_assert('اسلاگ مقصد قدیمی شناسایی شد: ' . $slug, swaapin_is_legacy_destination_slug($slug) === true);
        acc_assert('مسیر مقصد قدیمی شناسایی شد', seo_is_legacy_destination_path($lp) === true);
        acc_assert('مقصد قدیمی بدون آگهی از سایت‌مپ حذف می‌شود', seo_list_path_indexable($lp, 0) === false);
        acc_assert(
            'معافیت: count=1 با آستانهٔ ۱۰ ایندکس‌پذیر است',
            seo_list_path_indexable($lp, 1) === true,
            'min=' . swaapin_min_listings_for_index()
        );
        $np = '/iran/acc-nonlegacy-' . $stamp . '-' . $pid;
        acc_assert(
            'مسیر غیرقدیمی: count=1 با آستانهٔ ۱۰ غیرایندکس‌پذیر است',
            seo_list_path_indexable($np, 1) === false
        );
    }

    // ── E) سیاست صفر/آستانه/تاریخچه بدون دست‌زدن به مسیرهای واقعی ────────────
    acc_case('E', 'موجودی صفر، ۱ تا ۵، ۶+ و سابقهٔ ایندکس مصنوعی');
    acc_assert('صفحهٔ تازه با صفر noindex است', seo_list_page_indexable($syntheticIndexPath, 0, 6) === false);
    acc_assert('صفحهٔ تازه با یک آگهی زیر آستانه است', seo_list_page_indexable($syntheticIndexPath, 1, 6) === false);
    acc_assert('صفحهٔ تازه با پنج آگهی زیر آستانه است', seo_list_page_indexable($syntheticIndexPath, 5, 6) === false);
    acc_assert('صفحهٔ تازه با شش آگهی واجدشرط است', seo_list_page_indexable($syntheticIndexPath, 6, 6) === true);
    acc_assert('سابقهٔ ایندکس مصنوعی ثبت شد', seo_page_indexed_at($syntheticIndexPath) !== null);
    acc_assert('سابقهٔ ایندکس، صفحهٔ خالی را به‌زور index نمی‌کند',
        seo_list_page_indexable($syntheticIndexPath, 0, 6) === false);
    acc_assert('سابقهٔ ایندکس، صفحهٔ مثبت زیر آستانه را حفظ می‌کند',
        seo_list_page_indexable($syntheticIndexPath, 1, 6) === true);

    // ── F) ضدتکرار استان و شمارندهٔ مکان/محله ───────────────────────────────
    acc_case('F', 'جغرافیای تکراری و شمارش دامنهٔ محله');
    swaapin_setting_set('seo_min_listings_for_index', '6');
    acc_assert('آستانهٔ سناریوی جغرافیا شش است', swaapin_min_listings_for_index() === 6);
    acc_assert('تمرکز تمام آگهی‌ها در یک شهر: استان تکراری', seo_province_duplicate_blocked([6]) === true);
    acc_assert('کمتر از شش آگهی بیرون شهر اول: استان تکراری', seo_province_duplicate_blocked([10, 5]) === true);
    acc_assert('شش آگهی بیرون شهر اول: استان یکتا', seo_province_duplicate_blocked([10, 6]) === false);
    $syntheticCounts = [
        'city' => ['test-city' => [10 => 4, 11 => 2]],
        'neighborhood' => ['test-city' => ['test-hood' => [10 => 1, 11 => 1]]],
    ];
    acc_assert('شهر و دسته شامل شش آگهی است',
        swaapin_sitemap_location_category_count($syntheticCounts, ['level' => 'city'], ['test-city'], [10, 11]) === 6);
    acc_assert('محله به آگهی‌های شهر دیگر توسعه نمی‌یابد',
        swaapin_sitemap_location_category_count($syntheticCounts,
            ['level' => 'neighborhood', 'name' => 'test-hood'], ['test-city'], [10, 11]) === 2);
} catch (Throwable $e) {
    acc_assert('اجرای آزمون بدون خطای غیرمنتظره', false, get_class($e) . ': ' . $e->getMessage());
} finally {
    // ── پاک‌سازی ردیف‌های آزمون ───────────────────────────────────────────────
    $ids = $GLOBALS['__acc_ids'] ?? [];
    if ($ids !== []) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try {
            DB::query("DELETE FROM listings WHERE id IN ({$ph})", $ids);
        } catch (Throwable $e) {
            fwrite(STDERR, 'هشدار: پاک‌سازی ردیف‌های آزمون ناکام ماند — ' . $e->getMessage() . PHP_EOL);
        }
    }
    // ── بازگردانی تنظیم آستانه ────────────────────────────────────────────────
    try {
        if (seo_index_status_table_exists()) {
            DB::query('DELETE FROM listing_index_status WHERE path = ?', [$syntheticIndexPath]);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'هشدار: پاک‌سازی سابقهٔ مصنوعی ایندکس ناکام ماند — ' . $e->getMessage() . PHP_EOL);
    }
    try {
        if ($origThreshold === '__none__') {
            DB::query('DELETE FROM site_settings WHERE k = ?', ['seo_min_listings_for_index']);
        } else {
            swaapin_setting_set('seo_min_listings_for_index', (string) $origThreshold);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'هشدار: بازگردانی تنظیم آستانه ناکام ماند — ' . $e->getMessage() . PHP_EOL);
    }
}

// ── خلاصه ───────────────────────────────────────────────────────────────────
$s = $GLOBALS['__acc'];
echo PHP_EOL . str_repeat('=', 78) . PHP_EOL;
echo 'نتیجه: ' . $s['passed'] . ' موفق، ' . $s['failed'] . ' ناموفق، ' . $s['skipped'] . ' ردشده' . PHP_EOL;
echo 'ردیف‌های آزمون پاک شد: ' . count($GLOBALS['__acc_ids'] ?? []) . PHP_EOL;

if ($s['failed'] > 0) {
    exit(1);
}
exit(0);
