<?php
/**
 * سواپین — کلاینت برچین (Barchin) برای اکتور divar-scraper
 *
 * اکتور «divar-scraper» آگهی‌های عمومی دیوار را ساختاریافته برمی‌گرداند
 * (عنوان، قیمت، ویژگی‌ها، شهر/محله، تاریخ انتشار و ...) و برای جمع‌آوری
 * «داده‌ی مرجع قیمت» در سه دسته‌ی دیجیتال / املاک / خودرو استفاده می‌شود.
 *
 * قرارداد API (پایه: https://barchin.net/api):
 *   POST /v1/actors/{slug}/estimate         → برآورد هزینه (بدون اجرا و بدون رزرو)
 *   POST /v1/actors/{slug}/runs?wait=..     → ثبت اجرا (۲۰۰ نتیجه‌ی آماده / ۲۰۲ در حال اجرا)
 *   GET  /v1/actors/{slug}/runs/{run_id}    → وضعیت و نتیجه‌ی اجرا
 *   GET  /v1/actors/{slug}                  → شِمای ورودی و فیلدهای خروجی اکتور
 * احراز هویت: هدر «Authorization: Bearer bk_live_...»
 *
 * این فایل عمداً به includes/config.php وابسته نیست تا ابزارهای CLI بتوانند
 * بدون اجرای مایگریشن‌های خودکار از آن استفاده کنند. کلید از دو منبع خوانده می‌شود:
 *   ۱) ثابت BARCHIN_API_KEY (از includes/barchin_secrets.php)
 *   ۲) متغیر محیطی BARCHIN_API_KEY
 */

declare(strict_types=1);

if (!function_exists('barchin_load_secrets')) {
    /** بارگذاری barchin_secrets.php در صورت نبود ثابت کلید. */
    function barchin_load_secrets(): void
    {
        if (!defined('BARCHIN_API_KEY')) {
            $path = __DIR__ . '/../barchin_secrets.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
    }
}

if (!function_exists('barchin_cfg')) {
    /** خواندن یک مقدار تنظیمات: اول ثابت تعریف‌شده، سپس متغیر محیطی. */
    function barchin_cfg(string $constant, string $env, string $default = ''): string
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

barchin_load_secrets();

if (!function_exists('barchin_api_base')) {
    function barchin_api_base(): string
    {
        return rtrim(barchin_cfg('BARCHIN_API_BASE', 'BARCHIN_API_BASE', 'https://barchin.net/api'), '/');
    }
}

if (!function_exists('barchin_api_key')) {
    function barchin_api_key(): string
    {
        return barchin_cfg('BARCHIN_API_KEY', 'BARCHIN_API_KEY', '');
    }
}

if (!function_exists('barchin_divar_actor')) {
    function barchin_divar_actor(): string
    {
        return barchin_cfg('BARCHIN_DIVAR_ACTOR', 'BARCHIN_DIVAR_ACTOR', 'divar-scraper');
    }
}

if (!function_exists('barchin_http')) {
    /**
     * یک درخواست HTTP به API برچین.
     *
     * @return array{http:int, headers:array<string,string>, body:mixed}
     */
    function barchin_http(string $method, string $path, ?array $body = null, array $query = [], int $timeout = 100): array
    {
        $key = barchin_api_key();
        if ($key === '') {
            throw new RuntimeException('BARCHIN_API_KEY تنظیم نشده است (includes/barchin_secrets.php یا متغیر محیطی).');
        }

        $url = barchin_api_base() . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        $headers = [
            'Authorization: Bearer ' . $key,
            'Accept: application/json',
            'Content-Type: application/json',
        ];

        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$respHeaders): int {
                $pos = strpos($header, ':');
                if ($pos !== false) {
                    $name = strtolower(trim(substr($header, 0, $pos)));
                    $respHeaders[$name] = trim(substr($header, $pos + 1));
                }
                return strlen($header);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            throw new RuntimeException('خطای شبکه در فراخوانی برچین: ' . $err);
        }

        $decoded = null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $decoded = ['_raw' => $raw];
            }
        }

        return ['http' => $status, 'headers' => $respHeaders, 'body' => $decoded];
    }
}

if (!function_exists('barchin_assert_ok')) {
    /** خطای خوانا برای کدهای ناموفق برچین. */
    function barchin_assert_ok(array $r, string $op): void
    {
        $status = (int) ($r['http'] ?? 0);
        if ($status >= 200 && $status < 300) {
            return;
        }

        $msg = '';
        $b = $r['body'] ?? null;
        if (is_array($b)) {
            if (isset($b['error']['code'])) {
                $msg = (string) $b['error']['code'];
            } elseif (isset($b['error'])) {
                $msg = is_string($b['error']) ? $b['error'] : json_encode($b['error'], JSON_UNESCAPED_UNICODE);
            } elseif (isset($b['validation_error'])) {
                $msg = json_encode($b['validation_error'], JSON_UNESCAPED_UNICODE);
            } elseif (isset($b['message'])) {
                $msg = (string) $b['message'];
            }
        }

        $hint = [
            401 => 'کلید API نامعتبر است.',
            402 => 'اعتبار (کردیت) کافی نیست.',
            422 => 'ورودی نامعتبر است.',
            429 => 'محدودیت نرخ درخواست — کمی بعد دوباره تلاش کنید.',
        ][$status] ?? '';

        throw new RuntimeException(sprintf('برچین %s → HTTP %d%s%s', $op, $status, $hint !== '' ? ' (' . $hint . ')' : '', $msg !== '' ? ': ' . $msg : ''));
    }
}

if (!function_exists('barchin_actor_schema')) {
    /** شِمای ورودی و فیلدهای خروجی اکتور (خواندن عمومی، بدون کردیت). */
    function barchin_actor_schema(string $slug): array
    {
        $r = barchin_http('GET', '/v1/actors/' . $slug, null, [], 30);
        barchin_assert_ok($r, 'schema');
        return is_array($r['body']) ? $r['body'] : [];
    }
}

if (!function_exists('barchin_actor_estimate')) {
    /** برآورد هزینه‌ی اجرا. چیزی اجرا یا رزرو نمی‌کند. */
    function barchin_actor_estimate(string $slug, array $input): array
    {
        $r = barchin_http('POST', '/v1/actors/' . $slug . '/estimate', $input, [], 30);
        barchin_assert_ok($r, 'estimate');
        return is_array($r['body']) ? $r['body'] : [];
    }
}

if (!function_exists('barchin_actor_run')) {
    /**
     * ثبت اجرا. با wait=0 فوراً run_id برمی‌گرداند؛ با wait=N تا N ثانیه منتظر نتیجه می‌ماند.
     *
     * @param array $opts کلیدهای مجاز: wait, mode, proxy, country, timeout
     */
    function barchin_actor_run(string $slug, array $input, array $opts = []): array
    {
        $query = [];
        foreach (['wait', 'mode', 'proxy', 'country'] as $k) {
            if (isset($opts[$k]) && $opts[$k] !== '' && $opts[$k] !== null) {
                $query[$k] = $opts[$k];
            }
        }

        $timeout = (int) ($opts['timeout'] ?? ((isset($opts['wait']) ? (int) $opts['wait'] : 0) + 30));
        $r = barchin_http('POST', '/v1/actors/' . $slug . '/runs', $input, $query, max(30, $timeout));
        if (!in_array((int) $r['http'], [200, 202], true)) {
            barchin_assert_ok($r, 'run');
        }
        return is_array($r['body']) ? $r['body'] : [];
    }
}

if (!function_exists('barchin_actor_status')) {
    /** خواندن وضعیت/نتیجه‌ی یک اجرا. */
    function barchin_actor_status(string $slug, string $runId): array
    {
        $r = barchin_http('GET', '/v1/actors/' . $slug . '/runs/' . rawurlencode($runId), null, [], 30);
        barchin_assert_ok($r, 'run-status');
        return is_array($r['body']) ? $r['body'] : [];
    }
}

if (!function_exists('barchin_run_state')) {
    /** وضعیت یکنواخت اجرا: running | done | failed */
    function barchin_run_state(array $res): string
    {
        $st = strtolower((string) ($res['status'] ?? ''));
        if (in_array($st, ['succeeded', 'completed', 'done', 'success'], true)) {
            return 'done';
        }
        if (in_array($st, ['failed', 'error'], true)) {
            return 'failed';
        }
        if (isset($res['dataset']) && is_array($res['dataset'])) {
            return 'done';
        }
        if (!isset($res['status']) && isset($res['item_count'])) {
            return 'done';
        }
        return 'running';
    }
}

if (!function_exists('barchin_run_items')) {
    /** استخراج آرایه‌ی ردیف‌های نتیجه از پاسخ اجرا. */
    function barchin_run_items(array $res): array
    {
        foreach (['dataset', 'items', 'results', 'data'] as $k) {
            if (isset($res[$k]) && is_array($res[$k])) {
                return $res[$k];
            }
        }
        return [];
    }
}

if (!function_exists('barchin_actor_wait')) {
    /**
     * ثبت اجرا و انتظار تا پایان (دستی با polling همان اجرا؛ هیچ‌گاه دوباره ثبت نمی‌کند).
     *
     * @param callable|null $onTick هر بار poll با پاسخ فعلی صدا زده می‌شود.
     */
    function barchin_actor_wait(string $slug, array $input, array $opts = [], int $maxSeconds = 600, ?callable $onTick = null): array
    {
        $sleep = (int) ($opts['sleep'] ?? 4);
        unset($opts['sleep']);

        $res = barchin_actor_run($slug, $input, $opts);
        $state = barchin_run_state($res);
        $deadline = time() + $maxSeconds;

        while ($state === 'running' && time() < $deadline) {
            $runId = (string) ($res['run_id'] ?? '');
            if ($runId === '') {
                break; // بدون run_id امکان پیگیری نیست
            }
            sleep(max(1, $sleep));
            try {
                $res = barchin_actor_status($slug, $runId);
            } catch (RuntimeException $e) {
                // خطای گذرا در خواندن وضعیت؛ تا پایان فرصت ادامه می‌دهیم.
                continue;
            }
            $state = barchin_run_state($res);
            if ($onTick !== null) {
                $onTick($res);
            }
        }

        return $res;
    }
}
