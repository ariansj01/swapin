<?php
/**
 * Category-specific detail fields for the listing wizard ("جزئیات آگهی" step).
 *
 * هر زیردسته (categories با parent_id > 0) یک لیست از تعریف فیلد دارد. این فیلدها
 * در سمت کلاینت به‌صورت داینامیک رندر می‌شوند (listings/create.php) و در سمت سرور
 * با category_detail_attrs_from_input() اعتبارسنجی می‌شوند.
 *
 * الف) مقادیر فیلدهای select با «برچسب فارسی» در listings.listing_attrs ذخیره می‌شوند.
 * ب) فیلد ویژه‌ی condition مستقیماً روی ستون listings.condition نگاشت می‌شود.
 * ج) کلید هر فیلد پایدار است تا در آینده بتوان روی آن فیلتر/تحلیل انجام داد.
 */

if (!function_exists('swaapin_condition_options')) {
    function swaapin_condition_options(): array {
        return [
            'new'      => 'نو',
            'like_new' => 'در حد نو',
            'good'     => 'خوب',
            'fair'     => 'متوسط',
            'poor'     => 'ضعیف',
        ];
    }
}

if (!function_exists('swaapin_cf_text')) {
    function swaapin_cf_text(string $key, string $label, string $placeholder = ''): array {
        return ['key' => $key, 'label' => $label, 'type' => 'text', 'placeholder' => $placeholder, 'required' => false];
    }
}

if (!function_exists('swaapin_cf_number')) {
    function swaapin_cf_number(string $key, string $label, string $placeholder = ''): array {
        return ['key' => $key, 'label' => $label, 'type' => 'number', 'placeholder' => $placeholder, 'required' => false];
    }
}

if (!function_exists('swaapin_cf_select')) {
    function swaapin_cf_select(string $key, string $label, array $options): array {
        return ['key' => $key, 'label' => $label, 'type' => 'select', 'options' => $options, 'required' => false];
    }
}

if (!function_exists('swaapin_cf_condition')) {
    /** فیلد استاندارد «وضعیت کالا» که روی ستون listings.condition نگاشت می‌شود. */
    function swaapin_cf_condition(array $overrides = []): array {
        return array_merge([
            'key'      => 'condition',
            'label'    => 'وضعیت کالا',
            'type'     => 'select',
            'options'  => swaapin_condition_options(),
            'required' => true,
            'column'   => 'condition',
        ], $overrides);
    }
}

if (!function_exists('category_detail_schema')) {
    /**
     * نقشه‌ی کامل اسلاگ زیردسته ⇒ فیلدهای جزئیات.
     *
     * @return array<string, list<array<string,mixed>>>
     */
    function category_detail_schema(): array {
        $t    = static fn(string $k, string $l, string $p = '') => swaapin_cf_text($k, $l, $p);
        $n    = static fn(string $k, string $l, string $p = '') => swaapin_cf_number($k, $l, $p);
        $s    = static fn(string $k, string $l, array $o) => swaapin_cf_select($k, $l, $o);
        $cond = static fn() => swaapin_cf_condition();

        $yesNo   = ['has' => 'دارد', 'none' => 'ندارد'];
        $storage = ['32' => '۳۲ گیگابایت', '64' => '۶۴ گیگابایت', '128' => '۱۲۸ گیگابایت', '256' => '۲۵۶ گیگابایت', '512' => '۵۱۲ گیگابایت', '1024' => '۱ ترابایت', '2048' => '۲ ترابایت'];
        $ram     = ['2' => '۲ گیگابایت', '3' => '۳ گیگابایت', '4' => '۴ گیگابایت', '6' => '۶ گیگابایت', '8' => '۸ گیگابایت', '12' => '۱۲ گیگابایت', '16' => '۱۶ گیگابایت', '32' => '۳۲ گیگابایت', '64' => '۶۴ گیگابایت'];
        $clothingSize = ['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', 'xxl' => 'XXL', 'free' => 'سایز آزاد'];

        return [
            // ─────────────────────────────────────── املاک
            'apartment' => [
                $n('area_sqm', 'متراژ (متر مربع)', 'مثلاً ۱۲۰'),
                $n('rooms', 'تعداد اتاق', 'مثلاً ۳'),
                $n('floor', 'طبقه', 'مثلاً ۴'),
                $n('build_year', 'سال ساخت', 'مثلاً ۱۳۹۸'),
                $s('parking', 'پارکینگ', $yesNo),
                $cond(),
            ],
            'villa' => [
                $n('area_sqm', 'متراژ (متر مربع)', 'مثلاً ۳۰۰'),
                $n('rooms', 'تعداد اتاق', 'مثلاً ۴'),
                $n('floors', 'تعداد طبقات', 'مثلاً ۲'),
                $n('build_year', 'سال ساخت', 'مثلاً ۱۳۹۵'),
                $s('yard', 'حیاط / باغ', $yesNo),
                $cond(),
            ],
            'land' => [
                $n('area_sqm', 'متراژ (متر مربع)', 'مثلاً ۵۰۰'),
                $s('usage', 'کاربری', ['residential' => 'مسکونی', 'commercial' => 'تجاری', 'agricultural' => 'کشاورزی', 'industrial' => 'صنعتی', 'other' => 'سایر']),
                $s('deed', 'نوع سند', ['single' => 'تک‌برگ', 'old' => 'منگوله‌دار', 'promise' => 'قولنامه‌ای', 'other' => 'سایر']),
                $cond(),
            ],
            'commercial' => [
                $n('area_sqm', 'متراژ (متر مربع)', 'مثلاً ۸۰'),
                $s('usage', 'نوع کاربری', ['office' => 'اداری', 'shop' => 'تجاری / مغازه', 'warehouse' => 'انبار', 'showroom' => 'نمایشگاه', 'other' => 'سایر']),
                $n('floor', 'طبقه', 'مثلاً ۱'),
                $cond(),
            ],
            'apartment-rent' => [
                $n('area_sqm', 'متراژ (متر مربع)', 'مثلاً ۱۰۰'),
                $n('rooms', 'تعداد اتاق', 'مثلاً ۲'),
                $n('floor', 'طبقه', 'مثلاً ۳'),
                $n('build_year', 'سال ساخت', 'مثلاً ۱۴۰۰'),
                $s('furnished', 'وضعیت مبلمان', ['full' => 'مبله', 'semi' => 'نیمه‌مبله', 'none' => 'بدون مبلمان']),
                $cond(),
            ],
            'villa-rent' => [
                $n('area_sqm', 'متراژ (متر مربع)', 'مثلاً ۲۰۰'),
                $n('rooms', 'تعداد اتاق', 'مثلاً ۳'),
                $n('floors', 'تعداد طبقات', 'مثلاً ۲'),
                $s('yard', 'حیاط / باغ', $yesNo),
                $cond(),
            ],

            // ─────────────────────────────────────── وسایل نقلیه
            'car' => [
                $t('color', 'رنگ', 'مثلاً سفید'),
                $n('car_year', 'سال ساخت (شمسی)', 'مثلاً ۱۴۰۱'),
                $n('mileage_km', 'کارکرد (کیلومتر)', 'مثلاً ۴۵۰۰۰'),
                $s('gearbox', 'گیربکس', ['auto' => 'اتوماتیک', 'manual' => 'دنده‌ای']),
                $s('fuel', 'نوع سوخت', ['petrol' => 'بنزینی', 'diesel' => 'دیزلی', 'hybrid' => 'هیبرید', 'electric' => 'برقی', 'cng' => 'دوگانه‌سوز']),
                $s('body_status', 'وضعیت بدنه', ['healthy' => 'سالم', 'minor' => 'خط‌وخش جزئی', 'painted' => 'صافکاری و نقاشی', 'accident' => 'تصادفی']),
                $cond(),
            ],
            'motorcycles' => [
                $t('color', 'رنگ', 'مثلاً مشکی'),
                $n('car_year', 'سال ساخت (شمسی)', 'مثلاً ۱۴۰۰'),
                $n('mileage_km', 'کارکرد (کیلومتر)', 'مثلاً ۱۲۰۰۰'),
                $s('motor_type', 'نوع موتور', ['scooter' => 'اسکوتر', 'sport' => 'اسپرت', 'cruiser' => 'کروزر', 'offroad' => 'آفرود', 'electric' => 'برقی', 'other' => 'سایر']),
                $cond(),
            ],
            'heavy-vehicles' => [
                $s('heavy_type', 'نوع وسیله', ['truck' => 'کامیون', 'dump' => 'کمپرسی', 'loader' => 'لودر', 'excavator' => 'بیل مکانیکی', 'crane' => 'جرثقیل', 'trailer' => 'تریلی', 'other' => 'سایر']),
                $n('car_year', 'سال ساخت (شمسی)', 'مثلاً ۱۳۹۵'),
                $n('working_hours', 'ساعت کارکرد', 'مثلاً ۸۰۰۰'),
                $cond(),
            ],
            'car-parts' => [
                $t('part_type', 'نوع قطعه', 'مثلاً چراغ جلو'),
                $t('car_brand', 'برند خودرو', 'مثلاً پژو'),
                $s('origin', 'اصالت', ['original' => 'اصلی', 'aftermarket' => 'غیراصل', 'used' => 'استوک']),
                $cond(),
            ],

            // ─────────────────────────────────────── کالای دیجیتال
            'mobile-phones' => [
                $t('color', 'رنگ', 'مثلاً مشکی'),
                $s('storage', 'حافظه داخلی', $storage),
                $s('ram', 'حافظه رم', $ram),
                $n('battery_health', 'سلامت باتری (٪)', 'مثلاً ۹۰'),
                $s('warranty', 'گارانتی', ['yes' => 'دارد', 'no' => 'ندارد', 'expired' => 'منقضی‌شده']),
                $cond(),
            ],
            'tablet' => [
                $t('color', 'رنگ', 'مثلاً نقره‌ای'),
                $s('storage', 'حافظه داخلی', $storage),
                $s('ram', 'حافظه رم', $ram),
                $s('network', 'نوع اتصال', ['wifi' => 'فقط وای‌فای', 'cellular' => 'سیم‌کارتی']),
                $s('warranty', 'گارانتی', ['yes' => 'دارد', 'no' => 'ندارد']),
                $cond(),
            ],
            'laptop' => [
                $t('cpu', 'پردازنده', 'مثلاً Core i7 نسل ۱۱'),
                $s('ram', 'حافظه رم', $ram),
                $s('storage', 'حافظه داخلی', $storage),
                $t('gpu', 'کارت گرافیک', 'مثلاً GTX 1650'),
                $t('screen_size', 'اندازه صفحه', 'مثلاً ۱۵.۶ اینچ'),
                $cond(),
            ],
            'computer' => [
                $s('computer_type', 'نوع', ['case' => 'کیس کامل', 'part' => 'قطعه جداگانه', 'monitor' => 'مانیتور', 'peripheral' => 'لوازم جانبی', 'other' => 'سایر']),
                $t('part', 'نام قطعه / مدل', 'مثلاً RTX 3060'),
                $cond(),
            ],
            'game-consoles' => [
                $s('console_type', 'نوع کنسول', ['ps5' => 'پلی‌استیشن ۵', 'ps4' => 'پلی‌استیشن ۴', 'xbox' => 'ایکس‌باکس', 'switch' => 'نینتندو سوییچ', 'other' => 'سایر']),
                $s('storage', 'ظرفیت حافظه', ['500' => '۵۰۰ گیگابایت', '825' => '۸۲۵ گیگابایت', '1024' => '۱ ترابایت', '2048' => '۲ ترابایت']),
                $n('controllers', 'تعداد دسته', 'مثلاً ۲'),
                $s('hacked', 'وضعیت', ['original' => 'اورجینال', 'hacked' => 'هک‌شده']),
                $cond(),
            ],
            'simcards' => [
                $s('operator', 'اپراتور', ['mci' => 'همراه اول', 'irancell' => 'ایرانسل', 'rightel' => 'رایتل', 'other' => 'سایر']),
                $s('sim_type', 'نوع سیم‌کارت', ['prepaid' => 'اعتباری', 'postpaid' => 'دائمی']),
                $s('number_type', 'نوع شماره', ['round' => 'رند', 'normal' => 'معمولی']),
                $cond(),
            ],
            'mobile-accessories' => [
                $t('accessory_type', 'نوع لوازم جانبی', 'مثلاً قاب محافظ'),
                $t('brand', 'برند', 'مثلاً انکر'),
                $cond(),
            ],
            'audio-video' => [
                $s('av_type', 'نوع وسیله', ['headphone' => 'هدفون / هدست', 'speaker' => 'اسپیکر', 'soundbar' => 'ساندبار', 'tv' => 'تلویزیون', 'projector' => 'پروژکتور', 'receiver' => 'آمپلی‌فایر / تقویت‌کننده', 'microphone' => 'میکروفون', 'other' => 'سایر']),
                $t('brand', 'برند', 'مثلاً سونی'),
                $cond(),
            ],
            'camera' => [
                $s('camera_type', 'نوع دوربین', ['dslr' => 'DSLR', 'mirrorless' => 'میرورلس', 'compact' => 'کامپکت', 'action' => 'اکشن', 'cinema' => 'فیلم‌برداری حرفه‌ای', 'other' => 'سایر']),
                $t('brand', 'برند', 'مثلاً کانن'),
                $cond(),
            ],

            // ─────────────────────────────────────── خانه و آشپزخانه
            'furniture' => [
                $s('furniture_type', 'نوع', ['sofa' => 'مبل', 'table' => 'میز', 'chair' => 'صندلی', 'closet' => 'کمد', 'bed' => 'تخت', 'decor' => 'دکوری', 'shelf' => 'قفسه / شلف', 'tv_stand' => 'میز تلویزیون', 'other' => 'سایر']),
                $t('material', 'جنس', 'مثلاً چوب'),
                $cond(),
            ],
            'carpet' => [
                $s('carpet_type', 'نوع', ['carpet' => 'فرش', 'moquette' => 'موکت', 'tapestry' => 'تابلوفرش', 'kilim' => 'گلیم', 'other' => 'سایر']),
                $s('material', 'جنس', ['wool' => 'پشمی', 'silk' => 'ابریشم', 'nylon' => 'نایلون', 'polyester' => 'پلی‌استر', 'other' => 'سایر']),
                $t('size', 'ابعاد', 'مثلاً ۲۰۰×۳۰۰'),
                $cond(),
            ],
            'home-appliances' => [
                $s('appliance_type', 'نوع وسیله', ['fridge' => 'یخچال', 'washer' => 'ماشین لباسشویی', 'dishwasher' => 'ظرفشویی', 'cooler' => 'کولر', 'microwave' => 'مایکروویو', 'vacuum' => 'جاروبرقی', 'oven' => 'فر', 'hood' => 'هود', 'fryer' => 'سرخ‌کن', 'other' => 'سایر']),
                $t('brand', 'برند', 'مثلاً سامسونگ'),
                $cond(),
            ],
            'kitchenware' => [
                $t('kitchen_type', 'نوع وسیله', 'مثلاً قابلمه'),
                $t('material', 'جنس', 'مثلاً استیل'),
                $cond(),
            ],

            // ─────────────────────────────────────── وسایل شخصی
            'women-clothing' => [
                $s('size', 'سایز', $clothingSize),
                $t('color', 'رنگ', 'مثلاً مشکی'),
                $t('material', 'جنس', 'مثلاً نخی'),
                $cond(),
            ],
            'men-clothing' => [
                $s('size', 'سایز', $clothingSize),
                $t('color', 'رنگ', 'مثلاً سرمه‌ای'),
                $t('material', 'جنس', 'مثلاً کتان'),
                $cond(),
            ],
            'watches' => [
                $s('watch_type', 'نوع ساعت', ['classic' => 'مچی', 'smart' => 'هوشمند', 'sport' => 'ورزشی', 'digital' => 'دیجیتال']),
                $t('brand', 'برند', 'مثلاً سیکو'),
                $t('band', 'جنس بند', 'مثلاً چرم'),
                $cond(),
            ],
            'jewellery' => [
                $s('jewel_type', 'نوع زیورآلات', ['ring' => 'انگشتر', 'necklace' => 'گردنبند', 'bracelet' => 'دستبند', 'earring' => 'گوشواره', 'set' => 'ست', 'other' => 'سایر']),
                $s('material', 'جنس', ['gold' => 'طلا', 'silver' => 'نقره', 'steel' => 'استیل', 'other' => 'سایر']),
                $t('weight', 'وزن', 'مثلاً ۵ گرم'),
                $cond(),
            ],
            'shoes' => [
                $t('size', 'سایز', 'مثلاً ۴۲'),
                $t('color', 'رنگ', 'مثلاً سفید'),
                $t('material', 'جنس', 'مثلاً چرم'),
                $cond(),
            ],
            'baby-kids' => [
                $t('baby_type', 'نوع وسیله', 'مثلاً کالسکه'),
                $t('age_range', 'رده سنی', 'مثلاً ۰ تا ۱ سال'),
                $cond(),
            ],
            'beauty' => [
                $t('beauty_type', 'نوع محصول', 'مثلاً عطر'),
                $t('brand', 'برند', 'مثلاً دیور'),
                $cond(),
            ],
            'accessories' => [
                $s('acc_type', 'نوع اکسسوری', ['bag' => 'کیف', 'glasses' => 'عینک', 'belt' => 'کمربند', 'hat' => 'کلاه', 'wallet' => 'کیف پول', 'scarf' => 'شال و روسری', 'other' => 'سایر']),
                $t('color', 'رنگ', 'مثلاً قهوه‌ای'),
                $cond(),
            ],

            // ─────────────────────────────────────── سرگرمی و فراغت
            'toys' => [
                $t('toy_type', 'نوع اسباب‌بازی', 'مثلاً لگو'),
                $t('age_range', 'رده سنی', 'مثلاً ۳ تا ۶ سال'),
                $cond(),
            ],
            'books' => [
                $s('book_type', 'نوع', ['book' => 'کتاب', 'magazine' => 'مجله', 'comic' => 'کمیک', 'audiobook' => 'کتاب صوتی', 'ebook' => 'کتاب الکترونیکی']),
                $t('subject', 'موضوع / نویسنده', 'مثلاً رمان کلاسیک'),
                $cond(),
            ],
            'sports' => [
                $t('sport_type', 'نوع لوازم ورزشی', 'مثلاً دمبل'),
                $t('brand', 'برند', 'مثلاً آدیداس'),
                $cond(),
            ],
            'bicycles' => [
                $s('bike_type', 'نوع دوچرخه', ['mountain' => 'کوهستان', 'city' => 'شهری', 'road' => 'جاده', 'electric' => 'برقی', 'kids' => 'کودکانه']),
                $t('size', 'سایز', 'مثلاً ۲۶ اینچ'),
                $t('brand', 'برند', 'مثلاً جاینت'),
                $cond(),
            ],
            'musical-instruments' => [
                $s('instrument_type', 'نوع ساز', ['guitar' => 'گیتار', 'piano' => 'پیانو', 'keyboard' => 'کیبورد', 'violin' => 'ویولن', 'drum' => 'درام', 'tar' => 'تار', 'setar' => 'سه‌تار', 'santoor' => 'سنتور', 'ney' => 'نی', 'other' => 'سایر']),
                $t('brand', 'برند', 'مثلاً یاماها'),
                $cond(),
            ],
            'pets' => [
                $s('pet_type', 'نوع حیوان', ['dog' => 'سگ', 'cat' => 'گربه', 'bird' => 'پرنده', 'fish' => 'ماهی', 'reptile' => 'خزنده', 'rodent' => 'جوندگان']),
                $t('breed', 'نژاد', 'مثلاً پرشین'),
                $t('age', 'سن', 'مثلاً ۲ سال'),
                $cond(),
            ],
            'plants' => [
                $t('plant_type', 'نوع گیاه', 'مثلاً کاکتوس'),
                $t('pot_size', 'سایز گلدان', 'مثلاً متوسط'),
                $cond(),
            ],
            'art-collectibles' => [
                $s('art_type', 'نوع اثر', ['painting' => 'تابلو نقاشی', 'calligraphy' => 'خوشنویسی', 'antique' => 'عتیقه', 'collectible' => 'کلکسیونی', 'other' => 'سایر']),
                $t('artist', 'هنرمند / سازنده', 'مثلاً استاد فرشچیان'),
                $cond(),
            ],

            // ─────────────────────────────────────── مصالح، ابزار و تجهیزات
            'building-materials' => [
                $t('material_type', 'نوع مصالح', 'مثلاً سرامیک'),
                $t('quantity', 'مقدار / متراژ', 'مثلاً ۵۰ متر مربع'),
                $cond(),
            ],
            'tools' => [
                $t('tool_type', 'نوع ابزار', 'مثلاً دریل'),
                $t('brand', 'برند', 'مثلاً بوش'),
                $cond(),
            ],
            'industrial-equipment' => [
                $t('equip_type', 'نوع تجهیزات', 'مثلاً دستگاه جوش'),
                $t('brand', 'برند', 'مثلاً هیوندای'),
                $cond(),
            ],

            // ─────────────────────────────────────── استخدام و خدمات
            'jobs' => [
                $t('job_title', 'عنوان شغلی', 'مثلاً برنامه‌نویس بک‌اند'),
                $s('job_type', 'نوع همکاری', ['full' => 'تمام‌وقت', 'part' => 'پاره‌وقت', 'project' => 'پروژه‌ای', 'intern' => 'کارآموزی']),
                $t('experience', 'سابقه موردنیاز', 'مثلاً ۳ سال'),
                $t('salary', 'حقوق / دستمزد', 'مثلاً ۲۰ میلیون تومان'),
            ],
            'services' => [
                $t('service_type', 'نوع خدمت', 'مثلاً تعمیرات کولر'),
                $t('coverage', 'محدوده خدمات', 'مثلاً تهران و حومه'),
                $t('price_note', 'توضیح قیمت', 'مثلاً توافقی'),
            ],
        ];
    }
}

if (!function_exists('category_detail_fields')) {
    /** @return list<array<string,mixed>> فیلدهای جزئیات یک زیردسته بر اساس اسلاگ. */
    function category_detail_fields(string $subcategorySlug): array {
        $schema = category_detail_schema();
        return $schema[$subcategorySlug] ?? [];
    }
}

if (!function_exists('swaapin_category_slug_by_id')) {
    function swaapin_category_slug_by_id(int $id): string {
        if ($id <= 0) {
            return '';
        }
        $row = DB::fetch('SELECT slug FROM categories WHERE id = ? LIMIT 1', [$id]);
        return $row ? (string)$row['slug'] : '';
    }
}

if (!function_exists('swaapin_category_is_goods')) {
    /**
     * آیا دستهٔ داده‌شده «کالا» است؟ (فیلتر وضعیت کالا: نو/کارکرده)
     * دسته‌های خدمات و استخدام (و زیردرختشان) کالا نیستند و فیلتر نو/کارکرده نمی‌گیرند.
     *
     * @param array<string,mixed> $category ردیف دسته (حداقل slug و parent_id)
     */
    function swaapin_category_is_goods(array $category): bool {
        $blocked = ['services', 'jobs'];
        if (in_array((string) ($category['slug'] ?? ''), $blocked, true)) {
            return false;
        }
        $parentId = (int) ($category['parent_id'] ?? 0);
        $safety   = 10;
        while ($parentId > 0 && $safety-- > 0) {
            $row = DB::fetch('SELECT id, parent_id, slug FROM categories WHERE id = ? LIMIT 1', [$parentId]);
            if (!$row) {
                break;
            }
            if (in_array((string) $row['slug'], $blocked, true)) {
                return false;
            }
            $parentId = (int) ($row['parent_id'] ?? 0);
        }
        return true;
    }
}

if (!function_exists('category_detail_attrs_from_input')) {
    /**
     * استخراج و اعتبارسنجی فیلدهای جزئیات از ورودی فرم.
     *
     * @return array{attrs: array<string,string>, condition: ?string}
     */
    function category_detail_attrs_from_input(string $subcategorySlug, array $input): array {
        $out = ['attrs' => [], 'condition' => null];
        foreach (category_detail_fields($subcategorySlug) as $field) {
            $key  = (string)($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $raw = $input['cf_' . $key] ?? null;
            if ($raw === null) {
                continue;
            }
            $val = trim((string)$raw);
            if ($val === '') {
                continue;
            }

            if (($field['column'] ?? '') === 'condition') {
                if (isset($field['options'][$val])) {
                    $out['condition'] = $val;
                }
                continue;
            }

            if (($field['type'] ?? 'text') === 'select') {
                $options = $field['options'] ?? [];
                if (isset($options[$val])) {
                    $out['attrs'][$key] = (string)$options[$val];
                } else {
                    // فیلدهای انتخابی «قابل جست‌وجو و نوشتن» هستند؛ اگر کاربر مورد
                    // دلخواهش را در لیست پیدا نکرد و خودش نوشت، همان مقدار ذخیره می‌شود.
                    $out['attrs'][$key] = clean($val);
                }
                continue;
            }

            if (($field['type'] ?? 'text') === 'number') {
                $num = preg_replace('/[^\d.]/', '', $val);
                if ($num === '' || $num === '.') {
                    continue;
                }
                $out['attrs'][$key] = (string)$num;
                continue;
            }

            $out['attrs'][$key] = clean($val);
        }
        return $out;
    }
}

if (!function_exists('listing_spec_groups')) {
    /**
     * مشخصات کالا در دو گروه: ردیف‌های اصلی و «سایر ویژگی‌ها».
     *
     * @return array{primary: list<array{label:string,value:string}>, other: list<array{label:string,value:string}>}
     */
    function listing_spec_groups(array $listing): array {
        $attrs = function_exists('listing_attrs_decode')
            ? listing_attrs_decode($listing['listing_attrs'] ?? null)
            : [];

        // برچسب فارسی کلیدهای فیلدهای نوع فروشگاه (املاک/خودرو)
        $labelMap = [];
        if (function_exists('listing_type_field_defs')) {
            foreach (['real_estate', 'car_dealer'] as $pt) {
                foreach (listing_type_field_defs($pt) as $k => $def) {
                    $labelMap[$k] = (string)($def['label'] ?? $k);
                }
            }
        }

        $primary  = [];
        $other    = [];
        $usedKeys = [];

        // ۱) برند و مدل (انتخاب‌شده از فهرست کاتالوگ)
        $brand = trim((string)($attrs['brand'] ?? ''));
        $model = trim((string)($attrs['model'] ?? ''));
        if ($brand !== '' || $model !== '') {
            $primary[] = ['label' => 'برند و مدل', 'value' => trim($brand . ' ' . $model)];
            $usedKeys[] = 'brand';
            $usedKeys[] = 'model';
        }
        $trim = trim((string)($attrs['trim'] ?? ''));
        if ($trim !== '') {
            $primary[] = ['label' => 'تیپ', 'value' => $trim];
            $usedKeys[] = 'trim';
        }

        // ۲) فیلدهای جزئیات اختصاصی زیردسته
        $subId   = (int)($listing['subcategory_id'] ?? 0);
        $subSlug = ($subId > 0 && function_exists('swaapin_category_slug_by_id'))
            ? swaapin_category_slug_by_id($subId)
            : '';
        if ($subSlug !== '' && function_exists('category_detail_fields')) {
            foreach (category_detail_fields($subSlug) as $field) {
                $key = (string)($field['key'] ?? '');
                if ($key === '' || in_array($key, $usedKeys, true) || ($field['column'] ?? '') === 'condition') {
                    continue;
                }
                $val = trim((string)($attrs[$key] ?? ''));
                if ($val !== '') {
                    $primary[] = ['label' => (string)($field['label'] ?? $key), 'value' => $val];
                    $usedKeys[] = $key;
                }
            }
        }

        // ۳) وضعیت کالا
        $cond = condition_label((string)($listing['condition'] ?? ''));
        if ($cond !== '') {
            $primary[] = ['label' => 'وضعیت', 'value' => $cond];
        }

        // ۴) قیمت (فروش یا ارزش تقریبی)
        $hasPriceRow = false;
        if (($listing['listing_mode'] ?? 'swap') === 'sell' && !empty($listing['sell_price'])) {
            $primary[] = ['label' => 'قیمت', 'value' => fmt_credit((float)$listing['sell_price'])];
            $hasPriceRow = true;
        } elseif (!empty($listing['estimated_value']) && (float)$listing['estimated_value'] > 0) {
            $primary[] = ['label' => 'قیمت', 'value' => fmt_credit((float)$listing['estimated_value'])];
            $hasPriceRow = true;
        }

        // ۵) آمار و زمان
        if (!empty($listing['views'])) {
            $primary[] = ['label' => 'بازدید', 'value' => fmt_num((int)$listing['views'])];
        }
        if (!empty($listing['created_at'])) {
            $primary[] = ['label' => 'ثبت شده در', 'value' => timeago($listing['created_at'])];
        }

        // ۶) سایر ویژگی‌های ذخیره‌شده (فیلدهای نوع فروشگاه و…)
        foreach ($attrs as $key => $val) {
            $key = (string)$key;
            if ($key === 'condition' || $key === 'sell_price' || $key === 'estimated_value' || in_array($key, $usedKeys, true)) {
                continue;
            }
            $val = trim((string)$val);
            if ($val === '') {
                continue;
            }
            // قاعدهٔ کلی: اگر ردیف «قیمت» بالا رندر شده، کلیدهای قیمتیِ تکراری (مثل
            // «قیمت کل ملک») که همان مبلغ را به‌صورت «… تومان» تکرار می‌کنند نمایش داده نمی‌شوند.
            if ($hasPriceRow && mb_stripos($key, 'قیمت') !== false && mb_stripos($val, 'تومان') !== false) {
                $usedKeys[] = $key;
                continue;
            }
            $other[] = ['label' => $labelMap[$key] ?? $key, 'value' => $val];
            $usedKeys[] = $key;
        }

        return ['primary' => $primary, 'other' => $other];
    }
}

if (!function_exists('listing_spec_rows')) {
    /**
     * ردیف‌های «مشخصات کالا» برای صفحه آگهی: برند/مدل، جزئیات اختصاصی زیردسته و وضعیت.
     *
     * @return list<array{label:string,value:string}>
     */
    function listing_spec_rows(array $listing): array {
        $groups = listing_spec_groups($listing);
        return array_merge($groups['primary'], $groups['other']);
    }
}

if (!function_exists('render_listing_specs')) {
    /** جدول «مشخصات کالا» برای صفحه آگهی. */
    function render_listing_specs(array $listing): string {
        $groups = listing_spec_groups($listing);
        if (empty($groups['primary']) && empty($groups['other'])) {
            return '';
        }

        $row = static fn(array $r): string => '<div class="lv-specs__row">'
            . '<span class="lv-specs__label">' . h((string)$r['label']) . '</span>'
            . '<span class="lv-specs__value">' . h((string)$r['value']) . '</span>'
            . '</div>';

        $html = '<div class="lv-specs">';
        foreach ($groups['primary'] as $r) {
            $html .= $row($r);
        }
        if (!empty($groups['other'])) {
            // ردیف‌های «سایر ویژگی‌ها» پیش از دکمه رندر می‌شوند تا دکمه در پایین کارت بماند.
            $html .= '<div class="lv-specs__more">';
            foreach ($groups['other'] as $r) {
                $html .= $row($r);
            }
            $html .= '</div>';
            $html .= '<button type="button" class="lv-specs__toggle" aria-expanded="true">'
                . '<span class="lv-specs__label">سایر ویژگی‌ها و امکانات</span>'
                . '<i class="bi bi-chevron-down lv-specs__chevron" aria-hidden="true"></i>'
                . '</button>';
        }
        $html .= '</div>';
        return $html;
    }
}
