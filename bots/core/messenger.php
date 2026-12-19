<?php
/**
 * core/messenger.php — لایه انتزاعی پیام‌رسان (تلگرام و بله).
 * هر دو پلتفرم از API سازگار با Telegram Bot API پشتیبانی می‌کنند؛ فقط base URL متفاوت است.
 */

if (!class_exists('BotMessenger')) {
    class BotMessenger
    {
        private string $platform;
        private string $token;
        private string $apiBase;

        public function __construct(string $platform)
        {
            $this->platform = $platform;
            $this->token = bot_token($platform);
            $this->apiBase = $this->apiBaseFor($platform) . '/bot' . $this->token;
        }

        /** آدرس پایه API پلتفرم (برای تلگرام قابل تغییر به Worker/پروکسی). */
        private function apiBaseFor(string $platform): string
        {
            if ($platform === 'bale') {
                return rtrim((string) bot_cfg('bale_api_base', 'https://tapi.bale.ai'), '/');
            }
            return rtrim((string) bot_cfg('telegram_api_base', 'https://api.telegram.org'), '/');
        }

        /**
         * آیا درخواست‌ها از طریق پروکسی سفارشی (مثل Cloudflare Worker) می‌روند؟
         * پروکسی‌ها معمولاً بدنه‌ی multipart را منتقل نمی‌کنند؛ پس باید از ارسال فایل خودداری کرد.
         */
        private function proxyMode(): bool
        {
            if ($this->platform !== 'telegram') {
                return false;
            }
            $base = rtrim((string) bot_cfg('telegram_api_base', 'https://api.telegram.org'), '/');
            return $base !== '' && $base !== 'https://api.telegram.org';
        }

        public function platform(): string
        {
            return $this->platform;
        }

        public function ready(): bool
        {
            return $this->token !== '';
        }

        private function apiUrl(string $method): string
        {
            return $this->apiBase . '/' . $method;
        }

        /** فراخوانی متد API با بدنه JSON. */
        public function call(string $method, array $params = [], int $timeout = 30): array
        {
            $res = bot_http_request('POST', $this->apiUrl($method), $params, [], $timeout);
            if (!$res['ok']) {
                bot_error('api_call_failed', [
                    'platform' => $this->platform,
                    'method'   => $method,
                    'status'   => $res['status'],
                    'error'    => $res['error'],
                    'body'     => is_array($res['body']) ? ($res['body']['description'] ?? $res['body']) : bot_short($res['raw'], 200),
                ]);
            }
            return $res;
        }

        /** فراخوانی متد API با بدنه multipart (آپلود فایل). */
        private function callMultipart(string $method, array $fields, int $timeout = 60): array
        {
            $res = bot_http_request('POST', $this->apiUrl($method), [], $fields, $timeout);
            if (!$res['ok']) {
                bot_error('api_multipart_failed', [
                    'platform' => $this->platform,
                    'method'   => $method,
                    'status'   => $res['status'],
                    'error'    => $res['error'],
                    'body'     => is_array($res['body']) ? ($res['body']['description'] ?? $res['body']) : bot_short($res['raw'], 200),
                ]);
            }
            return $res;
        }

        public function sendMessage(int|string $chatId, string $text, ?array $inlineKb = null, ?array $replyKb = null, bool $noPreview = true): array
        {
            $params = [
                'chat_id'    => $chatId,
                'text'       => $text,
                'parse_mode' => 'HTML',
            ];
            if ($noPreview) {
                $params['link_preview_options'] = ['is_disabled' => true];
            }
            if ($inlineKb !== null) {
                $params['reply_markup'] = json_encode($inlineKb, JSON_UNESCAPED_UNICODE);
            } elseif ($replyKb !== null) {
                $params['reply_markup'] = json_encode($replyKb, JSON_UNESCAPED_UNICODE);
            }
            return $this->call('sendMessage', $params);
        }

        /**
         * ارسال تصویر. اگر مسیر محلی وجود داشته باشد به‌صورت آپلود، در غیر این صورت URL ارسال می‌شود.
         *
         * @param string $photoOrPath نام فایل در uploads یا مسیر کامل یا URL
         */
        public function sendPhoto(int|string $chatId, string $photoOrPath, string $caption = '', ?array $inlineKb = null): array
        {
            $localPath = $this->resolveLocalPath($photoOrPath);
            $params = ['chat_id' => $chatId];
            if ($caption !== '') {
                $params['caption'] = $caption;
                $params['parse_mode'] = 'HTML';
            }
            if ($inlineKb !== null) {
                $params['reply_markup'] = json_encode($inlineKb, JSON_UNESCAPED_UNICODE);
            }

            // در حالت پروکسی (Cloudflare Worker) ارسال multipart پشتیبانی نمی‌شود و با
            // خطای 400 یا هنگ شکست می‌خورد؛ پس عکس با URL عمومی و بدنه‌ی JSON ارسال می‌شود.
            if ($localPath !== null && !$this->proxyMode()) {
                $params['photo'] = new CURLFile($localPath);
                $res = $this->callMultipart('sendPhoto', $params);
            } else {
                $params['photo'] = $this->resolveRemoteUrl($photoOrPath);
                $res = $this->call('sendPhoto', $params);
            }

            // تضمین نمایش آگهی: اگر عکس ارسال نشد، متن (caption) به‌صورت پیام فرستاده می‌شود
            // تا کاربر بدون پاسخ نماند.
            if (empty($res['ok'])) {
                return $this->sendMessage($chatId, $caption !== '' ? $caption : '🖼', $inlineKb);
            }
            return $res;
        }

        public function editMessageText(int $chatId, int $messageId, string $text, ?array $inlineKb = null): array
        {
            $params = [
                'chat_id'    => $chatId,
                'message_id' => $messageId,
                'text'       => $text,
                'parse_mode' => 'HTML',
            ];
            if ($inlineKb !== null) {
                $params['reply_markup'] = json_encode($inlineKb, JSON_UNESCAPED_UNICODE);
            }
            return $this->call('editMessageText', $params);
        }

        public function editMessageReplyMarkup(int $chatId, int $messageId, ?array $inlineKb): array
        {
            return $this->call('editMessageReplyMarkup', [
                'chat_id'      => $chatId,
                'message_id'   => $messageId,
                'reply_markup' => json_encode($inlineKb ?? ['inline_keyboard' => []], JSON_UNESCAPED_UNICODE),
            ]);
        }

        public function answerCallback(string $callbackId, string $text = '', bool $alert = false): array
        {
            $params = ['callback_query_id' => $callbackId];
            if ($text !== '') {
                $params['text'] = $text;
                $params['show_alert'] = $alert;
            }
            return $this->call('answerCallbackQuery', $params);
        }

        public function sendChatAction(int $chatId, string $action = 'typing'): void
        {
            $this->call('sendChatAction', ['chat_id' => $chatId, 'action' => $action]);
        }

        public function deleteMessage(int $chatId, int $messageId): array
        {
            return $this->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId]);
        }

        public function getMe(): array
        {
            return $this->call('getMe');
        }

        public function getUpdates(int $offset = 0, int $timeout = 30): array
        {
            return $this->call('getUpdates', [
                'offset'          => $offset,
                'timeout'         => $timeout,
                'allowed_updates' => json_encode(['message', 'callback_query', 'edited_message']),
            ], $timeout + 15);
        }

        public function setWebhook(string $url, string $secret = ''): array
        {
            $params = ['url' => $url];
            if ($secret !== '') {
                $params['secret_token'] = $secret;
            }
            $params['allowed_updates'] = json_encode(['message', 'callback_query', 'edited_message']);
            return $this->call('setWebhook', $params);
        }

        public function deleteWebhook(): array
        {
            return $this->call('deleteWebhook');
        }

        /** مسیر فایل روی سرور پیام‌رسان. */
        public function getFilePath(string $fileId): ?string
        {
            $res = $this->call('getFile', ['file_id' => $fileId]);
            if ($res['ok'] && is_array($res['body']) && !empty($res['body']['result']['file_path'])) {
                return (string) $res['body']['result']['file_path'];
            }
            return null;
        }

        /** دانلود فایل کاربر به مسیر موقت. */
        public function downloadFile(string $fileId): ?string
        {
            $path = $this->getFilePath($fileId);
            if ($path === null) {
                return null;
            }
            $fileBase = $this->apiBaseFor($this->platform) . '/file/bot' . $this->token . '/' . $path;
            return bot_http_download($fileBase);
        }

        private function resolveLocalPath(string $photoOrPath): ?string
        {
            if ($photoOrPath === '') {
                return null;
            }
            if (preg_match('#^https?://#i', $photoOrPath)) {
                return null;
            }
            if (is_file($photoOrPath)) {
                return $photoOrPath;
            }
            if (defined('UPLOAD_DIR')) {
                $candidate = rtrim(UPLOAD_DIR, '/\\') . '/' . ltrim($photoOrPath, '/');
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
            return null;
        }

        private function resolveRemoteUrl(string $photoOrPath): string
        {
            if (preg_match('#^https?://#i', $photoOrPath)) {
                return $photoOrPath;
            }
            $base = defined('UPLOAD_URL') ? rtrim(UPLOAD_URL, '/') : '';
            return $base . '/' . ltrim($photoOrPath, '/');
        }
    }
}

if (!function_exists('bot_messenger')) {
    function bot_messenger(string $platform): BotMessenger
    {
        static $cache = [];
        if (!isset($cache[$platform])) {
            $cache[$platform] = new BotMessenger($platform);
        }
        return $cache[$platform];
    }
}
