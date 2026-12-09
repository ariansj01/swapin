<?php
/**
 * سواپین — هسته‌ی موتور تخمین: «ماژول عمومی» زیردسته (fallback).
 *
 * هر زیردسته‌ای که ماژول اختصاصی نداشته باشد (خودرو، املاک و …) با این ماژول عمومی
 * نرمال‌سازی می‌شود. هدف: هیچ زیردسته‌ای «نال» یا خارج از Pipeline نماند؛ رفتار نسبت به
 * سه دسته‌ی اصلی (دیجیتال/خودرو/املاک) سبک‌تر و best-effort است.
 *
 * همه‌ی واژه‌ها/آستانه‌ها از config می‌آید: `core.subcategory_defaults` (پیش‌فرض مشترک)
 * و سپس override هر زیردسته در `subcategories.<sub>`. هیچ مقدار جادویی داخل کد نیست.
 *
 * «خالص»: بدون DB/شبکه.
 */

declare(strict_types=1);

require_once __DIR__ . '/text.php';
require_once __DIR__ . '/canonical.php';
require_once __DIR__ . '/dedup.php';
require_once __DIR__ . '/quality.php';
require_once __DIR__ . '/features.php';
require_once __DIR__ . '/../config.php';

if (!function_exists('estimate_generic_cfg')) {
    /**
     * خواندن تنظیمات عمومی یک زیردسته: اول `subcategories.<sub>.<key>`، وگرنه
     * `core.subcategory_defaults.<key>`.
     */
    function estimate_generic_cfg(string $subcategory, string $key, mixed $default = null): mixed
    {
        if (function_exists('swaapin_estimate_subcategory_cfg')) {
            return swaapin_estimate_subcategory_cfg($subcategory, $key, $default);
        }
        $subcategory = strtolower(trim($subcategory));
        if ($subcategory !== '') {
            $v = swaapin_estimate_cfg('subcategories.' . $subcategory . '.' . $key, null);
            if ($v !== null) {
                return $v;
            }
        }
        return swaapin_estimate_cfg('core.subcategory_defaults.' . $key, $default);
    }
}

// ─────────────────────────────── schema ───────────────────────────────

if (!function_exists('estimate_generic_schema_for')) {
    /**
     * schema عمومی یک زیردسته: فیلدهای کانونیک + نقشه‌ی attributes + انواع آیتم.
     *
     * @return array<string,mixed>
     */
    function estimate_generic_schema_for(string $subcategory): array
    {
        $fields = estimate_generic_cfg($subcategory, 'schema_fields', []);
        $attrMap = estimate_generic_cfg($subcategory, 'attributes_map', []);
        return [
            'fields'         => is_array($fields) ? $fields : [],
            'attributes_map' => is_array($attrMap) ? $attrMap : [],
            'item_types'     => array_values(array_filter([
                swaapin_estimate_subcategory_item_type($subcategory),
                'unknown',
            ])),
        ];
    }
}

// ─────────────────────────────── cleaner ──────────────────────────────

if (!function_exists('estimate_generic_clean_price_int')) {
    /** تبدیل قیمت خام به عدد صحیح؛ غیرعددی/نامعتبر → null. */
    function estimate_generic_clean_price_int(mixed $v): ?int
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
        $s = estimate_text_normalize((string) $v);
        $s = preg_replace('/[^0-9]/', '', $s) ?? '';
        return $s === '' ? null : (int) $s;
    }
}

if (!function_exists('estimate_generic_has_any')) {
    /** آیا هر یک از کلیدواژه‌ها به‌صورت توکن در متن وجود دارد؟ */
    function estimate_generic_has_any(string $text, array $keywords): bool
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

if (!function_exists('estimate_generic_clean')) {
    /**
     * پاک‌سازی عمومی یک ردیف خام (قیمت/واحد/وضعیت/زمان) بر پایه‌ی config زیردسته.
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    function estimate_generic_clean(string $subcategory, array $raw): array
    {
        $title = trim((string) ($raw['title'] ?? ($raw['name'] ?? '')));
        $desc  = trim((string) ($raw['description'] ?? ''));
        $titleNorm = estimate_text_normalize($title);
        $descNorm  = estimate_text_normalize($desc);
        $attrs     = isset($raw['attrs']) && is_array($raw['attrs']) ? $raw['attrs'] : [];

        $priceRaw = array_key_exists('price', $raw) ? $raw['price'] : null;
        $priceInt = estimate_generic_clean_price_int($priceRaw);
        $priceNonNumeric = ($priceRaw !== null && $priceRaw !== '' && $priceInt === null);

        // واحد پول: فقط وقتی صریح باشد (ریال → تومان).
        $hayCurrency = $title . ' ' . $desc;
        foreach ($attrs as $k => $v) {
            if (is_scalar($v)) {
                $hayCurrency .= ' ' . (string) $k . ' ' . (string) $v;
            }
        }
        $curNorm = estimate_text_normalize($hayCurrency);
        $hasRial  = estimate_text_has_token($curNorm, 'ریال');
        $hasToman = estimate_text_has_token($curNorm, 'تومان');
        $currency = ($hasRial && !$hasToman) ? 'rial' : (($hasToman && !$hasRial) ? 'toman' : '');
        $priceToman = $priceInt;
        if ($priceInt !== null && $currency === 'rial') {
            $priceToman = (int) round($priceInt / 10);
        }

        $hay = $title . ' ' . $desc;
        $isInstallment = estimate_generic_has_any($hay, (array) estimate_generic_cfg($subcategory, 'installment_keywords', []));
        $isNegotiable  = estimate_generic_has_any($hay, (array) estimate_generic_cfg($subcategory, 'negotiable_keywords', []));

        $flags = (array) estimate_generic_cfg($subcategory, 'price_flags', []);
        $symbolicMax = (int) ($flags['symbolic_max'] ?? 3000000);
        $unitMin     = (int) ($flags['unit_suspect_min'] ?? 1000000000000);

        $priceFlag = 'ok';
        $reason    = '';
        if ($priceRaw === null || $priceRaw === '' || $priceRaw === false) {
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
            $reason    = 'قیمت غیرعددی.';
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
            $priceFlag = 'ok';
            $reason    = $isInstallment
                ? 'قیمت نقدی مستقل موجود است (فقط شرایط اقساط هم ذکر شده).'
                : 'قیمت معتبر.';
        }

        $nowTs = isset($raw['_now']) ? (int) $raw['_now'] : time();
        $postedTs  = isset($raw['posted_at']) && $raw['posted_at'] !== '' ? strtotime((string) $raw['posted_at']) : null;
        $scrapedTs = isset($raw['scraped_at']) && $raw['scraped_at'] !== '' ? strtotime((string) $raw['scraped_at']) : null;
        $ageSource = 'unknown';
        $ageRefTs  = null;
        if ($postedTs !== false && $postedTs !== null) {
            $ageSource = 'posted';
            $ageRefTs  = $postedTs;
        } elseif ($scrapedTs !== false && $scrapedTs !== null) {
            $ageSource = 'scraped';
            $ageRefTs  = $scrapedTs;
        }
        $ageDays = $ageRefTs === null ? null : max(0, (int) floor(($nowTs - $ageRefTs) / 86400));

        $conditionRaw = trim((string) ($raw['condition'] ?? ($attrs['وضعیت'] ?? '')));
        $condition = null;
        if ($conditionRaw !== '') {
            $cn = estimate_text_normalize($conditionRaw);
            foreach ((array) estimate_generic_cfg($subcategory, 'condition_map', []) as $k => $v) {
                if (estimate_text_normalize((string) $k) === $cn) {
                    $condition = (string) $v;
                    break;
                }
            }
        }

        return [
            'raw_id'       => $raw['raw_id'] ?? ($raw['ad_id'] ?? null),
            'source'       => strtolower(trim((string) ($raw['source'] ?? ''))),
            'source_id'    => (string) ($raw['ad_id'] ?? $raw['source_id'] ?? ''),
            'title'        => $title,
            'title_norm'   => $titleNorm,
            'description'  => $desc,
            'desc_norm'    => $descNorm,
            'attrs'        => $attrs,
            'city'         => $raw['city'] ?? null,
            'posted_at'    => $raw['posted_at'] ?? null,
            'scraped_at'   => $raw['scraped_at'] ?? null,
            'first_seen'   => $raw['first_seen_at'] ?? ($raw['first_seen'] ?? null),
            'url'          => (string) ($raw['url'] ?? ''),
            'condition_raw' => $conditionRaw,
            'condition'     => $condition,
            'age_days'      => $ageDays,
            'age_source'    => $ageSource,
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

// ─────────────────────────────── classifier ───────────────────────────

if (!function_exists('estimate_generic_classify')) {
    /**
     * طبقه‌بندی عمومی: برای زیردسته‌های بدون classifier اختصاصی، همه‌ی آیتم‌ها «نوع اصلی»
     * همان زیردسته برچسب می‌گیرند (بدون تفکیک لوازم/قطعه؛ best-effort).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    function estimate_generic_classify(string $subcategory, array $row): array
    {
        $primary = swaapin_estimate_subcategory_item_type($subcategory);
        return [
            'item_type'           => $primary !== '' ? $primary : 'unknown',
            'accessory_kind'      => '',
            'compatible_with'     => '',
            'classify_source'     => 'generic_default',
            'classify_confidence' => 0.5,
            'excluded_reason'     => '',
        ];
    }
}

// ─────────────────────────────── normalizer ───────────────────────────

if (!function_exists('estimate_generic_brand_lookup')) {
    /**
     * یافتن کلید کانونیک برند از متن بر پایه‌ی نقشه‌ی brand_canonical (اگر تعریف شده باشد).
     *
     * @param array<string,string> $map
     */
    function estimate_generic_brand_lookup(string $text, array $map): ?string
    {
        $norm = estimate_text_normalize($text);
        if ($norm === '' || $map === []) {
            return null;
        }
        $best = null;
        $bestLen = 0;
        foreach ($map as $alias => $canon) {
            $a = estimate_text_normalize((string) $alias);
            if ($a === '') {
                continue;
            }
            $hit = ($a === $norm) || str_contains($norm, $a) || estimate_text_has_token($norm, $a);
            if ($hit && mb_strlen($a) > $bestLen) {
                $best = (string) $canon;
                $bestLen = mb_strlen($a);
            }
        }
        return $best;
    }
}

if (!function_exists('estimate_generic_normalize')) {
    /**
     * نرمال‌سازی عمومی یک ردیف پاک‌شده به فیلدهای کانونیک + کلیدها + امتیاز کیفیت.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    function estimate_generic_normalize(string $subcategory, array $row): array
    {
        $titleNorm = (string) ($row['title_norm'] ?? estimate_text_normalize((string) ($row['title'] ?? '')));
        $attrs     = isset($row['attrs']) && is_array($row['attrs']) ? $row['attrs'] : [];

        // ایندکس نرمال‌شده‌ی attributes_map.
        $attrIndex = [];
        foreach ((array) estimate_generic_cfg($subcategory, 'attributes_map', []) as $rawKey => $spec) {
            $n = estimate_text_normalize((string) $rawKey);
            if ($n !== '' && is_array($spec)) {
                $attrIndex[$n] = $spec;
            }
        }

        $brand = null;
        $model = null;
        $city  = null;
        $condAttr = null;
        $features = [];
        $castAttr = static function (mixed $val, string $cast): mixed {
            $s = trim((string) $val);
            if ($s === '') {
                return null;
            }
            return match ($cast) {
                'int' => is_numeric($s) ? (int) $s : null,
                'float' => is_numeric($s) ? (float) $s : null,
                default => $s,
            };
        };
        foreach ($attrs as $k => $v) {
            if (!is_scalar($v)) {
                continue;
            }
            $n = estimate_text_normalize((string) $k);
            $spec = $attrIndex[$n] ?? null;
            if ($spec === null) {
                continue;
            }
            $val = trim((string) $v);
            if ($val === '') {
                continue;
            }
            $field = (string) ($spec['field'] ?? '');
            $cast = (string) ($spec['cast'] ?? 'string');
            $casted = $castAttr($val, $cast);
            if ($casted === null) {
                continue;
            }
            if ($field === 'brand' && $brand === null) {
                $brand = (string) $casted;
            } elseif ($field === 'model' && $model === null) {
                $model = (string) $casted;
            } elseif ($field === 'city' && $city === null) {
                $city = (string) $casted;
            } elseif ($field === 'condition' && $condAttr === null) {
                $condAttr = (string) $casted;
            }
            if ($field !== '' && !array_key_exists($field, $features)) {
                $features[$field] = $casted;
            }
        }
        if ($city === null && isset($row['city']) && $row['city'] !== '') {
            $city = (string) $row['city'];
        }

        $brandMap = (array) estimate_generic_cfg($subcategory, 'brand_canonical', []);
        $brandKey = null;
        if ($brand !== null) {
            $brandKey = $brandMap !== [] ? estimate_generic_brand_lookup($brand, $brandMap) : null;
            if ($brandKey === null) {
                $brandKey = estimate_text_slug($brand);
            }
        } elseif ($brandMap !== []) {
            $brandKey = estimate_generic_brand_lookup($titleNorm, $brandMap);
        }

        $modelText = ($model !== null && $model !== '') ? $model : $titleNorm;
        $modelClean = estimate_text_normalize($modelText);
        $canonKey = estimate_canonical_model_key((string) ($brandKey ?? ''), $modelClean);

        $condition = $row['condition'] ?? null;
        if ($condition === null && $condAttr !== null) {
            $cn = estimate_text_normalize($condAttr);
            foreach ((array) estimate_generic_cfg($subcategory, 'condition_map', []) as $k => $v) {
                if (estimate_text_normalize((string) $k) === $cn) {
                    $condition = (string) $v;
                    break;
                }
            }
        }

        $cls = $row;
        if (!isset($row['item_type'])) {
            $cls = estimate_generic_classify($subcategory, $row);
        }
        $itemType  = (string) ($cls['item_type'] ?? 'unknown');
        $excluded  = (string) ($cls['excluded_reason'] ?? '');
        $classConf = (float) ($cls['classify_confidence'] ?? 0.0);

        $source     = (string) ($row['source'] ?? '');
        $sourceId   = (string) ($row['source_id'] ?? '');
        $priceToman = isset($row['price_toman']) && is_numeric($row['price_toman']) ? (int) $row['price_toman'] : null;
        $priceFlag  = (string) ($row['price_flag'] ?? 'invalid');

        $dedupKey = estimate_dedup_key($source, $sourceId, $titleNorm, $canonKey['key']);
        $crossKey = estimate_cross_dup_key($canonKey['key'], $priceToman, ['condition' => $condition]);
        $urlHash  = ($row['url'] ?? '') !== '' ? sha1((string) $row['url']) : '';

        $primary = swaapin_estimate_subcategory_item_type($subcategory);
        $requireModel = (bool) estimate_generic_cfg($subcategory, 'require_canonical_model', true);
        $hasKey = $requireModel ? ($canonKey['key'] !== '') : ($city !== null && $city !== '');
        $includeInStats = ($priceFlag === 'ok' && $itemType === $primary && $excluded === '' && $hasKey);

        $unknownReason = '';
        if ($itemType === 'unknown') {
            $unknownReason = 'item_type_unknown';
        } elseif ($requireModel && ($brandKey === null || $brandKey === '')) {
            $unknownReason = 'brand_unknown';
        } elseif ($requireModel && $canonKey['key'] === '') {
            $unknownReason = 'model_unknown';
        } elseif (!$requireModel && ($city === null || $city === '')) {
            $unknownReason = 'location_unknown';
        }

        // ── Data Quality Score (وزن‌های DQS هسته تغییر نمی‌کنند؛ فقط سیگنال completeness) ──
        $cat = function_exists('swaapin_estimate_category_of')
            ? (string) (swaapin_estimate_category_of($subcategory) ?? 'generic')
            : 'generic';
        $featBag = array_merge($features, [
            'brand'     => $brandKey,
            'model'     => $canonKey['key'] !== '' ? $canonKey['key'] : ($modelClean !== '' ? $modelClean : null),
            'city'      => $city,
            'condition' => $condition,
        ]);
        $usedFeatureEngine = false;
        if (function_exists('estimate_features_evaluate_completeness') && $cat !== '') {
            $fEval = estimate_features_evaluate_completeness($cat, $featBag);
            if (($fEval['group_scores'] ?? []) !== []) {
                $completeness = (float) $fEval['score'];
                $usedFeatureEngine = true;
            }
        }
        if (!$usedFeatureEngine) {
            $dqWeights = (array) estimate_generic_cfg($subcategory, 'completeness_field_weights', ['brand' => 1.0, 'model' => 1.0]);
            $checkVals = [
                'brand'     => $brandKey,
                'model'     => $canonKey['key'] !== '' ? $canonKey['key'] : ($modelClean !== '' ? $modelClean : null),
                'city'      => $city,
                'condition' => $condition,
            ];
            foreach ($features as $f => $v) {
                if (!array_key_exists((string) $f, $checkVals)) {
                    $checkVals[(string) $f] = $v;
                }
            }
            $weightSum = 0.0;
            $weightHit = 0.0;
            foreach ($dqWeights as $f => $w) {
                $w = (float) $w;
                $weightSum += $w;
                $v = $checkVals[(string) $f] ?? null;
                if ($v !== null && $v !== '' && $v !== false) {
                    $weightHit += $w;
                }
            }
            $completeness = $weightSum > 0.0 ? $weightHit / $weightSum : 0.0;
        }

        $pvMap = (array) estimate_generic_cfg($subcategory, 'price_validity', []);
        $priceValidity = (float) ($pvMap[$priceFlag] ?? 0.0);
        $contradiction = ($priceToman !== null && $priceToman > 0 && $priceFlag === 'invalid');

        $signals = [
            'completeness'     => $completeness,
            'price_validity'   => $priceValidity,
            'model_confidence' => max(0.0, min(1.0, $classConf)),
            'recency'          => estimate_recency_score(
                isset($row['age_days']) && $row['age_days'] !== null ? (int) $row['age_days'] : null,
                (float) estimate_generic_cfg($subcategory, 'time_decay_tau_days', 60)
            ),
            'source_quality'   => estimate_source_quality($source),
            'consistency'      => $contradiction ? 0.0 : 1.0,
        ];
        $dq = estimate_data_quality_score($signals);

        $out = $row;
        $out['item_type']           = $itemType;
        $out['accessory_kind']      = '';
        $out['compatible_with']     = '';
        $out['classify_source']     = (string) ($cls['classify_source'] ?? 'generic_default');
        $out['classify_confidence'] = $classConf;
        $out['excluded_reason']     = $excluded;
        $out['brand']               = $brandKey;
        $out['model']               = $modelClean !== '' ? $modelClean : null;
        $out['variant']             = null;
        $out['storage_gb']          = null;
        $out['ram_gb']              = null;
        $out['battery_health']      = null;
        $out['body_condition']      = null;
        $out['registered']          = null;
        $out['warranty']            = null;
        $out['region_version']      = null;
        $out['is_original']         = null;
        $out['city']                = $city;
        $out['condition']           = $condition;
        $out['features_json']       = $features;
        $out['attributes_json']     = array_filter([
            'brand' => $brandKey, 'model' => $modelClean, 'city' => $city, 'condition' => $condition,
        ], static fn ($v) => $v !== null && $v !== '');
        $out['canonical_model_key'] = $canonKey['key'];
        $out['url_hash']            = $urlHash;
        $out['dedup_key']           = $dedupKey;
        $out['cross_dup_key']       = $crossKey;
        $out['include_in_stats']    = $includeInStats ? 1 : 0;
        $out['unknown_reason']      = $unknownReason;
        $out['data_quality_score']  = $dq['score'];
        $out['data_quality_signals'] = $dq['signals'];
        $out['norm_version']        = (string) swaapin_estimate_cfg('core.norm_version', '');

        return $out;
    }
}

// ─────────────────────────────── adjustments ──────────────────────────

if (!function_exists('estimate_generic_adjustments')) {
    /**
     * ضرایب تعدیل عمومی یک دسته: از `core.adjustment.coefficients.<category>`.
     * اگر خالی باشد ⇒ هیچ تعدیل ساختگی اعمال نمی‌شود (adjusted = base).
     *
     * @return array<string,mixed>
     */
    function estimate_generic_adjustments(string $category): array
    {
        $coef = swaapin_estimate_cfg('core.adjustment.coefficients.' . $category, []);
        return is_array($coef) ? $coef : [];
    }
}

// ─────────────────────────────── manifest ─────────────────────────────

if (!function_exists('estimate_generic_manifest')) {
    /**
     * ساخت manifest عمومی برای یک زیردسته‌ی بدون ماژول اختصاصی (منطبق با قرارداد).
     *
     * @return array<string,mixed>
     */
    function estimate_generic_manifest(string $subcategory): array
    {
        $sub = strtolower(trim($subcategory));
        $cat = swaapin_estimate_category_of($sub) ?? 'generic';
        return [
            'subcategory' => $sub,
            'category'    => $cat,
            'schema'      => static fn (): array => estimate_generic_schema_for($sub),
            'cleaner'     => static fn (array $raw): array => estimate_generic_clean($sub, $raw),
            'classifier'  => static fn (array $row): array => estimate_generic_classify($sub, $row),
            'normalizer'  => static fn (array $row): array => estimate_generic_normalize($sub, $row),
            'adjustments' => static fn (): array => estimate_generic_adjustments($cat),
        ];
    }
}
