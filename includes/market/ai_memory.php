<?php
/**
 * سواپین — «حافظه‌ی هوش مصنوعی» تخمین قیمت (دیتابیس بازار).
 *
 * دو جدول در دیتابیس swaapin_market:
 *   - ai_estimate_log: لاگ خام تخمین‌های واقعی کاربران (ورودی آگهی + خروجی AI).
 *   - ai_memory:      خلاصه‌ی آموخته‌شده به تفکیک دامنه (سه‌گانه + عمومی).
 *
 * دامنه (scope) یکی از این‌هاست: mobile-phones | cars | real-estate | general
 * (دسته‌های خارج از سه‌گانه در «general» جمع می‌شوند).
 *
 * وابسته به includes/market/db.php و includes/market/retriever.php. در نبود
 * دیتابیس، توابع با خیال راحت مقدار خالی/null برمی‌گردانند و استثنا پرت نمی‌کنند.
 */

declare(strict_types=1);

if (!function_exists('market_db_pdo')) {
    require_once __DIR__ . '/db.php';
}
if (!function_exists('market_detect_group')) {
    require_once __DIR__ . '/retriever.php';
}

if (!function_exists('ai_memory_scopes')) {
    /** @return list<string> دامنه‌های مجاز حافظه. */
    function ai_memory_scopes(): array
    {
        return ['mobile-phones', 'cars', 'real-estate', 'general'];
    }
}

if (!function_exists('ai_memory_scope_label')) {
    /** برچسب فارسی دامنه. */
    function ai_memory_scope_label(string $scope): string
    {
        return match ($scope) {
            'mobile-phones' => 'گوشی موبایل',
            'cars'          => 'خودرو',
            'real-estate'   => 'املاک و مستغلات',
            default         => 'عمومی',
        };
    }
}

if (!function_exists('ai_memory_scope_for_listing')) {
    /** تشخیص دامنه‌ی حافظه از متن آگهی؛ در نبود نشانه‌ی سه‌گانه «general». */
    function ai_memory_scope_for_listing(array $listing): string
    {
        $text  = (string) ($listing['title'] ?? '') . ' ' . mb_substr((string) ($listing['description'] ?? ''), 0, 140);
        $group = market_detect_group($text);
        return $group !== '' ? $group : 'general';
    }
}

if (!function_exists('ai_memory_log_insert')) {
    /**
     * درج یک ردیف لاگ تخمین.
     *
     * @param array<string,mixed> $rec
     * @return int|null شناسه‌ی ردیف یا null در صورت خطا.
     */
    function ai_memory_log_insert(array $rec): ?int
    {
        $row = [
            'scope'          => (string) ($rec['scope'] ?? 'general'),
            'category_id'    => (int) ($rec['category_id'] ?? 0),
            'category_label' => mb_substr((string) ($rec['category_label'] ?? ''), 0, 191),
            'title'          => mb_substr((string) ($rec['title'] ?? ''), 0, 512),
            'description'    => isset($rec['description']) ? (string) $rec['description'] : null,
            'condition'      => mb_substr((string) ($rec['condition'] ?? ''), 0, 32),
            'city'           => mb_substr((string) ($rec['city'] ?? ''), 0, 64),
            'est_value'      => market_int_or_null($rec['est_value'] ?? null),
            'est_low'        => market_int_or_null($rec['est_low'] ?? null),
            'est_high'       => market_int_or_null($rec['est_high'] ?? null),
            'confidence'     => isset($rec['confidence']) ? max(0, min(100, (int) $rec['confidence'])) : null,
            'ai_source'      => mb_substr((string) ($rec['ai_source'] ?? ''), 0, 32),
            'market_group'   => mb_substr((string) ($rec['market_group'] ?? ''), 0, 64),
            'market_count'   => (int) ($rec['market_count'] ?? 0),
            'market_stats'   => (isset($rec['market_stats']) && is_array($rec['market_stats']))
                ? json_encode($rec['market_stats'], JSON_UNESCAPED_UNICODE)
                : null,
            'user_id'        => isset($rec['user_id']) && (int) $rec['user_id'] > 0 ? (int) $rec['user_id'] : null,
        ];

        try {
            $pdo  = market_db_pdo();
            $cols = array_keys($row);
            $sql  = 'INSERT INTO `ai_estimate_log` (`' . implode('`,`', $cols) . '`) VALUES ('
                . implode(',', array_fill(0, count($cols), '?')) . ')';
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_values($row));
            return (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ai_memory_log_fetch')) {
    /**
     * واکشی لاگ‌های یک دامنه پس از یک شناسه (برای خلاصه‌سازی دوره‌ای).
     *
     * @return list<array<string,mixed>>
     */
    function ai_memory_log_fetch(string $scope, int $afterId = 0, int $limit = 60): array
    {
        $limit = max(1, min(1000, $limit));
        try {
            $pdo  = market_db_pdo();
            $stmt = $pdo->prepare(
                'SELECT id, title, condition, city, est_value, est_low, est_high, confidence, ai_source
                 FROM `ai_estimate_log`
                 WHERE scope = ? AND id > ? AND est_value IS NOT NULL AND est_value > 0
                 ORDER BY id ASC
                 LIMIT ' . $limit
            );
            $stmt->execute([$scope, $afterId]);
            return $stmt->fetchAll() ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('ai_memory_log_count')) {
    /** تعداد لاگ‌های یک دامنه پس از یک شناسه. */
    function ai_memory_log_count(string $scope, int $afterId = 0): int
    {
        try {
            $pdo  = market_db_pdo();
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM `ai_estimate_log`
                 WHERE scope = ? AND id > ? AND est_value IS NOT NULL AND est_value > 0'
            );
            $stmt->execute([$scope, $afterId]);
            return (int) $stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('ai_memory_get')) {
    /**
     * خواندن حافظه‌ی یک دامنه.
     *
     * @return array{scope:string,summary:string,insights:list<string>,sample_count:int,last_log_id:int,model:string,updated_at:?string}|null
     */
    function ai_memory_get(string $scope): ?array
    {
        try {
            $pdo  = market_db_pdo();
            $stmt = $pdo->prepare(
                'SELECT scope, summary, insights, sample_count, last_log_id, model, updated_at
                 FROM `ai_memory` WHERE scope = ? LIMIT 1'
            );
            $stmt->execute([$scope]);
            $row = $stmt->fetch();
            if (!$row) {
                return null;
            }
            $insights = [];
            if (isset($row['insights']) && $row['insights'] !== null && $row['insights'] !== '') {
                $decoded  = json_decode((string) $row['insights'], true);
                $insights = is_array($decoded) ? array_values(array_filter(array_map('strval', $decoded))) : [];
            }
            return [
                'scope'        => (string) $row['scope'],
                'summary'      => (string) ($row['summary'] ?? ''),
                'insights'     => $insights,
                'sample_count' => (int) ($row['sample_count'] ?? 0),
                'last_log_id'  => (int) ($row['last_log_id'] ?? 0),
                'model'        => (string) ($row['model'] ?? ''),
                'updated_at'   => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            ];
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('ai_memory_upsert')) {
    /**
     * درج/به‌روزرسانی حافظه‌ی یک دامنه.
     *
     * @param array{summary?:string,insights?:array,sample_count?:int,last_log_id?:int,model?:string} $data
     */
    function ai_memory_upsert(string $scope, array $data): bool
    {
        try {
            $pdo  = market_db_pdo();
            $stmt = $pdo->prepare(
                'INSERT INTO `ai_memory` (`scope`, `summary`, `insights`, `sample_count`, `last_log_id`, `model`)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   `summary`      = VALUES(`summary`),
                   `insights`     = VALUES(`insights`),
                   `sample_count` = VALUES(`sample_count`),
                   `last_log_id`  = VALUES(`last_log_id`),
                   `model`        = VALUES(`model`)'
            );
            $stmt->execute([
                $scope,
                (string) ($data['summary'] ?? ''),
                json_encode(array_values((array) ($data['insights'] ?? [])), JSON_UNESCAPED_UNICODE),
                (int) ($data['sample_count'] ?? 0),
                (int) ($data['last_log_id'] ?? 0),
                (string) ($data['model'] ?? ''),
            ]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
