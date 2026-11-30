<?php
/**
 * core/http.php — لایه ارتباط HTTP با API ربات (بدون وابستگی خارجی، فقط cURL).
 */

if (!function_exists('bot_http_request')) {
    /**
     * درخواست HTTP به یک endpoint.
     *
     * @param string       $method    GET|POST
     * @param string       $url
     * @param array        $json      بدنه JSON (برای POST)
     * @param array        $multipart فایل‌ها/فیلدهای multipart (در اولویت، جایگزین JSON)
     * @param int          $timeout
     * @return array{ok:bool,status:int,body:mixed,raw:string,error:string}
     */
    function bot_http_request(string $method, string $url, array $json = [], array $multipart = [], int $timeout = 30): array
    {
        $result = ['ok' => false, 'status' => 0, 'body' => null, 'raw' => '', 'error' => ''];

        if (!function_exists('curl_init')) {
            $result['error'] = 'cURL در PHP فعال نیست.';
            return $result;
        }

        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ];

        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            if (!empty($multipart)) {
                $opts[CURLOPT_POSTFIELDS] = $multipart;
            } else {
                $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE);
                $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
            }
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $result['status'] = $status;
        $result['raw'] = is_string($raw) ? $raw : '';
        if ($err !== '') {
            $result['error'] = $err;
        }
        if ($raw !== false && $raw !== '') {
            $decoded = json_decode($raw, true);
            $result['body'] = $decoded;
            $result['ok'] = $status >= 200 && $status < 300 && (is_array($decoded) ? ($decoded['ok'] ?? true) !== false : true);
        }
        return $result;
    }
}

if (!function_exists('bot_http_download')) {
    /**
     * دانلود یک فایل (مثل تصویر کاربر از تلگرام/بله) به یک فایل موقت.
     *
     * @return string|null مسیر فایل موقت یا null در صورت خطا
     */
    function bot_http_download(string $url, int $maxBytes = 12 * 1024 * 1024): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'botdl');
        if ($tmp === false) {
            return null;
        }
        $fp = fopen($tmp, 'wb');
        if ($fp === false) {
            @unlink($tmp);
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOPROGRESS     => false,
            CURLOPT_PROGRESSFUNCTION => function ($res, $dlTotal, $dlNow) use ($maxBytes) {
                if ($dlNow > $maxBytes) {
                    return 1; // لغو دانلود
                }
                return 0;
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if (!$ok || $status < 200 || $status >= 300) {
            @unlink($tmp);
            return null;
        }
        return $tmp;
    }
}
