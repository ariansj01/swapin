<?php
/**
 * سواپین — Pipeline مرکزی تخمین قیمت (مرحله ۸).
 *
 * این ماژول «هماهنگ‌کننده» است: موتورهای مراحل قبلی را با ترتیب صحیح اجرا می‌کند و
 * آن‌ها را به یک پاسخ استاندارد تبدیل می‌کند. هیچ‌کدام از موتورها بازنویسی یا تغییر
 * نمی‌شوند؛ اینجا فقط فراخوانی و ترکیب خروجی‌ها انجام می‌شود.
 *
 * ترتیب اجرا (spec بخش ۲):
 *   ۱) اعتبارسنجی ورودی
 *   ۲) Retriever (نمونه‌های داخلی)
 *   ۳) Data Sufficiency (کفایت داده)
 *   ۴) External Fetch (فقط اگر داده‌ی داخلی ناکافی باشد)
 *   ۵) ادغام کنترل‌شده‌ی نمونه‌های داخلی/خارجی
 *   ۶) Price Engine (قیمت پایه)
 *   ۷) Adjustment Engine (تعدیل)
 *   ۸) AI Supervisor (کیفیت/تناقض — خطا هرگز محاسبه را متوقف نمی‌کند)
 *   ۹) Confidence Engine
 *  ۱۰) ساخت پاسخ نهایی
 *
 * اصول:
 *   - خطای هر مرحله «مستقل و قابل‌تشخیص» است و در `pipeline.stages` ثبت می‌شود.
 *   - خطای AI و خطای External هرگز باعث شکست قیمت‌گذاری نمی‌شوند.
 *   - در نبود داده‌ی کافی، قیمت ساختگی تولید نمی‌شود (estimated_price = null).
 *   - Supervisor=rejected ⇒ نتیجه «علامت‌گذاری» و ارجاع به بررسی انسانی می‌شود.
 *   - «Trend» و «Evaluation» در درخواست عادی اجرا نمی‌شوند (سرویس‌های مستقل تحلیلی).
 *   - این ماژول «خالصِ هماهنگ‌کننده» است: هیچ نوشتنی روی DB ندارد و قیمت را تغییر نمی‌دهد.
 *     (تنها در حالت واقعی، Retriever از DB فقط SELECT می‌خواند و External پیش‌فرض خاموش است.)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/retriever.php';
require_once __DIR__ . '/sufficiency.php';
require_once __DIR__ . '/external.php';
require_once __DIR__ . '/pricing.php';
require_once __DIR__ . '/adjustment.php';
require_once __DIR__ . '/supervisor.php';
require_once __DIR__ . '/confidence.php';
require_once __DIR__ . '/features.php';

if (!function_exists('estimate_orchestrator_cfg')) {
    /** خواندن یک مسیر تنظیمات Orchestrator (زیر core.orchestrator). */
    function estimate_orchestrator_cfg(string $key, mixed $default = null): mixed
    {
        return swaapin_estimate_cfg('core.orchestrator.' . $key, $default);
    }
}

if (!function_exists('estimate_orchestrator_version')) {
    /** نسخه‌ی موتور (برای ثبت تاریخچه و ارزیابی آینده). */
    function estimate_orchestrator_version(): string
    {
        return (string) estimate_orchestrator_cfg('version', 'orch-1');
    }
}

if (!function_exists('estimate_pipeline_action_rank')) {
    /** رتبه‌ی اقدام پیشنهادی (برای انتخاب محافظه‌کارانه‌ترین). */
    function estimate_pipeline_action_rank(string $action): int
    {
        return match ($action) {
            'manual_check' => 2,
            'review'       => 1,
            default        => 0, // accept
        };
    }
}

if (!function_exists('estimate_pipeline_validate_input')) {
    /**
     * اعتبارسنجی ورودی کاربر (مرحله ۱). هیچ کوئری/شبکه‌ای انجام نمی‌دهد.
     *
     * @param array<string,mixed> $input
     * @return array{ok:bool,error:string,errors:array<string,string>,normalized:array<string,mixed>,category:string,subcategory:string}
     */
    function estimate_pipeline_validate_input(array $input, array $opts = []): array
    {
        $maxBytes = (int) ($opts['max_input_bytes'] ?? estimate_orchestrator_cfg('max_input_bytes', 16384));
        $encoded  = json_encode($input, JSON_UNESCAPED_UNICODE);
        if (is_string($encoded) && strlen($encoded) > $maxBytes) {
            return ['ok' => false, 'error' => 'payload_too_large', 'errors' => [], 'normalized' => [], 'category' => '', 'subcategory' => ''];
        }

        $normalized  = estimate_retriever_normalize_input($input);
        $subcategory = (string) ($normalized['subcategory'] ?? '');
        $category    = (string) ($input['category'] ?? '');
        if ($category === '' && $subcategory !== '' && function_exists('swaapin_estimate_category_of')) {
            $cat = swaapin_estimate_category_of($subcategory);
            $category = is_string($cat) ? $cat : '';
        }

        $errors = [];
        if ($subcategory === '') {
            $errors['subcategory'] = 'required';
        } elseif ($category === '') {
            $errors['subcategory'] = 'unknown';
        }
        $keyFields = ['brand', 'model'];
        if ($subcategory !== '' && function_exists('swaapin_estimate_subcategory_cfg')) {
            $cfgKeys = swaapin_estimate_subcategory_cfg($subcategory, 'canonical_key_fields', ['brand', 'model']);
            if (is_array($cfgKeys) && $cfgKeys !== []) {
                $keyFields = array_values(array_map('strval', $cfgKeys));
            }
        }
        $feat = (isset($input['features']) && is_array($input['features'])) ? $input['features'] : [];
        $fieldVal = static function (array $input, array $feat, string $field): string {
            $v = $input[$field] ?? ($feat[$field] ?? '');
            return is_scalar($v) ? trim((string) $v) : '';
        };
        foreach ($keyFields as $field) {
            if ($fieldVal($input, $feat, $field) === '') {
                $errors[$field] = 'required';
            }
        }

        if ($errors !== []) {
            return [
                'ok' => false,
                'error' => isset($errors['subcategory']) ? 'invalid_category' : 'invalid_input',
                'errors' => $errors,
                'normalized' => $normalized,
                'category' => $category,
                'subcategory' => $subcategory,
            ];
        }

        return [
            'ok' => true, 'error' => '', 'errors' => [],
            'normalized' => $normalized,
            'category' => $category,
            'subcategory' => $subcategory,
        ];
    }
}

if (!function_exists('estimate_pipeline_stage_is_error')) {
    /** آیا کد خطای مرحله، «خطای واقعی» است یا فقط اعلان غیرکشنده؟ */
    function estimate_pipeline_stage_is_error(string $code): bool
    {
        return in_array($code, ['retriever_error', 'input_error'], true);
    }
}

if (!function_exists('estimate_pipeline_run')) {
    /**
     * اجرای کامل Pipeline تخمین.
     *
     * @param array<string,mixed> $input ورودی کاربر (subcategory/brand/model/… + ویژگی‌ها).
     * @param array<string,mixed> $opts  تنظیمات اجرا. برای تست، می‌توان مراحل را تزریق کرد:
     *        - retriever_output: خروجی آماده‌ی Retriever (Mock)
     *        - fetcher: callable(int $level,int $limit):list<row> (Mock/سفارشی)
     *        - external_enabled: bool (پیش‌فرض خاموش)
     *        - external opts (transport/fetcher/no_cache/…)
     *        - include_trend: bool (پیش‌فرض خاموش)
     *
     * @return array<string,mixed> پاسخ استاندارد (spec بخش ۵) + بلوک explainability «pipeline».
     */
    function estimate_pipeline_run(array $input, array $opts = []): array
    {
        $started  = microtime(true);
        $currency = (string) ($opts['currency'] ?? estimate_orchestrator_cfg('default_currency', 'IRT'));
        $version  = estimate_orchestrator_version();

        $stages  = [];   // explainability: وضعیت هر مرحله
        $warnings = [];
        $limitations = [];

        // ── مرحله ۱: اعتبارسنجی ورودی ─────────────────────────────────────────
        $val = estimate_pipeline_validate_input($input, $opts);
        $stages['validate'] = [
            'status' => $val['ok'] ? 'ok' : 'error',
            'error'  => $val['ok'] ? null : $val['error'],
            'errors' => $val['errors'],
        ];

        if (!$val['ok']) {
            return estimate_pipeline_response([
                'status'            => 'error',
                'category'          => $val['category'],
                'estimated_price'   => null,
                'price_range'       => null,
                'confidence_score'  => null,
                'confidence_level'  => 'unavailable',
                'currency'          => $currency,
                'sample_count'      => 0,
                'data_source_summary' => ['internal' => 0, 'external' => 0, 'external_used' => false, 'sources' => []],
                'market_trend'      => null,
                'warnings'          => $warnings,
                'limitations'       => ['invalid_input'],
                'explanation'       => ['error' => $val['error'], 'field_errors' => $val['errors']],
                'recommended_action' => 'review',
                'engine'            => ['version' => $version, 'currency' => $currency],
                'pipeline'          => ['stages' => $stages, 'elapsed_ms' => round((microtime(true) - $started) * 1000, 2)],
            ]);
        }

        $normalized  = $val['normalized'];
        $category    = $val['category'];
        $subcategory = $val['subcategory'];
        // ورودی ویژگی‌محور برای Adjustment (نرمال‌شده بر ورودی خام اولویت دارد).
        $itemInput   = array_merge($input, $normalized, ['category' => $category]);
        if (function_exists('estimate_features_evaluate_completeness')) {
            $featBag = array_merge($itemInput, is_array($itemInput['features'] ?? null) ? $itemInput['features'] : []);
            $featEval = estimate_features_evaluate_completeness($category, $featBag);
            if ($featEval['missing_mandatory'] !== []) {
                $limitations[] = 'missing_mandatory:' . implode(',', $featEval['missing_mandatory']);
            }
            $outputKind = function_exists('swaapin_estimate_cfg')
                ? swaapin_estimate_cfg('core.category_defaults.' . $category . '.output_kind', 'price')
                : 'price';
            if (is_string($outputKind) && $outputKind !== 'price') {
                $limitations[] = 'specialized_engine_partial:' . $outputKind;
            }
        }

        // ── مرحله ۲: Retriever (نمونه‌های داخلی) ──────────────────────────────
        $retrieverOut = null;
        try {
            if (isset($opts['retriever_output']) && is_array($opts['retriever_output'])) {
                $retrieverOut = $opts['retriever_output'];
            } elseif (isset($opts['fetcher']) && is_callable($opts['fetcher'])) {
                $retrieverOut = estimate_retriever_search_with($input, $opts['fetcher'], $opts);
            } else {
                $retrieverOut = estimate_retriever_search($input, $opts);
            }
            $retrieverOut['query'] = is_array($retrieverOut['query'] ?? null) ? $retrieverOut['query'] : $normalized;
            $retrieverOut['query']['category'] = $category;
            $stages['retriever'] = [
                'status' => 'ok',
                'error'  => null,
                'count'  => (int) ($retrieverOut['summary']['count'] ?? count($retrieverOut['results'] ?? [])),
                'level_used' => $retrieverOut['level_used'] ?? null,
            ];
        } catch (Throwable $e) {
            $retrieverOut = [
                'query' => $normalized + ['category' => $category],
                'level_used' => null,
                'level_used_name' => '',
                'insufficient_reason' => 'retriever_error',
                'results' => [],
                'summary' => ['count' => 0, 'per_level_counts' => [], 'avg_dqs' => 0.0, 'avg_similarity' => 0.0],
                'log' => ['levels' => [], 'total_fetched' => 0],
            ];
            $stages['retriever'] = ['status' => 'error', 'error' => 'retriever_error', 'count' => 0];
            $limitations[] = 'retriever_unavailable';
        }

        // ── مرحله ۳: Data Sufficiency ─────────────────────────────────────────
        $suffOut = estimate_sufficiency_evaluate($retrieverOut, $opts + ['category' => $category]);
        $stages['sufficiency'] = ['status' => 'ok', 'error' => null, 'result' => (string) ($suffOut['status'] ?? ''), 'reasons' => (array) ($suffOut['reasons'] ?? [])];

        // ── مرحله ۴: External Fetch (فقط در صورت ناکافی بودنِ داخلی) ───────────
        $externalOut  = null;
        $externalErr  = '';
        try {
            $extOpts = $opts;
            $extOpts['enabled'] = array_key_exists('external_enabled', $opts)
                ? (bool) $opts['external_enabled']
                : (bool) estimate_orchestrator_cfg('external_default_enabled', false);
            $externalOut = estimate_external_run($retrieverOut, $extOpts);
            $stages['external'] = [
                'status'   => 'ok',
                'error'    => null,
                'used'     => (bool) ($externalOut['external_used'] ?? false),
                'external_error' => (string) ($externalOut['external']['error'] ?? ''),
                'fetched'  => (int) ($externalOut['external']['fetched'] ?? 0),
                'accepted' => (int) ($externalOut['external']['accepted'] ?? 0),
            ];
        } catch (Throwable $e) {
            // خطای External نباید در صورت وجود داده‌ی داخلی باعث شکست شود.
            $externalOut = null;
            $externalErr = 'external_error';
            $stages['external'] = ['status' => 'error', 'error' => 'external_error', 'used' => false];
            $limitations[] = 'external_unavailable_internal_only';
        }
        $extError = (string) ($externalOut['external']['error'] ?? '');
        if ($extError !== '' && $extError !== 'external_disabled') {
            $limitations[] = 'external_note:' . $extError;
        }

        // ── مرحله ۵: ادغام کنترل‌شده (نتیجه‌ی Merged از External) ─────────────
        if ($externalOut !== null && isset($externalOut['merged']['results'])) {
            $effResults = (array) $externalOut['merged']['results'];
            $effSuff    = (array) ($externalOut['final_sufficiency'] ?? $suffOut);
            $externalUsed = (bool) ($externalOut['external_used'] ?? false);
            $effSummary = [
                'count'          => (int) ($externalOut['merged']['count'] ?? count($effResults)),
                'avg_similarity' => (float) ($externalOut['merged']['avg_similarity'] ?? 0.0),
                'avg_dqs'        => (float) ($externalOut['merged']['avg_dqs'] ?? 0.0),
            ];
        } else {
            $effResults   = (array) ($retrieverOut['results'] ?? []);
            $effSuff      = $suffOut;
            $externalUsed = false;
            $effSummary   = [
                'count'          => (int) ($retrieverOut['summary']['count'] ?? count($effResults)),
                'avg_similarity' => (float) ($retrieverOut['summary']['avg_similarity'] ?? 0.0),
                'avg_dqs'        => (float) ($retrieverOut['summary']['avg_dqs'] ?? 0.0),
            ];
        }
        $combined = $retrieverOut;
        $combined['results'] = $effResults;
        $combined['summary'] = $effSummary + ['per_level_counts' => (array) ($retrieverOut['summary']['per_level_counts'] ?? [])];
        $stages['merge'] = ['status' => 'ok', 'error' => null, 'count' => count($effResults), 'external_used' => $externalUsed];

        // ── مرحله ۶: Price Engine ─────────────────────────────────────────────
        $pricingOut = [];
        try {
            $pricingOut = estimate_price_engine_calculate($combined, $opts);
            $stages['pricing'] = [
                'status' => 'ok', 'error' => null,
                'insufficient' => (bool) ($pricingOut['insufficient_data'] ?? true),
                'reason' => (string) ($pricingOut['insufficient_reason'] ?? ''),
                'base_price' => $pricingOut['base_price'] ?? null,
            ];
        } catch (Throwable $e) {
            $pricingOut = ['base_price' => null, 'insufficient_data' => true, 'insufficient_reason' => 'pricing_error', 'calculation_warnings' => []];
            $stages['pricing'] = ['status' => 'error', 'error' => 'pricing_error'];
            $limitations[] = 'pricing_failed';
        }

        // ── مرحله ۷: Adjustment Engine ────────────────────────────────────────
        $adjOut = [];
        try {
            $adjOut = estimate_adjustment_engine_calculate($pricingOut, $itemInput, $opts + ['samples' => $effResults]);
            $stages['adjustment'] = [
                'status' => 'ok', 'error' => null,
                'adjusted_price' => $adjOut['adjusted_price'] ?? null,
                'total_ratio' => $adjOut['total_adjustment_ratio'] ?? 0.0,
            ];
        } catch (Throwable $e) {
            $adjOut = ['adjusted_price' => $pricingOut['base_price'] ?? null, 'adjustment_reasons' => [], 'warnings' => ['adjustment_error']];
            $stages['adjustment'] = ['status' => 'error', 'error' => 'adjustment_error', 'adjusted_price' => $adjOut['adjusted_price']];
            $limitations[] = 'adjustment_failed_base_only';
        }
        foreach ((array) ($adjOut['warnings'] ?? []) as $w) {
            $warnings[] = 'adjustment:' . (string) $w;
        }

        // ── context مشترک برای Supervisor و Confidence ───────────────────────
        $context = [
            'category'      => $category,
            'item'          => $itemInput,
            'retriever'     => $combined,
            'sufficiency'   => $effSuff,
            'pricing'       => $pricingOut,
            'adjustment'    => $adjOut,
            'external'      => (array) ($externalOut['external'] ?? []),
            'external_used' => $externalUsed,
        ];

        // ── مرحله ۸: AI Supervisor (خطا هرگز قیمت را متوقف نمی‌کند) ───────────
        $supOut = [];
        if (isset($opts['supervisor_output']) && is_array($opts['supervisor_output'])) {
            // تزریقِ خروجی Supervisor (فقط برای تست) — رفتار Pipeline تغییر نمی‌کند.
            $supOut = $opts['supervisor_output'];
            $stages['supervisor'] = [
                'status' => 'ok', 'error' => null,
                'verdict' => (string) ($supOut['status'] ?? ''),
                'risk' => (int) ($supOut['risk_score'] ?? 0),
                'ai_status' => (string) ($supOut['supervision']['ai_status'] ?? ''),
                'injected' => true,
            ];
            foreach ((array) ($supOut['warnings'] ?? []) as $w) {
                $warnings[] = 'supervisor:' . (string) $w;
            }
        } else {
            try {
                $supOut = estimate_supervisor_run($context, $opts);
                $stages['supervisor'] = [
                    'status' => 'ok', 'error' => null,
                    'verdict' => (string) ($supOut['status'] ?? ''),
                    'risk' => (int) ($supOut['risk_score'] ?? 0),
                    'ai_status' => (string) ($supOut['supervision']['ai_status'] ?? ''),
                ];
                foreach ((array) ($supOut['warnings'] ?? []) as $w) {
                    $warnings[] = 'supervisor:' . (string) $w;
                }
            } catch (Throwable $e) {
                $supOut = [
                    'status' => 'passed', 'risk_score' => 0, 'warnings' => [], 'detected_issues' => [],
                    'explanation' => 'supervisor_unavailable', 'recommended_action' => 'accept',
                    'supervision' => ['enabled' => false, 'ai_status' => 'unavailable', 'signals' => []],
                ];
                $stages['supervisor'] = ['status' => 'error', 'error' => 'supervisor_error'];
                $warnings[] = 'supervisor:unavailable';
            }
        }
        $context['supervisor'] = $supOut;

        // خطای AI در Supervisor: فقط هشدار، بدون توقف.
        $aiStatus = (string) ($supOut['supervision']['ai_status'] ?? '');
        if (in_array($aiStatus, ['error', 'unavailable', 'invalid_output', 'rate_limited'], true)) {
            $warnings[] = 'ai_supervisor:' . $aiStatus;
        }

        // ── مرحله ۹: Confidence Engine ────────────────────────────────────────
        $confOut = [];
        try {
            $confOut = estimate_confidence_run($context, $opts);
            $stages['confidence'] = [
                'status' => 'ok', 'error' => null,
                'score' => $confOut['confidence_score'] ?? null,
                'level' => (string) ($confOut['confidence_level'] ?? ''),
            ];
        } catch (Throwable $e) {
            $confOut = ['confidence_score' => null, 'confidence_level' => 'unavailable', 'limitations' => ['confidence_error'], 'recommended_action' => 'review'];
            $stages['confidence'] = ['status' => 'error', 'error' => 'confidence_error'];
        }
        $limitations = array_merge($limitations, (array) ($confOut['limitations'] ?? []), (array) ($suffOut['reasons'] ?? []));

        // ── تعیین قیمت نهایی ─────────────────────────────────────────────────
        $basePrice = $pricingOut['base_price'] ?? null;
        $adjPrice  = $adjOut['adjusted_price'] ?? null;
        $insufficient = (bool) ($pricingOut['insufficient_data'] ?? true)
            || $basePrice === null
            || (int) $basePrice <= 0;

        // گیت دسته: تخمین قطعی فقط برای دسته‌های مجاز.
        $definiteCats = (array) estimate_orchestrator_cfg('definite_categories', ['digital']);
        $categoryAllowed = in_array($category, $definiteCats, true);

        $estimated = null;
        $status    = 'insufficient_data';
        if ($insufficient) {
            $limitations[] = 'insufficient_data:' . (string) ($pricingOut['insufficient_reason'] ?? 'unknown');
        } elseif (!$categoryAllowed) {
            // خودرو/املاک تا آماده‌شدن Normalizer اختصاصی: تخمین قطعی تولید نمی‌شود.
            $limitations[] = 'definite_estimate_not_enabled_for_category:' . $category;
        } else {
            $estimated = (int) round((float) $adjPrice);
            $status    = 'ok';
        }

        // Supervisor=rejected ⇒ علامت‌گذاری برای بررسی انسانی.
        $supStatus = (string) ($supOut['status'] ?? 'passed');
        if ($supStatus === 'rejected') {
            $status = (string) estimate_orchestrator_cfg('rejected_status', 'flagged');
            $limitations[] = 'supervisor_rejected_manual_review';
        } elseif ($supStatus === 'warning') {
            $limitations[] = 'supervisor_warning';
        }

        // ── بازه‌ی قیمت (فقط در صورت پشتیبانی معتبر) ─────────────────────────
        $priceRange = null;
        if ($estimated !== null && (bool) estimate_orchestrator_cfg('price_range.enabled', true)) {
            $q1 = $adjOut['base_price'] ?? null; // مبنا
            $lo = $pricingOut['q1'] ?? null;
            $hi = $pricingOut['q3'] ?? null;
            if (is_numeric($lo) && is_numeric($hi) && (float) $lo > 0 && (float) $hi > 0 && (float) $hi >= (float) $lo) {
                $priceRange = [
                    'low'      => (int) round((float) $lo),
                    'high'     => (int) round((float) $hi),
                    'currency' => $currency,
                ];
            }
        }

        // ── اقدام پیشنهادی (محافظه‌کارانه‌ترین) ───────────────────────────────
        $action = (string) ($confOut['recommended_action'] ?? 'review');
        if ($supStatus === 'rejected') {
            $action = (string) estimate_orchestrator_cfg('rejected_action', 'manual_check');
        } elseif ($supStatus === 'warning') {
            if (estimate_pipeline_action_rank($action) < estimate_pipeline_action_rank('review')) {
                $action = 'review';
            }
        }
        if ($status === 'insufficient_data' && estimate_pipeline_action_rank($action) < estimate_pipeline_action_rank('review')) {
            $action = 'review';
        }

        $stages['response'] = ['status' => 'ok'];

        return estimate_pipeline_response([
            'status'           => $status,
            'category'         => $category,
            'estimated_price'  => $estimated,
            'price_range'      => $priceRange,
            'confidence_score' => $confOut['confidence_score'] ?? null,
            'confidence_level' => (string) ($confOut['confidence_level'] ?? 'unavailable'),
            'currency'         => $currency,
            'sample_count'     => count($effResults),
            'data_source_summary' => [
                'internal'      => count((array) ($retrieverOut['results'] ?? [])),
                'external'      => (int) ($externalOut['external']['accepted'] ?? 0),
                'external_used' => $externalUsed,
                'sources'       => estimate_pipeline_sources($effResults),
            ],
            'market_trend'     => estimate_pipeline_maybe_trend($effResults, $category, $opts),
            'warnings'         => array_values(array_unique(array_filter($warnings, static fn ($w) => $w !== ''))),
            'limitations'      => array_values(array_unique(array_filter($limitations, static fn ($l) => $l !== ''))),
            'explanation'      => [
                'sufficiency'  => ['status' => (string) ($effSuff['status'] ?? ''), 'reasons' => (array) ($effSuff['reasons'] ?? [])],
                'pricing'      => [
                    'base_price'   => $pricingOut['base_price'] ?? null,
                    'method'       => (string) ($pricingOut['calculation_method'] ?? ''),
                    'valid_count'  => (int) ($pricingOut['valid_sample_count'] ?? 0),
                    'excluded_count' => (int) ($pricingOut['excluded_sample_count'] ?? 0),
                    'outlier_count'  => (int) ($pricingOut['outlier_count'] ?? 0),
                    'insufficient_reason' => (string) ($pricingOut['insufficient_reason'] ?? ''),
                    'min_price'    => $pricingOut['min_price'] ?? null,
                    'median_price' => $pricingOut['median_price'] ?? null,
                    'max_price'    => $pricingOut['max_price'] ?? null,
                    'q1'           => $pricingOut['q1'] ?? null,
                    'q3'           => $pricingOut['q3'] ?? null,
                ],
                'adjustment'   => [
                    'adjusted_price' => $adjOut['adjusted_price'] ?? null,
                    'total_ratio'    => $adjOut['total_adjustment_ratio'] ?? 0.0,
                    'applied_count'  => count((array) ($adjOut['applied_adjustments'] ?? [])),
                    'reasons'        => (array) ($adjOut['adjustment_reasons'] ?? []),
                ],
                'supervisor'   => [
                    'status' => $supStatus,
                    'risk_score' => (int) ($supOut['risk_score'] ?? 0),
                    'issues' => array_map(static fn ($i) => [
                        'code' => (string) ($i['code'] ?? ''), 'severity' => (string) ($i['severity'] ?? ''),
                    ], (array) ($supOut['detected_issues'] ?? [])),
                    'ai_status' => $aiStatus,
                ],
                'confidence'   => [
                    'score'  => $confOut['confidence_score'] ?? null,
                    'level'  => (string) ($confOut['confidence_level'] ?? ''),
                    'groups' => (array) ($confOut['confidence']['groups'] ?? []),
                ],
                'external'     => [
                    'used' => $externalUsed,
                    'error' => $externalErr !== '' ? $externalErr : (string) ($externalOut['external']['error'] ?? ''),
                ],
                'currency'     => $currency,
            ],
            'recommended_action' => $action,
            'engine'           => ['version' => $version, 'currency' => $currency],
            'pipeline'         => ['stages' => $stages, 'elapsed_ms' => round((microtime(true) - $started) * 1000, 2)],
        ]);
    }
}

if (!function_exists('estimate_pipeline_sources')) {
    /**
     * خلاصه‌ی منابع داده‌ی نمونه‌ها.
     *
     * قانون پروژه: نام منبع واقعی (divar/sheypoor/torob/…) هرگز نباید به کاربر افشا شود؛
     * همه‌ی منابع با برچسب واحد «swaapin» گزارش می‌شوند. تفکیک داخلی/خارجی صرفاً از طریق
     * فیلدهای internal/external/external_used در data_source_summary انجام می‌شود.
     */
    function estimate_pipeline_sources(array $results): array
    {
        $count = 0;
        foreach ($results as $r) {
            if (is_array($r)) {
                $count++;
            }
        }
        return $count > 0 ? ['swaapin' => $count] : [];
    }
}

if (!function_exists('estimate_pipeline_maybe_trend')) {
    /**
     * اجرای «Market Trend» فقط در صورت درخواست صریح (پیش‌فرض خاموش).
     * این تابع مستقل تحلیلی است و قیمت را تغییر نمی‌دهد.
     */
    function estimate_pipeline_maybe_trend(array $results, string $category, array $opts): ?array
    {
        $include = array_key_exists('include_trend', $opts)
            ? (bool) $opts['include_trend']
            : (bool) estimate_orchestrator_cfg('trend_in_request', false);
        if (!$include) {
            return null;
        }
        $trendFile = __DIR__ . '/trend.php';
        if (!function_exists('estimate_trend_run') && is_file($trendFile)) {
            require_once $trendFile;
        }
        if (!function_exists('estimate_trend_run')) {
            return null;
        }
        $samples = array_map(static function ($r) {
            return [
                'price'    => $r['price'] ?? null,
                'ts'       => isset($r['published_at']) && $r['published_at'] !== '' ? strtotime((string) $r['published_at']) : null,
                'brand'    => $r['brand'] ?? '',
                'model'    => $r['model'] ?? '',
                'city'     => $r['city'] ?? '',
                'source'   => $r['source'] ?? 'swaapin',
                'price_flag'    => 'ok',
                'item_type'     => (string) ($r['item_type'] ?? ''),
                'include_in_stats' => 1,
            ];
        }, $results);
        $out = estimate_trend_run($samples, $opts + ['category' => $category]);
        return [
            'trend_direction'  => $out['trend_direction'] ?? 'insufficient_data',
            'change_percent'   => $out['change_percent'] ?? null,
            'current_median'   => $out['current_median'] ?? null,
            'previous_median'  => $out['previous_median'] ?? null,
            'sample_count'     => $out['sample_count'] ?? 0,
            'trend_confidence' => $out['trend_confidence'] ?? 0,
        ];
    }
}

if (!function_exists('estimate_pipeline_response')) {
    /**
     * استانداردسازی پاسخ نهایی (spec بخش ۵). تضمین می‌کند همه‌ی کلیدهای الزامی موجود
     * و قیمت/ارز صریح باشند.
     *
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    function estimate_pipeline_response(array $p): array
    {
        return [
            'ok'                 => ($p['status'] ?? 'error') !== 'error',
            'status'             => (string) ($p['status'] ?? 'error'),
            'category'           => (string) ($p['category'] ?? ''),
            'estimated_price'    => $p['estimated_price'] ?? null,
            'price_range'        => $p['price_range'] ?? null,
            'confidence_score'   => $p['confidence_score'] ?? null,
            'confidence_level'   => (string) ($p['confidence_level'] ?? 'unavailable'),
            'currency'           => (string) ($p['currency'] ?? 'IRT'),
            'sample_count'       => (int) ($p['sample_count'] ?? 0),
            'data_source_summary' => $p['data_source_summary'] ?? ['internal' => 0, 'external' => 0, 'external_used' => false, 'sources' => []],
            'market_trend'       => $p['market_trend'] ?? null,
            'warnings'           => array_values((array) ($p['warnings'] ?? [])),
            'limitations'        => array_values((array) ($p['limitations'] ?? [])),
            'explanation'        => $p['explanation'] ?? [],
            'recommended_action' => (string) ($p['recommended_action'] ?? 'review'),
            'engine'             => $p['engine'] ?? ['version' => estimate_orchestrator_version()],
            'pipeline'           => $p['pipeline'] ?? [],
        ];
    }
}
