<?php
/**
 * سواپین — خلاصه‌سازی دوره‌ای «حافظه‌ی هوش مصنوعی» تخمین قیمت.
 *
 * لاگ تخمین‌های واقعی (جدول ai_estimate_log در دیتابیس بازار) را می‌خواند،
 * برای هر دامنه (سه‌گانه + عمومی) با Gemini خلاصه/بینش استخراج می‌کند و در
 * جدول ai_memory ذخیره می‌کند. حافظه‌ی قبلی هم به مدل داده می‌شود تا یادگیری
 * تدریجی باشد و هر بار از صفر شروع نشود.
 *
 * پیش‌فرض «dry-run» است و چیزی در دیتابیس تغییر نمی‌کند؛ برای اعمال «--apply».
 *
 * اجرا (از ریشه‌ی پروژه):
 *   php tools/ai-memory-summarize.php                 # برآورد (dry-run)
 *   php tools/ai-memory-summarize.php --apply         # خلاصه‌سازی + ذخیره
 *   php tools/ai-memory-summarize.php --apply --scope=mobile-phones
 *   php tools/ai-memory-summarize.php --apply --min-samples=3 --limit=80
 *
 * پیشنهاد زمان‌بندی: روزانه یا هفتگی (cron).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('این اسکریپت فقط از خط فرمان (CLI) قابل اجراست.' . PHP_EOL);
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/market/ai_memory.php';

$apply      = false;
$scopeArg   = '';
$minSamples = 5;
$limit      = 60;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        print_help();
        exit(0);
    }
    if ($arg === '--apply') {
        $apply = true;
        continue;
    }
    if (preg_match('/^--([a-zA-Z-]+)(?:=(.*))?$/s', $arg, $m)) {
        $val = trim($m[2] ?? '');
        switch ($m[1]) {
            case 'scope':       $scopeArg   = $val; break;
            case 'min-samples': $minSamples = max(1, (int) $val); break;
            case 'limit':       $limit      = max(1, min(1000, (int) $val)); break;
            default:
                fwrite(STDERR, 'گزینه‌ی ناشناخته: --' . $m[1] . PHP_EOL);
                exit(2);
        }
        continue;
    }
    fwrite(STDERR, 'آرگومان نامعتبر: ' . $arg . PHP_EOL);
    exit(2);
}

if (!gemini_is_configured()) {
    fwrite(STDERR, '✗ کلید Gemini تنظیم نشده (GEMINI_API_KEY).' . PHP_EOL);
    exit(1);
}

$scopes = ai_memory_scopes();
if ($scopeArg !== '') {
    if (!in_array($scopeArg, $scopes, true)) {
        fwrite(STDERR, '✗ دامنه‌ی نامعتبر: ' . $scopeArg . '   (مجاز: ' . implode(', ', $scopes) . ')' . PHP_EOL);
        exit(2);
    }
    $scopes = [$scopeArg];
}

echo 'دیتابیس بازار: ' . market_db_name() . '   |   مدل: ' . gemini_model_name() . PHP_EOL;
echo $apply
    ? 'حالت: اعمال واقعی (خلاصه‌سازی + ذخیره‌ی حافظه)' . PHP_EOL
    : 'حالت: فقط برآورد (بدون فراخوانی AI و بدون تغییر دیتابیس) — برای اعمال «--apply» را اضافه کنید' . PHP_EOL;
echo str_repeat('─', 64) . PHP_EOL;

$totalUpdated = 0;

foreach ($scopes as $scope) {
    $label = ai_memory_scope_label($scope);
    $mem   = ai_memory_get($scope);
    $after = $mem ? (int) $mem['last_log_id'] : 0;
    $count = ai_memory_log_count($scope, $after);

    echo PHP_EOL . '● ' . $scope . ' (' . $label . ') — لاگ‌های جدید: ' . $count
        . ($mem ? ' | حافظه‌ی قبلی: ' . (int) $mem['sample_count'] . ' نمونه' : ' | بدون حافظه‌ی قبلی') . PHP_EOL;

    if ($count < $minSamples) {
        echo '  → رد شد (کمتر از حداقل ' . $minSamples . ' نمونه‌ی جدید).' . PHP_EOL;
        continue;
    }

    $logs = ai_memory_log_fetch($scope, $after, $limit);
    if ($logs === []) {
        echo '  → لاگ معتبری یافت نشد.' . PHP_EOL;
        continue;
    }
    $lastLogId = (int) $logs[count($logs) - 1]['id'];

    if (!$apply) {
        echo '  → آماده‌ی خلاصه‌سازی با ' . count($logs) . ' نمونه (dry-run؛ اعمال نشد).' . PHP_EOL;
        continue;
    }

    $messages = ai_memory_build_messages($scope, $label, $mem, $logs);
    $result   = ai_chat_completion($messages, 0.15, false, 'حافظه هوش مصنوعی');
    $parsed   = is_array($result['parsed'] ?? null) ? $result['parsed'] : null;

    if ($parsed === null) {
        fwrite(STDERR, '  ✗ خلاصه‌سازی ناموفق (پاسخ AI قابل خواندن نبود).' . PHP_EOL);
        continue;
    }

    $summary  = trim((string) ($parsed['summary'] ?? ''));
    $insights = [];
    if (isset($parsed['insights']) && is_array($parsed['insights'])) {
        foreach ($parsed['insights'] as $ins) {
            $s = trim((string) $ins);
            if ($s !== '') {
                $insights[] = mb_substr($s, 0, 300);
            }
        }
    }
    if ($summary === '' && $insights === []) {
        fwrite(STDERR, '  ✗ خروجی AI خالی بود.' . PHP_EOL);
        continue;
    }

    $newSampleCount = ($mem ? (int) $mem['sample_count'] : 0) + count($logs);
    $ok = ai_memory_upsert($scope, [
        'summary'      => mb_substr($summary, 0, 4000),
        'insights'     => array_slice($insights, 0, 12),
        'sample_count' => $newSampleCount,
        'last_log_id'  => $lastLogId,
        'model'        => gemini_model_name(),
    ]);

    if ($ok) {
        $totalUpdated++;
        echo '  ✓ حافظه به‌روزرسانی شد | نمونه: ' . $newSampleCount . ' | بینش: ' . count($insights) . PHP_EOL;
        if ($summary !== '') {
            echo '  خلاصه: ' . mb_substr($summary, 0, 160) . (mb_strlen($summary) > 160 ? '…' : '') . PHP_EOL;
        }
    } else {
        fwrite(STDERR, '  ✗ ذخیره‌ی حافظه شکست خورد.' . PHP_EOL);
    }
}

echo str_repeat('─', 64) . PHP_EOL;
if (!$apply) {
    echo 'برآورد انجام شد. برای خلاصه‌سازی و ذخیره «--apply» را اضافه کنید.' . PHP_EOL;
} else {
    echo '✓ پایان. دامنه‌های به‌روزرسانی‌شده: ' . $totalUpdated . PHP_EOL;
}
exit(0);

/**
 * ساخت پیام‌های Gemini برای خلاصه‌سازی حافظه.
 *
 * @param array<string,mixed>|null $mem   حافظه‌ی قبلی (اختیاری)
 * @param list<array<string,mixed>> $logs
 * @return list<array{role:string,content:string}>
 */
function ai_memory_build_messages(string $scope, string $label, ?array $mem, array $logs): array
{
    $lines = [];
    foreach ($logs as $r) {
        $v = (int) ($r['est_value'] ?? 0);
        $lo = (int) ($r['est_low'] ?? 0);
        $hi = (int) ($r['est_high'] ?? 0);
        $lines[] = '- ' . mb_substr((string) ($r['title'] ?? ''), 0, 90)
            . ' | وضعیت: ' . (string) ($r['condition'] ?? '')
            . ' | شهر: ' . (string) ($r['city'] ?? '')
            . ' | قیمت: ' . number_format($v)
            . ($lo > 0 && $hi > 0 ? ' (بازه ' . number_format($lo) . '–' . number_format($hi) . ')' : '')
            . ' | اطمینان: ' . (int) ($r['confidence'] ?? 0) . '%';
    }

    $prevText = '';
    if ($mem !== null) {
        $prevText = 'حافظه‌ی قبلی این دامنه:'
            . "\n" . 'خلاصه: ' . (string) ($mem['summary'] ?? '(خالی)')
            . "\n" . 'بینش‌ها: ' . json_encode($mem['insights'] ?? [], JSON_UNESCAPED_UNICODE);
    }

    $system = 'تو تحلیلگر بازار و حافظه‌ی سیستم تخمین قیمت سواپین هستی (بازار ایران، واحد تومان). '
        . 'وظیفه‌ات به‌روزرسانی حافظه‌ی آموخته‌شده‌ی دامنه‌ی «' . $label . '» بر اساس نمونه‌های واقعی تخمین است. '
        . 'الگوهای قیمتی، اثر برند/مدل/وضعیت/شهر و روندها را استخراج کن. '
        . 'فقط JSON معتبر بده با این ساختار: {"summary": "متن کوتاه فارسی", "insights": ["بینش۱", "بینش۲"]}. '
        . 'summary حداکثر ۴ جمله و insights بین ۳ تا ۸ گزاره‌ی عملی باشد. هیچ متن اضافه‌ای خارج از JSON نده.';

    $user = 'دامنه: ' . $scope . ' (' . $label . ')' . "\n\n"
        . ($prevText !== '' ? $prevText . "\n\n" : '')
        . 'نمونه‌های واقعی جدید (' . count($logs) . ' مورد):' . "\n" . implode("\n", $lines) . "\n\n"
        . 'حافظه‌ی به‌روز را با ادغام نمونه‌های جدید و دانش قبلی بساز.';

    return [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => $user],
    ];
}

function print_help(): void
{
    echo <<<TXT
ابزار خلاصه‌سازی حافظه‌ی هوش مصنوعی تخمین قیمت

استفاده:
  php tools/ai-memory-summarize.php [گزینه‌ها]

گزینه‌ها:
  --apply               اعمال واقعی (فراخوانی Gemini + ذخیره در ai_memory)
  --scope=NAME          فقط یک دامنه (mobile-phones | cars | real-estate | general)
  --min-samples=N       حداقل نمونه‌ی جدید برای خلاصه‌سازی (پیش‌فرض: 5)
  --limit=N             حداکثر نمونه‌ی خوانده‌شده در هر اجرا (پیش‌فرض: 60)
  --help                همین راهنما

پیش‌نیاز: GEMINI_API_KEY در ai_secrets.php. اگر IP سرور بلاک است، AI_PROXY_URL را تنظیم کنید.

TXT;
}
