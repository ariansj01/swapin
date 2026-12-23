<?php
/**
 * سواپین — هسته‌ی موتور تخمین: External Fetch (مرحله ۴).
 *
 * هدف: وقتی «داده‌ی داخلی کافی نیست» (خروجی Data Sufficiency)، با یک Adapter خارجی
 * (پیش‌فرض: برچین/دیوار) داده‌ی مکمل بگیرد، آن را اعتبارسنجی/نرمال‌سازی/پاک‌سازی کند و در
 * اختیار موتور قیمت بگذارد — بدون نوشتن هیچ داده‌ای روی DB اصلی.
 *
 * اصول (spec مرحله ۴):
 *   - اگر داده‌ی داخلی کافی باشد، هیچ درخواست خارجی ارسال نمی‌شود.
 *   - داده‌ی خارجی هیچ‌گاه مستقیماً وارد market_comps یا listings_norm نمی‌شود؛ فقط Cache
 *     مستقل + ساختار موقت در حافظه.
 *   - اگر منبع خارجی در دسترس نبود یا داده‌ی معتبر نداد، وضعیت همان insufficient/low_confidence
 *     می‌ماند؛ هیچ قیمت/داده‌ی ساختگی ساخته نمی‌شود.
 *   - معماری Multi-Category: هسته ← Adapter؛ افزودن منبع جدید نیازی به تغییر هسته ندارد.
 *
 * جریان:
 *   ۱) Data Sufficiency روی خروجی Retriever
 *   ۲) اگر sufficient → پایان (بدون شبکه)
 *   ۳) اگر enabled و Adapter موجود بود → Cache → Rate Limit → Adapter->fetch
 *   ۴) کنترل کیفیت (قیمت/نوع/تازگی/آگهی چند-مدلی) + Dedup
 *   ۵) نرمال‌سازی با ماژول زیردسته + پردازش با منطق Retriever (امتیاز/گیت)
 *   ۶) ادغام با نتایج داخلی + ارزیابی مجدد کفایت
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/text.php';
require_once __DIR__ . '/quality.php';
require_once __DIR__ . '/sufficiency.php';
require_once __DIR__ . '/retriever.php';
require_once __DIR__ . '/module.php';
require_once __DIR__ . '/../adapters/adapter.php';

// ─────────────────────────────── خواندن config ───────────────────────────────

if (!function_exists('estimate_external_cfg')) {
    /** خواندن یک مسیر تنظیمات External Fetch (زیر core.external). */
    function estimate_external_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.external.' . $key, $default);
    }
}

if (!function_exists('estimate_external_quality_cfg')) {
    /** @return array<string,mixed> */
    function estimate_external_quality_cfg(): array
    {
        $q = estimate_external_cfg('quality', []);
        return is_array($q) ? $q : [];
    }
}

// ─────────────────────────────── مراتب وضعیت ────────────────────────────────

if (!function_exists('estimate_external_status_rank')) {
    /** رتبه‌ی محافظه‌کاری وضعیت: sufficient > low_confidence > insufficient. */
    function estimate_external_status_rank(string $status): int
    {
        return match ($status) {
            'sufficient'     => 2,
            'low_confidence' => 1,
            default          => 0, // insufficient / ناشناس
        };
    }
}

if (!function_exists('estimate_external_worse_status')) {
    /** محافظه‌کارانه‌ترین وضعیت بین دو وضعیت. */
    function estimate_external_worse_status(string $a, string $b): string
    {
        return estimate_external_status_rank($a) <= estimate_external_status_rank($b) ? $a : $b;
    }
}

// ───────────────────────────────── کش مستقل ─────────────────────────────────

if (!function_exists('estimate_external_cache_dir')) {
    /**
     * مسیر پوشه‌ی Cache داده‌ی خارجی (مستقل از DB). قابل‌override با opts['cache_dir'].
     * مسیر نسبی از «ریشه‌ی پروژه» حل می‌شود.
     */
    function estimate_external_cache_dir(array $opts = []): string
    {
        $dir = isset($opts['cache_dir']) && $opts['cache_dir'] !== ''
            ? (string) $opts['cache_dir']
            : (string) estimate_external_cfg('cache_dir', 'storage/market_external_cache');
        $dir = trim($dir);
        if ($dir === '') {
            return '';
        }
        if (preg_match('#^([A-Za-z]:[\\\\/]|/|\\\\\\\\)#', $dir) !== 1) {
            // نسبی → نسبت به ریشه‌ی پروژه (includes/estimate/core → up 3)
            $dir = dirname(__DIR__, 3) . '/' . ltrim($dir, '/\\');
        }
        return rtrim(str_replace('\\', '/', $dir), '/');
    }
}

if (!function_exists('estimate_external_cache_key')) {
    /** کلید یکتای Cache برای یک درخواست خارجی مشخص. */
    function estimate_external_cache_key(array $ctx, string $adapter, string $source): string
    {
        $payload = [
            'adapter'          => $adapter,
            'source'           => $source,
            'category'         => (string) ($ctx['category'] ?? ''),
            // category_slug: اسلاگ دسته‌ی همان منبع (برای تفکیک کش بین منابع با نگاشت متفاوت).
            'category_slug'    => (string) ($ctx['category_slug'] ?? ($ctx['barchin_category'] ?? '')),
            'barchin_category' => (string) ($ctx['barchin_category'] ?? ''),
            'cities'           => array_values((array) ($ctx['cities'] ?? [])),
            'search_query'     => (string) ($ctx['search_query'] ?? ''),
            'max_items'        => (int) ($ctx['max_items'] ?? 0),
        ];
        return sha1((string) json_encode($payload, JSON_UNESCAPED_UNICODE));
    }
}

if (!function_exists('estimate_external_cache_read')) {
    /**
     * خواندن Cache (اگر تازه باشد). تازه = age ≤ ttl.
     *
     * @return array<string,mixed>|null
     */
    function estimate_external_cache_read(string $key, int $ttl, array $opts = []): ?array
    {
        $dir = estimate_external_cache_dir($opts);
        if ($dir === '') {
            return null;
        }
        $f = $dir . '/' . $key . '.json';
        if (!is_file($f)) {
            return null;
        }
        $j = json_decode((string) @file_get_contents($f), true);
        if (!is_array($j) || !isset($j['cached_at']) || !isset($j['items']) || !is_array($j['items'])) {
            return null;
        }
        if ($ttl <= 0 || (time() - (int) $j['cached_at']) > $ttl) {
            return null;
        }
        return $j;
    }
}

if (!function_exists('estimate_external_cache_write')) {
    /** نوشتن نتیجه‌ی خارجی در Cache مستقل (نه DB). */
    function estimate_external_cache_write(string $key, array $items, array $meta, array $opts = []): bool
    {
        $dir = estimate_external_cache_dir($opts);
        if ($dir === '') {
            return false;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $data = [
            'cached_at' => time(),
            'meta'      => $meta,
            'items'     => array_values($items),
        ];
        return @file_put_contents($f = $dir . '/' . $key . '.json', (string) json_encode($data, JSON_UNESCAPED_UNICODE)) !== false;
    }
}

// ────────────────────────────── محدودیت نرخ ──────────────────────────────

if (!function_exists('estimate_external_ratelimit_file')) {
    function estimate_external_ratelimit_file(array $opts = []): string
    {
        $dir = estimate_external_cache_dir($opts);
        return $dir === '' ? '' : $dir . '/_ratelimit.json';
    }
}

if (!function_exists('estimate_external_ratelimit_check')) {
    /**
     * بررسی مجاز بودن یک درخواست جدید بر پایه‌ی پنجره‌ی زمانی + فاصله‌ی حداقل.
     *
     * @return array{allowed:bool,reason:string,recent:int}
     */
    function estimate_external_ratelimit_check(int $nowTs, array $opts = []): array
    {
        $rl = estimate_external_cfg('rate_limit', []);
        $rl = is_array($rl) ? $rl : [];
        $maxReq      = (int) ($rl['max_requests'] ?? 5);
        $window      = max(1, (int) ($rl['window_seconds'] ?? 3600));
        $minInterval = (int) ($rl['min_interval_seconds'] ?? 30);

        $file = estimate_external_ratelimit_file($opts);
        if ($file === '' || !is_file($file)) {
            return ['allowed' => true, 'reason' => '', 'recent' => 0];
        }
        $j = json_decode((string) @file_get_contents($file), true);
        $stamps = (is_array($j) && isset($j['stamps']) && is_array($j['stamps'])) ? array_map('intval', $j['stamps']) : [];
        $stamps = array_values(array_filter($stamps, static fn (int $t): bool => ($nowTs - $t) < $window));

        if ($maxReq > 0 && count($stamps) >= $maxReq) {
            return ['allowed' => false, 'reason' => 'rate_window_exceeded', 'recent' => count($stamps)];
        }
        $last = $stamps === [] ? 0 : max($stamps);
        if ($minInterval > 0 && $last > 0 && ($nowTs - $last) < $minInterval) {
            return ['allowed' => false, 'reason' => 'rate_min_interval', 'recent' => count($stamps)];
        }
        return ['allowed' => true, 'reason' => '', 'recent' => count($stamps)];
    }
}

if (!function_exists('estimate_external_ratelimit_record')) {
    /** ثبت زمان یک درخواست (پنجره)، برای کنترل نرخ در فراخوانی‌های بعدی. */
    function estimate_external_ratelimit_record(int $nowTs, array $opts = []): void
    {
        $file = estimate_external_ratelimit_file($opts);
        if ($file === '') {
            return;
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $window = max(1, (int) estimate_external_cfg('rate_limit.window_seconds', 3600));
        $stamps = [];
        if (is_file($file)) {
            $j = json_decode((string) @file_get_contents($file), true);
            if (is_array($j) && isset($j['stamps']) && is_array($j['stamps'])) {
                $stamps = array_map('intval', $j['stamps']);
            }
        }
        $stamps = array_values(array_filter($stamps, static fn (int $t): bool => ($nowTs - $t) < $window));
        $stamps[] = $nowTs;
        @file_put_contents($file, (string) json_encode(['stamps' => $stamps], JSON_UNESCAPED_UNICODE));
    }
}

// ───────────────────────── کنترل کیفیت داده‌ی خارجی ─────────────────────────

if (!function_exists('estimate_external_price_toman')) {
    /**
     * قیمت آیتم خارجی → تومان. اگر واحد ریال بود تقسیم بر ۱۰ می‌شود.
     * غیرعددی/منفی/صفر → null. (هیچ حدسی زده نمی‌شود.)
     */
    function estimate_external_price_toman(array $item): ?int
    {
        $p = $item['price'] ?? null;
        if ($p === null || $p === '' || $p === false || !is_numeric($p)) {
            return null;
        }
        $v = (float) $p;
        if ($v <= 0) {
            return null;
        }
        $cur = estimate_text_normalize((string) ($item['currency'] ?? ''));
        $rial = in_array($cur, ['rial', 'irr', 'ریال'], true);
        if ($rial) {
            $v = $v / 10.0;
        }
        return (int) round($v);
    }
}

if (!function_exists('estimate_external_is_aggregator')) {
    /** تشخیص آگهی چند-مدلی (فروشگاهی) — از تابع مشترک laye market استفاده می‌کند. */
    function estimate_external_is_aggregator(string $title): bool
    {
        if (!function_exists('market_is_aggregator_title')) {
            require_once dirname(__DIR__, 2) . '/market/db.php';
        }
        return market_is_aggregator_title($title);
    }
}

if (!function_exists('estimate_external_item_decision')) {
    /**
     * تصمیم درباره‌ی پذیرش یک آیتم خارجی (کنترل کیفیت — spec بخش ۴).
     *
     * @param array<string,mixed> $item شکل مشترک آیتم خارجی
     * @return array{accept:bool,reason:string,price_toman:?int,age_days:?int}
     */
    function estimate_external_item_decision(array $item, int $nowTs): array
    {
        $qc = estimate_external_quality_cfg();

        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            return ['accept' => false, 'reason' => 'empty_title', 'price_toman' => null, 'age_days' => null];
        }
        if (trim((string) ($item['ad_id'] ?? '')) === '') {
            return ['accept' => false, 'reason' => 'no_id', 'price_toman' => null, 'age_days' => null];
        }

        // آگهی چند-مدلی (فروشگاهی) — قیمت مرجع معتبر نیست.
        if (($qc['reject_aggregator_titles'] ?? true) && estimate_external_is_aggregator($title)) {
            return ['accept' => false, 'reason' => 'aggregator', 'price_toman' => null, 'age_days' => null];
        }

        // نوع قیمت: فقط قیمت نقدی مستقل.
        $ptype = strtolower(trim((string) ($item['price_type'] ?? '')));
        $reject = array_map('strtolower', array_map('strval', (array) ($qc['reject_price_types'] ?? [])));
        $accept = array_map('strtolower', array_map('strval', (array) ($qc['accept_price_types'] ?? [])));
        if ($ptype !== '' && in_array($ptype, $reject, true)) {
            return ['accept' => false, 'reason' => 'price_type:' . $ptype, 'price_toman' => null, 'age_days' => null];
        }
        if ($accept !== [] && !in_array($ptype, $accept, true)) {
            return ['accept' => false, 'reason' => 'price_type_not_accepted:' . ($ptype !== '' ? $ptype : 'unknown'), 'price_toman' => null, 'age_days' => null];
        }

        $price = estimate_external_price_toman($item);
        if ($price === null) {
            return ['accept' => false, 'reason' => 'no_price', 'price_toman' => null, 'age_days' => null];
        }
        $min = (int) ($qc['min_price'] ?? 0);
        $max = (int) ($qc['max_price'] ?? 0);
        if ($min > 0 && $price < $min) {
            return ['accept' => false, 'reason' => 'price_too_low', 'price_toman' => $price, 'age_days' => null];
        }
        if ($max > 0 && $price > $max) {
            return ['accept' => false, 'reason' => 'price_too_high', 'price_toman' => $price, 'age_days' => null];
        }

        // تازگی: posted_at ← scraped_at.
        $ageDays = null;
        $ref = trim((string) ($item['posted_at'] ?? ''));
        if ($ref === '') {
            $ref = trim((string) ($item['scraped_at'] ?? ''));
        }
        if ($ref !== '') {
            $ts = strtotime($ref);
            if ($ts !== false) {
                $ageDays = max(0, (int) floor(($nowTs - $ts) / 86400));
            }
        }
        $maxAge = (int) ($qc['max_age_days'] ?? 0);
        if ($maxAge > 0 && $ageDays !== null && $ageDays > $maxAge) {
            return ['accept' => false, 'reason' => 'stale', 'price_toman' => $price, 'age_days' => $ageDays];
        }

        return ['accept' => true, 'reason' => '', 'price_toman' => $price, 'age_days' => $ageDays];
    }
}

// ─────────────────────── نگاشت‌های کوئری ← درخواست خارجی ───────────────────────

if (!function_exists('estimate_external_map_city')) {
    /**
     * نگاشت نام شهر سواپین → اسلاگ شهر منبع. فقط نگاشت‌های شناخته‌شده؛
     * ناشناس → default_city (بدون حدس اسلاگ آزاد). نگاشت/پیش‌فرض قابل‌override.
     *
     * @param array<string,mixed>|null $cityMap     نگاشت اختصاصی منبع (null → از config)
     * @param string|null              $defaultCity پیش‌فرض اختصاصی منبع (null → از config)
     */
    function estimate_external_map_city(string $city, ?array $cityMap = null, ?string $defaultCity = null): string
    {
        $city = trim($city);
        $map = $cityMap ?? estimate_external_cfg('city_map', []);
        if ($city !== '' && is_array($map)) {
            $key = estimate_text_normalize($city);
            foreach ($map as $k => $v) {
                if (estimate_text_normalize((string) $k) === $key) {
                    return (string) $v;
                }
            }
        }
        return $defaultCity ?? (string) estimate_external_cfg('default_city', '');
    }
}

if (!function_exists('estimate_external_sources')) {
    /**
     * فهرست مرتب منابع خارجی (ترتیب = اولویت فراخوانی؛ استراتژی پله‌ای).
     * هر آیتم: adapter, actor, source و (اختیاری) category_map/city_map/default_city.
     * در نبود external.sources، از کلیدهای منفرد سطح‌بالا یک منبع تکی ساخته می‌شود
     * (سازگاری عقب‌رو با پیکربندی تک‌منبعه‌ی قبلی).
     *
     * @return list<array<string,mixed>>
     */
    function estimate_external_sources(): array
    {
        $raw = estimate_external_cfg('sources', null);
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $key => $def) {
                if (!is_array($def)) {
                    continue;
                }
                $adapter = trim((string) ($def['adapter'] ?? ''));
                if ($adapter === '') {
                    continue;
                }
                $item = [
                    'adapter' => $adapter,
                    'actor'   => trim((string) ($def['actor'] ?? '')),
                    'source'  => trim((string) ($def['source'] ?? (is_string($key) ? $key : $adapter))),
                ];
                if (isset($def['category_map']) && is_array($def['category_map'])) {
                    $item['category_map'] = $def['category_map'];
                }
                if (isset($def['city_map']) && is_array($def['city_map'])) {
                    $item['city_map'] = $def['city_map'];
                }
                if (isset($def['default_city']) && (string) $def['default_city'] !== '') {
                    $item['default_city'] = (string) $def['default_city'];
                }
                $out[] = $item;
            }
        }
        if ($out === []) {
            $out[] = [
                'adapter' => (string) estimate_external_cfg('adapter', 'barchin'),
                'actor'   => trim((string) estimate_external_cfg('adapter_actor', '')),
                'source'  => (string) estimate_external_cfg('source', 'divar'),
            ];
        }
        return $out;
    }
}

if (!function_exists('estimate_external_build_ctx')) {
    /**
     * ساخت زمینه‌ی درخواست خارجی از خروجی Retriever + config.
     *
     * @return array<string,mixed>
     */
    function estimate_external_build_ctx(array $retrieverOutput, string $category, array $opts = []): array
    {
        $q = isset($retrieverOutput['query']) && is_array($retrieverOutput['query']) ? $retrieverOutput['query'] : [];

        // نگاشت دسته: اول override منبع (opts['category_map']) وگرنه نگاشت سطح‌بالا.
        $catMap = (isset($opts['category_map']) && is_array($opts['category_map']))
            ? $opts['category_map']
            : estimate_external_cfg('category_map', []);
        $cm = (is_array($catMap) && isset($catMap[$category]) && is_array($catMap[$category])) ? $catMap[$category] : [];

        // زیردسته همیشه از کوئریِ واقعی می‌آید (نه از نگاشت)؛ نگاشت دسته فقط اسلاگ منبع را می‌دهد.
        $subcategory = (string) ($q['subcategory'] ?? '');

        // اسلاگ دسته‌ی منبع: اول نگاشت سطح زیردسته، وگرنه پیش‌فرض سطح دسته.
        // «خالی» مجاز است (خالی = همه‌ی دسته‌ها).
        $subMap = (isset($cm['subcategories']) && is_array($cm['subcategories'])) ? $cm['subcategories'] : [];
        if ($subcategory !== '' && isset($subMap[$subcategory])) {
            $catSlug = (string) $subMap[$subcategory];
        } else {
            $catSlug = (string) ($cm['barchin_category'] ?? '');
        }

        $cityRaw = (string) ($opts['city'] ?? ($q['city'] ?? ''));
        $city = estimate_external_map_city(
            $cityRaw,
            isset($opts['city_map']) && is_array($opts['city_map']) ? $opts['city_map'] : null,
            isset($opts['default_city']) ? (string) $opts['default_city'] : null
        );

        $parts = [];
        foreach (['brand', 'model'] as $f) {
            $v = trim((string) ($q[$f] ?? ''));
            if ($v !== '') {
                $parts[] = $v;
            }
        }
        if (isset($q['storage_gb']) && $q['storage_gb'] !== null && $q['storage_gb'] !== '') {
            $parts[] = ((int) $q['storage_gb']) . 'gb';
        }

        return [
            'category'         => $category,
            'subcategory'      => $subcategory,
            // category_slug: نام عمومی اسلاگ دسته (برای آداپترهای غیربرچین مثل شیپور).
            'category_slug'    => $catSlug,
            // سازگاری: نگاشت برچین/دیوار همان مقدار category_slug است.
            'barchin_category' => $catSlug,
            'source'           => (string) ($opts['source'] ?? ''),
            'city'             => $city,
            'cities'           => $city !== '' ? [$city] : [],
            'search_query'     => trim(implode(' ', $parts)),
            'max_items'        => (int) estimate_external_cfg('max_items', 20),
            'query'            => $q,
        ];
    }
}

// ─────────────────── نرمال‌سازی خروجی خارجی با ماژول زیردسته ───────────────────

if (!function_exists('estimate_external_to_module_raw')) {
    /**
     * تبدیل آیتم خارجی (شکل مشترک) → ورودی خام ماژول زیردسته (cleaner/normalizer).
     * قیمت همان‌جا به تومان تبدیل می‌شود تا cleaner دوباره تبدیل نکند.
     *
     * @return array<string,mixed>
     */
    function estimate_external_to_module_raw(array $item, string $source, string $subcategory): array
    {
        $price = estimate_external_price_toman($item);
        return [
            'raw_id'      => 'ext:' . $source . ':' . (string) ($item['ad_id'] ?? ''),
            'source'      => $source,
            'ad_id'       => (string) ($item['ad_id'] ?? ''),
            'source_id'   => (string) ($item['ad_id'] ?? ''),
            'title'       => (string) ($item['title'] ?? ''),
            'description' => (string) ($item['description'] ?? ''),
            'attrs'       => (array) ($item['attrs'] ?? []),
            'price'       => $price,
            'currency'    => 'toman',
            'city'        => (string) ($item['city'] ?? ''),
            'url'         => (string) ($item['url'] ?? ''),
            'posted_at'   => $item['posted_at'] ?? null,
            'scraped_at'  => $item['scraped_at'] ?? date('c'),
            '_external'   => true,
        ];
    }
}

// ───────────────────────────── هماهنگ‌کننده‌ی نهایی ─────────────────────────────

if (!function_exists('estimate_external_kept_to_results')) {
    /**
     * تبدیل خروجی estimate_retriever_process_level به «شکل نتایج Retriever».
     *
     * @param list<array{row:array<string,mixed>,similarity:array<string,mixed>}> $kept
     * @return list<array<string,mixed>>
     */
    function estimate_external_kept_to_results(array $kept, int $level): array
    {
        $results = [];
        foreach ($kept as $item) {
            $row = is_array($item['row'] ?? null) ? $item['row'] : [];
            $sim = is_array($item['similarity'] ?? null) ? $item['similarity'] : [];
            $published = (string) ($row['posted_at'] ?? ($row['scraped_at'] ?? ''));
            $results[] = [
                'raw_id'           => (string) ($row['raw_id'] ?? ''),
                'brand'            => (string) ($row['brand'] ?? ''),
                'model'            => (string) ($row['model'] ?? ''),
                'storage_gb'       => isset($row['storage_gb']) && $row['storage_gb'] !== null ? (int) $row['storage_gb'] : null,
                'condition'        => (string) ($row['condition'] ?? ''),
                'price'            => isset($row['price_toman']) ? (int) $row['price_toman'] : null,
                'source'           => (string) ($row['source'] ?? ''),
                'published_at'     => $published !== '' ? substr($published, 0, 10) : '',
                'dqs'              => round((float) ($row['data_quality_score'] ?? 0.0), 3),
                'similarity_score' => (float) ($sim['score'] ?? 0.0),
                'match_level'      => $level,
                'match_reasons'    => (array) ($sim['reasons'] ?? []),
                'external'         => true,
            ];
        }
        return $results;
    }
}

if (!function_exists('estimate_external_quality_filter')) {
    /**
     * کنترل کیفیت + نرمال‌سازی + امتیازدهی یک مجموعه آیتم خارجی.
     *
     * @param list<array<string,mixed>> $items آیتم‌های شکل مشترک
     * @return array{results:list<array<string,mixed>>,accepted:int,fetched:int,rejected:list<array{ad_id:string,reason:string}>}
     */
    function estimate_external_quality_filter(array $items, array $ctx, int $nowTs): array
    {
        // منبع از ctx همان فراخوانی می‌آید (چندمنبعه)؛ در نبودش از config.
        $source = trim((string) ($ctx['source'] ?? ''));
        if ($source === '') {
            $source = (string) estimate_external_cfg('source', 'divar');
        }
        $subcategory = (string) ($ctx['subcategory'] ?? '');
        $query       = isset($ctx['query']) && is_array($ctx['query']) ? $ctx['query'] : [];

        $fetched  = 0;
        $rejected = [];
        $seenIds  = [];
        $rows     = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $fetched++;

            // Dedup ساده در سطح شناسه‌ی منبع (تکراری‌های داخل یک پاسخ).
            $adId = (string) ($item['ad_id'] ?? '');
            if ($adId !== '' && isset($seenIds[$adId])) {
                $rejected[] = ['ad_id' => $adId, 'reason' => 'duplicate_id'];
                continue;
            }
            if ($adId !== '') {
                $seenIds[$adId] = true;
            }

            $dec = estimate_external_item_decision($item, $nowTs);
            if (!$dec['accept']) {
                $rejected[] = ['ad_id' => $adId, 'reason' => $dec['reason']];
                continue;
            }

            // نرمال‌سازی با ماژول زیردسته (cleaner → classifier → normalizer).
            if ($subcategory === '' || !estimate_module_has($subcategory)) {
                $rejected[] = ['ad_id' => $adId, 'reason' => 'no_module:' . $subcategory];
                continue;
            }
            $raw = estimate_external_to_module_raw($item, $source, $subcategory);
            $norm = estimate_module_process($subcategory, $raw);

            // دروازه‌های اجباری (هم‌راستا با Retriever): فقط ردیف معتبر و مرتبط.
            if ((int) ($norm['include_in_stats'] ?? 0) !== 1) {
                $rejected[] = ['ad_id' => $adId, 'reason' => 'not_eligible:' . (string) ($norm['price_flag'] ?? '?')];
                continue;
            }
            $reqType = swaapin_estimate_subcategory_item_type($subcategory);
            if ($reqType !== '' && (string) ($norm['item_type'] ?? '') !== $reqType) {
                $rejected[] = ['ad_id' => $adId, 'reason' => 'item_type:' . (string) ($norm['item_type'] ?? '?')];
                continue;
            }
            if (trim((string) ($norm['canonical_model_key'] ?? '')) === '') {
                $rejected[] = ['ad_id' => $adId, 'reason' => 'model_unknown'];
                continue;
            }
            $rows[] = $norm;
        }

        // امتیازدهی/گیت/dedup با همان منطق Retriever (خالص).
        $results = [];
        if ($rows !== []) {
            $level = (string) ($query['canonical_model_key'] ?? '') !== '' ? 2 : 4;
            $processed = estimate_retriever_process_level($query, $rows, $level);
            // دروازه‌ی شباهت: در مسیر دیتابیس، خودِ SQL هر سطح ردیف‌ها را با کلید کانونیک
            // فیلتر می‌کند؛ اما ردیف‌های خارجی فیلترنشده‌اند و سطح ۲ دروازه ندارد. پس اینجا
            // همان دروازه‌ی سطح ۴ (min_similarity_broad) اعمال می‌شود تا آگهی برند/مدل
            // نامرتبط به آمار قیمت راه نیابد.
            $minBroad = (float) estimate_retriever_cfg('min_similarity_broad', 30.0);
            $kept = array_filter(
                $processed['kept'],
                static fn (array $it): bool => (float) ($it['similarity']['score'] ?? 0.0) >= $minBroad
            );
            $results = estimate_external_kept_to_results(array_values($kept), $level);
        }

        return [
            'results'  => $results,
            'accepted' => count($results),
            'fetched'  => $fetched,
            'rejected' => $rejected,
        ];
    }
}

if (!function_exists('estimate_external_run')) {
    /**
     * اجرای کامل External Fetch روی خروجی Retriever (spec بخش ۳، ۵، ۸).
     *
     * چندمنبعه‌ی «پله‌ای»: منابع به ترتیب اولویت (core.external.sources) فراخوانی می‌شوند؛
     * پس از هر منبع، نتیجه با نمونه‌های تجمیعی ادغام و کفایت دوباره ارزیابی می‌شود و
     * به‌محض رسیدن به «sufficient» زنجیره متوقف می‌شود (استراتژی: اول دیوار، در صورت
     * ناکافی‌بودن، شیپور). اگر همه‌ی منابع شکست بخورند، وضعیت محافظه‌کارانه و بدون
     * قیمت ساختگی باقی می‌ماند.
     *
     * @param array<string,mixed> $retrieverOutput خروجی estimate_retriever_search*
     * @param array<string,mixed> $opts
     *   - enabled    : ?bool   override core.external.enabled
     *   - category   : string  override تشخیص دسته
     *   - city       : string
     *   - now_ts     : int
     *   - fetcher    : callable(array $request, array $fetchOpts): array  Mock/تزریق
     *   - transport  : callable امضای barchin_http (برای Mock درون آداپتر)
     *   - sources    : list<array<string,mixed>> override فهرست منابع (تست)
     *   - cache_dir  : string  override پوشه‌ی کش (تست)
     *   - no_cache   : bool    غیرفعال‌سازی موقت کش (تست)
     *   - no_ratelimit: bool
     * @return array<string,mixed>
     */
    function estimate_external_run(array $retrieverOutput, array $opts = []): array
    {
        $started = microtime(true);
        $nowTs   = isset($opts['now_ts']) ? (int) $opts['now_ts'] : time();

        $enabled = array_key_exists('enabled', $opts)
            ? (bool) $opts['enabled']
            : (bool) estimate_external_cfg('enabled', false);
        $onError = (string) estimate_external_cfg('on_error', 'insufficient');

        // فهرست منابع این فراخوانی: اول override تست، وگرنه منابع config (ترتیب = اولویت).
        $sources = [];
        if (isset($opts['sources']) && is_array($opts['sources']) && $opts['sources'] !== []) {
            foreach ($opts['sources'] as $def) {
                if (is_array($def) && trim((string) ($def['adapter'] ?? '')) !== '') {
                    $sources[] = $def;
                }
            }
        }
        if ($sources === []) {
            $sources = estimate_external_sources();
        }

        $internal = isset($retrieverOutput['results']) && is_array($retrieverOutput['results'])
            ? array_values($retrieverOutput['results']) : [];

        $initial = estimate_sufficiency_evaluate($retrieverOutput, $opts + ['now_ts' => $nowTs]);

        $out = [
            'status'              => $initial['status'],
            'initial_sufficiency' => $initial,
            'final_sufficiency'   => $initial,
            'external_used'       => false,
            'external_requests'   => 0,
            'cache_hit'           => false,
            'external'            => [
                'ok' => false, 'error' => '', 'fetched' => 0, 'accepted' => 0,
                'rejected' => [], 'results' => [], 'source' => '', 'retrieved_at' => null,
            ],
            'merged' => [
                'results'        => $internal,
                'count'          => count($internal),
                'avg_similarity' => (float) ($retrieverOutput['summary']['avg_similarity'] ?? 0.0),
                'avg_dqs'        => (float) ($retrieverOutput['summary']['avg_dqs'] ?? 0.0),
            ],
            'sources' => [],
            'log' => [
                'adapter'  => '',
                'adapters' => [],
                'category' => $initial['category'],
                'steps'    => [],
            ],
        ];

        // ۱) داده‌ی داخلی کافی → هیچ درخواست خارجی.
        if ($initial['status'] === 'sufficient') {
            $out['log']['steps'][] = 'sufficient_internal';
            $out['log']['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
            return $out;
        }

        // ۲) خارجی خاموش است.
        if (!$enabled) {
            $out['external']['error'] = 'external_disabled';
            $out['log']['steps'][] = 'external_disabled';
            $out['log']['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
            return $out;
        }

        $accumulated = $internal;
        $firstError  = '';
        $anyApplied  = false;

        foreach ($sources as $src) {
            $adapterSlug = trim((string) ($src['adapter'] ?? ''));
            if ($adapterSlug === '') {
                continue;
            }
            $sourceName = trim((string) ($src['source'] ?? ''));
            if ($sourceName === '') {
                $sourceName = $adapterSlug;
            }
            $actor = trim((string) ($src['actor'] ?? ''));

            $srcLog = [
                'adapter' => $adapterSlug, 'source' => $sourceName, 'actor' => $actor,
                'status' => '', 'error' => '', 'fetched' => 0, 'accepted' => 0,
                'cache_hit' => false, 'results' => 0,
            ];
            if (!in_array($adapterSlug, $out['log']['adapters'], true)) {
                $out['log']['adapters'][] = $adapterSlug;
            }
            if ($out['log']['adapter'] === '') {
                $out['log']['adapter'] = $adapterSlug;
            }

            // آداپتر موجود؟ اگر نبود، منبع بعدی امتحان می‌شود.
            if (!estimate_adapter_has($adapterSlug)) {
                $srcLog['status'] = 'adapter_missing';
                $srcLog['error']  = 'adapter_missing:' . $adapterSlug;
                $out['sources'][] = $srcLog;
                $out['log']['steps'][] = 'adapter_missing:' . $adapterSlug;
                if ($firstError === '') {
                    $firstError = $srcLog['error'];
                }
                $out['status'] = estimate_external_worse_status($out['status'], $onError);
                continue;
            }

            $adapter = estimate_adapter_load($adapterSlug);

            // زمینه‌ی اختصاصی منبع (نگاشت دسته/شهر مخصوص همین منبع).
            $ctxOpts = $opts;
            $ctxOpts['source'] = $sourceName;
            if (isset($src['category_map']) && is_array($src['category_map'])) {
                $ctxOpts['category_map'] = $src['category_map'];
            }
            if (isset($src['city_map']) && is_array($src['city_map'])) {
                $ctxOpts['city_map'] = $src['city_map'];
            }
            if (isset($src['default_city']) && (string) $src['default_city'] !== '') {
                $ctxOpts['default_city'] = (string) $src['default_city'];
            }
            $ctx = estimate_external_build_ctx($retrieverOutput, (string) $initial['category'], $ctxOpts);

            // کش (کلید مستقل برای هر منبع).
            $ttl      = (int) estimate_external_cfg('cache_ttl_seconds', 3600);
            $cacheKey = estimate_external_cache_key($ctx, $adapterSlug, $sourceName);
            $cached   = empty($opts['no_cache']) ? estimate_external_cache_read($cacheKey, $ttl, $opts) : null;

            $items = [];
            if ($cached !== null) {
                $items = (array) $cached['items'];
                $out['cache_hit'] = true;
                $srcLog['cache_hit'] = true;
                $out['external']['retrieved_at'] = (int) ($cached['cached_at'] ?? 0);
                $out['log']['steps'][] = 'cache_hit:' . $sourceName;
                // در حالت cache-hit هم داده‌ی خارجی «استفاده‌شده» است.
                if ($items !== []) {
                    $out['external_used'] = true;
                }
            } else {
                // محدودیت نرخ (پنجره‌ی مشترک بین همه‌ی منابع؛ در صورت عبور، ادامه بی‌فایده است).
                if (empty($opts['no_ratelimit'])) {
                    $rl = estimate_external_ratelimit_check($nowTs, $opts);
                    if (!$rl['allowed']) {
                        $srcLog['status'] = 'rate_limited';
                        $srcLog['error']  = $rl['reason'];
                        $out['sources'][] = $srcLog;
                        $out['log']['steps'][] = 'rate_limited:' . $sourceName . ':' . $rl['reason'];
                        if ($firstError === '') {
                            $firstError = $rl['reason'];
                        }
                        $out['status'] = estimate_external_worse_status($out['status'], $onError);
                        break;
                    }
                }

                $request = ($adapter['build_request'])($ctx);

                $fetchOpts = [
                    'source'   => $sourceName,
                    'timeout'  => (int) estimate_external_cfg('timeout_seconds', 90),
                    'max_wait' => (int) estimate_external_cfg('max_wait_seconds', 240),
                ];
                if ($actor !== '') {
                    $fetchOpts['actor'] = $actor;
                }
                if (isset($opts['transport']) && is_callable($opts['transport'])) {
                    $fetchOpts['transport'] = $opts['transport'];
                }

                $fetcher = (isset($opts['fetcher']) && is_callable($opts['fetcher']))
                    ? $opts['fetcher']
                    : $adapter['fetch'];

                $out['external_used']     = true;
                $out['external_requests']++;

                if (empty($opts['no_ratelimit'])) {
                    estimate_external_ratelimit_record($nowTs, $opts);
                }

                try {
                    $resp = $fetcher($request, $fetchOpts);
                } catch (Throwable $e) {
                    $resp = ['ok' => false, 'error' => $e->getMessage(), 'items' => []];
                }
                if (!is_array($resp)) {
                    $resp = ['ok' => false, 'error' => 'bad_response', 'items' => []];
                }

                if (empty($resp['ok'])) {
                    $srcLog['status'] = 'fetch_failed';
                    $srcLog['error']  = (string) ($resp['error'] ?? 'fetch_failed');
                    $out['sources'][] = $srcLog;
                    $out['log']['steps'][] = 'fetch_failed:' . $sourceName . ':' . $srcLog['error'];
                    if ($firstError === '') {
                        $firstError = $srcLog['error'];
                    }
                    $out['status'] = estimate_external_worse_status($out['status'], $onError);
                    continue; // منبع بعدی امتحان می‌شود
                }

                // اعتبارسنجی شکل مشترک.
                foreach ((array) ($resp['items'] ?? []) as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $n = estimate_adapter_normalize_item($it);
                    if ($n !== null) {
                        $items[] = $n;
                    }
                }
                $items = array_slice($items, 0, max(1, (int) estimate_external_cfg('max_items', 20)));

                $meta = [
                    'adapter'    => $adapterSlug,
                    'source'     => $sourceName,
                    'request'    => $request,
                    'run_status' => (string) ($resp['run_status'] ?? ''),
                ];
                if (empty($opts['no_cache']) && $items !== []) {
                    estimate_external_cache_write($cacheKey, $items, $meta, $opts);
                }
            }

            $out['external']['retrieved_at'] = $out['external']['retrieved_at'] ?? $nowTs;

            // کنترل کیفیت + نرمال‌سازی + امتیازدهی با «منبع همین منبع».
            $qf = estimate_external_quality_filter($items, $ctx, $nowTs);
            $srcLog['status']   = 'ok';
            $srcLog['fetched']  = $qf['fetched'];
            $srcLog['accepted'] = $qf['accepted'];
            $srcLog['results']  = count($qf['results']);
            $out['sources'][]   = $srcLog;

            $out['external']['ok']       = true;
            $out['external']['fetched'] += $qf['fetched'];
            $out['external']['accepted'] += $qf['accepted'];
            $out['external']['rejected'] = array_merge($out['external']['rejected'], $qf['rejected']);
            $out['external']['results']  = array_merge($out['external']['results'], $qf['results']);
            $out['external']['source']   = $sourceName;
            $anyApplied = true;

            // ادغام با نمونه‌های تجمیعی + ارزیابی مجدد کفایت.
            $accumulated = array_merge($accumulated, $qf['results']);
            $mergedOut = $retrieverOutput;
            $mergedOut['results'] = $accumulated;
            unset($mergedOut['insufficient_reason']); // ممکن است اکنون نمونه داشته باشیم

            $final = estimate_sufficiency_evaluate(
                $mergedOut,
                $opts + ['now_ts' => $nowTs, 'category' => $initial['category']]
            );

            $simSum = 0.0;
            $dqsSum = 0.0;
            foreach ($accumulated as $r) {
                $simSum += (float) ($r['similarity_score'] ?? 0.0);
                $dqsSum += (float) ($r['dqs'] ?? 0.0);
            }
            $cnt = count($accumulated);
            $out['merged'] = [
                'results'        => $accumulated,
                'count'          => $cnt,
                'avg_similarity' => $cnt > 0 ? round($simSum / $cnt, 2) : 0.0,
                'avg_dqs'        => $cnt > 0 ? round($dqsSum / $cnt, 3) : 0.0,
            ];
            $out['final_sufficiency'] = $final;
            $out['status'] = $final['status'];
            $out['log']['steps'][] = 'external_applied:' . $sourceName;

            // کافی شد → زنجیره را متوقف کن (منابع بعدی فراخوانی نمی‌شوند).
            if ($out['status'] === 'sufficient') {
                $out['log']['steps'][] = 'sufficient_after:' . $sourceName;
                break;
            }
        }

        // خطا فقط وقتی گزارش می‌شود که هیچ منبعی داده‌ی معتبر نداد.
        if (!$anyApplied && $firstError !== '') {
            $out['external']['error'] = $firstError;
        }

        $out['log']['elapsed_ms'] = round((microtime(true) - $started) * 1000, 2);
        return $out;
    }
}
