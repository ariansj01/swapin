<?php
/**
 * سواپین — تست هماهنگی «راهنمای دستیار ← متن چت ← API» (فقط‌خواندنی / بدون DB).
 *
 * مسئله‌ای که این تست از بازگشتش جلوگیری می‌کند:
 *   • سقف گفتگوی مهمان باید یک «منبع واحد» داشته باشد و API و متن‌های کاربری
 *     (صفحهٔ چت و صفحهٔ معرفی دستیار) همه از همان بخوانند.
 *   • صفحهٔ چت به مهمان «۴ پیام رایگان» می‌دهد، پس راهنمای صفحهٔ معرفی
 *     نباید «ورود به حساب کاربری» را قدم اول بداند.
 *
 * چه چیزی را می‌سنجد:
 *   ۱) ثابت AI_CHAT_GUEST_LIMIT در includes/config.php تعریف شده است.
 *   ۲) api/ai_chat.php از ai_limit('CHAT_GUEST') می‌خواند و عدد سقف را هاردکد نکرده.
 *   ۳) ai/chat.php عدد «پیام رایگان» را پویا (fmt_num($guestLimit)) رندر می‌کند، نه هاردکد.
 *   ۴) ai-assistant.php قدم اول را «ورود به حساب کاربری» نمی‌داند و سقف را پویا می‌خواند.
 *
 * اجرا:
 *   php tools/ai-chat-consistency-test.php
 *   php tools/ai-chat-consistency-test.php --verbose
 *
 * کد خروج: ۰ = همه سبز، ۱ = حداقل یک شکست.
 * این ابزار هیچ‌چیز را تغییر نمی‌دهد و به دیتابیس وصل نمی‌شود.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

$verbose = in_array('--verbose', array_slice($argv, 1), true);
$root    = dirname(__DIR__);

$read = static function (string $rel) use ($root): string {
    $full = $root . '/' . $rel;
    return is_file($full) ? (string) file_get_contents($full) : '';
};

// ── چارچوب تست ───────────────────────────────────────────────────────────────
$pass = 0;
$fail = 0;
$errors = [];

$check = static function (string $label, bool $ok) use (&$pass, &$fail, &$errors, $verbose): void {
    if ($ok) {
        $pass++;
        if ($verbose) {
            fwrite(STDOUT, "  ✓ {$label}" . PHP_EOL);
        }
        return;
    }
    $fail++;
    $errors[] = $label;
    fwrite(STDOUT, "  ✗ {$label}" . PHP_EOL);
};

// ── فایل‌های مرتبط ───────────────────────────────────────────────────────────
$configPhp = $read('includes/config.php');
$apiPhp    = $read('api/ai_chat.php');
$chatPhp   = $read('ai/chat.php');
$introPhp  = $read('ai-assistant.php');

// ۱) منبع واحد
$check(
    'includes/config.php ثابت AI_CHAT_GUEST_LIMIT را تعریف کرده است',
    (bool) preg_match("/define\(\s*'AI_CHAT_GUEST_LIMIT'\s*,\s*\d+\s*\)/", $configPhp)
);

// ۲) API از منبع واحد می‌خواند و هاردکد نمی‌کند
$check(
    "api/ai_chat.php از ai_limit('CHAT_GUEST') می‌خواند",
    str_contains($apiPhp, "ai_limit('CHAT_GUEST'")
);
$check(
    'api/ai_chat.php عدد سقف مهمان را هاردکد نکرده است',
    !preg_match('/\$guestLimit\s*=\s*\d+\s*;/', $apiPhp)
);

// ۳) صفحهٔ چت عدد را پویا رندر می‌کند
$check(
    'ai/chat.php سقف مهمان را پویا رندر می‌کند (fmt_num($guestLimit))',
    (bool) preg_match('/fmt_num\(\$guestLimit\)[^<]*پیام رایگان/u', $chatPhp)
);
$check(
    'ai/chat.php عدد «پیام رایگان» را هاردکد نکرده است',
    !preg_match('/[۰-۹0-9]\s*پیام رایگان/u', $chatPhp)
);

// ۴) راهنمای صفحهٔ معرفی با رفتار واقعی هماهنگ است
$check(
    'ai-assistant.php دیگر «ورود به حساب کاربری» را قدم اول نمی‌داند',
    !str_contains($introPhp, "'title' => 'ورود به حساب کاربری'")
);
$check(
    "ai-assistant.php سقف مهمان را از منبع واحد می‌خواند (ai_limit('CHAT_GUEST'))",
    str_contains($introPhp, "ai_limit('CHAT_GUEST'")
);

// ── گزارش ────────────────────────────────────────────────────────────────────
fwrite(STDOUT, PHP_EOL);
fwrite(STDOUT, 'نتیجه: ' . $pass . ' سبز، ' . $fail . ' شکست.' . PHP_EOL);
if ($fail > 0) {
    fwrite(STDOUT, 'موارد ناموفق:' . PHP_EOL);
    foreach ($errors as $e) {
        fwrite(STDOUT, '  - ' . $e . PHP_EOL);
    }
    exit(1);
}
fwrite(STDOUT, 'هماهنگی «راهنمای دستیار ← متن چت ← API» برقرار است.' . PHP_EOL);
exit(0);
