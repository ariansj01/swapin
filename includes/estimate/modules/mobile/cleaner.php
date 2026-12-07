<?php
/**
 * سواپین — cleaner زیردسته‌ی موبایل.
 *
 * قرارداد: estimate_mobile_clean(array $raw): array
 *   ورودی : یک ردیف خام (لایه‌ی raw = market_comps یا seed).
 *   خروجی : آرایه‌ی پاک‌شده با فیلدهای نرمال‌شده + قیمت اعتبارسنجی‌شده.
 *
 * مسئولیت‌ها:
 *   - نرمال‌سازی متن (عنوان/توضیحات/attributes) با هسته‌ی text.
 *   - استخراج و اعتبارسنجی قیمت: صفر/منفی/غیرعددی/نمادین/مشکوک/اقساطی/توافقی.
 *   - تعیین `price_flag` قابل‌ردیابی همراه با `price_reason`.
 *
 * قاعده‌ی مهم (طبق spec): «صرف وجود کلمه اقساطی نباید کورکورانه حذف کند». اگر قیمتِ
 * نقدی مستقل و عددی وجود دارد، قیمت معتبر می‌ماند و فقط `is_installment=true` می‌شود.
 *
 * «خالص»: بدون DB/شبکه. هیچ واژه‌ی جادویی داخل کد نیست (از config زیردسته).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/text.php';
require_once dirname(__DIR__, 2) . '/config.php';

if (!function_exists('estimate_mobile_clean')) {
    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    function estimate_mobile_clean(array $raw): array
    {
        $cfg = static fn (string $key, mixed $def = null): mixed
            => swaapin_estimate_cfg('subcategories.mobile.' . $key, $def);

        $title = trim((string) ($raw['title'] ?? ($raw['name'] ?? '')));
        $desc  = trim((string) ($raw['description'] ?? ''));
        $titleNorm = estimate_text_normalize($title);
        $descNorm  = estimate_text_normalize($desc);
        $attrs     = isset($raw['attrs']) && is_array($raw['attrs']) ? $raw['attrs'] : [];

        // ── قیمت خام ──
        $priceRaw = array_key_exists('price', $raw) ? $raw['price'] : null;
        $priceInt = estimate_clean_price_int($priceRaw);
        $priceNonNumeric = ($priceRaw !== null && $priceRaw !== '' && $priceInt === null);

        // ── واحد پول (ریال/تومان) ──
        $currency = estimate_clean_detect_currency($title . ' ' . $desc, $attrs);
        $priceToman = $priceInt;
        if ($priceInt !== null && $currency === 'rial') {
            $priceToman = (int) round($priceInt / 10); // ریال → تومان
        }

        // ── نشانه‌های متنی ──
        $hay = $title . ' ' . $desc;
        $isInstallment = estimate_clean_has_any($hay, (array) $cfg('installment_keywords', []));
        $isNegotiable  = estimate_clean_has_any($hay, (array) $cfg('negotiable_keywords', []));

        // ── تعیین price_flag (قابل‌ردیابی) ──
        $flags       = (array) $cfg('price_flags', []);
        $symbolicMax = (int) ($flags['symbolic_max'] ?? 3000000);
        $unitMin     = (int) ($flags['unit_suspect_min'] ?? 1000000000);

        $priceFlag = 'ok';
        $reason    = '';

        if ($priceRaw === null || $priceRaw === '' || $priceRaw === false) {
            // قیمت نقدی مستقل وجود ندارد.
            if ($isInstallment) {
                $priceFlag = 'installment';
                $reason    = 'قیمت نقدی مستقل موجود نیست؛ آگهی اقساطی است.';
            } elseif ($isNegotiable) {
                $priceFlag = 'negotiable';
                $reason    = 'قیمت توافقی (فاقد قیمت عددی قابل‌استفاده).';
            } else {
                $priceFlag = 'invalid';
                $reason    = 'قیمت موجود نیست.';
            }
        } elseif ($priceNonNumeric) {
            $priceFlag = $isNegotiable ? 'negotiable' : 'invalid';
            $reason    = 'قیمت غیرعددی («' . mb_substr((string) $priceRaw, 0, 24) . '»).';
        } elseif ($priceInt !== null && $priceInt <= 0) {
            $priceFlag = 'invalid';
            $reason    = 'قیمت صفر یا منفی.';
        } elseif ($priceToman !== null && $priceToman < $symbolicMax) {
            $priceFlag = 'symbolic';
            $reason    = 'مبلغ نمادین (زیر ' . number_format($symbolicMax) . ' تومان).';
        } elseif ($priceToman !== null && $priceToman >= $unitMin) {
            $priceFlag = 'unit_suspect';
            $reason    = 'مبلغ مشکوک به واحد (بیش از ' . number_format($unitMin) . ' تومان).';
        } else {
            // قیمت نقدی معقول و مشخص → معتبر، حتی اگر واژه‌ی «اقساطی» هم در متن باشد.
            $priceFlag = 'ok';
            $reason    = $isInstallment
                ? 'قیمت نقدی مستقل موجود است (فقط شرایط اقساط هم ذکر شده).'
                : 'قیمت معتبر.';
        }

        // ── زمان/سن (posted_at ← scraped_at ← unknown) ──
        $nowTs = isset($raw['_now']) ? (int) $raw['_now'] : time();
        $postedTs  = estimate_clean_ts($raw['posted_at'] ?? null);
        $scrapedTs = estimate_clean_ts($raw['scraped_at'] ?? null);
        $ageSource = 'unknown';
        $ageRefTs  = null;
        if ($postedTs !== null) {
            $ageSource = 'posted';
            $ageRefTs  = $postedTs;
        } elseif ($scrapedTs !== null) {
            $ageSource = 'scraped';
            $ageRefTs  = $scrapedTs;
        }
        $ageDays = $ageRefTs === null ? null : max(0, (int) floor(($nowTs - $ageRefTs) / 86400));

        // ── وضعیت (متن خام → کانونیک) ──
        $conditionRaw = trim((string) ($raw['condition'] ?? ($attrs['وضعیت'] ?? '')));
        $condition    = estimate_clean_condition($conditionRaw, (array) $cfg('condition_map', []));

        return [
            // هویت
            'raw_id'       => $raw['raw_id'] ?? ($raw['ad_id'] ?? null),
            'source'       => strtolower(trim((string) ($raw['source'] ?? ''))),
            'source_id'    => (string) ($raw['ad_id'] ?? $raw['source_id'] ?? ''),

            // متن
            'title'        => $title,
            'title_norm'   => $titleNorm,
            'description'  => $desc,
            'desc_norm'    => $descNorm,

            // خام (بی‌تغییر) — برای ردیابی
            'attrs'        => $attrs,
            'city'         => $raw['city'] ?? null,
            'posted_at'    => $raw['posted_at'] ?? null,
            'scraped_at'   => $raw['scraped_at'] ?? null,
            'first_seen'   => $raw['first_seen_at'] ?? ($raw['first_seen'] ?? null),
            'url'          => (string) ($raw['url'] ?? ''),

            // وضعیت/زمان
            'condition_raw' => $conditionRaw,
            'condition'     => $condition,
            'age_days'      => $ageDays,
            'age_source'    => $ageSource,

            // قیمت
            'price_raw'      => is_numeric($priceRaw) ? (int) $priceRaw : ($priceRaw === null ? null : (string) $priceRaw),
            'currency_raw'   => $currency,
            'price_toman'    => $priceToman,
            'price_flag'     => $priceFlag,
            'price_reason'   => $reason,
            'is_installment' => $isInstallment ? 1 : 0,
            'is_negotiable'  => $isNegotiable ? 1 : 0,
        ];
    }
}

if (!function_exists('estimate_clean_price_int')) {
    /** تبدیل مقدار خام قیمت به عدد صحیح؛ اگر غیرعددی/نامعتبر باشد → null. */
    function estimate_clean_price_int(mixed $v): ?int
    {
        if ($v === null || $v === '' || $v === false) {
            return null;
        }
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) round($v);
        }
        // رشته: حذف جداکننده/واحد؛ ارقام فارسی/عربی → ASCII.
        $s = estimate_text_normalize((string) $v);
        $s = preg_replace('/[^0-9]/', '', $s) ?? '';
        return $s === '' ? null : (int) $s;
    }
}

if (!function_exists('estimate_clean_detect_currency')) {
    /**
     * تشخیص واحد پول از متن/attrs. مبهم → رشته‌ی خالی (یعنی تومان فرض نشود، فقط خام).
     *
     * @param array<string,mixed> $attrs
     */
    function estimate_clean_detect_currency(string $text, array $attrs = []): string
    {
        $hay = estimate_text_normalize($text);
        foreach ($attrs as $k => $v) {
            if (is_scalar($v)) {
                $hay .= ' ' . estimate_text_normalize((string) $k . ' ' . (string) $v);
            }
        }
        $hasRial  = estimate_text_has_token($hay, 'ریال');
        $hasToman = estimate_text_has_token($hay, 'تومان');
        if ($hasRial && !$hasToman) {
            return 'rial';
        }
        if ($hasToman && !$hasRial) {
            return 'toman';
        }
        return '';
    }
}

if (!function_exists('estimate_clean_has_any')) {
    /** آیا هر یک از کلیدواژه‌ها به‌صورت توکن در متن وجود دارد؟ */
    function estimate_clean_has_any(string $text, array $keywords): bool
    {
        $norm = estimate_text_normalize($text);
        if ($norm === '') {
            return false;
        }
        foreach ($keywords as $kw) {
            $kw = (string) $kw;
            if ($kw !== '' && estimate_text_has_token($norm, $kw)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('estimate_clean_ts')) {
    /** تبدیل زمان خام به timestamp (null اگر نامعتبر باشد). */
    function estimate_clean_ts(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v)) {
            return $v;
        }
        $ts = strtotime((string) $v);
        return $ts === false ? null : $ts;
    }
}

if (!function_exists('estimate_clean_condition')) {
    /**
     * وضعیت خام → کانونیک با نرمال‌سازی کلید.
     *
     * @param array<string,mixed> $map
     */
    function estimate_clean_condition(string $raw, array $map): ?string
    {
        if ($raw === '') {
            return null;
        }
        $n = estimate_text_normalize($raw);
        foreach ($map as $k => $v) {
            if (estimate_text_normalize((string) $k) === $n) {
                return (string) $v;
            }
        }
        return null; // ناشناس → حدس نزن
    }
}

if (!function_exists('estimate_price_flag_with_outlier')) {
    /**
     * اعمال پرچم «پرت» (outlier) روی یک flag موجود، با مقایسه‌ی قیمت با میانه‌ی مدل.
     * اگر flag فعلی «ok» نباشد دست‌نخورده می‌ماند (پرچم‌های مهم‌تر اولویت دارند).
     */
    function estimate_price_flag_with_outlier(string $flag, ?int $priceToman, ?int $median, array $outlierCfg): string
    {
        if ($flag !== 'ok' || $priceToman === null || $median === null || $median <= 0) {
            return $flag;
        }
        $low  = (float) ($outlierCfg['low_factor'] ?? 0.35);
        $high = (float) ($outlierCfg['high_factor'] ?? 3.0);
        if ($priceToman < $median * $low || $priceToman > $median * $high) {
            return 'outlier';
        }
        return $flag;
    }
}
