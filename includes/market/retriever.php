<?php
/**
 * سواپین — Retriever سبک «بازار مرجع قیمت» برای تخمین قیمت.
 *
 * وظیفه:
 *   ۱) تشخیص دسته‌ی اصلی سه‌گانه (mobile-phones / cars / real-estate) از متن آگهی کاربر.
 *   ۲) واکشی آگهی‌های مرجع مرتبط از جدول market_comps (داده‌ی دیوار).
 *   ۳) محاسبه‌ی آماره‌ی قیمت (میانه/چارک‌ها/میانگین) و نمونه‌های برتر برای پرامپت LLM.
 *
 * برای دسته‌های خارج از این سه‌گانه (مثلاً سرگرمی) مقدار خالی برگردانده می‌شود تا
 * تخمین بدون داده‌ی مرجع انجام شود.
 *
 * وابسته به includes/market/db.php برای اتصال؛ در صورت نبود دیتابیس، با خیال راحت
 * آرایه‌ی خالی برمی‌گرداند و هیچ‌وقت استثنا پرت نمی‌کند.
 */

declare(strict_types=1);

if (!function_exists('market_normalize_text')) {
    /** نرمال‌سازی متن فارسی/انگلیسی برای تطبیق: یکسان‌سازی ی/ک، اعداد و حذف نویسه‌های غیرحرفی. */
    function market_normalize_text(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = str_replace(
            ['ي', 'ك', 'ۀ', 'ة', 'ؤ', 'إ', 'أ', 'آ'],
            ['ی', 'ک', 'ه', 'ه', 'و', 'ا', 'ا', 'ا'],
            $s
        );
        $s = str_replace(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $s
        );
        // نیم‌فاصله و نویسه‌های کنترلی جهت‌دهی → فاصله
        $s = preg_replace('/[\x{200c}\x{200e}\x{200f}\x{202a}-\x{202e}]/u', ' ', $s) ?? $s;
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
        return trim($s);
    }
}

if (!function_exists('market_group_keywords')) {
    /**
     * واژگان کلیدی هر دسته. «strong» نشانه‌های برند/محصول خاص (وزن ۳) و
     * «weak» نشانه‌های عمومی (وزن ۱) هستند.
     *
     * @return array<string,array{strong:list<string>,weak:list<string>}>
     */
    function market_group_keywords(): array
    {
        return [
            'mobile-phones' => [
                'strong' => [
                    'ایفون', 'آیفون', 'iphone', 'سامسونگ', 'samsung', 'گلکسی', 'galaxy',
                    'شیائومی', 'xiaomi', 'ردمی', 'redmi', 'هواوی', 'huawei', 'نوکیا', 'nokia',
                    'ریلمی', 'realme', 'آنر', 'honor', 'پیکسل', 'pixel', 'ایپد', 'ipad',
                    'اپل', 'apple', 'موبایل', 'گوشی',
                ],
                'weak' => ['تبلت', 'تلفن', 'mobile', 'phone'],
            ],
            'cars' => [
                'strong' => [
                    'پژو', 'پراید', 'سمند', 'تیبا', 'ساینا', 'دنا', 'کوییک', 'شاهین', 'تارا',
                    'رانا', 'آریسان', 'پارس', 'اردیبهشت', 'وی ام', 'ام وی ام', 'چری', 'تیگو',
                    'جک', 'دانگ', 'لیفان', 'هایما', 'چانگان', 'جیلی', 'برلیانس', 'سوزوکی',
                    'نیسان', 'مزدا', 'رنو', 'سیتروئن', 'فیات', 'کیا', 'هیوندای', 'تویوتا',
                    'بنز', 'بیامو', 'بی ام و', 'میسیاری', 'ولیکس',
                    'peugeot', 'pride', 'samand', 'mvm', 'chery', 'tiggo', 'lifan', 'jac',
                    'suzuki', 'nissan', 'mazda', 'renault', 'citroen', 'fiat', 'kia',
                    'hyundai', 'toyota', 'bmw', 'benz',
                ],
                'weak' => ['خودرو', 'ماشین', 'وانت', 'اتومبیل', 'سواری', 'گیربکس', 'car', 'auto'],
            ],
            'real-estate' => [
                'strong' => ['اپارتمان', 'آپارتمان', 'ویلا', 'مغازه', 'apartment', 'villa'],
                'weak'   => [
                    'خانه', 'مسکن', 'ملک', 'اجاره', 'رهن', 'زمین', 'دفتر', 'سوئیت', 'سوییت',
                    'خواب', 'پارکینگ', 'واحد', 'متری', 'متراژ', 'house', 'land', 'office', 'rent',
                ],
            ],
        ];
    }
}

if (!function_exists('market_group_label')) {
    /** برچسب فارسی دسته‌ی اصلی. */
    function market_group_label(string $group): string
    {
        return match ($group) {
            'mobile-phones' => 'گوشی موبایل',
            'cars'          => 'خودرو',
            'real-estate'   => 'املاک و مستغلات',
            default         => '',
        };
    }
}

if (!function_exists('market_detect_group')) {
    /** تشخیص دسته‌ی اصلی از متن؛ در نبود نشانه، رشته‌ی خالی برمی‌گرداند. */
    function market_detect_group(string $text): string
    {
        $hay = market_normalize_text($text);
        if ($hay === '') {
            return '';
        }

        $scores = ['mobile-phones' => 0, 'cars' => 0, 'real-estate' => 0];
        foreach (market_group_keywords() as $group => $lists) {
            foreach ($lists['strong'] as $kw) {
                $n = market_normalize_text($kw);
                if ($n !== '' && str_contains($hay, $n)) {
                    $scores[$group] += 3;
                }
            }
            foreach ($lists['weak'] as $kw) {
                $n = market_normalize_text($kw);
                if ($n !== '' && str_contains($hay, $n)) {
                    $scores[$group] += 1;
                }
            }
        }

        arsort($scores);
        $top = array_key_first($scores);
        return ($scores[$top] ?? 0) > 0 ? (string) $top : '';
    }
}

if (!function_exists('market_title_tokens')) {
    /** استخراج توکن‌های معنادار از عنوان آگهی برای امتیازدهی تطبیق. */
    function market_title_tokens(string $title): array
    {
        static $stop = [
            'و', 'با', 'در', 'به', 'از', 'برای', 'که', 'این', 'ان', 'یک', 'دو', 'سه',
            'مدل', 'سال', 'کارکرد', 'رنگ', 'بسیار', 'خیلی', 'بدون', 'دارد', 'داره', 'هست',
            'فروش', 'فوری', 'نو', 'صفر', 'کیلومتر', 'تمام', 'کامل', 'دستگاه', 'عدد',
            'تومان', 'قیمت', 'معاوضه', 'مایل', 'سلام', 'تماس', 'فقط', 'هستم', 'نیست',
            'خوب', 'تمیز', 'درجه', 'خط', 'خش', 'بیمه', 'بدنه', 'گارانتی', 'رجیستر',
            'ریجستر', 'سالم', 'است', 'روی',
        ];
        $parts = preg_split('/\s+/u', market_normalize_text($title)) ?: [];
        $out = [];
        foreach ($parts as $p) {
            if (mb_strlen($p) < 2 || in_array($p, $stop, true)) {
                continue;
            }
            $out[$p] = $p;
        }
        return array_slice(array_values($out), 0, 12);
    }
}

if (!function_exists('market_comp_score')) {
    /** امتیاز شباهت یک آگهی مرجع به توکن‌های آگهی کاربر. */
    function market_comp_score(array $row, array $tokens, string $listingCity): int
    {
        $hay = market_normalize_text(
            (string) ($row['title'] ?? '') . ' '
            . (string) ($row['category_name'] ?? '') . ' '
            . (string) ($row['category_path'] ?? '') . ' '
            . (string) ($row['attributes'] ?? '')
        );
        $score = 0;
        foreach ($tokens as $t) {
            $t = (string) $t;
            if ($t !== '' && str_contains($hay, $t)) {
                $score++;
            }
        }
        if ($listingCity !== '' && market_normalize_text((string) ($row['city'] ?? '')) === $listingCity) {
            $score += 2;
        }
        return $score;
    }
}

if (!function_exists('market_prices_stats')) {
    /**
     * آماره‌ی قیمت روی لیست مرتب‌شده‌ی قیمت‌ها.
     *
     * @param list<int> $prices
     * @return array{n:int,min?:int,p25?:int,med?:int,avg?:int,p75?:int,max?:int}
     */
    function market_prices_stats(array $prices): array
    {
        $n = count($prices);
        if ($n === 0) {
            return ['n' => 0];
        }
        $q = static function (float $p) use ($prices, $n): int {
            $idx = (int) floor(($n - 1) * $p);
            return (int) $prices[max(0, min($n - 1, $idx))];
        };
        return [
            'n'   => $n,
            'min' => (int) $prices[0],
            'p25' => $q(0.25),
            'med' => $q(0.50),
            'avg' => (int) round(array_sum($prices) / $n),
            'p75' => $q(0.75),
            'max' => (int) $prices[$n - 1],
        ];
    }
}

if (!function_exists('market_comp_attribute_hint')) {
    /**
     * استخراج خلاصه‌ی ویژگی‌های مهم یک آگهی مرجع از ستون attributes (JSON).
     * وضعیت/سلامت باتری/حافظه/گارانتی برای تعدیل دقیق‌تر قیمت حیاتی‌اند.
     *
     * @return array<string,string>
     */
    function market_comp_attribute_hint(?string $attrsJson): array
    {
        if ($attrsJson === null || $attrsJson === '') {
            return [];
        }
        $a = json_decode($attrsJson, true);
        if (!is_array($a)) {
            return [];
        }
        $wanted = ['وضعیت', 'سلامت باتری', 'حافظه', 'حافظه داخلی', 'ظرفیت', 'گارانتی', 'برند و مدل', 'رنگ'];
        $out = [];
        foreach ($a as $k => $v) {
            $k = (string) $k;
            if (!in_array($k, $wanted, true)) {
                continue;
            }
            if (is_array($v)) {
                $v = implode(' ', array_map('strval', $v));
            }
            $v = trim((string) $v);
            if ($v !== '') {
                $out[$k] = mb_substr($v, 0, 40);
            }
        }
        return $out;
    }
}

if (!function_exists('market_relevant_comps')) {
    /**
     * واکشی آگهی‌های مرجع مرتبط با آگهی کاربر از market_comps.
     *
     * @param array<string,mixed> $listing
     * @return array<string,mixed> آرایه‌ی خالی در صورت نبود دسته/داده.
     */
    function market_relevant_comps(array $listing, int $limit = 12): array
    {
        if (!function_exists('market_db_pdo')) {
            return [];
        }

        $title = (string) ($listing['title'] ?? '');
        $desc  = (string) ($listing['description'] ?? '');
        // برچسب دسته‌ی آگهی (مثل «وسایل نقلیه › خودرو») قابل‌اعتمادترین نشانه است،
        // به‌ویژه وقتی عنوان برند/مدلِ خارج از واژگان کلیدی باشد (مثل «لیفان»).
        $group = market_detect_group(
            $title . ' '
            . mb_substr($desc, 0, 140) . ' '
            . (string) ($listing['category_label'] ?? $listing['category'] ?? '')
        );
        if ($group === '') {
            return [];
        }

        try {
            $pdo = market_db_pdo();
            $stmt = $pdo->prepare(
                'SELECT title, price, city, category_name, category_path, attributes, posted_at
                 FROM `market_comps`
                 WHERE category_group = ? AND price IS NOT NULL AND price > 0
                 ORDER BY posted_at DESC
                 LIMIT 600'
            );
            $stmt->execute([$group]);
            $rows = $stmt->fetchAll();
        } catch (Throwable $e) {
            return [];
        }
        if (!$rows) {
            return [];
        }

        // تازگی داده‌ی گروه: ردیف‌ها با posted_at DESC آمده‌اند؛ ردیف اول جدیدترین است.
        $latestPosted = (string) ($rows[0]['posted_at'] ?? '');

        // حذف آگهی‌های «چند-مدلی» فروشگاهی که یک قیمت برای ده‌ها مدل می‌گذارند؛
        // این‌ها دامنه و میانگین قیمت را به‌شدت باد می‌کنند.
        $droppedAgg = 0;
        if (function_exists('market_is_aggregator_title')) {
            $clean = [];
            foreach ($rows as $r) {
                if (market_is_aggregator_title((string) ($r['title'] ?? ''))) {
                    $droppedAgg++;
                    continue;
                }
                $clean[] = $r;
            }
            $rows = $clean;
        }
        if (!$rows) {
            return [];
        }

        $listingCity = market_normalize_text((string) ($listing['city'] ?? ''));
        $tokens      = market_title_tokens($title);

        $scored = [];
        foreach ($rows as $r) {
            $scored[] = ['row' => $r, 'score' => market_comp_score($r, $tokens, $listingCity)];
        }
        usort($scored, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp((string) ($b['row']['posted_at'] ?? ''), (string) ($a['row']['posted_at'] ?? ''));
            }
            return $b['score'] <=> $a['score'];
        });

        $matched = array_values(array_filter($scored, static fn(array $s): bool => $s['score'] > 0));
        $isMatched = $matched !== [];
        $use = array_slice($isMatched ? $matched : $scored, 0, 60);

        // داده‌ی خام بیشتر برای تحلیل خود AI (نه فقط آماره): تا ۴۰ آگهی مرتبط
        // به‌همراه وضعیت/سلامت باتری/حافظه تا بتواند افت باتری تعویضی و شرایط را لحاظ کند.
        $maxSamples = 40;
        $prices  = [];
        $samples = [];
        foreach ($use as $i => $s) {
            $row = $s['row'];
            $p = (int) ($row['price'] ?? 0);
            if ($p > 0) {
                $prices[] = $p;
            }
            if ($i < $maxSamples) {
                $sample = [
                    'title' => mb_substr((string) ($row['title'] ?? ''), 0, 80),
                    'price' => $p,
                    'city'  => (string) ($row['city'] ?? ''),
                ];
                $hint = market_comp_attribute_hint(isset($row['attributes']) ? (string) $row['attributes'] : null);
                if ($hint !== []) {
                    $sample['attrs'] = $hint;
                }
                $samples[] = $sample;
            }
        }
        sort($prices);

        $ageDays = null;
        if ($latestPosted !== '') {
            $ts = strtotime($latestPosted);
            if ($ts !== false) {
                $ageDays = (int) floor((time() - $ts) / 86400);
            }
        }

        return [
            'group'          => $group,
            'group_label'    => market_group_label($group),
            'matched'        => $isMatched,
            'count'          => count($use),
            'matched_count'  => count($matched),
            'total_in_group' => count($rows),
            'dropped_aggregators' => $droppedAgg,
            'latest_posted'  => $latestPosted !== '' ? substr($latestPosted, 0, 10) : '',
            'data_age_days'  => $ageDays,
            'stats'          => market_prices_stats($prices),
            'samples'        => $samples,
        ];
    }
}

if (!function_exists('market_query_comps')) {
    /**
     * کوئری مستقیم و پارامتریک روی market_comps — مصرف‌کننده: ابزار function calling هوش مصنوعی.
     *
     * فقط خواندنی است و تمام ورودی‌ها از طریق PDO پارامتری می‌شوند. هیچ SQL خامی از AI گرفته نمی‌شود.
     *
     * @param array{group?:string,query?:string,city?:string,min_price?:int,max_price?:int,limit?:int,max_age_days?:int} $f
     * @return array<string,mixed>
     */
    function market_query_comps(array $f): array
    {
        if (!function_exists('market_db_pdo')) {
            require_once __DIR__ . '/db.php';
        }
        if (!function_exists('market_db_pdo')) {
            return ['ok' => false, 'error' => 'market_db_unavailable'];
        }

        $group = trim((string) ($f['group'] ?? ''));
        $query = trim((string) ($f['query'] ?? ''));
        $city  = trim((string) ($f['city'] ?? ''));
        $minPrice = max(0, (int) ($f['min_price'] ?? 0));
        $maxPrice = max(0, (int) ($f['max_price'] ?? 0));
        $limit    = max(1, min(40, (int) ($f['limit'] ?? 15)));
        $maxAge   = max(1, min(3650, (int) ($f['max_age_days'] ?? 120)));

        if ($group === '') {
            $group = market_detect_group($query);
        }
        if (!in_array($group, ['mobile-phones', 'cars', 'real-estate'], true)) {
            return [
                'ok'     => true,
                'group'  => '',
                'count'  => 0,
                'stats'  => ['n' => 0],
                'samples' => [],
                'note'   => 'category_out_of_scope',
            ];
        }

        try {
            $pdo = market_db_pdo();

            $stmtLatest = $pdo->prepare(
                'SELECT MAX(posted_at) FROM `market_comps` WHERE category_group = ?'
            );
            $stmtLatest->execute([$group]);
            $latestPosted = (string) ($stmtLatest->fetchColumn() ?: '');

            $stmt = $pdo->prepare(
                'SELECT title, price, city, category_name, category_path, attributes, posted_at
                 FROM `market_comps`
                 WHERE category_group = ? AND price IS NOT NULL AND price > 0
                 ORDER BY posted_at DESC
                 LIMIT 1200'
            );
            $stmt->execute([$group]);
            $rows = $stmt->fetchAll();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'market_db_error'];
        }

        // حذف آگهی‌های «چند-مدلی» فروشگاهی
        if (function_exists('market_is_aggregator_title')) {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $r): bool => !market_is_aggregator_title((string) ($r['title'] ?? ''))
            ));
        }

        $now    = time();
        $tokens = market_title_tokens($query);
        $cityN  = market_normalize_text($city);

        $scored = [];
        foreach ($rows as $r) {
            $p = (int) ($r['price'] ?? 0);
            if ($p <= 0) {
                continue;
            }
            if ($minPrice > 0 && $p < $minPrice) {
                continue;
            }
            if ($maxPrice > 0 && $p > $maxPrice) {
                continue;
            }
            $posted = (string) ($r['posted_at'] ?? '');
            if ($maxAge > 0 && $posted !== '') {
                $ts = strtotime($posted);
                if ($ts !== false && ($now - $ts) > $maxAge * 86400) {
                    continue;
                }
            }
            $scored[] = ['row' => $r, 'score' => market_comp_score($r, $tokens, $cityN)];
        }

        $matched = array_values(array_filter($scored, static fn(array $s): bool => $s['score'] > 0));
        $use     = $matched !== [] ? $matched : $scored;
        usort($use, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp((string) ($b['row']['posted_at'] ?? ''), (string) ($a['row']['posted_at'] ?? ''));
            }
            return $b['score'] <=> $a['score'];
        });
        $use = array_slice($use, 0, $limit);

        $prices  = [];
        $samples = [];
        foreach ($use as $s) {
            $row = $s['row'];
            $p   = (int) ($row['price'] ?? 0);
            if ($p > 0) {
                $prices[] = $p;
            }
            $sample = [
                'title' => mb_substr((string) ($row['title'] ?? ''), 0, 80),
                'price' => $p,
                'city'  => (string) ($row['city'] ?? ''),
            ];
            if (!empty($row['posted_at'])) {
                $sample['posted_at'] = substr((string) $row['posted_at'], 0, 10);
            }
            $hint = market_comp_attribute_hint(isset($row['attributes']) ? (string) $row['attributes'] : null);
            if ($hint !== []) {
                $sample['attrs'] = $hint;
            }
            $samples[] = $sample;
        }
        sort($prices);

        $ageDays = null;
        if ($latestPosted !== '') {
            $ts = strtotime($latestPosted);
            if ($ts !== false) {
                $ageDays = (int) floor(($now - $ts) / 86400);
            }
        }

        return [
            'ok'            => true,
            'group'         => $group,
            'group_label'   => market_group_label($group),
            'count'         => count($samples),
            'matched'       => $matched !== [],
            'latest_posted' => $latestPosted !== '' ? substr($latestPosted, 0, 10) : '',
            'data_age_days' => $ageDays,
            'stats'         => market_prices_stats($prices),
            'samples'       => $samples,
        ];
    }
}
