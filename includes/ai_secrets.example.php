<?php
// Copy to ai_secrets.php and set your API keys.
// Never commit ai_secrets.php to version control.

define('GEMINI_API_KEY', '');
define('GEMINI_MODEL', 'gemini-3.1-flash-lite');

// Per-user AI usage limits
define('AI_CHAT_USER_LIMIT', 30);
define('AI_CHAT_USER_WINDOW', 3600);
define('AI_MATCH_REFRESH_LIMIT', 6);
define('AI_MATCH_REFRESH_WINDOW', 3600);
define('AI_VALUATE_USER_LIMIT', 3);
define('AI_VALUATE_USER_WINDOW', 900);
