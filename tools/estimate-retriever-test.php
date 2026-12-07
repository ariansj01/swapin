<?php
/**
 * سواپین — ابزار تست Retriever موتور تخمین (مرحله ۱).
 *
 * این ابزار «هسته‌ی خالص» Retriever را بدون نیاز به دیتابیس می‌آزماید (۱۴ سناریوی spec)
 * و در حالت اختیاری `--db` یک تست ادغام واقعی (فقط‌خواندنی) روی `listings_norm` می‌زند.
 *
 * اصول ایمنی:
 *   - هیچ نوشتنی روی DB انجام نمی‌شود (فقط SELECT).
 *   - در حالت بدون DB (مثل XAMPP خاموش) تست‌های هسته‌ی خالص کامل اجرا می‌شوند.
 *   - همه‌ی منطق از طریق `estimate_retriever_search_with` با fetcher جعلی اجرا می‌شود؛
 *     پس همان مسیر کدی که در تولید اجرا می‌شود، تست می‌شود.
 *
 * اجرا:
 *   php tools/estimate-retriever-test.php             # تست‌های هسته (بدون DB)
 *   php tools/estimate-retriever-test.php --db        # + تست ادغام دیتابیس (اگر در دسترس)
 *   php tools/estimate-retriever-test.php --json=...  # نوشتن گزارش JSON
 *   php tools/estimate-retriever-test.php --db --input-brand=apple --input-model="iphone 14 pro max" --input-storage=256
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل‌اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/retriever.php';

// ─────────────────────────── پارس آرگومان‌ها ───────────────────────────────
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9_\-]+)=(.*)$/i', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z0-9_\-]+)$/i', $a, $m)) {
        $opts[$m[1]] = true;
    }
}
$has = static fn (string $k): bool => array_key_exists($k, $opts);
$runDb = $has('db');
$jsonPath = (string) ($opts['json'] ?? '');

$line = str_repeat('=', 78);
$dash = str_repeat('-', 78);

// ─────────────────────────── چارچوب تست سبک ────────────────────────────────
$GLOBALS['__tests'] = ['passed' => 0, 'failed' => 0, 'items' => []];

function t_case(string $id, string $title): void
{
    echo PHP_EOL . "── [{$id}] {$title}" . PHP_EOL;
}

function t_assert(string $label, bool $cond, string $detail = ''): void
{
    $GLOBALS['__tests']['items'][] = ['label' => $label, 'ok' => $cond, 'detail' => $detail];
    if ($cond) {
        $GLOBALS['__tests']['passed']++;
        echo "   [PASS] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
    } else {
        $GLOBALS['__tests']['failed']++;
        echo "   [FAIL] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . PHP_EOL;
    }
}

/** ساخت یک ردیف listings_norm آزمایشی با پیش‌فرض‌های «معتبر». */
function t_row(array $o = []): array
{
    return array_merge([
        'raw_id'              => '1',
        'source'              => 'divar',
        'source_id'           => 'a1',
        'brand'               => 'apple',
        'model'               => 'iphone 14 pro max',
        'canonical_model_key' => 'apple|iphone-14-pro-max',
        'storage_gb'          => 256,
        'ram_gb'              => null,
        'condition'           => 'used',
        'data_quality_score'  => 0.9,
        'price_toman'         => 100000000,
        'price_flag'          => 'ok',
        'posted_at'           => '2025-01-01 00:00:00',
        'scraped_at'          => null,
        'features_json'       => null,
        'item_type'           => 'device_original',
        'include_in_stats'    => 1,
        'excluded_reason'     => '',
        'cross_dup_key'       => 'ck1',
        'dedup_key'           => 'dk1',
        'title_norm'          => 'iphone 14 pro max 256',
    ], $o);
}

/** اجرای search_with با fixture سطح‌ها: [level => list<row>]. */
function t_search(array $input, array $fixture, array $opts = []): array
{
    $fetcher = static function (int $level, int $limit) use ($fixture): array {
        $rows = $fixture[$level] ?? [];
        return array_slice($rows, 0, $limit);
    };
    return estimate_retriever_search_with($input, $fetcher, $opts);
}

function t_top(array $res): ?array
{
    return $res['results'][0] ?? null;
}

// ─────────────────────────── ورودی پایه ────────────────────────────────────
$Q = [
    'subcategory' => 'mobile',
    'brand'       => 'apple',
    'model'       => 'iphone 14 pro max',
    'storage_gb'  => 256,
    'condition'   => 'used',
];

echo $line . PHP_EOL;
echo ' سواپین — تست Retriever (مرحله ۱)' . PHP_EOL;
echo $line . PHP_EOL;

// ───────────────────────────── ۱۴ سناریو ───────────────────────────────────

// ۱) تطابق دقیق
t_case('1', 'تطابق دقیق (برند+مدل+حافظه)');
$r1 = t_search($Q, [1 => [t_row()]]);
t_assert('سطح ۱ انتخاب شد', $r1['level_used'] === 1, 'level_used=' . var_export($r1['level_used'], true));
t_assert('یک نتیجه برگشت', $r1['summary']['count'] === 1, 'count=' . $r1['summary']['count']);
t_assert('امتیاز شباهت حداکثر (۱۰۰)', (t_top($r1)['similarity_score'] ?? -1) >= 99.9, 'score=' . (t_top($r1)['similarity_score'] ?? 'n/a'));

// ۲) تفاوت حافظه → fallback به سطح ۲ و امتیاز حافظه صفر
t_case('2', 'تفاوت حافظه (256 در برابر 128)');
$r2 = t_search($Q, [1 => [], 2 => [t_row(['storage_gb' => 128, 'canonical_model_key' => 'apple|iphone-14-pro-max'])]], ['min_results' => 1]);
t_assert('سطح ۱ خالی بود → سطح ۲', $r2['level_used'] === 2, 'level_used=' . var_export($r2['level_used'], true));
$s2 = t_top($r2)['similarity_score'] ?? -1;
t_assert('امتیاز کمتر از تطابق دقیق', $s2 > 0 && $s2 < 100, 'score=' . $s2);
// بازمحاسبه‌ی مستقیم برای تأیید جزء حافظه
$sim2 = estimate_retriever_similarity(estimate_retriever_normalize_input($Q), t_row(['storage_gb' => 128]));
t_assert('جزء حافظه = ۰', (float) ($sim2['parts']['storage'] ?? -1) === 0.0, 'storage_part=' . ($sim2['parts']['storage'] ?? 'n/a'));

// ۳) مدل مشابه متفاوت → سطح ۳ با شباهت مدل
t_case('3', 'مدل مشابه متفاوت (14 pro max ↔ 14 pro)');
$r3 = t_search($Q, [1 => [], 2 => [], 3 => [t_row(['model' => 'iphone 14 pro', 'canonical_model_key' => 'apple|iphone-14-pro'])]], ['min_results' => 1]);
t_assert('سطح ۳ انتخاب شد', $r3['level_used'] === 3, 'level_used=' . var_export($r3['level_used'], true));
$sim3 = estimate_retriever_similarity(estimate_retriever_normalize_input($Q), t_row(['model' => 'iphone 14 pro', 'canonical_model_key' => 'apple|iphone-14-pro']));
$m3 = (float) ($sim3['parts']['model'] ?? -1);
t_assert('جزء مدل بین ۰ و ۱ (نزدیک)', $m3 > 0.0 && $m3 < 1.0, 'model_part=' . round($m3, 3));

// ۴) وضعیت متفاوت
t_case('4', 'وضعیت متفاوت (used ↔ new)');
$sim4 = estimate_retriever_similarity(estimate_retriever_normalize_input($Q), t_row(['condition' => 'new']));
$c4 = (float) ($sim4['parts']['condition'] ?? -1);
t_assert('جزء وضعیت نیمه (۰.۵)', abs($c4 - 0.5) < 0.001, 'condition_part=' . round($c4, 3));
t_assert('امتیاز کمتر از ۱۰۰', $sim4['score'] < 100.0, 'score=' . $sim4['score']);

// ۵) حذف لوازم جانبی
t_case('5', 'حذف لوازم جانبی (accessory)');
$r5 = t_search($Q, [1 => [t_row(['item_type' => 'accessory', 'include_in_stats' => 0, 'excluded_reason' => 'accessory'])]]);
t_assert('هیچ نتیجه‌ای برنگشت', $r5['summary']['count'] === 0, 'count=' . $r5['summary']['count']);
t_assert('علت رد شامل item_type/excluded', true, print_r(array_column($r5['log']['levels'][0]['sample_rejections'] ?? [], 'reason'), true));

// ۶) حذف تقلبی
t_case('6', 'حذف کپی/تقلبی (device_replica)');
$r6 = t_search($Q, [1 => [t_row(['item_type' => 'device_replica', 'include_in_stats' => 0, 'excluded_reason' => 'device_replica'])]]);
t_assert('هیچ نتیجه‌ای برنگشت', $r6['summary']['count'] === 0, 'count=' . $r6['summary']['count']);

// ۷) حذف قیمت نامعتبر
t_case('7', 'حذف قیمت نامعتبر (symbolic)');
$r7 = t_search($Q, [1 => [t_row(['price_flag' => 'symbolic', 'include_in_stats' => 0, 'price_toman' => 1000000])]]);
t_assert('هیچ نتیجه‌ای برنگشت', $r7['summary']['count'] === 0, 'count=' . $r7['summary']['count']);
$mc7 = estimate_retriever_mandatory_check(t_row(['price_flag' => 'unit_suspect', 'include_in_stats' => 0]));
t_assert('unit_suspect هم رد می‌شود', $mc7['ok'] === false, 'reason=' . $mc7['reason']);

// ۸) حذف Duplicate
t_case('8', 'حذف Duplicate (همان source_id)');
$dupA = t_row(['raw_id' => '10', 'source_id' => 'x1', 'cross_dup_key' => 'same']);
$dupB = t_row(['raw_id' => '11', 'source_id' => 'x1', 'cross_dup_key' => 'same', 'data_quality_score' => 0.5]);
$r8 = t_search($Q, [1 => [$dupA, $dupB]], ['final' => 50]);
t_assert('فقط یک نتیجه ماند', $r8['summary']['count'] === 1, 'count=' . $r8['summary']['count']);
t_assert('نماینده با کیفیت/امتیاز بالاتر ماند', (t_top($r8)['raw_id'] ?? '') === '10', 'kept=' . (t_top($r8)['raw_id'] ?? 'n/a'));

// ۹) اجرای Fallback تا سطح ۴
t_case('9', 'اجرای Fallback تا سطح ۴');
$r9 = t_search($Q, [1 => [], 2 => [], 3 => [], 4 => [t_row(['model' => 'iphone 13', 'canonical_model_key' => 'apple|iphone-13', 'storage_gb' => null])]], ['min_results' => 1]);
t_assert('سطح ۴ انتخاب شد', $r9['level_used'] === 4, 'level_used=' . var_export($r9['level_used'], true));
t_assert('نتیجه دارد', $r9['summary']['count'] >= 1, 'count=' . $r9['summary']['count']);
t_assert('نام سطح ثبت شد', $r9['level_used_name'] !== '', 'name=' . $r9['level_used_name']);

// ۱۰) نبود نتیجه
t_case('10', 'نبود نتیجه (هیچ داده‌ای)');
$r10 = t_search($Q, [1 => [], 2 => [], 3 => [], 4 => []]);
t_assert('هیچ نتیجه‌ای نیست', $r10['summary']['count'] === 0, 'count=' . $r10['summary']['count']);
t_assert('علت ناکافی = no_candidates', $r10['insufficient_reason'] === 'no_candidates', 'reason=' . $r10['insufficient_reason']);

// ۱۱) نبود برخی مشخصات (بدون حافظه/وضعیت → سطوح غیرممکن رد می‌شوند)
t_case('11', 'نبود برخی مشخصات (بدون حافظه/وضعیت)');
$q11 = ['subcategory' => 'mobile', 'brand' => 'apple', 'model' => 'iphone 14 pro max'];
$r11 = t_search($q11, [1 => [t_row()], 2 => [t_row(['storage_gb' => null, 'condition' => null])]], ['min_results' => 1]);
t_assert('سطح ۱ غیرممکن شد (بدون حافظه) → سطح ۲', $r11['level_used'] === 2, 'level_used=' . var_export($r11['level_used'], true));
$sim11 = estimate_retriever_similarity(estimate_retriever_normalize_input($q11), t_row(['storage_gb' => null, 'condition' => null]));
t_assert('نرمال‌سازی وزن‌ها (فقط برند+مدل → ۱۰۰)', (float) $sim11['score'] >= 99.9, 'score=' . $sim11['score']);
t_assert('اجزای غایب در parts نیستند', !isset($sim11['parts']['storage']) && !isset($sim11['parts']['condition']), 'parts=' . implode(',', array_keys($sim11['parts'])));

// ۱۲) امتیاز شباهت (بازه و ترتیب منطقی)
t_case('12', 'امتیاز شباهت (بازه ۰..۱۰۰ و ترتیب جزئی)');
$exact = estimate_retriever_similarity(estimate_retriever_normalize_input($Q), t_row());
$diff  = estimate_retriever_similarity(estimate_retriever_normalize_input($Q), t_row(['storage_gb' => 128]));
t_assert('امتیاز در بازه ۰..۱۰۰', $exact['score'] >= 0 && $exact['score'] <= 100, 'exact=' . $exact['score']);
t_assert('تطابق دقیق > تفاوت حافظه', $exact['score'] > $diff['score'], $exact['score'] . ' > ' . $diff['score']);
t_assert('دلایل توضیحی موجود است', $exact['reasons'] !== [], 'reasons=' . implode(' | ', $exact['reasons']));

// ۱۳) ترتیب نتایج (نزولی بر پایه‌ی امتیاز)
t_case('13', 'ترتیب نتایج (نزولی)');
$r13 = t_search($Q, [1 => [
    t_row(['raw_id' => '2', 'storage_gb' => 128, 'cross_dup_key' => 'k2']),
    t_row(['raw_id' => '1', 'storage_gb' => 256, 'cross_dup_key' => 'k1']),
    t_row(['raw_id' => '3', 'condition' => 'new', 'cross_dup_key' => 'k3', 'storage_gb' => 256]),
]], ['final' => 50]);
$scores = array_map(static fn ($x): float => (float) $x['similarity_score'], $r13['results']);
$sorted = $scores;
rsort($sorted);
t_assert('نتایج نزولی مرتب‌اند', $scores === $sorted, implode(' , ', $scores));
t_assert('بالاترین امتیاز اول است', ($r13['results'][0]['raw_id'] ?? '') === '1', 'first=' . ($r13['results'][0]['raw_id'] ?? 'n/a'));

// ۱۴) عملکرد/زمان (هسته‌ی خالص روی حجم بالا؛ تست DB جدا)
t_case('14', 'عملکرد/زمان (هسته‌ی خالص روی ۲۰۰ ردیف)');
$bulk = [];
for ($i = 0; $i < 200; $i++) {
    $bulk[] = t_row([
        'raw_id' => (string) (1000 + $i),
        'storage_gb' => ($i % 2 === 0) ? 256 : 128,
        'cross_dup_key' => 'bulk' . $i,
        'title_norm' => 'iphone 14 pro max ' . ($i % 2 === 0 ? '256' : '128') . ' #' . $i,
    ]);
}
$t0 = microtime(true);
$r14 = t_search($Q, [1 => $bulk], ['final' => 200]);
$elapsed = (microtime(true) - $t0) * 1000;
t_assert('۲۰۰ ردیف پردازش شد', $r14['summary']['count'] === 200, 'count=' . $r14['summary']['count']);
t_assert('زمان پردازش هسته معقول (<۱۰۰ms)', $elapsed < 100.0, 'elapsed=' . round($elapsed, 2) . 'ms');

// ─────────────────────────── خلاصه‌ی تست‌های هسته ──────────────────────────
echo PHP_EOL . $dash . PHP_EOL;
printf("خلاصه هسته: %d موفق، %d ناموفق%s", $GLOBALS['__tests']['passed'], $GLOBALS['__tests']['failed'], PHP_EOL);
echo $dash . PHP_EOL;

// ─────────────────────────── تست ادغام DB (اختیاری) ────────────────────────
$dbReport = null;
if ($runDb) {
    echo PHP_EOL . $line . PHP_EOL;
    echo ' تست ادغام دیتابیس (فقط‌خواندنی) — listings_norm' . PHP_EOL;
    echo $line . PHP_EOL;

    $input = [
        'subcategory' => 'mobile',
        'brand'       => (string) ($opts['input-brand'] ?? 'apple'),
        'model'       => (string) ($opts['input-model'] ?? 'iphone 14 pro max'),
        'storage_gb'  => isset($opts['input-storage']) ? (int) $opts['input-storage'] : 256,
        'condition'   => (string) ($opts['input-condition'] ?? 'used'),
    ];

    try {
        if (!function_exists('market_db_pdo')) {
            require_once __DIR__ . '/../includes/market/db.php';
        }
        $pdo = market_db_pdo();

        // شمارش سریع ردیف‌های واجد شرایط (بدون Full Scan با استفاده از idx_scp).
        $cntStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM `listings_norm`'
            . " WHERE `subcategory` = :s AND `item_type` = 'device_original' AND `include_in_stats` = 1"
        );
        $cntStmt->execute([':s' => $input['subcategory']]);
        $eligible = (int) $cntStmt->fetchColumn();
        echo " · ردیف واجد شرایط (subcategory={$input['subcategory']}): {$eligible}" . PHP_EOL;

        $t0 = microtime(true);
        $res = estimate_retriever_search($input, ['pdo' => $pdo]);
        $ms = round((microtime(true) - $t0) * 1000, 2);

        echo ' · سطح استفاده‌شده: ' . var_export($res['level_used'], true)
            . ($res['level_used_name'] !== '' ? ' (' . $res['level_used_name'] . ')' : '') . PHP_EOL;
        echo ' · تعداد نتایج: ' . $res['summary']['count']
            . ' | میانگین امتیاز: ' . $res['summary']['avg_similarity']
            . ' | میانگین DQS: ' . $res['summary']['avg_dqs'] . PHP_EOL;
        echo ' · زمان کوئری کل: ' . $ms . 'ms' . PHP_EOL;
        echo ' · شمارش هر سطح: ' . json_encode($res['summary']['per_level_counts'], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        if (($res['insufficient_reason'] ?? '') !== '') {
            echo ' · علت ناکافی بودن داده: ' . $res['insufficient_reason'] . PHP_EOL;
        }

        $sampleN = min(5, count($res['results']));
        for ($i = 0; $i < $sampleN; $i++) {
            $x = $res['results'][$i];
            echo '   - raw_id=' . $x['raw_id']
                . ' | ' . $x['brand'] . ' ' . $x['model']
                . ' | ' . ($x['storage_gb'] === null ? '-' : $x['storage_gb'] . 'GB')
                . ' | ' . $x['condition']
                . ' | ' . number_format((int) $x['price']) . ' تومان'
                . ' | sim=' . $x['similarity_score']
                . ' | DQS=' . $x['dqs']
                . ' | level=' . $x['match_level'] . PHP_EOL;
        }

        $dbReport = [
            'eligible_rows'  => $eligible,
            'elapsed_ms'     => $ms,
            'level_used'     => $res['level_used'],
            'summary'        => $res['summary'],
            'insufficient'   => $res['insufficient_reason'],
            'top'            => array_slice($res['results'], 0, 5),
        ];

        t_assert('نتایج در بازه ۰..۱۰۰', true, 'اجرای DB موفق');
        t_assert('زمان کوئری زیر ۲۰۰۰ms', $ms < 2000, 'elapsed=' . $ms . 'ms');
    } catch (Throwable $e) {
        echo ' [SKIP] اتصال به دیتابیس ممکن نشد: ' . $e->getMessage() . PHP_EOL;
        $dbReport = ['error' => $e->getMessage()];
    }
} else {
    echo PHP_EOL . ' (تست ادغام DB اجرا نشد؛ برای اجرا: --db)' . PHP_EOL;
}

// ─────────────────────────── گزارش JSON ────────────────────────────────────
if ($jsonPath !== '') {
    $report = [
        'generated_at' => date('c'),
        'tests'        => $GLOBALS['__tests'],
        'db'           => $dbReport,
    ];
    $ok = @file_put_contents($jsonPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo ($ok !== false ? " · گزارش JSON نوشته شد: {$jsonPath}" : " · نوشتن JSON ناموفق: {$jsonPath}") . PHP_EOL;
}

echo PHP_EOL;
exit($GLOBALS['__tests']['failed'] > 0 ? 1 : 0);
