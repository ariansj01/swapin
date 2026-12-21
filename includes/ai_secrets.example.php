<?php
// Copy to ai_secrets.php and set your API keys.
// Never commit ai_secrets.php to version control.

define('GEMINI_API_KEY', '');
define('GEMINI_MODEL', 'gemini-flash-lite-latest');

// آدرس پایهٔ API جمینای. خالی = گوگل مستقیم.
// اگر IP سرور تحریم/فیلتر است، آدرس یک واسط (مثل Cloudflare Worker) را بگذارید:
// define('GEMINI_API_BASE', 'https://gemini-proxy.example.workers.dev');
define('GEMINI_API_BASE', '');

// پروکسی HTTP خروجی (اختیاری) برای عبور از فیلترینگ
// define('AI_PROXY_URL', 'http://HOST:PORT');
// define('AI_PROXY_AUTH', 'user:pass');

// Per-user AI usage limits
define('AI_CHAT_USER_LIMIT', 30);
define('AI_CHAT_USER_WINDOW', 3600);
define('AI_MATCH_REFRESH_LIMIT', 6);
define('AI_MATCH_REFRESH_WINDOW', 3600);
define('AI_VALUATE_USER_LIMIT', 3);
define('AI_VALUATE_USER_WINDOW', 900);
