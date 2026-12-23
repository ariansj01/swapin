<?php
/**
 * سواپین — آداپتر «شیپور» (منبع: sheypoor-scraper روی برچین) برای External Fetch.
 *
 * این آداپتر «محتوای» منبع شیپور است؛ هسته‌ی External Fetch هیچ دانشی از شیپور ندارد.
 * تفاوت‌های اصلی شیپور با دیوار:
 *   - اسلاگ دسته‌ها متفاوت است (mobile-tablet / vehicles / real-estate در برابر
 *     mobile-phones / cars / real-estate). نگاشت در config زیر external.sources.sheypoor
 *     انجام می‌شود و در ctx به‌صورت «category_slug» می‌رسد.
 *   - پارامتر allCities ندارد؛ برای گرفتن کل کشور کافی است cities خالی بماند.
 *   - اکتور includePhones نمی‌گیرد.
 *
 * مصرف: estimate_adapter_load('sheypoor') → manifest با کلیدهای build_request/fetch/map_item.
 * وابستگی: کلاینت برچین (includes/market/barchin.php) که با اکتور شیپور هم کار می‌کند.
 */

declare(strict_types=1);

// برای استفاده‌ی مجدد از منطق مشترک نگاشت/اجرای برچین (همان قرارداد خروجی).
require_once __DIR__ . '/barchin.php';

if (!function_exists('estimate_adapter_sheypoor_build_request')) {
    /**
     * ساخت ورودی اکتور sheypoor-scraper (بدون حدس؛ فقط فیلدهای مستند).
     *
     * @param array<string,mixed> $ctx
     *   - category_slug  : string  اسلاگ دسته‌ی شیپور (mobile-tablet | vehicles | real-estate)
     *   - cities         : list<string>  اسلاگ شهرها
     *   - city           : string         اسلاگ شهر (اگر cities نیامد)
     *   - max_items      : int
     *   - search_query   : string         متن جستجو (اختیاری)
     * @return array<string,mixed>
     */
    function estimate_adapter_sheypoor_build_request(array $ctx): array
    {
        $cat = trim((string) ($ctx['category_slug'] ?? ($ctx['barchin_category'] ?? '')));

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
        $maxItems = max(1, min(1000, $maxItems));

        $input = [
            'maxItems'       => $maxItems,
            'includeDetails' => true,
            'includeImages'  => false,
        ];
        // «خالی» یعنی همه‌ی دسته‌ها؛ برای شیپور کلید را حذف می‌کنیم (نه رشته‌ی خالی).
        if ($cat !== '') {
            $input['category'] = $cat;
        }
        // شیپور allCities ندارد؛ خالی ماندن cities یعنی کل کشور.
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

if (!function_exists('estimate_adapter_sheypoor_map_item')) {
    /**
     * نگاشت یک آیتم خام برگشتی اکتور شیپور → «شکل مشترک» آیتم خارجی.
     * شناسه ممکن است زیر کلیدهای مختلف باشد؛ هر جا نبود → null.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>|null
     */
    function estimate_adapter_sheypoor_map_item(array $item, string $source = 'sheypoor'): ?array
    {
        $id = '';
        foreach (['adId', 'listingId', 'productSku', 'productId', 'offerId', 'ad_id'] as $k) {
            $v = trim((string) ($item[$k] ?? ''));
            if ($v !== '') {
                $id = $v;
                break;
            }
        }
        if ($id === '') {
            return null;
        }
        // منطق نگاشت مشترک برچین (همان قرارداد خروجی)؛ فقط شناسه را تضمین می‌کنیم.
        return estimate_adapter_barchin_map_item($item + ['adId' => $id], $source);
    }
}

if (!function_exists('estimate_adapter_sheypoor_fetch')) {
    /**
     * اجرای درخواست شیپور روی برچین و بازگشت آیتم‌ها به «شکل مشترک».
     * (اکتور پیش‌فرض: sheypoor-scraper؛ قابل‌override با opts['actor'].)
     *
     * @param array<string,mixed> $request خروجی build_request
     * @param array<string,mixed> $opts {actor?,source?,timeout?,max_wait?,transport?}
     * @return array{ok:bool,error:string,items:list<array<string,mixed>>,run_status:string}
     */
    function estimate_adapter_sheypoor_fetch(array $request, array $opts = []): array
    {
        if (trim((string) ($opts['actor'] ?? '')) === '') {
            $opts['actor'] = barchin_cfg('BARCHIN_SHEYPOOR_ACTOR', 'BARCHIN_SHEYPOOR_ACTOR', 'sheypoor-scraper');
        }
        if (trim((string) ($opts['source'] ?? '')) === '') {
            $opts['source'] = 'sheypoor';
        }
        // نگاشت اختصاصی شیپور (شناسه ممکن است زیر کلیدهای غیر adId باشد).
        $opts['map_item'] = 'estimate_adapter_sheypoor_map_item';
        return estimate_adapter_barchin_fetch($request, $opts);
    }
}

return [
    'slug'          => 'sheypoor',
    'build_request' => 'estimate_adapter_sheypoor_build_request',
    'fetch'         => 'estimate_adapter_sheypoor_fetch',
    'map_item'      => 'estimate_adapter_sheypoor_map_item',
];
