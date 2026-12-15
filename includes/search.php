<?php
/**
 * جستجوی متنی مشترک آگهی‌ها (صفحهٔ اصلی و صفحهٔ دسته/مکان)
 *
 * هدف: تطبیق چندکلمه‌ای (هر کلمه جدا و به‌صورت AND)، تطبیق نام دسته، و رتبه‌بندی
 * نتایج بر اساس محل تطبیق (عنوان > نام دسته > توضیحات > بازگشتی). همهٔ مقادیر با
 * پارامتر bind می‌شوند؛ هیچ ورودی کاربر مستقیم داخل SQL قرار نمی‌گیرد.
 */

if (!function_exists('swaapin_search_terms')) {
    /** شکستن عبارت جستجو به کلمات معنادار (حداکثر ۶ کلمه). */
    function swaapin_search_terms(string $search): array {
        $search = trim($search);
        if ($search === '') {
            return [];
        }
        // نیم‌فاصله و نشانه‌های جهت به فاصله تبدیل می‌شوند تا تطبیق چندکلمه‌ای درست کار کند.
        $search = preg_replace('/[\x{200C}\x{200E}\x{200F}\s]+/u', ' ', $search);
        $parts  = preg_split('/\s+/u', (string) $search);
        $terms  = [];
        foreach ((array) $parts as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            $terms[$part] = $part;
        }
        return array_slice(array_values($terms), 0, 6);
    }
}

if (!function_exists('swaapin_search_filter')) {
    /**
     * ساخت شرط جستجو و بیان رتبه‌بندی برای یک کوئری.
     *
     * @return array{where:string, where_params:array, relevance:string, relevance_params:array}
     */
    function swaapin_search_filter(string $search, string $listingAlias = 'l', string $categoryAlias = 'c'): array {
        $empty = ['where' => '', 'where_params' => [], 'relevance' => '', 'relevance_params' => []];
        $terms = swaapin_search_terms($search);
        if ($terms === []) {
            return $empty;
        }

        $la = $listingAlias;
        $ca = $categoryAlias;

        $whereParts  = [];
        $whereParams = [];
        $relParts    = [];
        $relParams   = [];

        foreach ($terms as $term) {
            $like = '%' . $term . '%';

            // شرط: هر کلمه باید در یکی از این فیلدها پیدا شود (AND بین کلمات).
            $whereParts[]  = "({$la}.title LIKE ? OR {$la}.description LIKE ? OR {$la}.want_in_return LIKE ? OR {$la}.listing_attrs LIKE ? OR {$ca}.name LIKE ?)";
            $whereParams[] = $like; // title
            $whereParams[] = $like; // description
            $whereParams[] = $like; // want_in_return
            $whereParams[] = $like; // listing_attrs
            $whereParams[] = $like; // category name

            // رتبه‌بندی: وزن بیشتر برای تطبیق در عنوان، سپس نام دسته.
            $relParts[]  = "(CASE WHEN {$la}.title LIKE ? THEN 100 ELSE 0 END)";
            $relParams[] = $like;
            $relParts[]  = "(CASE WHEN {$ca}.name LIKE ? THEN 40 ELSE 0 END)";
            $relParams[] = $like;
            $relParts[]  = "(CASE WHEN {$la}.description LIKE ? THEN 20 ELSE 0 END)";
            $relParams[] = $like;
            $relParts[]  = "(CASE WHEN {$la}.want_in_return LIKE ? THEN 15 ELSE 0 END)";
            $relParams[] = $like;
            $relParts[]  = "(CASE WHEN {$la}.listing_attrs LIKE ? THEN 10 ELSE 0 END)";
            $relParams[] = $like;
        }

        return [
            'where'            => '(' . implode(' AND ', $whereParts) . ')',
            'where_params'     => $whereParams,
            'relevance'        => implode(' + ', $relParts),
            'relevance_params' => $relParams,
        ];
    }
}
