<?php
// includes/ai.php — AI router (Gemini)

function ai_limit(string $name, int $default): int {
    $const = 'AI_' . strtoupper($name) . '_LIMIT';
    return defined($const) ? (int) constant($const) : $default;
}

function ai_window(string $name, int $default): int {
    $const = 'AI_' . strtoupper($name) . '_WINDOW';
    return defined($const) ? (int) constant($const) : $default;
}

function ai_system_prompt(): string {
    static $prompt = null;
    if ($prompt === null) {
        $path = __DIR__ . '/ai_system_prompt.txt';
        $prompt = is_readable($path) ? (string) file_get_contents($path) : '';
    }
    return $prompt;
}

function gemini_is_configured(): bool {
    return defined('GEMINI_API_KEY') && GEMINI_API_KEY !== '';
}

function gemini_model_name(): string {
    return defined('GEMINI_MODEL') && GEMINI_MODEL !== '' ? GEMINI_MODEL : 'gemini-flash-lite-latest';
}

/**
 * آدرس پایهٔ API جمینای.
 * اگر سرور به گوگل دسترسی ندارد (تحریم/فیلترینگ)، مقدار GEMINI_API_BASE را
 * روی یک واسط (مثل Cloudflare Worker) تنظیم کنید.
 */
function gemini_api_base_url(): string {
    $base = defined('GEMINI_API_BASE') && GEMINI_API_BASE !== ''
        ? GEMINI_API_BASE
        : 'https://generativelanguage.googleapis.com';
    return rtrim($base, '/');
}

function ai_is_configured(): bool {
    return gemini_is_configured();
}

function ai_pricing_is_configured(): bool {
    return gemini_is_configured();
}

function ai_pricing_system_prompt(): string {
    static $prompt = null;
    if ($prompt === null) {
        $path = __DIR__ . '/ai_pricing_prompt.txt';
        $prompt = is_readable($path) ? trim((string) file_get_contents($path)) : '';
    }
    return $prompt;
}

function ai_provider_status_file(): string {
    $dir = defined('STORAGE_DIR') ? STORAGE_DIR : __DIR__ . '/../storage/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'ai_provider_status.json';
}

/** @return array<string,int> provider => limited_until unix timestamp */
function ai_provider_status_load(): array {
    $file = ai_provider_status_file();
    if (!is_readable($file)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    return is_array($decoded) ? $decoded : [];
}

function ai_provider_is_rate_limited(string $provider): bool {
    $status = ai_provider_status_load();
    return (int) ($status[$provider] ?? 0) > time();
}

function ai_mark_provider_rate_limited(string $provider, int $seconds = 600): void {
    $status = ai_provider_status_load();
    $status[$provider] = time() + max(60, $seconds);
    file_put_contents(ai_provider_status_file(), json_encode($status), LOCK_EX);
}

/** @return list<string> */
function ai_provider_order(): array {
    $providers = [];
    if (gemini_is_configured()) {
        $providers[] = 'gemini';
    }

    usort($providers, static function (string $a, string $b): int {
        $aLimited = ai_provider_is_rate_limited($a);
        $bLimited = ai_provider_is_rate_limited($b);
        if ($aLimited === $bLimited) {
            return 0;
        }
        return $aLimited ? 1 : -1;
    });

    return $providers;
}

/**
 * @return array{parsed:?array,provider:?string,rate_limited:bool,transient_fail:bool,http_code:int}
 */
function ai_provider_chat_once(string $provider, array $messages, float $temperature, bool $useSearch = false): array {
    if ($provider === 'gemini') {
        return gemini_chat_completion_once($messages, $temperature, $useSearch);
    }
    return ['parsed' => null, 'provider' => null, 'rate_limited' => false, 'transient_fail' => false, 'http_code' => 0];
}

/**
 * @return array{parsed:?array,provider:?string,debug:array}
 */
function ai_chat_completion(array $messages, float $temperature = 0.25, bool $useSearch = false, string $feature = ''): array {
    $debug = [
        'providers_available' => ai_provider_order(),
        'proxy_configured'    => defined('AI_PROXY_URL') && AI_PROXY_URL !== '' ? true : false,
        'attempts'            => [],
    ];

    $providers = ai_provider_order();
    if (empty($providers)) {
        $debug['reason'] = 'no_providers_configured';
        ai_record_failure($feature, $debug);
        return ['parsed' => null, 'provider' => null, 'debug' => $debug];
    }

    $skipProvider = [];
    for ($attempt = 0; $attempt < 2; $attempt++) {
        foreach ($providers as $provider) {
            $attemptDebug = ['provider' => $provider, 'attempt' => $attempt + 1];

            if (!empty($skipProvider[$provider])) {
                $attemptDebug['skipped'] = 'skip_list';
                $debug['attempts'][] = $attemptDebug;
                continue;
            }
            if (ai_provider_is_rate_limited($provider)) {
                $attemptDebug['skipped'] = 'rate_limited_circuit';
                $debug['attempts'][] = $attemptDebug;
                continue;
            }

            $result = ai_provider_chat_once($provider, $messages, $temperature, $useSearch);
            $attemptDebug['http_code']      = (int)($result['http_code'] ?? 0);
            $attemptDebug['rate_limited']   = !empty($result['rate_limited']);
            $attemptDebug['transient_fail'] = !empty($result['transient_fail']);
            $attemptDebug['has_parsed']     = !empty($result['parsed']);

            if (!empty($result['parsed'])) {
                $attemptDebug['success'] = true;
                $debug['attempts'][] = $attemptDebug;
                $debug['winner'] = $provider;
                return ['parsed' => $result['parsed'], 'provider' => $provider, 'debug' => $debug];
            }
            if (!empty($result['rate_limited'])) {
                ai_mark_provider_rate_limited($provider);
                $skipProvider[$provider] = true;
                $debug['attempts'][] = $attemptDebug;
                continue;
            }
            if (!empty($result['transient_fail'])) {
                // خطای گذرا (قطعی شبکه/۵xx) در دور بعد دوباره تلاش می‌شود؛
                // فقط از تلاش‌های هم‌زمانِ همین دور کنار گذاشته می‌شود.
                ai_log_error("{$provider} transient fail", [
                    'http_code' => (int)($result['http_code'] ?? 0),
                    'attempt'   => $attempt + 1,
                ]);
                $debug['attempts'][] = $attemptDebug;
                continue;
            }
            $debug['attempts'][] = $attemptDebug;
        }

        if ($attempt === 0) {
            usleep(400000);
        }
    }

    $debug['reason'] = 'all_providers_failed';
    ai_record_failure($feature, $debug);
    if (function_exists('notify_admin_event')) {
        try {
            notify_admin_event('ai_error', ['feature' => $feature !== '' ? $feature : 'دستیار هوشمند']);
        } catch (Throwable) {
        }
    }
    return ['parsed' => null, 'provider' => null, 'debug' => $debug];
}

/**
 * تبدیل پیام‌های سبک OpenAI (role/content) به بدنه‌ی درخواست Gemini.
 *
 * @param list<array{role:string,content:string}> $messages
 * @return array<string,mixed>
 */
function ai_gemini_body_from_messages(array $messages, float $temperature, bool $useSearch = false): array {
    $systemText = '';
    $contents   = [];
    foreach ($messages as $m) {
        $text = isset($m['content']) ? (string) $m['content'] : '';
        if ($text === '') {
            continue;
        }
        if (($m['role'] ?? '') === 'system') {
            $systemText .= ($systemText !== '' ? "\n\n" : '') . $text;
            continue;
        }
        $contents[] = [
            'role'  => ($m['role'] ?? '') === 'assistant' ? 'model' : 'user',
            'parts' => [['text' => $text]],
        ];
    }

    $generationConfig = [
        'temperature'     => $temperature,
        'maxOutputTokens' => 2048,
    ];
    // مدل‌های سبک ممکن است دستور JSON در پرامپت را نادیده بگیرند؛ خروجی JSON را
    // در سطح API اجبار می‌کنیم. در حالت جستجو (google_search) این گزینه اعمال نمی‌شود.
    if (!$useSearch) {
        $generationConfig['responseMimeType'] = 'application/json';
    }

    $body = [
        'contents'         => $contents,
        'generationConfig' => $generationConfig,
    ];
    if ($systemText !== '') {
        $body['systemInstruction'] = ['parts' => [['text' => $systemText]]];
    }
    if ($useSearch) {
        $body['tools'] = [['google_search' => new stdClass()]];
    }
    return $body;
}

/** استخراج متن از پاسخ Gemini. */
function ai_gemini_text_from_response(?array $body): string {
    if (!$body) {
        return '';
    }
    $parts = $body['candidates'][0]['content']['parts'] ?? null;
    if (!is_array($parts)) {
        return '';
    }
    $out = '';
    foreach ($parts as $p) {
        if (is_array($p) && isset($p['text'])) {
            $out .= (string) $p['text'];
        }
    }
    return trim($out);
}

/**
 * @return array{parsed:?array,provider:?string,rate_limited:bool,transient_fail:bool,http_code:int}
 */
function gemini_chat_completion_once(array $messages, float $temperature, bool $useSearch = false): array {
    if (!gemini_is_configured()) {
        return ['parsed' => null, 'provider' => null, 'rate_limited' => false, 'transient_fail' => false, 'http_code' => 0];
    }

    $model    = gemini_model_name();
    $url      = gemini_api_base_url() . '/v1beta/models/' . $model . ':generateContent';
    $payload  = ai_gemini_body_from_messages($messages, $temperature, $useSearch);

    $response = ai_http_chat_request(
        $url,
        ['x-goog-api-key: ' . GEMINI_API_KEY],
        $payload,
        'gemini'
    );
    $code = (int)($response['code'] ?? 0);
    $transientFail = $code === 0 || $code === 401 || $code === 403 || $code >= 500;

    if ($response['rate_limited']) {
        return ['parsed' => null, 'provider' => 'gemini', 'rate_limited' => true, 'transient_fail' => false, 'http_code' => $code];
    }
    if (!empty($response['model_not_found'])) {
        ai_log_error('gemini model not found: ' . $model);
        return ['parsed' => null, 'provider' => 'gemini', 'rate_limited' => false, 'transient_fail' => true, 'http_code' => $code];
    }
    if ($transientFail) {
        return ['parsed' => null, 'provider' => 'gemini', 'rate_limited' => false, 'transient_fail' => true, 'http_code' => $code];
    }

    $text = ai_gemini_text_from_response($response['body']);
    return [
        'parsed'         => ai_parse_completion_text(
            $text === '' ? null : ['choices' => [['message' => ['content' => $text]]]],
            'gemini'
        ),
        'provider'       => 'gemini',
        'rate_limited'   => false,
        'transient_fail' => false,
        'http_code'      => $code,
    ];
}

function ai_log_dir(): string {
    static $dir = null;
    if ($dir === null) {
        $base = defined('STORAGE_DIR') ? STORAGE_DIR : __DIR__ . '/../storage';
        $dir = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }
    return $dir;
}

function ai_log_error(string $message, ?array $context = null): void {
    try {
        $line = @date('[Y-m-d H:i:s]') . ' ' . trim($message);
        if ($context !== null) {
            $line .= ' | ' . @json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        @file_put_contents(ai_log_dir() . DIRECTORY_SEPARATOR . 'ai_errors.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    } catch (Throwable) {
    }
}

function ai_failures_file(): string {
    return ai_log_dir() . DIRECTORY_SEPARATOR . 'ai_failures.jsonl';
}

/**
 * تشخیص علت شکست هوش مصنوعی به زبان ساده برای نمایش در پنل مدیریت.
 *
 * @return array{summary:string,hint:string}
 */
function ai_failure_diagnose(array $debug): array {
    $reason   = (string) ($debug['reason'] ?? '');
    $attempts = is_array($debug['attempts'] ?? null) ? $debug['attempts'] : [];
    $proxy    = !empty($debug['proxy_configured']);

    if ($reason === 'no_providers_configured') {
        return [
            'summary' => 'هیچ سرویس هوش مصنوعی فعالی تنظیم نشده است.',
            'hint'    => 'کلید GEMINI_API_KEY تعریف نشده یا خالی است.',
        ];
    }

    $httpCodes = [];
    $anyAttempt = false;
    foreach ($attempts as $a) {
        if (!empty($a['skipped'])) {
            continue;
        }
        $anyAttempt = true;
        $httpCodes[] = (int) ($a['http_code'] ?? 0);
    }

    if (!$anyAttempt && $attempts) {
        return [
            'summary' => 'همه سرویس‌ها موقتاً در حالت محدودیت نرخ بودند.',
            'hint'    => 'سهمیه درخواست‌ها اخیراً پر شده و سیستم موقتاً سرویس را کنار گذاشته است؛ کمی بعد دوباره تلاش می‌شود.',
        ];
    }

    if (in_array(429, $httpCodes, true)) {
        return [
            'summary' => 'سهمیه یا نرخ درخواست هوش مصنوعی پر شده است (خطای 429).',
            'hint'    => 'سهمیه سرویس تمام شده یا تعداد درخواست‌ها زیاد است؛ کمی صبر کنید یا سهمیه را افزایش دهید.',
        ];
    }
    if (array_intersect([401, 403], $httpCodes)) {
        return [
            'summary' => 'کلید API نامعتبر است یا دسترسی رد شد (خطای 401/403).',
            'hint'    => 'مقدار GEMINI_API_KEY را بررسی کنید.',
        ];
    }
    if (in_array(404, $httpCodes, true)) {
        return [
            'summary' => 'نام مدل درخواستی یافت نشد (خطای 404).',
            'hint'    => 'مقدار GEMINI_MODEL را بررسی کنید.',
        ];
    }
    if ($httpCodes && max($httpCodes) >= 500) {
        return [
            'summary' => 'سرور هوش مصنوعی دچار خطای داخلی شده است (خطای 5xx).',
            'hint'    => 'این خطا معمولاً موقت است و در تلاش بعدی حل می‌شود.',
        ];
    }
    if (in_array(0, $httpCodes, true)) {
        $hint = 'مشکل شبکه، تحریم/فیلترینگ یا نبود دسترسی سرور به سرور هوش مصنوعی است.';
        if (!$proxy) {
            $hint .= ' اگر سرور به گوگل دسترسی ندارد، مقدار AI_PROXY_URL (واسط) را تنظیم کنید.';
        }
        return ['summary' => 'اتصال به سرور هوش مصنوعی برقرار نشد.', 'hint' => $hint];
    }
    if (in_array(200, $httpCodes, true)) {
        return [
            'summary' => 'پاسخ هوش مصنوعی دریافت شد اما قابل‌خواندن نبود.',
            'hint'    => 'مدل خروجی معتبری برنگردانده است؛ احتمالاً به‌خاطر محدودیت خود مدل رخ می‌دهد.',
        ];
    }

    return [
        'summary' => 'همه تلاش‌ها برای دریافت پاسخ هوش مصنوعی ناموفق بود.',
        'hint'    => 'جزئیات تلاش‌ها را در ستون «جزئیات» ببینید.',
    ];
}

/** ثبت ساختاریافتهٔ یک شکست هوش مصنوعی برای نمایش در پنل مدیریت. */
function ai_record_failure(string $feature, array $debug): void {
    try {
        $diag  = ai_failure_diagnose($debug);
        $entry = [
            'time'      => time(),
            'feature'   => $feature !== '' ? $feature : 'دستیار هوشمند',
            'reason'    => (string) ($debug['reason'] ?? ''),
            'summary'   => $diag['summary'],
            'hint'      => $diag['hint'],
            'proxy'     => !empty($debug['proxy_configured']),
            'providers' => array_values(array_map('strval', (array) ($debug['providers_available'] ?? []))),
            'attempts'  => array_slice(array_values((array) ($debug['attempts'] ?? [])), 0, 10),
        ];
        @file_put_contents(
            ai_failures_file(),
            json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    } catch (Throwable) {
    }
}

/**
 * آخرین شکست‌های هوش مصنوعی (جدیدترین اول).
 *
 * @return list<array<string,mixed>>
 */
function ai_failures_read(int $limit = 100): array {
    $file = ai_failures_file();
    if (!is_readable($file)) {
        return [];
    }
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $lines = array_slice($lines, -max(1, $limit));
    $out   = [];
    foreach (array_reverse($lines) as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $out[] = $decoded;
        }
    }
    return $out;
}

function ai_failures_clear(): bool {
    $file = ai_failures_file();
    if (!is_file($file)) {
        return true;
    }
    return @file_put_contents($file, '', LOCK_EX) !== false;
}

/** @return array{body:?array,code:int,rate_limited:bool,model_not_found:bool,raw?:?string} */
function ai_http_chat_request(string $url, array $headers, array $payload, string $provider = 'unknown', int $timeoutSec = 0): array {
    if ($timeoutSec <= 0) {
        $timeoutSec = 15;
    }
    $ch = curl_init($url);
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0 Safari/537.36';
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge(
            ['Content-Type: application/json', 'User-Agent: ' . $ua, 'Accept: application/json'],
            $headers
        ),
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => $timeoutSec,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSec),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_ENCODING       => '',
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_DNS_CACHE_TIMEOUT => 3600,
        CURLOPT_TCP_FASTOPEN   => true,
    ]);
    if (defined('AI_PROXY_URL') && AI_PROXY_URL !== '' && $provider !== 'local') {
        curl_setopt($ch, CURLOPT_PROXY, AI_PROXY_URL);
        if (defined('AI_PROXY_AUTH') && AI_PROXY_AUTH !== '') {
            curl_setopt($ch, CURLOPT_PROXYUSERPWD, AI_PROXY_AUTH);
        }
    }

    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_errno($ch);
    $dns  = curl_getinfo($ch, CURLINFO_NAMELOOKUP_TIME);
    $conn = curl_getinfo($ch, CURLINFO_CONNECT_TIME);
    curl_close($ch);

    if ($raw === false) {
        ai_log_error("{$provider} curl failed", [
            'error' => $err,
            'dns_time' => $dns,
            'connect_time' => $conn,
        ]);
        return ['body' => null, 'code' => 0, 'rate_limited' => false, 'model_not_found' => false, 'raw' => null];
    }

    $body = json_decode($raw, true);
    $rawLower = strtolower((string)$raw);

    // ۴۰۳ تنها وقتی «محدودیت نرخ» شمرده می‌شود که بدنهٔ JSON صریحاً به نرخ/سهمیه اشاره کند.
    // صفحهٔ HTML گوگل (مثل خطای تحریم) شامل عبارت generateContent است و کلمهٔ rate را دارد؛
    // نباید سبب تشخیص اشتباه لیمیت شود.
    $quotaHit = false;
    if (is_array($body)) {
        foreach (['resource_exhausted', 'rate limit', 'rate_limit', 'too many requests', 'quota', 'rate exceeded'] as $marker) {
            if (str_contains($rawLower, $marker)) {
                $quotaHit = true;
                break;
            }
        }
    }
    $rateLimited = $code === 429 || ($code === 403 && $quotaHit);
    $modelNotFound = ($code === 404 || $code === 400)
        && $rawLower !== ''
        && (str_contains($rawLower, 'model_not_found') || str_contains($rawLower, 'does not exist') || str_contains($rawLower, 'not found'));

    if ($code >= 400 && !$rateLimited && !$modelNotFound) {
        ai_log_error("{$provider} HTTP {$code}", ['bytes' => strlen((string)$raw)]);
    }

    return [
        'body'            => is_array($body) ? $body : null,
        'code'            => $code,
        'rate_limited'    => $rateLimited,
        'model_not_found' => $modelNotFound,
        'raw'             => is_string($raw) ? $raw : null,
    ];
}

function ai_parse_completion_text(?array $body, ?string $provider = null): ?array {
    if (!$body) {
        return null;
    }

    $text = trim($body['choices'][0]['message']['content'] ?? '');
    if ($text === '') {
        ai_log_error("{$provider} empty completion", ['body_keys' => array_keys($body)]);
        return null;
    }

    $parsed = json_decode($text, true);
    if (!is_array($parsed) && preg_match('/\{[\s\S]*\}/', $text, $m)) {
        $parsed = json_decode($m[0], true);
    }
    if (!is_array($parsed)) {
        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
        if ($cleaned !== $text) {
            $parsed = json_decode($cleaned, true);
        }
    }
    if (!is_array($parsed)) {
        $braces = [strpos($text, '{'), strrpos($text, '}')];
        if ($braces[0] !== false && $braces[1] !== false && $braces[1] > $braces[0]) {
            $slice = substr($text, $braces[0], $braces[1] - $braces[0] + 1);
            $parsed = json_decode($slice, true);
        }
    }

    if (!is_array($parsed)) {
        ai_log_error("{$provider} cannot parse JSON from completion", ['bytes' => strlen($text)]);
        return null;
    }

    $normalize = function (&$val) use (&$normalize): void {
        if (is_array($val)) {
            foreach ($val as &$v) {
                $normalize($v);
            }
            unset($v);
            return;
        }
        if (is_string($val) && $val !== '' && preg_match('/[۰-۹\d,]/', $val) && !preg_match('/[a-zA-Z]/', $val)) {
            $tmp = str_replace(['٬', '،', ',', ' ', "\xc2\xa0"], '', $val);
            $tmp = strtr($tmp, '۰۱۲۳۴۵۶۷۸۹', '0123456789');
            $tmp = strtr($tmp, '٠١٢٣٤٥٦٧٨٩', '0123456789');
            if ($tmp !== '' && preg_match('/^-?\d+(?:\.\d+)?$/', $tmp)) {
                $val = str_contains($tmp, '.') ? (float)$tmp : (int)$tmp;
            }
        }
    };
    $normalize($parsed);

    return $parsed;
}

function ai_call(string $mode, array $payload, ?float $temperature = null): array {
    $userContent = json_encode(array_merge(['mode' => $mode], $payload), JSON_UNESCAPED_UNICODE);

    $messages = [
        ['role' => 'system', 'content' => ai_system_prompt()],
        ['role' => 'user', 'content' => $userContent],
    ];

    if ($temperature === null) {
        $temperature = $mode === 'pricing' || $mode === 'matching' ? 0.10 : 0.25;
    }

    $featureLabels = [
        'pricing'          => 'تخمین قیمت',
        'matching'         => 'تطبیق معاوضه',
        'swap_suggestions' => 'پیشنهاد معاوضه',
        'need_search'      => 'جستجوی نیاز',
    ];

    return ai_chat_completion($messages, $temperature, $mode === 'pricing', $featureLabels[$mode] ?? 'دستیار هوشمند');
}

function ai_parse_json_response(?array $parsed): ?array {
    if (!$parsed) {
        return null;
    }
    if (($parsed['type'] ?? '') === 'error') {
        return null;
    }
    if (!empty($parsed['message']) && empty($parsed['type'])) {
        $parsed['type'] = 'chat';
    }
    if (in_array($parsed['type'] ?? '', ['response', 'assistant'], true) && !empty($parsed['message'])) {
        $parsed['type'] = 'chat';
    }
    return $parsed;
}

/** @return list<array<string,mixed>> */
function ai_client_providers(): array {
    if (!gemini_is_configured()) {
        return [];
    }
    $model = gemini_model_name();
    return [[
        'id'            => 'gemini',
        'api'           => 'gemini',
        'url'           => gemini_api_base_url() . '/v1beta/models/' . $model . ':generateContent',
        'model'         => $model,
        'google_search' => false,
        'headers'       => [
            'x-goog-api-key' => GEMINI_API_KEY,
        ],
    ]];
}

/**
 * اعلان ابزار «کوئری دیتابیس بازار» برای function calling هوش مصنوعی.
 * AI می‌تواند هنگام تخمین، داده‌ی مرجع تازه را مستقیماً از market_comps بخواند.
 *
 * @return array<string,mixed>
 */
function ai_pricing_market_tool(): array {
    return [
        'name'        => 'query_market_data',
        'description' => 'Search Swapin internal market database (market_comps) for comparable used-item listings. '
            . 'Returns price statistics and sample ads for a product group, filtered by keywords, city, price range and recency. '
            . 'Call this to fetch real comparable prices before estimating when the provided internal hints are missing, thin, or look stale.',
        'parameters'  => [
            'type'       => 'object',
            'properties' => [
                'query'          => [
                    'type'        => 'string',
                    'description' => 'Product search keywords: brand + model + key specs, e.g. "iphone 14 pro max 256" or "پژو ۲۰۶ تیپ ۲".',
                ],
                'category_group' => [
                    'type'        => 'string',
                    'description' => 'One of: mobile-phones, cars, real-estate. Optional; auto-detected from query if omitted.',
                ],
                'city'           => [
                    'type'        => 'string',
                    'description' => 'Persian city name such as "تهران". Optional.',
                ],
                'min_price'      => ['type' => 'integer', 'description' => 'Minimum price in Toman. Optional.'],
                'max_price'      => ['type' => 'integer', 'description' => 'Maximum price in Toman. Optional.'],
                'max_age_days'   => [
                    'type'        => 'integer',
                    'description' => 'Only include ads posted within the last N days. Default 120.',
                ],
                'limit'          => [
                    'type'        => 'integer',
                    'description' => 'Maximum number of samples to return (1-40). Default 15.',
                ],
            ],
            'required'   => ['query'],
        ],
    ];
}

/**
 * Pricing providers: Gemini با تلاش اول Google Search grounding و در صورت
 * شکست (مثلاً اتمام سهمیه/۴۲۹) تلاش دوم بدون grounding بر پایه‌ی داده‌ی داخلی.
 *
 * @param list<array{role:string,content:string}> $geminiMessages
 * @return list<array<string,mixed>>
 */
function ai_pricing_client_providers(array $geminiMessages = []): array {
    if (!gemini_is_configured()) {
        return [];
    }
    $model = gemini_model_name();
    $base  = [
        'id'            => 'gemini',
        'api'           => 'gemini',
        'url'           => gemini_api_base_url() . '/v1beta/models/' . $model . ':generateContent',
        'model'         => $model,
        'messages'      => $geminiMessages,
        'headers'       => [
            'x-goog-api-key' => GEMINI_API_KEY,
        ],
    ];
    $tools = [ai_pricing_market_tool()];
    return [
        // ۱) جست‌وجوی وب + ابزار کوئری دیتابیس بازار
        ['id' => 'gemini-tools-search', 'google_search' => true,  'tools' => $tools] + $base,
        // ۲) فقط ابزار کوئری دیتابیس (اگر ترکیب جست‌وجو+ابزار پشتیبانی نشد)
        ['id' => 'gemini-tools',        'google_search' => false, 'tools' => $tools] + $base,
        // ۳) پشتیبان بدون ابزار (رفتار پیشین)
        ['id' => 'gemini',              'google_search' => false] + $base,
    ];
}

/** @return list<array{role:string,content:string}> */
function ai_chat_build_messages(string $userMessage, array $history = [], ?array $user = null): array {
    $history = array_slice($history, -10);
    $messages = [
        ['role' => 'system', 'content' => ai_system_prompt()],
    ];

    foreach ($history as $turn) {
        if (!is_array($turn)) continue;
        $role = ($turn['role'] ?? '') === 'user' ? 'user' : 'assistant';
        $content = trim((string)($turn['content'] ?? ''));
        if ($content === '') continue;
        if ($role === 'assistant') {
            $messages[] = ['role' => 'assistant', 'content' => json_encode(['type' => 'chat', 'message' => $content], JSON_UNESCAPED_UNICODE)];
        } else {
            $messages[] = ['role' => 'user', 'content' => json_encode(['mode' => 'chat', 'message' => $content], JSON_UNESCAPED_UNICODE)];
        }
    }

    $messages[] = ['role' => 'user', 'content' => json_encode([
        'mode'    => 'chat',
        'message' => $userMessage,
        'user'    => $user ? ['name' => $user['name']] : null,
    ], JSON_UNESCAPED_UNICODE)];

    return $messages;
}

/**
 * Messages for AI listing text polishing (title / description rewrite).
 *
 * @return list<array{role:string,content:string}>
 */
function ai_improve_text_build_messages(
    string $field,
    string $text,
    string $contextTitle = '',
    string $categoryLabel = '',
    string $condition = 'good'
): array {
    $system = implode("\n", [
        'You are a Persian copywriting assistant for Swapin (سواَپین), an Iranian barter marketplace.',
        'Rewrite the user listing text to be clearer, more attractive and complete, keeping the exact same meaning and facts.',
        'Rules:',
        '- Output ONLY valid JSON, no markdown.',
        '- Never invent specs, brands, numbers or condition details that are not present in the input.',
        '- Keep it in Persian. For a title: one line, at most 70 characters, no emojis.',
        '- For a description: 2 to 4 short, honest sentences, no exaggeration.',
        '- Response schema: {"type":"rewrite","text":"..."}',
    ]);

    $payload = [
        'mode'  => 'rewrite',
        'field' => $field,
        'text'  => $text,
    ];
    if ($contextTitle !== '') {
        $payload['title_context'] = $contextTitle;
    }
    if ($categoryLabel !== '') {
        $payload['category'] = $categoryLabel;
    }
    if ($condition !== '') {
        $payload['condition'] = $condition;
    }

    return [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => json_encode($payload, JSON_UNESCAPED_UNICODE)],
    ];
}

/**
 * Messages for AI detail extraction: reads the listing title/description and fills
 * the subcategory detail fields ONLY when the values are clearly present in the text.
 *
 * @param list<array<string,mixed>> $fields فیلدهای جزئیات زیردسته (خروجی category_detail_fields)
 * @return list<array{role:string,content:string}>
 */
function ai_fill_details_build_messages(
    string $title,
    string $description,
    string $categoryLabel,
    string $subcategoryLabel,
    array $fields
): array {
    $fieldSpec = [];
    foreach ($fields as $f) {
        $key = (string)($f['key'] ?? '');
        if ($key === '') {
            continue;
        }
        $spec = [
            'key'   => $key,
            'label' => (string)($f['label'] ?? $key),
            'type'  => (string)($f['type'] ?? 'text'),
        ];
        if (($f['type'] ?? '') === 'select' && !empty($f['options']) && is_array($f['options'])) {
            $spec['options'] = array_values(array_map('strval', array_keys($f['options'])));
        }
        $fieldSpec[] = $spec;
    }

    $system = implode("\n", [
        'You are a Persian data-extraction assistant for Swapin (سواَپین), an Iranian barter marketplace.',
        'Read the listing title and description and fill the given detail fields ONLY when the value is explicitly stated or clearly implied.',
        'Rules:',
        '- Use ONLY the field keys listed in the "fields" array; never invent new keys.',
        '- For a field of type "select", output the exact option key from that field\'s allowed options; NEVER output the human label.',
        '- For a numeric field, output digits only (no units, no Persian words).',
        '- If a value is missing, ambiguous or not present in the text, OMIT that key entirely. Never guess.',
        '- Do not translate or rewrite text values; keep them exactly as written.',
        '- Output ONLY valid JSON, no markdown.',
        '- Response schema: {"type":"details","fields":{"<key>":"<value>"}}',
    ]);

    $payload = [
        'mode'        => 'extract_details',
        'title'       => $title,
        'description' => $description,
    ];
    if ($categoryLabel !== '') {
        $payload['category'] = $categoryLabel;
    }
    if ($subcategoryLabel !== '') {
        $payload['subcategory'] = $subcategoryLabel;
    }
    $payload['fields'] = $fieldSpec;

    return [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => json_encode($payload, JSON_UNESCAPED_UNICODE)],
    ];
}

function ai_chat_respond(string $userMessage, array $history = [], ?array $user = null): array {
    $messages = ai_chat_build_messages($userMessage, $history, $user);

    $result = ai_chat_completion($messages, 0.35, false, 'دستیار هوشمند');
    $parsed = ai_parse_json_response($result['parsed']);
    $debug  = $result['debug'] ?? [];

    if ($parsed && !empty($parsed['message'])) {
        $type = $parsed['type'] ?? 'chat';
        if ($type === 'chat' || $type === 'response') {
            $debug['parsed_ok'] = true;
            $debug['parsed_type'] = $type;
            return [
                'message'  => trim((string) $parsed['message']),
                'provider' => $result['provider'],
                'debug'    => $debug,
                'fallback' => false,
            ];
        }
        $debug['parsed_ignored_type'] = $type;
    } else {
        $debug['parsed_ok'] = false;
        $debug['parsed_raw'] = $result['parsed'];
    }

    $debug['fallback_used'] = true;
    return [
        'message'  => ai_chat_fallback($userMessage),
        'provider' => null,
        'debug'    => $debug,
        'fallback' => true,
    ];
}

function ai_chat_fallback(string $userMessage): string {
    $t = mb_strtolower($userMessage);
    if (str_contains($t, 'قیمت') || str_contains($t, 'ارزش') || str_contains($t, 'چقدر') || str_contains($t, 'تخمین')) {
        return 'فرم ارزش‌گذاری سریع در کنار همین پنجره چت در دسترس است — مشخصات کالای خود را وارد کنید تا دستیار سواَپین قیمت تقریبی را بر اساس آگهی‌های مشابه بازار داخلی محاسبه کند.';
    }
    if (str_contains($t, 'معاوضه') || str_contains($t, 'تعویض')) {
        return 'برای یافتن معاوضه مناسب، از فیلترهای صفحه اصلی و بخش پیشنهادهای داشبورد استفاده کنید.';
    }
    return 'سؤال شما دریافت شد. لطفاً کمی بعد دوباره تلاش کنید یا از بخش ثبت کالا و راهنما کمک بگیرید.';
}

function ai_fetch_similar_listings(int $categoryId, int $limit = 10): array {
    if ($categoryId <= 0) {
        return [];
    }
    return DB::fetchAll(
        'SELECT l.id, l.title, l.condition, l.estimated_value, l.want_in_return,
                c.name AS category_name, c.slug AS category_slug
         FROM listings l
         JOIN categories c ON c.id = l.category_id
         WHERE l.category_id = ? AND l.status = "active" AND l.review_status = "approved" AND l.estimated_value > 0
         ORDER BY l.created_at DESC
         LIMIT ?',
        [$categoryId, $limit]
    );
}

function ai_category_stats(int $categoryId): array {
    if ($categoryId <= 0) {
        return [
            'total_listings' => 0,
            'avg_value'      => 0.0,
            'median_value'   => 0.0,
            'p25'            => 0.0,
            'p75'            => 0.0,
        ];
    }
    $row = DB::fetch(
        'SELECT
            COUNT(*) AS total_listings,
            AVG(estimated_value) AS avg_value,
            CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(GROUP_CONCAT(estimated_value ORDER BY estimated_value SEPARATOR \',\'), \',\', 1 + FLOOR(COUNT(*) * 0.25)), \',\', -1) AS DECIMAL(18,2)) AS p25,
            CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(GROUP_CONCAT(estimated_value ORDER BY estimated_value SEPARATOR \',\'), \',\', 1 + FLOOR(COUNT(*) * 0.50)), \',\', -1) AS DECIMAL(18,2)) AS median_value,
            CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(GROUP_CONCAT(estimated_value ORDER BY estimated_value SEPARATOR \',\'), \',\', 1 + FLOOR(COUNT(*) * 0.75)), \',\', -1) AS DECIMAL(18,2)) AS p75
         FROM listings
         WHERE category_id = ? AND status = "active" AND review_status = "approved" AND estimated_value > 0',
        [$categoryId]
    );
    if (!$row) {
        return [
            'total_listings' => 0,
            'avg_value'      => 0.0,
            'median_value'   => 0.0,
            'p25'            => 0.0,
            'p75'            => 0.0,
        ];
    }
    return [
        'total_listings' => (int) ($row['total_listings'] ?? 0),
        'avg_value'      => (float) ($row['avg_value'] ?? 0),
        'median_value'   => (float) ($row['median_value'] ?? 0),
        'p25'            => (float) ($row['p25'] ?? 0),
        'p75'            => (float) ($row['p75'] ?? 0),
    ];
}

function ai_demand_level(int $categoryId): string {
    if ($categoryId <= 0) return 'medium';
    $count = (int)(DB::fetch(
        'SELECT COUNT(*) AS c FROM listings WHERE category_id = ? AND status = "active" AND review_status = "approved" AND created_at > DATE_SUB(NOW(), INTERVAL 30 DAY)',
        [$categoryId]
    )['c'] ?? 0);
    if ($count >= 20) return 'high';
    if ($count >= 5) return 'medium';
    return 'low';
}

function ai_provider_label(?string $provider): string {
    return match ($provider) {
        'gemini'     => 'Gemini',
        default      => 'AI',
    };
}

/**
 * Context بازار مرجع (دیوار) برای پرامپت قیمت — بارگذاری تنبل ماژول بازار.
 *
 * @param array<string,mixed> $listing
 * @return array<string,mixed> آرایه‌ی خالی اگر دسته در سه‌گانه نبود یا داده نبود.
 */
function ai_market_context(array $listing): array {
    static $cache = [];
    $key = md5(
        (string) ($listing['title'] ?? '') . '|'
        . (string) ($listing['description'] ?? '') . '|'
        . (string) ($listing['city'] ?? '') . '|'
        . (string) ($listing['category_label'] ?? '')
    );
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $dbFile  = __DIR__ . '/market/db.php';
    $retFile = __DIR__ . '/market/retriever.php';
    if (is_file($dbFile)) {
        require_once $dbFile;
    }
    if (is_file($retFile)) {
        require_once $retFile;
    }
    if (!function_exists('market_relevant_comps')) {
        return $cache[$key] = [];
    }
    try {
        return $cache[$key] = market_relevant_comps($listing);
    } catch (Throwable $e) {
        return $cache[$key] = [];
    }
}

/**
 * حافظه‌ی آموخته‌شده‌ی AI برای دامنه‌ی آگهی — بارگذاری تنبل ماژول حافظه.
 *
 * @param array<string,mixed> $listing
 * @return array<string,mixed> آرایه‌ی خالی اگر حافظه‌ای برای دامنه موجود نبود.
 */
function ai_memory_context(array $listing): array {
    static $cache = [];
    $key = md5(
        (string) ($listing['title'] ?? '') . '|'
        . mb_substr((string) ($listing['description'] ?? ''), 0, 140) . '|'
        . (string) ($listing['category_label'] ?? '')
    );
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $file = __DIR__ . '/market/ai_memory.php';
    if (is_file($file)) {
        require_once $file;
    }
    if (!function_exists('ai_memory_get') || !function_exists('ai_memory_scope_for_listing')) {
        return $cache[$key] = [];
    }

    try {
        $scope    = ai_memory_scope_for_listing($listing);
        $mem      = ai_memory_get($scope);
        if (!$mem) {
            return $cache[$key] = [];
        }
        $summary  = trim((string) ($mem['summary'] ?? ''));
        $insights = is_array($mem['insights'] ?? null) ? $mem['insights'] : [];
        if ($summary === '' && $insights === []) {
            return $cache[$key] = [];
        }
        return $cache[$key] = [
            'scope'    => $scope,
            'label'    => function_exists('ai_memory_scope_label') ? ai_memory_scope_label($scope) : $scope,
            'summary'  => mb_substr($summary, 0, 700),
            'insights' => array_slice($insights, 0, 8),
            'samples'  => (int) ($mem['sample_count'] ?? 0),
        ];
    } catch (Throwable $e) {
        return $cache[$key] = [];
    }
}

/**
 * ثبت یک تخمین واقعی در لاگ حافظه (مصرف‌کننده: api/ai_estimate_log.php).
 *
 * @param array<string,mixed> $listing
 * @param array<string,mixed> $result {value,range_low,range_high,confidence,ai_source}
 */
function ai_estimate_log(array $listing, array $result, ?int $userId = null): bool {
    $file = __DIR__ . '/market/ai_memory.php';
    if (is_file($file)) {
        require_once $file;
    }
    if (!function_exists('ai_memory_log_insert')) {
        return false;
    }

    try {
        $market = ai_market_context($listing);
        $logId  = ai_memory_log_insert([
            'scope'          => function_exists('ai_memory_scope_for_listing') ? ai_memory_scope_for_listing($listing) : 'general',
            'category_id'    => (int) ($listing['category_id'] ?? 0),
            'category_label' => (string) ($listing['category_label'] ?? ''),
            'title'          => (string) ($listing['title'] ?? ''),
            'description'    => (string) ($listing['description'] ?? ''),
            'condition'      => (string) ($listing['condition'] ?? ''),
            'city'           => (string) ($listing['city'] ?? ''),
            'est_value'      => (int) ($result['value'] ?? 0),
            'est_low'        => (int) ($result['range_low'] ?? 0),
            'est_high'       => (int) ($result['range_high'] ?? 0),
            'confidence'     => (int) ($result['confidence'] ?? 0),
            'ai_source'      => (string) ($result['ai_source'] ?? ''),
            'market_group'   => (string) ($market['group'] ?? ''),
            'market_count'   => (int) ($market['count'] ?? 0),
            'market_stats'   => is_array($market['stats'] ?? null) ? $market['stats'] : null,
            'user_id'        => $userId,
        ]);
        return $logId !== null;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Build pricing mode payload (listing only) for LLM.
 *
 * هیچ داده‌ی بازار/حافظه‌ای سمت سرور پیش‌واکشی نمی‌شود؛ خودِ هوش مصنوعی با ابزار
 * query_market_data داده را اول از دیتابیس بازار سواَپین (swaapin_market) می‌خواند.
 *
 * @return array{listing:array,context:array}
 */
function ai_pricing_build_payload(array $listing, array $similarItems = []): array {
    $titleRaw       = trim((string)($listing['title'] ?? ''));
    $descriptionRaw = trim((string)($listing['description'] ?? ''));
    $categoryLabel  = (string) ($listing['category_label'] ?? $listing['category'] ?? '');

    // تشخیص دسته از عنوان و توضیحات برای وقتی که کاربر/کلاینت دسته‌ی معتبری نفرستاده است.
    $retFile = __DIR__ . '/market/retriever.php';
    if (!function_exists('market_detect_group') && is_readable($retFile)) {
        require_once $retFile;
    }
    $groupHint = function_exists('market_detect_group')
        ? (string) market_detect_group($titleRaw . ' ' . $descriptionRaw)
        : '';
    if (($categoryLabel === '' || $categoryLabel === 'عمومی')
        && $groupHint !== '' && function_exists('market_group_label')) {
        $categoryLabel = (string) market_group_label($groupHint);
    }

    $titleShort       = mb_substr($titleRaw, 0, 120);
    $descriptionShort = trim(preg_replace('/\s+/', ' ', $descriptionRaw));
    if (mb_strlen($descriptionShort) > 220) {
        $descriptionShort = mb_substr($descriptionShort, 0, 220) . '...';
    }

    $context = [
        'demand' => (string)($listing['demand_level'] ?? 'medium'),
        'unit'   => (string)CREDIT_UNIT,
    ];
    if ($groupHint !== '') {
        $context['category_group_hint'] = $groupHint;
    }

    $listingOut = [
        'title'       => $titleShort,
        'description' => $descriptionShort,
        'category'    => mb_substr($categoryLabel, 0, 80),
        'condition'   => (string)($listing['condition'] ?? 'good'),
    ];

    $subcategoryLabel = trim((string)($listing['subcategory_label'] ?? $listing['subcategory'] ?? ''));
    if ($subcategoryLabel !== '') {
        $listingOut['subcategory'] = mb_substr($subcategoryLabel, 0, 80);
    }

    $details = $listing['details'] ?? [];
    if (is_array($details) && !empty($details)) {
        $cleanDetails = [];
        foreach ($details as $k => $v) {
            $k = trim((string)$k);
            $v = trim((string)$v);
            if ($k !== '' && $v !== '') {
                $cleanDetails[mb_substr($k, 0, 40)] = mb_substr($v, 0, 80);
            }
        }
        if (!empty($cleanDetails)) {
            $listingOut['details'] = $cleanDetails;
        }
    }

    return [
        'listing' => $listingOut,
        'context' => $context,
    ];
}

/**
 * Chat messages for pricing — outer mode MUST be "pricing" (never wrap in chat).
 *
 * @return list<array{role:string,content:string}>
 */
function ai_pricing_build_messages(array $listing, array $similarItems = []): array {
    $payload = ai_pricing_build_payload($listing, $similarItems);
    return [
        ['role' => 'system', 'content' => ai_system_prompt()],
        ['role' => 'user', 'content' => json_encode(array_merge(['mode' => 'pricing'], $payload), JSON_UNESCAPED_UNICODE)],
    ];
}

/**
 * Messages for Gemini pricing — sواَپین's own market DB (swaapin_market) is the
 * first-priority source, fetched by the model itself via the query_market_data tool.
 *
 * @return list<array{role:string,content:string}>
 */
function ai_pricing_build_gemini_messages(array $listing, array $similarItems = []): array {
    $payload = ai_pricing_build_payload($listing, $similarItems);
    $system  = ai_pricing_system_prompt();
    if ($system === '') {
        $system = 'Estimate used-item Toman prices in Iran. FIRST query Swapin\'s own market database via the query_market_data tool, then use web/general knowledge only as secondary. JSON only.';
    }
    return [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => json_encode([
            'task'                 => 'estimate_used_item_price_iran',
            'listing'              => $payload['listing'],
            'internal_market_hint' => $payload['context'],
            'search_priority'      => ['swaapin_market', 'web'],
        ], JSON_UNESCAPED_UNICODE)],
    ];
}

/** @return array|null Normalized pricing result for API */
function ai_price_listing(array $listing, array $similarItems = []): ?array {
    $payload = ai_pricing_build_payload($listing, $similarItems);
    $titleShort = $payload['listing']['title'];
    $descriptionShort = $payload['listing']['description'];

    $result = ai_call('pricing', $payload);
    $parsed = ai_parse_json_response($result['parsed']);
    $provider = $result['provider'] ?? null;

    $hitWaf = !$parsed && !$provider && ($result['parsed'] === null);
    if ($hitWaf) {
        $miniPayload = [
            'listing' => [
                'title'       => $titleShort,
                'description' => $descriptionShort,
                'category'    => $payload['listing']['category'],
                'condition'   => $payload['listing']['condition'],
            ],
            'context' => [
                'demand' => $payload['context']['demand'] ?? 'medium',
                'unit'   => $payload['context']['unit'] ?? (string) CREDIT_UNIT,
                'stats'  => [
                    'n'   => $payload['context']['stats']['n'] ?? 0,
                    'avg' => $payload['context']['stats']['avg'] ?? 0,
                ],
            ],
        ];
        $retry = ai_call('pricing', $miniPayload);
        if (!empty($retry['parsed']) || !empty($retry['provider'])) {
            $result   = $retry;
            $parsed   = ai_parse_json_response($result['parsed']);
            $provider = $result['provider'] ?? null;
        } else {
            $microPayload = [
                'title'       => $titleShort,
                'description' => $descriptionShort,
                'category'    => $payload['listing']['category'],
                'condition'   => $payload['listing']['condition'],
            ];
            $retry2 = ai_call('pricing', $microPayload);
            if (!empty($retry2['parsed']) || !empty($retry2['provider'])) {
                $result   = $retry2;
                $parsed   = ai_parse_json_response($result['parsed']);
                $provider = $result['provider'] ?? null;
            }
        }
    }

    $isPricing = false;
    if ($parsed && is_array($parsed)) {
        $type = (string) ($parsed['type'] ?? '');
        $hasRange = isset($parsed['value_range'])
            || (isset($parsed['min']) && isset($parsed['max']))
            || isset($parsed['estimated_value'])
            || isset($parsed['value']);
        if ($type === 'pricing' || $type === 'price_estimation' || $type === 'valuation' || $type === 'estimate') {
            $isPricing = true;
        } elseif ($hasRange && !empty($type) && $type !== 'error' && $type !== 'chat') {
            $isPricing = true;
        } elseif ($hasRange && empty($type)) {
            $isPricing = true;
        }
    }

    if (!$parsed || !$isPricing) {
        ai_log_error('pricing_fallback', [
            'result_parsed_null' => $result['parsed'] === null,
            'result_parsed_type' => is_array($result['parsed']) ? ($result['parsed']['type'] ?? '?') : 'not_array',
            'parsed_null' => $parsed === null,
            'parsed_type' => is_array($parsed) ? ($parsed['type'] ?? '?') : 'not_array',
            'provider' => $provider,
            'is_pricing_detected' => $isPricing,
            'parsed_snippet' => is_array($result['parsed'])
                ? mb_substr(json_encode($result['parsed'], JSON_UNESCAPED_UNICODE), 0, 800)
                : null,
        ]);
        return null;
    }

    $min = 0;
    $max = 0;
    if (isset($parsed['value_range']) && is_array($parsed['value_range'])) {
        $min = (int) ($parsed['value_range']['min'] ?? 0);
        $max = (int) ($parsed['value_range']['max'] ?? 0);
    }
    if ($min <= 0 && $max <= 0) {
        $min = (int) ($parsed['min'] ?? 0);
        $max = (int) ($parsed['max'] ?? 0);
    }
    if ($min <= 0 && $max <= 0) {
        $val = (int) ($parsed['estimated_value'] ?? $parsed['value'] ?? 0);
        if ($val > 0) {
            $min = (int) round($val * 0.88);
            $max = (int) round($val * 1.12);
        }
    }
    $confidence = (float) ($parsed['confidence'] ?? 0.55);
    $reason     = trim((string) ($parsed['reason'] ?? ''));

    if ($min <= 0 && $max <= 0) {
        ai_log_error('pricing_invalid_range', [
            'parsed' => $parsed,
            'provider' => $provider,
        ]);
        return null;
    }
    if ($min > $max) {
        [$min, $max] = [$max, $min];
    }
    if ($min <= 0) {
        $min = (int) max(500_000, round($max * 0.85));
    }
    if ($max <= 0) {
        $max = (int) min(500_000_000_000, round($min * 1.15));
    }

    $min = (int) max(500_000, round($min / 100_000) * 100_000);
    $max = (int) min(500_000_000_000, round($max / 100_000) * 100_000);
    if ($min > $max) {
        $min = (int) round($max * 0.88 / 100_000) * 100_000;
    }

    $inflationMul = 1.07;
    $weightedRaw  = (0.40 * $min + 0.60 * $max) * $inflationMul;
    $value        = (int) round($weightedRaw / 100_000) * 100_000;
    $uncertain  = $confidence < 0.6;
    $confidencePct = (int) round(max(0, min(1, $confidence)) * 100);

    $reasons = array_filter([$reason]);
    if ($uncertain) {
        $reasons[] = 'اطمینان پایین — محدوده تقریبی است؛ در صورت نیاز مقدار را دستی تنظیم کنید.';
    }
    if (!empty($similarItems)) {
        $reasons[] = 'مقایسه با ' . count($similarItems) . ' آگهی مشابه در همین دسته';
    }
    $marketInfo = is_array($payload['context']['market'] ?? null) ? $payload['context']['market'] : [];
    if (!empty($marketInfo['count'])) {
        $label = (string) ($marketInfo['group_label'] ?? '');
        $reasons[] = 'مقایسه با ' . (int) $marketInfo['count'] . ' آگهی مرجع بازار' . ($label !== '' ? ' (' . $label . ')' : '');
    }
    $memoryInfo = is_array($payload['context']['memory'] ?? null) ? $payload['context']['memory'] : [];
    if (!empty($memoryInfo['samples'])) {
        $label = (string) ($memoryInfo['label'] ?? '');
        $reasons[] = 'با تکیه بر حافظه‌ی ' . (int) $memoryInfo['samples'] . ' تخمین قبلی'
            . ($label !== '' ? ' در ' . $label : '');
    }

    return [
        'value'       => $value,
        'value_fmt'   => fmt_credit((float) $value),
        'range_low'   => $min,
        'range_high'  => $max,
        'range_fmt'   => fmt_credit((float) $min) . ' — ' . fmt_credit((float) $max),
        'confidence'  => $confidencePct,
        'uncertain'   => $uncertain,
        'reasons'     => array_values($reasons),
        'note'        => $uncertain
            ? 'ارزش‌گذاری با اطمینان پایین — پیشنهاد را راهنما در نظر بگیرید.'
            : 'ارزش‌گذاری هوشمند سواَپین بر اساس مشخصات و آگهی‌های مشابه.',
        'ai_source'   => $provider ?? 'ai',
    ];
}

function ai_price_listing_fallback(array $listing): array {
    $title       = $listing['title'] ?? '';
    $description = $listing['description'] ?? '';
    $condition   = $listing['condition'] ?? 'good';
    $categoryId  = (int) ($listing['category_id'] ?? 0);

    $condMul = ['new' => 1.07, 'like_new' => 0.95, 'good' => 0.82, 'fair' => 0.67, 'poor' => 0.52];
    $mul       = $condMul[$condition] ?? 0.82;
    $seed      = abs(crc32($title . $description . $condition));
    $seedBase  = 3_500_000 + ($seed % 42_000_000);

    $usedCatStats = false;
    if ($categoryId > 0) {
        $catStats = ai_category_stats($categoryId);
        if ($catStats['total_listings'] > 0 && $catStats['avg_value'] > 0) {
            $base = (int) round(0.7 * $catStats['avg_value'] + 0.3 * $seedBase);
            $usedCatStats = true;
        } else {
            $base = $seedBase;
        }
    } else {
        $base = $seedBase;
    }

    $value     = (int) round($base * $mul / 100_000) * 100_000;
    $value     = max(500_000, min($value, 500_000_000_000));
    $rangeLow  = (int) round($value * 0.88 / 100_000) * 100_000;
    $rangeHigh = (int) round($value * 1.12 / 100_000) * 100_000;

    $reasons = ['تخمین پشتیبان سیستم (دستیار در دسترس نبود)'];
    if ($usedCatStats) {
        $reasons[] = 'مبنای تخمین: میانگین دسته (ترکیب ۷۰٪ میانگین دسته + ۳۰٪ تخمین هش)';
    }

    return [
        'value'       => $value,
        'value_fmt'   => fmt_credit((float) $value),
        'range_low'   => $rangeLow,
        'range_high'  => $rangeHigh,
        'range_fmt'   => fmt_credit((float) $rangeLow) . ' — ' . fmt_credit((float) $rangeHigh),
        'confidence'  => 55,
        'uncertain'   => true,
        'reasons'     => $reasons,
        // 'note'        => 'اتصال دستیار هوشمند برقرار نشد — از تخمین داخلی استفاده شد.',
        'ai_source'   => 'fallback',
    ];
}

function ai_match_rule_reason(array $match): string {
    if (!empty($match['mutual'])) {
        return 'هر دو طرف دقیقاً آنچه طرف دیگر می‌خواهد را در «نیازمند» ذکر کرده‌اند.';
    }
    $score = (int) ($match['match_score'] ?? 0);
    if ($score >= 65) {
        return 'یک طرف نیاز طرف مقابل را پوشش می‌دهد — گزینه مناسب برای پیشنهاد معاوضه.';
    }
    return 'هم‌خوانی دسته یا کلیدواژه با «نیازمند» — پیشنهاد اولیه سیستم.';
}

function ai_match_listing_payload(array $row): array {
    return [
        'listing_id'      => (int) $row['id'],
        'title'           => $row['title'] ?? '',
        'description'     => mb_strimwidth($row['description'] ?? '', 0, 280, '…'),
        'category'        => category_label($row['cat_slug'] ?? '', $row['cat_name'] ?? ($row['category'] ?? '')),
        'condition'       => $row['condition'] ?? '',
        'wanted_item'     => $row['want_in_return'] ?? '',
        'estimated_value' => (float) ($row['estimated_value'] ?? 0),
    ];
}

/** @return array{user_listing:array,candidates:array}|null */
function ai_match_context(int $userId, ?int $listingId = null): ?array {
    $myListings = DB::fetchAll(
        'SELECT l.*, c.name AS cat_name, c.slug AS cat_slug, c.parent_id AS cat_parent_id
         FROM listings l
         JOIN categories c ON c.id = l.category_id
         WHERE l.user_id = ? AND l.status = "active"
           AND (l.review_status = "approved" OR l.review_status IS NULL)
         ORDER BY l.created_at DESC',
        [$userId]
    );
    if (empty($myListings)) {
        return null;
    }

    $userListing = null;
    if ($listingId) {
        foreach ($myListings as $l) {
            if ((int) $l['id'] === $listingId) {
                $userListing = $l;
                break;
            }
        }
    }
    $userListing ??= $myListings[0];

    $ruleMatches = find_swap_matches($userId, 30);
    $candidates  = [];
    foreach ($ruleMatches as $m) {
        if ((int) ($m['match_listing_id'] ?? 0) === (int) $userListing['id']) {
            $candidates[] = $m;
        }
    }

    // When a specific listing is selected, never mix in matches for other user listings.
    if (empty($candidates) && !$listingId) {
        $candidates = array_slice($ruleMatches, 0, 12);
    }

    return [
        'user_listing' => $userListing,
        'candidates'   => array_slice($candidates, 0, 18),
    ];
}

function ai_match_format_row(array $candidate, int $score, string $tradeType, string $reason, string $source): array {
    $need    = (int) ($candidate['score_need'] ?? 0);
    $cat     = (int) ($candidate['score_category'] ?? 0);
    $value   = (int) ($candidate['score_value'] ?? 0);
    $success = (int) ($candidate['score_success'] ?? 0);

    if ($need <= 0 && $cat <= 0 && $value <= 0 && $success <= 0 && !empty($candidate['match_listing_id'])) {
        $need    = (int) max(0, min(100, round($score * 0.9)));
        $cat     = (int) max(0, min(100, round($score * 0.85)));
        $value   = (int) max(0, min(100, round($score * 0.88)));
        $success = (int) max(0, min(100, round($score * 0.82)));
    }

    return [
        'listing_id'       => (int) $candidate['id'],
        'title'            => $candidate['title'] ?? '',
        'seller_name'      => $candidate['seller_name'] ?? '',
        'thumb'            => $candidate['thumb'] ?? null,
        'cat_name'         => $candidate['cat_name'] ?? '',
        'match_score'      => max(0, min(100, $score)),
        'trade_type'       => in_array($tradeType, ['direct', 'credit'], true) ? $tradeType : 'direct',
        'reason'           => $reason,
        'mutual'           => !empty($candidate['mutual']),
        'match_listing_id' => (int) ($candidate['match_listing_id'] ?? 0),
        'match_title'      => $candidate['match_title'] ?? '',
        'want_in_return'   => $candidate['want_in_return'] ?? '',
        'estimated_value'  => (float) ($candidate['estimated_value'] ?? 0),
        'ai_source'        => $source,
        'score_need'       => max(0, min(100, $need)),
        'score_category'   => max(0, min(100, $cat)),
        'score_value'      => max(0, min(100, $value)),
        'score_success'    => max(0, min(100, $success)),
    ];
}

function ai_match_from_rules(array $candidates, int $limit = 8): array {
    $out = [];
    foreach ($candidates as $c) {
        if ((int)($c['match_score'] ?? 0) < 40) {
            continue;
        }
        $tradeType = ($c['want_type'] ?? '') === 'credit' ? 'credit' : 'direct';
        $out[] = ai_match_format_row(
            $c,
            (int) ($c['match_score'] ?? 45),
            $tradeType,
            ai_match_rule_reason($c),
            'rules'
        );
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

function ai_match_rules_only(int $userId, ?int $listingId = null, int $limit = 8): array {
    $ctx = ai_match_context($userId, $listingId);
    if (!$ctx) {
        return ['matches' => [], 'user_listing' => null, 'source' => 'empty'];
    }

    return [
        'matches'      => ai_match_from_rules($ctx['candidates'], $limit),
        'user_listing' => ai_match_listing_payload($ctx['user_listing']),
        'source'       => 'rules',
    ];
}

/**
 * AI Matching Engine — ranks rule-filtered candidates via Gemini.
 *
 * @return array{matches:array,user_listing:array|null,source:string}
 */
function ai_match_listings(int $userId, ?int $listingId = null, int $limit = 8): array {
    $ctx = ai_match_context($userId, $listingId);
    if (!$ctx) {
        return ['matches' => [], 'user_listing' => null, 'source' => 'empty'];
    }

    $userListing = $ctx['user_listing'];
    $candidates  = $ctx['candidates'];

    if (empty($candidates)) {
        return [
            'matches'      => [],
            'user_listing' => ai_match_listing_payload($userListing),
            'source'       => 'empty',
        ];
    }

    if (!ai_is_configured()) {
        return [
            'matches'      => ai_match_from_rules($candidates, $limit),
            'user_listing' => ai_match_listing_payload($userListing),
            'source'       => 'rules',
        ];
    }

    $candidatePayload = array_map(static function ($c) {
        return array_merge(ai_match_listing_payload($c), [
            'rule_score'        => (int) ($c['match_score'] ?? 0),
            'mutual'            => !empty($c['mutual']),
            'four_pillars'      => [
                'needs_match_score'       => (int) ($c['score_need'] ?? 0),
                'category_match_score'    => (int) ($c['score_category'] ?? 0),
                'value_proximity_score'   => (int) ($c['score_value'] ?? 0),
                'success_probability'     => (int) ($c['score_success'] ?? 0),
            ],
            'seller_stats' => [
                'verified'         => (string) ($c['seller_verified'] ?? 'none'),
                'rating'           => (float) ($c['seller_rating'] ?? 0),
                'completed_trades' => (int) ($c['seller_completed_trades'] ?? 0),
            ],
            'weights_hint' => [
                'needs_match'   => 0.34,
                'value'         => 0.24,
                'category'      => 0.22,
                'success'       => 0.20,
            ],
        ]);
    }, $candidates);

    $payload = [
        'user_listing'       => ai_match_listing_payload($userListing),
        'candidate_listings' => $candidatePayload,
        'instruction'        => 'Rank candidates by weighted FOUR PILLAR score: needs_match*0.34 + value*0.24 + category*0.22 + success*0.20. For each match, return listing_id, score (0-100), trade_type (direct|credit), and a 1-line Persian reason mentioning the strongest pillars.',
    ];

    $result = ai_call('matching', $payload);
    $parsed = ai_parse_json_response($result['parsed']);
    $provider = $result['provider'] ?? 'ai';

    if (!$parsed || ($parsed['type'] ?? '') !== 'matching' || empty($parsed['matches'])) {
        return [
            'matches'      => ai_match_from_rules($candidates, $limit),
            'user_listing' => ai_match_listing_payload($userListing),
            'source'       => 'rules',
        ];
    }

    $byId = [];
    foreach ($candidates as $c) {
        $byId[(int) $c['id']] = $c;
    }

    $out    = [];
    $seen   = [];
    foreach ($parsed['matches'] as $item) {
        $lid = (int) ($item['listing_id'] ?? 0);
        if (!$lid || !isset($byId[$lid]) || isset($seen[$lid])) {
            continue;
        }
        $seen[$lid] = true;
        $c = $byId[$lid];
        $out[] = ai_match_format_row(
            $c,
            (int) ($item['score'] ?? $c['match_score'] ?? 50),
            (string) ($item['trade_type'] ?? 'direct'),
            trim((string) ($item['reason'] ?? '')) ?: ai_match_rule_reason($c),
            $provider
        );
        if (count($out) >= $limit) {
            break;
        }
    }

    if (count($out) < min(3, $limit)) {
        foreach ($candidates as $c) {
            $lid = (int) $c['id'];
            if (isset($seen[$lid])) {
                continue;
            }
            if ((int)($c['match_score'] ?? 0) < 40) {
                continue;
            }
            $seen[$lid] = true;
            $out[] = ai_match_format_row(
                $c,
                (int) ($c['match_score'] ?? 45),
                'direct',
                ai_match_rule_reason($c),
                'rules'
            );
            if (count($out) >= $limit) {
                break;
            }
        }
    }

    usort($out, fn($a, $b) => $b['match_score'] <=> $a['match_score']);

    return [
        'matches'      => $out,
        'user_listing' => ai_match_listing_payload($userListing),
        'source'       => $provider,
    ];
}

function ai_match_listings_cached(int $userId, ?int $listingId = null, bool $refresh = false, int $limit = 8): array {
    $cacheKey = $userId . ':' . ($listingId ?? 0);
    if (!isset($_SESSION['_ai_match_cache'])) {
        $_SESSION['_ai_match_cache'] = [];
    }

    $cached = $_SESSION['_ai_match_cache'][$cacheKey] ?? null;
    if (!$refresh && $cached && (time() - ($cached['at'] ?? 0)) < 900) {
        return $cached['data'];
    }

    if (!$refresh) {
        return ai_match_rules_only($userId, $listingId, $limit);
    }

    $data = ai_match_listings($userId, $listingId, $limit);
    $_SESSION['_ai_match_cache'][$cacheKey] = ['at' => time(), 'data' => $data];
    return $data;
}

function ai_match_clear_cache(int $userId): void {
    if (!isset($_SESSION['_ai_match_cache'])) {
        return;
    }
    foreach (array_keys($_SESSION['_ai_match_cache']) as $key) {
        if (str_starts_with($key, $userId . ':')) {
            unset($_SESSION['_ai_match_cache'][$key]);
        }
    }
}

function ai_source_is_ai(string $source): bool {
    return in_array($source, ['gemini', 'ai', 'assistant'], true);
}

/** Public-facing label — never expose provider names. */
function ai_public_mode(?string $internal): string {
    return ai_source_is_ai($internal ?? '') ? 'assistant' : 'system';
}

function ai_sanitize_pricing_for_client(array $result): array {
    unset($result['ai_source']);
    return $result;
}

function ai_sanitize_match_row_for_client(array $row): array {
    unset($row['ai_source']);
    return $row;
}

function ai_sanitize_match_payload_for_client(array $data): array {
    $data['source'] = ai_public_mode($data['source'] ?? 'system');
    if (!empty($data['matches'])) {
        $data['matches'] = array_map('ai_sanitize_match_row_for_client', $data['matches']);
    }
    return $data;
}

/**
 * Parse user need text into search filters (AI with rule fallback).
 *
 * @return array{keywords:array,category_id:?int,city:?string,price_min:?int,price_max:?int,want_type:?string,summary:string,source:string}
 */
function ai_parse_need_search(string $needText, ?string $city = null): array {
    $needText = trim($needText);
    $fallback = [
        'keywords'    => array_values(array_filter(preg_split('/\s+/u', saved_search_extract_keywords($needText)) ?: [])),
        'category_id' => null,
        'city'        => $city ?: null,
        'price_min'   => null,
        'price_max'   => null,
        'want_type'   => null,
        'summary'     => mb_strimwidth($needText, 0, 120, '…'),
        'source'      => 'rules',
    ];

    if (mb_strlen($needText) < 3) {
        return $fallback;
    }

    if (!ai_is_configured()) {
        return $fallback;
    }

    $categories = DB::fetchAll(
        'SELECT id, slug, name FROM categories WHERE is_active = 1 AND (parent_id IS NULL OR parent_id = 0) ORDER BY sort_order'
    );
    $catPayload = array_map(static fn($c) => [
        'slug' => $c['slug'],
        'name' => $c['name'],
    ], $categories);

    $result = ai_call('need_search', [
        'need_text'  => $needText,
        'city_hint'  => $city,
        'categories' => $catPayload,
        'instruction'=> 'Extract search filters from the user need. Respond with need_search JSON only.',
    ]);
    $parsed = ai_parse_json_response($result['parsed']);
    if (!$parsed || ($parsed['type'] ?? '') !== 'need_search') {
        return $fallback;
    }

    $keywords = [];
    foreach (($parsed['keywords'] ?? []) as $kw) {
        $kw = trim((string)$kw);
        if (mb_strlen($kw) >= 2) {
            $keywords[] = $kw;
        }
    }
    if (empty($keywords)) {
        $keywords = $fallback['keywords'];
    }

    $categoryId = null;
    $slug = trim((string)($parsed['category_slug'] ?? ''));
    if ($slug && $slug !== 'null') {
        $cat = DB::fetch('SELECT id FROM categories WHERE slug = ? AND is_active = 1 LIMIT 1', [$slug]);
        $categoryId = $cat ? (int)$cat['id'] : null;
    }

    $cityHint = trim((string)($parsed['city_hint'] ?? ''));
    if ($cityHint && $cityHint !== 'null' && !$city) {
        foreach (iran_cities() as $c) {
            if (mb_stripos($c, $cityHint) !== false || mb_stripos($cityHint, $c) !== false) {
                $city = $c;
                break;
            }
        }
    }

    $priceMin = max(0, (int)($parsed['price_min'] ?? 0)) ?: null;
    $priceMax = max(0, (int)($parsed['price_max'] ?? 0)) ?: null;
    $wantType = trim((string)($parsed['want_type'] ?? ''));
    if ($wantType === 'null' || $wantType === '') {
        $wantType = null;
    }

    return [
        'keywords'    => $keywords,
        'category_id' => $categoryId,
        'city'        => $city ?: null,
        'price_min'   => $priceMin,
        'price_max'   => $priceMax,
        'want_type'   => $wantType,
        'summary'     => trim((string)($parsed['summary'] ?? '')) ?: $fallback['summary'],
        'source'      => ai_public_mode($result['provider'] ?? 'rules'),
    ];
}

/**
 * Search listings by natural-language need.
 *
 * @return array{listings:array,filters:array,total:int,source:string}
 */
function ai_search_listings_by_need(string $needText, ?string $city = null, int $limit = 24): array {
    $filters = ai_parse_need_search($needText, $city);
    $whereClauses = [listing_public_sql('l')];
    $params = [];

    if (!empty($filters['city'])) {
        $cityFilter = $filters['city'];
        $provinces = iran_provinces();
        if (in_array($cityFilter, $provinces, true)) {
            $provinceCities = iran_cities_by_province($cityFilter);
            if (!empty($provinceCities)) {
                $placeholders = implode(',', array_fill(0, count($provinceCities), '?'));
                $whereClauses[] = "l.city IN ($placeholders)";
                foreach ($provinceCities as $pc) {
                    $params[] = $pc;
                }
            } else {
                $whereClauses[] = 'l.city LIKE ?';
                $params[] = '%' . $cityFilter . '%';
            }
        } else {
            $whereClauses[] = 'l.city LIKE ?';
            $params[] = '%' . $cityFilter . '%';
        }
    }
    if (!empty($filters['category_id'])) {
        $whereClauses[] = '(l.category_id = ? OR c.parent_id = ?)';
        $params[] = $filters['category_id'];
        $params[] = $filters['category_id'];
    }
    if (!empty($filters['price_min'])) {
        $whereClauses[] = 'l.estimated_value >= ?';
        $params[] = $filters['price_min'];
    }
    if (!empty($filters['price_max'])) {
        $whereClauses[] = 'l.estimated_value <= ?';
        $params[] = $filters['price_max'];
    }
    if (!empty($filters['want_type'])) {
        $whereClauses[] = 'l.want_type = ?';
        $params[] = $filters['want_type'];
    }

    $keywords = $filters['keywords'];
    if (!empty($keywords)) {
        $kwClauses = [];
        foreach ($keywords as $kw) {
            $kwClauses[] = '(l.title LIKE ? OR l.description LIKE ? OR l.want_in_return LIKE ? OR c.name LIKE ?)';
            $like = '%' . $kw . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $whereClauses[] = '(' . implode(' OR ', $kwClauses) . ')';
    }

    $where = 'WHERE ' . implode(' AND ', $whereClauses);
    $total = (int)(DB::fetch(
        "SELECT COUNT(*) AS c FROM listings l JOIN categories c ON c.id = l.category_id {$where}",
        $params
    )['c'] ?? 0);

    $listings = DB::fetchAll(
        "SELECT l.*, u.name AS seller_name, u.rating AS seller_rating, u.city AS seller_city,
                u.store_name, u.store_slug,
                c.name AS cat_name, c.slug AS cat_slug,
                (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb
         FROM listings l
         JOIN users u ON u.id = l.user_id
         JOIN categories c ON c.id = l.category_id
         {$where}
         ORDER BY " . listing_promotion_order_sql('l') . ", l.created_at DESC
         LIMIT ?",
        [...$params, $limit]
    );

    return [
        'listings' => $listings,
        'filters'  => $filters,
        'total'    => $total,
        'source'   => $filters['source'],
    ];
}

