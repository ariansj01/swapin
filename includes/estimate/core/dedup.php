<?php
/**
 * سواپین — هسته‌ی موتور تخمین: تشخیص تکراری (توابع خالص).
 *
 * سه مفهوم جدا (و نباید با هم قاطی شوند):
 *   ۱) «هویت آگهی» (`identity_key`): منبع + شناسه‌ی آگهی — کاملاً یکتا؛ اگر ID آگهی
 *      موجود باشد بر پایه‌ی آن ساخته می‌شود.
 *   ۲) `dedup_key`: هویت آگهی «بدون قیمت» (عنوان نرمال‌شده + مدل کانونیک + منبع + source_id).
 *      کاربرد: بازپردازش/به‌روزرسانی (idempotent) — تغییر قیمت ردیف جدید نمی‌سازد.
 *   ۳) `cross_dup_key`: امضای «محتوایی» (مدل کانونیک + قیمت + ویژگی کلیدی) — برای یافتن
 *      آگهی‌های هم‌ارز در پلتفرم‌های مختلف. این کلید فقط «گزارش» می‌کند و هرگز باعث حذف
 *      نمی‌شود؛ آگهی‌های مستقلِ مشابه باید قابل تفکیک بمانند.
 *
 * «خالص»: بدون DB/شبکه.
 */

declare(strict_types=1);

require_once __DIR__ . '/text.php';

if (!function_exists('estimate_dedup_identity_key')) {
    /** هویت یکتای آگهی بر پایه‌ی منبع + شناسه‌ی آگهی. */
    function estimate_dedup_identity_key(string $source, string $sourceId): string
    {
        $s = estimate_text_normalize($source);
        $id = trim($sourceId);
        return ($id === '') ? '' : sha1($s . '|' . $id);
    }
}

if (!function_exists('estimate_dedup_key')) {
    /**
     * کلید تکراری «بدون قیمت»: عنوان نرمال‌شده + مدل کانونیک + منبع + source_id.
     * تغییر قیمت این کلید را تغییر نمی‌دهد (برای UPSERT idempotent).
     */
    function estimate_dedup_key(
        string $source,
        string $sourceId,
        string $titleNormalized,
        string $canonicalModelKey
    ): string {
        return sha1(implode('|', [
            estimate_text_normalize($source),
            trim($sourceId),
            estimate_text_normalize($titleNormalized),
            trim($canonicalModelKey),
        ]));
    }
}

if (!function_exists('estimate_cross_dup_key')) {
    /**
     * امضای محتوایی برای تکراری بین‌پلتفرمی: مدل کانونیک + قیمت + ویژگی کلیدی (حافظه).
     * فقط برای «گزارش»، نه حذف. اگر مدل کانونیک خالی باشد → '' (قابل مقایسه نیست).
     *
     * @param array<string,int|string|null> $variantParts
     */
    function estimate_cross_dup_key(string $canonicalModelKey, ?int $priceToman, array $variantParts = []): string
    {
        if (trim($canonicalModelKey) === '') {
            return '';
        }
        ksort($variantParts);
        $variant = [];
        foreach ($variantParts as $k => $v) {
            if ($v !== null && $v !== '') {
                $variant[] = $k . '=' . $v;
            }
        }
        return sha1(trim($canonicalModelKey) . '|' . ($priceToman === null ? 'null' : (string) $priceToman)
            . '|' . implode('&', $variant));
    }
}

if (!function_exists('estimate_dup_title_similarity')) {
    /**
     * شباهت توکنی (Jaccard با تلاقی/اجتماع) بین دو عنوان نرمال‌شده — عدد ۰..۱.
     */
    function estimate_dup_title_similarity(string $a, string $b): float
    {
        $ta = array_unique(estimate_text_tokens($a));
        $tb = array_unique(estimate_text_tokens($b));
        if ($ta === [] || $tb === []) {
            return 0.0;
        }
        $inter = count(array_intersect($ta, $tb));
        $union = count(array_unique(array_merge($ta, $tb)));
        return $union === 0 ? 0.0 : $inter / $union;
    }
}

if (!function_exists('estimate_dup_find_groups')) {
    /**
     * گروه‌بندی ردیف‌های نرمال‌شده بر پایه‌ی یک کلید (مثل cross_dup_key) و تفکیک
     * «تکرار همان آگهی» از «آگهی‌های مستقل مشابه».
     *
     * منطق تفکیک:
     *   - اعضای یک گروه با source_id یکسان → همان آگهی (تکرار).
     *   - اعضای با منبع یکسان و شباهت عنوان بالای آستانه → تکرار (repost).
     *   - اعضای با منابع مختلف یا شباهت پایین → «مستقل مشابه» (نباید حذف شوند).
     *
     * @param array<int,array<string,mixed>> $rows هر ردیف: source, source_id, title_norm, key
     * @param string $groupField نام فیلد کلید گروه‌بندی (پیش‌فرض cross_dup_key)
     * @return array{groups:array<string,array<int,int>>,duplicates:int,independent_groups:int}
     */
    function estimate_dup_find_groups(array $rows, string $groupField = 'cross_dup_key', float $titleSimThreshold = 0.90): array
    {
        $buckets = [];
        foreach ($rows as $i => $r) {
            $k = (string) ($r[$groupField] ?? '');
            if ($k === '') {
                continue;
            }
            $buckets[$k][] = $i;
        }

        $groups = [];
        $duplicates = 0;        // ردیف‌هایی که «تکرار» تشخیص داده شدند (علاوه بر نمونه‌ی اول)
        $independentGroups = 0; // گروه‌هایی که اعضایشان «مستقل مشابه»اند

        foreach ($buckets as $k => $idxList) {
            if (count($idxList) < 2) {
                continue;
            }
            $groups[$k] = $idxList;

            // آیا در این گروه، حداقل یک «تکرار واقعی» وجود دارد؟
            $hasRealDup = false;
            $bySourceId = [];
            foreach ($idxList as $i) {
                $sid = (string) ($rows[$i]['source_id'] ?? '');
                if ($sid !== '') {
                    $bySourceId[$sid][] = $i;
                }
            }
            foreach ($bySourceId as $sid => $idxs) {
                if (count($idxs) >= 2) {
                    $hasRealDup = true;                 // همان آگهی (same source_id)
                    $duplicates += count($idxs) - 1;
                }
            }

            // تکرار بر پایه‌ی شباهت عنوان در همان منبع
            $bySource = [];
            foreach ($idxList as $i) {
                $bySource[(string) ($rows[$i]['source'] ?? '')][] = $i;
            }
            foreach ($bySource as $src => $idxs) {
                $n = count($idxs);
                for ($a = 0; $a < $n; $a++) {
                    for ($b = $a + 1; $b < $n; $b++) {
                        $ta = (string) ($rows[$idxs[$a]]['title_norm'] ?? '');
                        $tb = (string) ($rows[$idxs[$b]]['title_norm'] ?? '');
                        if ($ta !== '' && $ta === $tb) {
                            $hasRealDup = true;
                            $duplicates++;
                        } elseif (estimate_dup_title_similarity($ta, $tb) >= $titleSimThreshold) {
                            $hasRealDup = true;
                            $duplicates++;
                        }
                    }
                }
            }

            if (!$hasRealDup) {
                $independentGroups++; // گروهی از آگهی‌های مستقل با قیمت مشابه
            }
        }

        return ['groups' => $groups, 'duplicates' => $duplicates, 'independent_groups' => $independentGroups];
    }
}
