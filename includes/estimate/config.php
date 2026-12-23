<?php
/**
 * سواپین — تنظیمات موتور تخمین قیمت (estimate).
 *
 * قانون معماری:
 *   - هیچ ضریب/آستانه‌ی عددی داخل کد نباشد؛ همه اینجا متمرکز است تا بعداً قابل انتقال
 *     به دیتابیس / پنل مدیریت باشد.
 *   - ساختار چنددسته/چندزیردسته‌ای است:
 *       core           = مشترک همه‌ی دسته‌ها (حداقل نمونه، نگاشت اطمینان، نسخه‌ی نرمال‌سازی)
 *       categories     = نقشه‌ی «دسته → فهرست زیردسته‌ها» (منبع حقیقت ساختار)
 *       subcategories  = تنظیمات اختصاصی هر زیردسته (کلید = اسلاگ زیردسته)
 *   - افزودن زیردسته‌ی جدید = افزودن یک بلوک در `subcategories` + یک ماژول در
 *     `includes/estimate/modules/<subcategory>/`، بدون دست‌زدن به هسته.
 *
 * مقادیر دارای برچسب «initial_assumption» فرض اولیه و قابل تنظیم‌اند.
 */

declare(strict_types=1);

if (!function_exists('swaapin_estimate_config')) {
    /**
     * درخت کامل تنظیمات موتور تخمین.
     *
     * @return array<string,mixed>
     */
    function swaapin_estimate_config(): array
    {
        static $cfg = null;
        if (is_array($cfg)) {
            return $cfg;
        }

        $cfg = [
            // ── هسته‌ی مشترک همه‌ی دسته‌ها ──
            'core' => [
                // حداقل «تعداد نمونه‌ی مؤثر» برای اینکه تخمین قابل‌اتکا شمرده شود. (initial_assumption)
                'min_n_eff' => 5,

                // نگاشت اطمینان (تأیید کاربر): < low_below → low ؛ تا medium_below → medium ؛ بالاتر → high.
                'confidence' => [
                    'low_below'    => 0.4,
                    'medium_below' => 0.7,
                ],

                // ── Data Quality Score (۰..۱؛ مستقل از confidence تخمین قیمت) ──
                // وزن هر عامل اینجا متمرکز است (initial_assumption). مجموع وزن‌ها = ۱.
                // ماژول هر زیردسته «signals» (۰..۱) را می‌سازد و هسته با این وزن‌ها ترکیب می‌کند.
                'data_quality' => [
                    'weights' => [
                        'completeness'     => 0.25, // کامل بودن مشخصات
                        'price_validity'   => 0.20, // اعتبار قیمت (price_flag)
                        'model_confidence' => 0.20, // اطمینان تشخیص برند/مدل
                        'recency'          => 0.15, // تازگی آگهی
                        'source_quality'   => 0.10, // کیفیت منبع
                        'consistency'      => 0.10, // نبود تناقض در اطلاعات
                    ],
                    // امتیاز کیفیت هر منبع (initial_assumption).
                    'source_quality' => [
                        'swaapin' => 1.0, 'divar' => 0.8, 'sheypoor' => 0.7,
                        'esam' => 0.6, 'barkhin' => 0.7, '' => 0.5,
                    ],
                ],

                // ── Retriever (مرحله ۱): بازیابی آگهی‌های مشابه از listings_norm ──
                // همه‌ی ضرایب/آستانه‌ها متمرکز و قابل‌انتقال به دیتابیس/پنل مدیریت.
                // تأیید کاربر (spec مرحله ۱): وزن‌های امتیاز شباهت به‌این صورت ثابت شده‌اند.
                'retriever' => [
                    // وزن اجزای امتیاز شباهت (۰..۱؛ مجموع = ۱). مهم‌ترین معیار «مدل» است.
                    'weights' => [
                        'brand'     => 0.25, // تطابق برند
                        'model'     => 0.35, // تطابق مدل (مهم‌ترین)
                        'storage'   => 0.15, // تطابق حافظه
                        'condition' => 0.10, // نزدیکی وضعیت
                        'other'     => 0.15, // سایر مشخصات (سلامت باتری/RAM)
                    ],

                    // سقف‌ها (کارایی: جلوگیری از full scan و حجم خروجی).
                    'limits' => [
                        'per_level' => 200, // سقف ردیف واکشی‌شده در هر سطح fallback
                        'final'     => 50,  // سقف نتایج خروجی نهایی
                    ],

                    // حداقل تعداد نتیجه برای «کافی بودن» یک سطح (پیش‌فرض ۱؛ بعداً قابل بالا بردن).
                    'min_results' => 1,

                    // حداقل امتیاز شباهت (۰..۱۰۰) برای پذیرش ردیف در سطوح گسترده (۳ و ۴).
                    'min_similarity_broad' => 30.0,

                    // حداقل شباهت مدل (۰..۱) برای پذیرش «مدل نزدیک» در سطح ۳ (هم‌برند).
                    'min_model_similarity_l3' => 0.34,

                    // آستانه‌ی شباهت عنوان نرمال‌شده برای تشخیص «تکرار واقعی» در dedupe.
                    'dedupe_title_sim' => 0.90,

                    // ترتیب شدت وضعیت (از بد به خوب) — برای محاسبه‌ی «نزدیکی وضعیت».
                    'condition_order' => [
                        'broken' => 0, 'needs_repair' => 1, 'used' => 2, 'like_new' => 3, 'new' => 4,
                    ],

                    // فیلترهای اجباری (در SQL و در PHP — دفاع لایه‌ای).
                    'mandatory' => [
                        'require_include_in_stats' => true, // فقط include_in_stats = 1
                        'require_price_flag'       => 'ok', // قیمت معتبر
                        // نوع آیتمِ «اصلی» پیش‌فرض (پشتیبان). نوع واقعی هر زیردسته از
                        // `subcategories.<sub>.primary_item_type` خوانده می‌شود؛ این مقدار
                        // فقط وقتی زیردسته مقدار اختصاصی نداشته باشد استفاده می‌شود.
                        'required_item_type'       => 'device_original',
                        // این پرچم‌ها هرگز وارد آمار نمی‌شوند (نمادین/نامعتبر/مشکوک/اقساطی/توافقی/پرت).
                        'forbidden_price_flags'    => ['symbolic', 'invalid', 'unit_suspect', 'installment', 'negotiable', 'outlier'],
                    ],
                ],

                // ── Price Engine (مرحله ۲): محاسبه‌ی قیمت پایه‌ی آماری از خروجی Retriever ──
                // همه‌ی آستانه‌ها و روش‌ها متمرکز و قابل‌انتقال به دیتابیس/پنل مدیریت.
                'pricing' => [
                    // حداقل «نمونه‌ی معتبر» به تفکیک سطح Retriever.
                    // سطح پایین‌تر = شواهد نزدیک‌تر (مدل/حافظه‌ی دقیق) ⇒ آستانه‌ی کمتر.
                    // initial_assumption: با آستانه‌ی کفایت (min_valid_samples=3) هم‌تراز شد تا
                    // مدل‌های کم‌نمونه هم تخمین بگیرند؛ با رسیدن داده به حجم کافی باید بازگردد.
                    'min_samples_by_level' => [
                        1 => 2, 2 => 3, 3 => 5, 4 => 8,
                    ],
                    'min_samples_default' => 3,

                    // شناسایی قیمت پرت (Outlier) — قابل تنظیم.
                    'outlier' => [
                        'method' => 'iqr', // iqr | mad | both
                        'iqr_k'  => 1.5,   // ضریب IQR: [Q1 - k·IQR , Q3 + k·IQR]
                        'mad_z'  => 3.5,   // آستانه‌ی Robust Z-Score بر پایه‌ی MAD
                        // زیر این تعداد نمونه، هیچ پرتی حذف نمی‌شود (محافظه‌کارانه).
                        'min_n'  => 5,
                        // محافظت از «نمونه‌ی مشابهِ بسیار نزدیک»: پرت‌ها صرفاً به‌دلیل اختلاف قیمت
                        // حذف نمی‌شوند؛ اگر شباهت نمونه بالا باشد (≈ همان کالا با مشخصات کمی متفاوت)،
                        // به‌عنوان «تفاوت واقعی» نگه داشته می‌شود، نه خطای داده.
                        'protect_similarity' => 90.0,
                    ],

                    // وزن‌دهی (قابل توضیح و قابل تنظیم).
                    // توجه: «تازگی» از قبل داخل DQS محاسبه می‌شود؛ برای جلوگیری از وزن‌دهی
                    // دوباره به یک عامل، به‌صورت پیش‌فرض خاموش است و فقط در صورت نیاز روشن می‌شود.
                    'weighting' => [
                        'enabled'          => true,
                        'sim_exponent'     => 1.0,  // w = (similarity/100)^sim_exponent · dqs^dqs_exponent
                        'dqs_exponent'     => 1.0,
                        'use_recency'      => false,
                        'recency_tau_days' => 45,
                        'recency_exponent' => 1.0,
                    ],

                    // فیلتر کیفیت: نمونه‌های زیر این DQS اصلاً وارد محاسبه نشوند.
                    // ۰ = بدون حذف (فقط وزن‌دهیِ سبک‌تر بر پایه‌ی DQS).
                    'quality' => [
                        'min_dqs' => 0.0,
                    ],

                    // واحد پول خروجی (همیشه تومان).
                    'currency' => 'IRT',
                ],

                // ── Adjustment Engine (مرحله ۳): تعدیل قیمت پایه بر اساس ویژگی‌های واقعی کالا ──
                // معماری سه‌لایه: Core (این هسته، مشترک) + Profiles (پروفایل هر دسته) + Rules (قوانین).
                // هیچ ضریب/عددی داخل کد نیست؛ اعداد اینجا متمرکز است تا قابل‌انتقال به پنل باشد.
                'adjustment' => [
                    'enabled' => true,

                    // محدودیت‌های کلی تعدیل (نسبت به قیمت پایه) — مستقل از دسته قابل‌تنظیم.
                    'limits' => [
                        'max_total_up'    => 0.35, // حداکثر افزایش کل (نسبت)
                        'max_total_down'  => 0.35, // حداکثر کاهش کل (نسبت)
                        'min_price_ratio' => 0.30, // قیمت نهایی هرگز زیر این نسبت قیمت پایه نمی‌رود
                        'max_price_ratio' => 3.00, // قیمت نهایی هرگز بالای این نسبت نمی‌رود
                    ],

                    // بدون «مبنای مستند» هیچ ضریبی اعمال نمی‌شود (جلوگیری از ضریب ساختگی).
                    'require_basis' => true,
                    'min_base_price' => 1, // قیمت پایه‌ی نامعتبر (≤۰) ⇒ بدون تعدیل
                    // آستانه‌ی هم‌ارزی برای «تفاوت نداشتن» با اجماع نمونه‌ها (جلوگیری از تعدیل دوباره).
                    'consensus_tolerance' => 0.02,

                    // ── ضرایب عددی پروفایل‌ها ──
                    // قوانین (feature/type/…) در `includes/estimate/profiles/<category>.php` است؛
                    // اما «اعداد» اینجا متمرکزند. هر دسته/قاعده‌ای که اینجا نباشد ⇒ آن تعدیل اعمال
                    // نمی‌شود (نه ضریب حدسی). بنابراین دسته‌های خودرو و املاک با ضرایب خالی،
                    // زیرساخت آماده دارند اما هیچ تعدیل ساختگی انجام نمی‌دهند تا داده‌ی معتبر بیاید.
                    'coefficients' => [
                        // دیجیتال/موبایل (پایلوت). مقادیر initial_assumption و نیازمند کالیبراسیون با deal_prices.
                        'digital' => [
                            'battery_health' => [
                                'reference' => 85,
                                'per_unit'  => 0.004,
                                'direction' => 'higher_is_better',
                                'clamp'     => ['min' => -0.25, 'max' => 0.06],
                                'basis'     => 'initial_assumption: هر ۱٪ افت «سلامت باتری» نسبت به مرجع بازار (≈۸۵٪) حدود ۰.۴٪ از ارزش می‌کاهد؛ نیازمند کالیبراسیون با داده‌ی معاملات واقعی.',
                            ],
                            'body_condition' => [
                                'map' => [
                                    'excellent' => 0.06, 'like_new' => 0.04, 'good' => 0.0,
                                    'fair' => -0.08, 'poor' => -0.20, 'broken' => -0.40,
                                ],
                                'basis' => 'initial_assumption: اثر «وضعیت ظاهری» بر ارزش موبایل؛ مقادیر فرض اولیه و نیازمند تأیید داده.',
                            ],
                            'registered' => [
                                'true'  => 0.04,
                                'false' => -0.06,
                                'basis' => 'initial_assumption: اختلاف ارزش «رجیستری‌شده» و «بدون رجیستری»؛ فرض اولیه.',
                            ],
                        ],
                        'vehicle'     => [], // ساختار آماده؛ ضریب مستند موجود نیست ⇒ هیچ تعدیل ساختگی
                        'real_estate' => [], // ساختار آماده؛ ضریب مستند موجود نیست ⇒ هیچ تعدیل ساختگی
                        'generic'     => [],
                    ],
                ],

                // ── پیش‌فرض‌های مشترک زیردسته‌ها (برای ماژول‌های عمومی) ──
                // ماژول موبایل کانفیگ اختصاصی کامل دارد؛ سایر زیردسته‌ها که ماژول عمومی
                // دارند، هر کلیدی را نداشته باشند از این بلوک می‌خوانند (نه عدد/واژه‌ی جادویی در کد).
                'subcategory_defaults' => [
                    // نوع آیتمِ «اصلی» پیش‌فرض برای زیردسته‌های بدون مقدار اختصاصی.
                    // زیردسته‌های پرشده (مثل mobile) مقدار خود را در `subcategories.<sub>` دارند.
                    'primary_item_type' => 'item',
                    // وضعیت خام → کانونیک (مشترک بین همه‌ی دسته‌ها).
                    'condition_map' => [
                        'نو' => 'new', 'صفر' => 'new', 'پلمب' => 'new', 'اکبند' => 'new',
                        'در حد نو' => 'like_new', 'مثل نو' => 'like_new', 'کم کارکرد' => 'like_new', 'حد نو' => 'like_new',
                        'کارکرده' => 'used', 'سالم' => 'used', 'تمیز' => 'used', 'دست دوم' => 'used',
                        'متوسط' => 'fair', 'معمولی' => 'fair',
                        'خراب' => 'poor', 'معیوب' => 'poor', 'نیاز به تعمیر' => 'poor', 'خط و خش' => 'fair',
                    ],
                    // نشانه‌های اقساطی/توافقی (پیش‌فرض عمومی؛ هر زیردسته می‌تواند override کند).
                    'installment_keywords' => ['اقساط', 'اقساطی', 'قسط', 'قسطی', 'چک', 'سفته', 'لیزینگ'],
                    'negotiable_keywords'  => ['توافقی', 'مذاکره', 'قابل مذاکره'],
                    // آستانه‌ی پرچم قیمت (نمادین/مشکوک). پیش‌فرض دیجیتال؛ خودرو/املاک override دارند.
                    'price_flags' => ['symbolic_max' => 3000000, 'unit_suspect_min' => 1000000000000],
                    // نیمه‌عمر تازگی (روز) برای زیردسته‌های بدون مقدار اختصاصی.
                    'time_decay_tau_days' => 60,
                    // وزن اهمیت فیلدها در «کامل بودن» DQS (مجموع نسبی).
                    'completeness_field_weights' => ['brand' => 1.0, 'model' => 1.0, 'city' => 0.30, 'condition' => 0.50],
                    // نگاشت «price_flag → اعتبار قیمت».
                    'price_validity' => [
                        'ok' => 1.0, 'symbolic' => 0.55, 'installment' => 0.35, 'negotiable' => 0.25,
                        'unit_suspect' => 0.20, 'outlier' => 0.15, 'invalid' => 0.0,
                    ],
                    // فیلدهای کانونیک پیش‌فرض (برای زیردسته‌های بدون schema اختصاصی).
                    'schema_fields' => [
                        'brand' => ['type' => 'string', 'nullable' => false],
                        'model' => ['type' => 'string', 'nullable' => false],
                        'city'  => ['type' => 'string', 'nullable' => true],
                        'condition' => ['type' => 'string', 'nullable' => true],
                    ],
                    // نگاشت پیش‌فرض attributes خام → فیلد کانونیک.
                    'attributes_map' => [
                        'برند' => ['field' => 'brand', 'cast' => 'string'],
                        // دیوار برند را در کلید «سازنده» با قالب «نام‌برند - Brand» می‌دهد
                        // (مثل «سونی - Sony»)؛ همان فیلد کانونیک «برند» است.
                        'سازنده' => ['field' => 'brand', 'cast' => 'string'],
                        'مدل'  => ['field' => 'model', 'cast' => 'string'],
                        // کلید ترکیبی دیوار «برند و مدل» (قالب «نام‌برند نام‌مدل»). طبق قرارداد
                        // پروژه (catalog.php) توکن اول = برند و بقیه = مدل؛ در نرمال‌سازی تقسیم می‌شود.
                        'برند و مدل' => ['field' => 'brand_model', 'cast' => 'string'],
                        'شهر'  => ['field' => 'city',  'cast' => 'string'],
                        'وضعیت' => ['field' => 'condition', 'cast' => 'string'],
                    ],
                    'canonical_key_fields' => ['brand', 'model'],
                    'require_canonical_model' => true,
                ],

                // ── پیش‌فرض‌های هر دسته (وزن ویژگی‌ها / گروه‌ها / الزامات) ──
                // وزن‌ها مجموعاً ۱.۰ هستند و «اهمیت ارزیابی»اند، نه درصد تعدیل قیمت.
                // ترتیب خواندن زیردسته: subcategories.<sub> ← category_defaults.<cat>
                // ← subcategory_defaults.
                'category_defaults' => [
                    'digital' => [
                        'feature_weights' => [
                            'brand_model'   => 0.30,
                            'specs'         => 0.25,
                            'health'        => 0.20,
                            'age_usage'     => 0.10,
                            'auth_warranty' => 0.10,
                            'accessories'   => 0.05,
                        ],
                        'feature_groups' => [
                            'brand_model'   => ['brand', 'model'],
                            'specs'         => ['storage_gb', 'ram_gb'],
                            'health'        => ['battery_health', 'body_condition', 'condition'],
                            'age_usage'     => ['year'],
                            'auth_warranty' => ['warranty', 'registered'],
                            'accessories'   => ['accessories'],
                        ],
                        'mandatory_features' => ['brand', 'model'],
                    ],
                    'vehicle' => [
                        'feature_weights' => [
                            'brand_model'     => 0.25,
                            'trim_options'    => 0.15,
                            'year'            => 0.15,
                            'mileage'         => 0.15,
                            'health'          => 0.20,
                            'market_position' => 0.05,
                            'extra_specs'     => 0.05,
                        ],
                        'feature_groups' => [
                            'brand_model'     => ['brand', 'model'],
                            'trim_options'    => ['trim'],
                            'year'            => ['year'],
                            'mileage'         => ['mileage_km'],
                            'health'          => ['body_condition', 'chassis_condition', 'engine_health', 'condition'],
                            'market_position' => ['city'],
                            'extra_specs'     => ['transmission', 'color'],
                        ],
                        'mandatory_features' => ['brand', 'model'],
                        'completeness_field_weights' => [
                            'brand' => 1.0, 'model' => 1.0, 'year' => 0.80,
                            'mileage_km' => 0.80, 'city' => 0.30, 'condition' => 0.50,
                        ],
                        'year_min' => 1350,
                        'year_max' => 1420,
                        'mileage_max' => 2000000,
                    ],
                    'real_estate' => [
                        'feature_weights' => [
                            'location'   => 0.30,
                            'area'       => 0.15,
                            'type_usage' => 0.10,
                            'year'       => 0.10,
                            'facilities' => 0.15,
                            'interior'   => 0.10,
                            'floor_light'=> 0.05,
                            'document'   => 0.05,
                        ],
                        'feature_groups' => [
                            'location'    => ['city', 'district'],
                            'area'        => ['area'],
                            'type_usage'  => ['property_type'],
                            'year'        => ['year_built'],
                            'facilities'  => ['parking', 'elevator', 'storage'],
                            'interior'    => ['remodelling'],
                            'floor_light' => ['floor', 'light_direction'],
                            'document'    => ['deed_type'],
                        ],
                        'mandatory_features' => ['city', 'area'],
                        'completeness_field_weights' => [
                            'city' => 1.0, 'area' => 1.0, 'property_type' => 0.60,
                            'year_built' => 0.50, 'district' => 0.40, 'condition' => 0.20,
                        ],
                        'canonical_key_fields' => ['city', 'area'],
                        'require_canonical_model' => false,
                        'area_field' => 'area',
                        'pricing_mode' => 'unit_price',
                    ],
                    'personal_items' => [
                        'feature_weights' => [
                            'brand_model'  => 0.25,
                            'authenticity' => 0.20,
                            'quality'      => 0.15,
                            'appearance'   => 0.15,
                            'usage'        => 0.10,
                            'year'         => 0.10,
                            'accessories'  => 0.05,
                        ],
                        'feature_groups' => [
                            'brand_model'  => ['brand', 'model'],
                            'authenticity' => ['authenticity'],
                            'quality'      => ['material'],
                            'appearance'   => ['body_condition', 'condition'],
                            'usage'        => ['usage'],
                            'year'         => ['year'],
                            'accessories'  => ['accessories'],
                        ],
                        'mandatory_features' => ['brand'],
                    ],
                    'construction' => [
                        'feature_weights' => [
                            'specs'        => 0.25,
                            'brand'        => 0.20,
                            'quality'      => 0.15,
                            'dimensions'   => 0.15,
                            'volume'       => 0.10,
                            'delivery'     => 0.10,
                            'availability' => 0.05,
                        ],
                        'feature_groups' => [
                            'specs'        => ['material_type', 'specs'],
                            'brand'        => ['brand'],
                            'quality'      => ['grade'],
                            'dimensions'   => ['dimensions'],
                            'volume'       => ['quantity'],
                            'delivery'     => ['city'],
                            'availability' => ['production_date'],
                        ],
                        'mandatory_features' => ['material_type'],
                    ],
                    'services' => [
                        'feature_weights' => [
                            'expertise'     => 0.25,
                            'experience'    => 0.20,
                            'complexity'    => 0.20,
                            'delivery_time' => 0.10,
                            'portfolio'     => 0.10,
                            'location'      => 0.05,
                            'commitments'   => 0.10,
                        ],
                        'feature_groups' => [
                            'expertise'     => ['service_type'],
                            'experience'    => ['experience_years'],
                            'complexity'    => ['complexity'],
                            'delivery_time' => ['delivery_time'],
                            'portfolio'     => ['portfolio'],
                            'location'      => ['city'],
                            'commitments'   => ['commitments'],
                        ],
                        'mandatory_features' => ['service_type'],
                        'output_kind' => 'rate',
                    ],
                    'recruitment' => [
                        'feature_weights' => [
                            'title_level'      => 0.25,
                            'skills'           => 0.25,
                            'experience'       => 0.15,
                            'type'             => 0.10,
                            'location'         => 0.10,
                            'education'        => 0.05,
                            'responsibilities' => 0.10,
                        ],
                        'feature_groups' => [
                            'title_level'      => ['job_title', 'seniority'],
                            'skills'           => ['skills'],
                            'experience'       => ['experience_years'],
                            'type'             => ['contract_type'],
                            'location'         => ['city'],
                            'education'        => ['education'],
                            'responsibilities' => ['responsibilities'],
                        ],
                        'mandatory_features' => ['job_title'],
                        'output_kind' => 'salary_range',
                    ],
                    'entertainment' => [
                        'feature_weights' => [
                            'brand_model' => 0.25,
                            'specs'       => 0.20,
                            'health'      => 0.20,
                            'usage'       => 0.10,
                            'year'        => 0.10,
                            'accessories' => 0.10,
                            'demand'      => 0.05,
                        ],
                        'feature_groups' => [
                            'brand_model' => ['brand', 'model'],
                            'specs'       => ['specs'],
                            'health'      => ['condition', 'body_condition'],
                            'usage'       => ['usage'],
                            'year'        => ['year'],
                            'accessories' => ['accessories'],
                            'demand'      => ['demand'],
                        ],
                        'mandatory_features' => ['brand'],
                    ],
                    'generic' => [
                        'feature_weights' => [
                            'brand_model' => 0.60,
                            'condition'   => 0.25,
                            'location'    => 0.15,
                        ],
                        'feature_groups' => [
                            'brand_model' => ['brand', 'model'],
                            'condition'   => ['condition'],
                            'location'    => ['city'],
                        ],
                        'mandatory_features' => ['brand'],
                        // آیتم‌های متفرقه (مثل مبلمان) غالباً برند/مدل مشخصی ندارند؛ پس کلید
                        // کانونیک این دسته «وضعیت» است تا اعتبارسنجی بدون اجبار برند/مدل عبور کند
                        // (هم‌سو با الگوی real_estate که city/area را کلید می‌گیرد). بازیابی این
                        // دسته از سطح ۴ (بر پایه‌ی subcategory/item_type) انجام می‌شود.
                        'canonical_key_fields' => ['condition'],
                        'require_canonical_model' => false,
                    ],
                ],

                // ── Data Sufficiency (مرحله ۴): تشخیص کفایت داده‌ی داخلی ──
                // موتور «خالص»: خروجی Retriever را می‌گیرد و وضعیت کفایت (sufficient /
                // insufficient / low_confidence) را برمی‌گرداند. همه‌ی آستانه‌ها اینجا
                // متمرکز و وابسته به دسته‌اند (initial_assumption).
                // قاعده‌ی مهم (spec بخش ۲): هیچ دسته‌ای صرفاً به‌خاطر «تعداد زیاد نمونه‌ی
                // نامرتبط» کافی اعلام نمی‌شود؛ علاوه بر تعداد، «کیفیت» (میانگین شباهت، DQS،
                // تطابق ویژگی‌های کلیدی، پراکندگی قیمت، تازگی و تنوع منبع) هم باید عبور کند.
                'sufficiency' => [
                    // پیش‌فرض مشترک (وقتی دسته آستانه‌ی اختصاصی نداشته باشد).
                    'default' => [
                        // initial_assumption: موقتاً از ۵ به ۳ کم شد تا با حجم فعلی داده‌ی
                        // کراول (چند نمونه در هر مدل) تخمین low_confidence ممکن شود؛
                        // پس از رسیدن داده به حجم کافی باید دوباره به ۵ برگردد.
                        'min_valid_samples'       => 3,    // حداقل تعداد نمونه‌ی معتبر
                        'min_avg_similarity'      => 55.0, // حداقل میانگین شباهت (۰..۱۰۰)
                        'min_avg_dqs'             => 0.40, // حداقل میانگین کیفیت داده (۰..۱)
                        'max_price_dispersion_cv' => 0.60, // حداکثر ضریب تغییرات قیمت (std/mean)
                        'min_feature_match'       => 0.50, // حداقل نسبت تطابق ویژگی‌های کلیدی
                        'recency_days'            => 60,   // آگهی «تازه» = تا این سن (روز)
                        'min_recency_ratio'       => 0.20, // حداقل نسبت نمونه‌های تازه
                        'min_source_diversity'    => 1,    // حداقل تعداد منابع متمایز
                        'min_source_quality'      => 0.40, // حداقل میانگین کیفیت منبع
                        'key_features'            => ['brand', 'model', 'storage_gb', 'condition'],
                    ],
                    // آستانه‌های اختصاصی هر دسته (روی default سوار می‌شوند).
                    'category' => [
                        'digital' => [
                            'key_features'            => ['brand', 'model', 'storage_gb', 'condition'],
                            'min_avg_similarity'      => 55.0,
                            'min_avg_dqs'             => 0.40,
                            'max_price_dispersion_cv' => 0.60,
                            'min_feature_match'       => 0.50,
                        ],
                        'vehicle' => [
                            'key_features'            => ['brand', 'model', 'year', 'trim', 'mileage_km'],
                            'min_avg_similarity'      => 55.0,
                            'min_avg_dqs'             => 0.40,
                            'max_price_dispersion_cv' => 0.55,
                            'min_feature_match'       => 0.50,
                            'recency_days'            => 90,
                        ],
                        'real_estate' => [
                            'key_features'            => ['city', 'district', 'area', 'property_type'],
                            'min_avg_similarity'      => 55.0,
                            'min_avg_dqs'             => 0.40,
                            'max_price_dispersion_cv' => 0.65,
                            'min_feature_match'       => 0.50,
                            'recency_days'            => 120,
                        ],
                    ],
                    // آستانه‌های مرز low_confidence (نسبت به آستانه‌ی sufficient).
                    // اگر مقدار نبود، همان آستانه‌ی sufficient ملاک است.
                    'low_confidence' => [
                        'similarity_ratio'    => 0.85, // میانگین شباهت < ۸۵٪ آستانه ⇒ low
                        'dqs_ratio'           => 0.85, // میانگین DQS < ۸۵٪ آستانه ⇒ low
                        'feature_match_ratio' => 0.70, // تطابق ویژگی < ۷۰٪ آستانه ⇒ low
                    ],
                ],

                // ── External Fetch (مرحله ۴): دریافت هوشمند داده‌ی خارجی (برچین) ──
                // فقط وقتی داده‌ی داخلی «کافی نبود» اجرا می‌شود. (با تأیید صریح کاربر فعال شد؛
                // درخواست‌ها مصرف‌کننده‌ی کردیت‌اند و با rate_limit/cache/quality کنترل می‌شوند.)
                // معماری: هسته → Adapter؛ افزودن منبع جدید = افزودن یک فایل آداپتر، بدون
                // تغییر هسته. برچین فقط «محتوای» آداپتر پیش‌فرض است.
                'external' => [
                    'enabled' => true,      // فعال شد (تأیید کاربر): در ناکافی بودن داده‌ی داخلی، از برچین گرفته می‌شود
                    'adapter' => 'barchin', // اسلاگ آداپتر (پوشه‌ی includes/estimate/adapters)
                    'source'  => 'divar',   // نام منبع در داده‌ی نرمال‌شده/امتیاز کیفیت منبع

                    // کنترل درخواست (spec بخش ۵).
                    // در حالت چندمنبعه، سقف کل اجرای اکتور = تعداد منابعی است که تا رسیدن به
                    // کفایت فراخوانی می‌شوند (اول دیوار، سپس در صورت نیاز شیپور).
                    'max_requests_per_call' => 2,    // حداکثر تعداد اجرای اکتور در هر فراخوانی
                    'max_items'             => 20,   // حداکثر آگهی دریافتی از هر اجرا
                    'timeout_seconds'       => 90,   // Timeout درخواست
                    'max_wait_seconds'      => 240,  // سقف کل انتظار نتیجه‌ی اجرا
                    'cache_ttl_seconds'     => 3600, // عمر کش نتیجه‌ی خارجی
                    'cache_dir'             => 'storage/market_external_cache',
                    'rate_limit' => [
                        'max_requests'         => 5,   // حداکثر درخواست در پنجره
                        'window_seconds'       => 3600,
                        'min_interval_seconds' => 30,  // فاصله‌ی حداقل بین دو درخواست
                    ],
                    // رفتار هنگام خطا/Timeout/داده‌ی ناکافی — هرگز قیمت ساختگی نمی‌سازد.
                    'on_error' => 'insufficient', // insufficient | low_confidence

                    // منابع خارجی به «ترتیب اولویت» (استراتژی پله‌ای): اول دیوار؛ اگر داده‌ی
                    // مکمل هنوز کافی نبود، منبع بعدی (شیپور) فراخوانی می‌شود. پس از هر منبع،
                    // کفایت دوباره ارزیابی می‌شود و در صورت «sufficient» زنجیره متوقف می‌شود.
                    // هر منبع می‌تواند category_map اختصاصی داشته باشد؛ در نبودش از category_map
                    // سطح‌بالا استفاده می‌شود. «نام منبع واقعی» هرگز به کاربر افشا نمی‌شود.
                    'sources' => [
                        // ۱) دیوار (اداپتر مشترک barchin؛ از category_map سطح‌بالا استفاده می‌کند).
                        'divar' => [
                            'adapter' => 'barchin',
                            'actor'   => 'divar-scraper',
                            'source'  => 'divar',
                        ],
                        // ۲) شیپور (اداپتر اختصاصی؛ اسلاگ دسته‌ها فرق دارد و allCities/… ندارد).
                        'sheypoor' => [
                            'adapter'      => 'sheypoor',
                            'actor'        => 'sheypoor-scraper',
                            'source'       => 'sheypoor',
                            'category_map' => [
                                'digital' => [
                                    'barchin_category' => '',
                                    // موبایل و تبلت در شیپور یک دسته‌اند (mobile-tablet).
                                    'subcategories' => [
                                        'mobile' => 'mobile-tablet',
                                        'tablet' => 'mobile-tablet',
                                    ],
                                ],
                                'vehicle'     => ['barchin_category' => 'vehicles'],
                                'real_estate' => ['barchin_category' => 'real-estate'],
                                'generic'     => ['barchin_category' => ''],
                            ],
                        ],
                    ],

                    // نگاشت دسته/زیردسته‌ی سواپین → اسلاگ دسته‌ی دیوار در اکتور divar-scraper.
                    // نکته (از شِمای اکتور): فیلد «category» آزاد است و «خالی یعنی همه‌ی دسته‌ها»؛
                    // پس برای زیردسته‌هایی که اسلاگ مشخص ندارند، خالی می‌مانَد و جست‌وجو با «query»
                    // متنی انجام می‌شود. زیردسته‌ی نرمال‌سازی همیشه همان زیردسته‌ی واقعی کوئری است.
                    'category_map' => [
                        'digital' => [
                            // پیش‌فرض دیجیتال: جست‌وجوی آزاد در همه‌ی دسته‌ها (با query برند/مدل).
                            'barchin_category' => '',
                            // موبایل و تبلت در دیوار یک دسته‌اند (mobile-phones).
                            'subcategories' => [
                                'mobile' => 'mobile-phones',
                                'tablet' => 'mobile-phones',
                            ],
                        ],
                        'vehicle'     => ['barchin_category' => 'cars'],
                        'real_estate' => ['barchin_category' => 'real-estate'],
                        'generic'     => ['barchin_category' => ''],
                    ],
                    // نگاشت نام شهر سواپین → اسلاگ شهر دیوار (فقط نگاشت‌های شناخته‌شده).
                    'city_map' => [
                        'tehran' => 'tehran', 'مشهد' => 'mashhad', 'mashhad' => 'mashhad',
                        'اصفهان' => 'isfahan', 'isfahan' => 'isfahan',
                        'شیراز' => 'shiraz', 'shiraz' => 'shiraz',
                        'تبریز' => 'tabriz', 'tabriz' => 'tabriz',
                        'کرج' => 'karaj', 'karaj' => 'karaj',
                    ],
                    'default_city' => 'tehran',

                    // کنترل کیفیت داده‌ی خارجی (spec بخش ۴).
                    'quality' => [
                        'max_age_days'             => 120,   // آگهی قدیمی‌تر از این رد می‌شود
                        'min_price'                => 1000000,      // زیر این ⇒ نمادین/نامعتبر
                        'max_price'                => 1000000000000, // بالای این ⇒ مشکوک به واحد
                        'accept_price_types'       => ['fixed'],     // فقط قیمت نقدی مستقل
                        'reject_price_types'       => ['agreement', 'exchange', 'free', 'rent', 'placeholder'],
                        'reject_aggregator_titles' => true,          // حذف آگهی چند-مدلی
                        'forbidden_price_flags'    => ['symbolic', 'invalid', 'unit_suspect', 'installment', 'negotiable', 'outlier'],
                        'dedupe_title_sim'         => 0.90,
                    ],
                ],

                // ── AI Supervisor (مرحله ۵): لایه‌ی نظارتی بررسی کیفیت داده/تخمین ──
                // معماری Multi-Category: هسته‌ی مستقل از دسته + پروفایل‌های اختصاصی در
                // `includes/estimate/supervisor_profiles/<category>.php`.
                // Supervisor فقط «بررسی و گزارش» می‌کند؛ هیچ‌گاه قیمت/ضریب/داده را تغییر
                // نمی‌دهد و در صورت خطا/نبودِ AI، موتور اصلی دست‌نخورده می‌ماند
                // (وضعیت نظارت جداگانه با unavailable/error ثبت می‌شود).
                // پیش‌فرض «خاموش» است تا بدون تأیید صریح هیچ درخواست AI ارسال نشود.
                'supervisor' => [
                    'enabled' => false,           // برای فعال‌سازی: true (یا opts['enabled'])
                    'use_ai'  => true,            // اگر enabled باشد و لازم شد، AI بررسی می‌کند

                    // «درخواست AI فقط در صورت نیاز»: فقط وقتی ریسک محلی ≥ این مقدار.
                    'ai_trigger_risk' => 30,
                    'ai_always'       => false,   // اگر true، مستقل از ریسک محلی هم AI صدا زده می‌شود

                    // کنترل درخواست AI (spec بخش ۵).
                    'ai_timeout_seconds' => 45,   // سقف زمانی هدف برای هر درخواست AI
                    'storage_dir'        => 'storage/estimate_supervisor',

                    // آستانه‌های ریسک → وضعیت.
                    'risk' => [
                        'warn_at'   => 30,        // ریسک ≥ این ⇒ warning
                        'reject_at' => 70,        // ریسک ≥ این ⇒ rejected
                        'weights'   => [          // امتیاز هر شدت (جمع می‌شود؛ سقف ۱۰۰)
                            'info' => 0, 'warning' => 5, 'high' => 15, 'critical' => 30,
                        ],
                    ],

                    // آستانه‌های بررسی محلی (قابل‌انتقال به پنل مدیریت).
                    'thresholds' => [
                        'max_adjust_divergence'     => 0.30, // |adjusted-base|/base
                        'min_avg_similarity'        => 55.0, // حداقل میانگین شباهت نمونه‌ها
                        'max_price_dispersion_cv'   => 0.60, // ضریب تغییرات قیمت
                        'max_outlier_ratio'         => 0.30, // نسبت پرت‌های شناسایی‌شده
                        'max_external_share'        => 0.60, // سهم نمونه‌های خارجی از کل
                        'max_external_reject_ratio' => 0.50, // نسبت ردِ داده‌ی خارجی
                        'min_desc_len'              => 10,   // حداقل طول توضیحات کالا
                    ],

                    // کنترل نرخ درخواست AI (مثل External Fetch).
                    'rate_limit' => [
                        'max_requests'         => 10,
                        'window_seconds'       => 3600,
                        'min_interval_seconds' => 5,
                    ],

                    // محدودسازی ورودی AI (spec بخش ۵: ورودی محدود به اطلاعات ضروری).
                    'ai' => [
                        'temperature'   => 0.0,
                        'max_samples'   => 8,   // حداکثر نمونه‌ی مقایسه‌ای ارسالی به AI
                        'max_title_len' => 80,  // سقف طول عنوان (برش) برای کاهش هزینه
                    ],
                ],

                // ── Confidence Engine (مرحله ۶): موتور مستقل محاسبه‌ی اطمینان ──
                // «خالص» و مستقل: خروجی همه‌ی مراحل قبل را «می‌خواند» و امتیاز اطمینان می‌سازد.
                // هیچ معیاری را دوباره محاسبه نمی‌کند (از مقادیر تولیدشده‌ی مراحل قبل استفاده
                // می‌کند) و هیچ قیمت/داده‌ای را تغییر نمی‌دهد. همه‌ی اعداد اینجا متمرکزند.
                // توجه: مقادیر «initial_assumption»اند؛ کالیبراسیون نهایی نیازمند داده‌ی
                // «قیمت معاملات واقعی» (deal_prices) است.
                'confidence' => [
                    'enabled' => true,
                    'version' => 'conf-1',

                    // آستانه‌ی سطح‌ها (۰..۱۰۰): high ≥ high_min ؛ بالاتر از medium_min ⇒ medium ؛ وگرنه low.
                    'levels' => ['high_min' => 70, 'medium_min' => 40],

                    // وزن گروه‌های معیار (مجموع = ۱). (initial_assumption)
                    'weights' => [
                        'samples'     => 0.35, // کیفیت نمونه‌ها
                        'stability'   => 0.25, // پایداری قیمت
                        'sufficiency' => 0.25, // کفایت داده
                        'supervision' => 0.15, // نظارت هوشمند (AI Supervisor)
                    ],

                    // زیروزن هر گروه (مجموع هر گروه = ۱).
                    'group_weights' => [
                        'samples' => [
                            'count' => 0.30, 'similarity' => 0.30, 'dqs' => 0.20,
                            'feature_match' => 0.10, 'source_diversity' => 0.10,
                        ],
                        'stability' => [
                            'dispersion' => 0.35, 'median_gap' => 0.20,
                            'outlier' => 0.20, 'adjustment' => 0.25,
                        ],
                        'sufficiency' => [
                            'status' => 0.60, 'recency' => 0.25, 'external' => 0.15,
                        ],
                        'supervision' => [
                            'status' => 0.60, 'risk' => 0.40,
                        ],
                    ],

                    // نگاشت وضعیت‌ها به امتیاز ۰..۱۰۰.
                    'sufficiency_scores' => ['sufficient' => 100, 'low_confidence' => 50, 'insufficient' => 0],
                    'supervision_scores' => ['passed' => 100, 'warning' => 60, 'rejected' => 10],

                    // نرمال‌سازی هر عامل به ۰..۱۰۰ (initial_assumption).
                    'norms' => [
                        'good_sample_count'  => 12,   // ≥ این «تعداد نمونه‌ی معتبر» ⇒ امتیاز کامل
                        'dqs_full'           => 0.80, // DQS ≥ این ⇒ کامل
                        'feature_match_full' => 0.80, // تطابق ویژگی‌های کلیدی ≥ این ⇒ کامل
                        'source_div_good'    => 3,    // ≥ این تعداد منبع متمایز ⇒ کامل
                        'dispersion_zero_at' => 0.80, // CV ≥ این ⇒ امتیاز صفر
                        'dispersion_full_at' => 0.10, // CV ≤ این ⇒ امتیاز کامل
                        'outlier_zero_at'    => 0.50, // نسبت پرت ≥ این ⇒ صفر
                        'median_gap_zero_at' => 0.15, // |median − weighted_median|/median ≥ این ⇒ صفر
                        'adjust_zero_at'     => 0.35, // |نسبت تعدیل| ≥ این ⇒ صفر
                        'recency_full'       => 0.50, // نسبت نمونه‌های تازه ≥ این ⇒ کامل
                    ],

                    // سقف‌های سخت (spec بخش ۴): جلوگیری از اطمینان کاذب.
                    'caps' => [
                        'insufficient_score'        => 30,   // sufficiency=insufficient ⇒ سقف امتیاز
                        'low_confidence_score'      => 60,   // sufficiency=low_confidence ⇒ سقف امتیاز
                        'supervisor_rejected_score' => 30,   // Supervisor=rejected ⇒ سقف امتیاز
                        'severe_dispersion_cv'      => 1.00, // CV ≥ این ⇒ سقف امتیاز
                        'severe_dispersion_score'   => 55,
                        'very_low_score'            => 20,   // زیر این ⇒ توقف/بررسی دستی
                    ],

                    // آستانه‌های اختصاصی هر دسته (روی مقادیر مشترک سوار می‌شوند).
                    // نکته‌ی مهم: در نبود بلوک یک دسته، فقط مقادیر «مشترک» اعمال می‌شود و
                    // هرگز از ضرایب دسته‌ی دیگر استفاده نمی‌شود.
                    'category' => [
                        'digital'     => ['norms' => ['good_sample_count' => 12]],
                        'vehicle'     => ['norms' => ['good_sample_count' => 10, 'dispersion_zero_at' => 0.70, 'dispersion_full_at' => 0.12]],
                        'real_estate' => ['norms' => ['good_sample_count' => 8,  'dispersion_zero_at' => 0.75, 'dispersion_full_at' => 0.12]],
                    ],
                ],

                // ── Market Trend (مرحله ۷): تحلیل روند قیمت بازار ──
                // موتور «خالص»: فهرست نمونه‌های بازار (قیمت + زمان) را می‌گیرد و روند را تحلیل
                // می‌کند. هیچ قیمتی تغییر نمی‌کند و هیچ نوشتن/DB/شبکه‌ای ندارد. منطق:
                //   پنجره‌ی جاری (period) در برابر پنجره‌ی قبلی ⇒ میانه، درصد تغییر و جهت.
                // همه‌ی آستانه‌ها اینجا متمرکزند و «initial_assumption» (نیازمند کالیبراسیون).
                'trend' => [
                    'enabled' => true,
                    'version' => 'trend-1',

                    // طول پنجره‌ها بر حسب «روز». مقایسه: پنجره‌ی جاری vs پنجره‌ی قبلی.
                    'periods' => ['daily' => 1, 'weekly' => 7, 'monthly' => 30],
                    'default_period' => 'weekly',

                    // حداقل نمونه در «هر» پنجره؛ کمتر از این ⇒ insufficient_data.
                    'min_samples_per_window' => 5,

                    // آستانه‌ی درصد تغییر برای تعیین جهت روند.
                    'up_threshold_percent'   => 3.0,
                    'down_threshold_percent' => -3.0,

                    // وزن‌دهی زمانی: داده‌ی قدیمی سبک‌تر از داده‌ی جدید (نیمه‌عمر بر حسب روز).
                    'time_decay' => ['enabled' => true, 'half_life_days' => 30],

                    // اعتبار نمونه‌ها (هم‌راستا با فیلترهای سخت‌گیرانه‌ی Retriever).
                    'validity' => [
                        'require_price_positive'   => true,
                        'allowed_price_flags'      => ['ok'],
                        // خالی = بدون قید نوع آیتم. نمونه‌ها از قبل با فیلترهای سخت‌گیرانه‌ی
                        // Retriever (per-subcategory) عبور کرده‌اند؛ پس قید موبایل‌محور لازم نیست.
                        'required_item_type'       => '',
                        'require_include_in_stats' => true,
                    ],

                    // حذف تکرار بر پایه‌ی کلیدهای موجود (اولین کلید غیرخالی).
                    'dedupe' => ['enabled' => true, 'keys' => ['dedup_key', 'cross_dup_key', 'source_id', 'id']],

                    // حذف پرت (نوسان غیرعادی قیمت) نسبت به میانه‌ی کل مجموعه.
                    'outlier' => ['enabled' => true, 'low_factor' => 0.35, 'high_factor' => 3.0, 'min_n' => 5],

                    // تشخیص نوسان غیرعادی: CV پنجره‌ی جاری ≥ این ⇒ anomaly.
                    'volatility' => ['anomaly_cv' => 0.25],

                    // نرمال‌سازی امتیاز اطمینان روند (۰..۱۰۰).
                    'confidence' => [
                        'sample_full'        => 12,   // ≥ این تعداد (هر پنجره) ⇒ امتیاز «تعداد» کامل
                        'dispersion_zero_at' => 0.60, // CV ≥ این ⇒ امتیاز «پایداری» صفر
                        'dispersion_full_at' => 0.10, // CV ≤ این ⇒ امتیاز «پایداری» کامل
                        'weights' => ['count' => 0.60, 'stability' => 0.40],
                    ],

                    // آستانه‌های اختصاصی هر دسته (روی مشترک سوار می‌شوند؛ بدون ارث‌بری از دسته‌ی دیگر).
                    'category' => [
                        'digital'     => ['min_samples_per_window' => 5],
                        'vehicle'     => ['min_samples_per_window' => 4, 'up_threshold_percent' => 4.0, 'down_threshold_percent' => -4.0],
                        'real_estate' => ['min_samples_per_window' => 3, 'up_threshold_percent' => 5.0, 'down_threshold_percent' => -5.0],
                    ],
                ],

                // ── Evaluation (مرحله ۷): ارزیابی دقت تخمین با «قیمت واقعی معاملات» ──
                // منبع = deal_prices (قیمت واقعی معامله)، نه قیمت آگهی. موتور «خالص» و بدون
                // DB: فقط رکوردهای ارائه‌شده را می‌سنجد. در نبود قیمت واقعی هیچ ارزیابی ساختگی
                // انجام نمی‌شود. گاردهای Data Leakage در spec بخش ۴ اینجا متمرکزند.
                'evaluation' => [
                    'enabled' => true,
                    'version' => 'eval-1',

                    // حداقل تعداد معامله‌ی قابل‌ارزیابی برای گزارش تفکیکی (دسته/بازه/سطح).
                    'min_samples' => 5,

                    // بازه‌های قیمتی (تومان) برای گزارش خطا. to=null ⇒ بدون سقف.
                    'price_bands' => [
                        ['label' => 'lt_10m',    'from' => 0,          'to' => 10000000],
                        ['label' => '10m_50m',   'from' => 10000000,   'to' => 50000000],
                        ['label' => '50m_200m',  'from' => 50000000,   'to' => 200000000],
                        ['label' => '200m_1b',   'from' => 200000000,  'to' => 1000000000],
                        ['label' => 'gte_1b',    'from' => 1000000000, 'to' => null],
                    ],

                    // گاردهای Data Leakage (spec بخش ۴).
                    'leakage' => [
                        'require_agreed_after_estimate' => true, // تخمین باید پیش از معامله ثبت شده باشد
                        'require_id'                    => true, // شناسه‌ی قابل‌تطبیق الزامی
                        'require_timestamps'            => true, // هر دو زمان (تخمین/معامله) الزامی
                        'exclude_flagged_used_actual'   => true, // تخمین‌هایی که قیمت واقعی را دیده‌اند حذف شوند
                    ],

                    // دقت گزارش (پرهیز از اعشار زیاد).
                    'rounding' => ['decimals' => 2],

                    // آستانه‌ی اختصاصی هر دسته (فقط min_samples؛ ارزیابی همیشه per-category).
                    'category' => [
                        'digital'     => ['min_samples' => 5],
                        'vehicle'     => ['min_samples' => 4],
                        'real_estate' => ['min_samples' => 3],
                    ],
                ],

                // ── Orchestrator (مرحله ۸): Pipeline مرکزی تخمین ──
                // ترتیب اجرا: اعتبارسنجی → Retriever → Data Sufficiency → External (شرطی) →
                // ادغام کنترل‌شده → Price Engine → Adjustment → AI Supervisor → Confidence → پاسخ.
                // «Market Trend» و «Evaluation» در درخواست عادی اجرا نمی‌شوند؛ سرویس‌های
                // مستقل تحلیلی‌اند و فقط در زمان نیاز (opts) فراخوانی می‌شوند.
                'orchestrator' => [
                    'enabled' => true,
                    'version' => 'orch-1',

                    // دسته‌هایی که «تخمین قطعی» می‌دهند. همه‌ی دسته‌ها (دیجیتال، خودرو، املاک و
                    // دسته‌ی عمومی) به موتور وصل‌اند؛ در نبود داده‌ی کافی، خروجی «insufficient_data»
                    // می‌شود (نه مقدار ساختگی).
                    'definite_categories' => ['digital', 'vehicle', 'real_estate', 'generic'],

                    // ارز پیش‌فرض پاسخ (واحد پول همیشه در خروجی صریح اعلام می‌شود).
                    'default_currency' => 'IRT',

                    // سقف اندازه‌ی ورودی نرمال‌شده (بایت) — محافظت در برابر payload بزرگ.
                    'max_input_bytes' => 16384,

                    // اجرای Trend / Evaluation در همین درخواست؟ (پیش‌فرض: خیر — سرویس مستقل)
                    'trend_in_request'      => false,
                    'evaluation_in_request' => false,

                    // رفتار Supervisor=rejected: نتیجه علامت‌گذاری و برای بررسی انسانی ارجاع می‌شود
                    // و نباید به‌عنوان تخمین تأییدشده نمایش داده شود.
                    'rejected_status'   => 'flagged',
                    'rejected_action'   => 'manual_check',

                    // داده‌ی خارجی در Pipeline پیش‌فرض روشن است (با تأیید کاربر فعال شد).
                    'external_default_enabled' => true,

                    // بازه‌ی قیمت (q1..q3) در پاسخ، فقط اگر معتبر باشد.
                    'price_range' => ['enabled' => true],

                    // ── تنظیمات API عمومی (مرحله ۸، بخش ۴) ──
                    // سقف اندازه‌ی بدنه‌ی درخواست (بایت) — قبل از هر پردازش رد می‌شود.
                    'api_max_bytes'  => 65536,
                    // محدودیت نرخ بر پایه‌ی IP (کاربر مهمان/سشن).
                    'api_rate_ip'    => ['max' => 60, 'window' => 3600],
                    // محدودیت نرخ بر پایه‌ی کاربر (توکن Bearer).
                    'api_rate_user'  => ['max' => 120, 'window' => 3600],
                    // سقف زمان اجرای درخواست (ثانیه). ≥ max_wait خارجی (۲۴۰s) تا External Fetch برچین فرصت کامل بگیرد.
                    'api_time_limit' => 300,
                    // ثبت لاگ غیرحساس (بدون ورودی خام) در storage/logs.
                    'api_logging'    => ['enabled' => true],

                    // ── ثبت تاریخچه‌ی تخمین (مرحله ۸، بخش ۶) ──
                    // پیش‌فرض «خاموش»: تا تأیید صریح و اجرای Migration، هیچ نوشتنی انجام نمی‌شود.
                    // وقتی فعال شود و جدول موجود باشد، خلاصه‌ی تخمین برای ارزیابی آینده ثبت می‌شود.
                    'history' => [
                        'enabled' => false,
                        'table'   => 'estimate_pipeline_history',
                    ],

                    // ── موتور تخمین عمومی (مرحله ۹): اتصال رابط‌های کاربری ──
                    // فرم‌های سایت «متن آزاد» می‌گیرند؛ این لایه متن را به مشخصات ساختاریافته
                    // (subcategory/brand/model/…) تبدیل می‌کند و فقط برای زیردسته‌های پشتیبانی‌شده
                    // به Pipeline جدید می‌فرستد. بقیه‌ی زیردسته‌ها (هیبرید) روی مسیر قبلی AI می‌مانند.
                    'public_engine' => [
                        'enabled' => true,
                        // زیردسته‌های متصل به موتور جدید. همه‌ی زیردسته‌های شناخته‌شده به موتور
                        // مسیر می‌شوند؛ عمق/دقت هر دسته تابع داده و ماژول آن است (به‌صورت best-effort).
                        'engine_subcategories' => [
                            'mobile', 'laptop', 'tablet', 'console', 'smartwatch', 'camera', 'audio', 'tv',
                            'car',
                            'apartment', 'land', 'villa', 'commercial',
                            'other',
                        ],
                        // پارامترهای فراخوانی استخراج مشخصات با LLM.
                        'extract_temperature'  => 0.0,
                        'extract_max_tokens'   => 640,
                        'extract_min_title'    => 3,
                    ],
                ],

                // نسخه‌ی نرمال‌سازی؛ با تغییر قواعد نرمال‌سازی این را بالا ببر تا بازپردازش
                // ردیف‌های موجود را با نسخه‌ی جدید UPDATE کند (نه درج ردیف تکراری).
                // v0.2 = افزودن لایه‌ی Normalization مرحله ۵ (cleaner/normalizer/dedup/quality).
                // v0.3 = مرحله ۶.۲: پاک‌سازی مشخصات از نام مدل (رم/ظرفیت/دو سیم کارت) +
                //        وزن‌دارشدن «کامل بودن» در DQS.
                'norm_version' => 'norm-0.3',
            ],

            // ── نقشه‌ی دسته → زیردسته‌ها (منبع حقیقت ساختار) ──
            'categories' => [
                'digital' => [
                    'mobile', 'laptop', 'tablet', 'console', 'smartwatch', 'camera', 'audio', 'tv',
                ],
                // حضور در این نقشه یعنی «دسته شناخته‌شده» است؛ نبودش ⇒ پروفایل generic.
                'vehicle'     => ['car'],
                'real_estate' => ['apartment', 'land', 'villa', 'commercial'],
                // دسته‌ی عمومی: زیردسته‌های متفرقه که ماژول اختصاصی ندارند (best-effort).
                'generic'     => ['other'],
            ],

            // ── تنظیمات اختصاصی هر زیردسته (کلید = اسلاگ زیردسته) ──
            'subcategories' => [
                // ── موبایل (پایلوت؛ پر شده) ──
                'mobile' => [
                    // نوع آیتمِ «اصلی» این زیردسته (هم‌راستا با normalizer/retriever).
                    'primary_item_type' => 'device_original',
                    // آستانه‌های نمونه‌گیری فاز ممیزی (فقط‌خواندنی)
                    'sample' => [
                        'high_price_min' => 500000000, // آگهی «گران» برای بررسی واحد/فیک
                        'low_price_max'  => 2000000,   // آگهی «ارزان» برای بررسی نمادین/لوازم
                        'high_count'     => 20,
                        'low_count'      => 20,
                        'replica_count'  => 15,
                        'future_count'   => 15,
                    ],

                    // ── کلیدواژه‌های classifier (initial_assumption؛ هیچ واژه‌ی جادویی داخل کد) ──
                    // توجه: تطبیق‌ها روی متنِ نرمال‌شده انجام می‌شود؛ پس ZWNJ، ی/ک عربی و
                    // ارقام فارسی خودکار یکسان می‌شوند (حافظهٔ داخلی == حافظه داخلی).

                    // نشانه‌های آگهی «طرح/کپی» (device_replica)
                    'replica_keywords' => [
                        'طرح', 'طرح اصلی', 'کپی', 'های‌کپی', 'های کپی', 'فول کپی', 'فرست‌کپی',
                        'فرست کپی', 'master copy', 'کلون', 'رپلیکا', 'replica',
                    ],

                    // اسم‌های پیشرو/کلیدواژه‌ی لوازم جانبی (accessory)
                    'accessory_keywords' => [
                        'قاب', 'کاور', 'گارد', 'محافظ', 'محافظ صفحه', 'گلس', 'کابل', 'شارژر',
                        'آداپتور', 'مبدل', 'تبدیل', 'پاوربانک', 'پاور بانک', 'نگهدارنده',
                        'هولدر', 'پایه', 'استند', 'هندزفری', 'هدفون', 'هدست', 'ایرپاد',
                        'ایر پاد', 'بند', 'لنز', 'فیلتر',
                    ],

                    // نگاشت «کلیدواژه‌ی لوازم → نوع» برای پرکردن accessory_kind
                    'accessory_kinds' => [
                        'قاب' => 'case', 'کاور' => 'case', 'گارد' => 'case', 'محافظ' => 'case',
                        'محافظ صفحه' => 'glass', 'گلس' => 'glass',
                        'کابل' => 'cable', 'شارژر' => 'charger', 'آداپتور' => 'charger',
                        'مبدل' => 'charger', 'تبدیل' => 'charger',
                        'پاوربانک' => 'powerbank', 'پاور بانک' => 'powerbank',
                        'نگهدارنده' => 'holder', 'هولدر' => 'holder', 'پایه' => 'holder',
                        'استند' => 'holder',
                        'هندزفری' => 'headphone', 'هدفون' => 'headphone', 'هدست' => 'headphone',
                        'ایرپاد' => 'headphone', 'ایر پاد' => 'headphone',
                        'بند' => 'band', 'لنز' => 'lens', 'فیلتر' => 'lens',
                    ],

                    // قطعات (part)
                    'part_keywords' => [
                        'باتری', 'باطری', 'ال سی دی', 'ال‌سی‌دی', 'السیدی', 'تاچ', 'لمس',
                        'نمایشگر', 'پنل', 'برد', 'مادربرد', 'سوکت', 'اسپیکر', 'بلندگو', 'فلت',
                    ],

                    // نگاشت «کلیدواژه‌ی قطعه → نوع» برای پرکردن accessory_kind
                    'part_kinds' => [
                        'باتری' => 'battery', 'باطری' => 'battery',
                        'ال سی دی' => 'screen', 'ال‌سی‌دی' => 'screen', 'السیدی' => 'screen',
                        'تاچ' => 'screen', 'لمس' => 'screen', 'نمایشگر' => 'screen', 'پنل' => 'screen',
                        'برد' => 'board', 'مادربرد' => 'board', 'سوکت' => 'socket',
                        'اسپیکر' => 'speaker', 'بلندگو' => 'speaker', 'فلت' => 'flex',
                    ],

                    // اسم‌های عمومی دستگاه (نشانه‌ی «دستگاه است، نه لوازم»)
                    'device_nouns' => [
                        'گوشی', 'موبایل', 'تلفن', 'تبلت', 'آیپد', 'ipad', 'tablet',
                        'phone', 'mobile', 'smartphone', 'اسمارت فون',
                    ],

                    // نشانه‌های برند (برای تفکیک دستگاه از لوازم/قطعه)
                    'brand_keywords' => [
                        // فارسی
                        'آیفون', 'ایفون', 'اپل', 'سامسونگ', 'گلکسی', 'شیائومی', 'ردمی', 'پوکو',
                        'هواوی', 'آنر', 'نوکیا', 'ریلمی', 'وان پلاس', 'وان‌پلاس', 'اوپو', 'ویوو',
                        'موتورولا', 'سونی', 'اکسپریا', 'ایسوس', 'گوگل', 'پیکسل', 'جی ال ایکس',
                        'ورتو', 'اننفینکس', 'اچ تی سی', 'لنوو', 'تکنو', 'بلک‌بری',
                        // انگلیسی
                        'iphone', 'apple', 'samsung', 'galaxy', 'xiaomi', 'redmi', 'poco',
                        'huawei', 'honor', 'nokia', 'realme', 'oneplus', 'oppo', 'vivo',
                        'motorola', 'sony', 'xperia', 'asus', 'google', 'pixel', 'glx',
                        'vertu', 'infinix', 'htc', 'lenovo', 'tecno', 'blackberry', 'lg', 'lge',
                    ],

                    // نشانه‌های باندل/چند-مدلی (bundle_or_generic)
                    'bundle_keywords' => ['پکیج', 'باندل', 'bundle', 'آفر ویژه'],

                    // ── حذف اعداد ظرفیت/رم از «شمارش ارجاع مدل» (اصلاح قاعده باندل) ──
                    // مقادیر خالص ظرفیت/رم (نه شماره‌ی مدل): ۱۲۸/۲۵۶ در «a17 4 128» نباید
                    // به‌عنوان مدل شمرده شوند. عمداً بدون شرط «وجود برند» اعمال می‌شود.
                    'storage_capacity_values' => [32, 64, 128, 256, 512],

                    // الگوی ظرفیت با پسوند: 256g / 128gb / 1tb
                    'storage_pattern_regex' => '/^\d{1,4}(g|gb|tb)$/',

                    // ── واژه‌های شمارش (اصلاح مرحله ۶.۲) ──
                    // عددی که بلافاصله قبل از این واژه بیاید «تعداد» است، نه شماره‌ی مدل.
                    // مثال: «3 عدد کابل تایپ سی» → عدد ۳ شماره‌ی مدل نیست؛ پس نشانه‌ی
                    // دستگاه ایجاد نمی‌کند و آگهی درست به‌عنوان accessory طبقه‌بندی می‌شود.
                    'quantity_keywords' => ['عدد', 'تعداد', 'دستگاه', 'جفت'],

                    // ── نشانه‌های دستگاه معیوب (باید از آمار «گوشی سالم» حذف شود) ──
                    // خروجی classifier: item_type=device_original + excluded_reason=defective
                    'defective_keywords' => [
                        'صفحه شکسته', 'شکسته', 'خراب', 'خرابه', 'معیوب', 'داغی', 'تعمیری',
                        'لتی', 'لت شده', 'تابلو', 'فقط برد', 'برد گوشی', 'برد خورده', 'برد شده',
                    ],

                    // ── نشانه‌های پرچم قیمت (برای لایه‌ی norm؛ در ابزار dry-run پیش‌نمایشی محاسبه می‌شود) ──
                    'installment_keywords' => [
                        'اقساط', 'اقساطی', 'قسط', 'قسطی', 'چک', 'سفته', 'دیجی پی', 'دیجی‌پی',
                        'پرداخت مرحله', 'مرحله ای', 'پرداخت ماهانه',
                    ],
                    'negotiable_keywords' => ['توافقی', 'مذاکره', 'قابل مذاکره'],
                    'price_flags' => [
                        'symbolic_max'     => 3000000,    // زیر این مبلغ → نمادین
                        'unit_suspect_min' => 1000000000, // بالای این مبلغ → مشکوک به ریال/تومان
                    ],

                    // الگوی «سلامت باتری» تا «باطری۱۰۰» اشتباهی قطعه (part) شمرده نشود.
                    'battery_health_regex' => '/(?:سلامت|باطری|باتری|درصد|هندلز)\s*\d{1,3}/u',

                    // الگوی مدل‌های آینده/پیش‌فروش برای بررسی (iphone 17/18 …)
                    'future_model_regex' => '/(?:iphone|آیفون|ایفون)\s*1[789]\b/iu',

                    // نیمه‌عمر وزن‌دهی زمانی (روز) برای دیجیتال — initial_assumption
                    'time_decay_tau_days' => 45,

                    // ─────────────────────────────────────────────────────────────
                    // ── لایه‌ی Normalization (مرحله ۵) ──────────────────────────────
                    // ─────────────────────────────────────────────────────────────

                    // نقشه‌ی «نام برند (نرمال‌شده) → کلید کانونیک برند».
                    // تطبیق روی متنِ نرمال‌شده انجام می‌شود (ی/ک عربی، ZWNJ، ارقام).
                    'brand_canonical' => [
                        'اپل' => 'apple', 'آیفون' => 'apple', 'ایفون' => 'apple', 'iphone' => 'apple',
                        'سامسونگ' => 'samsung', 'گلکسی' => 'samsung', 'galaxy' => 'samsung', 'samsung' => 'samsung',
                        'شیائومی' => 'xiaomi', 'xiaomi' => 'xiaomi', 'ردمی' => 'xiaomi', 'redmi' => 'xiaomi',
                        'پوکو' => 'xiaomi', 'poco' => 'xiaomi',
                        'هواوی' => 'huawei', 'huawei' => 'huawei', 'آنر' => 'honor', 'honor' => 'honor',
                        'نوکیا' => 'nokia', 'nokia' => 'nokia', 'ریلمی' => 'realme', 'realme' => 'realme',
                        'وان پلاس' => 'oneplus', 'وانپلاس' => 'oneplus', 'oneplus' => 'oneplus',
                        'اوپو' => 'oppo', 'oppo' => 'oppo', 'ویوو' => 'vivo', 'vivo' => 'vivo',
                        'موتورولا' => 'motorola', 'motorola' => 'motorola',
                        'سونی' => 'sony', 'sony' => 'sony', 'اکسپریا' => 'sony', 'xperia' => 'sony',
                        'ایسوس' => 'asus', 'asus' => 'asus',
                        'گوگل' => 'google', 'google' => 'google', 'پیکسل' => 'google', 'pixel' => 'google',
                        'جی ال ایکس' => 'glx', 'glx' => 'glx',
                        'ورتو' => 'vertu', 'vertu' => 'vertu',
                        'اننفینکس' => 'infinix', 'infinix' => 'infinix',
                        'اچ تی سی' => 'htc', 'اچتیسی' => 'htc', 'htc' => 'htc',
                        'لنوو' => 'lenovo', 'lenovo' => 'lenovo', 'تکنو' => 'tecno', 'tecno' => 'tecno',
                        'بلک بری' => 'blackberry', 'بلکبری' => 'blackberry', 'blackberry' => 'blackberry',
                        'ال جی' => 'lg', 'lg' => 'lg', 'lge' => 'lg',
                        'بلک ویو' => 'blackview', 'blackview' => 'blackview',
                    ],

                    // واحد ظرفیت (نرمال‌شده) → ضریب تبدیل به گیگابایت.
                    'storage_units' => [
                        'گیگابایت' => 1, 'گیگ' => 1, 'گیگا' => 1, 'gb' => 1, 'g' => 1, 'gigabyte' => 1,
                        'ترابایت' => 1024, 'tb' => 1024, 't' => 1024,
                    ],

                    // کلیدواژه‌های صریح RAM (فقط با ذکر صریح استخراج می‌شود؛ هرگز حدس نزن).
                    // اصلاح مرحله ۶.۲: «رام» (نگارش رایج بازار) هم افزوده شد تا هم استخراج RAM
                    // و هم حذف عددِ RAM از نام مدل («a7 pro رام 4» → a7-pro) درست انجام شود.
                    'ram_keywords' => ['رم', 'رام', 'ram', 'حافظه رم', 'حافظهٔ رم'],

                    // واژه‌هایی که هنگام ساخت «مدل کانونیک» از عنوان/برند و مدل حذف می‌شوند
                    // (رنگ، وضعیت، واژگان تبلیغاتی/حافظه). واژه‌های عمومی حذف نمی‌شوند تا مدل خراب نشود.
                    'model_stopwords' => [
                        'سالم', 'نوی', 'نو', 'کارکرده', 'درحدنو', 'در حد نو', 'بدون مشابه', 'بدونمشابه',
                        'مشکی', 'سفید', 'طلایی', 'نقره ای', 'نقره‌ای', 'سیلور', 'خاکستری', 'آبی', 'قرمز',
                        'سبز', 'بنفش', 'صورتی', 'تیفانی', 'نچرال', 'گلد', 'بلو', 'رد', 'گرین', 'پرفکت',
                        'سری', 'مدل', 'گوشی', 'موبایل', 'اسمارت فون', 'فول', 'full', 'copy', 'کپی',
                        'طرح', 'اصلی', 'درجه', 'یک', 'dy', 'zda', 'zaa', 'b77', 'zwn', 'نرمال',
                        'حافظه', 'داخلی', 'گیگابایت', 'گیگ', 'گیگا', 'ظرفیت', 'حجم',
                        'و', 'با', 'دارای', 'دارد', 'درصد', 'بنزین', 'باطری',
                        // اصلاح مرحله ۶.۲: واژه‌های «مشخصات» نباید وارد نام مدل شوند.
                        // مثال: «a07 دو سیم کارت رم 4» → مدل خالص «a07» (نه a07-دو-سیم-کارت-رم-4).
                        // اعداد ظرفیت/RAM همچنان با storage_capacity_values/storage_pattern_regex
                        // و رم با ram_keywords (جدا از نام مدل) مدیریت می‌شوند.
                        'رم', 'رام', 'ram', 'rom', 'حافظه رم',
                        'دو', 'تک', 'سیم', 'کارت', 'سیمکارت', 'دو سیم کارت',
                        'gb', 'g', 'tb', 'gigabyte', 'terabyte', 'مگابایت', 'مگا',
                        // واژه‌های «کشور/منطقه‌ی ساخت» که نباید وارد مدل کانونیک شوند.
                        // بدون این‌ها ردیف‌های یک مدل بین کلیدهای مختلف پخش می‌شوند
                        // (مثال دیده‌شده: samsung|a17-ویتنام جدا از samsung|a17).
                        'ویتنام', 'چین', 'چینی', 'کره', 'امارات', 'دبی', 'هند', 'ژاپن',
                        'آمریکا', 'هنگ کنگ', 'گلوبال',
                        'vietnam', 'china', 'korea', 'uae', 'dubai', 'india', 'japan',
                        'usa', 'hongkong', 'global',
                    ],

                    // نگاشت «واژه‌ی مدل (نرمال‌شده) → شکل کانونیک» برای یکسان‌سازی
                    // نگارش فارسی/انگلیسی یک مدل (پرو مکس == pro max).
                    'model_token_canonical' => [
                        'پرومکس' => 'pro max',
                        'پرو' => 'pro', 'مکس' => 'max', 'مینی' => 'mini', 'پلاس' => 'plus',
                        'اولترا' => 'ultra', 'نوت' => 'note', 'لایت' => 'lite',
                        'ایر' => 'air', 'اس' => 's',
                    ],

                    // نقشه‌ی «وضعیت خام (نرمال‌شده) → وضعیت کانونیک».
                    'condition_map' => [
                        'کارکرده' => 'used', 'در حد نو' => 'like_new', 'درحدنو' => 'like_new',
                        'نو' => 'new', 'آکبند' => 'new', 'آک' => 'new', 'نیاز به تعمیر' => 'needs_repair',
                        'صفحه شکسته' => 'broken', 'خراب' => 'broken', 'معیوب' => 'broken',
                    ],

                    // آستانه‌های تشخیص قیمت پرت (outlier) نسبت به میانه‌ی مدل (initial_assumption).
                    'outlier' => [
                        'low_factor'  => 0.35, // کمتر از ۳۵٪ میانه → پرت پایین
                        'high_factor' => 3.00, // بیشتر از ۳۰۰٪ میانه → پرت بالا
                        'min_n'       => 5,    // حداقل نمونه برای فعال‌شدن تشخیص پرت
                    ],

                    // آستانه‌های تشخیص تکرار (میانگین شباهت توکنی برای آگهی‌های هم‌مدل).
                    'dedupe' => [
                        'title_sim_threshold' => 0.90, // شباهت عنوان نرمال‌شده برای «تکرار همان آگهی»
                    ],

                    // فیلدهای «کامل بودن مشخصات» برای Data Quality (زیردسته‌محور) — مرحله ۶.۲.
                    // اصلاح: به‌جای شمارش یکسان، «وزن اهمیت» هر فیلد تعریف می‌شود (مجموع = ۱).
                    // دلیل هر وزن (مستند):
                    //   brand/model = 1.00 → بدون این دو، کلید کانونیک ساخته نمی‌شود (ضروری).
                    //   storage_gb  = 0.70 → مستقیماً روی قیمت اثر دارد.
                    //   condition   = 0.50 → نو/کارکرده بر قیمت اثر دارد.
                    //   city        = 0.30 → زمینه‌ی بازار، اثر غیرمستقیم.
                    //   battery_health/body_condition = 0.20 → در آگهی‌های بازار تقریباً همیشه
                    //     غایب‌اند (۶۲۱ و ۴۹۴ ردیف از ۶۷۰ در Dry-run واقعی)؛ پس نبودشان نباید
                    //     DQS را بی‌جهت پایین بکشد، ولی حضورشان امتیاز مثبت می‌دهد.
                    'data_quality' => [
                        'completeness_field_weights' => [
                            'brand'          => 1.00,
                            'model'          => 1.00,
                            'storage_gb'     => 0.70,
                            'condition'      => 0.50,
                            'city'           => 0.30,
                            'battery_health' => 0.20,
                            'body_condition' => 0.20,
                        ],
                        // نگاشت «price_flag → سیگنال اعتبار قیمت (۰..۱)».
                        'price_validity' => [
                            'ok'           => 1.0,
                            'symbolic'     => 0.55,
                            'installment'  => 0.35,
                            'negotiable'   => 0.25,
                            'unit_suspect' => 0.20,
                            'outlier'      => 0.15,
                            'invalid'      => 0.0,
                        ],
                    ],
                ],

                // ── سایر زیردسته‌های دیجیتال (فقط ساختار؛ بعداً پر می‌شوند) ──
                'laptop'     => [],
                'tablet'     => [],
                // «کنسول» روی ماژول عمومی است؛ دیوار برند/مدل را دارد اما با کلیدهای
                // «سازنده»/«مدل» و مقدار برند به‌شکل «سونی - Sony». این نگاشت، برند را به
                // کلید کانونیک یکدست (sony/microsoft/nintendo) تبدیل می‌کند تا آگهی‌های
                // کنسول (دارای مدل) پذیرفته و کلید کانونیک‌شان هم‌راستا شود.
                'console'    => [
                    'brand_canonical' => [
                        'سونی'        => 'sony',
                        'sony'        => 'sony',
                        'playstation' => 'sony',
                        'پلی استیشن'   => 'sony',
                        'پلی‌استیشن'   => 'sony',
                        'مایکروسافت'   => 'microsoft',
                        'microsoft'   => 'microsoft',
                        'ایکس باکس'    => 'microsoft',
                        'ایکس‌باکس'    => 'microsoft',
                        'xbox'        => 'microsoft',
                        'نینتندو'      => 'nintendo',
                        'nintendo'    => 'nintendo',
                    ],
                ],
                'smartwatch' => [],
                'camera'     => [],
                'audio'      => [],
                'tv'         => [],

                // ── خودرو ──
                'car' => [
                    'primary_item_type' => 'car',
                    'schema_fields' => [
                        'brand' => ['type' => 'string', 'nullable' => false],
                        'model' => ['type' => 'string', 'nullable' => false],
                        'year' => ['type' => 'int', 'nullable' => true],
                        'mileage_km' => ['type' => 'int', 'nullable' => true],
                        'trim' => ['type' => 'string', 'nullable' => true],
                        'city' => ['type' => 'string', 'nullable' => true],
                        'condition' => ['type' => 'string', 'nullable' => true],
                        'body_condition' => ['type' => 'string', 'nullable' => true],
                        'transmission' => ['type' => 'string', 'nullable' => true],
                        'color' => ['type' => 'string', 'nullable' => true],
                    ],
                    'attributes_map' => [
                        'برند' => ['field' => 'brand', 'cast' => 'string'],
                        'مدل' => ['field' => 'model', 'cast' => 'string'],
                        'سال' => ['field' => 'year', 'cast' => 'int'],
                        'سال ساخت' => ['field' => 'year', 'cast' => 'int'],
                        'کارکرد' => ['field' => 'mileage_km', 'cast' => 'int'],
                        'تیپ' => ['field' => 'trim', 'cast' => 'string'],
                        'شهر' => ['field' => 'city', 'cast' => 'string'],
                        'وضعیت' => ['field' => 'condition', 'cast' => 'string'],
                        'وضعیت بدنه' => ['field' => 'body_condition', 'cast' => 'string'],
                        'گیربکس' => ['field' => 'transmission', 'cast' => 'string'],
                        'رنگ' => ['field' => 'color', 'cast' => 'string'],
                    ],
                    'brand_canonical' => [
                        'پژو' => 'peugeot', 'peugeot' => 'peugeot',
                        'ایران خودرو' => 'ikco', 'ایرانخودرو' => 'ikco',
                        'سایپا' => 'saipa', 'saipa' => 'saipa',
                        'پراید' => 'saipa', 'pride' => 'saipa',
                        'سمند' => 'ikco', 'دنا' => 'ikco', 'رانا' => 'ikco', 'تارا' => 'ikco',
                        'پارس' => 'peugeot', '۲۰۶' => 'peugeot', '206' => 'peugeot',
                        'تیبا' => 'saipa', 'کوییک' => 'saipa', 'شاهین' => 'saipa',
                        'هیوندای' => 'hyundai', 'hyundai' => 'hyundai',
                        'کیا' => 'kia', 'kia' => 'kia',
                        'تویوتا' => 'toyota', 'toyota' => 'toyota',
                        'بنز' => 'mercedes', 'mercedes' => 'mercedes',
                        'بی ام و' => 'bmw', 'bmw' => 'bmw',
                    ],
                    'model_brand_map' => [
                        'پراید' => 'saipa', 'pride' => 'saipa',
                        'سمند' => 'ikco', 'دنا' => 'ikco', 'رانا' => 'ikco', 'تارا' => 'ikco',
                        '۲۰۶' => 'peugeot', '206' => 'peugeot', 'پارس' => 'peugeot',
                        'تیبا' => 'saipa', 'کوییک' => 'saipa', 'شاهین' => 'saipa',
                    ],
                ],

                // ── املاک ──
                'apartment' => [
                    'primary_item_type' => 'apartment',
                    'schema_fields' => [
                        'city' => ['type' => 'string', 'nullable' => false],
                        'district' => ['type' => 'string', 'nullable' => true],
                        'area' => ['type' => 'int', 'nullable' => false],
                        'rooms' => ['type' => 'int', 'nullable' => true],
                        'year_built' => ['type' => 'int', 'nullable' => true],
                        'floor' => ['type' => 'int', 'nullable' => true],
                        'property_type' => ['type' => 'string', 'nullable' => true],
                    ],
                    'attributes_map' => [
                        'شهر' => ['field' => 'city', 'cast' => 'string'],
                        'محله' => ['field' => 'district', 'cast' => 'string'],
                        'منطقه' => ['field' => 'district', 'cast' => 'string'],
                        'متراژ' => ['field' => 'area', 'cast' => 'int'],
                        'اتاق' => ['field' => 'rooms', 'cast' => 'int'],
                        'خواب' => ['field' => 'rooms', 'cast' => 'int'],
                        'سال ساخت' => ['field' => 'year_built', 'cast' => 'int'],
                        'طبقه' => ['field' => 'floor', 'cast' => 'int'],
                    ],
                ],
                'land' => [
                    'primary_item_type' => 'land',
                    'schema_fields' => [
                        'city' => ['type' => 'string', 'nullable' => false],
                        'area' => ['type' => 'int', 'nullable' => false],
                        'property_type' => ['type' => 'string', 'nullable' => true],
                    ],
                    'attributes_map' => [
                        'شهر' => ['field' => 'city', 'cast' => 'string'],
                        'متراژ' => ['field' => 'area', 'cast' => 'int'],
                    ],
                ],
                'villa' => [
                    'primary_item_type' => 'villa',
                    'schema_fields' => [
                        'city' => ['type' => 'string', 'nullable' => false],
                        'area' => ['type' => 'int', 'nullable' => false],
                        'year_built' => ['type' => 'int', 'nullable' => true],
                        'property_type' => ['type' => 'string', 'nullable' => true],
                    ],
                    'attributes_map' => [
                        'شهر' => ['field' => 'city', 'cast' => 'string'],
                        'متراژ' => ['field' => 'area', 'cast' => 'int'],
                        'سال ساخت' => ['field' => 'year_built', 'cast' => 'int'],
                    ],
                ],
                'commercial' => [
                    'primary_item_type' => 'commercial',
                    'schema_fields' => [
                        'city' => ['type' => 'string', 'nullable' => false],
                        'area' => ['type' => 'int', 'nullable' => false],
                        'property_type' => ['type' => 'string', 'nullable' => true],
                    ],
                    'attributes_map' => [
                        'شهر' => ['field' => 'city', 'cast' => 'string'],
                        'متراژ' => ['field' => 'area', 'cast' => 'int'],
                    ],
                ],
                'other' => [
                    'primary_item_type' => 'item',
                ],
            ],
        ];

        return $cfg;
    }
}

if (!function_exists('swaapin_estimate_cfg')) {
    /**
     * خواندن یک مسیر تنظیمات با نقطه.
     * مثال: swaapin_estimate_cfg('subcategories.mobile.sample.high_count', 20)
     */
    function swaapin_estimate_cfg(string $path, mixed $default = null): mixed
    {
        $node = swaapin_estimate_config();
        foreach (explode('.', $path) as $seg) {
            if (!is_array($node) || !array_key_exists($seg, $node)) {
                return $default;
            }
            $node = $node[$seg];
        }
        return $node;
    }
}

if (!function_exists('swaapin_estimate_categories')) {
    /**
     * نقشه‌ی «دسته → فهرست زیردسته‌ها».
     *
     * @return array<string,array<int,string>>
     */
    function swaapin_estimate_categories(): array
    {
        $cats = swaapin_estimate_cfg('categories', []);
        return is_array($cats) ? $cats : [];
    }
}

if (!function_exists('swaapin_estimate_subcategories')) {
    /**
     * فهرست زیردسته‌های یک دسته (خالی اگر دسته ناشناس باشد).
     *
     * @return array<int,string>
     */
    function swaapin_estimate_subcategories(string $category): array
    {
        $list = swaapin_estimate_cfg('categories.' . $category, []);
        return is_array($list) ? array_values($list) : [];
    }
}

if (!function_exists('swaapin_estimate_category_of')) {
    /**
     * یافتن دسته‌ی یک زیردسته (null اگر ثبت نشده باشد).
     */
    function swaapin_estimate_category_of(string $subcategory): ?string
    {
        foreach (swaapin_estimate_categories() as $category => $subs) {
            if (in_array($subcategory, $subs, true)) {
                return $category;
            }
        }
        return null;
    }
}

if (!function_exists('swaapin_estimate_subcategory_item_type')) {
    /**
     * نوع آیتمِ «اصلی» یک زیردسته: اول از `subcategories.<sub>.primary_item_type`،
     * وگرنه از پیش‌فرض مشترک `core.subcategory_defaults.primary_item_type`.
     * خالی = بدون قید نوع آیتم (همه‌ی انواع قابل‌بررسی‌اند).
     */
    function swaapin_estimate_subcategory_item_type(string $subcategory): string
    {
        $subcategory = strtolower(trim($subcategory));
        if ($subcategory !== '') {
            $v = swaapin_estimate_cfg('subcategories.' . $subcategory . '.primary_item_type', null);
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        $d = swaapin_estimate_cfg('core.subcategory_defaults.primary_item_type', '');
        return is_string($d) ? $d : '';
    }
}

if (!function_exists('swaapin_estimate_primary_item_types')) {
    /**
     * فهرست همه‌ی نوع‌های آیتمِ «اصلی» تعریف‌شده در config (برای دفاع لایه‌ای در لایه‌های پایین).
     *
     * @return list<string>
     */
    function swaapin_estimate_primary_item_types(): array
    {
        $out = [];
        $subs = swaapin_estimate_cfg('subcategories', []);
        if (is_array($subs)) {
            foreach ($subs as $s) {
                if (is_array($s) && isset($s['primary_item_type'])
                    && is_string($s['primary_item_type']) && $s['primary_item_type'] !== '') {
                    $out[] = $s['primary_item_type'];
                }
            }
        }
        $d = swaapin_estimate_cfg('core.subcategory_defaults.primary_item_type', '');
        if (is_string($d) && $d !== '') {
            $out[] = $d;
        }
        return array_values(array_unique($out));
    }
}

if (!function_exists('swaapin_estimate_subcategory_cfg')) {
    /**
     * خواندن تنظیم یک زیردسته با زنجیرهٔ fallback:
     * subcategories.<sub>.<key> → core.category_defaults.<cat>.<key> → core.subcategory_defaults.<key>
     */
    function swaapin_estimate_subcategory_cfg(string $subcategory, string $key, mixed $default = null): mixed
    {
        $sub = strtolower(trim($subcategory));
        if ($sub !== '') {
            $v = swaapin_estimate_cfg('subcategories.' . $sub . '.' . $key, null);
            if ($v !== null) {
                return $v;
            }
            $cat = swaapin_estimate_category_of($sub);
            if (is_string($cat) && $cat !== '') {
                $cv = swaapin_estimate_cfg('core.category_defaults.' . $cat . '.' . $key, null);
                if ($cv !== null) {
                    return $cv;
                }
            }
        }
        $d = swaapin_estimate_cfg('core.subcategory_defaults.' . $key, null);
        return $d !== null ? $d : $default;
    }
}
