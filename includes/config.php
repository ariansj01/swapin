<?php

// Load environment variables
require_once __DIR__ . '/load_env.php';
define('SWAAPIN_READ_ONLY_PREVIEW', PHP_SAPI === 'cli' && defined('SWAAPIN_PREVIEW') && SWAAPIN_PREVIEW === true);
load_env(SWAAPIN_READ_ONLY_PREVIEW ? '/var/www/swapin/.env' : __DIR__ . '/../.env');

// ─── Core Configuration ────────────────────────────────────────────────────
define('APP_NAME',          'سواَپین');
define('APP_NAME_EN',       'Swapin');
define('CREDIT_UNIT',             'تومان');
define('DEFAULT_CURRENCY_CODE', 'IRT');
define('DEFAULT_CURRENCY_LABEL',  CREDIT_UNIT);
define('ADMIN_EMAIL',       getenv('SWAPIN_ADMIN_EMAIL') ?: 'Yekta.akramsani@gmail.com');
// ─── Environment Resolution (SWAPIN_ENV contract) ──────────────────────────
// Valid values (via SWAPIN_ENV env var): development | testing | production
// Default: development (safe for local work; production will fail-fast on missing env)
$_swapinRawEnv = getenv('SWAPIN_ENV');
$_swapinEnv = is_string($_swapinRawEnv) ? strtolower(trim($_swapinRawEnv)) : '';
if (!in_array($_swapinEnv, ['development', 'testing', 'production'], true)) {
    $_swapinEnv = 'development';
}
define('APP_ENV', $_swapinEnv);
unset($_swapinRawEnv, $_swapinEnv);

function app_require_env_var(string $name): string {
    $val = getenv($name);
    if ($val === false || $val === '') {
        if (APP_ENV === 'production') {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Configuration Error: Required environment variable {$name} is missing.\n";
            exit(1);
        }
        return '';
    }
    return (string)$val;
}

define('OTP_EXPIRE',        120);
define('LISTINGS_PER_PAGE', 12);
define('WELCOME_BONUS',     10000000);
define('PLATFORM_FEE_RATE', 0.01); // ۱٪ کارمزد روی معاملات موفق
define('STORE_LISTING_BONUS', 50);  // سقف اضافه برای فروشگاه‌ها

// ─── Feature Flags (فازبندی UX) ────────────────────────────────────────────
// امکانات پیشرفته به‌صورت موقت خاموش‌اند تا کاربر تازه‌وارد ابتدا «ثبت آگهی» و
// «معامله ساده» را تجربه کند. برای فعال‌سازی مجدد، مقدار را true کنید.
define('FEATURE_CLUBS',       false); // کلاب‌ها
define('FEATURE_MULTI_TRADE', false); // مبادله چندنفره (اتاق گروهی)

if (!function_exists('swaapin_feature_enabled')) {
    function swaapin_feature_enabled(string $key): bool {
        return match ($key) {
            'clubs'       => FEATURE_CLUBS,
            'multi_trade' => FEATURE_MULTI_TRADE,
            default       => false,
        };
    }
}

// ─── APP_URL (Production: fail-fast on missing) ────────────────────────────
$_swapinAppUrl = getenv('SWAPIN_APP_URL');
if ($_swapinAppUrl === false || $_swapinAppUrl === '') {
    if (APP_ENV === 'production') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Configuration Error: SWAPIN_APP_URL is required in production.\n";
        exit(1);
    }
    $_swapinAppUrl = 'http://localhost/swaapin';
}
// محافظ چند‌دامنه‌ای (فقط محیط‌های غیر production):
// اگر دامنه‌ی APP_URL با دامنه‌ی درخواست یکی نباشد (مثلاً .env پروداکشن روی
// استیجینگ کپی شده باشد)، همه‌ی لینک‌ها و ریدایرکت‌ها کاربر را به دامنه‌ی
// دیگری می‌فرستند و سشن از دست می‌رود. در این حالت دامنه/اسکیمای درخواست
// جایگزین می‌شود و مسیر پایه‌ی تنظیم‌شده حفظ می‌گردد.
if (APP_ENV !== 'production' && PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST'])) {
    $_swapinCfgHost = strtolower((string)parse_url((string)$_swapinAppUrl, PHP_URL_HOST));
    $_swapinReqHost = strtolower((string)preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST']));
    if ($_swapinCfgHost !== '' && $_swapinReqHost !== '' && $_swapinCfgHost !== $_swapinReqHost) {
        $_swapinHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443
            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
        $_swapinBasePath = rtrim((string)parse_url((string)$_swapinAppUrl, PHP_URL_PATH), '/');
        error_log(sprintf(
            '[config] APP_URL host mismatch (%s != %s); using request host instead.',
            $_swapinCfgHost,
            $_swapinReqHost
        ));
        $_swapinAppUrl = ($_swapinHttps ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_swapinBasePath;
    }
    unset($_swapinCfgHost, $_swapinReqHost, $_swapinHttps, $_swapinBasePath);
}
define('APP_URL', rtrim((string)$_swapinAppUrl, '/'));
unset($_swapinAppUrl);

$_swapinAppHost = strtolower((string)parse_url(APP_URL, PHP_URL_HOST));
define(
    'APP_IS_STAGING',
    APP_ENV === 'testing' || preg_match('/^(?:stage|staging)\./', $_swapinAppHost) === 1
);
unset($_swapinAppHost);

define('RETIRED_TEST_PAGE_SLUGS', ['test', 'test-final', 'seo-test-page', 'about-gol']);

if (APP_IS_STAGING && !headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
}

define('LOGO_URL',          APP_URL . '/src/img/swapin-dark-png.png');
define('UPLOAD_URL',        APP_URL . '/uploads/');
define('UPLOAD_DIR',        __DIR__ . '/../uploads');
define('STORAGE_DIR',       __DIR__ . '/../storage');
define('PRIVATE_UPLOAD_DIR', STORAGE_DIR . '/private');
define('MAX_IMAGES',        8);
define('WALLET_TOPUP_URL', APP_URL . '/wallet?action=topup'); // آدرس صفحه شارژ کیف پول

// ─── Database (Production: fail-fast on missing credentials) ───────────────
$_swapinDbHost = getenv('SWAPIN_DB_HOST');
$_swapinDbName = getenv('SWAPIN_DB_NAME');
$_swapinDbUser = getenv('SWAPIN_DB_USER');
$_swapinDbPass = getenv('SWAPIN_DB_PASS');

if (APP_ENV === 'production') {
    foreach ([
        'SWAPIN_DB_HOST' => $_swapinDbHost,
        'SWAPIN_DB_NAME' => $_swapinDbName,
        'SWAPIN_DB_USER' => $_swapinDbUser,
    ] as $_k => $_v) {
        if ($_v === false || $_v === '') {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Configuration Error: Required database environment variable {$_k} is missing.\n";
            exit(1);
        }
    }
}

define('DB_HOST', ($_swapinDbHost !== false && $_swapinDbHost !== '') ? (string)$_swapinDbHost : 'localhost');
define('DB_NAME', ($_swapinDbName !== false && $_swapinDbName !== '') ? (string)$_swapinDbName : 'kala_b_kala');
define('DB_USER', ($_swapinDbUser !== false && $_swapinDbUser !== '') ? (string)$_swapinDbUser : 'root');
define('DB_PASS', ($_swapinDbPass !== false && $_swapinDbPass !== '') ? (string)$_swapinDbPass : '');
define('DB_CHAR', 'utf8mb4');
unset($_swapinDbHost, $_swapinDbName, $_swapinDbUser, $_swapinDbPass);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/remember_device.php';
require_once __DIR__ . '/page_cache.php';
send_security_headers();

// ─── Session ───────────────────────────────────────────────────────────────
if (!defined('SKIP_SESSION') && session_status() === PHP_SESSION_NONE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

    $sessDir = STORAGE_DIR . '/sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0755, true);
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
    } elseif (function_exists('sys_get_temp_dir')) {
        $alt = sys_get_temp_dir() . '/swapin_sess_' . substr(md5(__DIR__), 0, 8);
        if (!is_dir($alt)) @mkdir($alt, 0755, true);
        if (is_dir($alt) && is_writable($alt)) session_save_path($alt);
    }
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');

    // Bank gateways usually return to the callback with a cross-site POST.
    // SameSite=None keeps the existing session attached on that return trip.
    $sameSite = $https ? 'None' : 'Lax';

    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_secure', $https ? '1' : '0');
    ini_set('session.cookie_samesite', $sameSite);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => $sameSite,
    ]);
    session_start();
}

// First observed touch only. Referrer is reduced to a coarse channel; neither
// the full URL nor its host enters the analytics stream. No referrer is unknown.
if (session_status() === PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/acquisition.php';
    swaapin_capture_acquisition(
        $_SESSION,
        $_GET,
        (string)($_SERVER['HTTP_REFERER'] ?? ''),
        (string)parse_url(APP_URL, PHP_URL_HOST)
    );
}

// ─── Error handling ────────────────────────────────────────────────────────
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_DIR . '/logs/error.log');

// #region debug-point homepage-500-bootstrap
if (!defined('SWAPIN_REQUEST_ID')) {
    define('SWAPIN_REQUEST_ID', bin2hex(random_bytes(6)));
}
// زمان شروع درخواست برای اندازه‌گیری زمان پاسخ (فاز مانیتورینگ)
if (!defined('SWAPIN_REQ_START')) {
    define('SWAPIN_REQ_START', microtime(true));
}

// ─── Auto-run migrations ───────────────────────────────────────────────────
// Run only in CLI, or when explicitly requested (?migrate=1), or occasionally ONLY in development
// NEVER auto-run migrations in testing or production environments
$_isDevEnv = (APP_ENV === 'development');
$shouldMigrate = defined('STDIN')
    || (isset($_GET['migrate']) && $_GET['migrate'] === '1')
    || ($_isDevEnv && mt_rand(1, 20) === 1);
unset($_isDevEnv);
if ($shouldMigrate && !SWAAPIN_READ_ONLY_PREVIEW) {
    try {
    // Add trade_rating column to reviews table if it doesn't exist
    $reviewColumns = db_table_columns('reviews');
    if (!in_array('trade_rating', $reviewColumns)) {
        DB::query('ALTER TABLE `reviews` ADD COLUMN `trade_rating` TINYINT UNSIGNED NULL COMMENT "1-5" AFTER `rating`');
    }
    
    // Add missing trade_offers columns if they don't exist
    $tradeOffersCols = db_table_columns('trade_offers');
    if (!in_array('offer_type', $tradeOffersCols)) {
        try {
            DB::query("ALTER TABLE `trade_offers` ADD COLUMN `offer_type` ENUM('item','message','swap','buy') COLLATE utf8mb4_unicode_ci DEFAULT 'item' AFTER `offer_listing_id`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-offer-type', ['msg' => $e->getMessage()]);
        }
    } else {
        try {
            $toInfo = DB::fetch("SHOW CREATE TABLE `trade_offers`");
            if ($toInfo && !empty($toInfo['Create Table'])) {
                $needsSwap = (strpos($toInfo['Create Table'], "'swap'") === false);
                $needsBuy  = (strpos($toInfo['Create Table'], "'buy'") === false);
                $needsMsg  = (strpos($toInfo['Create Table'], "'message'") === false);
                if ($needsSwap || $needsBuy || $needsMsg) {
                    DB::query("ALTER TABLE `trade_offers` MODIFY COLUMN `offer_type` ENUM('item','message','swap','buy') COLLATE utf8mb4_unicode_ci DEFAULT 'item'");
                }
            }
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-offer-type-modify', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('buy_price', $tradeOffersCols)) {
        try {
            DB::query("ALTER TABLE `trade_offers` ADD COLUMN `buy_price` DECIMAL(15,0) UNSIGNED DEFAULT 0 COMMENT 'Buy offer price in Toman' AFTER `offer_credit`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-buy-price', ['msg' => $e->getMessage()]);
        }
    }
    $tradeOffersCols = db_table_columns('trade_offers');
    if (!in_array('flow_type', $tradeOffersCols)) {
        try {
            DB::query("ALTER TABLE `trade_offers` ADD COLUMN `flow_type` ENUM('user_to_user','user_to_store') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'user_to_user' AFTER `offer_type`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-flow-type', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('counter_offer_credit', $tradeOffersCols)) {
        try {
            DB::query("ALTER TABLE `trade_offers` ADD COLUMN `counter_offer_credit` DECIMAL(15,0) DEFAULT NULL COMMENT 'Store counter-offer cash diff in Toman' AFTER `offer_credit`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-counter-offer-credit', ['msg' => $e->getMessage()]);
        }
    }
    try {
        $toStatusInfo = DB::fetch("SHOW CREATE TABLE `trade_offers`");
        if ($toStatusInfo && !empty($toStatusInfo['Create Table'])) {
            $createSql = $toStatusInfo['Create Table'];
            $needsNegotiating = (strpos($createSql, "'negotiating'") === false);
            $needsCounter = (strpos($createSql, "'counter_offered'") === false);
            if ($needsNegotiating || $needsCounter) {
                DB::query("ALTER TABLE `trade_offers` MODIFY COLUMN `status` VARCHAR(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending'");
            }
        }
    } catch (Throwable $e) {
        swapin_debug_log('migration-error-offer-status', ['msg' => $e->getMessage()]);
    }
    if (!db_has_table('store_offer_messages')) {
        try {
            DB::query("
                CREATE TABLE `store_offer_messages` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `offer_id` INT UNSIGNED NOT NULL,
                    `user_id` INT UNSIGNED NOT NULL,
                    `type` ENUM('text','counter_offer','system') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'text',
                    `body` TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
                    `meta` JSON DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_store_offer_msg_offer` (`offer_id`),
                    KEY `idx_store_offer_msg_user` (`user_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-offer-messages', ['msg' => $e->getMessage()]);
        }
    }

    // Extend content_pages.index_status to support 410 Gone and 301 Redirect states
    if (db_has_table('content_pages')) {
        try {
            $cpInfo = DB::fetch("SHOW CREATE TABLE `content_pages`");
            if ($cpInfo && !empty($cpInfo['Create Table'])) {
                $cpSql = $cpInfo['Create Table'];
                if (strpos($cpSql, "'gone'") === false || strpos($cpSql, "'redirect'") === false) {
                    DB::query("ALTER TABLE `content_pages` MODIFY COLUMN `index_status` ENUM('index','noindex','gone','redirect') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'index'");
                }
            }
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-content-pages-index-status', ['msg' => $e->getMessage()]);
        }
    }

    // Add onboarding columns to users table if they don't exist
    $usersColumns = db_table_columns('users');
    if (!in_array('onboarding_completed', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `onboarding_completed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `updated_at`');
    }
    if (!in_array('primary_goal', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `primary_goal` ENUM("swap","buy","sell","any") COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `onboarding_completed`');
    }
    if (!in_array('interested_categories', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `interested_categories` JSON DEFAULT NULL COMMENT "Array of category IDs" AFTER `primary_goal`');
    }
    if (!in_array('typical_value_range', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `typical_value_range` VARCHAR(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `interested_categories`');
    }
    if (!in_array('can_ship', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `can_ship` TINYINT(1) DEFAULT NULL AFTER `typical_value_range`');
    }
    if (!in_array('google_id', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `google_id` VARCHAR(191) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `email`');
    }
    if (!in_array('phone_verified_at', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `phone_verified_at` DATETIME DEFAULT NULL AFTER `phone`');
    }
    if (!in_array('email_verified_at', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `email_verified_at` DATETIME DEFAULT NULL AFTER `google_id`');
    }
    if (!in_array('phone_verified_at', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `phone_verified_at` DATETIME DEFAULT NULL AFTER `phone`');
    }
    if (!in_array('permissions', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `permissions` JSON DEFAULT NULL AFTER `role`');
    }
    if (!in_array('tour_seen_at', $usersColumns)) {
        DB::query('ALTER TABLE `users` ADD COLUMN `tour_seen_at` DATETIME DEFAULT NULL COMMENT "زمان مشاهده تور معرفی داشبورد" AFTER `updated_at`');
    }
    if (!db_has_index('users', 'uq_google_id')) {
        DB::query('ALTER TABLE `users` ADD UNIQUE KEY `uq_google_id` (`google_id`)');
    }

    try {
        $usersColInfo = DB::fetch(
            "SELECT COLUMN_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email' LIMIT 1"
        );
        if ($usersColInfo && strtoupper($usersColInfo['IS_NULLABLE']) === 'NO') {
            $colType = $usersColInfo['COLUMN_TYPE'] ?: 'VARCHAR(255)';
            DB::query(
                "ALTER TABLE `users` MODIFY COLUMN `email` {$colType} COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'User email address (NULL when registered by phone)'"
            );
            swapin_debug_log('migration-users-email-nullable', ['applied' => true, 'type' => $colType]);
        }
    } catch (Throwable $e) {
        swapin_debug_log('migration-users-email-nullable-failed', ['msg' => $e->getMessage()]);
    }
    
    // Create payments table for SEP gateway
    if (!db_has_table('payments')) {
        DB::query('
            CREATE TABLE `payments` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT UNSIGNED NOT NULL,
                `type` ENUM("wallet_topup","listing_promotion") COLLATE utf8mb4_unicode_ci NOT NULL,
                `amount` DECIMAL(12,0) NOT NULL,
                `res_num` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `ref_num` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `trace_no` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `state` VARCHAR(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `status` ENUM("pending","success","failed","canceled","processing_failed") COLLATE utf8mb4_unicode_ci DEFAULT "pending",
                `gateway` VARCHAR(50) COLLATE utf8mb4_unicode_ci DEFAULT "sep",
                `meta` JSON DEFAULT NULL,
                `processed_at` DATETIME DEFAULT NULL,
                `last_error` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_payments_resnum` (`res_num`),
                KEY `idx_payments_user` (`user_id`),
                KEY `idx_payments_refnum` (`ref_num`),
                CONSTRAINT `fk_payments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }

    // Fix: Add `subscription_purchase` to payments.type ENUM
    if (db_has_table('payments')) {
        $paymentTableInfo = DB::fetch("SHOW CREATE TABLE `payments`");
        if ($paymentTableInfo && !empty($paymentTableInfo['Create Table']) && strpos($paymentTableInfo['Create Table'], "'subscription_purchase'") === false) {
            try {
                DB::query("ALTER TABLE `payments` MODIFY COLUMN `type` ENUM('wallet_topup','listing_promotion','subscription_purchase') COLLATE utf8mb4_unicode_ci NOT NULL");
            } catch (Throwable $e) {
                // Ignore if it fails, maybe another request is already doing it
                swapin_debug_log('migration-error-payments-type', ['msg' => $e->getMessage()]);
            }
        }
        if ($paymentTableInfo && !empty($paymentTableInfo['Create Table'])) {
            $needsProcessingFailed = strpos($paymentTableInfo['Create Table'], "'processing_failed'") === false;
            $needsExpired = strpos($paymentTableInfo['Create Table'], "'expired'") === false;
            if ($needsProcessingFailed || $needsExpired) {
                try {
                    DB::query("ALTER TABLE `payments` MODIFY COLUMN `status` ENUM('pending','success','failed','canceled','processing_failed','expired') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending'");
                } catch (Throwable $e) {
                    swapin_debug_log('migration-error-payments-status', ['msg' => $e->getMessage()]);
                }
            }
        }
        if (!db_has_column('payments', 'processed_at')) {
            try {
                DB::query("ALTER TABLE `payments` ADD COLUMN `processed_at` DATETIME DEFAULT NULL AFTER `meta`");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-payments-processed-at', ['msg' => $e->getMessage()]);
            }
        }
        if (!db_has_column('payments', 'last_error')) {
            try {
                DB::query("ALTER TABLE `payments` ADD COLUMN `last_error` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `processed_at`");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-payments-last-error', ['msg' => $e->getMessage()]);
            }
        }
    }

    // Create discount_codes table (کد تخفیف)
    if (!db_has_table('discount_codes')) {
        try {
            DB::query('
                CREATE TABLE `discount_codes` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `code` VARCHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `type` ENUM("amount","percent") COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT "percent",
                    `value` DECIMAL(15,0) NOT NULL DEFAULT 0,
                    `max_discount` DECIMAL(15,0) DEFAULT NULL COMMENT "سقف تخفیف درصدی (تومان)",
                    `max_uses` INT UNSIGNED DEFAULT NULL COMMENT "حداکثر تعداد استفاده (NULL = نامحدود)",
                    `used_count` INT UNSIGNED NOT NULL DEFAULT 0,
                    `starts_at` DATETIME DEFAULT NULL,
                    `expires_at` DATETIME DEFAULT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_discount_code` (`code`),
                    KEY `idx_discount_active` (`is_active`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ');
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-discount-codes', ['msg' => $e->getMessage()]);
        }
    }

    if (db_has_table('wallet_transactions')) {
        $walletTableInfo = DB::fetch("SHOW CREATE TABLE `wallet_transactions`");
        if ($walletTableInfo && !empty($walletTableInfo['Create Table']) && strpos($walletTableInfo['Create Table'], "'payment'") === false) {
            try {
                DB::query("ALTER TABLE `wallet_transactions` MODIFY COLUMN `ref_type` ENUM('none','trade','trade_offer','listing','subscription_order','listing_bump','inspection_request','external','payment') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none' COMMENT 'Entity type that ref_id points to'");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-wallet-ref-type', ['msg' => $e->getMessage()]);
            }
        }
        if (!db_has_column('wallet_transactions', 'payment_id')) {
            try {
                DB::query("ALTER TABLE `wallet_transactions` ADD COLUMN `payment_id` INT UNSIGNED DEFAULT NULL AFTER `ref_id`");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-wallet-payment-id', ['msg' => $e->getMessage()]);
            }
        }
        if ($walletTableInfo && !empty($walletTableInfo['Create Table']) && strpos($walletTableInfo['Create Table'], "'promotion'") === false) {
            try {
                DB::query("ALTER TABLE `wallet_transactions` MODIFY COLUMN `type` ENUM('deposit','withdraw','trade_credit','trade_debit','fee','refund','subscription','promotion','store_order') COLLATE utf8mb4_unicode_ci NOT NULL");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-wallet-type', ['msg' => $e->getMessage()]);
            }
        }
        if (!db_has_column('wallet_transactions', 'bank_ref_num')) {
            try {
                DB::query("ALTER TABLE `wallet_transactions` ADD COLUMN `bank_ref_num` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `payment_id`");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-wallet-bank-ref-num', ['msg' => $e->getMessage()]);
            }
        }
        if (db_has_column('wallet_transactions', 'payment_id') && !db_has_index('wallet_transactions', 'idx_wallet_payment')) {
            try {
                DB::query("ALTER TABLE `wallet_transactions` ADD KEY `idx_wallet_payment` (`payment_id`)");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-wallet-payment-index', ['msg' => $e->getMessage()]);
            }
        }
        if ($walletTableInfo && !empty($walletTableInfo['Create Table']) && strpos($walletTableInfo['Create Table'], 'fk_wallet_payment') === false && db_has_column('wallet_transactions', 'payment_id')) {
            try {
                DB::query("ALTER TABLE `wallet_transactions` ADD CONSTRAINT `fk_wallet_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-wallet-payment-fk', ['msg' => $e->getMessage()]);
            }
        }
    }
    
    
    // Add new columns to trades table if they don't exist
    $tradesColumns = db_table_columns('trades');
    if (!in_array('step', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `step` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT "1=offer_accepted,2=fee_payment,3=diff_payment,4=contract,5=shipping,6=tracking,7=delivered,8=rating,9=completed" AFTER `status`');
    }
    if (!in_array('fee_paid', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `fee_paid` TINYINT(1) NOT NULL DEFAULT 0 AFTER `step`');
    }
    if (!in_array('user_a_fee_paid', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_a_fee_paid` TINYINT(1) NOT NULL DEFAULT 0 AFTER `fee_paid`');
    }
    if (!in_array('user_b_fee_paid', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_b_fee_paid` TINYINT(1) NOT NULL DEFAULT 0 AFTER `user_a_fee_paid`');
    }
    if (in_array('fee_paid', $tradesColumns)) {
        DB::query('UPDATE `trades` SET `user_a_fee_paid` = 1, `user_b_fee_paid` = 1 WHERE `fee_paid` = 1 AND (`user_a_fee_paid` = 0 OR `user_b_fee_paid` = 0)');
    }
    if (!in_array('diff_paid', $tradesColumns)) {
        $afterFeeCol = in_array('user_b_fee_paid', $tradesColumns) ? 'user_b_fee_paid' : 'fee_paid';
        DB::query("ALTER TABLE `trades` ADD COLUMN `diff_paid` TINYINT(1) NOT NULL DEFAULT 0 AFTER `{$afterFeeCol}`");
    }
    if (!in_array('user_a_shipping_date', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_a_shipping_date` DATE DEFAULT NULL AFTER `shipping_method`');
    }
    if (!in_array('user_a_shipping_time', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_a_shipping_time` TIME DEFAULT NULL AFTER `user_a_shipping_date`');
    }
    if (!in_array('user_b_shipping_date', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_b_shipping_date` DATE DEFAULT NULL AFTER `user_a_shipping_time`');
    }
    if (!in_array('user_b_shipping_time', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_b_shipping_time` TIME DEFAULT NULL AFTER `user_b_shipping_date`');
    }
    if (!in_array('user_a_shipping_method', $tradesColumns)) {
        DB::query("ALTER TABLE `trades` ADD COLUMN `user_a_shipping_method` ENUM('in_person','post','tipax','courier') DEFAULT NULL AFTER `user_b_shipping_time`");
    }
    if (!in_array('user_b_shipping_method', $tradesColumns)) {
        DB::query("ALTER TABLE `trades` ADD COLUMN `user_b_shipping_method` ENUM('in_person','post','tipax','courier') DEFAULT NULL AFTER `user_a_shipping_method`");
    }
    if (!in_array('proposed_shipping_date', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `proposed_shipping_date` DATE DEFAULT NULL AFTER `user_b_shipping_time`');
    }
    if (!in_array('proposed_shipping_time', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `proposed_shipping_time` TIME DEFAULT NULL AFTER `proposed_shipping_date`');
    }
    if (!in_array('user_a_delivered', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_a_delivered` TINYINT(1) NOT NULL DEFAULT 0 AFTER `tracking_code_b`');
    }
    if (!in_array('user_b_delivered', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_b_delivered` TINYINT(1) NOT NULL DEFAULT 0 AFTER `user_a_delivered`');
    }
    if (!in_array('trade_rated', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `trade_rated` TINYINT(1) NOT NULL DEFAULT 0 AFTER `user_b_delivered`');
    }
    if (!in_array('user_a_received', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_a_received` TINYINT(1) NOT NULL DEFAULT 0 AFTER `trade_rated`');
    }
    if (!in_array('user_b_received', $tradesColumns)) {
        DB::query('ALTER TABLE `trades` ADD COLUMN `user_b_received` TINYINT(1) NOT NULL DEFAULT 0 AFTER `user_a_received`');
    }
    if (!in_array('selected_payment_method', $tradesColumns)) {
        DB::query("ALTER TABLE `trades` ADD COLUMN `selected_payment_method` ENUM('in_person','bnpl','cash') DEFAULT NULL AFTER `user_b_received`");
    }
    if (!in_array('selected_shipping_method', $tradesColumns)) {
        DB::query("ALTER TABLE `trades` ADD COLUMN `selected_shipping_method` ENUM('courier','post','swapin_secure') DEFAULT NULL AFTER `selected_payment_method`");
    }
    // credit_diff can be negative (B worth more than A) and listing values can exceed INT range.
    db_ensure_signed_money_column('trades', 'credit_diff', 'مابه‌التفاوت ارزش آگهی‌ها (تومان)');
    db_ensure_signed_money_column('listings', 'estimated_value', 'ارزش تقریبی آگهی (تومان)');
    db_ensure_signed_money_column('trade_offers', 'offer_credit', 'مبلغ نقدی پیشنهاد (تومان)');
    
    // Create secure_room_messages table if it doesn't exist
    if (!db_has_table('secure_room_messages')) {
        DB::query('
            CREATE TABLE `secure_room_messages` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `trade_id` INT UNSIGNED NOT NULL,
                `user_id` INT UNSIGNED NOT NULL,
                `type` ENUM("text","image","file","pdf","video") COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT "text",
                `body` TEXT COLLATE utf8mb4_unicode_ci,
                `file_path` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_secure_trade` (`trade_id`),
                KEY `idx_secure_user` (`user_id`),
                CONSTRAINT `fk_secure_trade` FOREIGN KEY (`trade_id`) REFERENCES `trades` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_secure_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }
    
    // Create listing_promotions table if it doesn't exist
    if (!db_has_table('listing_promotions')) {
        DB::query('
            CREATE TABLE `listing_promotions` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `listing_id` INT UNSIGNED NOT NULL,
                `user_id` INT UNSIGNED NOT NULL,
                `plan` ENUM("boost","featured","vip","targeted","ai","gold") COLLATE utf8mb4_unicode_ci NOT NULL,
                `starts_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `ends_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `amount_paid` DECIMAL(12,0) NOT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_promo_listing` (`listing_id`),
                KEY `idx_promo_user` (`user_id`),
                CONSTRAINT `fk_promo_listing` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_promo_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }
    
    // Add promotion columns to listings table if they don't exist
    $listingsColumns = db_table_columns('listings');
    if (!in_array('listing_mode', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `listing_mode` ENUM('swap','sell','both') COLLATE utf8mb4_unicode_ci DEFAULT 'swap' AFTER `want_type`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-mode', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('sell_price', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `sell_price` DECIMAL(15,0) UNSIGNED DEFAULT 0 COMMENT 'Price in Toman if sell mode' AFTER `listing_mode`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-sell-price', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('review_status', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `review_status` ENUM('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'approved' AFTER `status`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-review-status', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('review_note', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `review_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `review_status`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-review-note', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('vip_until', $listingsColumns)) {
        DB::query('ALTER TABLE `listings` ADD COLUMN `vip_until` TIMESTAMP NULL DEFAULT NULL AFTER `featured_until`');
    }
    if (!in_array('targeted_until', $listingsColumns)) {
        DB::query('ALTER TABLE `listings` ADD COLUMN `targeted_until` TIMESTAMP NULL DEFAULT NULL AFTER `vip_until`');
    }
    if (!in_array('ai_promo_until', $listingsColumns)) {
        DB::query('ALTER TABLE `listings` ADD COLUMN `ai_promo_until` TIMESTAMP NULL DEFAULT NULL AFTER `targeted_until`');
    }
    if (!in_array('latitude', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `latitude` DECIMAL(10,7) DEFAULT NULL AFTER `city`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-latitude', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('longitude', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `longitude` DECIMAL(10,7) DEFAULT NULL AFTER `latitude`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-longitude', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('neighborhood', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `neighborhood` VARCHAR(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `longitude`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-neighborhood', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('listing_attrs', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `listing_attrs` JSON DEFAULT NULL COMMENT 'Type-specific fields (real estate, car, etc.)' AFTER `neighborhood`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-attrs', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('subcategory_id', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `subcategory_id` INT UNSIGNED DEFAULT NULL COMMENT 'Leaf category (categories.id child of category_id)' AFTER `category_id`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-subcategory-id', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('brand_id', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `brand_id` INT UNSIGNED DEFAULT NULL COMMENT 'catalog_nodes brand node' AFTER `listing_attrs`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-brand-id', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('model_id', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `model_id` INT UNSIGNED DEFAULT NULL COMMENT 'catalog_nodes model node' AFTER `brand_id`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-model-id', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('trim_id', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `trim_id` INT UNSIGNED DEFAULT NULL COMMENT 'catalog_nodes trim node' AFTER `model_id`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-trim-id', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('want_category_id', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `want_category_id` INT UNSIGNED DEFAULT NULL COMMENT 'Structured desired category (architecture doc 8-4)' AFTER `want_type`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-want-category-id', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('want_location_id', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `want_location_id` INT UNSIGNED DEFAULT NULL COMMENT 'Structured desired location (architecture doc 8-4)' AFTER `want_category_id`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-want-location-id', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('status_changed_at', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `status_changed_at` DATETIME DEFAULT NULL COMMENT 'When status last changed away from active (SEO 30-day window, Q17)' AFTER `status`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-status-changed-at', ['msg' => $e->getMessage()]);
        }
    }
    // منبع آگهی (سند موجودی واقعی): user = کاربر واقعی، import = آگهی نمونه/ایمپورتی (seed).
    // آگهی seed در «موجودی واقعی» صفحات، آستانهٔ ایندکس و سایت‌مپ شمرده نمی‌شود.
    if (!in_array('source', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `source` VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'user' COMMENT 'Listing origin: user|import (seed)' AFTER `status`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-source', ['msg' => $e->getMessage()]);
        }
    }
    // نگاشت ریدایرکت ۳۰۱ تأییدشدهٔ آگهی‌های غیرفعال (سند — Q17): آگهی → مقصد ۲۰۰ ایندکس‌پذیر.
    if (!db_has_table('listing_redirects')) {
        try {
            DB::query("
                CREATE TABLE `listing_redirects` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `listing_id` INT UNSIGNED NOT NULL,
                    `target_url` VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `reason` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `approved_by` INT UNSIGNED DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_listing_redirect_listing` (`listing_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-redirects-create', ['msg' => $e->getMessage()]);
        }
    }
    if (!db_has_index('listings', 'idx_listing_catalog') && db_has_column('listings', 'brand_id')) {
        try {
            DB::query('ALTER TABLE `listings` ADD KEY `idx_listing_catalog` (`brand_id`, `model_id`, `trim_id`)');
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-idx-listing-catalog', ['msg' => $e->getMessage()]);
        }
    }
    if (!db_has_index('listings', 'idx_listing_geo') && db_has_column('listings', 'latitude') && db_has_column('listings', 'longitude')) {
        try {
            DB::query('ALTER TABLE `listings` ADD KEY `idx_listing_geo` (`latitude`, `longitude`)');
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-idx-listing-geo', ['msg' => $e->getMessage()]);
        }
    }
    if (!db_has_index('listings', 'idx_review_status') && in_array('review_status', $listingsColumns)) {
        try {
            DB::query("ALTER TABLE `listings` ADD KEY `idx_review_status` (`review_status`)");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-idx-review', ['msg' => $e->getMessage()]);
        }
    }
    try {
        $colInfo = DB::fetch("SHOW COLUMNS FROM `listings` LIKE 'estimated_value'");
        $currentType = $colInfo['Type'] ?? '';
        if (stripos($currentType, 'decimal(10,2)') !== false || stripos($currentType, 'decimal(11,') !== false || stripos($currentType, 'decimal(12,') !== false) {
            DB::query('ALTER TABLE `listings` MODIFY COLUMN `estimated_value` DECIMAL(14,2) NOT NULL DEFAULT 0.00');
        }
    } catch (Throwable $e) {
        swapin_debug_log('migration_estimated_value', ['error' => $e->getMessage()]);
    }

    // Create wallet_transactions table if it doesn't exist
    if (!db_has_table('wallet_transactions')) {
        try {
            DB::query("
                CREATE TABLE `wallet_transactions` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `type` ENUM('deposit','withdraw','trade_credit','trade_debit','fee','refund','subscription','promotion','store_order') COLLATE utf8mb4_unicode_ci NOT NULL,
                    `ref_type` ENUM('none','trade','trade_offer','listing','subscription_order','listing_bump','inspection_request','external','payment') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none' COMMENT 'Entity type that ref_id points to',
                    `amount` DECIMAL(12,2) NOT NULL,
                    `balance_after` DECIMAL(12,2) NOT NULL,
                    `currency_code` CHAR(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'IRT' COMMENT 'ISO 4217 (ledger in Toman)',
                    `currency` VARCHAR(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'تومان' COMMENT 'Display unit label',
                    `note` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `ref_id` INT UNSIGNED DEFAULT NULL COMMENT 'ID within ref_type table (see ref_type column)',
                    `payment_id` INT UNSIGNED DEFAULT NULL,
                    `bank_ref_num` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `trade_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK trades.id when trade-related',
                    `listing_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK listings.id when listing-related',
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_wallet_user` (`user_id`),
                    KEY `idx_wallet_ref` (`ref_type`,`ref_id`),
                    KEY `idx_wallet_trade` (`trade_id`),
                    KEY `idx_wallet_listing` (`listing_id`),
                    KEY `idx_wallet_payment` (`payment_id`),
                    CONSTRAINT `fk_wallet_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-wallet-transactions-create', ['msg' => $e->getMessage()]);
        }
    }

    // Add missing KYC & user columns if they don't exist
    $usersCols = db_table_columns('users');
    if (!in_array('kyc_status', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `kyc_status` ENUM('none','pending','approved','rejected') COLLATE utf8mb4_unicode_ci DEFAULT 'none' AFTER `bank_account`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-kyc-status', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('bump_credits', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `bump_credits` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Remaining free listing-promotion credits from active subscription' AFTER `subscription_until`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-bump-credits', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('seller_type', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `seller_type` ENUM('personal','store') COLLATE utf8mb4_unicode_ci DEFAULT 'personal' AFTER `kyc_status`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-seller-type', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('provider_type', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `provider_type` ENUM('normal_store','real_estate','car_dealer','corporate') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal_store' AFTER `seller_type`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-provider-type', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_name', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_name` VARCHAR(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_type`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-name', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_slug', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_slug` VARCHAR(140) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'SEO slug for store profile page' AFTER `store_name`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-slug', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_login', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_login` VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Store panel login username' AFTER `store_slug`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-login', ['msg' => $e->getMessage()]);
        }
    }
    if (!db_has_index('users', 'idx_store_login') && in_array('store_login', db_table_columns('users'))) {
        try {
            DB::query("ALTER TABLE `users` ADD UNIQUE KEY `idx_store_login` (`store_login`)");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-idx-store-login', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_description', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_description` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `store_slug`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-desc', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_banner', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_banner` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'uploaded banner filename' AFTER `store_description`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-banner', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_address', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_address` VARCHAR(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `store_banner`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-address', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_phone', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_phone` VARCHAR(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'store landline phone' AFTER `store_address`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-phone', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_website', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_website` VARCHAR(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `store_phone`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-website', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_instagram', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_instagram` VARCHAR(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `store_website`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-instagram', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_telegram', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_telegram` VARCHAR(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `store_instagram`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-telegram', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_opening_hours', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_opening_hours` VARCHAR(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `store_telegram`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-hours', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_lat', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_lat` DECIMAL(10,7) DEFAULT NULL AFTER `store_opening_hours`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-lat', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('store_lng', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `store_lng` DECIMAL(10,7) DEFAULT NULL AFTER `store_lat`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-lng', ['msg' => $e->getMessage()]);
        }
    }
    if (!db_has_index('users', 'idx_store_slug') && in_array('store_slug', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD UNIQUE KEY `idx_store_slug` (`store_slug`)");
        } catch (Throwable $e) {
            try {
                DB::query("ALTER TABLE `users` ADD KEY `idx_store_slug` (`store_slug`)");
            } catch (Throwable $e2) {
                swapin_debug_log('migration-error-idx-store-slug', ['msg' => $e2->getMessage()]);
            }
        }
    }
    // Auto-populate empty store_slug from store_name / username (English-only, no Persian chars)
    try {
        if (in_array('store_slug', $usersCols) && in_array('store_name', $usersCols)) {
            $usersToFix = DB::fetchAll("SELECT id, store_name, name FROM users WHERE (store_slug IS NULL OR store_slug = '' OR store_slug REGEXP '[^a-zA-Z0-9_-]') AND (store_name IS NOT NULL AND store_name != '') LIMIT 200");
            foreach ($usersToFix as $u) {
                $slugBase = trim((string)$u['store_name']) ?: trim((string)$u['name']) ?: ('user-' . (int)$u['id']);
                $slug = $slugBase;
                $faDigits = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
                $enDigits = ['0','1','2','3','4','5','6','7','8','9'];
                $slug = str_replace($faDigits, $enDigits, $slug);
                $persianMap = [
                    'ا'=>'a','آ'=>'a','ب'=>'b','پ'=>'p','ت'=>'t','ث'=>'s','ج'=>'j','چ'=>'ch',
                    'ح'=>'h','خ'=>'kh','د'=>'d','ذ'=>'z','ر'=>'r','ز'=>'z','ژ'=>'zh','س'=>'s',
                    'ش'=>'sh','ص'=>'s','ض'=>'z','ط'=>'t','ظ'=>'z','ع'=>'a','غ'=>'gh','ف'=>'f',
                    'ق'=>'q','ک'=>'k','گ'=>'g','ل'=>'l','م'=>'m','ن'=>'n','و'=>'v','ه'=>'h',
                    'ی'=>'y','ئ'=>'y','ي'=>'y','ك'=>'k','ى'=>'y','ؤ'=>'u','إ'=>'a','أ'=>'a',
                ];
                $slug = strtr($slug, $persianMap);
                $slug = preg_replace('/[^a-zA-Z0-9_\-]+/u', '-', $slug);
                $slug = trim((string)$slug, '-');
                $slug = mb_strtolower($slug, 'UTF-8');
                if ($slug === '' || preg_match('/^[_\-]+$/', $slug)) {
                    $slug = 'store-' . (int)$u['id'];
                }
                $finalSlug = $slug;
                $suffix = 1;
                while (true) {
                    $exists = DB::fetch('SELECT id FROM users WHERE store_slug = ? AND id != ?', [$finalSlug, (int)$u['id']]);
                    if (!$exists) break;
                    $finalSlug = $slug . '-' . (++$suffix);
                    if ($suffix > 1000) break;
                }
                DB::query('UPDATE users SET store_slug = ? WHERE id = ?', [$finalSlug, (int)$u['id']]);
            }
        }
    } catch (Throwable $e) {
        swapin_debug_log('migration-error-store-slug-populate', ['msg' => $e->getMessage()]);
    }
    if (!in_array('subscription_plan', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `subscription_plan` ENUM('none','bronze','silver','gold') COLLATE utf8mb4_unicode_ci DEFAULT 'none' AFTER `store_name`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-subscription-plan', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('subscription_until', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `subscription_until` DATE DEFAULT NULL AFTER `subscription_plan`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-subscription-until', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('role', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `role` ENUM('user','admin') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'user' AFTER `is_active`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-user-role', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('kyc_note', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD COLUMN `kyc_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `role`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-kyc-note', ['msg' => $e->getMessage()]);
        }
    }
    if (!db_has_index('users', 'idx_role') && in_array('role', $usersCols)) {
        try {
            DB::query("ALTER TABLE `users` ADD KEY `idx_role` (`role`)");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-idx-role', ['msg' => $e->getMessage()]);
        }
    }

    // Create inspection_requests table if it doesn't exist
    if (!db_has_table('inspection_requests')) {
        try {
            DB::query("
                CREATE TABLE `inspection_requests` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `listing_id` INT UNSIGNED NOT NULL,
                    `user_id` INT UNSIGNED NOT NULL,
                    `trade_id` INT UNSIGNED DEFAULT NULL,
                    `type` ENUM('self_request','trade_required') COLLATE utf8mb4_unicode_ci DEFAULT 'self_request',
                    `status` ENUM('pending','scheduled','done','cancelled') COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
                    `report` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `result` ENUM('passed','failed','conditional') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `price` DECIMAL(10,0) NOT NULL DEFAULT 300000,
                    `scheduled_at` TIMESTAMP NULL DEFAULT NULL,
                    `done_at` TIMESTAMP NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_inspection_listing` (`listing_id`),
                    KEY `idx_inspection_user` (`user_id`),
                    KEY `idx_inspection_trade` (`trade_id`),
                    CONSTRAINT `fk_inspection_listing` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`),
                    CONSTRAINT `fk_inspection_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
                    CONSTRAINT `fk_inspection_trade` FOREIGN KEY (`trade_id`) REFERENCES `trades` (`id`) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-inspection-create', ['msg' => $e->getMessage()]);
        }
    }

    // Create disputes table if it doesn't exist
    if (!db_has_table('disputes')) {
        try {
            DB::query("
                CREATE TABLE `disputes` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `trade_id` INT UNSIGNED NOT NULL,
                    `filed_by` INT UNSIGNED NOT NULL,
                    `against` INT UNSIGNED NOT NULL,
                    `reason` ENUM('wrong_item','damaged','missing','fraud','other') COLLATE utf8mb4_unicode_ci NOT NULL,
                    `description` TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
                    `evidence` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'uploaded file',
                    `status` ENUM('open','reviewing','resolved_a','resolved_b','dismissed') COLLATE utf8mb4_unicode_ci DEFAULT 'open',
                    `admin_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `resolved_at` TIMESTAMP NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_dispute_trade` (`trade_id`),
                    KEY `idx_dispute_filed_by` (`filed_by`),
                    KEY `idx_dispute_against` (`against`),
                    CONSTRAINT `fk_dispute_trade` FOREIGN KEY (`trade_id`) REFERENCES `trades` (`id`),
                    CONSTRAINT `fk_dispute_filed_by` FOREIGN KEY (`filed_by`) REFERENCES `users` (`id`),
                    CONSTRAINT `fk_dispute_against` FOREIGN KEY (`against`) REFERENCES `users` (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-disputes-create', ['msg' => $e->getMessage()]);
        }
    }

    // Create support_tickets table if it doesn't exist
    if (!db_has_table('support_tickets')) {
        try {
            DB::query("
                CREATE TABLE `support_tickets` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `subject` VARCHAR(200) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `category` ENUM('account','listing','payment','trade','bug','other') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'other',
                    `status` ENUM('open','answered','closed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
                    `priority` ENUM('normal','high') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal',
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    `closed_at` DATETIME DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_support_user` (`user_id`),
                    KEY `idx_support_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-support-tickets-create', ['msg' => $e->getMessage()]);
        }
    }

    // Create support_messages table if it doesn't exist
    if (!db_has_table('support_messages')) {
        try {
            DB::query("
                CREATE TABLE `support_messages` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `ticket_id` INT UNSIGNED NOT NULL,
                    `sender_type` ENUM('user','admin') COLLATE utf8mb4_unicode_ci NOT NULL,
                    `sender_id` INT UNSIGNED NOT NULL,
                    `body` TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_msg_ticket` (`ticket_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-support-messages-create', ['msg' => $e->getMessage()]);
        }
    }

    // Create error_reports table if it doesn't exist
    if (!db_has_table('error_reports')) {
        try {
            DB::query("
                CREATE TABLE `error_reports` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED DEFAULT NULL,
                    `page_url` VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `message` TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
                    `steps` TEXT COLLATE utf8mb4_unicode_ci,
                    `user_agent` VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `status` ENUM('new','reviewing','resolved','dismissed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'new',
                    `admin_note` TEXT COLLATE utf8mb4_unicode_ci,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `resolved_at` DATETIME DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_error_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-error-reports-create', ['msg' => $e->getMessage()]);
        }
    }

    if (!db_has_table('store_requests')) {
        try {
            DB::query("
                CREATE TABLE `store_requests` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `status` ENUM('pending','approved','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
                    `store_name` VARCHAR(120) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `provider_type` ENUM('normal_store','real_estate','car_dealer','corporate') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal_store',
                    `store_description` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_banner` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_address` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_phone` VARCHAR(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_website` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_instagram` VARCHAR(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_telegram` VARCHAR(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_opening_hours` VARCHAR(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `store_lat` DECIMAL(10,7) DEFAULT NULL,
                    `store_lng` DECIMAL(10,7) DEFAULT NULL,
                    `admin_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `reviewed_by` INT UNSIGNED DEFAULT NULL,
                    `reviewed_at` DATETIME DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_store_req_user` (`user_id`),
                    KEY `idx_store_req_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-requests-create', ['msg' => $e->getMessage()]);
        }
    }
    if (db_has_table('store_requests') && !db_has_column('store_requests', 'provider_type')) {
        try {
            DB::query("ALTER TABLE `store_requests` ADD COLUMN `provider_type` ENUM('normal_store','real_estate','car_dealer','corporate') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal_store' AFTER `store_name`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-req-provider-type', ['msg' => $e->getMessage()]);
        }
    }

    // فاز دوم درخواست فروشگاه: نوع ساخت + اطلاعات فروشنده (هویت)
    if (db_has_table('store_requests')) {
        $storeReqCols = db_table_columns('store_requests');
        $storeReqAlters = [
            'build_type'           => "ADD COLUMN `build_type` ENUM('coded','wordpress') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'coded' AFTER `provider_type`",
            'docs_status'          => "ADD COLUMN `docs_status` ENUM('pending','submitted','verified','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending' AFTER `status`",
            'seller_national_id'   => "ADD COLUMN `seller_national_id` VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `store_lng`",
            'seller_national_card' => "ADD COLUMN `seller_national_card` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_national_id`",
            'seller_birth_cert'    => "ADD COLUMN `seller_birth_cert` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_national_card`",
            'seller_phone'         => "ADD COLUMN `seller_phone` VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_birth_cert`",
            'seller_landline'      => "ADD COLUMN `seller_landline` VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_phone`",
            'seller_address'       => "ADD COLUMN `seller_address` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_landline`",
            'seller_postal_code'   => "ADD COLUMN `seller_postal_code` VARCHAR(10) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_address`",
            'seller_bank_account'  => "ADD COLUMN `seller_bank_account` VARCHAR(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `seller_postal_code`",
            'docs_submitted_at'    => "ADD COLUMN `docs_submitted_at` DATETIME DEFAULT NULL AFTER `seller_bank_account`",
            'docs_reviewed_at'     => "ADD COLUMN `docs_reviewed_at` DATETIME DEFAULT NULL AFTER `docs_submitted_at`",
            'docs_reviewed_by'     => "ADD COLUMN `docs_reviewed_by` INT UNSIGNED DEFAULT NULL AFTER `docs_reviewed_at`",
            'docs_note'            => "ADD COLUMN `docs_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `docs_reviewed_by`",
        ];
        foreach ($storeReqAlters as $col => $clause) {
            if (!in_array($col, $storeReqCols, true)) {
                try {
                    DB::query("ALTER TABLE `store_requests` {$clause}");
                } catch (Throwable $e) {
                    swapin_debug_log('migration-error-store-req-' . $col, ['msg' => $e->getMessage()]);
                }
            }
        }
    }

    if (!db_has_table('store_orders')) {
        try {
            DB::query("
                CREATE TABLE `store_orders` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `order_code` VARCHAR(24) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `listing_id` INT UNSIGNED NOT NULL,
                    `buyer_id` INT UNSIGNED NOT NULL,
                    `seller_id` INT UNSIGNED NOT NULL,
                    `payment_id` INT UNSIGNED DEFAULT NULL,
                    `amount` DECIMAL(15,0) UNSIGNED NOT NULL DEFAULT 0,
                    `status` ENUM('pending_payment','paid','preparing','shipped','delivered','canceled') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending_payment',
                    `recipient_name` VARCHAR(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `recipient_phone` VARCHAR(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `shipping_address` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `shipping_city` VARCHAR(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `postal_code` VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `shipping_method` ENUM('post','tipax','courier','in_person') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `tracking_code` VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `buyer_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `seller_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `paid_at` DATETIME DEFAULT NULL,
                    `shipped_at` DATETIME DEFAULT NULL,
                    `delivered_at` DATETIME DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_store_orders_code` (`order_code`),
                    KEY `idx_store_orders_buyer` (`buyer_id`),
                    KEY `idx_store_orders_seller` (`seller_id`),
                    KEY `idx_store_orders_listing` (`listing_id`),
                    KEY `idx_store_orders_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-store-orders-create', ['msg' => $e->getMessage()]);
        }
    }

    if (db_has_table('payments')) {
        $paymentTableInfo = DB::fetch("SHOW CREATE TABLE `payments`");
        if ($paymentTableInfo && !empty($paymentTableInfo['Create Table']) && strpos($paymentTableInfo['Create Table'], "'store_purchase'") === false) {
            try {
                DB::query("ALTER TABLE `payments` MODIFY COLUMN `type` ENUM('wallet_topup','listing_promotion','subscription_purchase','store_purchase') COLLATE utf8mb4_unicode_ci NOT NULL");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-payments-store-purchase', ['msg' => $e->getMessage()]);
            }
        }
    }

    if (!db_has_table('saved_searches')) {
        try {
            DB::query("
                CREATE TABLE `saved_searches` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `title` VARCHAR(160) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `need_text` TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
                    `keywords` VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `city` VARCHAR(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `category_id` INT UNSIGNED DEFAULT NULL,
                    `price_min` INT UNSIGNED DEFAULT NULL,
                    `price_max` INT UNSIGNED DEFAULT NULL,
                    `want_type` VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `filters_json` JSON DEFAULT NULL,
                    `alert_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                    `last_notified_at` DATETIME DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_saved_searches_user` (`user_id`),
                    KEY `idx_saved_searches_alert` (`alert_enabled`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-saved-searches-create', ['msg' => $e->getMessage()]);
        }
    }

    if (!db_has_table('saved_search_hits')) {
        try {
            DB::query("
                CREATE TABLE `saved_search_hits` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `saved_search_id` INT UNSIGNED NOT NULL,
                    `listing_id` INT UNSIGNED NOT NULL,
                    `notified_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_saved_search_hit` (`saved_search_id`, `listing_id`),
                    KEY `idx_saved_search_hits_listing` (`listing_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-saved-search-hits-create', ['msg' => $e->getMessage()]);
        }
    }

    if (!db_has_table('listing_swap_feedback')) {
        try {
            DB::query("
                CREATE TABLE `listing_swap_feedback` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `source_listing_id` INT UNSIGNED NOT NULL,
                    `suggested_listing_id` INT UNSIGNED NOT NULL,
                    `feedback` ENUM('positive','negative') COLLATE utf8mb4_unicode_ci NOT NULL,
                    `reason` VARCHAR(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `match_score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    `suggestion_source` VARCHAR(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'rules',
                    `swap_compatibility` TINYINT UNSIGNED DEFAULT NULL,
                    `value_compatibility` TINYINT UNSIGNED DEFAULT NULL,
                    `category_compatibility` TINYINT UNSIGNED DEFAULT NULL,
                    `location_score` TINYINT UNSIGNED DEFAULT NULL,
                    `confidence` TINYINT UNSIGNED DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_swap_feedback_user_pair` (`user_id`, `source_listing_id`, `suggested_listing_id`),
                    KEY `idx_swap_feedback_source` (`source_listing_id`),
                    KEY `idx_swap_feedback_suggested` (`suggested_listing_id`),
                    KEY `idx_swap_feedback_feedback` (`feedback`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-swap-feedback-create', ['msg' => $e->getMessage()]);
        }
    }

    if (!db_has_table('notifications')) {
        try {
            DB::query("
                CREATE TABLE `notifications` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `type` VARCHAR(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'info',
                    `title` VARCHAR(200) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `body` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `link` VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `meta_json` JSON DEFAULT NULL,
                    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_notifications_user` (`user_id`),
                    KEY `idx_notifications_read` (`user_id`, `is_read`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-notifications-create', ['msg' => $e->getMessage()]);
        }
    }

    if (db_has_table('listings') && !in_array('published_at', db_table_columns('listings'), true)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `published_at` DATETIME DEFAULT NULL AFTER `created_at`");
            DB::query('UPDATE `listings` SET `published_at` = `created_at` WHERE `published_at` IS NULL');
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listings-published-at', ['msg' => $e->getMessage()]);
        }
    }

    // ─── user_addresses for saved shipping addresses ─────────────────────
    if (!db_has_table('user_addresses')) {
        try {
            DB::query("
                CREATE TABLE `user_addresses` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `title` VARCHAR(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'منزل، کار،...',
                    `recipient_name` VARCHAR(120) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `recipient_phone` VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `province` VARCHAR(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `city` VARCHAR(80) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `address` TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
                    `postal_code` VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_user_addr_user` (`user_id`),
                    CONSTRAINT `fk_user_addr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-user-addresses-create', ['msg' => $e->getMessage()]);
        }
    }

    // ─── sms_iso_alerts column on users ──────────────────────────────────
    if (db_has_table('users')) {
        $uCols = db_table_columns('users');
        if (!in_array('sms_iso_alerts', $uCols)) {
            try {
                DB::query("ALTER TABLE `users` ADD COLUMN `sms_iso_alerts` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'User SMS preference for ISO match alerts' AFTER `verification_level`");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-users-sms-iso-alerts', ['msg' => $e->getMessage()]);
            }
        }
    }

    // ─── iso_sms_logs table for ISO SMS dedup + audit log ────────────────
    if (!db_has_table('iso_sms_logs')) {
        try {
            DB::query("
                CREATE TABLE `iso_sms_logs` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `iso_id` INT UNSIGNED NOT NULL,
                    `listing_id` INT UNSIGNED NOT NULL,
                    `phone` VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL,
                    `message` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `status` ENUM('pending','sent','failed','skipped') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
                    `provider` VARCHAR(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `provider_message_id` VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `error` VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uk_iso_sms_match` (`user_id`,`iso_id`,`listing_id`),
                    KEY `idx_iso_sms_user` (`user_id`),
                    KEY `idx_iso_sms_listing` (`listing_id`),
                    KEY `idx_iso_sms_status` (`status`,`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-iso-sms-logs-create', ['msg' => $e->getMessage()]);
        }
    }

    // ─── AI Moderation: listing_ai_reviews audit table ───────────────────
    if (!db_has_table('listing_ai_reviews')) {
        try {
            DB::query("
                CREATE TABLE `listing_ai_reviews` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `listing_id` INT UNSIGNED NOT NULL,
                    `user_id` INT UNSIGNED NOT NULL,
                    `review_mode` ENUM('shadow','auto') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'shadow',
                    `ai_decision` ENUM('approve','reject','escalate') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'escalate',
                    `ai_confidence` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0-100 percent',
                    `ai_provider` VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'gemini/rules',
                    `rule_signals` JSON DEFAULT NULL COMMENT 'Rule-based signals that fired',
                    `unsafe_flags` JSON DEFAULT NULL COMMENT 'Detected unsafe categories',
                    `reason_codes` JSON DEFAULT NULL COMMENT 'Machine-readable reason codes',
                    `human_readable_note` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Persian explanation shown to admin/user',
                    `admin_decision` ENUM('approved','rejected') COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Actual admin action later',
                    `admin_id` INT UNSIGNED DEFAULT NULL,
                    `admin_note` VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                    `matched_threshold` VARCHAR(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'e.g. auto_approve_safe',
                    `latency_ms` INT UNSIGNED DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uk_ai_listing` (`listing_id`),
                    KEY `idx_ai_decision` (`ai_decision`,`created_at`),
                    KEY `idx_ai_user` (`user_id`),
                    KEY `idx_admin_vs_ai` (`ai_decision`,`admin_decision`),
                    CONSTRAINT `fk_air_listing` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE,
                    CONSTRAINT `fk_air_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-listing-ai-reviews', ['msg' => $e->getMessage()]);
        }
    }

    // ─── AI Moderation columns on listings (fast-path denormalized) ─────
    $listingCols = db_table_columns('listings');
    if (!in_array('ai_reviewed', $listingCols)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `ai_reviewed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `review_note`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-ai-reviewed', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('ai_suggestion', $listingCols)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `ai_suggestion` ENUM('approve','reject','escalate') COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `ai_reviewed`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-ai-suggestion', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('ai_confidence', $listingCols)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `ai_confidence` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `ai_suggestion`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-ai-confidence', ['msg' => $e->getMessage()]);
        }
    }
    if (!in_array('ai_note', $listingCols)) {
        try {
            DB::query("ALTER TABLE `listings` ADD COLUMN `ai_note` VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `ai_confidence`");
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-ai-note', ['msg' => $e->getMessage()]);
        }
    }

    // ─── AI Moderation settings table (toggle + thresholds) ──────────────
    if (!db_has_table('ai_moderation_settings')) {
        try {
            DB::query("
                CREATE TABLE `ai_moderation_settings` (
                    `id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
                    `shadow_mode` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'If 1, AI only logs; never auto action',
                    `auto_approve_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 93 COMMENT 'Confidence % required for auto approve',
                    `auto_reject_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 96 COMMENT 'Confidence % required for auto reject',
                    `safe_category_slugs` JSON DEFAULT NULL COMMENT 'Category slugs allowed to auto-approve',
                    `never_approve_slugs` JSON DEFAULT NULL COMMENT 'Category slugs that ALWAYS escalate',
                    `updated_by` INT UNSIGNED DEFAULT NULL,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $safeJson = json_encode([
                'book','game-console','toy','household-small','kitchenware',
                'mobile-accessory','laptop-accessory','audio','clothing','watch'
            ], JSON_UNESCAPED_UNICODE);
            $neverJson = json_encode([
                'real-estate','car','motorcycle','service','job','heavy-equipment'
            ], JSON_UNESCAPED_UNICODE);
            DB::query(
                "INSERT INTO `ai_moderation_settings` (`id`,`safe_category_slugs`,`never_approve_slugs`) VALUES (1,?,?)",
                [$safeJson, $neverJson]
            );
        } catch (Throwable $e) {
            swapin_debug_log('migration-error-ai-moderation-settings', ['msg' => $e->getMessage()]);
        }
    }

    // ─── Add shipping_province & shipping_cost to store_orders ───────────
    if (db_has_table('store_orders')) {
        $soCols = db_table_columns('store_orders');
        if (!in_array('shipping_province', $soCols)) {
            try {
                DB::query("ALTER TABLE `store_orders` ADD COLUMN `shipping_province` VARCHAR(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `shipping_city`");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-so-province', ['msg' => $e->getMessage()]);
            }
        }
        if (!in_array('shipping_cost', $soCols)) {
            try {
                DB::query("ALTER TABLE `store_orders` ADD COLUMN `shipping_cost` DECIMAL(15,0) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Shipping fee in Toman' AFTER `amount`");
            } catch (Throwable $e) {
                swapin_debug_log('migration-error-so-shipping-cost', ['msg' => $e->getMessage()]);
            }
        }
    }

    // Note: The "10 parent categories + other hidden" migration is no longer
    // applied here at bootstrap. Instead, render_wizard_category_options() in
    // includes/i18n.php calls wizard_ensure_parents_exist() on-demand which
    // does idempotent INSERT + UPDATE + name/icon/sort_order correction for
    // the exact 10 allowed slugs, and deactivates "other". This guarantees
    // the wizard dropdown never shows stale DB state.

} catch (Throwable $e) {
        // Ignore migration errors, just log them
        swapin_debug_log('migration_error', ['message' => $e->getMessage()]);
    }
}

function swapin_debug_log(string $message, array $context = []): void {
    $parts = ['[swapin-debug]', '[req:' . SWAPIN_REQUEST_ID . ']', $message];
    if (!empty($context)) {
        $json = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            $parts[] = $json;
        }
    }
    error_log(implode(' ', $parts));
}

// ─── مانیتورینگ زمان پاسخ: ثبت درخواست‌های کند ──────────────────────────────
register_shutdown_function(function (): void {
    $elapsed = microtime(true) - SWAPIN_REQ_START;
    $threshold = 1.5; // ثانیه
    if ($elapsed < $threshold) {
        return;
    }
    swapin_debug_log('slow-request', [
        'ms'     => (int) round($elapsed * 1000),
        'uri'    => $_SERVER['REQUEST_URI'] ?? '',
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    ]);
});

set_exception_handler(function (Throwable $e): void {
    swapin_debug_log('uncaught-exception', [
        'type' => get_class($e),
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'uri' => $_SERVER['REQUEST_URI'] ?? '',
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    ]);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    if (PHP_SAPI !== 'cli' && empty($GLOBALS['_swapin_error_page'])) {
        $GLOBALS['_swapin_error_page'] = true;
        $detail = htmlspecialchars($e->getMessage() . ' — ' . $e->getFile() . ':' . $e->getLine(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>خطا</title></head><body style="font-family:Tahoma,sans-serif;padding:2rem;text-align:center"><h1>خطایی رخ داد</h1><p>لطفاً صفحه را دوباره بارگذاری کنید.</p><p style="margin-top:1.5rem;color:#666;font-size:13px;direction:ltr;text-align:left;max-width:720px;margin-inline:auto;word-break:break-all">' . $detail . '</p></body></html>';
    }
});

register_shutdown_function(function (): void {
    $error = error_get_last();
    if ($error === null) {
        return;
    }
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array($error['type'] ?? 0, $fatalTypes, true)) {
        return;
    }
    swapin_debug_log('fatal-shutdown', [
        'type' => $error['type'] ?? null,
        'message' => $error['message'] ?? '',
        'file' => $error['file'] ?? '',
        'line' => $error['line'] ?? 0,
        'uri' => $_SERVER['REQUEST_URI'] ?? '',
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    ]);
    if (PHP_SAPI !== 'cli' && empty($GLOBALS['_swapin_error_page'])) {
        $GLOBALS['_swapin_error_page'] = true;
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }
        $detail = htmlspecialchars((string)($error['message'] ?? '') . ' — ' . (string)($error['file'] ?? '') . ':' . (string)($error['line'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>خطا</title></head><body style="font-family:Tahoma,sans-serif;padding:2rem;text-align:center"><h1>خطایی رخ داد</h1><p>لطفاً صفحه را دوباره بارگذاری کنید.</p><p style="margin-top:1.5rem;color:#666;font-size:13px;direction:ltr;text-align:left;max-width:720px;margin-inline:auto;word-break:break-all">' . $detail . '</p></body></html>';
    }
});
// #endregion

if (app_is_production()) {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
} else {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
}

define('WALLET_DEMO_DEPOSIT', !app_is_production());

// ══════════════════════════════════════════════════════════════════════════════
// DB — lightweight PDO wrapper
// ══════════════════════════════════════════════════════════════════════════════
class DB {
    private static ?PDO $pdo = null;

    public static function pdo(): PDO {
        if (self::$pdo === null) {
            $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHAR;
            self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            if (SWAAPIN_READ_ONLY_PREVIEW) {
                self::$pdo->exec('SET SESSION TRANSACTION READ ONLY');
            }
        }
        return self::$pdo;
    }

    public static function query(string $sql, array $params = []): PDOStatement {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function fetch(string $sql, array $params = []): ?array {
        $row = self::query($sql, $params)->fetch();
        return $row ?: null;
    }

    public static function fetchAll(string $sql, array $params = []): array {
        return self::query($sql, $params)->fetchAll();
    }

    public static function insert(string $table, array $data): int {
        $cols = implode(', ', array_map(fn($k) => "`$k`", array_keys($data)));
        $phs  = implode(', ', array_fill(0, count($data), '?'));
        self::query("INSERT INTO `$table` ($cols) VALUES ($phs)", array_values($data));
        return (int)self::pdo()->lastInsertId();
    }

    public static function lastId(): int {
        return (int)self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): void {
        $sets = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($data)));
        self::query("UPDATE `$table` SET $sets WHERE $where", [...array_values($data), ...$whereParams]);
    }
}

if (session_status() === PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
    device_guard();
}

function db_table_columns(string $table): array {
    static $cache = [];
    $table = preg_replace('/[^a-z0-9_]/', '', $table);
    if (!isset($cache[$table])) {
        try {
            $cache[$table] = array_column(DB::fetchAll("SHOW COLUMNS FROM `$table`"), 'Field');
        } catch (Throwable) {
            $cache[$table] = [];
        }
    }
    return $cache[$table];
}

function db_has_column(string $table, string $column): bool {
    return in_array($column, db_table_columns($table), true);
}

/**
 * Widen money columns that are INT/UNSIGNED/small DECIMAL so values like a
 * negative credit_diff (or large listing prices) do not hit MySQL 1264.
 */
function db_ensure_signed_money_column(string $table, string $column, string $comment = ''): void
{
    $table = preg_replace('/[^a-z0-9_]/', '', $table);
    $column = preg_replace('/[^a-z0-9_]/', '', $column);
    if ($table === '' || $column === '' || !db_has_column($table, $column)) {
        return;
    }
    try {
        $col = DB::fetch(
            "SELECT DATA_TYPE, NUMERIC_PRECISION, COLUMN_TYPE
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
             LIMIT 1",
            [$table, $column]
        );
        if (!$col) {
            return;
        }
        $dataType = strtolower((string)($col['DATA_TYPE'] ?? ''));
        $columnType = strtolower((string)($col['COLUMN_TYPE'] ?? ''));
        $precision = (int)($col['NUMERIC_PRECISION'] ?? 0);
        $isUnsigned = str_contains($columnType, 'unsigned');
        $tooNarrowInt = in_array($dataType, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'float', 'double', 'real'], true)
            || ($dataType === 'bigint' && $isUnsigned);
        $tooNarrowDecimal = $dataType === 'decimal' && ($precision > 0 && $precision < 15);
        if (!$isUnsigned && !$tooNarrowInt && !$tooNarrowDecimal) {
            return;
        }
        $commentSql = $comment !== '' ? " COMMENT '" . str_replace("'", '', $comment) . "'" : '';
        DB::query("ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` DECIMAL(15,0) NOT NULL DEFAULT 0{$commentSql}");
        swapin_debug_log('migration-signed-money-column', [
            'table' => $table,
            'column' => $column,
            'from' => $columnType,
        ]);
    } catch (Throwable $e) {
        swapin_debug_log('migration-signed-money-column-failed', [
            'table' => $table,
            'column' => $column,
            'msg' => $e->getMessage(),
        ]);
    }
}

/**
 * اگر ستون ENUM باشد و مقدارهای لازم را نداشته باشد، به VARCHAR تبدیل می‌شود
 * تا INSERT/UPDATE با خطای 1265 (Data truncated) نخوابد.
 */
function db_ensure_enum_values(string $table, string $column, array $values, string $default): void
{
    $table = preg_replace('/[^a-z0-9_]/', '', $table);
    $column = preg_replace('/[^a-z0-9_]/', '', $column);
    $default = preg_replace('/[^a-z0-9_]/', '', $default);
    if ($table === '' || $column === '' || $default === '' || !db_has_column($table, $column)) {
        return;
    }
    try {
        $col = DB::fetch("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
        if (!$col) {
            return;
        }
        $type = strtolower((string)($col['Type'] ?? ''));
        if (!str_starts_with($type, 'enum(')) {
            return;
        }
        foreach ($values as $v) {
            $v = strtolower((string)$v);
            if ($v !== '' && !str_contains($type, "'" . $v . "'")) {
                DB::query("ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` VARCHAR(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '{$default}'");
                return;
            }
        }
    } catch (Throwable $e) {
        swapin_debug_log('db-ensure-enum-values', [
            'table' => $table,
            'column' => $column,
            'msg' => $e->getMessage(),
        ]);
    }
}

/**
 * پیش‌واکشی اطلاعات فروشگاه برای مجموعه‌ای از آگهی‌ها در یک کوئری.
 * پیش از رندر حلقه کارت‌های آگهی یک‌بار صدا زده شود تا N+1 حذف شود.
 *
 * @param array<int,array<string,mixed>> $listings
 */
function listing_card_prefetch(array $listings): void {
    if (empty($listings)) {
        return;
    }
    $GLOBALS['lc_store_map'] = $GLOBALS['lc_store_map'] ?? [];

    $userIds = [];
    foreach ($listings as $row) {
        if (!is_array($row) || empty($row['id'])) {
            continue;
        }
        if ((empty($row['store_name']) || empty($row['store_slug'])) && !empty($row['user_id'])) {
            $uid = (int)$row['user_id'];
            if (!array_key_exists($uid, $GLOBALS['lc_store_map'])) {
                $userIds[$uid] = $uid;
            }
        }
    }
    if (!$userIds) {
        return;
    }

    $userCols = db_table_columns('users');
    $hasName  = in_array('store_name', $userCols, true);
    $hasSlug  = in_array('store_slug', $userCols, true);
    if (!$hasName && !$hasSlug) {
        foreach ($userIds as $uid) {
            $GLOBALS['lc_store_map'][$uid] = ['name' => '', 'slug' => ''];
        }
        return;
    }

    $select = 'id';
    if ($hasName) $select .= ', store_name';
    if ($hasSlug) $select .= ', store_slug';

    $ids = array_values($userIds);
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $rows = DB::fetchAll("SELECT {$select} FROM users WHERE id IN ($ph)", $ids);
    foreach ($rows as $r) {
        $GLOBALS['lc_store_map'][(int)$r['id']] = [
            'name' => trim((string)($r['store_name'] ?? '')),
            'slug' => trim((string)($r['store_slug'] ?? '')),
        ];
    }
    foreach ($ids as $uid) {
        if (!isset($GLOBALS['lc_store_map'][$uid])) {
            $GLOBALS['lc_store_map'][$uid] = ['name' => '', 'slug' => ''];
        }
    }
}

function db_has_table(string $table): bool {
    $table = preg_replace('/[^a-z0-9_]/', '', $table);
    try {
        return (bool) DB::fetch("SHOW TABLES LIKE '$table'");
    } catch (Throwable) {
        return false;
    }
}

function db_has_index(string $table, string $indexName): bool {
    $table = preg_replace('/[^a-z0-9_]/', '', $table);
    $indexName = preg_replace('/[^a-z0-9_]/', '', $indexName);
    if ($table === '' || $indexName === '') {
        return false;
    }
    try {
        return (bool) DB::fetch("SHOW INDEX FROM `$table` WHERE Key_name = ?", [$indexName]);
    } catch (Throwable) {
        return false;
    }
}

function iran_cities(): array {
    return array_values(array_unique([
        // Tehran
        'تهران', 'اسلام‌شهر', 'ملارد', 'پاکدشت', 'شهریار', 'قرچک', 'بومهن', 'ورامین', 'ری', 'نسیم‌شهر', 'شهرری', 'فردیس', 'چهاردانگ', 'آبعلی', 'آبشار', 'آرادان',
        // Alborz
        'کرج', 'نظرآباد', 'فردیس',
        // Khorasan Razavi
        'مشهد', 'نیشابور', 'سبزوار', 'قائن', 'تایباد', 'تربت‌جام', 'تربت‌حیدریه', 'طرقبه', 'چناران', 'خواف', 'درگز', 'رشتخوار', 'سرخس', 'فریمان', 'کاشمر', 'کنگان', 'گناباد',
        // Khorasan North
        'بجنورد', 'شیروان', 'اسفراین', 'جاجرم', 'درق', 'شهور', 'مانه و سملقان', 'گرمه',
        // Khorasan South
        'بیرجند', 'طبس', 'فردوس', 'سرایان', 'نهبندان', 'درمیان', 'بشرویه', 'خوسف', 'اسدیه', 'سربیشه', 'زیرکوه', 'مود',
        // Isfahan
        'اصفهان', 'کاشان', 'خمین', 'شوشتر', 'شاهین‌شهر', 'کمشاه', 'نایین', 'آران و بیدگل', 'بروجن', 'چادگان', 'خوانسار', 'دهاقان', 'سامان', 'شهرضا', 'فلاورجان', 'قمصر', 'گلپایگان', 'لنجان', 'مبارکه', 'میمه', 'نجف‌آباد', 'نطنز',
        // Fars
        'شیراز', 'مرودشت', 'جهرم', 'فسا', 'کازرون', 'نورآباد', 'ایج', 'ارسنجان', 'بوانات', 'حاجی‌آباد', 'درود', 'سپیدان', 'ششده', 'صغاد', 'فامور', 'قیر و کارزین', 'کوار', 'لار', 'ماماسانی', 'مهر', 'نودان', 'لامرد',
        // East Azarbaijan
        'تبریز', 'مرند', 'جلفا', 'خوی', 'سراب', 'شبستر', 'عجب‌شیر', 'کلیبر', 'مراغه', 'میانه', 'بستان‌آباد', 'بناب', 'اهر', 'اسکو', 'آذرشهر', 'چهارمنه', 'حسن‌آباد', 'خسروشهر', 'زرنق', 'سی‌سنگان', 'شادگان', 'شرف‌خانه', 'صوفیان', 'طالقان', 'کوهبنان', 'کماره', 'گلباش', 'ورزقان', 'وسفجان', 'هریس', 'هشترود',
        // West Azarbaijan
        'ارومیه', 'خوی', 'مراغه', 'میانه', 'نقده', 'ماکو', 'پیرانشهر', 'سردشت', 'اشنویه', 'باروق', 'بوکان', 'چالدران', 'کشاورز', 'محمدیار', 'نمق', 'رضی', 'سلماس', 'سیس', 'شوط',
        // Ardabil
        'اردبیل', 'مشکین‌شهر', 'نمین', 'پارس‌آباد', 'خلخال', 'بیله‌سوار', 'گرمی',
        // Qom
        'قم', 'قمصر',
        // Khuzestan
        'اهواز', 'دزفول', 'بندر‌امیر', 'بهبهان', 'خرمشهر', 'آبادان', 'سوسنگرد', 'شادگان', 'مسجد‌سلیمان', 'اندیمشک', 'حمیدیه', 'بندرماهشهر', 'چرام', 'رامشیر', 'راژئه', 'شوش', 'گتوند', 'هفتگل',
        // Kermanshah
        'کرمانشاه', 'حسن‌آباد', 'قصرشیرین', 'اسلام‌آباد غرب', 'جوانرود', 'سرپل‌ذهاب', 'سنقر', 'صحنه', 'پاوه', 'کنگاور', 'گیلانغرب', 'هرسین',
        // Kurdistan
        'سنندج', 'سقز', 'بانه', 'مریوان', 'کامیاران', 'بیجار', 'دهگلان', 'قروه', 'دیواندره',
        // Lorestan
        'خرم‌آباد', 'بروجرد', 'الشتر', 'دورود', 'فیروزآباد', 'کوهدشت', 'ازنا', 'پل‌دختر', 'نورآباد', 'چالشگرد', 'گراب',
        // Chaharmahal and Bakhtiari
        'شهرکرد', 'فارسان', 'ناغان',
        // Ilam
        'ایلام', 'ایوان', 'شیروان', 'دهلران', 'دره‌شهر',
        // Kohgiluyeh and Boyer-Ahmad
        'یاسوج', 'دهدشت', 'لنده', 'چرام',
        // Bushehr
        'بوشهر', 'دشتی', 'خورموج', 'بنک', 'دیر', 'تنگستان', 'شبانکاره', 'جم', 'برازجان', 'عسلویه',
        // Fars (continued)
        'ماماسانی',
        // Hormozgan
        'بندرعباس', 'قشم', 'جاسک', 'کیش', 'میناب', 'دشتستان', 'سیریک', 'خمیر', 'رودان', 'شهرک', 'بستک',
        // Sistan and Baluchistan
        'زاهدان', 'چابهار', 'کان', 'سراوان', 'یرمحمدی', 'خاش', 'نیک‌شهر', 'سرباز', 'بمپور', 'اسپکه', 'قصرقند', 'کنارک', 'زرآباد',
        // Kerman
        'کرمان', 'رفسنجان', 'سیرجان', 'زرند', 'بم', 'جیرفت', 'اهلوان', 'اسلام‌آباد شرقی', 'بافت', 'برخوار', 'جبالبارز', 'خاتم', 'راین', 'رودبار', 'سادق', 'شهربابک', 'صاحب‌آباد', 'عنق‌آباد', 'فهرج', 'قلعه‌گنج', 'کهنوج',
        // Yazd
        'یزد', 'میبد', 'تفت', 'حاجی‌آباد', 'سادوق', 'اشکذر', 'اردکان', 'بافق', 'مهریز', 'نیر', 'هرات',
        // Semnan
        'سمنان', 'دامغان', 'شاهرود', 'گرمسار', 'بیستون', 'سرخه', 'میامی', 'کلاته', 'مهدیشهر', 'ایوانکی',
        // Markazi
        'اراک', 'دلیجان', 'محلات', 'کمیجان', 'تفرش', 'ساوه', 'شازند', 'فراهان', 'گروه', 'زندیان', 'ماه‌نشان',
        // Qazvin
        'قزوین', 'بوئین‌زهرا', 'آبیک', 'تاکستان', 'رازمیان',
        // Zanjan
        'زنجان', 'خدابنده', 'قیدار', 'ارک', 'سجلاس', 'زرین‌آباد', 'هراز', 'نوروزی', 'ابهر', 'شهرچراغ',
        // Hamadan
        'همدان', 'ملایر', 'نهاوند', 'اسدآباد', 'بهار', 'تویسرکان', 'رزن', 'سراب‌قماس', 'فامنین', 'کبودرآهنگ', 'لاله‌آباد',
        // Markazi (continued)
        'خمین',
        // Lorestan (continued)
        'میمه',
        // Gilan
        'رشت', 'لاهیجان', 'لنگرود', 'رودسر', 'صومعه‌سرا', 'شفت', 'فومن', 'چابکسر', 'خمام', 'آستارا', 'راز', 'تالش', 'ماسال', 'سنگر', 'کلاچای',
        // Mazandaran
        'ساری', 'بابلسر', 'آمل', 'نکا', 'بابل', 'رودهن', 'نور', 'چالوس', 'رامسر', 'تنکابن', 'جویبار', 'شیرگاه', 'قائم‌شهر', 'عباس‌آباد',
        // Golestan
        'گرگان', 'گنبدکاووس', 'علی‌آباد کتول', 'آق‌قلا', 'بندرترکمن', 'کلار‌آباد', 'میندان', 'نوکنده', 'مراوه', 'رامیان',
    ]));
}

function render_city_options(string $selected = ''): string {
    $options = '';
    $cities = iran_cities();
    foreach ($cities as $city) {
        $selectedAttr = $city === $selected ? ' selected' : '';
        $options .= '<option value="' . h($city) . '"' . $selectedAttr . '>' . h($city) . '</option>';
    }
    if ($selected !== '' && !in_array($selected, $cities, true)) {
        $options = '<option value="' . h($selected) . '" selected>' . h($selected) . '</option>' . $options;
    }
    return $options;
}

function auto_expire_listings(): int {
    if (!db_has_table('listings')) {
        return 0;
    }
    // مدت اعتبار آگهی (روز) از .env قابل تنظیم است؛ مقدار ≤ ۰ یعنی انقضای خودکار غیرفعال (آگهی‌ها دائمی).
    $ttlRaw = getenv('SWAPIN_LISTING_TTL_DAYS');
    $ttl = ($ttlRaw === false || trim((string) $ttlRaw) === '') ? 60 : (int) $ttlRaw;
    if ($ttl <= 0) {
        return 0;
    }
    try {
        db_ensure_enum_values(
            'listings',
            'status',
            ['active', 'reserved', 'expired', 'traded', 'deleted', 'inactive', 'sold', 'paused', 'draft'],
            'active'
        );
        // ثبت زمان تغییر وضعیت برای شروع پنجرهٔ ۳۰روزهٔ سئوی آگهی غیرفعال (سند — Q17).
        $changedAt = db_has_column('listings', 'status_changed_at') ? ', status_changed_at = NOW()' : '';
        // مبنای انقضا «تاریخ انتشار» است نه «تاریخ ثبت»؛ در غیر این صورت
        // آگهیِ قدیمی‌تر از ۶۰ روز بلافاصله پس از تأیید مجدد توسط ادمین دوباره
        // منقضی می‌شد و روی سایت نمایش داده نمی‌شد. (updated_at مناسب نیست چون
        // با هر بازدید تغییر می‌کند.)
        $refExpr = db_has_column('listings', 'published_at')
            ? 'COALESCE(published_at, created_at)'
            : 'created_at';
        $stmt = DB::query(
            "UPDATE listings
             SET status = 'expired', updated_at = NOW(){$changedAt}
             WHERE status = 'active' AND {$refExpr} < DATE_SUB(NOW(), INTERVAL {$ttl} DAY)"
        );
        return $stmt->rowCount();
    } catch (Throwable $e) {
        swapin_debug_log('auto-expire-listings', ['msg' => $e->getMessage()]);
        return 0;
    }
}

/**
 * تغییر وضعیت آگهی با ثبت زمان تغییر (سند — Q17).
 * خروجی از «active» → تنظیم status_changed_at = NOW()؛ بازگشت به «active» → پاک‌سازی آن.
 */
function swaapin_set_listing_status(int $listingId, string $status): void {
    if ($listingId <= 0 || $status === '') {
        return;
    }
    try {
        // «فعال‌سازی مجدد» = انتشار دوباره؛ تاریخ انتشار بازنشانی می‌شود تا پنجرهٔ
        // ۶۰روزهٔ انقضای خودکار از نو شمرده شود (وگرنه آگهیِ قدیمی بلافاصله منقضی می‌شد).
        $pubSet = ($status === 'active' && db_has_column('listings', 'published_at')) ? ', published_at = NOW()' : '';
        if (db_has_column('listings', 'status_changed_at')) {
            if ($status === 'active') {
                DB::query("UPDATE listings SET status = ?, status_changed_at = NULL, updated_at = NOW(){$pubSet} WHERE id = ?", [$status, $listingId]);
            } else {
                DB::query('UPDATE listings SET status = ?, status_changed_at = NOW(), updated_at = NOW() WHERE id = ?', [$status, $listingId]);
            }
        } else {
            DB::query("UPDATE listings SET status = ?, updated_at = NOW(){$pubSet} WHERE id = ?", [$status, $listingId]);
        }
    } catch (Throwable $e) {
        swapin_debug_log('set-listing-status', ['id' => $listingId, 'status' => $status, 'msg' => $e->getMessage()]);
    }

    // تغییر وضعیت آگهی محتوای عمومی را تغییر می‌دهد؛ کش صفحه پاک می‌شود تا
    // آگهیِ تازه‌منتشرشده فوراً دیده شود (وگرنه تا انقضای TTL پنهان می‌ماند).
    if (function_exists('page_cache_flush')) {
        page_cache_flush();
    }
}

function db_filter_row(string $table, array $data): array {
    return array_intersect_key($data, array_flip(db_table_columns($table)));
}

// ══════════════════════════════════════════════════════════════════════════════
// Site-wide aggregated stats (cached per-request, plus short file cache)
// ══════════════════════════════════════════════════════════════════════════════
function get_site_stats(): array {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $cachePath  = __DIR__ . '/../storage/private/site_stats.json';
    $cacheTtl   = 3600;
    $fromCache  = false;

    if (is_file($cachePath)) {
        $mtime = filemtime($cachePath);
        if ($mtime !== false && (time() - $mtime) < $cacheTtl) {
            $raw = @file_get_contents($cachePath);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['users'], $decoded['listings'], $decoded['trades'], $decoded['stores'])) {
                    $fromCache = true;
                    $cached = $decoded;
                }
            }
        }
    }

    if (!$fromCache) {
        $users    = 0;
        $listings = 0;
        $trades   = 0;
        $stores   = 0;

        try {
            $u = DB::fetch('SELECT COUNT(*) AS c FROM users WHERE is_active = 1');
            $users = (int)($u['c'] ?? 0);
        } catch (Throwable) { $users = 0; }

        try {
            $l = DB::fetch("SELECT COUNT(*) AS c FROM listings WHERE status = 'active' AND review_status = 'approved'");
            $listings = (int)($l['c'] ?? 0);
        } catch (Throwable) { $listings = 0; }

        try {
            $t = DB::fetch("SELECT COUNT(*) AS c FROM trades WHERE status = 'completed'");
            $trades = (int)($t['c'] ?? 0);
        } catch (Throwable) { $trades = 0; }

        try {
            $sCol = db_has_column('users', 'seller_type') ? "seller_type = 'store'" : "store_name IS NOT NULL AND store_name != ''";
            $s = DB::fetch("SELECT COUNT(*) AS c FROM users WHERE is_active = 1 AND ($sCol)");
            $stores = (int)($s['c'] ?? 0);
        } catch (Throwable) { $stores = 0; }

        $cached = [
            'users'    => $users,
            'listings' => $listings,
            'trades'   => $trades,
            'stores'   => $stores,
            'updated_at' => time(),
        ];

        @file_put_contents($cachePath, json_encode($cached, JSON_UNESCAPED_UNICODE));
    }

    return $cached;
}

// ══════════════════════════════════════════════════════════════════════════════
// Auth helpers
// ══════════════════════════════════════════════════════════════════════════════
function auth_user(): ?array {
    $uid = $_SESSION['user_id'] ?? (defined('DEVICE_READ_UID') ? DEVICE_READ_UID : null);
    if (!$uid) return null;
    static $cached = null;
    if ($cached !== null) return $cached;
    $cached = DB::fetch('SELECT * FROM users WHERE id = ? AND is_active = 1', [$uid]);
    return $cached;
}

function require_auth(): array {
    $user = auth_user();
    if (!$user) {
        $redirect = urlencode($_SERVER['REQUEST_URI']);
        header('Location: ' . APP_URL . '/auth/login?redirect=' . $redirect);
        exit;
    }
    // پس از ورود اولیه، تکمیل مشخصات (نام و شهر) اجباری است.
    $requestUri = $_SERVER['REQUEST_URI'] ?? '';
    $exemptPaths = ['/auth/complete-name', '/auth/logout', '/profile/edit'];
    $isExempt = false;
    foreach ($exemptPaths as $path) {
        if (strpos($requestUri, $path) !== false) {
            $isExempt = true;
            break;
        }
    }
    if (!$isExempt && !user_profile_is_complete($user)) {
        $redirect = urlencode($_SERVER['REQUEST_URI']);
        header('Location: ' . APP_URL . '/auth/complete-name?redirect=' . $redirect);
        exit;
    }
    return $user;
}

function require_complete_profile(array $user, ?string $redirectBack = null): void {
    if (user_profile_is_complete($user)) return;
    $redirect = $redirectBack ?? urlencode($_SERVER['REQUEST_URI'] ?? '');
    header('Location: ' . APP_URL . '/profile/edit?redirect=' . $redirect);
    exit;
}

function login_user(int $uid, bool $linkCurrentSession = false): void {
    if (isset($_SESSION['device_family']) || isset($_COOKIE['__Host-swaapin-device'])) {
        device_forget();
    }
    $wasAnonymous = empty($_SESSION['user_id']);
    $preauthSessionKey = $linkCurrentSession && $wasAnonymous
        && session_status() === PHP_SESSION_ACTIVE && session_id() !== ''
        ? hash('sha256', session_id()) : null;
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session initialization failed');
    }
    $_SESSION['user_id'] = $uid;
    DB::query('UPDATE users SET last_seen = NOW() WHERE id = ?', [$uid]);
    require_once __DIR__ . '/behavior.php';
    $consentRecorded = false;
    if ($preauthSessionKey !== null && !behavior_optout()) {
        try {
            $consentRecorded = behavior_log_events([[
                'event_type' => 'identity_link_consent',
                'object_type' => 'user',
                'object_id' => $uid,
                'meta' => [
                    'preauth_session_key' => $preauthSessionKey,
                    'consent_version' => 'same_session_v1',
                ],
                'dedupe_key' => hash('sha256', 'identity_link_consent|same_session_v1|' . $uid . '|' . $preauthSessionKey),
            ]], $uid, '', true) === 1;
        } catch (Throwable) {
            // A telemetry failure must not block authentication or create a link.
        }
    }
    if ($wasAnonymous && !$consentRecorded) {
        // Guest acquisition is also an identity link. Without persisted proof,
        // the authenticated session must start unattributed.
        unset($_SESSION['acquisition_source'], $_SESSION['acquisition_medium'], $_SESSION['acquisition_campaign']);
        $_SESSION['acquisition_first_touch_v1'] = 1;
    }
    behavior_record_business_event('login', $uid, 'user', $uid, [
        'dedupe_key' => hash('sha256', 'login|' . $uid . '|' . session_id()),
    ]);
}

function logout_user(): void {
    if (isset($_SESSION['device_family']) || isset($_COOKIE['__Host-swaapin-device'])) {
        device_forget();
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    session_start();
    session_regenerate_id(true);
    unset($_SESSION['_csrf']);
}

function user_profile_is_complete(array $user): bool {
    $name = trim((string)($user['name'] ?? ''));
    $city = trim((string)($user['city'] ?? ''));
    if (mb_strlen($name) < 2) {
        return false;
    }
    return $city !== '' && in_array($city, iran_cities(), true);
}

function register_phone_user(string $phoneIntl): int {
    $existing = DB::fetch('SELECT id FROM users WHERE phone = ? LIMIT 1', [$phoneIntl]);
    if ($existing) {
        return (int)$existing['id'];
    }
    try {
        $newId = (int) DB::insert('users', db_filter_row('users', [
            'name'               => '',
            'email'              => null,
            'phone'              => $phoneIntl,
            'phone_verified_at'  => date('Y-m-d H:i:s'),
            'city'               => null,
            'password_hash'      => password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
            'verification_level' => 1,
            'credit_balance'     => 0,
        ]));
        require_once __DIR__ . '/behavior.php';
        behavior_record_business_event('signup', $newId, 'user', $newId);
        if (function_exists('notify_admin_event')) {
            try {
                notify_admin_event('new_user', ['phone' => $phoneIntl]);
            } catch (Throwable) {
            }
        }
        return $newId;
    } catch (Throwable $e) {
        // درخواست هم‌زمان با همین شماره — ردیف موجود را برگردان
        $existing = DB::fetch('SELECT id FROM users WHERE phone = ? LIMIT 1', [$phoneIntl]);
        if ($existing) {
            return (int)$existing['id'];
        }
        throw $e;
    }
}

function notify_profile_completion(int $userId): void {
    if (!db_has_table('notifications')) {
        return;
    }
    $existing = DB::fetch(
        'SELECT id FROM notifications WHERE user_id = ? AND type = ? AND is_read = 0 LIMIT 1',
        [$userId, 'profile']
    );
    if ($existing) {
        return;
    }
    DB::insert('notifications', [
        'user_id' => $userId,
        'type'    => 'profile',
        'title'   => 'پروفایل خود را تکمیل کنید',
        'body'    => 'برای ثبت آگهی یا معامله، نام و شهر خود را در پروفایل وارد کنید.',
        'link'    => APP_URL . '/profile/edit',
        'is_read' => 0,
    ]);
}

function dismiss_profile_completion_notifications(int $userId): void {
    if (!db_has_table('notifications')) {
        return;
    }
    DB::query(
        'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND type = ? AND is_read = 0',
        [$userId, 'profile']
    );
}

function app_url(string $path = ''): string {
    $path = ltrim($path, '/');
    return $path === '' ? APP_URL . '/' : APP_URL . '/' . $path;
}

/**
 * اسلاگ فارسی آگهی از روی عنوان (طبق سند معماری سئو: حروف فارسی، جداکننده «-»).
 * اگر اسلاگ معتبر ساخته نشود (خالی / رزروشده / فقط رقم) رشته خالی برمی‌گردد.
 */
function listing_slug(string $title): string {
    $title = trim(strip_tags($title));
    if ($title === '') {
        return '';
    }

    // یکسان‌سازی نیم‌فاصله و حروف عربی/فارسی پرکاربرد
    $title = str_replace(
        ["\xE2\x80\x8C", 'ي', 'ك', 'ة', 'ۀ', 'ؤ', 'إ', 'أ'],
        ['-', 'ی', 'ک', 'ه', 'ه', 'و', 'ا', 'ا'],
        $title
    );

    $title = preg_replace('/[^\p{L}\p{N}]+/u', '-', $title) ?? '';
    $title = trim($title, '-');
    $title = mb_strtolower($title, 'UTF-8');

    if (mb_strlen($title, 'UTF-8') > 70) {
        $title = rtrim(mb_substr($title, 0, 70, 'UTF-8'), '-');
    }

    // کلمات رزروشده/سیستمی نباید سگمنت اول URL شوند (تداخل با روت‌های موجود)
    static $reserved = [
        'api', 'admin', 'includes', 'seed', 'database', 'storage', 'tools', 'vendor', 'logs', 'backups', 'sql',
        'store', 'orders', 'chat', 'store-offers', 'shops', 'search', 'shop', 'support', 'pwa', 'sep',
        'iso', 'listing', 'listings', 'auth', 'page', 'src', 'css', 'js', 'assets', 'scripts', 'ops', 'blog',
        'v', 's', 'list', 'iran', 'new', 'app', 'index', 'profile', 'dashboard', 'trades', 'wallet', 'sitemap',
        'clubs', 'club', 'community', 'services',
    ];

    if ($title === '' || in_array($title, $reserved, true) || ctype_digit($title)) {
        return '';
    }

    return $title;
}

/**
 * آدرس کانونیکال آگهی: /{fa-slug}/{id}  (بدون پیشوند /v/ طبق تصمیم پروژه).
 * اگر اسلاگ ساخته نشود: /{id}.  آرایه آگهی یا شناسه عددی را می‌پذیرد.
 */
function listing_url($listing, ?string $title = null): string {
    if (is_array($listing)) {
        $id = (int) ($listing['id'] ?? 0);
        if ($title === null) {
            $title = (string) ($listing['title'] ?? '');
        }
    } else {
        $id = (int) $listing;
    }

    if ($id <= 0) {
        return APP_URL . '/iran';
    }

    $slug = listing_slug((string) $title);

    return $slug === '' ? APP_URL . '/' . $id : APP_URL . '/' . rawurlencode($slug) . '/' . $id;
}

// ══════════════════════════════════════════════════════════════════════════════
// Wallet / Credit helpers
//
// ref_type + ref_id semantics:
//   none                — welcome bonus, demo deposit (ref_id NULL)
//   trade               — ref_id + trade_id = trades.id; listing_id = user's listing in trade
//   trade_offer         — ref_id = trade_offers.id
//   listing             — ref_id + listing_id = listings.id (generic listing fee)
//   listing_bump        — ref_id = listing_bumps.id; listing_id = listings.id
//   subscription_order  — ref_id = subscription_orders.id
//   inspection_request  — ref_id = inspection_requests.id; listing_id = listings.id
//   external            — ref_id = external reference when no internal payment row exists
//   payment             — ref_id + payment_id = payments.id; bank_ref_num = gateway reference number
// ══════════════════════════════════════════════════════════════════════════════
function wallet_listing_for_trade_user(array $trade, int $userId): ?int {
    if ((int)$userId === (int)$trade['user_a_id']) {
        return (int)$trade['listing_a_id'];
    }
    if ((int)$userId === (int)$trade['user_b_id'] && !empty($trade['listing_b_id'])) {
        return (int)$trade['listing_b_id'];
    }
    return null;
}

function credit_transact(int $userId, string $type, float $amount, string $note = '', array $ctx = []): void {
    $refType      = $ctx['ref_type'] ?? 'none';
    $refId        = isset($ctx['ref_id']) && is_numeric((string)$ctx['ref_id']) ? (int)$ctx['ref_id'] : null;
    $paymentId    = isset($ctx['payment_id']) && is_numeric((string)$ctx['payment_id']) ? (int)$ctx['payment_id'] : null;
    $tradeId      = isset($ctx['trade_id']) ? (int)$ctx['trade_id'] : null;
    $listingId    = isset($ctx['listing_id']) ? (int)$ctx['listing_id'] : null;
    $bankRefNum   = isset($ctx['bank_ref_num']) ? trim((string)$ctx['bank_ref_num']) : null;
    $currencyCode = $ctx['currency_code'] ?? DEFAULT_CURRENCY_CODE;
    $currency     = $ctx['currency'] ?? DEFAULT_CURRENCY_LABEL;
    // When false, the ledger row is recorded without touching the wallet balance.
    // Used for payments settled directly through the gateway (money did not come from the wallet).
    $affectBalance = !array_key_exists('affect_balance', $ctx) || $ctx['affect_balance'] !== false;

    if ($tradeId && $refType === 'none') {
        $refType = 'trade';
    }
    if ($tradeId && !$refId) {
        $refId = $tradeId;
    }
    if ($paymentId && $refType === 'none') {
        $refType = 'payment';
    }
    if ($paymentId && !$refId) {
        $refId = $paymentId;
    }

    $pdo = DB::pdo();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        if ($affectBalance) {
            DB::query(
                'UPDATE users SET credit_balance = credit_balance + ? WHERE id = ?',
                [$amount, $userId]
            );
        }
        $user = DB::fetch('SELECT credit_balance FROM users WHERE id = ?', [$userId]);
        $row  = [
            'user_id'       => $userId,
            'type'          => $type,
            'ref_type'      => $refType,
            'amount'        => $amount,
            'balance_after' => $user['credit_balance'],
            'currency_code' => $currencyCode,
            'currency'      => $currency,
            'note'          => $note,
            'ref_id'        => $refId ?: null,
            'payment_id'    => $paymentId ?: null,
            'bank_ref_num'  => $bankRefNum !== '' ? $bankRefNum : null,
            'trade_id'      => $tradeId ?: null,
            'listing_id'    => $listingId ?: null,
        ];
        // Omit columns not yet migrated (older DB before migration_wallet.sql)
        static $walletCols = null;
        if ($walletCols === null) {
            $walletCols = array_column(DB::fetchAll('SHOW COLUMNS FROM wallet_transactions'), 'Field');
        }
        $row = array_intersect_key($row, array_flip($walletCols));
        DB::insert('wallet_transactions', $row);
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// Utility helpers
// ══════════════════════════════════════════════════════════════════════════════
function clean(mixed $val): string {
    if (!is_string($val) && !is_numeric($val)) {
        return '';
    }
    return trim(htmlspecialchars_decode(strip_tags((string)$val)));
}

/**
 * پاکسازی HTML محتوای صفحات CMS (خروجی CKEditor) با نگهداشتن تگهای مجاز.
 * بلوکهای اجرایی، هندلرهای رویداد و پروتکلهای خطرناک حذف میشوند.
 */
function clean_page_html(mixed $html): string {
    if (!is_string($html) || $html === '') {
        return '';
    }

    // حذف کامل بلوکهای خطرناک همراه با محتوایشان
    $html = preg_replace('#<(script|style|iframe|object|embed|form|noscript|svg|math)\b[^>]*>.*?</\1>#is', '', $html);
    $html = preg_replace('#<(script|style|iframe|object|embed|form|noscript|svg|math)\b[^>]*/?>#is', '', $html);

    // فقط تگهای مجاز باقی بمانند
    $allowed = '<p><br><strong><b><em><i><u><s><del><ins><h1><h2><h3><h4><h5><h6>'
        . '<ul><ol><li><a><table><thead><tbody><tfoot><tr><td><th><blockquote>'
        . '<img><hr><span><div><figure><figcaption><sup><sub>';
    $html = strip_tags((string)$html, $allowed);

    // حذف هندلرهای رویداد (onclick، onerror، ...)
    $html = preg_replace('#\son\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);

    // خنثیسازی پروتکلهای خطرناک در href/src
    $html = preg_replace('#(href|src|xlink:href|action|formaction)\s*=\s*(["\']?)\s*(?:javascript|vbscript|data)\s*:[^"\'>\s]*\2#i', '$1="#"', $html);

    // حذف style برای جلوگیری از تزریق چیدمان
    $html = preg_replace('#\sstyle\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);

    return trim($html);
}

function is_valid_phone(string $phone): bool {
    // Basic validation for Iranian phone numbers (starts with 09 and is 11 digits long)
    // This can be expanded for more rigorous validation if needed.
    return (bool) preg_match('/^09\d{9}$/', $phone);
}

function normalize_digits(string $val): string {
    return strtr($val, [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
}

function h(?string $val): string {
    return htmlspecialchars((string)$val ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * تشخیص شمارهٔ تماس ایرانی از یک رشتهٔ ارقام لاتین (بدون جداکننده).
 *  • موبایل: 9xxxxxxxxx / 09xxxxxxxxx / 98xxxxxxxxxx / 0098xxxxxxxxxx
 *  • ثابت:   0 + پیش‌شماره (۲ یا ۳ رقم) + ۸ رقم → ۱۰ یا ۱۱ رقم با شروع صفر
 */
function contact_number_is_phone(string $digits): bool {
    if ($digits === '') {
        return false;
    }
    if (preg_match('/^(?:0?9\d{9}|(?:00)?98\d{10})$/', $digits)) {
        return true;
    }
    return (bool) preg_match('/^0\d{9,10}$/', $digits);
}

/** الگوی مشترک یافتن کاندیدهای عددی (ارقام فارسی/عربی + جداکننده‌های رایج). */
function contact_number_pattern(): string {
    $digit = '0-9\x{06F0}-\x{06F9}\x{0660}-\x{0669}';
    $sep   = '[\s\x{200C}\.\-_\/\(\)]{0,4}';
    return "/(?<![\p{L}\p{N}])([{$digit}](?:{$sep}[{$digit}])*)(?![\p{L}\p{N}])/u";
}

/**
 * پنهان‌سازی شماره‌های تماس در متن آزاد و جایگزینی آن‌ها با «**».
 * ارقام فارسی/عربی و جداکننده‌های رایج (فاصله، خط تیره، نقطه، پرانتز) پوشش داده می‌شوند.
 */
function mask_contact_numbers(string $text): string {
    if ($text === '') {
        return $text;
    }
    return (string) preg_replace_callback(
        contact_number_pattern(),
        static function (array $m): string {
            $digits = (string) preg_replace('/\D+/', '', normalize_digits($m[1]));
            return contact_number_is_phone($digits) ? '**' : $m[1];
        },
        $text
    );
}

/** فهرست شماره‌های تماس پیداشده در متن (برای گزارش/ممیزی، بدون تغییر متن). */
function find_contact_numbers(string $text): array {
    if ($text === '') {
        return [];
    }
    $found = [];
    if (preg_match_all(contact_number_pattern(), $text, $m)) {
        foreach ($m[1] as $candidate) {
            $digits = (string) preg_replace('/\D+/', '', normalize_digits($candidate));
            if (contact_number_is_phone($digits)) {
                $found[] = $candidate;
            }
        }
    }
    return array_values(array_unique($found));
}

function paginate(int $total, int $perPage, int $page): array {
    $pages  = (int)ceil($total / $perPage);
    $page   = max(1, min($page, max(1, $pages)));
    $offset = ($page - 1) * $perPage;
    return [
        'total'    => $total,
        'pages'    => $pages,
        'page'     => $page,
        'offset'   => $offset,
        'has_prev' => $page > 1,
        'has_next' => $page < $pages,
    ];
}

function validate_uploaded_image(array $file): ?array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $maxSize = 5 * 1024 * 1024;
    if (($file['size'] ?? 0) > $maxSize || empty($file['tmp_name']) || !is_file($file['tmp_name'])) {
        return null;
    }

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/jpg'  => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
        'image/x-png'=> 'png',
        'image/x-jpeg'=> 'jpg',
        'image/pjpeg'=> 'jpg',
    ];
    $extMap = [
        'jpg'  => 'jpg',
        'jpeg' => 'jpg',
        'png'  => 'png',
        'webp' => 'webp',
        'gif'  => 'gif',
    ];

    $magicBytesMime = null;
    $magicHandle = @fopen($file['tmp_name'], 'rb');
    if ($magicHandle) {
        $magicBytes = @fread($magicHandle, 16);
        @fclose($magicHandle);
        if ($magicBytes !== false && strlen($magicBytes) >= 4) {
            if (substr($magicBytes, 0, 3) === "\xFF\xD8\xFF") {
                $magicBytesMime = 'image/jpeg';
            } elseif (substr($magicBytes, 0, 8) === "\x89PNG\r\n\x1a\n") {
                $magicBytesMime = 'image/png';
            } elseif (substr($magicBytes, 0, 4) === 'RIFF' && strlen($magicBytes) >= 12 && substr($magicBytes, 8, 4) === 'WEBP') {
                $magicBytesMime = 'image/webp';
            } elseif (substr($magicBytes, 0, 6) === 'GIF87a' || substr($magicBytes, 0, 6) === 'GIF89a') {
                $magicBytesMime = 'image/gif';
            }
        }
    }

    $finfoMime = null;
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = @finfo_file($finfo, $file['tmp_name']);
            if (is_string($detected) && $detected !== '') {
                $finfoMime = strtolower(trim($detected));
            }
            @finfo_close($finfo);
        }
    }

    $mimeContentMime = null;
    if (function_exists('mime_content_type')) {
        $detected = @mime_content_type($file['tmp_name']);
        if (is_string($detected) && $detected !== '') {
            $mimeContentMime = strtolower(trim($detected));
        }
    }

    $info = @getimagesize($file['tmp_name']);
    $imageMime = is_array($info) && !empty($info['mime'])
        ? strtolower((string)$info['mime'])
        : null;

    $originalExt = strtolower((string)pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $normalizedExt = $extMap[$originalExt] ?? null;

    $normalizedMime = null;
    $candidates = array_values(array_filter([$finfoMime, $mimeContentMime, $imageMime, $magicBytesMime]));
    foreach ($candidates as $c) {
        if (isset($allowed[$c])) { $normalizedMime = $c; break; }
    }

    if ($normalizedMime === null && $info !== false && $normalizedExt !== null) {
        foreach (['image/' . $normalizedExt, 'image/x-' . $normalizedExt] as $probe) {
            if (isset($allowed[$probe])) { $normalizedMime = $probe; break; }
        }
    }

    if ($normalizedMime) {
        $ext = $allowed[$normalizedMime];
    } elseif ($normalizedExt && ($imageMime !== null || $magicBytesMime !== null || $info !== false)) {
        $ext = $normalizedExt;
    } else {
        return null;
    }

    if ($info === false && $magicBytesMime === null) {
        return null;
    }

    return ['ext' => $ext, 'mime' => $normalizedMime ?: ($imageMime ?: ($magicBytesMime ?: ('image/' . $ext)))];
}

function store_uploaded_image(array $file, string $prefix, string $destDir): ?string {
    $valid = validate_uploaded_image($file);
    if (!$valid) {
        return null;
    }

    $filename = $prefix . '_' . uniqid('', true) . '_' . time() . '.' . $valid['ext'];
    $destDir  = rtrim($destDir, '/\\') . DIRECTORY_SEPARATOR;

    if (!is_dir($destDir)) {
        if (!@mkdir($destDir, 0775, true) && !is_dir($destDir)) {
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('upload-mkdir-failed', ['dir' => $destDir, 'error' => error_get_last()]);
            }
            return null;
        }
    }

    if (!is_writable($destDir)) {
        @chmod($destDir, 0775);
    }
    if (!is_writable($destDir)) {
        @chmod($destDir, 0777);
    }
    if (!is_writable($destDir)) {
        $probeFile = $destDir . 'write_probe_' . uniqid() . '.tmp';
        $probeWrite = @file_put_contents($probeFile, 'probe');
        if ($probeWrite === false) {
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('upload-dir-not-writable', ['dir' => $destDir, 'probe_error' => error_get_last(), 'disk_free' => @disk_free_space($destDir)]);
            }
            return null;
        }
        @unlink($probeFile);
    }

    $dest = $destDir . $filename;
    $tmpName = $file['tmp_name'] ?? '';
    $moved = false;

    if ($tmpName !== '' && is_uploaded_file($tmpName)) {
        $moved = @move_uploaded_file($tmpName, $dest);
    }

    if (!$moved && $tmpName !== '' && is_file($tmpName)) {
        if (@copy($tmpName, $dest)) {
            $moved = true;
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('upload-used-copy-fallback', ['tmp' => $tmpName, 'dest' => $dest]);
            }
        }
    }

    if (!$moved) {
        if (function_exists('swapin_debug_log')) {
            swapin_debug_log('upload-move-failed', [
                'tmp'           => $tmpName,
                'dest'          => $dest,
                'writable'      => is_writable($destDir),
                'is_uploaded'   => $tmpName !== '' ? is_uploaded_file($tmpName) : false,
                'tmp_is_file'   => $tmpName !== '' ? is_file($tmpName) : false,
                'disk_free'     => @disk_free_space($destDir),
                'php_error'     => error_get_last(),
            ]);
        }
        return null;
    }

    @chmod($dest, 0644);
    return $filename;
}

function upload_image(array $file, string $prefix = 'img'): ?string {
    return store_uploaded_image($file, $prefix, UPLOAD_DIR);
}

function upload_private_image(array $file, string $prefix = 'kyc'): ?string {
    return store_uploaded_image($file, $prefix, PRIVATE_UPLOAD_DIR);
}

function timeago(string $datetime): string {
    $diff = max(0, time() - strtotime($datetime));
    if ($diff < 60)       return 'چند لحظه پیش';
    if ($diff < 3600)     return (int)($diff / 60) . ' دقیقه پیش';
    if ($diff < 86400)    return (int)($diff / 3600) . ' ساعت پیش';
    if ($diff < 604800)   return (int)($diff / 86400) . ' روز پیش';
    if ($diff < 2592000)  return (int)($diff / 604800) . ' هفته پیش';
    if ($diff < 31536000) return (int)($diff / 2592000) . ' ماه پیش';
    return (int)($diff / 31536000) . ' سال پیش';
}

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/category_rules.php';
require_once __DIR__ . '/category_fields.php';
require_once __DIR__ . '/discounts.php';
require_once __DIR__ . '/listing_validator.php';
require_once __DIR__ . '/kyc_service.php';
require_once __DIR__ . '/v2.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/store_orders.php';
require_once __DIR__ . '/store_api.php';
require_once __DIR__ . '/saved_searches.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/google_auth.php';

$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_readable($vendorAutoload)) {
    require_once $vendorAutoload;
}

// Mail configuration from mail_secrets.php or defaults
$mailSecretsPath = __DIR__ . '/mail_secrets.php';
if (file_exists($mailSecretsPath)) {
    require_once $mailSecretsPath;
}

// Set mail defaults if not defined
if (!defined('MAIL_ENABLED')) {
    define('MAIL_ENABLED', true);
}
if (!defined('MAIL_SMTP_HOST')) {
    define('MAIL_SMTP_HOST', 'mail.swaapin.ir');
}
if (!defined('MAIL_SMTP_PORT')) {
    define('MAIL_SMTP_PORT', 587);
}
if (!defined('MAIL_SMTP_SECURE')) {
    define('MAIL_SMTP_SECURE', 'tls');
}
if (!defined('MAIL_SMTP_USER')) {
    define('MAIL_SMTP_USER', 'info@swaapin.ir');
}
if (!defined('MAIL_SMTP_PASS')) {
    define('MAIL_SMTP_PASS', 'nuBrX0zz');
}
if (!defined('MAIL_FROM_EMAIL')) {
    define('MAIL_FROM_EMAIL', 'info@swaapin.ir');
}
if (!defined('MAIL_FROM_NAME')) {
    define('MAIL_FROM_NAME', 'سواَپین');
}
if (!defined('MAIL_REPLY_TO')) {
    define('MAIL_REPLY_TO', 'info@swaapin.ir');
}
if (!defined('MAIL_ADMIN_TO')) {
    define('MAIL_ADMIN_TO', 'info@swaapin.ir');
}
if (!defined('EMAILJS_ENABLED')) {
    define('EMAILJS_ENABLED', false);
}
if (!defined('EMAILJS_PUBLIC_KEY')) {
    define('EMAILJS_PUBLIC_KEY', '');
}
if (!defined('EMAILJS_SERVICE_ID')) {
    define('EMAILJS_SERVICE_ID', '');
}
if (!defined('EMAILJS_CONTEMPLATE_ID')) {
    define('EMAILJS_CONTEMPLATE_ID', '');
}
require_once __DIR__ . '/mail.php';

// SMS configuration from sms_secrets.php or defaults
$smsSecretsPath = __DIR__ . '/sms_secrets.php';
if (file_exists($smsSecretsPath)) {
    require_once $smsSecretsPath;
}

// Set defaults if not defined
if (!defined('SMS_ENABLED')) {
    define('SMS_ENABLED', true);
}
if (!defined('SMS_IRANPAYAMAK_API_KEY')) {
    define('SMS_IRANPAYAMAK_API_KEY', 'XmuNKUha9fZhz365DH2BjkKIoNyNXhaHX0dqxq2pQW24vXbKXQ');
}
if (!defined('SMS_IRANPAYAMAK_PATTERN_CODE')) {
    define('SMS_IRANPAYAMAK_PATTERN_CODE', 'mMR4lJx2Jq');
}
if (!defined('SMS_IRANPAYAMAK_LINE_NUMBER')) {
    define('SMS_IRANPAYAMAK_LINE_NUMBER', '50002178584000');
}
if (!defined('SMS_NUMBER_FORMAT')) {
    define('SMS_NUMBER_FORMAT', 'english');
}
if (!defined('SMS_OTP_ATTRIBUTE_MAP')) {
    define('SMS_OTP_ATTRIBUTE_MAP', [
    'code' => '{code}',
    'minutes' => '{minutes}',
]);
}
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/notify_admin.php';

// AI configuration from ai_secrets.php or defaults
$aiSecretsPath = __DIR__ . '/ai_secrets.php';
if (file_exists($aiSecretsPath)) {
    require_once $aiSecretsPath;
}

// Set AI defaults if not defined (should be set in ai_secrets.php)
if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', '');
}
if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-flash-lite-latest');
}
if (!defined('AI_CHAT_USER_LIMIT')) {
    define('AI_CHAT_USER_LIMIT', 30);
}
if (!defined('AI_CHAT_USER_WINDOW')) {
    define('AI_CHAT_USER_WINDOW', 3600);
}
// سقف گفتگوی مهمان (منبع واحد؛ هم API و هم متن صفحهٔ چت/معرفی از این عدد می‌خوانند)
if (!defined('AI_CHAT_GUEST_LIMIT')) {
    define('AI_CHAT_GUEST_LIMIT', 4);
}
if (!defined('AI_CHAT_GUEST_WINDOW')) {
    define('AI_CHAT_GUEST_WINDOW', 3600);
}
if (!defined('AI_MATCH_REFRESH_LIMIT')) {
    define('AI_MATCH_REFRESH_LIMIT', 6);
}
if (!defined('AI_MATCH_REFRESH_WINDOW')) {
    define('AI_MATCH_REFRESH_WINDOW', 3600);
}
if (!defined('AI_VALUATE_USER_LIMIT')) {
    define('AI_VALUATE_USER_LIMIT', 3);
}
if (!defined('AI_VALUATE_USER_WINDOW')) {
    define('AI_VALUATE_USER_WINDOW', 900);
}

// Barchin (برچین) — کلید جمع‌آوری آگهی‌های دیوار از barchin_secrets.php یا ENV
$barchinSecretsPath = __DIR__ . '/barchin_secrets.php';
if (file_exists($barchinSecretsPath)) {
    require_once $barchinSecretsPath;
}
if (!defined('BARCHIN_API_KEY')) {
    $_swapinBarchinKey = getenv('BARCHIN_API_KEY');
    define('BARCHIN_API_KEY', ($_swapinBarchinKey !== false && $_swapinBarchinKey !== '') ? $_swapinBarchinKey : '');
}
if (!defined('BARCHIN_API_BASE')) {
    define('BARCHIN_API_BASE', 'https://barchin.net/api');
}
if (!defined('LISTING_NEARBY_DEFAULT_RADIUS_KM')) {
    define('LISTING_NEARBY_DEFAULT_RADIUS_KM', 15.0);
}
if (!defined('LISTING_NEARBY_MAX_RADIUS_KM')) {
    define('LISTING_NEARBY_MAX_RADIUS_KM', 50.0);
}
if (!defined('LISTING_NEARBY_POOL_LIMIT')) {
    define('LISTING_NEARBY_POOL_LIMIT', 60);
}
if (!defined('LISTING_NEARBY_SMART_MIN_RESULTS')) {
    define('LISTING_NEARBY_SMART_MIN_RESULTS', 3);
}
if (!defined('LISTING_NEARBY_SMART_MIN_RELEVANT')) {
    define('LISTING_NEARBY_SMART_MIN_RELEVANT', 2);
}
if (!defined('LISTING_NEARBY_SMART_RELEVANT_SCORE')) {
    define('LISTING_NEARBY_SMART_RELEVANT_SCORE', 50);
}
if (!defined('LISTING_SWAP_SUGGESTIONS_LIMIT')) {
    define('LISTING_SWAP_SUGGESTIONS_LIMIT', 6);
}
if (!defined('LISTING_SWAP_AI_POOL_LIMIT')) {
    define('LISTING_SWAP_AI_POOL_LIMIT', 12);
}
if (!defined('LISTING_SWAP_FINAL_SWAP_WEIGHT')) {
    define('LISTING_SWAP_FINAL_SWAP_WEIGHT', 0.82);
}
if (!defined('LISTING_SWAP_FINAL_LOCATION_WEIGHT')) {
    define('LISTING_SWAP_FINAL_LOCATION_WEIGHT', 0.18);
}
if (!defined('LISTING_SWAP_AI_MAX_REASONS')) {
    define('LISTING_SWAP_AI_MAX_REASONS', 5);
}
if (!defined('LISTING_SWAP_AI_MIN_VALID_MATCHES')) {
    define('LISTING_SWAP_AI_MIN_VALID_MATCHES', 2);
}
if (!defined('LISTING_FRESHNESS_SCORE_TODAY')) {
    define('LISTING_FRESHNESS_SCORE_TODAY', 100);
}
if (!defined('LISTING_FRESHNESS_SCORE_3D')) {
    define('LISTING_FRESHNESS_SCORE_3D', 85);
}
if (!defined('LISTING_FRESHNESS_SCORE_7D')) {
    define('LISTING_FRESHNESS_SCORE_7D', 65);
}
if (!defined('LISTING_FRESHNESS_SCORE_OLD')) {
    define('LISTING_FRESHNESS_SCORE_OLD', 40);
}
if (!defined('LISTING_SWAP_OFFER_MESSAGE_MAX')) {
    define('LISTING_SWAP_OFFER_MESSAGE_MAX', 500);
}
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/ai_delivery.php';
require_once __DIR__ . '/listing_freshness.php';
require_once __DIR__ . '/listing_nearby.php';
require_once __DIR__ . '/locations.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/site_settings.php';
require_once __DIR__ . '/listing_swap_suggestions.php';
require_once __DIR__ . '/listing_swap_feedback.php';
require_once __DIR__ . '/listing_swap_offers.php';
require_once __DIR__ . '/store_swap_offers.php';
require_once __DIR__ . '/google_auth.php';
require_once __DIR__ . '/sep_payment.php';
require_once __DIR__ . '/clubs.php';
require_once __DIR__ . '/swap_landings.php';
