<?php
/**
 * سواپین — هسته‌ی موتور تخمین: Retriever (مرحله ۱).
 *
 * هدف: بازیابی آگهی‌های مشابه کالای ورودی از جدول `listings_norm` (لایه‌ی norm)، به‌همراه
 * امتیاز شباهت قابل‌توضیح و ترتیب صحیح، بدون هیچ داده‌ی نامعتبر.
 *
 * تفکیک مسئولیت (اصلی معماری موتور تخمین):
 *   «کد و داده» تصمیم می‌گیرند؛ هیچ مدل زبانی اینجا دخالت ندارد.
 *   هسته‌ی امتیازدهی/فیلتر/fallback کاملاً «خالص» است (بدون DB/شبکه) و فقط لایه‌ی
 *   `estimate_retriever_fetch_level` به DB وصل می‌شود. بنابراین همه‌ی منطق با تست بدون DB
 *   قابل‌آزمایش است.
 *
 * زنجیره‌ی fallback (پلکانی؛ هر سطح فقط اگر سطح قبلی «کافی» نبود اجرا می‌شود):
 *   سطح ۱: برند + مدل + حافظه‌ی دقیق
 *   سطح ۲: برند + مدل (بدون قید حافظه)
 *   سطح ۳: هم‌برند با مدل نزدیک (کنترل سخت‌گیرانه‌ی برند + حداقل شباهت مدل)
 *   سطح ۴: مدل‌های نزدیک/جایگزین در همان زیردسته (با ثبت علت گسترش)
 *
 * قواعد ایمنی:
 *   - هیچ نوشتنی روی DB انجام نمی‌شود (فقط SELECT). بدون Migration.
 *   - همه‌ی کوئری‌ها پارامتریک‌اند و LIMIT دارند؛ ورود از Index ×idx_scp می‌گیرد.
 *   - هیچ واژه/آستانه‌ی جادویی داخل کد نیست؛ همه از config (core.retriever) می‌آید.
 *
 * نکته‌ی داده: ستون مستقیم `battery_health` در DDL وجود ندارد و در features_json نگهداری
 * می‌شود؛ این ماژول آن را از features_json می‌خواند (با fallback به ستون در صورت افزوده شدن).
 */

declare(strict_types=1);

require_once __DIR__ . '/text.php';
require_once __DIR__ . '/canonical.php';
require_once __DIR__ . '/dedup.php';
require_once __DIR__ . '/module.php';
require_once __DIR__ . '/features.php';
require_once __DIR__ . '/../config.php';

// ─────────────────────────────── خواندن config ───────────────────────────────

if (!function_exists('estimate_retriever_cfg')) {
    /** خواندن یک مسیر تنظیمات Retriever (زیر core.retriever). */
    function estimate_retriever_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.retriever.' . $key, $default);
    }
}

if (!function_exists('estimate_retriever_weights')) {
    /**
     * وزن‌های امتیاز شباهت از config (پیش‌فرض ایمن اگر نبود).
     *
     * @return array<string,float>
     */
    function estimate_retriever_weights(): array
    {
        $w = estimate_retriever_cfg('weights', []);
        if (!is_array($w) || $w === []) {
            $w = ['brand' => 0.25, 'model' => 0.35, 'storage' => 0.15, 'condition' => 0.10, 'other' => 0.15];
        }
        return array_map('floatval', $w);
    }
}

if (!function_exists('estimate_retriever_condition_order')) {
    /** ترتیب شدت وضعیت (۰ = بدترین). */
    function estimate_retriever_condition_order(): array
    {
        $o = estimate_retriever_cfg('condition_order', []);
        if (!is_array($o) || $o === []) {
            $o = ['broken' => 0, 'needs_repair' => 1, 'used' => 2, 'like_new' => 3, 'new' => 4];
        }
        return array_map('intval', $o);
    }
}

// ───────────────────────────── نرمال‌سازی ورودی ─────────────────────────────

if (!function_exists('estimate_retriever_canonical_brand')) {
    /**
     * تبدیل نام برند ورودی به کلید کانونیک برند (بر پایه‌ی brand_canonical زیردسته).
     * تطبیق روی متنِ نرمال‌شده و «طولانی‌ترین تطابق» (مثل normalizer موبایل)، ولی
     * به‌صورت عمومی و config-driven. اگر نقشه نبود، اسلاگ برند برمی‌گردد.
     */
    function estimate_retriever_canonical_brand(string $subcategory, string $brand): string
    {
        $brand = trim($brand);
        if ($brand === '') {
            return '';
        }
        $map = swaapin_estimate_cfg('subcategories.' . strtolower($subcategory) . '.brand_canonical', []);
        if (!is_array($map) || $map === []) {
            return estimate_text_slug($brand);
        }
        $norm = estimate_text_normalize($brand);
        $best = null;
        $bestLen = 0;
        foreach ($map as $alias => $canon) {
            $a = estimate_text_normalize((string) $alias);
            if ($a === '') {
                continue;
            }
            $hit = ($a === $norm) || str_contains($norm, $a) || estimate_text_has_token($norm, $a);
            if ($hit && mb_strlen($a) > $bestLen) {
                $best = (string) $canon;
                $bestLen = mb_strlen($a);
            }
        }
        return $best ?? estimate_text_slug($brand);
    }
}

if (!function_exists('estimate_retriever_normalize_condition')) {
    /**
     * تبدیل وضعیت ورودی به کانونیک: اگر از قبل کانونیک بود همان؛ وگرنه با role نقشه‌ی
     * `condition_map` زیردسته (خام → کانونیک) نگاشت می‌شود. ناشناس → null (حدس نزن).
     */
    function estimate_retriever_normalize_condition(string $subcategory, string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $order = estimate_retriever_condition_order();
        if (isset($order[$raw])) {
            return $raw; // از قبل کانونیک
        }
        $map = swaapin_estimate_cfg('subcategories.' . strtolower($subcategory) . '.condition_map', []);
        if (is_array($map)) {
            $rn = estimate_text_normalize($raw);
            foreach ($map as $k => $v) {
                if (estimate_text_normalize((string) $k) === $rn) {
                    return (string) $v;
                }
            }
        }
        return null;
    }
}

if (!function_exists('estimate_retriever_canonical_key')) {
    /**
     * ساخت کلید کانونیک مدلِ «کوئری» با همان منطق نرمالایزر زیردسته (ماژول).
     *
     * چرا؟ ردیف‌های `listings_norm` با پایپ‌لاین ماژول (cleaner→classifier→normalizer)
     * ساخته می‌شوند و نام برند/واژه‌های توقف از متن مدل حذف می‌شود («iphone 14 pro max»
     * → «14 pro max»). اگر کلید کوئری با نرمال‌سازی ساده ساخته شود، «apple|iphone-14-pro-max»
     * می‌شود و هرگز با ردیف‌های ذخیره‌شده («apple|14-pro-max») تطبیق نمی‌خورد؛ در نتیجه
     * سطوح ۱/۲ بی‌اثر می‌شوند. پس برای هم‌خوانی کامل، کلید کوئری را هم از همان ماژول می‌گیریم.
     *
     * در صورت نبود ماژول یا هر خطا، به کلید ساده (برند|مدلِ نرمال‌شده) برمی‌گردیم.
     *
     * @return array{key:string,brand:string,model:string}
     */
    function estimate_retriever_canonical_key(string $subcategory, string $brand, string $modelRaw, string $modelNorm): array
    {
        $fallback = [
            'key'   => (string) estimate_canonical_model_key($brand, $modelNorm)['key'],
            'brand' => $brand,
            'model' => $modelNorm,
        ];
        if ($subcategory === '' || !function_exists('estimate_module_has') || !estimate_module_has($subcategory)) {
            return $fallback;
        }
        $title = trim($brand . ' ' . $modelRaw);
        if ($title === '') {
            return $fallback;
        }
        try {
            // ورودی جعلی حداقلی: فقط «برند + مدل» تا ماژول دقیقاً همان کلید ردیف‌های ذخیره‌شده را بسازد.
            // قیمت null → price_flag نامعتبر می‌شود، ولی ما فقط کلید/برند/مدل را می‌خوانیم.
            $row = estimate_module_process($subcategory, [
                'title'  => $title,
                'attrs'  => [],
                'price'  => null,
                'source' => 'retriever',
                'ad_id'  => '',
            ]);
            $key = (string) ($row['canonical_model_key'] ?? '');
            if ($key !== '') {
                return [
                    'key'   => $key,
                    'brand' => (string) ($row['brand'] ?? $brand),
                    'model' => (string) ($row['model'] ?? $modelNorm),
                ];
            }
        } catch (\Throwable $e) {
            // ماژول خطا داد → کلید ساده؛ هیچ‌وقت جست‌وجو را نمی‌خوابانیم.
        }
        return $fallback;
    }
}

if (!function_exists('estimate_retriever_normalize_input')) {
    /**
     * نرمال‌سازی ورودی Retriever به یک «شیء کوئری» کانونیک.
     *
     * ورودی موردانتظار (همه اختیاری به‌جز subcategory و brand/model برای سطوح ۱/۲):
     *   subcategory, category, brand, model, storage_gb, condition, battery_health,
     *   ram_gb, city, features(array)
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    function estimate_retriever_normalize_input(array $input): array
    {
        $sub = strtolower(trim((string) ($input['subcategory'] ?? '')));

        $brand = estimate_retriever_canonical_brand($sub, (string) ($input['brand'] ?? ''));
        $modelRaw = (string) ($input['model'] ?? '');
        $modelNorm = estimate_text_normalize($modelRaw);
        // کلید کانونیک با همان منطق نرمالایزر زیردسته ساخته می‌شود تا با ردیف‌های
        // listings_norm دقیقاً هم‌خوان باشد (حذف نام برند/واژه‌های توقف از متن مدل).
        $canon = estimate_retriever_canonical_key($sub, $brand, $modelRaw, $modelNorm);
        $brandOut = $canon['brand'] !== '' ? $canon['brand'] : $brand;
        $modelOut = $canon['model'] !== '' ? $canon['model'] : $modelNorm;

        // حافظه/RAM/باتری: فقط بازه‌ی معقول؛ در غیر این‌صورت null (هرگز حدس نزن).
        $storage = null;
        $storageRaw = $input['storage_gb'] ?? ($input['storage'] ?? null);
        if (is_numeric($storageRaw)) {
            $s = (int) $storageRaw;
            if ($s >= 1 && $s <= 8192) {
                $storage = $s;
            }
        }
        $ram = null;
        if (is_numeric($input['ram_gb'] ?? null)) {
            $r = (int) $input['ram_gb'];
            if ($r >= 1 && $r <= 64) {
                $ram = $r;
            }
        }
        $battery = null;
        if (is_numeric($input['battery_health'] ?? null)) {
            $b = (int) $input['battery_health'];
            if ($b >= 1 && $b <= 100) {
                $battery = $b;
            }
        }

        $feat = (isset($input['features']) && is_array($input['features'])) ? $input['features'] : [];
        foreach (['year', 'year_built', 'mileage_km', 'area', 'rooms', 'floor', 'city', 'trim', 'district', 'property_type'] as $k) {
            if ((!array_key_exists($k, $feat) || $feat[$k] === '' || $feat[$k] === null)
                && array_key_exists($k, $input) && $input[$k] !== '' && $input[$k] !== null) {
                $feat[$k] = $input[$k];
            }
        }
        $city = (string) ($input['city'] ?? '');
        if ($city === '' && isset($feat['city'])) {
            $city = trim((string) $feat['city']);
        }

        return [
            'subcategory'         => $sub,
            'category'            => (string) ($input['category'] ?? ''),
            'brand'               => $brandOut,
            'model'               => $modelOut,
            'canonical_model_key' => (string) $canon['key'],
            'storage_gb'          => $storage,
            'ram_gb'              => $ram,
            'condition'           => estimate_retriever_normalize_condition($sub, (string) ($input['condition'] ?? '')),
            'battery_health'      => $battery,
            'city'                => $city,
            'features'            => $feat,
        ];
    }
}

// ──────────────────────────── فیلترهای اجباری ─────────────────────────────

if (!function_exists('estimate_retriever_mandatory_check')) {
    /**
     * بررسی فیلترهای اجباری روی یک ردیف listings_norm.
     * (در SQL هم اعمال می‌شود؛ اینجا دفاع لایه‌ای + توضیح علت رد.)
     *
     * @param array<string,mixed> $row
     * @return array{ok:bool,reason:string}
     */
    function estimate_retriever_mandatory_check(array $row, string $subcategory = ''): array
    {
        $mand = estimate_retriever_cfg('mandatory', []);
        $mand = is_array($mand) ? $mand : [];

        if (($mand['require_include_in_stats'] ?? true) && (int) ($row['include_in_stats'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => 'include_in_stats!=1'];
        }

        $priceFlag = (string) ($row['price_flag'] ?? 'invalid');
        $forbidden = (array) ($mand['forbidden_price_flags'] ?? ['symbolic', 'invalid', 'unit_suspect', 'installment', 'negotiable', 'outlier']);
        if (in_array($priceFlag, array_map('strval', $forbidden), true)) {
            return ['ok' => false, 'reason' => 'price_flag=' . $priceFlag];
        }
        $required = (string) ($mand['require_price_flag'] ?? 'ok');
        if ($required !== '' && $priceFlag !== $required) {
            return ['ok' => false, 'reason' => 'price_flag=' . $priceFlag];
        }

        $price = $row['price_toman'] ?? null;
        if (!is_numeric($price) || (int) $price <= 0) {
            return ['ok' => false, 'reason' => 'price_invalid'];
        }

        // نوع آیتمِ اصلی: از config همان زیردسته (پشتیبان: مقدار پیش‌فرض Retriever).
        $reqType = swaapin_estimate_subcategory_item_type($subcategory);
        if ($reqType === '') {
            $reqType = (string) ($mand['required_item_type'] ?? '');
        }
        $itemType = (string) ($row['item_type'] ?? 'unknown');
        if ($reqType !== '' && $itemType !== $reqType) {
            return ['ok' => false, 'reason' => 'item_type=' . $itemType];
        }

        if (trim((string) ($row['excluded_reason'] ?? '')) !== '') {
            return ['ok' => false, 'reason' => 'excluded_reason=' . (string) $row['excluded_reason']];
        }

        $requireModel = true;
        if ($subcategory !== '' && function_exists('swaapin_estimate_subcategory_cfg')) {
            $requireModel = (bool) swaapin_estimate_subcategory_cfg($subcategory, 'require_canonical_model', true);
        }
        if ($requireModel && trim((string) ($row['canonical_model_key'] ?? '')) === '') {
            return ['ok' => false, 'reason' => 'model_unknown'];
        }

        return ['ok' => true, 'reason' => ''];
    }
}

// ───────────────────────────── امتیاز شباهت ─────────────────────────────

if (!function_exists('estimate_retriever_features')) {
    /**
     * بازخوانی features_json یک ردیف (برای استخراج ویژگی‌هایی مثل battery_health
     * که ستون مستقیم ندارند).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    function estimate_retriever_features(array $row): array
    {
        $f = $row['features_json'] ?? null;
        if (is_array($f)) {
            return $f;
        }
        if (is_string($f) && $f !== '') {
            $dec = json_decode($f, true);
            return is_array($dec) ? $dec : [];
        }
        return [];
    }
}

if (!function_exists('estimate_retriever_row_battery')) {
    /** سلامت باتری ردیف: اول ستون (اگر افزوده شده باشد)، سپس features_json. */
    function estimate_retriever_row_battery(array $row): ?int
    {
        if (isset($row['battery_health']) && is_numeric($row['battery_health'])) {
            return (int) $row['battery_health'];
        }
        $f = estimate_retriever_features($row);
        if (isset($f['battery_health']) && is_numeric($f['battery_health'])) {
            return (int) $f['battery_health'];
        }
        return null;
    }
}

if (!function_exists('estimate_retriever_similarity')) {
    /**
     * امتیاز شباهت وزنی (۰..۱۰۰) بین کوئری و یک ردیف + ریزاجزا + دلایل قابل‌توضیح.
     *
     * نرمال‌سازی صحیح نبود ویژگی: هر جزئی که داده‌اش در هر دو طرف موجود نباشد، از
     * صورت و مخرج حذف می‌شود (وزن مخرج فقط برای اجزای «قابل‌مقایسه» جمع می‌شود).
     *
     * @param array<string,mixed> $query خروجی estimate_retriever_normalize_input
     * @param array<string,mixed> $row   ردیف listings_norm
     * @param array<string,float>|null $weights
     * @return array{score:float,parts:array<string,float>,reasons:array<int,string>}
     */
    function estimate_retriever_similarity(array $query, array $row, ?array $weights = null): array
    {
        $w = $weights ?? estimate_retriever_weights();
        $parts = [];
        $reasons = [];
        $num = 0.0;
        $den = 0.0;

        // ── برند (۲۵٪) ──
        $qb = (string) ($query['brand'] ?? '');
        $lb = (string) ($row['brand'] ?? '');
        if ($qb !== '' && $lb !== '') {
            $p = ($qb === $lb) ? 1.0 : 0.0;
            $parts['brand'] = $p;
            $num += ($w['brand'] ?? 0.0) * $p;
            $den += ($w['brand'] ?? 0.0);
            $reasons[] = $p > 0 ? ('برند یکسان (' . $lb . ')') : ('برند متفاوت (' . $qb . ' ≠ ' . $lb . ')');
        }

        // ── مدل (۳۵٪) — مهم‌ترین معیار ──
        $qKey = (string) ($query['canonical_model_key'] ?? '');
        $lKey = (string) ($row['canonical_model_key'] ?? '');
        if ($qKey !== '' && $lKey !== '') {
            if ($qKey === $lKey) {
                $p = 1.0;
                $reasons[] = 'مدل دقیق';
            } else {
                $qText = (string) ($query['model'] ?? '') !== '' ? (string) $query['model'] : $qKey;
                $lText = (string) ($row['model'] ?? '') !== '' ? (string) $row['model'] : $lKey;
                $p = estimate_dup_title_similarity($qText, $lText);
                $reasons[] = 'مدل نزدیک (شباهت ' . round($p * 100) . '٪)';
            }
            $parts['model'] = $p;
            $num += ($w['model'] ?? 0.0) * $p;
            $den += ($w['model'] ?? 0.0);
        }

        // ── حافظه (۱۵٪) ──
        $qs = $query['storage_gb'] ?? null;
        $ls = $row['storage_gb'] ?? null;
        if ($qs !== null && $ls !== null) {
            $p = ((int) $qs === (int) $ls) ? 1.0 : 0.0;
            $parts['storage'] = $p;
            $num += ($w['storage'] ?? 0.0) * $p;
            $den += ($w['storage'] ?? 0.0);
            $reasons[] = $p > 0
                ? ('حافظه یکسان (' . $qs . 'GB)')
                : ('حافظه متفاوت (' . $qs . 'GB ≠ ' . $ls . 'GB)');
        }

        // ── وضعیت (۱۰٪) — نزدیکی بر پایه‌ی ترتیب شدت ──
        $qc = $query['condition'] ?? null;
        $lc = $row['condition'] ?? null;
        $order = estimate_retriever_condition_order();
        if ($qc !== null && $lc !== null && isset($order[$qc]) && isset($order[$lc])) {
            $maxIdx = $order === [] ? 1 : max(1, max(array_values($order)));
            $p = 1.0 - (abs($order[$qc] - $order[$lc]) / $maxIdx);
            $parts['condition'] = $p;
            $num += ($w['condition'] ?? 0.0) * $p;
            $den += ($w['condition'] ?? 0.0);
            $reasons[] = ((int) $order[$qc] === (int) $order[$lc])
                ? ('وضعیت یکسان (' . $qc . ')')
                : ('وضعیت نزدیک (' . $qc . ' ↔ ' . $lc . ')');
        }

        // ── سایر مشخصات: ویژگی‌های config زیردسته، وگرنه باتری+RAM (دیجیتال) ──
        $otherParts = [];
        $sub = (string) ($query['subcategory'] ?? '');
        $cat = (string) ($query['category'] ?? '');
        $simFeatures = [];
        if ($sub !== '' && function_exists('swaapin_estimate_subcategory_cfg')) {
            $rawSim = swaapin_estimate_subcategory_cfg($sub, 'similarity_features', []);
            $simFeatures = is_array($rawSim) ? $rawSim : [];
        }
        $qFeat = (isset($query['features']) && is_array($query['features'])) ? $query['features'] : [];
        $rowFeat = estimate_retriever_features($row);

        if ($simFeatures !== []) {
            foreach ($simFeatures as $spec) {
                if (!is_array($spec) || !isset($spec['field'])) {
                    continue;
                }
                $field = (string) $spec['field'];
                $qv = $qFeat[$field] ?? ($query[$field] ?? null);
                $lv = $rowFeat[$field] ?? ($row[$field] ?? null);
                if ($qv === null || $qv === '' || $lv === null || $lv === '') {
                    continue;
                }
                $mode = (string) ($spec['mode'] ?? 'exact');
                if ($mode === 'proximity' && is_numeric($qv) && is_numeric($lv)) {
                    $span = (float) ($spec['span'] ?? 0);
                    if ($span <= 0) {
                        continue;
                    }
                    $p = max(0.0, 1.0 - (abs((float) $qv - (float) $lv) / $span));
                } else {
                    $p = (mb_strtolower(trim((string) $qv)) === mb_strtolower(trim((string) $lv))) ? 1.0 : 0.0;
                }
                $otherParts[] = $p;
                $reasons[] = ($p >= 1.0 ? 'تطابق ' : 'نزدیکی ') . $field . ' (' . round($p * 100) . '٪)';
            }
        } elseif (function_exists('estimate_features_match_score') && $cat !== '' && $cat !== 'digital') {
            $fMatch = estimate_features_match_score($cat, array_merge($query, $qFeat), array_merge($row, $rowFeat));
            $p = (float) ($fMatch['score'] ?? 0.0);
            $otherParts[] = $p;
            foreach ((array) ($fMatch['matches'] ?? []) as $gn => $gs) {
                if ((float) $gs > 0) {
                    $reasons[] = 'تطابق گروه ' . $gn . ' (' . round((float) $gs * 100) . '٪)';
                }
            }
        } else {
            $qbatt = $query['battery_health'] ?? null;
            $lbatt = estimate_retriever_row_battery($row);
            if ($qbatt !== null && $lbatt !== null) {
                $p = 1.0 - (abs((int) $qbatt - (int) $lbatt) / 100.0);
                $otherParts[] = $p;
                $reasons[] = 'سلامت باتری نزدیک (' . $qbatt . '٪ ↔ ' . $lbatt . '٪)';
            }
            $qram = $query['ram_gb'] ?? null;
            $lram = isset($row['ram_gb']) && is_numeric($row['ram_gb']) ? (int) $row['ram_gb'] : null;
            if ($qram !== null && $lram !== null) {
                $p = ((int) $qram === (int) $lram) ? 1.0 : 0.0;
                $otherParts[] = $p;
                $reasons[] = ((int) $qram === (int) $lram) ? ('RAM یکسان (' . $qram . ')') : ('RAM متفاوت (' . $qram . ' ≠ ' . $lram . ')');
            }
        }
        if ($otherParts !== []) {
            $p = array_sum($otherParts) / count($otherParts);
            $parts['other'] = $p;
            $num += ($w['other'] ?? 0.0) * $p;
            $den += ($w['other'] ?? 0.0);
        }

        $score = $den > 0.0 ? ($num / $den) * 100.0 : 0.0;
        return [
            'score'   => (float) round(max(0.0, min(100.0, $score)), 2),
            'parts'   => $parts,
            'reasons' => $reasons,
        ];
    }
}

// ─────────────────────────── تشخیص تکراری (dedupe) ──────────────────────────

if (!function_exists('estimate_retriever_dedupe')) {
    /**
     * حذف «تکرار واقعی» از میان ردیف‌های امتیازدار (بدون حذف آگهی‌های مستقل مشابه).
     *
     * منطق: گروه‌بندی بر پایه‌ی cross_dup_key؛ در هر گروه و در همان منبع:
     *   - source_id یکسان → همان آگهی (تکرار)
     *   - شباهت عنوان ≥ آستانه → repost (تکرار)
     * در هر جفت، آن ردیفی که امتیاز شباهت کمتری دارد حذف می‌شود.
     *
     * @param list<array{row:array<string,mixed>,similarity:array<string,mixed>}> $scored
     * @return array{kept:list<array<string,mixed>>,dropped:int,drop_reasons:list<string>}
     */
    function estimate_retriever_dedupe(array $scored, ?float $threshold = null): array
    {
        $threshold = $threshold ?? (float) estimate_retriever_cfg('dedupe_title_sim', 0.90);

        $kept = [];
        $groups = [];
        foreach ($scored as $i => $s) {
            $k = (string) ($s['row']['cross_dup_key'] ?? '');
            if ($k === '') {
                $kept[$i] = $s; // بدون کلید محتوایی → مستقل
                continue;
            }
            $groups[$k][] = $i;
        }

        $drop = [];
        $dropReasons = [];
        foreach ($groups as $k => $idxs) {
            if (count($idxs) < 2) {
                continue;
            }
            $bySource = [];
            foreach ($idxs as $i) {
                $bySource[(string) ($scored[$i]['row']['source'] ?? '')][] = $i;
            }
            foreach ($bySource as $src => $list) {
                $n = count($list);
                for ($a = 0; $a < $n; $a++) {
                    for ($b = $a + 1; $b < $n; $b++) {
                        $ia = $list[$a];
                        $ib = $list[$b];
                        if (isset($drop[$ia]) && isset($drop[$ib])) {
                            continue;
                        }
                        $sa = (string) ($scored[$ia]['row']['source_id'] ?? '');
                        $sb = (string) ($scored[$ib]['row']['source_id'] ?? '');
                        $ta = (string) ($scored[$ia]['row']['title_norm'] ?? '');
                        $tb = (string) ($scored[$ib]['row']['title_norm'] ?? '');
                        $isDup = ($sa !== '' && $sa === $sb)
                            || ($ta !== '' && ($ta === $tb || estimate_dup_title_similarity($ta, $tb) >= $threshold));
                        if (!$isDup) {
                            continue;
                        }
                        $simA = (float) ($scored[$ia]['similarity']['score'] ?? 0.0);
                        $simB = (float) ($scored[$ib]['similarity']['score'] ?? 0.0);
                        $victim = ($simB <= $simA) ? $ib : $ia;
                        $drop[$victim] = true;
                        $dropReasons[] = 'تکرار: raw_id ' . (string) ($scored[$victim]['row']['raw_id'] ?? '?')
                            . ' (منبع ' . $src . ')' . ($sa !== '' && $sa === $sb ? ' [same source_id]' : ' [title~]');
                    }
                }
            }
        }

        foreach ($scored as $i => $s) {
            if (!isset($drop[$i])) {
                $kept[$i] = $s;
            }
        }
        ksort($kept);
        return [
            'kept'         => array_values($kept),
            'dropped'      => count($drop),
            'drop_reasons' => $dropReasons,
        ];
    }
}

// ────────────────────────────── پردازش هر سطح ──────────────────────────────

if (!function_exists('estimate_retriever_process_level')) {
    /**
     * اعمال فیلترهای اجباری + امتیازدهی + دروازه‌ی سطح + dedupe روی ردیف‌های یک سطح.
     * «خالص» (بدون DB).
     *
     * @param array<string,mixed> $query
     * @param list<array<string,mixed>> $rows
     * @return array{level:int,kept:list<array<string,mixed>>,rejected:list<array<string,string>>,stats:array<string,int|float|string>}
     */
    function estimate_retriever_process_level(array $query, array $rows, int $level): array
    {
        $weights = estimate_retriever_weights();
        $minModelL3 = (float) estimate_retriever_cfg('min_model_similarity_l3', 0.34);
        $minBroad   = (float) estimate_retriever_cfg('min_similarity_broad', 30.0);

        $scored = [];
        $rejected = [];
        $gateDropped = 0;

        foreach ($rows as $r) {
            $mc = estimate_retriever_mandatory_check($r, (string) ($query['subcategory'] ?? ''));
            if (!$mc['ok']) {
                $rejected[] = ['raw_id' => (string) ($r['raw_id'] ?? '?'), 'reason' => $mc['reason']];
                continue;
            }
            $sim = estimate_retriever_similarity($query, $r, $weights);

            // دروازه‌ی سطح: جلوگیری از ورود «مدل نامرتبط» به سطوح گسترده.
            if ($level === 3) {
                $m = (float) ($sim['parts']['model'] ?? 0.0);
                if ($m < $minModelL3) {
                    $gateDropped++;
                    continue;
                }
            } elseif ($level === 4 && $sim['score'] < $minBroad) {
                $gateDropped++;
                continue;
            }

            $scored[] = ['row' => $r, 'similarity' => $sim];
        }

        $dedup = estimate_retriever_dedupe($scored);

        // ترتیب: امتیاز شباهت ↓ سپس کیفیت داده ↓ سپس تازگی ↓
        $kept = $dedup['kept'];
        usort($kept, static function (array $a, array $b): int {
            $sa = (float) ($a['similarity']['score'] ?? 0.0);
            $sb = (float) ($b['similarity']['score'] ?? 0.0);
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            $qa = (float) ($a['row']['data_quality_score'] ?? 0.0);
            $qb = (float) ($b['row']['data_quality_score'] ?? 0.0);
            if ($qa !== $qb) {
                return $qb <=> $qa;
            }
            return strcmp((string) ($b['row']['posted_at'] ?? ''), (string) ($a['row']['posted_at'] ?? ''));
        });

        return [
            'level'    => $level,
            'kept'     => $kept,
            'rejected' => $rejected,
            'stats'    => [
                'fetched'       => count($rows),
                'rejected'      => count($rejected),
                'gate_dropped'  => $gateDropped,
                'dedup_dropped' => $dedup['dropped'],
                'kept'          => count($kept),
            ],
        ];
    }
}

// ─────────────────────────── ساخت و واکشی کوئری ───────────────────────────

if (!function_exists('estimate_retriever_levels')) {
    /**
     * سطوح fallback قابل‌اجرا برای یک کوئری (بر پایه‌ی داده‌ی موجود).
     *
     * @param array<string,mixed> $query
     * @return list<int>
     */
    function estimate_retriever_levels(array $query): array
    {
        $levels = [];
        if (($query['canonical_model_key'] ?? '') !== '' && ($query['storage_gb'] ?? null) !== null) {
            $levels[] = 1;
        }
        if (($query['canonical_model_key'] ?? '') !== '') {
            $levels[] = 2;
        }
        if (($query['brand'] ?? '') !== '') {
            $levels[] = 3;
        }
        if (($query['subcategory'] ?? '') !== '') {
            $levels[] = 4;
        }
        return $levels;
    }
}

if (!function_exists('estimate_retriever_level_name')) {
    /** نام توصیفی سطح fallback (برای توضیح‌پذیری). */
    function estimate_retriever_level_name(int $level): string
    {
        return match ($level) {
            1 => 'برند+مدل+حافظه (دقیق)',
            2 => 'برند+مدل (بدون قید حافظه)',
            3 => 'هم‌برند، مدل نزدیک',
            4 => 'مدل نزدیک/جایگزین در زیردسته',
            default => 'سطح ناشناس',
        };
    }
}

if (!function_exists('estimate_retriever_select_columns')) {
    /** ستون‌های لازم برای واکشی و امتیازدهی. @return list<string> */
    function estimate_retriever_select_columns(): array
    {
        return [
            '`raw_id`', '`source`', '`source_id`', '`brand`', '`model`', '`canonical_model_key`',
            '`storage_gb`', '`ram_gb`', '`condition`', '`data_quality_score`', '`price_toman`',
            '`price_flag`', '`posted_at`', '`scraped_at`', '`features_json`', '`item_type`',
            '`include_in_stats`', '`excluded_reason`', '`cross_dup_key`', '`dedup_key`', '`title_norm`',
        ];
    }
}

if (!function_exists('estimate_retriever_build_sql')) {
    /**
     * ساخت کوئری پارامتریک یک سطح (بدون اجرا). ورود از Index ×idx_scp
     * (subcategory, item_type, canonical_model_key) گرفته می‌شود.
     *
     * @param array<string,mixed> $query
     * @return array{sql:string,params:array<string,mixed>,level:int}
     */
    function estimate_retriever_build_sql(array $query, int $level, int $limit): array
    {
        $mand = estimate_retriever_cfg('mandatory', []);
        $mand = is_array($mand) ? $mand : [];
        $sub = (string) ($query['subcategory'] ?? '');
        // نوع آیتمِ اصلی از config همان زیردسته (پشتیبان: مقدار پیش‌فرض).
        $reqType = swaapin_estimate_subcategory_item_type($sub);
        if ($reqType === '') {
            $reqType = (string) ($mand['required_item_type'] ?? '');
        }
        $reqFlag = (string) ($mand['require_price_flag'] ?? 'ok');

        // شرط‌های مشترک — هماهنگ با Index و فیلترهای اجباری.
        $where = [
            '`subcategory` = :sub',
            '`include_in_stats` = 1',
            '`price_flag` = :pflag',
            '`price_toman` IS NOT NULL',
            '`price_toman` > 0',
        ];
        $requireModel = true;
        if ($sub !== '' && function_exists('swaapin_estimate_subcategory_cfg')) {
            $requireModel = (bool) swaapin_estimate_subcategory_cfg($sub, 'require_canonical_model', true);
        }
        if ($requireModel) {
            $where[] = "`canonical_model_key` <> ''";
        }
        $params = [':sub' => $sub, ':pflag' => $reqFlag];
        if ($reqType !== '') {
            $where[] = '`item_type` = :itype';
            $params[':itype'] = $reqType;
        }

        if ($level === 1) {
            $where[] = '`canonical_model_key` = :cmk';
            $where[] = '`storage_gb` = :stor';
            $params[':cmk'] = (string) ($query['canonical_model_key'] ?? '');
            $params[':stor'] = (int) ($query['storage_gb'] ?? 0);
        } elseif ($level === 2) {
            $where[] = '`canonical_model_key` = :cmk';
            $params[':cmk'] = (string) ($query['canonical_model_key'] ?? '');
        } elseif ($level === 3) {
            // پیشوند «brand|%» — روی Index به‌صورت prefix scan کار می‌کند.
            $where[] = '`canonical_model_key` LIKE :cmkprefix';
            $params[':cmkprefix'] = estimate_text_slug((string) ($query['brand'] ?? '')) . '|%';
        }
        // سطح ۴: فقط subcategory + item_type (بدون قید مدل) — همچنان index-assisted.

        $limit = max(1, $limit);
        $sql = 'SELECT ' . implode(', ', estimate_retriever_select_columns())
            . ' FROM `listings_norm`'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY `data_quality_score` DESC, COALESCE(`posted_at`,`scraped_at`) DESC'
            . ' LIMIT ' . $limit;

        return ['sql' => $sql, 'params' => $params, 'level' => $level];
    }
}

if (!function_exists('estimate_retriever_fetch_level')) {
    /**
     * اجرای کوئری یک سطح روی PDO (فقط SELECT). فقط همین تابع به DB وصل می‌شود.
     *
     * @param array<string,mixed> $query
     * @return list<array<string,mixed>>
     */
    function estimate_retriever_fetch_level(PDO $pdo, array $query, int $level, int $limit): array
    {
        $built = estimate_retriever_build_sql($query, $level, $limit);
        $stmt = $pdo->prepare($built['sql']);
        $stmt->execute($built['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }
}

// ─────────────────────────────── هماهنگ‌کننده ──────────────────────────────

if (!function_exists('estimate_retriever_search_with')) {
    /**
     * هسته‌ی هماهنگ‌کننده‌ی fallback — «خالص»: واکشی از طریق $fetcher انجام می‌شود
     * (نه مستقیم DB). بنابراین با fetcher جعلی در تست کاملاً قابل‌آزمایش است.
     *
     * @param array<string,mixed> $input ورودی خام Retriever
     * @param callable(int $level,int $limit):list<array<string,mixed>> $fetcher
     * @param array<string,mixed> $opts {min_results?:int, final?:int, per_level?:int}
     * @return array<string,mixed>
     */
    function estimate_retriever_search_with(array $input, callable $fetcher, array $opts = []): array
    {
        $started = microtime(true);
        $query = estimate_retriever_normalize_input($input);
        $mand = estimate_retriever_cfg('mandatory', []);
        $mand = is_array($mand) ? $mand : [];

        $perLevel   = max(1, (int) ($opts['per_level'] ?? estimate_retriever_cfg('limits.per_level', 200)));
        $finalLimit = max(1, (int) ($opts['final'] ?? estimate_retriever_cfg('limits.final', 50)));
        $minResults = max(1, (int) ($opts['min_results'] ?? estimate_retriever_cfg('min_results', 1)));

        $log = [
            'criteria' => [
                'subcategory'         => $query['subcategory'],
                'brand'               => $query['brand'],
                'model'               => $query['model'],
                'canonical_model_key' => $query['canonical_model_key'],
                'storage_gb'          => $query['storage_gb'],
                'condition'           => $query['condition'],
                'battery_health'      => $query['battery_health'],
            ],
            'filters' => [
                'include_in_stats' => 1,
                'price_flag'       => (string) ($mand['require_price_flag'] ?? 'ok'),
                'item_type'        => swaapin_estimate_subcategory_item_type((string) ($query['subcategory'] ?? '')),
                'excluded_reason'  => '',
                'dedupe'           => 'cross_dup_key + same source_id/title~',
            ],
            'levels'   => [],
            'total_fetched' => 0,
        ];

        // ورودی نامعتبر → خروجی ناکافی (بدون کوئری).
        $canSearch = ($query['subcategory'] ?? '') !== '';
        $levels = $canSearch ? estimate_retriever_levels($query) : [];

        $chosen = [];
        $levelUsed = null;
        $perLevelCounts = [];

        if ($canSearch && $levels === []) {
            // نه مدل داریم نه برند — فقط سطح ۴ ممکن است؛ اگر نیامد یعنی ورودی کم است.
            $levels = [$query['canonical_model_key'] !== '' ? 2 : 4];
        }

        foreach ($levels as $lvl) {
            $fetched = [];
            try {
                $fetched = $fetcher($lvl, $perLevel);
            } catch (Throwable $e) {
                $log['levels'][] = [
                    'level' => $lvl, 'name' => estimate_retriever_level_name($lvl),
                    'fetched' => 0, 'error' => $e->getMessage(), 'kept' => 0,
                ];
                continue;
            }
            $log['total_fetched'] += count($fetched);

            $processed = estimate_retriever_process_level($query, $fetched, $lvl);
            $perLevelCounts[$lvl] = $processed['stats']['kept'];

            $log['levels'][] = [
                'level'    => $lvl,
                'name'     => estimate_retriever_level_name($lvl),
                'fetched'  => $processed['stats']['fetched'],
                'rejected' => $processed['stats']['rejected'],
                'gate_dropped'  => $processed['stats']['gate_dropped'],
                'dedup_dropped' => $processed['stats']['dedup_dropped'],
                'kept'     => $processed['stats']['kept'],
                'sample_rejections' => array_slice($processed['rejected'], 0, 5),
            ];

            if ($processed['kept'] !== [] && $chosen === []) {
                // بهترین تلاش: اولین سطحِ ناتهی (پایین‌ترین سطح) نگه داشته می‌شود.
                $chosen = $processed['kept'];
                $levelUsed = $lvl;
            }
            if (count($processed['kept']) >= $minResults) {
                $chosen = $processed['kept'];
                $levelUsed = $lvl;
                break; // سطح کافی → توقف (کارایی)
            }
        }

        // بُرش نهایی + نگاشت خروجی ساختاریافته.
        $results = [];
        $simSum = 0.0;
        $dqsSum = 0.0;
        $publishedList = [];
        foreach ($chosen as $item) {
            if (count($results) >= $finalLimit) {
                break;
            }
            $row = $item['row'];
            $sim = $item['similarity'];
            $dqs = (float) ($row['data_quality_score'] ?? 0.0);
            $published = (string) ($row['posted_at'] ?? ($row['scraped_at'] ?? ''));
            $rowFeat = estimate_retriever_features($row);
            $results[] = [
                'raw_id'           => (string) ($row['raw_id'] ?? ''),
                'brand'            => (string) ($row['brand'] ?? ''),
                'model'            => (string) ($row['model'] ?? ''),
                'storage_gb'       => isset($row['storage_gb']) && $row['storage_gb'] !== null ? (int) $row['storage_gb'] : null,
                'condition'        => (string) ($row['condition'] ?? ''),
                'city'             => (string) ($row['city'] ?? ($rowFeat['city'] ?? '')),
                'price'            => isset($row['price_toman']) ? (int) $row['price_toman'] : null,
                'source'           => (string) ($row['source'] ?? 'swaapin'),
                'published_at'     => $published !== '' ? substr($published, 0, 10) : '',
                'dqs'              => round($dqs, 3),
                'similarity_score' => (float) ($sim['score'] ?? 0.0),
                'match_level'      => $levelUsed,
                'match_reasons'    => (array) ($sim['reasons'] ?? []),
                'features_json'    => $rowFeat,
                'features'         => $rowFeat,
            ];
            $simSum += (float) ($sim['score'] ?? 0.0);
            $dqsSum += $dqs;
            if ($published !== '') {
                $publishedList[] = $published;
            }
        }

        $count = count($results);
        $insufficient = '';
        if ($count === 0) {
            if ($log['total_fetched'] === 0) {
                $insufficient = 'no_candidates'; // اصلاً ردیفی از فیلترهای اجباری عبور نکرد
            } else {
                $insufficient = 'no_match'; // ردیف بود ولی همه رد/گیت شدند
            }
            if (!$canSearch) {
                $insufficient = 'invalid_input';
            }
        } elseif ($count < $minResults) {
            $insufficient = 'few_samples';
        }

        return [
            'query'               => $query,
            'level_used'          => $levelUsed,
            'level_used_name'     => $levelUsed !== null ? estimate_retriever_level_name($levelUsed) : '',
            'insufficient_reason' => $insufficient,
            'results'             => $results,
            'summary'             => [
                'count'            => $count,
                'per_level_counts' => $perLevelCounts,
                'avg_dqs'          => $count > 0 ? round($dqsSum / $count, 3) : 0.0,
                'avg_similarity'   => $count > 0 ? round($simSum / $count, 2) : 0.0,
            ],
            'log'                 => $log + ['elapsed_ms' => round((microtime(true) - $started) * 1000, 2)],
        ];
    }
}

if (!function_exists('estimate_retriever_search')) {
    /**
     * جست‌وجوی کامل روی دیتابیس (حالت تولید). فقط SELECT؛ LIMIT در هر سطح.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $opts {min_results?, final?, per_level?, pdo?}
     * @return array<string,mixed>
     */
    function estimate_retriever_search(array $input, array $opts = []): array
    {
        $pdo = $opts['pdo'] ?? null;
        if (!$pdo instanceof PDO) {
            if (!function_exists('market_db_pdo')) {
                require_once dirname(__DIR__, 2) . '/market/db.php';
            }
            $pdo = market_db_pdo();
        }

        $fetcher = static function (int $level, int $limit) use ($pdo, $input): array {
            $query = estimate_retriever_normalize_input($input);
            return estimate_retriever_fetch_level($pdo, $query, $level, $limit);
        };

        return estimate_retriever_search_with($input, $fetcher, $opts);
    }
}
