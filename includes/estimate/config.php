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
                        'required_item_type'       => 'device_original', // فقط گوشی اصلی
                        // این پرچم‌ها هرگز وارد آمار نمی‌شوند (نمادین/نامعتبر/مشکوک/اقساطی/توافقی/پرت).
                        'forbidden_price_flags'    => ['symbolic', 'invalid', 'unit_suspect', 'installment', 'negotiable', 'outlier'],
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
                // 'vehicles'    => [...], // بعداً، بدون دست‌زدن به هسته
                // 'real-estate' => [...], // بعداً، بدون دست‌زدن به هسته
            ],

            // ── تنظیمات اختصاصی هر زیردسته (کلید = اسلاگ زیردسته) ──
            'subcategories' => [
                // ── موبایل (پایلوت؛ پر شده) ──
                'mobile' => [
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
                'console'    => [],
                'smartwatch' => [],
                'camera'     => [],
                'audio'      => [],
                'tv'         => [],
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
