<?php
/**
 * سواپین — پروفایل دسته‌ی «vehicle» برای AI Supervisor (مرحله ۵).
 *
 * این پروفایل فقط «ساختار قواعد بررسی» را تعریف می‌کند؛ هیچ قیمت/ضریبی تولید نمی‌کند.
 * (منطابق با این‌که Adjustment خودرو هنوز ضریب مستند ندارد.)
 *
 * قرارداد پروفایل Supervisor:
 *   category, version, key_features, known_brands, conflict_rules,
 *   installment_keywords, checks
 */

declare(strict_types=1);

return [
    'category' => 'vehicle',
    'version'  => 'sup-vehicle-1',

    'key_features' => ['brand', 'model', 'year', 'mileage_km', 'trim'],

    // برندهای شناخته‌شده‌ی خودرو (فارسی/انگلیسی، lowercase). خالی‌بودن ⇒ بدون بررسی برند.
    'known_brands' => [
        'peugeot', 'pride', 'samand', 'tiba', 'dena', 'saina', 'quik', 'quick', 'tara',
        'arisan', 'zamyad', 'haima', 'kia', 'hyundai', 'toyota', 'honda', 'nissan',
        'mazda', 'mitsubishi', 'suzuki', 'isuzu', 'bmw', 'benz', 'mercedes', 'audi',
        'volkswagen', 'vw', 'chevrolet', 'ford', 'renault', 'dacia', 'mvm', 'chery',
        'changan', 'lifan', 'brilliance', 'jac', 'geely', 'proton', 'volvo', 'ds',
        'citroen', 'opel', 'lada', 'jaguar', 'porsche', 'lexus', 'tesla', 'byd',
        'پژو', 'پراید', 'سمند', 'تیبا', 'دنا', 'ساینا', 'کوییک', 'تارا', 'آریسان',
        'زامیاد', 'کیا', 'هیوندای', 'تویوتا', 'هوندا', 'نیسان', 'مزدا', 'میتسوبیشی',
        'سوزوکی', 'ایسوزو', 'بنز', 'بی ام و', 'بیامو', 'آئودی', 'فولکس', 'شورولت',
        'فورد', 'رنو', 'داسیا', 'ام وی ام', 'چری', 'چانگان', 'لیفان', 'برلیانس',
        'جک', 'جیلی', 'ولوو', 'سیتروئن', 'لادا', 'جگوار', 'پورشه', 'لکسوس', 'تسلا',
    ],

    'conflict_rules' => [
        [
            'id'       => 'year_title_conflict',
            'feature'  => 'year',
            'regex'    => '/(?:سال ساخت|مدل)\s*:?\s*([0-9۰-۹]{2,4})/u',
            'unit'     => 1,
            'severity' => 'high',
            'label'    => 'سال ساخت',
        ],
        [
            'id'       => 'mileage_title_conflict',
            'feature'  => 'mileage_km',
            'regex'    => '/(?:کارکرد|کیلومتر)\s*:?\s*([0-9۰-۹]{1,7})/u',
            'unit'     => 1,
            'severity' => 'warning',
            'label'    => 'کارکرد (کیلومتر)',
        ],
    ],

    'installment_keywords' => [
        'اقساط', 'اقساطی', 'قسط', 'قسطی', 'لیزینگ', 'پرداخت ماهانه', 'سفته', 'پیش پرداخت',
    ],

    'checks' => [
        'year_mileage_consistency',
        'trim_model_consistency',
    ],
];
