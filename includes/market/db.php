<?php
/**
 * سواپین — لایه‌ی دیتابیس «بازار مرجع قیمت» (market)
 *
 * این ماژول به‌صورت مستقل از includes/config.php کار می‌کند تا ابزارهای CLI بتوانند
 * بدون اجرای مایگریشن‌های خودکار از آن استفاده کنند. تنظیمات اتصال از این منابع خوانده
 * می‌شود (به‌ترتیب اولویت):
 *   ۱) ثابت‌های MARKET_DB_* / متغیرهای محیطی MARKET_DB_*
 *   ۲) در صورت نبود، از همان اعتبار دیتابیس اصلی (DB_* یا SWAPIN_DB_*)
 *
 * دیتابیس پیش‌فرض: swaapin_market (همان سرور MariaDB).
 * جدول اصلی: market_comps — آگهی‌های مرجع قیمت از منابع مختلف (divar / swaapin).
 */

declare(strict_types=1);

if (!function_exists('market_cfg')) {
    /**
     * خواندن یک مقدار تنظیمات: اول ثابت، بعد ENV.
     */
    function market_cfg(string $constant, string $env, string $default = ''): string
    {
        if (defined($constant)) {
            $v = constant($constant);
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        $e = getenv($env);
        if ($e !== false && $e !== '') {
            return $e;
        }
        return $default;
    }
}

if (!function_exists('market_db_host')) {
    function market_db_host(): string
    {
        return market_cfg('MARKET_DB_HOST', 'MARKET_DB_HOST', market_cfg('DB_HOST', 'SWAPIN_DB_HOST', 'localhost'));
    }
}

if (!function_exists('market_db_name')) {
    function market_db_name(): string
    {
        return market_cfg('MARKET_DB_NAME', 'MARKET_DB_NAME', 'swaapin_market');
    }
}

if (!function_exists('market_db_port')) {
    function market_db_port(): int
    {
        $raw = market_cfg('MARKET_DB_PORT', 'MARKET_DB_PORT', '3306');
        $port = filter_var($raw, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            throw new InvalidArgumentException('Invalid market database port');
        }
        return $port;
    }
}

if (!function_exists('market_db_user')) {
    function market_db_user(): string
    {
        return market_cfg('MARKET_DB_USER', 'MARKET_DB_USER', market_cfg('DB_USER', 'SWAPIN_DB_USER', 'root'));
    }
}

if (!function_exists('market_db_pass')) {
    function market_db_pass(): string
    {
        // رمز عبور می‌تواند خالی باشد؛ پس زنجیره‌ی fallback را دستی مدیریت می‌کنیم.
        foreach ([['MARKET_DB_PASS', 'MARKET_DB_PASS'], ['DB_PASS', 'SWAPIN_DB_PASS']] as [$const, $env]) {
            if (defined($const)) {
                return (string) constant($const);
            }
            $e = getenv($env);
            if ($e !== false) {
                return $e;
            }
        }
        return '';
    }
}

if (!function_exists('market_db_server_pdo')) {
    /** اتصال در سطح سرور (بدون انتخاب دیتابیس) — برای ساخت دیتابیس. */
    function market_db_server_pdo(): PDO
    {
        $dsn = 'mysql:host=' . market_db_host() . ';port=' . market_db_port() . ';charset=utf8mb4';
        return new PDO($dsn, market_db_user(), market_db_pass(), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
}

if (!function_exists('market_db_pdo')) {
    /** اتصال به دیتابیس بازار (cache شده). */
    function market_db_pdo(): PDO
    {
        static $pdo = null;
        if ($pdo instanceof PDO) {
            return $pdo;
        }
        $dsn = 'mysql:host=' . market_db_host() . ';port=' . market_db_port() . ';dbname=' . market_db_name() . ';charset=utf8mb4';
        $pdo = new PDO($dsn, market_db_user(), market_db_pass(), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        return $pdo;
    }
}

if (!function_exists('market_comp_schema_sql')) {
    /** SQL ساخت جدول market_comps. */
    function market_comp_schema_sql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS `market_comps` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `source`        VARCHAR(32)  NOT NULL DEFAULT '',
  `ad_id`         VARCHAR(64)  NOT NULL DEFAULT '',
  `url`           VARCHAR(1024) NOT NULL DEFAULT '',
  `category_group` VARCHAR(64) NOT NULL DEFAULT '',
  `category_slug` VARCHAR(64)  NOT NULL DEFAULT '',
  `category_name` VARCHAR(191) NOT NULL DEFAULT '',
  `category_path` VARCHAR(512) NOT NULL DEFAULT '',
  `title`         VARCHAR(512) NOT NULL DEFAULT '',
  `description`   MEDIUMTEXT   NULL,
  `price`         BIGINT       NULL,
  `price_type`    VARCHAR(32)  NOT NULL DEFAULT '',
  `currency`      VARCHAR(16)  NOT NULL DEFAULT '',
  `deposit`       BIGINT       NULL,
  `rent`          BIGINT       NULL,
  `city`          VARCHAR(64)  NOT NULL DEFAULT '',
  `district`      VARCHAR(128) NOT NULL DEFAULT '',
  `lat`           DECIMAL(11,8) NULL,
  `lng`           DECIMAL(11,8) NULL,
  `seller_type`   VARCHAR(32)  NOT NULL DEFAULT '',
  `image_count`   INT          NOT NULL DEFAULT 0,
  `attributes`    JSON         NULL,
  `posted_at`     DATETIME     NULL,
  `listed_at`     DATETIME     NULL,
  `bumped_at`     DATETIME     NULL,
  `scraped_at`    DATETIME     NULL,
  `first_seen_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_source_ad` (`source`, `ad_id`),
  KEY `idx_group`     (`category_group`),
  KEY `idx_cat_city`  (`category_slug`, `city`),
  KEY `idx_cat_price` (`category_slug`, `price`),
  KEY `idx_price`     (`price`),
  KEY `idx_posted`    (`posted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }
}

if (!function_exists('market_ai_schema_sql')) {
    /**
     * SQL جدول‌های حافظه‌ی هوش مصنوعی:
     *   - ai_estimate_log: لاگ خام تخمین‌های واقعی کاربران (ورودی + خروجی AI).
     *   - ai_memory:      خلاصه‌ی آموخته‌شده به تفکیک دامنه (سه‌گانه + عمومی).
     *
     * @return list<string>
     */
    function market_ai_schema_sql(): array
    {
        return [
            <<<'SQL'
CREATE TABLE IF NOT EXISTS `ai_estimate_log` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope`          VARCHAR(64)  NOT NULL DEFAULT 'general',
  `category_id`    INT          NOT NULL DEFAULT 0,
  `category_label` VARCHAR(191) NOT NULL DEFAULT '',
  `title`          VARCHAR(512) NOT NULL DEFAULT '',
  `description`    MEDIUMTEXT   NULL,
  `condition`      VARCHAR(32)  NOT NULL DEFAULT '',
  `city`           VARCHAR(64)  NOT NULL DEFAULT '',
  `est_value`      BIGINT       NULL,
  `est_low`        BIGINT       NULL,
  `est_high`       BIGINT       NULL,
  `confidence`     TINYINT UNSIGNED NULL,
  `ai_source`      VARCHAR(32)  NOT NULL DEFAULT '',
  `market_group`   VARCHAR(64)  NOT NULL DEFAULT '',
  `market_count`   INT          NOT NULL DEFAULT 0,
  `market_stats`   JSON         NULL,
  `user_id`        BIGINT UNSIGNED NULL,
  `processed`      TINYINT      NOT NULL DEFAULT 0,
  `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_scope_proc` (`scope`, `processed`, `id`),
  KEY `idx_created`    (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
            <<<'SQL'
CREATE TABLE IF NOT EXISTS `ai_memory` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope`        VARCHAR(64)  NOT NULL DEFAULT 'general',
  `summary`      TEXT         NULL,
  `insights`     JSON         NULL,
  `sample_count` INT          NOT NULL DEFAULT 0,
  `last_log_id`  BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `model`        VARCHAR(64)  NOT NULL DEFAULT '',
  `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_scope` (`scope`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        ];
    }
}

if (!function_exists('market_db_ensure_schema')) {
    /** ساخت دیتابیس و جدول‌ها در صورت نبود (idempotent). */
    function market_db_ensure_schema(): void
    {
        $name = market_db_name();
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new RuntimeException('نام دیتابیس بازار نامعتبر است: ' . $name);
        }
        $server = market_db_server_pdo();
        $server->exec(
            'CREATE DATABASE IF NOT EXISTS `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
        $pdo = market_db_pdo();
        $pdo->exec(market_comp_schema_sql());
        // مهاجرت: پهن‌کردن ستون url برای URLهای بلند (ترب با متن فارسی درصدی‌کدشده)
        $pdo->exec("ALTER TABLE `market_comps` MODIFY `url` VARCHAR(1024) NOT NULL DEFAULT ''");
        foreach (market_ai_schema_sql() as $sql) {
            $pdo->exec($sql);
        }
    }
}

if (!function_exists('market_int_or_null')) {
    /** تبدیل مقدار (عدد/رشته با جداکننده) به int یا null. */
    function market_int_or_null(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v)) {
            $digits = preg_replace('/[^0-9\-]/', '', $v);
            return $digits === '' || $digits === '-' ? null : (int) $digits;
        }
        return null;
    }
}

if (!function_exists('market_dt')) {
    /** تبدیل تاریخ ISO8601 به DATETIME میلادی UTC؛ در نبود مقدار null. */
    function market_dt(mixed $iso): ?string
    {
        if (!is_string($iso) || $iso === '') {
            return null;
        }
        $clean = preg_replace('/\.\d+/', '', $iso); // حذف بخش اعشاری ثانیه
        $ts = strtotime($clean);
        return $ts === false ? null : gmdate('Y-m-d H:i:s', $ts);
    }
}

if (!function_exists('market_item_title')) {
    /** عنوان ردیف صرف‌نظر از منبع (دیوار/شیپور/ایسام/ترب/باسلام/دیجی‌کالا). */
    function market_item_title(array $it): string
    {
        return (string) ($it['title'] ?? $it['productName'] ?? $it['titleFa'] ?? '');
    }
}

if (!function_exists('market_norm_price')) {
    /**
     * استخراج قیمت + واحد آن از ردیف خام. قیمت‌های ریالی (دیجی‌کالا) به تومان
     * تبدیل می‌شوند تا همه‌ی منابع یک واحد داشته باشند.
     *
     * @return array{0:?int,1:string}
     */
    function market_norm_price(array $it): array
    {
        $p = market_int_or_null(
            $it['price'] ?? $it['currentPrice'] ?? $it['buyNowPrice'] ?? $it['lowPriceToman'] ?? $it['priceToman'] ?? null
        );
        $currency = trim((string) ($it['currency'] ?? ''));
        if ($p !== null && in_array(mb_strtoupper($currency), ['IRR', 'RIAL', 'ریال'], true)) {
            return [(int) round($p / 10), 'تومان']; // ریال → تومان
        }
        return [$p, $currency];
    }
}

if (!function_exists('market_normalize_item')) {
    /**
     * تبدیل یک ردیف خام آگهی برچین/سایت به آرایه‌ی ستون‌های market_comps.
     *
     * @param array<string,mixed> $it
     * @param string $source منبع (divar / sheypoor / esam / torob / basalam / digikala)
     * @param string $group دسته‌ی اصلی درخواستی (mobile-phones / cars / real-estate)
     * @return array<string,mixed>|null در صورت نبود adId مقدار null برمی‌گرداند.
     */
    function market_normalize_item(array $it, string $source, string $group = ''): ?array
    {
        $adId = trim((string) (
            $it['adId'] ?? $it['listingId'] ?? $it['productSku'] ?? $it['productId'] ?? $it['offerId'] ?? ''
        ));
        if ($adId === '') {
            return null;
        }

        $catRaw = $it['category'] ?? null;
        // دیجی‌کالا: مسیر دسته در categoryPath (آرایه) است، نه category.
        if ($catRaw === null && isset($it['categoryPath']) && is_array($it['categoryPath'])) {
            $catRaw = implode(' > ', array_map('strval', $it['categoryPath']));
        }
        $cat  = is_array($catRaw) ? $catRaw : [];
        $loc  = is_array($it['location'] ?? null) ? $it['location'] : [];
        $attrs = (isset($it['attributes']) && is_array($it['attributes']))
            ? json_encode($it['attributes'], JSON_UNESCAPED_UNICODE)
            : null;
        [$priceVal, $priceCur] = market_norm_price($it);

        if (is_string($catRaw) && trim($catRaw) !== '') {
            // شیپور: category یک رشته‌ی مسیر است، مثل «موبایل، تبلت و لوازم > موبایل و تبلت > شیائومی».
            $path     = trim($catRaw);
            $segments = array_values(array_filter(
                array_map('trim', preg_split('/[>|\\/]+/u', $path) ?: []),
                static fn($s): bool => $s !== ''
            ));
            $slug = '';
            $name = $segments !== [] ? (string) end($segments) : '';
        } else {
            // دیوار: category آبجکتی با slug/path/nameFa است.
            $path = is_array($cat['path'] ?? null) ? implode(' / ', array_map('strval', $cat['path'])) : '';
            $slug = (string) ($cat['slug'] ?? '');
            $name = (string) ($cat['nameFa'] ?? '');
        }

        return [
            'source'        => $source,
            'ad_id'         => $adId,
            'url'           => mb_substr((string) ($it['url'] ?? $it['sourceUrl'] ?? $it['productUrl'] ?? ''), 0, 1024),
            'category_group' => $group,
            'category_slug' => $slug,
            'category_name' => mb_substr($name, 0, 191),
            'category_path' => mb_substr($path, 0, 512),
            'title'         => mb_substr(market_item_title($it), 0, 512),
            'description'   => isset($it['description']) ? (string) $it['description'] : null,
            'price'         => $priceVal,
            'price_type'    => (string) ($it['priceType'] ?? $it['listingType'] ?? ''),
            'currency'      => $priceCur,
            'deposit'       => market_int_or_null($it['deposit'] ?? null),
            'rent'          => market_int_or_null($it['rent'] ?? null),
            'city'          => (string) ($it['city'] ?? $it['vendorCity'] ?? $loc['city'] ?? ''),
            'district'      => (string) ($it['district'] ?? ''),
            'lat'           => isset($loc['lat']) ? (float) $loc['lat'] : null,
            'lng'           => isset($loc['lng']) ? (float) $loc['lng'] : null,
            'seller_type'   => (string) ($it['seller']['type'] ?? ''),
            'image_count'   => (int) ($it['imageCount'] ?? (is_array($it['images'] ?? null) ? count($it['images']) : 0)),
            'attributes'    => $attrs,
            'posted_at'     => market_dt($it['postedAt'] ?? null),
            'listed_at'     => market_dt($it['listedAt'] ?? null),
            'bumped_at'     => market_dt($it['bumpedAt'] ?? null),
            'scraped_at'    => market_dt($it['scrapedAt'] ?? null),
        ];
    }
}

if (!function_exists('market_is_aggregator_title')) {
    /**
     * تشخیص آگهی «چند-مدلی» فروشگاه‌ها که یک قیمت برای ده‌ها مدل می‌گذارند
     * (مثل «انواع سری‌های آیفون ۱۱ تا ۱۷») — این‌ها آگهی مرجع معتبر نیستند و
     * میانگین قیمت را باد می‌کنند، پس از محاسبه حذف می‌شوند.
     */
    function market_is_aggregator_title(string $title): bool
    {
        $t = trim($title);
        if ($t === '') {
            return false;
        }
        // اعداد فارسی/عربی → لاتین برای شمارش مدل‌ها
        $t = str_replace(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $t
        );
        if (mb_strpos($t, 'انواع') !== false) {
            return true;
        }
        if (mb_strpos($t, 'لیست') !== false && mb_strpos($t, 'قیمت') !== false) {
            return true;
        }
        // سه نسل/مدل «مستقل» دو-رقمی یا بیشتر = آگهی چند-مدلی
        // (عدد باید مستقل باشد تا ظرفیت‌هایی مثل 128/256 اشتباهی شمرده نشوند)
        preg_match_all('/(?<!\d)\d{2}(?!\d)/', $t, $nums);
        if (count(array_unique($nums[0] ?? [])) >= 3) {
            return true;
        }
        // تکرار زیاد نشانه‌های نسخه (pro/max/normal/…) هم نشانه‌ی آگهی چند-واریانتی است
        preg_match_all('/(pro|max|plus|mini|ultra|normal|نرمال|پرو|مکس|پلاس|پرومکس)/iu', $t, $vars);
        return count($vars[0] ?? []) >= 3;
    }
}

if (!function_exists('market_upsert_comps')) {
    /**
     * درج/به‌روزرسانی گروهی ردیف‌های market_comps.
     *
     * @param array<string,array<string,mixed>> $rows با کلید یکتا (source|ad_id)
     * @return array{inserted:int, updated:int, unchanged:int}
     */
    function market_upsert_comps(PDO $pdo, array $rows): array
    {
        $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        if ($rows === []) {
            return $stats;
        }

        $cols = array_keys(reset($rows));
        $updatable = array_values(array_diff($cols, ['source', 'ad_id']));
        $sql = 'INSERT INTO `market_comps` (`' . implode('`,`', $cols) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')'
            . ' ON DUPLICATE KEY UPDATE '
            . implode(',', array_map(static fn($c): string => "`$c`=VALUES(`$c`)", $updatable));

        $stmt = $pdo->prepare($sql);
        foreach ($rows as $row) {
            $stmt->execute(array_values($row));
            $rc = $stmt->rowCount();
            if ($rc === 1) {
                $stats['inserted']++;
            } elseif ($rc === 2) {
                $stats['updated']++;
            } else {
                $stats['unchanged']++;
            }
        }
        return $stats;
    }
}
