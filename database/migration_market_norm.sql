-- ============================================================================
-- سواپین — ساختار داده و طبقه‌بندی موتور تخمین قیمت (لایه‌ی norm)
-- دیتابیس هدف: swaapin_market
-- وضعیت: پیشنهاد — فقط CREATE جدول جدید و ADD ستون. هیچ چیز حذف/بازنویسی نمی‌شود.
-- اعمال با اجرای دستی روی سرور (این فایل به‌صورت خودکار اجرا نمی‌شود).
--
-- تصمیم‌ها:
--   * لایه‌ی raw همان `market_comps` است؛ جدول raw تکراری ساخته نمی‌شود.
--   * `subcategory` و `item_type` از نوع VARCHAR (نه ENUM) هستند تا افزودن زیردسته/نوع
--     جدید فقط با config + ماژول + features_json ممکن باشد، بدون تغییر ستون‌های جدول.
--   * دو کلید تکراری: `dedup_key` (بدون قیمت: عنوان نرمال‌شده + مدل کانونیک + منبع + source_id)
--     و `cross_dup_key` (شامل قیمت، برای تکراری بین‌پلتفرمی). هر دو بعد از نرمال‌سازی ساخته
--     می‌شوند و با `norm_version` قابل بازسازی‌اند.
--   * `UNIQUE KEY (raw_id)` تضمین می‌کند بازپردازش با `norm_version` جدید ردیف موجود را
--     UPDATE کند، نه اینکه ردیف تکراری بسازد.
-- ============================================================================

-- ─────────────────────────────── لایه ۲: listings_norm ───────────────────────
CREATE TABLE IF NOT EXISTS `listings_norm` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

  -- هویت (ارجاع به لایه‌ی raw = market_comps)
  `raw_id`              BIGINT UNSIGNED NOT NULL,
  `source`              VARCHAR(32)  NOT NULL DEFAULT '',
  `source_id`           VARCHAR(64)  NOT NULL DEFAULT '',
  `url_hash`            CHAR(40)     NOT NULL DEFAULT '',
  `title_norm`          VARCHAR(512) NOT NULL DEFAULT '',   -- عنوان نرمال‌شده (برای dedupe/گزارش)
  `dedup_key`           CHAR(40)     NOT NULL DEFAULT '',   -- عنوان نرمال‌شده + مدل کانونیک + منبع + source_id (بدون قیمت)
  `cross_dup_key`       CHAR(40)     NOT NULL DEFAULT '',   -- تکراری بین‌پلتفرمی (شامل قیمت)

  -- طبقه‌بندی
  `category`            VARCHAR(32)  NOT NULL DEFAULT '',
  `subcategory`         VARCHAR(32)  NOT NULL DEFAULT '',   -- mobile|laptop|tablet|console|...
  `item_type`           VARCHAR(32)  NOT NULL DEFAULT 'unknown', -- device_original|device_replica|accessory|part|bundle_or_generic|unknown
  `accessory_kind`      VARCHAR(32)  NOT NULL DEFAULT '',   -- case|cable|glass|charger|stand|bag|...
  `compatible_with`     VARCHAR(96)  NOT NULL DEFAULT '',   -- canonical_model_key هدف لوازم جانبی
  `canonical_model_key` VARCHAR(96)  NOT NULL DEFAULT '',   -- apple|iphone-13-pro-max
  `classify_source`     VARCHAR(16)  NOT NULL DEFAULT '',   -- rule|llm|manual
  `classify_confidence` DECIMAL(4,3) NOT NULL DEFAULT 0.000,
  `unknown_reason`      VARCHAR(48)  NOT NULL DEFAULT '',   -- دلیل نامشخص بودن (item_type_unknown|brand_unknown|model_unknown)

  -- کیفیت داده (۰..۱؛ مستقل از confidence تخمین قیمت)
  `data_quality_score`  DECIMAL(4,3) NOT NULL DEFAULT 0.000,
  `data_quality_signals` JSON        NULL,                  -- سیگنال‌های خامِ امتیاز کیفیت (قابل‌ردیابی)

  -- ویژگی‌های عمومی (NULL = نامشخص، هرگز حدس نزن)
  `brand`               VARCHAR(64)  NULL,
  `model`               VARCHAR(96)  NULL,
  `variant`             VARCHAR(64)  NULL,
  `storage_gb`          INT          NULL,
  `ram_gb`              INT          NULL,
  `condition`           VARCHAR(32)  NULL,
  `warranty`            VARCHAR(64)  NULL,
  `is_original`         TINYINT      NULL,
  `region_version`      VARCHAR(32)  NULL,

  -- ویژگی‌های اختصاصی زیردسته (schema در ماژول هر زیردسته)
  `features_json`       JSON         NULL,

  -- قیمت
  `price_raw`           BIGINT       NULL,
  `currency_raw`        VARCHAR(16)  NOT NULL DEFAULT '',
  `price_toman`         BIGINT       NULL,
  `price_flag`          VARCHAR(16)  NOT NULL DEFAULT 'ok',   -- ok|symbolic|unit_suspect|negotiable|installment|outlier|invalid
  `price_reason`        VARCHAR(191) NULL,                    -- دلیلِ قابل‌ردیابیِ price_flag (مرحله ۷)
  `is_negotiable`       TINYINT      NOT NULL DEFAULT 0,
  `is_installment`      TINYINT      NOT NULL DEFAULT 0,

  -- زمان (سن = posted_at ← scraped_at ← unknown)
  `posted_at`           DATETIME     NULL,
  `scraped_at`          DATETIME     NULL,
  `first_seen`          DATETIME     NULL,
  `last_seen`           DATETIME     NULL,
  `age_source`          VARCHAR(16)  NOT NULL DEFAULT 'unknown', -- posted|scraped|unknown
  `price_history_json`  JSON         NULL,

  -- کنترل
  `include_in_stats`    TINYINT      NOT NULL DEFAULT 0,
  `excluded_reason`     VARCHAR(48)  NOT NULL DEFAULT '',
  `norm_version`        VARCHAR(16)  NOT NULL DEFAULT '',

  `created_at`          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_raw`   (`raw_id`),
  KEY `idx_scp`           (`subcategory`, `item_type`, `canonical_model_key`),
  KEY `idx_include`       (`include_in_stats`),
  KEY `idx_dedup`         (`dedup_key`),
  KEY `idx_crossdup`      (`cross_dup_key`),
  KEY `idx_src`           (`source`, `source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────── model_catalog ──────────────────────────────
CREATE TABLE IF NOT EXISTS `model_catalog` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category`            VARCHAR(32)  NOT NULL DEFAULT '',
  `subcategory`         VARCHAR(32)  NOT NULL DEFAULT '',
  `brand`               VARCHAR(64)  NOT NULL DEFAULT '',
  `model`               VARCHAR(96)  NOT NULL DEFAULT '',
  `variant`             VARCHAR(64)  NOT NULL DEFAULT '',
  `release_year`        SMALLINT     NULL,
  `official_storage`    JSON         NULL,                     -- [64,128,256,512]
  `status`              VARCHAR(16)  NOT NULL DEFAULT 'unverified', -- verified|unverified
  `canonical_model_key` VARCHAR(96)  NOT NULL DEFAULT '',
  `created_at`          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_key` (`canonical_model_key`),
  KEY `idx_lookup` (`subcategory`, `brand`, `model`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────── price_stats ───────────────────────────────
CREATE TABLE IF NOT EXISTS `price_stats` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category`            VARCHAR(32)  NOT NULL DEFAULT '',
  `subcategory`         VARCHAR(32)  NOT NULL DEFAULT '',
  `item_type`           VARCHAR(32)  NOT NULL DEFAULT '',
  `canonical_model_key` VARCHAR(96)  NOT NULL DEFAULT '',
  `variant_key`         VARCHAR(64)  NOT NULL DEFAULT '',       -- مثل storage=256
  `window_from`         DATETIME     NULL,
  `window_to`           DATETIME     NULL,
  `n`                   INT          NOT NULL DEFAULT 0,
  `n_eff`               DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `p25`                 BIGINT       NULL,
  `median`              BIGINT       NULL,
  `p75`                 BIGINT       NULL,
  `weighted_mean`       BIGINT       NULL,
  `computed_at`         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lookup` (`subcategory`, `item_type`, `canonical_model_key`, `variant_key`),
  KEY `idx_computed` (`computed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────── deal_prices ───────────────────────────────
-- ارزشمندترین جدول: قیمت واقعی معاملات سواپین (نه قیمت آگهی).
CREATE TABLE IF NOT EXISTS `deal_prices` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `listing_ref`         BIGINT UNSIGNED NULL,
  `category`            VARCHAR(32)  NOT NULL DEFAULT '',
  `subcategory`         VARCHAR(32)  NOT NULL DEFAULT '',
  `canonical_model_key` VARCHAR(96)  NOT NULL DEFAULT '',
  `final_price_toman`   BIGINT       NULL,
  `agreed_at`           DATETIME     NULL,
  `source`              VARCHAR(32)  NOT NULL DEFAULT 'swaapin',
  `notes`               TEXT         NULL,
  `created_at`          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_model` (`subcategory`, `canonical_model_key`, `agreed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────── calibration ───────────────────────────────
-- ضرایب تعدیل/تخفیف؛ قابل ویرایش از پنل مدیریت.
CREATE TABLE IF NOT EXISTS `calibration` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category`    VARCHAR(32)  NOT NULL DEFAULT '',
  `subcategory` VARCHAR(32)  NOT NULL DEFAULT '',
  `item_type`   VARCHAR(32)  NOT NULL DEFAULT '',
  `key_name`    VARCHAR(96)  NOT NULL DEFAULT '',
  `value`       DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
  `label`       VARCHAR(24)  NOT NULL DEFAULT 'initial_assumption', -- initial_assumption|fitted
  `updated_by`  BIGINT UNSIGNED NULL,
  `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cal` (`category`, `subcategory`, `item_type`, `key_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────── گسترش ai_estimate_log ──────────────────────────
-- فقط ADD ستون جدید؛ هیچ ستون قبلی حذف/تغییر نمی‌شود.
ALTER TABLE `ai_estimate_log`
  ADD COLUMN IF NOT EXISTS `tier`        VARCHAR(16) NOT NULL DEFAULT '' AFTER `market_stats`,
  ADD COLUMN IF NOT EXISTS `n_eff`       DECIMAL(8,2) NULL             AFTER `tier`,
  ADD COLUMN IF NOT EXISTS `data_source` VARCHAR(32) NOT NULL DEFAULT '' AFTER `n_eff`,
  ADD COLUMN IF NOT EXISTS `final_price` BIGINT      NULL             AFTER `data_source`,
  ADD COLUMN IF NOT EXISTS `feedback`    VARCHAR(32) NOT NULL DEFAULT '' AFTER `final_price`;
