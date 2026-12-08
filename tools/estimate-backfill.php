<?php
/**
 * سواپین — ابزار Backfill امن لایه‌ی norm (مرحله ۷).
 *
 * هدف:
 *   انتقال داده از لایه‌ی خام (market_comps) به لایه‌ی نرمال‌شده (listings_norm)
 *   بر پایه‌ی نسخه‌ی نرمال‌سازی norm-0.3.
 *
 * زنجیره:
 *   market_comps (raw) → estimate_module_process('mobile', $raw) → UPSERT در listings_norm
 *   با کلید یکتا raw_id (= market_comps.id). نگاشت source_id = market_comps.ad_id.
 *
 * قواعد ایمنی (اجباری):
 *   - پیش‌فرض «Dry-run» است؛ هیچ نوشتنی انجام نمی‌شود.
 *   - اجرای واقعی فقط با فلگ صریح `--execute`.
 *   - در نبود Backup معتبر (--backup یا ESTIMATE_BACKFILL_BACKUP) اجرای واقعی مسدود می‌شود.
 *   - روی محیط production بدون فلگ صریح `--i-confirm-production` مسدود می‌شود.
 *   - هر Batch در یک Transaction مستقل اجرا می‌شود؛ در خطا همان Batch Rollback می‌شود.
 *   - checkpoint (Resume) فقط بعد از Commit موفق به‌روزرسانی می‌شود.
 *   - قبل از UPSERT، وجود جدول/ستون‌ها و نسخه‌ی norm-0.3 بررسی می‌شود.
 *   - جدول market_comps فقط خوانده می‌شود (هیچ INSERT/UPDATE/DELETE روی آن انجام نمی‌شود).
 *
 * قابلیت‌ها:
 *   - UPSERT با `INSERT ... ON DUPLICATE KEY UPDATE` (idempotent؛ اجرای مجدد = بدون Duplicate).
 *   - Batch قابل تنظیم (پیش‌فرض ۵۰۰)، پردازش بر اساس id با ORDER BY id.
 *   - Resume با checkpoint (--state / --from-id / --reset-state).
 *   - ثبت کامل: norm_version، unknown_reason، price_flag+price_reason، include_in_stats،
 *     DQS + data_quality_signals، dedup_key، cross_dup_key.
 *   - لاگ خطا و ردیف‌های ناموفق.
 *   - `--self-test`: اجرای ۱۵ تست خودکار روی جدول آزمایشی (*_test) — بدون دست‌زدن به listings_norm واقعی.
 *
 * اجرا (روی سرور):
 *   # ۱) Dry-run (پیش‌فرض، بدون نوشتن):
 *   php tools/estimate-backfill.php
 *
 *   # ۲) تست‌های خودکار روی جدول آزمایشی:
 *   php tools/estimate-backfill.php --self-test
 *
 *   # ۳) اجرای واقعی (فقط بعد از تأیید صریح؛ نیازمند Backup):
 *   php tools/estimate-backfill.php --execute --backup=/root/backups/swaapin_market.sql.gz
 *
 * گزینه‌ها:
 *   --execute               اجرای واقعی (نوشتن). پیش‌فرض: خیر.
 *   --batch=N               اندازه‌ی هر Batch (پیش‌فرض ۵۰۰).
 *   --limit=N               حداکثر تعداد ردیف در این اجرا (برای تست/قطعه‌قطعه).
 *   --from-id=N             شروع از بعد از این id (Resume دستی).
 *   --reset-state           نادیده‌گرفتن checkpoint و شروع از ابتدا.
 *   --state=PATH            مسیر فایل checkpoint.
 *   --source=divar          فیلتر منبع (اختیاری).
 *   --group=mobile-phones   گروه دسته (پیش‌فرض mobile-phones).
 *   --subcategory=mobile    زیردسته (پیش‌فرض mobile).
 *   --table=listings_norm   جدول هدف.
 *   --db-name=NAME          نام دیتابیس (بازنویسی MARKET_DB_NAME).
 *   --backup=PATH           مسیر Backup معتبر (اجباری در --execute)؛ یا ENV ESTIMATE_BACKFILL_BACKUP.
 *   --i-confirm-production  تأیید صریح اجرا روی production.
 *   --self-test             اجرای تست‌های خودکار روی جدول آزمایشی.
 *   --test-table=NAME       جدول آزمایشی (پیش‌فرض listings_norm_test؛ باید به *_test ختم شود).
 *   --samples=N             تعداد نمونه در self-test (پیش‌فرض ۲۵).
 *   --json=PATH             نوشتن گزارش JSON (اختیاری).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این ابزار فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/estimate/core/module.php';

// ─────────────────────────── پارس آرگومان‌ها ───────────────────────────────
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9_\-]+)=(.*)$/i', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z0-9_\-]+)$/i', $a, $m)) {
        $opts[$m[1]] = true;
    }
}
$has = static fn (string $k): bool => array_key_exists($k, $opts);

$execute          = $has('execute');
$selfTest         = $has('self-test');
$batchSize        = max(1, (int) ($opts['batch'] ?? 500));
$limit            = $has('limit') ? max(0, (int) $opts['limit']) : 0;
$fromId           = $has('from-id') ? max(0, (int) $opts['from-id']) : 0;
$resetState       = $has('reset-state');
$sourceFilter     = (string) ($opts['source'] ?? '');
$group            = (string) ($opts['group'] ?? 'mobile-phones');
$subcategory      = strtolower(trim((string) ($opts['subcategory'] ?? 'mobile')));
$table            = (string) ($opts['table'] ?? 'listings_norm');
$testTable        = (string) ($opts['test-table'] ?? 'listings_norm_test');
$dbNameOverride   = (string) ($opts['db-name'] ?? '');
$sampleLimit      = max(1, (int) ($opts['samples'] ?? 25));
$statePath        = (string) ($opts['state'] ?? (__DIR__ . '/../storage/private/estimate-backfill.state.json'));
$jsonPath         = (string) ($opts['json'] ?? '');
$backupPath       = (string) ($opts['backup'] ?? (getenv('ESTIMATE_BACKFILL_BACKUP') ?: ''));
$confirmProduction = $has('i-confirm-production');

$line = str_repeat('=', 78);
$dash = str_repeat('-', 78);

// ── اعتبارسنجی نامها: whitelist داخلی + الگوی امن (جلوگیری از تزریق SQL) ──
if (!function_exists('eb_valid_identifier')) {
    /** آیا نام، یک شناسه‌ی امن (فقط [A-Za-z0-9_]) است؟ */
    function eb_valid_identifier(string $n): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_]{1,64}$/', $n);
    }
}
if (!function_exists('eb_allowed_tables')) {
    /** whitelist جداول مجاز این ابزار (لایه‌ی norm + آینه‌ی آزمایشی). */
    function eb_allowed_tables(): array
    {
        return ['listings_norm', 'listings_norm_test'];
    }
}

$allowedTables = eb_allowed_tables();
if (!eb_valid_identifier($table) || !in_array($table, $allowedTables, true) || preg_match('/_test$/', $table) === 1) {
    fwrite(STDERR, "نام جدول هدف مجاز نیست (whitelist): {$table}" . PHP_EOL);
    exit(2);
}
if (!eb_valid_identifier($testTable) || !in_array($testTable, $allowedTables, true) || preg_match('/_test$/', $testTable) !== 1) {
    fwrite(STDERR, "نام جدول آزمایشی مجاز نیست (whitelist، باید *_test باشد): {$testTable}" . PHP_EOL);
    exit(2);
}
if ($dbNameOverride !== '' && !eb_valid_identifier($dbNameOverride)) {
    fwrite(STDERR, "نام دیتابیس نامعتبر: {$dbNameOverride}" . PHP_EOL);
    exit(2);
}

// ─────────────────────────── توابع کمکی ────────────────────────────────────
if (!function_exists('eb_columns')) {
    /** فهرست مرتب ستون‌های نوشتنی listings_norm (تنها منبع حقیقت نگاشت). */
    function eb_columns(): array
    {
        return [
            'raw_id', 'source', 'source_id', 'url_hash', 'title_norm', 'dedup_key', 'cross_dup_key',
            'category', 'subcategory', 'item_type', 'accessory_kind', 'compatible_with', 'canonical_model_key',
            'classify_source', 'classify_confidence', 'unknown_reason', 'data_quality_score', 'data_quality_signals',
            'brand', 'model', 'variant', 'storage_gb', 'ram_gb', 'condition', 'warranty', 'is_original', 'region_version',
            'features_json', 'price_raw', 'currency_raw', 'price_toman', 'price_flag', 'price_reason',
            'is_negotiable', 'is_installment', 'posted_at', 'scraped_at', 'first_seen', 'last_seen', 'age_source',
            'price_history_json', 'include_in_stats', 'excluded_reason', 'norm_version',
        ];
    }
}

if (!function_exists('eb_lim')) {
    /** برش رشته بر پایه‌ی طول مجاز ستون. */
    function eb_lim(mixed $v, int $n): string
    {
        return mb_substr((string) $v, 0, $n);
    }
}

if (!function_exists('eb_json')) {
    /** آرایه → JSON (یا null اگر خالی). */
    function eb_json(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_array($v)) {
            if ($v === []) {
                return null;
            }
            $enc = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $enc === false ? null : $enc;
        }
        return (string) $v;
    }
}

if (!function_exists('eb_dt')) {
    /** تبدیل مقدار زمان به DATETIME؛ عبور مستقیم اگر از قبل قالب DATETIME دارد. */
    function eb_dt(mixed $v): ?string
    {
        if ($v === null || $v === '' || $v === false) {
            return null;
        }
        $s = trim((string) $v);
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $s) === 1) {
            return substr(str_replace('T', ' ', $s), 0, 19);
        }
        $ts = strtotime($s);
        return $ts === false ? null : gmdate('Y-m-d H:i:s', $ts);
    }
}

if (!function_exists('eb_map_row')) {
    /**
     * نگاشت خروجی پایپ‌لاین (خروجی estimate_module_process) → ستون‌های listings_norm.
     *
     * @param array<string,mixed> $out
     * @return array<string,mixed>
     */
    function eb_map_row(array $out, string $category, string $subcategory): array
    {
        $optStr = static function (mixed $v, int $max): ?string {
            return ($v === null || $v === '') ? null : eb_lim($v, $max);
        };
        $optInt = static function (mixed $v): ?int {
            return is_numeric($v) ? (int) $v : null;
        };

        return [
            'raw_id'               => (int) $out['raw_id'],
            'source'               => eb_lim($out['source'] ?? '', 32),
            'source_id'            => eb_lim($out['source_id'] ?? '', 64),
            'url_hash'             => eb_lim($out['url_hash'] ?? '', 40),
            'title_norm'           => eb_lim($out['title_norm'] ?? '', 512),
            'dedup_key'            => eb_lim($out['dedup_key'] ?? '', 40),
            'cross_dup_key'        => eb_lim($out['cross_dup_key'] ?? '', 40),
            'category'             => eb_lim($category, 32),
            'subcategory'          => eb_lim($subcategory, 32),
            'item_type'            => eb_lim($out['item_type'] ?? 'unknown', 32),
            'accessory_kind'       => eb_lim($out['accessory_kind'] ?? '', 32),
            'compatible_with'      => eb_lim($out['compatible_with'] ?? '', 96),
            'canonical_model_key'  => eb_lim($out['canonical_model_key'] ?? '', 96),
            'classify_source'      => eb_lim($out['classify_source'] ?? '', 16),
            'classify_confidence'  => round((float) ($out['classify_confidence'] ?? 0), 3),
            'unknown_reason'       => eb_lim($out['unknown_reason'] ?? '', 48),
            'data_quality_score'   => round((float) ($out['data_quality_score'] ?? 0), 3),
            'data_quality_signals' => eb_json($out['data_quality_signals'] ?? null),
            'brand'                => $optStr($out['brand'] ?? null, 64),
            'model'                => $optStr($out['model'] ?? null, 96),
            'variant'              => $optStr($out['variant'] ?? null, 64),
            'storage_gb'           => $optInt($out['storage_gb'] ?? null),
            'ram_gb'               => $optInt($out['ram_gb'] ?? null),
            'condition'            => $optStr($out['condition'] ?? null, 32),
            'warranty'             => $optStr($out['warranty'] ?? null, 64),
            'is_original'          => ($out['is_original'] ?? null) === null ? null : (int) $out['is_original'],
            'region_version'       => $optStr($out['region_version'] ?? null, 32),
            'features_json'        => eb_json($out['features_json'] ?? null),
            'price_raw'            => $optInt($out['price_raw'] ?? null),
            'currency_raw'         => eb_lim($out['currency_raw'] ?? '', 16),
            'price_toman'          => $optInt($out['price_toman'] ?? null),
            'price_flag'           => eb_lim($out['price_flag'] ?? 'invalid', 16),
            'price_reason'         => $optStr($out['price_reason'] ?? null, 191),
            'is_negotiable'        => (int) ($out['is_negotiable'] ?? 0),
            'is_installment'       => (int) ($out['is_installment'] ?? 0),
            'posted_at'            => eb_dt($out['posted_at'] ?? null),
            'scraped_at'           => eb_dt($out['scraped_at'] ?? null),
            'first_seen'           => eb_dt($out['first_seen'] ?? null),
            'last_seen'            => null,
            'age_source'           => eb_lim($out['age_source'] ?? 'unknown', 16),
            'price_history_json'   => null,
            'include_in_stats'     => (int) ($out['include_in_stats'] ?? 0),
            'excluded_reason'      => eb_lim($out['excluded_reason'] ?? '', 48),
            'norm_version'         => eb_lim($out['norm_version'] ?? '', 16),
        ];
    }
}

if (!function_exists('eb_upsert_batch')) {
    /**
     * UPSERT یک Batch در یک Transaction مستقل.
     * در خطا، همان Batch Rollback می‌شود و استثنا دوباره پرتاب می‌گردد.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{inserted:int,updated:int,unchanged:int}
     */
    function eb_upsert_batch(PDO $pdo, string $table, array $rows): array
    {
        $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        if ($rows === []) {
            return $stats;
        }
        $cols = array_keys($rows[0]);
        $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')'
            . ' ON DUPLICATE KEY UPDATE '
            . implode(',', array_map(static fn (string $c): string => "`$c`=VALUES(`$c`)", array_values(array_diff($cols, ['raw_id']))));

        $pdo->beginTransaction();
        try {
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
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $stats;
    }
}

if (!function_exists('eb_fetch_raw_rows')) {
    /**
     * خواندن (فقط SELECT) ردیف‌های خام موبایل از market_comps به شکل ورودی پایپ‌لاین.
     *
     * @return list<array<string,mixed>>
     */
    function eb_fetch_raw_rows(PDO $pdo, string $group, string $source, int $afterId, int $limit): array
    {
        $sql = 'SELECT id, source, ad_id, url, title, description, price, currency, city, '
            . 'attributes, posted_at, scraped_at, first_seen_at'
            . ' FROM `market_comps`'
            . ' WHERE (category_slug = :g1 OR category_group = :g2)';
        $params = [':g1' => $group, ':g2' => $group];
        if ($source !== '') {
            $sql .= ' AND source = :src';
            $params[':src'] = $source;
        }
        $sql .= ' AND id > ' . (int) $afterId
            . ' ORDER BY id ASC LIMIT ' . (int) $limit;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $attrs = [];
            if (!empty($r['attributes'])) {
                $decoded = json_decode((string) $r['attributes'], true);
                if (is_array($decoded)) {
                    $attrs = $decoded;
                }
            }
            $out[] = [
                'raw_id'        => (int) $r['id'],
                'ad_id'         => (string) $r['ad_id'],
                'source'        => (string) $r['source'],
                'title'         => (string) $r['title'],
                'description'   => (string) ($r['description'] ?? ''),
                'price'         => $r['price'] !== null ? (int) $r['price'] : null,
                'city'          => (string) ($r['city'] ?? ''),
                'url'           => (string) ($r['url'] ?? ''),
                'posted_at'     => $r['posted_at'] ?? null,
                'scraped_at'    => $r['scraped_at'] ?? null,
                'first_seen_at' => $r['first_seen_at'] ?? null,
                'attrs'         => $attrs,
            ];
        }
        return $out;
    }
}

if (!function_exists('eb_table_columns')) {
    /** @return list<string> */
    function eb_table_columns(PDO $pdo, string $table): array
    {
        $cols = [];
        foreach ($pdo->query('SHOW COLUMNS FROM `' . $table . '`') as $r) {
            $cols[] = (string) $r['Field'];
        }
        return $cols;
    }
}

if (!function_exists('eb_table_exists')) {
    /**
     * آیا جدول در دیتابیس فعلی وجود دارد؟
     *
     * نکته‌ی سازگاری (باگ MariaDB): `SHOW TABLES LIKE ?` در حالت
     * EMULATE_PREPARES=false روی MariaDB با خطای SQLSTATE[42000] (near '?')
     * شکست می‌خورد؛ چون سرور برای دستور SHOW پارامتر جا نمی‌دهد. پس از
     * `information_schema.TABLES` با یک SELECT پارامتری استفاده می‌کنیم.
     * نام جدول فقط اگر با whitelist/الگوی امن بخواند پذیرفته می‌شود.
     */
    function eb_table_exists(PDO $pdo, string $table): bool
    {
        if (!eb_valid_identifier($table)) {
            return false;
        }
        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1'
        );
        $stmt->execute([':t' => $table]);
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('eb_detect_env')) {
    /**
     * تشخیص محیط بر پایه‌ی تنظیمات صریح (قرارداد SWAPIN_ENV) با fallback مسیر پروژه.
     *   production → production | testing → staging | development → development
     * در نبود هیچ منبع معتبری 'unknown' برمی‌گرداند (اجرای واقعی باید مسدود شود).
     */
    function eb_detect_env(string $rawEnv, string $basePath): string
    {
        $v = strtolower(trim($rawEnv));
        $map = [
            'production'  => 'production',
            'prod'        => 'production',
            'live'        => 'production',
            'testing'     => 'staging',
            'staging'     => 'staging',
            'stage'       => 'staging',
            'stg'         => 'staging',
            'development' => 'development',
            'dev'         => 'development',
            'local'       => 'development',
        ];
        if (isset($map[$v])) {
            return $map[$v];
        }
        // fallback: مسیر پروژه (مثل /var/www/swapin-staging).
        $p = str_replace('\\', '/', $basePath);
        if (preg_match('#(^|[/_-])staging([/_-]|$)#i', $p) === 1) {
            return 'staging';
        }
        if (preg_match('#(^|[/_-])(local|dev)([/_-]|$)#i', $p) === 1) {
            return 'development';
        }
        return 'unknown';
    }
}

if (!function_exists('eb_env_backfill_blocked')) {
    /**
     * منطق واحد مسدودسازی محیطی برای اجرای واقعی (pure — قابل تست).
     * @return string|null دلیل مسدودی یا null اگر مجاز باشد.
     */
    function eb_env_backfill_blocked(string $env, bool $execute, bool $confirmProduction): ?string
    {
        if (!$execute) {
            return null; // Dry-run همیشه مجاز است.
        }
        if ($env === '' || $env === 'unknown') {
            return 'محیط قابل تشخیص نیست (SWAPIN_ENV تعیین نشده و مسیر پروژه مبهم است). اجرای واقعی مسدود است.';
        }
        if ($env === 'production' && !$confirmProduction) {
            return 'محیط production است. اجرای واقعی بدون --i-confirm-production مسدود است.';
        }
        return null;
    }
}

if (!function_exists('eb_validate_backup')) {
    /**
     * اعتبارسنجی «پیش‌پروازِ» فایل Backup (بدون Restore):
     *   ۱) فایل وجود دارد و غیرخالی است.
     *   ۲) اگر gzip است: magic bytes (1f 8b) و خواندن‌پذیری استریم بررسی می‌شود.
     *   ۳) نمونه‌ی محتوا شبیه mysqldump است (CREATE TABLE / INSERT INTO / MySQL dump).
     *   ۴) متعلق به دیتابیس مورد انتظار است (نام DB در محتوا دیده می‌شود).
     *   ۵) جدول market_comps در محتوا حضور دارد.
     *
     * محدودیت آگاهانه: این یک بررسی هدر/محتوایی است، «تست بازیابی کامل» نیست
     * (Restore انجام نمی‌دهیم — خارج از محدوده‌ی ایمنی این مرحله).
     *
     * @return array{ok:bool,kind:string,reason:string,db:string,has_table:bool}
     */
    function eb_validate_backup(string $path, string $expectedDb, int $scanBytes = 4194304): array
    {
        $res = ['ok' => false, 'kind' => '', 'reason' => '', 'db' => $expectedDb, 'has_table' => false];
        if ($path === '') {
            $res['reason'] = 'مسیر Backup تعیین نشده است.';
            return $res;
        }
        if (!is_file($path)) {
            $res['reason'] = "فایل وجود ندارد: {$path}";
            return $res;
        }
        if ((int) @filesize($path) <= 0) {
            $res['reason'] = "فایل خالی است: {$path}";
            return $res;
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            $res['reason'] = "فایل قابل‌خواندن نیست: {$path}";
            return $res;
        }
        $magic = (string) fread($fh, 2);
        fclose($fh);
        $isGz = ($magic === "\x1f\x8b");

        // خواندن نمونه‌ی محتوا (بدون نوشتن / بدون Restore).
        $sample = '';
        if ($isGz) {
            $res['kind'] = 'gzip';
            if (!function_exists('gzopen')) {
                $res['reason'] = 'افزونه‌ی zlib برای بررسی فایل gzip در دسترس نیست.';
                return $res;
            }
            $gz = @gzopen($path, 'rb');
            if ($gz === false) {
                $res['reason'] = 'فایل gzip باز نشد (احتمالاً خراب است).';
                return $res;
            }
            $sample = (string) @gzread($gz, $scanBytes);
            @gzclose($gz);
            if ($sample === '') {
                $res['reason'] = 'محتوای gzip خالی یا آسیب‌دیده است (gzread ناموفق).';
                return $res;
            }
        } else {
            $res['kind'] = 'plain-sql';
            $sample = (string) @file_get_contents($path, false, null, 0, $scanBytes);
            if ($sample === '') {
                $res['reason'] = 'محتوای فایل خوانده نشد.';
                return $res;
            }
        }

        // نشانه‌های خروجی mysqldump.
        $hasDump = str_contains($sample, 'MySQL dump')
            || str_contains($sample, 'CREATE TABLE')
            || str_contains($sample, 'INSERT INTO');
        if (!$hasDump) {
            $res['reason'] = 'محتوای فایل شبیه خروجی mysqldump نیست.';
            return $res;
        }

        // تعلق به دیتابیس مورد انتظار.
        $db = $expectedDb !== '' ? $expectedDb : 'swaapin_market';
        $dbHit = str_contains($sample, '`' . $db . '`') || str_contains($sample, $db);
        if (!$dbHit) {
            $res['reason'] = "فایل متعلق به دیتابیس «{$db}» نیست (نام دیتابیس در محتوا یافت نشد).";
            return $res;
        }

        // حضور جدول بازار.
        $res['has_table'] = str_contains($sample, 'market_comps');
        if (!$res['has_table']) {
            $res['reason'] = 'جدول «market_comps» در فایل یافت نشد (بکاپ نامرتبط؟).';
            return $res;
        }

        $res['ok'] = true;
        $res['reason'] = 'معتبر (هدر/محتوا بررسی شد؛ Restore کامل انجام نشد).';
        return $res;
    }
}

if (!function_exists('eb_state_load')) {
    /** @return array<string,mixed> */
    function eb_state_load(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $j = json_decode((string) file_get_contents($path), true);
        return is_array($j) ? $j : [];
    }
}

if (!function_exists('eb_state_save')) {
    function eb_state_save(string $path, array $state): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @rename($tmp, $path);
    }
}

if (!function_exists('eb_test_ddl')) {
    /** DDL جدول آزمایشی (آینه‌ی listings_norm). */
    function eb_test_ddl(string $table): string
    {
        return 'CREATE TABLE `' . $table . '` ('
            . '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
            . "`raw_id` BIGINT UNSIGNED NOT NULL,"
            . "`source` VARCHAR(32) NOT NULL DEFAULT '',"
            . "`source_id` VARCHAR(64) NOT NULL DEFAULT '',"
            . "`url_hash` CHAR(40) NOT NULL DEFAULT '',"
            . "`title_norm` VARCHAR(512) NOT NULL DEFAULT '',"
            . "`dedup_key` CHAR(40) NOT NULL DEFAULT '',"
            . "`cross_dup_key` CHAR(40) NOT NULL DEFAULT '',"
            . "`category` VARCHAR(32) NOT NULL DEFAULT '',"
            . "`subcategory` VARCHAR(32) NOT NULL DEFAULT '',"
            . "`item_type` VARCHAR(32) NOT NULL DEFAULT 'unknown',"
            . "`accessory_kind` VARCHAR(32) NOT NULL DEFAULT '',"
            . "`compatible_with` VARCHAR(96) NOT NULL DEFAULT '',"
            . "`canonical_model_key` VARCHAR(96) NOT NULL DEFAULT '',"
            . "`classify_source` VARCHAR(16) NOT NULL DEFAULT '',"
            . '`classify_confidence` DECIMAL(4,3) NOT NULL DEFAULT 0.000,'
            . "`unknown_reason` VARCHAR(48) NOT NULL DEFAULT '',"
            . '`data_quality_score` DECIMAL(4,3) NOT NULL DEFAULT 0.000,'
            . '`data_quality_signals` JSON NULL,'
            . '`brand` VARCHAR(64) NULL,'
            . '`model` VARCHAR(96) NULL,'
            . '`variant` VARCHAR(64) NULL,'
            . '`storage_gb` INT NULL,'
            . '`ram_gb` INT NULL,'
            . '`condition` VARCHAR(32) NULL,'
            . '`warranty` VARCHAR(64) NULL,'
            . '`is_original` TINYINT NULL,'
            . '`region_version` VARCHAR(32) NULL,'
            . '`features_json` JSON NULL,'
            . '`price_raw` BIGINT NULL,'
            . "`currency_raw` VARCHAR(16) NOT NULL DEFAULT '',"
            . '`price_toman` BIGINT NULL,'
            . "`price_flag` VARCHAR(16) NOT NULL DEFAULT 'ok',"
            . '`price_reason` VARCHAR(191) NULL,'
            . '`is_negotiable` TINYINT NOT NULL DEFAULT 0,'
            . '`is_installment` TINYINT NOT NULL DEFAULT 0,'
            . '`posted_at` DATETIME NULL,'
            . '`scraped_at` DATETIME NULL,'
            . '`first_seen` DATETIME NULL,'
            . '`last_seen` DATETIME NULL,'
            . "`age_source` VARCHAR(16) NOT NULL DEFAULT 'unknown',"
            . '`price_history_json` JSON NULL,'
            . '`include_in_stats` TINYINT NOT NULL DEFAULT 0,'
            . "`excluded_reason` VARCHAR(48) NOT NULL DEFAULT '',"
            . "`norm_version` VARCHAR(16) NOT NULL DEFAULT '',"
            . '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,'
            . '`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,'
            . 'PRIMARY KEY (`id`),'
            . 'UNIQUE KEY `uniq_raw` (`raw_id`),'
            . 'KEY `idx_scp` (`subcategory`,`item_type`,`canonical_model_key`),'
            . 'KEY `idx_include` (`include_in_stats`),'
            . 'KEY `idx_dedup` (`dedup_key`),'
            . 'KEY `idx_crossdup` (`cross_dup_key`),'
            . 'KEY `idx_src` (`source`,`source_id`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }
}

// ─────────────────────────── اتصال به دیتابیس بازار ──────────────────────────
require_once __DIR__ . '/../includes/load_env.php';
load_env(__DIR__ . '/../.env');
require_once __DIR__ . '/../includes/market/db.php';

if ($dbNameOverride !== '') {
    putenv('MARKET_DB_NAME=' . $dbNameOverride);
}

$normVersion = (string) swaapin_estimate_cfg('core.norm_version', '');
$category    = (string) (swaapin_estimate_category_of($subcategory) ?? 'digital');

try {
    $pdo = market_db_pdo();
} catch (Throwable $e) {
    fwrite(STDERR, 'خطا: اتصال به دیتابیس بازار ناموفق بود — ' . $e->getMessage() . PHP_EOL);
    exit(3);
}

$dbHost = market_db_host();
$dbName = market_db_name();

// تشخیص محیط بر پایه‌ی تنظیمات صریح (قرارداد SWAPIN_ENV) — نه نام دیتابیس.
// اگر منبع معتبری نباشد → 'unknown' و اجرای واقعی مسدود می‌شود.
$rawEnv = (string) (getenv('SWAPIN_ENV') ?: '');
$env = eb_detect_env($rawEnv, dirname(__DIR__));
$envSource = $rawEnv !== '' ? "SWAPIN_ENV={$rawEnv}" : 'مسیر پروژه (SWAPIN_ENV تعیین نشده)';

// ─────────────────────────── حالت self-test ─────────────────────────────────
if ($selfTest) {
    exit(eb_run_self_test($pdo, $testTable, $sampleLimit, $group, $sourceFilter, $subcategory, $category, $normVersion, $line, $dash));
}

// ─────────────────────────── اجرای اصلی (Dry-run/Execute) ───────────────────
echo $line . PHP_EOL;
echo 'سواپین — ابزار Backfill لایه‌ی norm (مرحله ۷)' . PHP_EOL;
echo $line . PHP_EOL;
printf("دیتابیس          : %s@%s%s", $dbName, $dbHost, PHP_EOL);
printf("محیط اجرا        : %s (منبع: %s)%s", $env, $envSource, PHP_EOL);
printf("جدول هدف         : %s%s", $table, PHP_EOL);
printf("زیردسته/دسته     : %s / %s%s", $subcategory, $category, PHP_EOL);
printf("نسخه‌ی نرمال‌سازی : %s%s", $normVersion !== '' ? $normVersion : '(خالی!)', PHP_EOL);
printf("حالت اجرا        : %s%s", $execute ? 'اجرای واقعی (--execute)' : 'Dry-run (پیش‌فرض — بدون نوشتن)', PHP_EOL);
printf("اندازه‌ی Batch    : %d%s", $batchSize, PHP_EOL);
if ($limit > 0) {
    printf("سقف این اجرا     : %d ردیف%s", $limit, PHP_EOL);
}
if ($sourceFilter !== '') {
    printf("فیلتر منبع       : %s%s", $sourceFilter, PHP_EOL);
}
echo $dash . PHP_EOL;

$blocked = null;

// بررسی نسخه‌ی نرمال‌سازی قبل از هر UPSERT.
if ($execute && $normVersion !== 'norm-0.3') {
    $blocked = "نسخه‌ی نرمال‌سازی config («{$normVersion}») با نسخه‌ی هدف «norm-0.3» نمی‌خواند.";
}

// بررسی وجود جدول + سازگاری Schema (فقط در اجرای واقعی).
$existingCols = [];
if ($blocked === null && $execute) {
    if (!eb_table_exists($pdo, $table)) {
        $blocked = "جدول هدف «{$table}» وجود ندارد. ابتدا Migration را (با تأیید صریح) اعمال کنید.";
    } else {
        $existingCols = eb_table_columns($pdo, $table);
        $missing = array_values(array_diff(eb_columns(), $existingCols));
        if ($missing !== []) {
            $blocked = 'ستون‌های غایب در جدول هدف: ' . implode(', ', $missing)
                . ' — احتمالاً Migration یا ستون price_reason اعمال نشده است.';
        }
    }
}

// گاردِ Backup (فقط در اجرای واقعی): صرفِ وجود فایل کافی نیست؛ محتوا باید
// واقعاً متعلق به دیتابیس هدف (swaapin_market) باشد.
if ($blocked === null && $execute) {
    if ($backupPath === '') {
        $blocked = 'اجرای واقعی بدون Backup مسدود است. با --backup=PATH یا ENV ESTIMATE_BACKFILL_BACKUP یک نسخه‌ی پشتیبان معتبر بدهید.';
    } else {
        $bv = eb_validate_backup($backupPath, $dbName);
        if (!$bv['ok']) {
            $blocked = 'Backup معتبر نیست: ' . $bv['reason'];
        }
    }
}

// گاردِ محیط (فقط در اجرای واقعی): محیط نامشخص یا production بدون تأیید → مسدود.
if ($blocked === null) {
    $envBlock = eb_env_backfill_blocked($env, $execute, $confirmProduction);
    if ($envBlock !== null) {
        $blocked = $envBlock;
    }
}

if ($blocked !== null) {
    echo '✗ مسدود شد: ' . $blocked . PHP_EOL;
    echo $line . PHP_EOL;
    exit(1);
}

// ── بارگذاری checkpoint ──
$state = $resetState ? [] : eb_state_load($statePath);
$lastId = $fromId > 0 ? $fromId : (int) ($state['last_id'] ?? 0);
if ($resetState && $fromId === 0) {
    $lastId = 0;
}

printf("شروع از raw_id > %d%s", $lastId, PHP_EOL);
echo $dash . PHP_EOL;

$processed = 0;
$inserted = 0;
$updated = 0;
$unchanged = 0;
$failed = 0;
$errors = [];
$dist = ['item_type' => [], 'price_flag' => [], 'include_in_stats' => ['0' => 0, '1' => 0], 'unknown_reason' => []];
$preview = [];

$startedAt = microtime(true);
$processedThisRun = 0;

while (true) {
    $fetch = $batchSize;
    if ($limit > 0) {
        $remaining = $limit - $processedThisRun;
        if ($remaining <= 0) {
            break;
        }
        $fetch = min($batchSize, $remaining);
    }

    $rawRows = eb_fetch_raw_rows($pdo, $group, $sourceFilter, $lastId, $fetch);
    if ($rawRows === []) {
        break;
    }

    // ── نگاشت ردیف‌ها ──
    $mapped = [];
    foreach ($rawRows as $raw) {
        try {
            $out = estimate_module_process($subcategory, $raw);
            $mapped[] = eb_map_row($out, $category, $subcategory);

            // آمار گزارش.
            $it = (string) $out['item_type'];
            $pf = (string) $out['price_flag'];
            $ur = (string) ($out['unknown_reason'] ?? '');
            $dist['item_type'][$it] = ($dist['item_type'][$it] ?? 0) + 1;
            $dist['price_flag'][$pf] = ($dist['price_flag'][$pf] ?? 0) + 1;
            $dist['include_in_stats'][(string) (int) $out['include_in_stats']]++;
            if ($ur !== '') {
                $dist['unknown_reason'][$ur] = ($dist['unknown_reason'][$ur] ?? 0) + 1;
            }
            if (count($preview) < 5) {
                $preview[] = $out;
            }
        } catch (Throwable $e) {
            $failed++;
            $errors[] = ['raw_id' => (int) $raw['raw_id'], 'stage' => 'process', 'error' => $e->getMessage()];
        }
    }

    $batchLastId = (int) $rawRows[count($rawRows) - 1]['raw_id'];

    if ($execute && $mapped !== []) {
        try {
            $st = eb_upsert_batch($pdo, $table, $mapped);
            $inserted  += $st['inserted'];
            $updated   += $st['updated'];
            $unchanged += $st['unchanged'];
        } catch (Throwable $e) {
            // Rollback همان Batch انجام شد؛ checkpoint جلو نمی‌رود.
            $failed += count($mapped);
            $errors[] = [
                'raw_id_from' => (int) $mapped[0]['raw_id'],
                'raw_id_to'   => (int) $mapped[count($mapped) - 1]['raw_id'],
                'stage'       => 'upsert',
                'error'       => $e->getMessage(),
            ];
            echo '✗ خطای Batch (Rollback شد؛ متوقف گردید): ' . $e->getMessage() . PHP_EOL;
            break;
        }
    }

    $processed += count($rawRows);
    $processedThisRun += count($rawRows);
    $lastId = $batchLastId;

    // checkpoint فقط بعد از موفقیت این Batch.
    $state = [
        'table'        => $table,
        'subcategory'  => $subcategory,
        'norm_version' => $normVersion,
        'last_id'      => $lastId,
        'processed'    => ($state['processed'] ?? 0) + count($rawRows),
        'inserted'     => ($state['inserted'] ?? 0) + $inserted,
        'updated'      => ($state['updated'] ?? 0) + $updated,
        'errors'       => ($state['errors'] ?? 0) + $failed,
        'updated_at'   => date('c'),
    ];
    if ($execute) {
        eb_state_save($statePath, $state);
    }

    printf("  batch: raw_id تا %d | پردازش‌شده این اجرا=%d%s", $lastId, $processedThisRun, PHP_EOL);
}

$elapsed = microtime(true) - $startedAt;

// ── گزارش نهایی ──
echo $dash . PHP_EOL;
echo 'خلاصه:' . PHP_EOL;
printf("  ردیف پردازش‌شده        : %d%s", $processed, PHP_EOL);
if ($execute) {
    printf("  درج‌شده (inserted)     : %d%s", $inserted, PHP_EOL);
    printf("  به‌روزشده (updated)    : %d%s", $updated, PHP_EOL);
    printf("  بدون‌تغییر (unchanged) : %d%s", $unchanged, PHP_EOL);
    printf("  ناموفق                  : %d%s", $failed, PHP_EOL);
} else {
    printf("  (Dry-run: هیچ نوشتنی انجام نشد)%s", PHP_EOL);
}
printf("  آخرین raw_id (checkpoint): %d%s", $lastId, PHP_EOL);
printf("  زمان اجرا               : %.2f ثانیه%s", $elapsed, PHP_EOL);
echo $dash . PHP_EOL;

echo 'توزیع item_type:' . PHP_EOL;
arsort($dist['item_type']);
foreach ($dist['item_type'] as $k => $n) {
    printf("   %-20s %d\n", $k, $n);
}
echo 'توزیع price_flag:' . PHP_EOL;
arsort($dist['price_flag']);
foreach ($dist['price_flag'] as $k => $n) {
    printf("   %-20s %d\n", $k, $n);
}
printf("وارد آمار (include_in_stats=1): %d | خارج از آمار: %d\n", $dist['include_in_stats']['1'], $dist['include_in_stats']['0']);
if ($dist['unknown_reason'] !== []) {
    echo 'دلایل نامشخصی (unknown_reason):' . PHP_EOL;
    arsort($dist['unknown_reason']);
    foreach ($dist['unknown_reason'] as $k => $n) {
        printf("   %-20s %d\n", $k, $n);
    }
}
echo $dash . PHP_EOL;

echo 'نمونه‌ی ردیف‌های نرمال‌شده (اولین ۵):' . PHP_EOL;
foreach ($preview as $p) {
    printf("   • [%s] %s → type=%s | flag=%s | in_stats=%d | dq=%.2f | model=%s\n",
        (string) ($p['source'] ?? ''), mb_strimwidth((string) ($p['title'] ?? ''), 0, 40, '…'),
        (string) ($p['item_type'] ?? ''), (string) ($p['price_flag'] ?? ''),
        (int) ($p['include_in_stats'] ?? 0), (float) ($p['data_quality_score'] ?? 0),
        (string) ($p['canonical_model_key'] ?? ''));
}
echo $dash . PHP_EOL;

if ($errors !== []) {
    echo 'خطاها/ردیف‌های ناموفق (' . count($errors) . '):' . PHP_EOL;
    foreach (array_slice($errors, 0, 20) as $e) {
        $ref = $e['raw_id'] ?? ($e['raw_id_from'] . '..' . ($e['raw_id_to'] ?? ''));
        printf("   - raw_id=%s | %s | %s\n", (string) $ref, (string) $e['stage'], (string) $e['error']);
    }
    echo $dash . PHP_EOL;
}

if ($jsonPath !== '') {
    $report = [
        'meta' => [
            'generated_at' => date('c'), 'db' => $dbName, 'env' => $env, 'table' => $table,
            'subcategory' => $subcategory, 'norm_version' => $normVersion, 'execute' => $execute,
        ],
        'counts' => compact('processed', 'inserted', 'updated', 'unchanged', 'failed', 'lastId'),
        'distributions' => $dist,
        'errors' => $errors,
    ];
    $dir = dirname($jsonPath);
    if (is_dir($dir)) {
        file_put_contents($jsonPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo 'گزارش JSON: ' . realpath($jsonPath) . PHP_EOL;
    }
}

echo $line . PHP_EOL;
if (!$execute) {
    echo 'برای اجرای واقعی (فقط پس از تأیید صریح): --execute --backup=PATH' . PHP_EOL;
}
echo $line . PHP_EOL;

exit($failed > 0 ? 1 : 0);


// ═══════════════════════════════ Self-test ══════════════════════════════════
/**
 * اجرای ۱۵ تست خودکار روی یک جدول آزمایشی (*_test). هیچ نوشتنی روی listings_norm واقعی
 * یا market_comps انجام نمی‌شود.
 */
function eb_run_self_test(
    PDO $pdo,
    string $testTable,
    int $sampleLimit,
    string $group,
    string $sourceFilter,
    string $subcategory,
    string $category,
    string $normVersion,
    string $line,
    string $dash
): int {
    echo $line . PHP_EOL;
    echo 'سواپین — Self-test ابزار Backfill (مرحله ۷)' . PHP_EOL;
    echo $line . PHP_EOL;

    if (!preg_match('/_test$/', $testTable)) {
        fwrite(STDERR, "✗ نام جدول آزمایشی باید به «_test» ختم شود (فعلی: {$testTable})." . PHP_EOL);
        return 2;
    }

    try {
        // sql_mode سخت‌گیرانه برای تشخیص قطعی خطای Batch (Rollback).
        $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    } catch (Throwable $e) {
        // در صورت عدم دسترسی، ادامه می‌دهیم.
    }

    // چک‌سام market_comps قبل از تست (برای تست ۸).
    $checksumSql = 'SELECT COUNT(*) AS n, COALESCE(SUM(id),0) AS s, '
        . "COALESCE(SUM(CRC32(CONCAT_WS('|', id, source, ad_id, title, COALESCE(price,0)))),0) AS c "
        . 'FROM `market_comps`';
    $sumBefore = (string) json_encode($pdo->query($checksumSql)->fetch(PDO::FETCH_ASSOC));

    // نمونه‌ی ردیف‌های موبایل (فقط SELECT).
    $sample = eb_fetch_raw_rows($pdo, $group, $sourceFilter, 0, $sampleLimit);
    if (count($sample) < 3) {
        fwrite(STDERR, '✗ نمونه‌ی کافی در market_comps برای تست یافت نشد (' . count($sample) . ').' . PHP_EOL);
        return 2;
    }

    printf("دیتابیس                : %s@%s%s", market_db_name(), market_db_host(), PHP_EOL);
    printf("جدول آزمایشی           : %s%s", $testTable, PHP_EOL);
    printf("نسخه‌ی نرمال‌سازی        : %s%s", $normVersion, PHP_EOL);
    printf("تعداد نمونه            : %d%s", count($sample), PHP_EOL);
    echo "(هیچ نوشتنی روی listings_norm واقعی یا market_comps انجام نمی‌شود.)" . PHP_EOL;
    echo $dash . PHP_EOL;

    // ساخت جدول آزمایشی از صفر.
    $pdo->exec('DROP TABLE IF EXISTS `' . $testTable . '`');
    $pdo->exec(eb_test_ddl($testTable));

    $count = static function () use ($pdo, $testTable): int {
        return (int) $pdo->query('SELECT COUNT(*) FROM `' . $testTable . '`')->fetchColumn();
    };
    $mapSample = static function (array $sample) use ($subcategory, $category): array {
        $rows = [];
        foreach ($sample as $raw) {
            $out = estimate_module_process($subcategory, $raw);
            $rows[] = ['raw_id' => (int) $out['raw_id'], 'cols' => eb_map_row($out, $category, $subcategory), 'out' => $out];
        }
        return $rows;
    };

    $results = [];
    $record = static function (string $name, bool $ok, string $note = '') use (&$results): void {
        $results[] = ['name' => $name, 'ok' => $ok, 'note' => $note];
        printf("[%s] %s%s%s", $ok ? 'PASS' : 'FAIL', $name, $note !== '' ? "  — {$note}" : '', PHP_EOL);
    };

    $mappedRows = $mapSample($sample);
    $colsOnly = array_map(static fn (array $r): array => $r['cols'], $mappedRows);

    // ── تست ۱: درج رکوردهای جدید ──
    try {
        $st1 = eb_upsert_batch($pdo, $testTable, $colsOnly);
        $c = $count();
        $record('۱) درج رکورد جدید', $c === count($sample), "درج={$st1['inserted']} | rows={$c}");
    } catch (Throwable $e) {
        $record('۱) درج رکورد جدید', false, $e->getMessage());
    }

    // ── تست ۲: اجرای مجدد بدون Duplicate ──
    try {
        $before = $count();
        $st2 = eb_upsert_batch($pdo, $testTable, $colsOnly);
        $after = $count();
        $ok = ($after === $before) && ($st2['inserted'] === 0);
        $record('۲) اجرای مجدد بدون Duplicate', $ok, "before={$before} after={$after} inserted={$st2['inserted']}");
    } catch (Throwable $e) {
        $record('۲) اجرای مجدد بدون Duplicate', false, $e->getMessage());
    }

    // ── تست ۳: به‌روزرسانی رکورد موجود ──
    try {
        $targetRaw = (int) $colsOnly[0]['raw_id'];
        $pdo->exec('UPDATE `' . $testTable . "` SET `model`='__CORRUPT__', `norm_version`='old' WHERE `raw_id`=" . $targetRaw);
        eb_upsert_batch($pdo, $testTable, $colsOnly);
        $stmt = $pdo->prepare('SELECT model, norm_version FROM `' . $testTable . '` WHERE raw_id = :r');
        $stmt->execute([':r' => $targetRaw]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $ok = $row !== false && (string) $row['model'] !== '__CORRUPT__' && (string) $row['norm_version'] === $normVersion;
        $record('۳) به‌روزرسانی رکورد موجود (رفع خرابی)', $ok && $count() === count($sample), 'model=' . (string) ($row['model'] ?? ''));
    } catch (Throwable $e) {
        $record('۳) به‌روزرسانی رکورد موجود', false, $e->getMessage());
    }

    // ── تست ۴: توقف وسط Batch و Resume ──
    try {
        $pdo->exec('TRUNCATE TABLE `' . $testTable . '`');
        $part = max(1, (int) floor(count($sample) / 2));
        // نیمه‌ی اول (شبیه‌سازی توقف وسط کار).
        $first = array_slice($colsOnly, 0, $part);
        eb_upsert_batch($pdo, $testTable, $first);
        $cMid = $count();
        // نیمه‌ی دوم (Resume).
        $rest = array_slice($colsOnly, $part);
        eb_upsert_batch($pdo, $testTable, $rest);
        $cEnd = $count();
        $record('۴) توقف وسط Batch و Resume', $cMid === $part && $cEnd === count($sample), "mid={$cMid} end={$cEnd} total=" . count($sample));
    } catch (Throwable $e) {
        $record('۴) توقف وسط Batch و Resume', false, $e->getMessage());
    }

    // ── تست ۵: Rollback در خطا ──
    try {
        $pdo->exec('TRUNCATE TABLE `' . $testTable . '`');
        // یک ردیف سالم + یک ردیف معیوب (accessory_kind بیش از ۳۲ نویسه → خطای قطعی در حالت STRICT).
        $good = $colsOnly[0];
        $bad  = $colsOnly[0];
        $bad['raw_id'] = (int) $colsOnly[0]['raw_id'] + 900000; // raw_id یکتا
        $bad['accessory_kind'] = str_repeat('X', 40);           // نقض طول ستون → خطا
        $batch = [$good, $bad];
        $threw = false;
        try {
            eb_upsert_batch($pdo, $testTable, $batch);
        } catch (Throwable $e) {
            $threw = true;
        }
        $cAfterRollback = $count();
        $record('۵) Rollback در خطا', $threw && $cAfterRollback === 0, "threw=" . ($threw ? 'yes' : 'no') . " rows={$cAfterRollback}");
    } catch (Throwable $e) {
        $record('۵) Rollback در خطا', false, $e->getMessage());
    }

    // داده‌ی کامل را برای تست‌های ۶..۱۰ برمی‌گردانیم.
    $pdo->exec('TRUNCATE TABLE `' . $testTable . '`');
    eb_upsert_batch($pdo, $testTable, $colsOnly);

    // ── تست ۶: حفظ Unknown (با نمونه‌ی مصنوعی قطعی — نه vacuous) ──
    // یک ردیف واقعی که پایپ‌لاین آن را «unknown» طبقه‌بندی می‌کند می‌سازیم، در جدول
    // آزمایشی درج می‌کنیم و شرط‌های صریح (unknown>=1 و with_reason>=1) را می‌سنجیم.
    $unknownRawId = (int) $colsOnly[0]['raw_id'] + 800000; // raw_id یکتا برای نمونه‌ی مصنوعی
    try {
        $unknownRaw = [
            'raw_id'  => $unknownRawId,
            'ad_id'   => 'selftest-unknown-1',
            'source'  => 'divar',
            'title'   => 'کالای متفرقه فروشی', // هیچ برند/مدل/لوازم/قطعه‌ای ندارد → unknown
            'price'   => 5000000,
        ];
        $uOut  = estimate_module_process($subcategory, $unknownRaw);
        $uCols = eb_map_row($uOut, $category, $subcategory);

        $pdo->exec('DELETE FROM `' . $testTable . '` WHERE raw_id = ' . $unknownRawId);
        eb_upsert_batch($pdo, $testTable, [$uCols]);

        $dbUnknown  = (int) $pdo->query('SELECT COUNT(*) FROM `' . $testTable . "` WHERE item_type = 'unknown'")->fetchColumn();
        $withReason = (int) $pdo->query('SELECT COUNT(*) FROM `' . $testTable . "` WHERE item_type = 'unknown' AND unknown_reason <> ''")->fetchColumn();

        // شرط صریح: نمونه واقعاً unknown است، دلیل معتبر دارد، و در DB نیز حفظ شده است.
        $ok = ((string) $uOut['item_type'] === 'unknown')
            && ((string) $uOut['unknown_reason'] === 'item_type_unknown')
            && ($dbUnknown >= 1)
            && ($withReason >= 1);
        $record(
            '۶) حفظ Unknown',
            $ok,
            "synth=" . (string) $uOut['item_type'] . " dbUnknown={$dbUnknown} with_reason={$withReason}"
        );

        // بازگرداندن مجموعه به حالت قبل تا تست‌های ۷..۱۰ مختل نشوند.
        $pdo->exec('DELETE FROM `' . $testTable . '` WHERE raw_id = ' . $unknownRawId);
    } catch (Throwable $e) {
        // تلاش برای پاک‌سازی در صورت خطا.
        try {
            $pdo->exec('DELETE FROM `' . $testTable . '` WHERE raw_id = ' . $unknownRawId);
        } catch (Throwable $ignore) {
        }
        $record('۶) حفظ Unknown', false, $e->getMessage());
    }

    // ── تست ۷: خروج symbolic از آمار ──
    try {
        $symTotal = (int) $pdo->query('SELECT COUNT(*) FROM `' . $testTable . "` WHERE price_flag = 'symbolic'")->fetchColumn();
        $symInStats = (int) $pdo->query('SELECT COUNT(*) FROM `' . $testTable . "` WHERE price_flag = 'symbolic' AND include_in_stats = 1")->fetchColumn();
        $ok = ($symInStats === 0);
        $record('۷) خروج symbolic از آمار', $ok, "symbolic={$symTotal} in_stats={$symInStats}");
    } catch (Throwable $e) {
        $record('۷) خروج symbolic از آمار', false, $e->getMessage());
    }

    // ── تست ۸: عدم تغییر market_comps ──
    try {
        $sumAfter = (string) json_encode($pdo->query($checksumSql)->fetch(PDO::FETCH_ASSOC));
        $record('۸) عدم تغییر market_comps', $sumBefore === $sumAfter, $sumBefore === $sumAfter ? 'checksum برابر' : 'checksum تغییر کرد!');
    } catch (Throwable $e) {
        $record('۸) عدم تغییر market_comps', false, $e->getMessage());
    }

    // ── تست ۹: تطابق raw_id با market_comps.id ──
    try {
        $srcIds = array_map(static fn (array $r): int => (int) $r['raw_id'], $sample);
        sort($srcIds);
        $dbIds = array_map('intval', $pdo->query('SELECT raw_id FROM `' . $testTable . '` ORDER BY raw_id')->fetchAll(PDO::FETCH_COLUMN));
        sort($dbIds);
        $record('۹) تطابق raw_id با market_comps.id', $srcIds === $dbIds, count($dbIds) . ' ردیف');
    } catch (Throwable $e) {
        $record('۹) تطابق raw_id با market_comps.id', false, $e->getMessage());
    }

    // ── تست ۱۰: ثبت norm_version ──
    try {
        $total = $count();
        $okVer = (int) $pdo->query('SELECT COUNT(*) FROM `' . $testTable . '` WHERE norm_version = ' . $pdo->quote($normVersion))->fetchColumn();
        $record('۱۰) ثبت norm_version', $total > 0 && $okVer === $total, "norm_version={$normVersion} match={$okVer}/{$total}");
    } catch (Throwable $e) {
        $record('۱۰) ثبت norm_version', false, $e->getMessage());
    }

    // ── تست ۱۱: بررسی وجود و عدم وجود جدول ──
    try {
        $existsYes = eb_table_exists($pdo, $testTable);
        $absentName = 'listings_norm_absent_zzz';
        $existsNo = eb_table_exists($pdo, $absentName);
        $record(
            '۱۱) بررسی وجود/عدم وجود جدول',
            $existsYes === true && $existsNo === false,
            'exists=' . ($existsYes ? 'true' : 'false') . ' absent=' . ($existsNo ? 'true' : 'false')
        );
    } catch (Throwable $e) {
        $record('۱۱) بررسی وجود/عدم وجود جدول', false, $e->getMessage());
    }

    // ── تست ۱۲: اجرای صحیح روی MariaDB واقعی (round-trip) ──
    try {
        $pdo->exec('TRUNCATE TABLE `' . $testTable . '`');
        $one = [$colsOnly[0]];
        eb_upsert_batch($pdo, $testTable, $one);
        $rid = (int) $one[0]['raw_id'];
        $stmt = $pdo->prepare('SELECT raw_id, norm_version, source_id FROM `' . $testTable . '` WHERE raw_id = :r');
        $stmt->execute([':r' => $rid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $ok = $row !== false
            && (int) $row['raw_id'] === $rid
            && (string) $row['norm_version'] === $normVersion
            && (string) $row['source_id'] === (string) $one[0]['source_id'];
        $record('۱۲) اجرای صحیح روی MariaDB واقعی', $ok, 'round-trip raw_id=' . $rid);
    } catch (Throwable $e) {
        $record('۱۲) اجرای صحیح روی MariaDB واقعی', false, $e->getMessage());
    }

    // ── تست ۱۳: تشخیص staging و production ──
    try {
        $cases = [
            'explicit production'      => eb_detect_env('production', '/var/www/swapin') === 'production',
            'explicit testing→staging' => eb_detect_env('testing', '/var/www/swapin') === 'staging',
            'path staging'             => eb_detect_env('', '/var/www/swapin-staging') === 'staging',
            'prod path unknown'        => eb_detect_env('', '/var/www/swapin') === 'unknown',
        ];
        $ok = !in_array(false, $cases, true);
        $passed = array_keys(array_filter($cases, static fn ($v): bool => $v));
        $record('۱۳) تشخیص staging و production', $ok, implode(' | ', $passed));
    } catch (Throwable $e) {
        $record('۱۳) تشخیص staging و production', false, $e->getMessage());
    }

    // ── تست ۱۴: جلوگیری از اجرای واقعی در محیط نامشخص ──
    try {
        $ok = eb_env_backfill_blocked('unknown', true, true) !== null
            && eb_env_backfill_blocked('unknown', false, false) === null
            && eb_env_backfill_blocked('production', true, false) !== null
            && eb_env_backfill_blocked('production', true, true) === null
            && eb_env_backfill_blocked('staging', true, false) === null;
        $record('۱۴) مسدودسازی اجرای واقعی در محیط نامشخص', $ok);
    } catch (Throwable $e) {
        $record('۱۴) مسدودسازی اجرای واقعی در محیط نامشخص', false, $e->getMessage());
    }

    // ── تست ۱۵: اعتبارسنجی Backup (بدون Restore) ──
    // فایل‌های موقت در پوشه‌ی سیستمی (خارج از پروژه) ساخته و در پایان حذف می‌شوند.
    try {
        $dbName = market_db_name();
        $tmpDir = sys_get_temp_dir();
        $prefix = $tmpDir . DIRECTORY_SEPARATOR . 'eb_selftest_' . getmypid() . '_';

        $fMissing = $prefix . 'missing.sql';
        @unlink($fMissing); // قطعاً وجود ندارد.

        $fEmpty = $prefix . 'empty.sql';
        file_put_contents($fEmpty, '');

        $fJunk = $prefix . 'junk.sql';
        file_put_contents($fJunk, "hello world, not a dump\n" . str_repeat('x', 128));

        // محتوای معتبر (plain) — شبیه mysqldump با نام دیتابیس و جدول بازار.
        $validSql = "-- MySQL dump 10.13  Distrib 10.5\n"
            . "CREATE DATABASE IF NOT EXISTS `{$dbName}`;\n"
            . "USE `{$dbName}`;\n"
            . "CREATE TABLE `market_comps` (`id` BIGINT);\n"
            . "INSERT INTO `market_comps` VALUES (1);\n";
        $fValid = $prefix . 'valid.sql';
        file_put_contents($fValid, $validSql);

        // dump معتبر اما متعلق به دیتابیس دیگر.
        $fOtherDb = $prefix . 'otherdb.sql';
        file_put_contents($fOtherDb, "-- MySQL dump\nCREATE TABLE `market_comps` (`id` BIGINT);\n");

        // dump با نام دیتابیس درست اما بدون جدول بازار.
        $fNoTable = $prefix . 'notable.sql';
        file_put_contents($fNoTable, "-- MySQL dump\nUSE `{$dbName}`;\nCREATE TABLE `other` (`id` BIGINT);\n");

        $rMissing = eb_validate_backup($fMissing, $dbName);
        $rEmpty   = eb_validate_backup($fEmpty, $dbName);
        $rJunk    = eb_validate_backup($fJunk, $dbName);
        $rValid   = eb_validate_backup($fValid, $dbName);
        $rOther   = eb_validate_backup($fOtherDb, $dbName);
        $rNoTable = eb_validate_backup($fNoTable, $dbName);

        $ok = $rMissing['ok'] === false
            && $rEmpty['ok'] === false
            && $rJunk['ok'] === false
            && $rValid['ok'] === true
            && $rValid['kind'] === 'plain-sql'
            && $rValid['has_table'] === true
            && $rOther['ok'] === false
            && $rNoTable['ok'] === false;
        $record(
            '۱۵) اعتبارسنجی Backup (بدون Restore)',
            $ok,
            'missing=' . ($rMissing['ok'] ? 'ok' : 'rej')
            . ' empty=' . ($rEmpty['ok'] ? 'ok' : 'rej')
            . ' junk=' . ($rJunk['ok'] ? 'ok' : 'rej')
            . ' valid=' . ($rValid['ok'] ? 'ok' : 'rej')
            . ' otherdb=' . ($rOther['ok'] ? 'ok' : 'rej')
            . ' notable=' . ($rNoTable['ok'] ? 'ok' : 'rej')
        );

        foreach ([$fMissing, $fEmpty, $fJunk, $fValid, $fOtherDb, $fNoTable] as $f) {
            @unlink($f);
        }
    } catch (Throwable $e) {
        $record('۱۵) اعتبارسنجی Backup (بدون Restore)', false, $e->getMessage());
    }

    // پاک‌سازی جدول آزمایشی.
    $pdo->exec('DROP TABLE IF EXISTS `' . $testTable . '`');

    $pass = count(array_filter($results, static fn (array $r): bool => $r['ok']));
    $totalTests = count($results);
    echo $dash . PHP_EOL;
    printf("نتیجه: %d از %d تست موفق%s", $pass, $totalTests, PHP_EOL);
    echo $line . PHP_EOL;

    return $pass === $totalTests ? 0 : 1;
}
