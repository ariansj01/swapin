<?php
/**
 * Listing content validation — regex, bad words, nonsense detection.
 */

function listing_bad_words(): array {
    return [
        'کس', 'کیر', 'جنده', 'حروم', 'لاشی', 'سگ', 'گوه',
        'fuck', 'shit', 'bitch', 'asshole', 'porn', 'xxx',
        'کلاهبرداری', 'ponzi', 'هرزنامه', 'اسکم', 'scam',
        'سود تضمینی', 'ضمانت سود', 'پولدار شو', 'میلیونر شو',
        'رایگان ۱۰۰', 'رایگان 100', 'هک', 'hack', 'crack',
    ];
}

function listing_contains_bad_word(string $text, string $word): bool {
    $text = trim($text);
    $word = trim($word);

    if ($text === '' || $word === '') {
        return false;
    }

    $escaped = preg_quote($word, '/');

    // Match full words/phrases only so short banned tokens like "کس"
    // do not incorrectly block normal words such as "مکس".
    $pattern = '/(?<![\p{L}\p{N}\x{0600}-\x{06FF}])' . $escaped . '(?![\p{L}\p{N}\x{0600}-\x{06FF}])/iu';

    return preg_match($pattern, $text) === 1;
}

function listing_nonsense_patterns(): array {
    return [
        '/لورم\s*ایپس/u'                          => 'متن آزمایشی (لورم ایپس) مجاز نیست',
        '/\b(?:asdf|qwerty|zxcv|test123|abc123)\b/iu' => 'متن آگهی نامعتبر یا آزمایشی است',
        '/(?:^|\s)(?:test|تست)(?:\s|$)/iu'        => 'عنوان یا توضیحات آزمایشی پذیرفته نمی‌شود',
        '/(.)\1{6,}/u'                            => 'تکرار بیش از حد یک کاراکتر مجاز نیست',
        '/^[\d\s\p{P}\p{S}]+$/u'                  => 'متن باید شامل حروف معتبر باشد',
        '/(?:یک\s*میلیارد|صد\s*در\s*صد\s*سود)/u' => 'ادعاهای غیرواقعی یا کلاهبرداری ممنوع است',
    ];
}

function validate_listing_content(array $fields): array {
    $errors = [];
    $title       = trim($fields['title'] ?? '');
    $description = trim($fields['description'] ?? '');
    $want        = trim($fields['want_in_return'] ?? '');
    $combined    = "$title $description $want";

    // ── Title ───────────────────────────────────────────────────────────────
    $titleLetterCount = preg_match_all('/[\p{L}]/u', $title);
    if ($titleLetterCount < 3) {
        $errors['title'] = 'عنوان باید حداقل ۳ حرف فارسی یا انگلیسی داشته باشد';
    } elseif (!preg_match('/^[\p{L}\p{N}\x{0600}-\x{06FF}\s\-\/\(\)\.,،\+&\']{5,200}$/u', $title)) {
        $errors['title'] = 'عنوان شامل کاراکترهای غیرمجاز است';
    } elseif (preg_match('/^[\d\s\p{P}]+$/u', $title)) {
        $errors['title'] = 'عنوان نباید فقط عدد و علامت باشد';
    }

    // ── Description ─────────────────────────────────────────────────────────
    $letterCount = preg_match_all('/[\p{L}]/u', $description);
    if ($letterCount < 10) {
        $errors['description'] = 'توضیحات باید متن واقعی و قابل فهم (حداقل ۱۰ حرف) باشد';
    } elseif (mb_strlen(preg_replace('/\s+/u', '', $description)) < 15) {
        $errors['description'] = 'توضیحات خیلی کوتاه یا نامفهوم است';
    }

    // ── Want in return ──────────────────────────────────────────────────────
    if ($want !== '' && mb_strlen($want) >= 10) {
        $wantLetterCount = preg_match_all('/[\p{L}]/u', $want);
        if ($wantLetterCount < 3) {
            $errors['want_in_return'] = 'بخش «در ازای» باید شامل حروف معتبر باشد';
        }
    }

    // ── Coherence: description should not be copy-paste of title ───────────
    if ($title !== '' && $description !== '') {
        $tNorm = mb_strtolower(preg_replace('/\s+/u', ' ', $title));
        $dNorm = mb_strtolower(preg_replace('/\s+/u', ' ', $description));
        if ($tNorm === $dNorm) {
            $errors['description'] = 'توضیحات نباید عین عنوان باشد — مشخصات کالا را بنویسید';
        } elseif (mb_strlen($description) < mb_strlen($title) * 1.5) {
            similar_text($tNorm, mb_substr($dNorm, 0, mb_strlen($tNorm) + 20), $pct);
            if ($pct > 85) {
                $errors['description'] = 'توضیحات باید جزئیات بیشتری نسبت به عنوان داشته باشد';
            }
        }
    }

    // ── Bad words ───────────────────────────────────────────────────────────
    $lower = mb_strtolower($combined);
    foreach (listing_bad_words() as $word) {
        if ($word === '') continue;
        if (listing_contains_bad_word($lower, mb_strtolower($word))) {
            $errors['content'] = 'متن آگهی شامل کلمات نامناسب یا ممنوع است';
            break;
        }
    }

    // ── Nonsense / scam patterns ────────────────────────────────────────────
    if (preg_match('/(?:https?:\/\/|www\.)/i', $title)) {
        $errors['title'] = 'قرار دادن لینک در عنوان مجاز نیست';
    } elseif (empty($errors['content'])) {
        foreach (listing_nonsense_patterns() as $pattern => $msg) {
            if (@preg_match($pattern, $combined) === 1) {
                $key = str_contains($msg, 'عنوان') ? 'title' : 'description';
                if (!isset($errors[$key])) {
                    $errors[$key] = $msg;
                }
                break;
            }
        }
    }

    // URL in description limit (max 2 links)
    if (preg_match_all('/(?:https?:\/\/|www\.)\S+/i', $description, $m) && count($m[0]) > 2) {
        $errors['description'] = 'حداکثر ۲ لینک در توضیحات مجاز است';
    }

    return $errors;
}

/** SQL fragment for publicly visible listings */
function listing_public_sql(string $alias = 'l'): string {
    return "{$alias}.status = 'active' AND {$alias}.review_status = 'approved'";
}

/**
 * ── موجودی واقعی صفحات لیستی (هستهٔ مشترک) ─────────────────────────────────
 * موجودی واقعی = آگهی فعال، تأییدشده، غیر-seed و یکتا در محدودهٔ همان صفحه.
 *  • آگهی seed (source = import/seed) و آگهی غیرفعال شمرده نمی‌شود.
 *  • آگهی تکمیلیِ سطح بالاتر (fallback) بخشی از دامنهٔ کوئری نیست و شمرده نمی‌شود.
 *  • نسخه‌های تکراری تأییدشدهٔ یک فروشنده برای «همان کالا» (فروشنده + دسته +
 *    عنوان نرمال‌شده) یک‌بار شمرده می‌شوند؛ دو آگهی متفاوت همان فروشنده جدا شمرده می‌شوند.
 * این توابع در listing_validator.php هستند تا مستقل از ترتیب لود seo.php در دسترس باشند.
 */
if (!function_exists('swaapin_listings_has_source')) {
    function swaapin_listings_has_source(): bool {
        static $has = null;
        if ($has === null) {
            $has = function_exists('db_has_column') && db_has_column('listings', 'source');
        }
        return $has;
    }
}

if (!function_exists('swaapin_real_listing_sql')) {
    /** شرط SQL آگهی «واقعی»: فعال + تأییدشده + غیرفروشی + غیر-seed. */
    function swaapin_real_listing_sql(string $alias = 'l'): string {
        $sql = listing_public_sql($alias) . " AND {$alias}.listing_mode != 'sell'";
        if (swaapin_listings_has_source()) {
            $sql .= " AND ({$alias}.source IS NULL OR {$alias}.source NOT IN ('import','seed'))";
        }
        return $sql;
    }
}

if (!function_exists('swaapin_real_listing_dedup_key_sql')) {
    /**
     * عبارت کلید یکتایی آگهی برای شمارش بدون تکرار:
     * CONCAT(user_id, '|', category_id, '|', عنوان نرمال‌شده).
     * نرمال‌سازی: کوچک‌حروف + حذف فاصله/نیم‌فاصله/نویسهٔ اتصال + یکسان‌سازی ی/ك/ـ.
     */
    function swaapin_real_listing_dedup_key_sql(string $alias = 'l'): string {
        $t = "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM({$alias}.title),"
            . " ' ', ''),"
            . " CHAR(226,128,140), ''),"
            . " CHAR(226,128,141), ''),"
            . " 'ي', 'ی'),"
            . " 'ك', 'ک'),"
            . " 'ـ', ''))";
        return "CONCAT(COALESCE({$alias}.user_id, 0), '|', {$alias}.category_id, '|', {$t})";
    }
}

function listing_review_label(string $status): string {
    return match ($status) {
        'pending'  => 'در انتظار تأیید',
        'approved' => 'تأیید شده',
        'rejected' => 'رد شده',
        default    => $status,
    };
}

function listing_review_badge(string $status): string {
    return match ($status) {
        'pending'  => 'warning',
        'approved' => 'success',
        'rejected' => 'danger',
        default    => 'info',
    };
}
