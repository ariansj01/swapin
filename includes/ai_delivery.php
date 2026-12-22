<?php
/** Only server-built prompts and server-defined tools may reach Gemini. */
function ai_delivery(array $request, bool $pricing = false, ?callable $transport = null): array {
    $out = array_diff_key($request, array_flip(['messages','providers','temperature','max_tokens']));
    $out['completion'] = null;
    $fallback = isset($out['fallback']) || isset($out['fallback_input'])
        || isset($out['fallback_keywords']) || isset($out['fallback_message']);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $failure = 'unconfigured';
    try {
        if (gemini_is_configured() && str_starts_with(gemini_api_base_url(), 'https://')) {
            $url = gemini_api_base_url() . '/v1beta/models/' . rawurlencode(gemini_model_name()) . ':generateContent';
            $body = ai_gemini_body_from_messages($request['messages'], (float)$request['temperature'], $pricing);
            $body['generationConfig']['maxOutputTokens'] = min(2048, max(1, (int)$request['max_tokens']));
            if ($pricing) $body['tools'][] = ['functionDeclarations' => [ai_pricing_market_tool()]];
            $send = $transport ?? 'ai_http_chat_request';
            $deadline = microtime(true) + 22;
            $retried = false;
            for ($round = 0; $round < 5; $round++) {
                $remaining = (int)($deadline - microtime(true));
                if ($remaining < 1) { $failure = 'timeout'; break; }
                $r = $send($url, ['x-goog-api-key: ' . GEMINI_API_KEY], $body, 'gemini', min(12, $remaining));
                $code = (int)$r['code'];
                if ($code === 429 || !empty($r['rate_limited'])) { $failure = 'quota'; break; }
                if ($code === 400 && isset($body['tools']) && $round < 2) {
                    array_shift($body['tools']);
                    if (!$body['tools']) unset($body['tools']);
                    continue;
                }
                if (($code === 0 || $code >= 500) && !$retried) {
                    $retried = true;
                    usleep(300000);
                    continue;
                }
                if ($code !== 200) {
                    $failure = match ($code) {
                        401,403 => 'access', 0 => 'transport', default => 'upstream'
                    };
                    break;
                }
                $content = $r['body']['candidates'][0]['content'] ?? [];
                $answers = [];
                foreach (array_slice($content['parts'] ?? [], 0, 5) as $part) {
                    $call = $part['functionCall'] ?? null;
                    if (!$pricing || !$call || ($call['name'] ?? '') !== 'query_market_data') continue;
                    require_once __DIR__ . '/market/db.php';
                    require_once __DIR__ . '/market/retriever.php';
                    $args = $call['args'] ?? [];
                    $result = market_query_comps([
                        'group' => clean($args['category_group'] ?? ''), 'query' => clean($args['query'] ?? ''),
                        'city' => clean($args['city'] ?? ''), 'min_price' => (int)($args['min_price'] ?? 0),
                        'max_price' => (int)($args['max_price'] ?? 0), 'max_age_days' => (int)($args['max_age_days'] ?? 120),
                        'limit' => max(1, min(40, (int)($args['limit'] ?? 15))),
                    ]);
                    $answers[] = ['functionResponse' => ['name' => $call['name'], 'response' => $result]];
                }
                $failure = 'invalid_response';
                if ($answers) {
                    $body['contents'][] = $content;
                    $body['contents'][] = ['role' => 'user', 'parts' => $answers];
                    continue;
                }
                $text = ai_gemini_text_from_response($r['body']);
                if ($text === '' || str_contains($text, GEMINI_API_KEY)) break;
                $out['completion'] = ['provider' => 'gemini', 'content' => $text];
                return $out;
            }
        }
    } catch (Throwable $e) {
        $failure = 'internal';
    }
    ai_log_error('gemini delivery', ['reason' => $failure]);
    $out['ai_error'] = $failure;
    if (!$fallback) {
        http_response_code(match ($failure) {
            'quota' => 429, 'internal' => 500, 'unconfigured' => 503, default => 502
        });
        $out['ok'] = false;
        $out['error'] = $failure === 'quota' ? 'rate_limited' : 'ai_unavailable';
        $out['message'] = $failure === 'quota' ? 'سقف درخواست‌های هوش مصنوعی پر شده است. کمی بعد تلاش کنید.'
            : 'دستیار هوشمند فعلاً در دسترس نیست. اطلاعات را دستی وارد کنید.';
    }
    return $out;
}
