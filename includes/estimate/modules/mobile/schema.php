<?php
/**
 * سواپین — schema زیردسته‌ی موبایل (فقط ساختار).
 *
 * قرارداد: estimate_mobile_schema(): array
 *   fields         : فیلدهای کانونیک موبایل (نام → نوع/نال‌پذیری)
 *   attributes_map : نقشه‌ی «کلید خام attributes → فیلد کانونیک» (در مرحله‌ی نرمال‌سازی پر می‌شود)
 *   item_types     : انواع آیتم زیردسته (طبقه‌بندی؛ هیچ آیتمی حذف نمی‌شود)
 *
 * «خالص»: بدون DB/شبکه.
 * نکته‌ی باگ شناخته‌شده: کلید خام «حافظهٔ داخلی» به‌صورت ZWNJ ذخیره شده است؛ در نرمال‌سازی
 * هر دو نگارش (با/بدون نیم‌فاصله) باید به یک فیلد کانونیک نگاشت شوند.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/core/text.php';

if (!function_exists('estimate_mobile_schema')) {
    /**
     * @return array<string,mixed>
     */
    function estimate_mobile_schema(): array
    {
        return [
            // فیلدهای کانونیک موبایل (طبق spec)
            'fields' => [
                'brand'          => ['type' => 'string', 'nullable' => false],
                'model'          => ['type' => 'string', 'nullable' => false],
                'variant'        => ['type' => 'string', 'nullable' => true],
                'storage_gb'     => ['type' => 'int',    'nullable' => true],
                'ram_gb'         => ['type' => 'int',    'nullable' => true],
                'battery_health' => ['type' => 'int',    'nullable' => true],
                'body_condition' => ['type' => 'string', 'nullable' => true],
                'registered'     => ['type' => 'bool',   'nullable' => true],
                'warranty'       => ['type' => 'string', 'nullable' => true],
                'region_version' => ['type' => 'string', 'nullable' => true],
                'is_original'    => ['type' => 'bool',   'nullable' => true],
                'city'           => ['type' => 'string', 'nullable' => true],
            ],

            // نگاشت «کلید خام attributes → فیلد کانونیک».
            // کلیدها همان‌طور که در داده‌ی واقعی دیده شده‌اند ثبت شده‌اند: شامل
            // نیم‌فاصله (ZWNJ) در «حافظهٔ داخلی»، ی/ک عربی («وضعيت»، «گارنتي»)، و
            // کلیدهای هم‌معنی. تطبیق با نرمال‌سازی کلید انجام می‌شود، پس همه‌ی
            // نگارش‌ها به یک فیلد می‌رسند (رفع باگ وایت‌لیست قدیمی retriever).
            //   cast   : int | string | bool   (ارقام فارسی/عربی در int خودکار تبدیل می‌شوند)
            //   target : canonical (پیش‌فرض) | features (ذخیره در features_json)
            'attributes_map' => [
                // ── حافظه/ظرفیت ──
                'حافظه'            => ['field' => 'storage_gb', 'cast' => 'int'],
                'حافظه داخلی'      => ['field' => 'storage_gb', 'cast' => 'int'],
                'حافظهٔ داخلی'      => ['field' => 'storage_gb', 'cast' => 'int'], // ZWNJ + ۀ
                'حافظه‌ی داخلی'      => ['field' => 'storage_gb', 'cast' => 'int'], // ZWNJ + ی
                'ظرفیت'            => ['field' => 'storage_gb', 'cast' => 'int'],
                'ظرفیت حافظه'      => ['field' => 'storage_gb', 'cast' => 'int'],
                'حجم'              => ['field' => 'storage_gb', 'cast' => 'int'],

                // ── RAM (فقط با ذکر صریح) ──
                'رم'               => ['field' => 'ram_gb', 'cast' => 'int'],
                'حافظه رم'         => ['field' => 'ram_gb', 'cast' => 'int'],
                'حافظهٔ رم'         => ['field' => 'ram_gb', 'cast' => 'int'],
                'ram'              => ['field' => 'ram_gb', 'cast' => 'int'],

                // ── باتری ──
                'سلامت باتری'      => ['field' => 'battery_health', 'cast' => 'int'],
                'سلامت باطری'      => ['field' => 'battery_health', 'cast' => 'int'],
                'باطری'            => ['field' => 'battery_health', 'cast' => 'int'],
                'درصد باتری'       => ['field' => 'battery_health', 'cast' => 'int'],
                'هندلز'            => ['field' => 'battery_health', 'cast' => 'int'],

                // ── وضعیت بدنه ──
                'وضعیت'            => ['field' => 'body_condition', 'cast' => 'string'],
                'وضعيت'            => ['field' => 'body_condition', 'cast' => 'string'], // ی عربی
                'وضعیت بدنه'       => ['field' => 'body_condition', 'cast' => 'string'],
                'سلامت بدنه'       => ['field' => 'body_condition', 'cast' => 'string'],
                'کیفیت'            => ['field' => 'body_condition', 'cast' => 'string'],

                // ── گارانتی ──
                'گارانتی'          => ['field' => 'warranty', 'cast' => 'string'],
                'گارنتي'           => ['field' => 'warranty', 'cast' => 'string'], // ی عربی
                'گارنتى'           => ['field' => 'warranty', 'cast' => 'string'], // ی مقصوره

                // ── رجیستری ──
                'رجیستر'           => ['field' => 'registered', 'cast' => 'bool'],
                'ریجستر'           => ['field' => 'registered', 'cast' => 'bool'],
                'رجیستری'          => ['field' => 'registered', 'cast' => 'bool'],
                'ثبت شده'          => ['field' => 'registered', 'cast' => 'bool'],

                // ── نسخه/منطقه ──
                'ورژن'             => ['field' => 'region_version', 'cast' => 'string'],
                'رجین'             => ['field' => 'region_version', 'cast' => 'string'],
                'منطقه'            => ['field' => 'region_version', 'cast' => 'string'],

                // ── برند/مدل ──
                'برند'             => ['field' => 'brand', 'cast' => 'string'],
                'برند و مدل'       => ['field' => 'model', 'cast' => 'string'],
                'مدل'              => ['field' => 'model', 'cast' => 'string'],

                // ── شهر ──
                'شهر'              => ['field' => 'city', 'cast' => 'string'],

                // ── ویژگی اختصاصی (در features_json) ──
                'رنگ'              => ['field' => 'color', 'cast' => 'string', 'target' => 'features'],
            ],

            // انواع آیتم (طبقه‌بندی؛ هیچ آیتمی حذف نمی‌شود، فقط برچسب می‌گیرد)
            'item_types' => [
                'device_original', 'device_replica', 'accessory',
                'part', 'bundle_or_generic', 'unknown',
            ],
        ];
    }
}

if (!function_exists('estimate_mobile_attribute_index')) {
    /**
     * ایندکس نرمال‌شده‌ی attributes_map: «کلید نرمال‌شده → spec».
     * نرمال‌سازی کلید باعث می‌شود «حافظهٔ داخلی» (ZWNJ) و «حافظه داخلی» یکی شوند.
     *
     * @return array<string,array{field:string,cast:string,target?:string}>
     */
    function estimate_mobile_attribute_index(): array
    {
        static $index = null;
        if (is_array($index)) {
            return $index;
        }

        $index = [];
        foreach (estimate_mobile_schema()['attributes_map'] as $rawKey => $spec) {
            $norm = estimate_text_normalize((string) $rawKey);
            if ($norm === '') {
                continue;
            }
            if (isset($index[$norm]) && $index[$norm]['field'] !== $spec['field']) {
                throw new RuntimeException(
                    "تعارض در attributes_map زیردسته‌ی mobile: کلید «{$rawKey}» به دو فیلد متفاوت نگاشت شده است."
                );
            }
            $index[$norm] = $spec;
        }

        return $index;
    }
}

if (!function_exists('estimate_mobile_attribute_lookup')) {
    /**
     * یافتن spec یک کلید خام attributes با نرمال‌سازی (ZWNJ/ی-ک عربی/ارقام).
     *
     * @return array{field:string,cast:string,target?:string}|null
     */
    function estimate_mobile_attribute_lookup(string $rawKey): ?array
    {
        $norm = estimate_text_normalize($rawKey);
        if ($norm === '') {
            return null;
        }
        $index = estimate_mobile_attribute_index();
        return $index[$norm] ?? null;
    }
}
