<?php
/**
 * رفتار کاربران (Behavior Tracking) — فاز ۰/۱ سیستم هوشمند سواپین
 *
 * زیرساخت ثبت رخدادهای رفتاری کاربران برای ساخت پروفایل هوشمند.
 *  - جدول append-only: user_events
 *  - ثبت سمت سرور: behavior_track()
 *  - ثبت دسته‌ای از beacon مرورگر: behavior_log_events()
 *  - زمینه صفحه برای کلاینت: behavior_render_client()
 *
 * این ماژول مستقل است و به هیچ بخش موجود وابستگی مخرب ندارد.
 */

if (!function_exists('behavior_event_types')) {
    /** رخدادهای مجاز — فقط این نوع‌ها ثبت می‌شوند. */
    function behavior_event_types(): array {
        return [
            'view_page', 'view_listing', 'view_category',
            'click_listing', 'search', 'filter_apply',
            'save_listing', 'unsave_listing',
            'start_chat', 'send_offer', 'valuation_request', 'ai_turn',
            // Version 1 product-funnel events. Historical names above stay valid.
            'signup', 'login', 'listing_create', 'listing_edit',
            'chat_start', 'match_impression', 'match_view', 'match_click',
            'offer_view', 'offer_create', 'offer_accept', 'offer_reject',
            'agreement_reached', 'transaction_start', 'transaction_complete',
            'transaction_cancel', 'search_result_impression', 'search_result_click',
            'recommendation_impression', 'recommendation_click',
            'valuation_requested', 'valuation_completed', 'valuation_accepted',
            'identity_link_consent',
        ];
    }
}

if (!function_exists('behavior_client_event_types')) {
    /** Browser beacons are observational only; lifecycle events require a server action. */
    function behavior_client_event_types(): array {
        return ['view_page', 'view_listing', 'view_category', 'click_listing',
            'search_result_impression', 'search_result_click', 'search',
            'recommendation_impression', 'recommendation_click', 'filter_apply'];
    }
}

if (!function_exists('behavior_ensure_tables')) {
    /** ساخت جدول رخدادها (با الگوی db_has_table مشابه سایر ماژول‌ها). */
    function behavior_ensure_tables(): bool {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            if (!db_has_table('user_events')) {
                DB::query("
                    CREATE TABLE IF NOT EXISTS `user_events` (
                        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `user_id` INT UNSIGNED DEFAULT NULL,
                        `anon_id` CHAR(32) DEFAULT NULL,
                        `event_type` VARCHAR(40) NOT NULL,
                        `object_type` VARCHAR(20) DEFAULT NULL,
                        `object_id` INT UNSIGNED DEFAULT NULL,
                        `category_id` INT UNSIGNED DEFAULT NULL,
                        `brand_id` INT UNSIGNED DEFAULT NULL,
                        `model_id` INT UNSIGNED DEFAULT NULL,
                        `keywords` VARCHAR(255) DEFAULT NULL,
                        `event_value` DECIMAL(15,2) DEFAULT NULL,
                        `meta_json` JSON DEFAULT NULL,
                        `event_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                        `session_key` CHAR(64) DEFAULT NULL,
                        `acquisition_source` VARCHAR(64) DEFAULT NULL,
                        `acquisition_medium` VARCHAR(64) DEFAULT NULL,
                        `acquisition_campaign` VARCHAR(64) DEFAULT NULL,
                        `device_category` VARCHAR(16) DEFAULT NULL,
                        `dedupe_key` CHAR(64) DEFAULT NULL,
                        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        KEY `idx_ue_user_time` (`user_id`,`created_at`),
                        KEY `idx_ue_anon_time` (`anon_id`,`created_at`),
                        KEY `idx_ue_type_time` (`event_type`,`created_at`),
                        KEY `idx_ue_object` (`object_type`,`object_id`),
                        KEY `idx_ue_category` (`category_id`,`created_at`),
                        UNIQUE KEY `uq_user_events_dedupe_key` (`dedupe_key`),
                        KEY `idx_user_events_session_time` (`session_key`,`created_at`),
                        KEY `idx_user_events_source_time` (`acquisition_source`,`created_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }
            $ok = true;
        } catch (Throwable $e) {
            if (function_exists('swapin_debug_log')) {
                swapin_debug_log('behavior-tables-failed', ['error' => $e->getMessage()]);
            }
            $ok = false;
        }
        return $ok;
    }
}

if (!function_exists('behavior_anon_id')) {
    /** شناسه ناشناس بازدیدکننده (کوکی) — برای اتصال رفتار مهمان پیش از ورود. */
    function behavior_anon_id(): string {
        $cookie = (string)($_COOKIE['swapin_anon'] ?? '');
        if ($cookie !== '' && preg_match('/^[a-f0-9]{32}$/', $cookie)) {
            return $cookie;
        }
        $id = bin2hex(random_bytes(16));
        if (!headers_sent()) {
            setcookie('swapin_anon', $id, [
                'expires'  => time() + 31536000,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        $_COOKIE['swapin_anon'] = $id;
        return $id;
    }
}

if (!function_exists('behavior_link_anon')) {
    /** A long-lived anonymous cookie cannot establish ownership of old events. */
    function behavior_link_anon(string $anonId, int $userId): int {
        // Keep the callable for older integrations, but never rewrite history
        // without a consented, session-scoped identity contract.
        return 0;
    }
}

if (!function_exists('behavior_is_bot')) {
    /** تشخیص خزنده‌ها — رفتارشان ثبت نمی‌شود. */
    function behavior_is_bot(): bool {
        if (defined('SWAPIN_SKIP_TRACK') && SWAPIN_SKIP_TRACK) {
            return true;
        }
        $ua = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            return true;
        }
        $needles = [
            'bot', 'crawler', 'spider', 'slurp', 'bingpreview', 'googlebot', 'yandex',
            'duckduckbot', 'baiduspider', 'facebookexternalhit', 'semrush', 'ahrefs',
            'headlesschrome', 'lighthouse', 'pingdom', 'uptimerobot',
        ];
        foreach ($needles as $needle) {
            if (strpos($ua, $needle) !== false) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('behavior_optout')) {
    /** کاربر با کوکی «swapin_optout=1» ردیابی را غیرفعال کرده است. */
    function behavior_optout(): bool {
        return (string)($_COOKIE['swapin_optout'] ?? '') === '1';
    }
}

if (!function_exists('behavior_normalize_event')) {
    /** اعتبارسنجی و نرمال‌سازی یک رخداد؛ در صورت نامعتبر بودن null برمی‌گرداند. */
    function behavior_normalize_event(array $ev, ?int $userId, string $anonId, bool $trusted = false): ?array {
        $type = (string)($ev['event_type'] ?? '');
        if (!in_array($type, behavior_event_types(), true)
            || (!$trusted && !in_array($type, behavior_client_event_types(), true))) {
            return null;
        }

        $metaJson = null;
        $meta = $ev['meta'] ?? null;
        $safeMeta = [];
        if (is_array($meta) && $meta) {
            // Only analytical IDs and fixed labels belong in the event stream.
            // In particular, do not persist URLs, messages, credentials, or PII.
            foreach (['listing_id', 'source_listing_id', 'offer_id'] as $key) {
                if (isset($meta[$key]) && is_numeric($meta[$key])) {
                    $safeMeta[$key] = max(0, (int)$meta[$key]);
                }
            }
            foreach (['engine', 'role'] as $key) {
                if (isset($meta[$key]) && is_string($meta[$key]) && preg_match('/^[a-z_]{1,32}$/', $meta[$key])) {
                    $safeMeta[$key] = $meta[$key];
                }
            }
            if (isset($meta['exposure_id']) && is_string($meta['exposure_id'])
                && preg_match('/^[a-f0-9]{32}$/', $meta['exposure_id'])) {
                $safeMeta['exposure_id'] = $meta['exposure_id'];
            }
            if (isset($meta['valuation_request_id']) && is_string($meta['valuation_request_id'])
                && preg_match('/^[a-f0-9]{32}$/', $meta['valuation_request_id'])) {
                $safeMeta['valuation_request_id'] = $meta['valuation_request_id'];
            }
            if (isset($meta['search_request_id']) && is_string($meta['search_request_id'])
                && preg_match('/^[a-f0-9]{32}$/', $meta['search_request_id'])) {
                $safeMeta['search_request_id'] = $meta['search_request_id'];
            }
            if (in_array($type, ['recommendation_impression', 'recommendation_click'], true)
                && isset($meta['recommendation_log_id'])
                && filter_var($meta['recommendation_log_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
                $safeMeta['recommendation_log_id'] = (int)$meta['recommendation_log_id'];
            }
            // A login POST can prove consent for the pre-authentication PHP
            // session. Never accept this link from a browser event payload.
            if ($trusted && $type === 'identity_link_consent'
                && isset($meta['preauth_session_key']) && is_string($meta['preauth_session_key'])
                && preg_match('/^[a-f0-9]{64}$/D', $meta['preauth_session_key'])
                && ($meta['consent_version'] ?? null) === 'same_session_v1') {
                $safeMeta['preauth_session_key'] = $meta['preauth_session_key'];
                $safeMeta['consent_version'] = 'same_session_v1';
            }
            // Ranking is an observational, page-local position supplied by
            // the browser; it is never trusted as a business outcome.
            if (in_array($type, ['search_result_impression', 'search_result_click'], true)
                && isset($meta['result_position']) && is_int($meta['result_position'])
                && $meta['result_position'] >= 1 && $meta['result_position'] <= 100) {
                $safeMeta['result_position'] = $meta['result_position'];
            }
            // Only the server can report the count returned by the real search
            // query. Client beacons may link to this request but cannot assert
            // that a search produced zero results.
            if ($trusted && $type === 'search' && isset($meta['result_count'])
                && is_int($meta['result_count']) && $meta['result_count'] >= 0
                && $meta['result_count'] <= 100000000) {
                $safeMeta['result_count'] = $meta['result_count'];
            }
            if ($safeMeta) {
                $encoded = json_encode($safeMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                if ($encoded !== false && mb_strlen($encoded) <= 2000) {
                    $metaJson = $encoded;
                }
            }
        }

        // Free-text searches and AI prompts can contain personal data. Category
        // and object identifiers remain available for aggregate demand reports.
        $keywords = null;

        $value = $ev['value'] ?? null;
        $objectType = !empty($ev['object_type']) ? mb_substr((string)$ev['object_type'], 0, 20) : null;
        if ($objectType !== null && !in_array($objectType, ['listing', 'category', 'page', 'user', 'offer', 'trade', 'conversation', 'need_discovery', 'match', 'valuation'], true)) {
            $objectType = null;
        }
        $recommendationId = $safeMeta['recommendation_log_id'] ?? null;
        if (in_array($type, ['recommendation_impression', 'recommendation_click'], true)) {
            $exposure = $recommendationId !== null && session_status() === PHP_SESSION_ACTIVE
                ? ($_SESSION['recommendation_exposures'][$recommendationId] ?? null) : null;
            if ($userId === null || (int)($_SESSION['user_id'] ?? 0) !== $userId
                || $objectType !== 'listing' || (int)($ev['object_id'] ?? 0) <= 0
                || !is_array($exposure) || (int)($exposure['user_id'] ?? 0) !== $userId
                || (int)($exposure['listing_id'] ?? 0) !== (int)$ev['object_id']
                || time() - (int)($exposure['at'] ?? 0) > 3600
                || (int)($exposure['at'] ?? 0) > time()) {
                return null;
            }
        }
        // Acquisition labels must come from the server session, never a beacon payload.
        $source = strtolower(trim((string)($_SESSION['acquisition_source'] ?? '')));
        if ($source !== '' && !preg_match('/^[a-z0-9._-]{1,64}$/', $source)) {
            $source = '';
        }
        $medium = strtolower(trim((string)($_SESSION['acquisition_medium'] ?? '')));
        if ($medium !== '' && !preg_match('/^[a-z0-9._-]{1,64}$/', $medium)) {
            $medium = '';
        }
        $campaign = strtolower(trim((string)($_SESSION['acquisition_campaign'] ?? '')));
        if ($campaign !== '' && !preg_match('/^[a-z0-9._-]{1,64}$/', $campaign)) {
            $campaign = '';
        }
        $ua = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $device = $ua === '' ? 'unknown'
            : (str_contains($ua, 'tablet') || str_contains($ua, 'ipad') ? 'tablet'
            : (str_contains($ua, 'mobile') || str_contains($ua, 'android') ? 'mobile' : 'desktop'));
        $dedupe = strtolower((string)($ev['dedupe_key'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/', $dedupe)) {
            $dedupe = null;
        }
        // A browser can retry a beacon or click the same result twice. The
        // server derives observational idempotency from one opaque search page
        // ID and the visible listing; no raw query is needed.
        $sid = session_status() === PHP_SESSION_ACTIVE ? session_id() : '';
        $identifiedSession = $userId !== null && (int)($_SESSION['user_id'] ?? 0) === $userId;
        $searchRequestId = $safeMeta['search_request_id'] ?? null;
        if ($searchRequestId !== null && in_array($type, ['search', 'search_result_impression', 'search_result_click'], true)) {
            $listingId = (int)($ev['object_id'] ?? 0);
            if ($type === 'search' || $listingId > 0) {
                $dedupe = hash('sha256', 'v1|' . $sid . '|' . $type . '|' . $searchRequestId . '|' . $listingId);
            }
        }
        if ($recommendationId !== null && in_array($type, ['recommendation_impression', 'recommendation_click'], true)) {
            $dedupe = hash('sha256', 'v1|' . $type . '|' . $userId . '|' . $recommendationId);
        }

        return [
            'user_id'     => $userId,
            // A year-long device cookie must not join an authenticated event
            // to another person's anonymous history on a shared device.
            'anon_id'     => $userId === null && $anonId !== '' ? $anonId : null,
            'event_type'  => $type,
            'object_type' => $objectType !== null && function_exists('clean') ? mb_substr((string)clean($objectType), 0, 20) : $objectType,
            'object_id'   => !empty($ev['object_id']) ? (int)$ev['object_id'] : null,
            'category_id' => !empty($ev['category_id']) ? (int)$ev['category_id'] : null,
            'brand_id'    => !empty($ev['brand_id']) ? (int)$ev['brand_id'] : null,
            'model_id'    => !empty($ev['model_id']) ? (int)$ev['model_id'] : null,
            'keywords'    => $keywords,
            'event_value' => ($trusted && $value !== null && $value !== '' && is_numeric($value)) ? (float)$value : null,
            'meta_json'   => $metaJson,
            'event_version' => 1,
            // Signup can be emitted before authentication. Its user ID must
            // not expose a join to the guest session without consent.
            'session_key' => $sid !== '' && ($userId === null || $identifiedSession)
                ? hash('sha256', $sid) : null,
            'acquisition_source' => $source !== '' && ($userId === null || $identifiedSession) ? $source : null,
            'acquisition_medium' => $medium !== '' && ($userId === null || $identifiedSession) ? $medium : null,
            'acquisition_campaign' => $campaign !== '' && ($userId === null || $identifiedSession) ? $campaign : null,
            'device_category' => $device,
            'dedupe_key' => $dedupe,
            'created_at'  => gmdate('Y-m-d H:i:s'),
        ];
    }
}

if (!function_exists('behavior_log_events')) {
    /** ثبت دسته‌ای رخدادها. خروجی: تعداد رخداد ثبت‌شده. */
    function behavior_log_events(array $events, ?int $userId, string $anonId, bool $trusted = false): int {
        if (!$events || !behavior_ensure_tables()) {
            return 0;
        }

        $rows = [];
        foreach ($events as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $row = behavior_normalize_event($ev, $userId, $anonId, $trusted);
            if ($row !== null) {
                $rows[] = $row;
            }
            if (count($rows) >= 25) {
                break;
            }
        }
        if (!$rows) {
            return 0;
        }

        $cols = array_keys($rows[0]);
        $colSql = implode(', ', array_map(static function ($c) { return "`$c`"; }, $cols));
        $groups = [];
        $params = [];
        foreach ($rows as $row) {
            $groups[] = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
            foreach ($cols as $c) {
                $params[] = $row[$c];
            }
        }

        try {
            $statement = DB::query('INSERT INTO `user_events` (' . $colSql . ') VALUES ' . implode(', ', $groups)
                . ' ON DUPLICATE KEY UPDATE id = id', $params);
        } catch (Throwable $e) {
            if (function_exists('swapin_debug_log')) {
                try {
                    swapin_debug_log('behavior-log-failed', ['msg' => 'event_insert_failed']);
                } catch (Throwable) {
                    // Telemetry must not interrupt a business operation.
                }
            }
            return 0;
        }
        // The API's tracked count represents persisted rows, not accepted
        // beacons. A no-op duplicate must not look like a new observation.
        return min(count($rows), max(0, (int)$statement->rowCount()));
    }
}

if (!function_exists('behavior_track')) {
    /** ثبت یک رخداد از سمت سرور (برای نقاطی که JS در دسترس نیست). */
    function behavior_track(string $type, array $data = []): void {
        if (behavior_is_bot() || behavior_optout()) {
            return;
        }
        $user = function_exists('auth_user') ? auth_user() : null;
        $uid  = $user ? (int)$user['id'] : null;
        $anon = (string)($_COOKIE['swapin_anon'] ?? '');
        if ($uid === null && $anon === '') {
            return; // رخداد بدون هیچ هویتی ثبت نمی‌شود
        }
        $data['event_type'] = $type;
        behavior_log_events([$data], $uid, $anon, true);
    }
}

if (!function_exists('behavior_record_business_event')) {
    /** Best-effort event after a successful server-side business action. */
    function behavior_record_business_event(string $type, int $userId, string $objectType, int $objectId, array $data = []): void {
        try {
            if ($userId <= 0 || $objectId <= 0 || behavior_optout()) {
                return;
            }
            $data['event_type'] = $type;
            $data['object_type'] = $objectType;
            $data['object_id'] = $objectId;
            // A lifecycle action is recorded once per entity and user, even after retries.
            $oncePerEntity = [
                'signup', 'listing_create', 'offer_create',
                'offer_accept', 'offer_reject', 'agreement_reached', 'transaction_start',
                'transaction_complete', 'transaction_cancel', 'chat_start',
            ];
            if (!isset($data['dedupe_key']) && in_array($type, $oncePerEntity, true)) {
                $data['dedupe_key'] = hash('sha256', 'v1|' . $type . '|' . $userId . '|' . $objectType . '|' . $objectId);
            }
            behavior_log_events([$data], $userId, (string)($_COOKIE['swapin_anon'] ?? ''), true);
        } catch (Throwable $e) {
            if (function_exists('swapin_debug_log')) {
                try {
                    swapin_debug_log('behavior-business-event-failed', ['msg' => $type]);
                } catch (Throwable) {
                    // Telemetry must not interrupt a business operation.
                }
            }
        }
    }
}

if (!function_exists('behavior_context')) {
    /** زمینه فعلی صفحه؛ صفحات می‌توانند $GLOBALS['swaapin_behavior_context'] را پر کنند. */
    function behavior_context(): array {
        $ctx = $GLOBALS['swaapin_behavior_context'] ?? null;
        if (!is_array($ctx)) {
            $ctx = ['page_type' => 'page'];
        }
        $ctx['app_url'] = defined('APP_URL') ? APP_URL : '';
        return $ctx;
    }
}

if (!function_exists('behavior_render_client')) {
    /** درج context (JSON) + اسکریپت کلاینت در انتهای صفحات عمومی. */
    function behavior_render_client(): void {
        if (behavior_is_bot() || behavior_optout()) {
            return;
        }
        behavior_ensure_tables();
        behavior_anon_id(); // اطمینان از وجود شناسه ناشناس

        $ctx = behavior_context();
        $json = json_encode(
            $ctx,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        if ($json === false) {
            return;
        }
        $url = defined('APP_URL') ? APP_URL : '';
        $ver = @filemtime(__DIR__ . '/../src/js/behavior.js') ?: time();

        echo '<script type="application/json" id="swaapin-behavior-context">' . $json . '</script>' . "\n";
        echo '<script defer src="' . $url . '/src/js/behavior.js?v=' . $ver . '"></script>' . "\n";
    }
}
