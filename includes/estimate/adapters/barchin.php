<?php
/**
 * سواپین — آداپتر «برچین» (منبع: دیوار) برای External Fetch (مرحله ۴).
 *
 * این فایل فقط «محتوای» آداپتر پیش‌فرض است؛ هسته‌ی External Fetch هیچ دانشی از برچین/دیوار
 * ندارد. تمام نگاشت دسته/شهر/فیلد خروجی اینجاست تا افزودن منبع بعدی نیازی به تغییر هسته نداشته باشد.
 *
 * مصرف: estimate_adapter_load('barchin') → manifest با کلیدهای build_request/fetch/map_item.
 *
 * وابستگی: کلاینت برچین در includes/market/barchin.php (بدون وابستگی به includes/config.php).
 * نکته‌ی امنیت/کردیت: این آداپتر فقط وقتی صدا زده می‌شود که core.external.enabled=true باشد؛
 * خودِ هسته‌ی External این شرط را قبل از فراخوانی اعمال می‌کند.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/market/barchin.php';

if (!function_exists('estimate_adapter_barchin_build_request')) {
    /**
     * ساخت ورودی اکتور divar-scraper از متن کوئری/دسته (بدون حدس؛ فقط فیلدهای مستند شِمای اکتور).
     *
     * @param array<string,mixed> $ctx
     *   - barchin_category : string  (mobile-phones | cars | real-estate)
     *   - cities           : list<string>  اسلاگ شهرهای دیوار
     *   - city             : string         اسلاگ شهر (اگر cities نیامد)
     *   - max_items        : int
     *   - search_query     : string         متن جستجو (اختیاری برای باریک‌کردن نتایج)
     * @return array<string,mixed>
     */
    function estimate_adapter_barchin_build_request(array $ctx): array
    {
        $cat = trim((string) ($ctx['barchin_category'] ?? ''));

        $cities = [];
        foreach ((array) ($ctx['cities'] ?? []) as $c) {
            $c = trim((string) $c);
            if ($c !== '') {
                $cities[] = $c;
            }
        }
        if ($cities === []) {
            $c = trim((string) ($ctx['city'] ?? ''));
            if ($c !== '') {
                $cities[] = $c;
            }
        }
        $cities = array_values(array_unique($cities));

        $maxItems = (int) ($ctx['max_items'] ?? 20);
        $maxItems = max(1, min(1000, $maxItems)); // سقف مستند شِمای اکتور

        $input = [
            'category'       => $cat,
            'maxItems'       => $maxItems,
            'includeDetails' => true,
            'includeImages'  => false,
            'includePhones'  => false,
            'allCities'      => ($cities === []),
        ];
        if ($cities !== []) {
            $input['cities'] = $cities;
        }
        $q = trim((string) ($ctx['search_query'] ?? ''));
        if ($q !== '') {
            $input['query'] = $q;
        }
        return $input;
    }
}

if (!function_exists('estimate_adapter_barchin_map_item')) {
    /**
     * نگاشت یک آیتم خام برگشتی اکتور divar-scraper → «شکل مشترک» آیتم خارجی.
     * اگر adId نبود → null (آیتم بی‌هویت قابل ردیابی نیست).
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null
     */
    function estimate_adapter_barchin_map_item(array $item, string $source = 'divar'): ?array
    {
        $adId = trim((string) ($item['adId'] ?? $item['ad_id'] ?? ''));
        if ($adId === '') {
            return null;
        }
        $loc  = (isset($item['location']) && is_array($item['location'])) ? $item['location'] : [];
        $attrs = (isset($item['attributes']) && is_array($item['attributes'])) ? $item['attributes'] : [];

        $city = (string) ($item['city'] ?? ($loc['city'] ?? ''));
        // دیوار گاهی قیمت را با type «fixed» و مقدار عددی می‌دهد؛ «placeholder» یعنی نمایشی.
        return [
            'ad_id'       => $adId,
            'title'       => (string) ($item['title'] ?? ''),
            'description' => (string) ($item['description'] ?? ''),
            'price'       => array_key_exists('price', $item) ? $item['price'] : null,
            'price_type'  => (string) ($item['priceType'] ?? ''),
            'currency'    => (string) ($item['currency'] ?? ''),
            'city'        => $city,
            'district'    => (string) ($item['district'] ?? ''),
            'posted_at'   => isset($item['postedAt']) ? (string) $item['postedAt'] : null,
            'scraped_at'  => isset($item['scrapedAt']) ? (string) $item['scrapedAt'] : null,
            'bumped_at'   => isset($item['bumpedAt']) ? (string) $item['bumpedAt'] : null,
            'url'         => (string) ($item['url'] ?? ($item['sourceUrl'] ?? '')),
            'attrs'       => $attrs,
            'source'      => $source,
            'raw'         => $item,
        ];
    }
}

if (!function_exists('estimate_adapter_barchin_run_via')) {
    /**
     * اجرای اکتور با یک transport تزریق‌شده (برای تست/Mock) و انتظار تا پایان.
     * transport امضای barchin_http دارد: (method, path, body, query, timeout) → {http,headers,body}.
     *
     * @return array<string,mixed> پاسخ نهایی اجرا (شکل مشترک با پاسخ برچین)
     */
    function estimate_adapter_barchin_run_via(callable $transport, string $slug, array $input, int $timeout, int $maxWait, int $pollMs = 200): array
    {
        $r = $transport('POST', '/v1/actors/' . $slug . '/runs', $input, ['wait' => 0], $timeout);
        $http = (int) ($r['http'] ?? 0);
        if ($http < 200 || $http >= 300) {
            throw new RuntimeException('run http ' . $http);
        }
        $res = is_array($r['body'] ?? null) ? $r['body'] : [];

        $deadline = time() + max(1, $maxWait);
        while (barchin_run_state($res) === 'running' && time() < $deadline) {
            $runId = (string) ($res['run_id'] ?? '');
            if ($runId === '') {
                break;
            }
            if ($pollMs > 0) {
                usleep($pollMs * 1000);
            }
            $r = $transport('GET', '/v1/actors/' . $slug . '/runs/' . rawurlencode($runId), null, [], $timeout);
            $res = is_array($r['body'] ?? null) ? $r['body'] : [];
        }
        return $res;
    }
}

if (!function_exists('estimate_adapter_barchin_fetch')) {
    /**
     * اجرای درخواست برچین و بازگشت آیتم‌ها به «شکل مشترک».
     *
     * @param array<string,mixed> $request خروجی build_request
     * @param array<string,mixed> $opts
     *   - actor     : string   (پیش‌فرض از config برچین)
     *   - source    : string   (پیش‌فرض divar)
     *   - timeout   : int      Timeout هر درخواست
     *   - max_wait  : int      سقف کل انتظار نتیجه
     *   - transport : callable اختیاری (تست/Mock) با امضای barchin_http
     *   - map_item  : callable اختیاری (array $item, string $source): ?array
     *                 (برای آداپترهایی مثل شیپور که نگاشت اختصاصی دارند؛ پیش‌فرض: نگاشت برچین)
     * @return array{ok:bool,error:string,items:list<array<string,mixed>>,run_status:string}
     */
    function estimate_adapter_barchin_fetch(array $request, array $opts = []): array
    {
        $slug    = (string) ($opts['actor'] ?? barchin_divar_actor());
        $source  = (string) ($opts['source'] ?? 'divar');
        $timeout = (int) ($opts['timeout'] ?? 90);
        $maxWait = (int) ($opts['max_wait'] ?? 240);
        $transport = $opts['transport'] ?? null;
        $mapper = (isset($opts['map_item']) && is_callable($opts['map_item']))
            ? $opts['map_item']
            : 'estimate_adapter_barchin_map_item';

        try {
            if (is_callable($transport)) {
                $res = estimate_adapter_barchin_run_via($transport, $slug, $request, $timeout, $maxWait);
            } else {
                // مسیر واقعی: کلاینت برچین (نیازمند کلید معتبر؛ مصرف کردیت).
                $res = barchin_actor_wait($slug, $request, ['timeout' => $timeout], $maxWait);
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'items' => [], 'run_status' => 'error'];
        }

        $state = barchin_run_state($res);
        if ($state === 'failed') {
            return ['ok' => false, 'error' => 'actor_failed', 'items' => [], 'run_status' => 'failed'];
        }

        $rawItems = barchin_run_items($res);
        $items = [];
        foreach ($rawItems as $it) {
            if (!is_array($it)) {
                continue;
            }
            $m = $mapper($it, $source);
            if ($m !== null) {
                $items[] = $m;
            }
        }

        return ['ok' => true, 'error' => '', 'items' => $items, 'run_status' => $state];
    }
}

return [
    'slug'          => 'barchin',
    'build_request' => 'estimate_adapter_barchin_build_request',
    'fetch'         => 'estimate_adapter_barchin_fetch',
    'map_item'      => 'estimate_adapter_barchin_map_item',
];
