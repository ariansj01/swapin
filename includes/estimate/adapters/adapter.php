<?php
/**
 * سواپین — هسته‌ی موتور تخمین: لایه‌ی Adapter منابع خارجی (مرحله ۴).
 *
 * هر «منبع خارجی» (برچین/دیوار، و در آینده منابع دیگر) یک فایل آداپتر دارد در:
 *     includes/estimate/adapters/<slug>.php
 * که یک آرایه (manifest) برمی‌گرداند و باید با قرارداد این فایل منطبق باشد. هسته‌ی
 * External Fetch فقط از طریق این قرارداد با آداپترها حرف می‌زند؛ بنابراین افزودن
 * منبع جدید = افزودن یک فایل آداپتر، بدون تغییر هسته (spec بخش ۶).
 *
 * قرارداد (manifest):
 *   slug          : string    اسلاگ آداپتر (مثل «barchin»)
 *   build_request : callable(array $ctx): array        ساخت درخواست از متن کوئری/دسته
 *   fetch         : callable(array $request, array $opts): array   اجرای درخواست و بازگشت
 *                                                       آیتم‌های «شکل مشترک» (پایین)
 *   map_item      : callable(array $providerItem, string $source): ?array
 *                                                       نگاشت یک آیتم خام منبع → شکل مشترک
 *
 * «شکل مشترک» آیتم خارجی (خروجی fetch/map_item) — مستقل از منبع:
 *   [
 *     'ad_id'       => string,          // شناسه‌ی یکتای آگهی در منبع
 *     'title'       => string,
 *     'description' => string,
 *     'price'       => int|string|null, // قیمت خام (واحد/نوع در price_type/currency)
 *     'price_type'  => string,          // fixed / agreement / exchange / free / rent / placeholder
 *     'currency'    => string,          // toman / rial (خالی = نامشخص)
 *     'city'        => string,
 *     'district'    => string,
 *     'posted_at'   => string|null,
 *     'scraped_at'  => string|null,
 *     'bumped_at'   => string|null,
 *     'url'         => string,
 *     'attrs'       => array<string,mixed>, // ویژگی‌های خام (attributes منبع)
 *     'source'      => string,          // نام منبع نرمال (divar / …)
 *     'raw'         => array,           // پیلود اصلی منبع (برای رهگیری؛ اختیاری)
 *   ]
 *
 * fetch خروجی می‌دهد:
 *   ['ok' => bool, 'error' => string, 'items' => list<array شکل مشترک>, 'run_status' => string]
 *
 * «خالص» نیست (fetch شبکه دارد) اما هیچ نوشتنی روی DB ندارد و ورودی/خروجی همه در حافظه است.
 */

declare(strict_types=1);

if (!function_exists('estimate_adapter_contract')) {
    /**
     * قرارداد یک آداپتر: کلید → نوع موردانتظار (string|callable).
     *
     * @return array<string,string>
     */
    function estimate_adapter_contract(): array
    {
        return [
            'slug'          => 'string',
            'build_request' => 'callable',
            'fetch'         => 'callable',
            'map_item'      => 'callable',
        ];
    }
}

if (!function_exists('estimate_adapter_dir')) {
    /** مسیر پوشه‌ی آداپترها. */
    function estimate_adapter_dir(): string
    {
        return __DIR__;
    }
}

if (!function_exists('estimate_adapter_path')) {
    /** مسیر فایل manifest یک آداپتر. */
    function estimate_adapter_path(string $slug): string
    {
        return estimate_adapter_dir() . '/' . strtolower(trim($slug)) . '.php';
    }
}

if (!function_exists('estimate_adapter_has')) {
    /** آیا برای این اسلاگ آداپتری وجود دارد؟ */
    function estimate_adapter_has(string $slug): bool
    {
        $slug = strtolower(trim($slug));
        return $slug !== '' && $slug !== 'adapter' && is_file(estimate_adapter_path($slug));
    }
}

if (!function_exists('estimate_adapter_supported')) {
    /**
     * فهرست اسلاگ آداپترهای موجود (excluding خودِ adapter.php).
     *
     * @return array<int,string>
     */
    function estimate_adapter_supported(): array
    {
        $out = [];
        foreach (scandir(estimate_adapter_dir()) ?: [] as $entry) {
            if (!str_ends_with($entry, '.php')) {
                continue;
            }
            $slug = substr($entry, 0, -4);
            if ($slug === 'adapter') {
                continue;
            }
            $out[] = $slug;
        }
        sort($out);
        return $out;
    }
}

if (!function_exists('estimate_adapter_validate')) {
    /**
     * اعتبارسنجی یک manifest در برابر قرارداد.
     *
     * @param array<string,mixed> $manifest
     * @return array<int,string> فهرست خطاها (خالی = معتبر)
     */
    function estimate_adapter_validate(string $slug, array $manifest): array
    {
        $errors = [];
        foreach (estimate_adapter_contract() as $key => $kind) {
            if (!array_key_exists($key, $manifest)) {
                $errors[] = "کلید «{$key}» وجود ندارد.";
                continue;
            }
            $val = $manifest[$key];
            if ($kind === 'string') {
                if (!is_string($val) || $val === '') {
                    $errors[] = "کلید «{$key}» باید رشته‌ی غیرخالی باشد.";
                }
            } elseif ($kind === 'callable') {
                if (!is_callable($val)) {
                    $errors[] = "کلید «{$key}» باید callable باشد.";
                }
            }
        }
        if (isset($manifest['slug']) && is_string($manifest['slug'])
            && strtolower(trim($manifest['slug'])) !== $slug) {
            $errors[] = "slug در manifest ({$manifest['slug']}) با نام فایل ({$slug}) نمی‌خواند.";
        }
        return $errors;
    }
}

if (!function_exists('estimate_adapter_load')) {
    /**
     * بارگذاری و اعتبارسنجی آداپتر (cache شده).
     *
     * @return array<string,mixed> manifest معتبر
     */
    function estimate_adapter_load(string $slug): array
    {
        static $cache = [];
        $slug = strtolower(trim($slug));
        if (isset($cache[$slug])) {
            return $cache[$slug];
        }

        $path = estimate_adapter_path($slug);
        if (!is_file($path)) {
            throw new RuntimeException("آداپتر «{$slug}» یافت نشد: {$path}");
        }

        $manifest = require $path;
        if (!is_array($manifest)) {
            throw new RuntimeException("manifest آداپتر «{$slug}» باید آرایه برگرداند: {$path}");
        }

        $errors = estimate_adapter_validate($slug, $manifest);
        if ($errors !== []) {
            throw new RuntimeException("آداپتر «{$slug}» با قرارداد نمی‌خواند: " . implode(' | ', $errors));
        }

        $manifest['slug'] = $slug; // یکسان‌سازی با نام فایل
        $cache[$slug] = $manifest;
        return $manifest;
    }
}

if (!function_exists('estimate_adapter_normalize_item')) {
    /**
     * یکسان‌سازی/اعتبارسنجی «شکل مشترک» یک آیتم خارجی (دفاع لایه‌ای؛ بدون حدس).
     * اگر ad_id نبود → null (آیتم بی‌هویت قابل ردیابی نیست).
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null
     */
    function estimate_adapter_normalize_item(array $item): ?array
    {
        $adId = trim((string) ($item['ad_id'] ?? ''));
        if ($adId === '') {
            return null;
        }
        return [
            'ad_id'       => $adId,
            'title'       => trim((string) ($item['title'] ?? '')),
            'description' => (string) ($item['description'] ?? ''),
            'price'       => $item['price'] ?? null,
            'price_type'  => strtolower(trim((string) ($item['price_type'] ?? ''))),
            'currency'    => strtolower(trim((string) ($item['currency'] ?? ''))),
            'city'        => (string) ($item['city'] ?? ''),
            'district'    => (string) ($item['district'] ?? ''),
            'posted_at'   => isset($item['posted_at']) ? (string) $item['posted_at'] : null,
            'scraped_at'  => isset($item['scraped_at']) ? (string) $item['scraped_at'] : null,
            'bumped_at'   => isset($item['bumped_at']) ? (string) $item['bumped_at'] : null,
            'url'         => (string) ($item['url'] ?? ''),
            'attrs'       => (isset($item['attrs']) && is_array($item['attrs'])) ? $item['attrs'] : [],
            'source'      => strtolower(trim((string) ($item['source'] ?? ''))),
            'raw'         => (isset($item['raw']) && is_array($item['raw'])) ? $item['raw'] : [],
        ];
    }
}
