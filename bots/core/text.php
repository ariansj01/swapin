<?php
/**
 * core/text.php — کمک‌تابع‌های متنی و قالب‌بندی فارسی.
 */

if (!function_exists('bot_esc')) {
    function bot_esc(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('bot_short')) {
    function bot_short(?string $s, int $len = 60): string
    {
        $s = trim((string) $s);
        if (mb_strlen($s, 'UTF-8') <= $len) {
            return $s;
        }
        return rtrim(mb_substr($s, 0, $len - 1, 'UTF-8')) . '…';
    }
}

if (!function_exists('bot_money')) {
    /** قالب‌بندی مبلغ به تومان با اعداد فارسی. */
    function bot_money($amount): string
    {
        $n = (float) $amount;
        if ($n <= 0) {
            return 'توافقی';
        }
        return number_format($n, 0, '.', ',') . ' تومان';
    }
}

if (!function_exists('bot_condition_label')) {
    function bot_condition_label(string $c): string
    {
        return match ($c) {
            'new'      => 'نو',
            'like_new' => 'در حد نو',
            'good'     => 'سالم',
            'fair'     => 'متوسط',
            'poor'     => 'کارکرده',
            default    => $c,
        };
    }
}

if (!function_exists('bot_mode_label')) {
    function bot_mode_label(string $m): string
    {
        return match ($m) {
            'swap' => 'معاوضه',
            'sell' => 'فروش',
            'both' => 'فروش/معاوضه',
            default => $m,
        };
    }
}

if (!function_exists('bot_phone_intl')) {
    /** نرمال‌سازی شماره به قالب بین‌المللی +98... (هم‌راستا با users.phone سایت). */
    function bot_phone_intl(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', normalize_digits($raw)) ?? '';
        if (str_starts_with($digits, '0098')) {
            $digits = substr($digits, 2);
        }
        if (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        }
        if (str_starts_with($digits, '9') && strlen($digits) === 10) {
            $digits = '0' . $digits;
        }
        if (!preg_match('/^09[0-9]{9}$/', $digits)) {
            return null;
        }
        return '+98' . substr($digits, 1);
    }
}

if (!function_exists('bot_phone_local')) {
    function bot_phone_local(string $intl): string
    {
        $digits = preg_replace('/\D+/', '', $normalized = normalize_digits($intl)) ?? '';
        if (str_starts_with($digits, '98') && strlen($digits) >= 12) {
            return '0' . substr($digits, 2);
        }
        return $digits;
    }
}

if (!function_exists('bot_price_range_label')) {
    function bot_price_range_label(?array $range): string
    {
        if (!$range) {
            return 'همه قیمت‌ها';
        }
        $min = (int) ($range[0] ?? 0);
        $max = (int) ($range[1] ?? 0);
        if ($min <= 0 && $max <= 0) {
            return 'همه قیمت‌ها';
        }
        if ($min > 0 && $max > 0) {
            return bot_money($min) . ' تا ' . bot_money($max);
        }
        if ($min > 0) {
            return 'بیش از ' . bot_money($min);
        }
        return 'کمتر از ' . bot_money($max);
    }
}

if (!function_exists('bot_listing_caption')) {
    /** ساخت متن جزئیات آگهی برای ارسال به‌عنوان caption. */
    function bot_listing_caption(array $l, bool $withDesc = true): string
    {
        $lines = [];
        $lines[] = '<b>' . bot_esc($l['title'] ?? '') . '</b>';
        $lines[] = '🗂 دسته: ' . bot_esc($l['cat_name'] ?? '—');

        $mode = (string) ($l['listing_mode'] ?? 'swap');
        if ($mode === 'sell' || $mode === 'both') {
            $lines[] = '💵 قیمت: ' . bot_money($l['sell_price'] ?? 0);
        } else {
            $lines[] = '💰 ارزش تقریبی: ' . bot_money($l['estimated_value'] ?? 0);
        }
        $lines[] = '🔄 نوع معامله: ' . bot_esc(bot_mode_label($mode));
        if (!empty($l['condition'])) {
            $lines[] = '📦 وضعیت: ' . bot_esc(bot_condition_label((string) $l['condition']));
        }
        $loc = trim((string) ($l['city'] ?? '')) . (!empty($l['neighborhood']) ? ' - ' . trim((string) $l['neighborhood']) : '');
        if ($loc !== '') {
            $lines[] = '📍 ' . bot_esc($loc);
        }
        if ($withDesc && !empty($l['description'])) {
            $lines[] = '';
            $lines[] = bot_esc(bot_short((string) $l['description'], 320));
        }
        if (!empty($l['want_in_return'])) {
            $lines[] = '';
            $lines[] = '🎁 در ازای: ' . bot_esc(bot_short((string) $l['want_in_return'], 120));
        }
        if (!empty($l['created_at'])) {
            $lines[] = '';
            $lines[] = '<i>' . bot_esc(timeago((string) $l['created_at'])) . '</i>';
        }
        $lines[] = '🆔 کد آگهی: ' . (int) ($l['id'] ?? 0);
        return implode("\n", $lines);
    }
}
