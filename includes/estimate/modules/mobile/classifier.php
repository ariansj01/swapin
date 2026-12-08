<?php
/**
 * سواپین — classifier زیردسته‌ی موبایل.
 *
 * قرارداد: estimate_mobile_classify(array $row): array
 *   خروجی : ['item_type'=>…, 'accessory_kind'=>…, 'compatible_with'=>…,
 *            'classify_source'=>…, 'classify_confidence'=>…]
 *
 * قاعده‌ها فقط «برچسب» می‌زنند؛ هیچ آیتمی حذف/کنارگذاری نمی‌شود (نامعلوم → unknown).
 * «خالص»: بدون DB/شبکه. هیچ واژه‌ی جادویی داخل کد نیست؛ کلیدواژه‌ها از config
 * (subcategories.mobile.*) خوانده می‌شوند. تطبیق روی متنِ نرمال‌شده انجام می‌شود، پس
 * ZWNJ، ی/ک عربی و ارقام فارسی خودکار یکسان می‌شوند.
 *
 * ترتیب تصمیم (از خاص به عام):
 *   ۱) لوازم جانبی (accessory): اسم پیشرو، یا کلیدواژه‌ی لوازم بدون نشانه‌ی دستگاه
 *   ۲) قطعه (part): اسم پیشرو، یا کلیدواژه‌ی قطعه بدون نشانه‌ی دستگاه (به‌جز «سلامت باتری»)
 *   ۳) کپی/طرح (device_replica)
 *   ۴) دستگاهِ معیوب (device_original + excluded_reason=defective): صفحه شکسته/خراب/فقط برد
 *   ۵) باندل/عمومی (bundle_or_generic): چند-مدلی (≥۳ ارجاع مدل) یا اسم دستگاه بی‌برند/مدل
 *   ۶) دستگاه اصلی (device_original)
 *   ۷) نامعلوم (unknown)
 *
 * excluded_reason: دلیل حذف از آمار «گوشی سالم» — برای همه‌ی انواع غیر device_original
 * برابر با نوع آیتم، و برای گوشی معیوب برابر «defective». دستگاه سالم → رشته‌ی خالی.
 *
 * ورودی فقط «عنوان» آگهی است (توضیحات در این مرحله لحاظ نمی‌شود).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/text.php';
require_once dirname(__DIR__, 2) . '/config.php';

if (!function_exists('estimate_mobile_classify')) {
    /**
     * @param array<string,mixed> $row
     * @return array<string,string|float>
     */
    function estimate_mobile_classify(array $row): array
    {
        $title     = trim((string) ($row['title'] ?? ($row['name'] ?? '')));
        $titleNorm = estimate_text_normalize($title);
        $tokens    = $titleNorm === '' ? [] : explode(' ', $titleNorm);
        $hay       = ' ' . $titleNorm . ' ';

        $out = [
            'item_type'           => 'unknown',
            'accessory_kind'      => '',
            'compatible_with'     => '',
            'classify_source'     => '',
            'classify_confidence' => 0.0,
            'excluded_reason'     => '',
        ];
        if ($titleNorm === '') {
            return $out;
        }

        $cfg = static fn (string $key, mixed $def = null): mixed
            => swaapin_estimate_cfg('subcategories.mobile.' . $key, $def);

        $replicaKw   = (array) $cfg('replica_keywords', []);
        $accessoryKw = (array) $cfg('accessory_keywords', []);
        $partKw      = (array) $cfg('part_keywords', []);
        $deviceKw    = (array) $cfg('device_nouns', []);
        $brandKw     = (array) $cfg('brand_keywords', []);
        $bundleKw    = (array) $cfg('bundle_keywords', []);
        $defectiveKw = (array) $cfg('defective_keywords', []);

        // اعداد ظرفیت/رم و الگوی پسوندی — از «شمارش ارجاع مدل» کنار گذاشته می‌شوند.
        $capacityVals = array_map('intval', (array) $cfg('storage_capacity_values', [32, 64, 128, 256, 512]));
        $capacityRe   = (string) $cfg('storage_pattern_regex', '/^\d{1,4}(g|gb|tb)$/');

        // واژه‌های شمارش (اصلاح مرحله ۶.۲): «3 عدد کابل …» عدد۳ شماره‌ی مدل نیست و
        // «اسم پیشرو» هم «کابل» است، نه «3».
        $quantityKw = array_map(
            static fn (string $q): string => estimate_text_normalize($q),
            array_map('strval', (array) $cfg('quantity_keywords', []))
        );
        // توکن‌های بدون پیشوند «تعداد + واژه‌ی شمارش» — برای تشخیص «اسم پیشرو».
        $leadTokens = $tokens;
        while (count($leadTokens) >= 2
            && preg_match('/^\d+$/', $leadTokens[0]) === 1
            && in_array($leadTokens[1], $quantityKw, true)) {
            array_splice($leadTokens, 0, 2);
        }

        // تطبیق توکن‌محور (دقیق؛ برای کلیدواژه‌های کوتاهِ پرخطر مثل «قاب»).
        $firstTokenHit = static function (array $keywords) use ($hay): ?string {
            foreach ($keywords as $kw) {
                $kw = (string) $kw;
                if ($kw !== '' && estimate_text_has_token(trim($hay), $kw)) {
                    return $kw;
                }
            }
            return null;
        };
        // تطبیق زیررشته‌ای (برای برندها؛ مثلاً «خریدسامسونگ»).
        $firstContains = static function (array $keywords) use ($titleNorm): ?string {
            foreach ($keywords as $kw) {
                $n = estimate_text_normalize((string) $kw);
                if ($n !== '' && str_contains($titleNorm, $n)) {
                    return (string) $kw;
                }
            }
            return null;
        };
        // تطبیق «اسم پیشرو» (کلمه‌ی اول/دوم عنوان؛ با نادیده‌گرفتن پیشوند «تعداد»).
        $leadingHit = static function (array $keywords) use ($leadTokens): ?string {
            $lead1 = $leadTokens[0] ?? '';
            $lead2 = isset($leadTokens[1]) ? $lead1 . ' ' . $leadTokens[1] : $lead1;
            foreach ($keywords as $kw) {
                $n = estimate_text_normalize((string) $kw);
                if ($n !== '' && ($n === $lead1 || $n === $lead2)) {
                    return (string) $kw;
                }
            }
            return null;
        };

        // ارجاع مدل: «17»، «a17»، «k100» و مشابه.
        // اعداد ظرفیت/رم (۱۲۸/۲۵۶ و الگوهای 256g/128gb/1tb) مدل شمرده نمی‌شوند.
        $isModelRef = static function (string $t) use ($capacityVals, $capacityRe): bool {
            if ($capacityRe !== '' && preg_match($capacityRe, $t) === 1) {
                return false;
            }
            if (preg_match('/^\d+$/', $t) === 1 && in_array((int) $t, $capacityVals, true)) {
                return false;
            }
            return preg_match('/^\d{1,4}[a-z]{0,2}$/', $t) === 1
                || preg_match('/^[a-z]{1,2}\d{1,4}[a-z]{0,2}$/', $t) === 1;
        };
        // عددی که بلافاصله پیش از واژه‌ی شمارش بیاید «تعداد» است، نه شماره‌ی مدل
        // (اصلاح مرحله ۶.۲): «3 عدد کابل …» نباید نشانه‌ی دستگاه بسازد.
        $isQuantityNumber = static function (int $i) use ($tokens, $quantityKw): bool {
            if ($i + 1 >= count($tokens)) {
                return false;
            }
            return in_array($tokens[$i + 1], $quantityKw, true);
        };
        $modelRefs = [];
        foreach ($tokens as $i => $t) {
            if ($isModelRef($t) && !$isQuantityNumber($i)) {
                $modelRefs[] = $t;
            }
        }

        $replicaKwHit   = $firstTokenHit($replicaKw);
        $accessoryKwHit = $firstTokenHit($accessoryKw);
        $partKwHit      = $firstTokenHit($partKw);
        $deviceHit      = $firstTokenHit($deviceKw);
        $brandHit       = $firstTokenHit($brandKw) ?? $firstContains($brandKw);
        $bundleHit      = $firstTokenHit($bundleKw);
        $defectiveHit   = $firstTokenHit($defectiveKw);

        $leadAccessory = $leadingHit($accessoryKw);
        $leadPart      = $leadingHit($partKw);

        $batteryHealthRegex = (string) $cfg('battery_health_regex', '');
        $hasBatteryHealth   = $batteryHealthRegex !== ''
            && preg_match($batteryHealthRegex, $titleNorm) === 1;

        $hasDeviceSignal = ($deviceHit !== null || $brandHit !== null || $modelRefs !== []);

        $kindOf = static function (array $map, string $kw, string $fallback): string {
            $kwN = estimate_text_normalize($kw);
            foreach ($map as $k => $kind) {
                if (estimate_text_normalize((string) $k) === $kwN) {
                    return (string) $kind;
                }
            }
            return $fallback;
        };

        // ── تصمیم ──
        if ($leadAccessory !== null) {
            $out['item_type']      = 'accessory';
            $out['accessory_kind'] = $kindOf((array) $cfg('accessory_kinds', []), $leadAccessory, 'other');
            $out['classify_confidence'] = 0.95;
        } elseif ($accessoryKwHit !== null && !$hasDeviceSignal) {
            $out['item_type']      = 'accessory';
            $out['accessory_kind'] = $kindOf((array) $cfg('accessory_kinds', []), $accessoryKwHit, 'other');
            $out['classify_confidence'] = 0.70;
        } elseif ($leadPart !== null) {
            $out['item_type']      = 'part';
            $out['accessory_kind'] = $kindOf((array) $cfg('part_kinds', []), $leadPart, 'other');
            $out['classify_confidence'] = 0.90;
        } elseif ($partKwHit !== null && !$hasDeviceSignal && !$hasBatteryHealth) {
            $out['item_type']      = 'part';
            $out['accessory_kind'] = $kindOf((array) $cfg('part_kinds', []), $partKwHit, 'other');
            $out['classify_confidence'] = 0.65;
        } elseif ($replicaKwHit !== null) {
            $out['item_type'] = 'device_replica';
            $out['classify_confidence'] = $hasDeviceSignal ? 0.80 : 0.60;
        } elseif ($defectiveHit !== null && $hasDeviceSignal) {
            // دستگاه معیوب (صفحه شکسته/خراب/فقط برد): همچنان دستگاه است، اما از آمار
            // «گوشی سالم» حذف می‌شود (excluded_reason=defective).
            $out['item_type'] = 'device_original';
            $out['classify_confidence'] = 0.60;
            $out['excluded_reason'] = 'defective';
        } elseif ($bundleHit !== null || count($modelRefs) >= 3) {
            // چند-مدلی (مثل «۱۱ ۱۲ ۱۴ ۱۵ ۱۷»). اعداد ظرفیت/رم قبلاً از modelRefs حذف
            // شده‌اند، بنابراین آگهیِ تک‌دستگاه باندل شمرده نمی‌شود — بدون شرط «وجود برند».
            $out['item_type'] = 'bundle_or_generic';
            $out['classify_confidence'] = 0.75;
        } elseif ($deviceHit !== null && $brandHit === null && $modelRefs === []) {
            // اسم دستگاه بدون برند/مدل (مثل «گوشی موبایل») → عمومی.
            $out['item_type'] = 'bundle_or_generic';
            $out['classify_confidence'] = 0.45;
        } elseif ($hasDeviceSignal) {
            $out['item_type'] = 'device_original';
            if ($brandHit !== null && $modelRefs !== []) {
                $out['classify_confidence'] = 0.90;
            } elseif ($brandHit !== null || ($deviceHit !== null && $modelRefs !== [])) {
                $out['classify_confidence'] = 0.70;
            } else {
                $out['classify_confidence'] = 0.50;
            }
        }

        // excluded_reason: دلیل حذف از آمار «گوشی سالم».
        // device_original سالم → '' ؛ معیوب → 'defective' (بالا تنظیم شد) ؛ بقیه → نوع آیتم.
        if ($out['item_type'] === 'accessory') {
            $out['excluded_reason'] = 'accessory';
        } elseif ($out['item_type'] === 'part') {
            $out['excluded_reason'] = 'part';
        } elseif ($out['item_type'] === 'device_replica') {
            $out['excluded_reason'] = 'replica';
        } elseif ($out['item_type'] === 'bundle_or_generic') {
            $out['excluded_reason'] = 'bundle_or_generic';
        } elseif ($out['item_type'] === 'unknown') {
            $out['excluded_reason'] = 'unknown';
        }

        if ($out['item_type'] !== 'unknown') {
            $out['classify_source'] = 'rule';
        }

        // compatible_with: باقی‌مانده‌ی عنوان پس از حذف واژگان لوازم/قطعه (اسلاگ).
        if ($out['item_type'] === 'accessory' || $out['item_type'] === 'part') {
            $strip = [];
            foreach (array_merge($accessoryKw, $partKw) as $kw) {
                $n = estimate_text_normalize((string) $kw);
                if ($n !== '') {
                    foreach (explode(' ', $n) as $piece) {
                        if ($piece !== '') {
                            $strip[$piece] = true;
                        }
                    }
                }
            }
            $left = array_values(array_filter($tokens, static fn (string $t): bool => !isset($strip[$t])));
            $out['compatible_with'] = $left === [] ? '' : estimate_text_slug(implode(' ', $left));
        }

        return $out;
    }
}
