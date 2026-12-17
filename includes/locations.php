<?php
/**
 * سیستم مکان‌های ساختاریافته سواپین — طبق سند معماری سئو (بخش ۳ و ۶).
 *
 * پنج سطح: country > province > region > city > neighborhood
 * قواعد: اسلاگ انگلیسی کوچک، یکتا در کل سایت، جداکننده «-»، هر مکان دارای Parent.
 * آدرس کانونیکال: /{location}[/{category}]  (بدون پیشوند /s/ طبق تصمیم پروژه)
 */

function swaapin_location_levels(): array {
    return ['country', 'province', 'region', 'city', 'neighborhood'];
}

function swaapin_locations_table_exists(): bool {
    return db_has_table('locations');
}

function swaapin_ensure_locations_table(): void {
    if (swaapin_locations_table_exists()) {
        return;
    }
    try {
        DB::query(
            "CREATE TABLE IF NOT EXISTS `locations` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `parent_id` INT UNSIGNED NULL,
                `level` ENUM('country','province','region','city','neighborhood') NOT NULL,
                `name` VARCHAR(120) NOT NULL,
                `slug` VARCHAR(120) NOT NULL,
                `sort_order` INT NOT NULL DEFAULT 0,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_locations_slug` (`slug`),
                KEY `idx_locations_parent` (`parent_id`),
                KEY `idx_locations_level` (`level`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        swapin_debug_log('locations_create_fail', ['msg' => $e->getMessage()]);
    }
}

/** تبدیل نام فارسی مکان به اسلاگ لاتین (پایه، بدون واکه‌گذاری دقیق). */
function swaapin_transliterate(string $text): string {
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $map = [
        'آ' => 'a', 'أ' => 'a', 'إ' => 'a', 'ا' => 'a', 'ء' => '',
        'ب' => 'b', 'پ' => 'p', 'ت' => 't', 'ث' => 's', 'ج' => 'j', 'چ' => 'ch', 'ح' => 'h', 'خ' => 'kh',
        'د' => 'd', 'ذ' => 'z', 'ر' => 'r', 'ز' => 'z', 'ژ' => 'zh', 'س' => 's', 'ش' => 'sh', 'ص' => 's', 'ض' => 'z',
        'ط' => 't', 'ظ' => 'z', 'ع' => 'a', 'غ' => 'gh', 'ف' => 'f', 'ق' => 'gh', 'ک' => 'k', 'ك' => 'k', 'گ' => 'g',
        'ل' => 'l', 'م' => 'm', 'ن' => 'n', 'و' => 'v', 'ه' => 'h',
        'ی' => 'y', 'ي' => 'y', 'ى' => 'a', 'ئ' => 'y', 'ة' => 'h', 'ۀ' => 'h', 'ؤ' => 'o',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        "\xE2\x80\x8C" => '-',
    ];
    $text = str_replace(array_keys($map), array_values($map), $text);
    $text = preg_replace('/[^a-zA-Z0-9]+/', '-', $text) ?? '';
    return trim(strtolower($text), '-');
}

/**
 * اسلاگ لاتین یک مکان. برای شهرها/استان‌ها/محله‌های مهم از نقشه دستی استفاده می‌شود
 * و سایر موارد با تبدیل نویسه‌ای ساخته می‌شوند.
 */
function swaapin_location_slug(string $name, string $level): string {
    static $maps = null;
    if ($maps === null) {
        $maps = [
            'country' => [
                'ایران' => 'iran',
            ],
            'province' => [
                'آذربایجان شرقی' => 'east-azerbaijan-province',
                'آذربایجان غربی' => 'west-azerbaijan-province',
                'اردبیل' => 'ardabil-province',
                'اصفهان' => 'isfahan-province',
                'البرز' => 'alborz-province',
                'ایلام' => 'ilam-province',
                'بوشهر' => 'bushehr-province',
                'تهران' => 'tehran-province',
                'چهارمحال و بختیاری' => 'chaharmahal-bakhtiari-province',
                'خراسان جنوبی' => 'south-khorasan-province',
                'خراسان رضوی' => 'khorasan-razavi-province',
                'خراسان شمالی' => 'north-khorasan-province',
                'خوزستان' => 'khuzestan-province',
                'زنجان' => 'zanjan-province',
                'سمنان' => 'semnan-province',
                'سیستان و بلوچستان' => 'sistan-baluchestan-province',
                'فارس' => 'fars-province',
                'قزوین' => 'qazvin-province',
                'قم' => 'qom-province',
                'کردستان' => 'kurdistan-province',
                'کرمان' => 'kerman-province',
                'کرمانشاه' => 'kermanshah-province',
                'کهگیلویه و بویراحمد' => 'kohgiluyeh-boyerahmad-province',
                'گلستان' => 'golestan-province',
                'گیلان' => 'gilan-province',
                'لرستان' => 'lorestan-province',
                'مازندران' => 'mazandaran-province',
                'مرکزی' => 'markazi-province',
                'هرمزگان' => 'hormozgan-province',
                'همدان' => 'hamedan-province',
                'یزد' => 'yazd-province',
            ],
            'region' => [
                'شمال' => 'shomal',
            ],
            'city' => [
                'تهران' => 'tehran', 'کرج' => 'karaj', 'رشت' => 'rasht', 'مشهد' => 'mashhad',
                'اصفهان' => 'isfahan', 'شیراز' => 'shiraz', 'تبریز' => 'tabriz', 'اهواز' => 'ahvaz',
                'قم' => 'qom', 'کرمانشاه' => 'kermanshah', 'ارومیه' => 'urmia', 'زاهدان' => 'zahedan',
                'کرمان' => 'kerman', 'یزد' => 'yazd', 'اردبیل' => 'ardabil', 'اراک' => 'arak',
                'همدان' => 'hamedan', 'زنجان' => 'zanjan', 'ساری' => 'sari', 'بابل' => 'babol',
                'آمل' => 'amol', 'گرگان' => 'gorgan', 'قزوین' => 'qazvin', 'سنندج' => 'sanandaj',
                'خرم‌آباد' => 'khorramabad', 'بوشهر' => 'bushehr', 'بیرجند' => 'birjand', 'بجنورد' => 'bojnurd',
                'شهرکرد' => 'shahrekord', 'یاسوج' => 'yasuj', 'ایلام' => 'ilam', 'سمنان' => 'semnan',
                'بندرعباس' => 'bandar-abbas', 'بندر انزلی' => 'bandar-anzali', 'لاهیجان' => 'lahijan',
                'چالوس' => 'chalus', 'نوشهر' => 'nowshahr', 'تنکابن' => 'tonekabon', 'رامسر' => 'ramsar',
                'نیشابور' => 'neyshabur', 'سبزوار' => 'sabzevar', 'کاشان' => 'kashan', 'ورامین' => 'varamin',
                'شهریار' => 'shahriar', 'پاکدشت' => 'pakdasht', 'قرچک' => 'qarchak', 'ملارد' => 'malard',
                'بروجرد' => 'borujerd', 'دزفول' => 'dezful', 'آبادان' => 'abadan', 'خرمشهر' => 'khorramshahr',
                'اندیمشک' => 'andimeshk', 'مراغه' => 'maragheh', 'مرند' => 'marand', 'خوی' => 'khoy',
                'میاندوآب' => 'miandoab', 'مهاباد' => 'mahabad', 'بوکان' => 'bukan', 'ابهر' => 'abhar',
                'ملایر' => 'malayer', 'ساوه' => 'saveh', 'شاهرود' => 'shahroud', 'دامغان' => 'damghan',
                'گرمسار' => 'garmsar', 'جهرم' => 'jahrom', 'فسا' => 'fasa', 'کازرون' => 'kazeroon',
                'مرودشت' => 'marvdasht', 'لار' => 'lar', 'بافت' => 'baft', 'رفسنجان' => 'rafsanjan',
                'سیرجان' => 'sirjan', 'زرند' => 'zarand', 'بم' => 'bam', 'جیرفت' => 'jiroft',
                'قشم' => 'qeshm', 'کیش' => 'kish', 'میناب' => 'minab', 'برازجان' => 'borazjan',
                'گنبدکاووس' => 'gonbad-e-kavous', 'بندرترکمن' => 'bandar-torkaman',
                'علی‌آباد کتول' => 'aliabad-e-katoul', 'اسلام‌شهر' => 'eslamshahr',
                'نسیم‌شهر' => 'nasimshahr', 'قائم‌شهر' => 'qaemshahr', 'نجف‌آباد' => 'najafabad',
                'خمینی‌شهر' => 'khomeyni-shahr', 'شهرضا' => 'shahreza', 'رباط‌کریم' => 'robat-karim',
                'فردیس' => 'fardis', 'بهارستان' => 'baharestan', 'نظرآباد' => 'nazarabad',
                'پردیس' => 'pardis', 'شمشک' => 'shemeshak', 'بومهن' => 'boumehen', 'ری' => 'rey',
                'لواسان' => 'lavasan', 'دماوند' => 'damavand', 'بابلسر' => 'babolsar', 'لنگرود' => 'langarud',
                'فومن' => 'fuman', 'رضوانشهر' => 'rezvanshahr', 'صومعه‌سرا' => 'someh-sara', 'کنارک' => 'konarak',
                // ── اسلاگ‌های تصحیح‌شده (بر اساس فهرست مصوب کاربر) ──────────────
                'آباده' => 'abadeh', 'آبعلی' => 'abali', 'آذرشهر' => 'azarshahr',
                'آران و بیدگل' => 'aran-o-bidgol', 'آزادشهر' => 'azadshahr', 'آشتیان' => 'ashtian',
                'آق‌قلا' => 'agh-qala', 'اردکان' => 'ardakan', 'ارسنجان' => 'arsanjan',
                'اسدآباد' => 'asadabad', 'اسدیه' => 'asadiyeh', 'اسفراین' => 'esfarayen',
                'اسلام‌آباد شرقی' => 'eslamabad-sharghi', 'اسلام‌آباد غرب' => 'eslamabad-gharb',
                'اسپکه' => 'espakeh', 'اسکو' => 'osku', 'اشنویه' => 'oshnavieh',
                'اشکذر' => 'ashkezar', 'الشتر' => 'alashtar', 'الوند' => 'alvand',
                'الیگودرز' => 'aligudarz', 'اهر' => 'ahar', 'ایج' => 'ij',
                'ایرانشهر' => 'iranshahr', 'ایوان' => 'eyvan', 'ایوانکی' => 'eyvanki',
                'باروق' => 'baruq', 'بانه' => 'baneh', 'بروجن' => 'borujen',
                'بستان‌آباد' => 'bostanabad', 'بستک' => 'bastak', 'بسطام' => 'bastam',
                'بشرویه' => 'bashruyeh', 'بلداجی' => 'boldaji', 'بمپور' => 'bampur',
                'بناب' => 'bonab', 'بندرلنگه' => 'bandar-lengeh', 'بندرماهشهر' => 'bandar-mahshahr',
                'بندرگز' => 'bandar-gaz', 'بهار' => 'bahar', 'بهبهان' => 'behbahan',
                'بوئین‌زهرا' => 'buin-zahra', 'بوانات' => 'bavanat', 'بیجار' => 'bijar',
                'بیستون' => 'bisotun', 'بیله‌سوار' => 'bileh-savar', 'تالش' => 'talesh',
                'تاکستان' => 'takestan', 'تربت‌جام' => 'torbat-jam', 'تربت‌حیدریه' => 'torbat-heydariyeh',
                'تفت' => 'taft', 'تفرش' => 'tafresh', 'تنگستان' => 'tangestan',
                'تودشک' => 'tudeshk', 'تویسرکان' => 'tuyserkan', 'جاجرم' => 'jajarm',
                'جبالبارز' => 'jebal-barez', 'جعفرآباد' => 'jafarabad', 'جلفا' => 'jolfa',
                'جوانرود' => 'javanrud', 'جویبار' => 'joybar', 'حاجی‌آباد' => 'hajiabad',
                'حسن‌آباد' => 'hasanabad', 'حمیدیه' => 'hamidiyeh', 'خدابنده' => 'khodabandeh',
                'خرم‌دره' => 'khorramdarreh', 'خسروشهر' => 'khosrowshahr', 'خمام' => 'khomam',
                'خمیر' => 'khamir', 'خمین' => 'khomeyn', 'خواف' => 'khaf',
                'خوانسار' => 'khansar', 'خورموج' => 'khormuj', 'خوسف' => 'khusf',
                'درق' => 'daragh', 'درمیان' => 'darmian', 'دره‌شهر' => 'darreh-shahr',
                'درگز' => 'dargaz', 'دشتی' => 'dashti', 'دلیجان' => 'delijan',
                'دهاقان' => 'dehaghan', 'دهدشت' => 'dehdasht', 'دهلران' => 'dehloran',
                'دهگلان' => 'dehgolan', 'دیر' => 'deyr', 'دیواندره' => 'divandareh',
                'رازمیان' => 'razmian', 'رامشیر' => 'ramshir', 'رامیان' => 'ramian',
                'راین' => 'rayen', 'رزن' => 'razan', 'رشتخوار' => 'roshtkhar',
                'رضی' => 'razi', 'رودان' => 'rudan', 'رودبار' => 'rudbar',
                'رودسر' => 'rudsar', 'رودهن' => 'rudehen', 'زابل' => 'zabol',
                'زرآباد' => 'zarabad', 'زرنق' => 'zarnaq', 'زرین‌آباد' => 'zarrinabad',
                'زیرکوه' => 'zirkuh', 'ساوجبلاغ' => 'savojbolagh', 'سبزکوه' => 'sabzkouh',
                'سرعین' => 'sareyn', 'سروستان' => 'sarvestan', 'سرپل‌ذهاب' => 'sarpol-zahab',
                'سقز' => 'saqqez', 'سنقر' => 'sonqor', 'سنگر' => 'sangar',
                'سهند' => 'sahand', 'سوسنگرد' => 'susangerd', 'سپیدان' => 'sepidan',
                'سیریک' => 'sirik', 'سیسنگان' => 'sisangan', 'شازند' => 'shazand',
                'شاهین‌شهر' => 'shahin-shahr', 'شبانکاره' => 'shabankareh', 'شبستر' => 'shabestar',
                'شرف‌خانه' => 'sharafkhaneh', 'ششده' => 'sheshdeh', 'شفت' => 'shaft',
                'شهربابک' => 'shahr-e-babak', 'شهرری' => 'shahr-e-rey', 'شوش' => 'shush',
                'شوشتر' => 'shushtar', 'شوط' => 'showt', 'شیروان' => 'shirvan',
                'شیرگاه' => 'shirgah', 'صاحب‌آباد' => 'sahebabad', 'صحنه' => 'sahneh',
                'صغاد' => 'soghad', 'صوفیان' => 'sofian', 'طالقان' => 'taleghan',
                'طبس' => 'tabas', 'طبس‌مسینا' => 'tabas-masina', 'طرقبه' => 'torghabeh',
                'عجب‌شیر' => 'ajab-shir', 'عسلویه' => 'assaluyeh', 'فامنین' => 'famenin',
                'فراشبند' => 'farashband', 'فراهان' => 'farahan', 'فردوس' => 'ferdows',
                'فریمان' => 'fariman', 'فلاورجان' => 'falavarjan', 'فهرج' => 'fahraj',
                'فیروزآباد' => 'firuzabad', 'قائن' => 'qaen', 'قائنات' => 'qaenat',
                'قروه' => 'qorveh', 'قصرشیرین' => 'qasr-e-shirin', 'قصرقند' => 'qasr-e-qand',
                'قلعه‌گنج' => 'qaleh-ganj', 'قمصر' => 'qamsar', 'قوچان' => 'quchan',
                'قیدار' => 'qeydar', 'قیر و کارزین' => 'qir-o-karzin', 'لامرد' => 'lamerd',
                'لنجان' => 'lenjan', 'لنده' => 'landeh', 'لیکک' => 'likak',
                'ماماسانی' => 'mamasani', 'مانه و سملقان' => 'maneh-va-samalqan', 'ماه‌نشان' => 'mahneshan',
                'ماکو' => 'maku', 'مبارکه' => 'mobarakeh', 'محلات' => 'mahallat',
                'محمدشهر' => 'mohammadshahr', 'محمدیار' => 'mohammadyar', 'محمدیه' => 'mohammadiyeh',
                'مریوان' => 'marivan', 'مسجدسلیمان' => 'masjed-soleyman', 'مشکین‌شهر' => 'meshginshahr',
                'ملکان' => 'malekan', 'مهدیشهر' => 'mehdishahr', 'مهر' => 'mehr',
                'مهران' => 'mehran', 'مهریز' => 'mehriz', 'مود' => 'mod',
                'میامی' => 'miami', 'میانه' => 'mianeh', 'میبد' => 'meybod',
                'میمه' => 'meymeh', 'مینودشت' => 'minudasht', 'نایین' => 'naein',
                'نطنز' => 'natanz', 'نقده' => 'naqadeh', 'نمین' => 'namin',
                'نهاوند' => 'nahavand', 'نهبندان' => 'nehbandan', 'نودان' => 'nudan',
                'نور' => 'nur', 'نورآباد' => 'nurabad', 'نوکنده' => 'nokandeh',
                'نکا' => 'neka', 'نیر' => 'nir', 'نیک‌شهر' => 'nikshahr',
                'هرات' => 'herat', 'هرسین' => 'harsin', 'هریس' => 'heris',
                'هشترود' => 'hashtrud', 'هشتگرد' => 'hashtgerd', 'هفتگل' => 'haftkel',
                'هویزه' => 'hoveyzeh', 'ورزقان' => 'varzeqan', 'پاوه' => 'paveh',
                'پل‌دختر' => 'pol-dokhtar', 'پیرانشهر' => 'piranshahr', 'چابکسر' => 'chaboksar',
                'چادگان' => 'chadegan', 'چالدران' => 'chaldoran', 'چرام' => 'cheram',
                'چناران' => 'chenaran', 'چهاردانگه' => 'chahardangeh', 'کاشمر' => 'kashmar',
                'کبودرآهنگ' => 'kabudarahang', 'کشاورز' => 'keshavarz', 'کلارآباد' => 'kalarabad',
                'کلاردشت' => 'kelardasht', 'کلاله' => 'kalaleh', 'کلاچای' => 'kelachay',
                'کلیبر' => 'kaleybar', 'کمال‌شهر' => 'kamalshahr', 'کمیجان' => 'komijan',
                'کنگان' => 'kangan', 'کنگاور' => 'kangavar', 'کهنوج' => 'kahnuj',
                'کهک' => 'kahak', 'کوار' => 'kavar', 'کوهبنان' => 'kuhbanan',
                'کوهدشت' => 'kuhdasht', 'کوهرنگ' => 'kuhrang', 'گتوند' => 'gotvand',
                'گرمه' => 'garmeh', 'گرمی' => 'germi', 'گلپایگان' => 'golpayegan',
                'گناباد' => 'gonabad', 'گناوه' => 'genaveh', 'گچساران' => 'gachsaran',
                'گیلانغرب' => 'gilan-e-gharb',
            ],
            'neighborhood' => [
                'ونک' => 'vanak', 'میدان ونک' => 'vanak-square', 'جردن' => 'jordan',
                'سعادت‌آباد' => 'saadatabad', 'پونک' => 'punak', 'نیاوران' => 'niavaran',
                'تجریش' => 'tajrish', 'شریعتی' => 'shariati', 'میرداماد' => 'mirdamad',
                'یوسف‌آباد' => 'yousefabad', 'امیرآباد' => 'amirabad', 'انقلاب' => 'enghelab',
                'ولیعصر' => 'valiasr', 'میدان آزادی' => 'azadi-square', 'آزادی' => 'azadi',
                'شهرک غرب' => 'shahrak-gharb', 'اکباتان' => 'ekbatan', 'تهرانپارس' => 'tehranpars',
                'نارمک' => 'narmak', 'پیروزی' => 'piroozi', 'رسالت' => 'resalat', 'افسریه' => 'afsarieh',
                'شهرری' => 'shahr-e-rey', 'چیتگر' => 'chitgar', 'صادقیه' => 'sadeghieh',
                'ستارخان' => 'sattarkhan', 'دولت' => 'dolat', 'فرمانیه' => 'farmanieh',
                'زعفرانیه' => 'zaferanieh', 'گوهردشت' => 'gohardasht', 'عظیمیه' => 'azimiyeh',
                'مهرویلا' => 'mehrvila', 'جهانشهر' => 'jahan-shahr', 'مهرشهر' => 'mehrshahr',
            ],
        ];
    }

    $name = trim($name);
    $levelMap = $maps[$level] ?? [];
    if (isset($levelMap[$name])) {
        return (string) $levelMap[$name];
    }

    $slug = swaapin_transliterate($name);
    if ($slug === '') {
        return '';
    }
    if ($level === 'province' && !str_ends_with($slug, '-province')) {
        $slug .= '-province';
    }
    return $slug;
}

/** مناطق تجمیعی چند استان (سطح region): slug => نام استان‌های زیرمجموعه. */
function swaapin_location_regions(): array {
    return [
        ['name' => 'شمال', 'slug' => 'shomal', 'provinces' => ['گیلان', 'مازندران', 'گلستان']],
    ];
}

function swaapin_location_region_provinces(string $slug): array {
    foreach (swaapin_location_regions() as $region) {
        if ($region['slug'] === $slug) {
            return $region['provinces'];
        }
    }
    return [];
}

/**
 * ساخت جدول locations و پرکردن اولیه (فقط بار اولی که جدول خالی است).
 * بازگشت: تعداد ردیف‌های جدول.
 */
function swaapin_ensure_location_tree(): int {
    static $cachedCount = null;
    if ($cachedCount !== null) {
        return $cachedCount;
    }

    swaapin_ensure_locations_table();
    if (!swaapin_locations_table_exists()) {
        $cachedCount = 0;
        return 0;
    }

    try {
        $cachedCount = (int) (DB::fetch('SELECT COUNT(*) AS c FROM locations')['c'] ?? 0);
    } catch (Throwable $e) {
        $cachedCount = 0;
        return 0;
    }
    if ($cachedCount > 0) {
        return $cachedCount;
    }

    // اسلاگ‌های دسته‌بندی و کلمات رزروشده هم باید یکتا بمانند تا مسیر مکان با آن‌ها تداخل نکند.
    // نکته: «iran» کلمه رزروشده است اما اسلاگ رسمی سطح کشور است و مستثنی می‌شود.
    $used = [];
    foreach (['list', 'v', 's', 'shop', 'blog', 'app', 'page', 'new', 'search', 'community', 'services'] as $reserved) {
        $used[$reserved] = true;
    }
    try {
        foreach (DB::fetchAll('SELECT slug FROM categories') as $row) {
            $used[strtolower((string) $row['slug'])] = true;
        }
    } catch (Throwable $e) {
    }

    $insert = function (string $level, string $name, ?int $parentId, int $sort, ?string $slugOverride = null) use (&$used): int {
        $base = $slugOverride !== null ? $slugOverride : swaapin_location_slug($name, $level);
        $base = trim(strtolower($base), '-');
        if ($base === '') {
            $base = 'loc';
        }
        $slug = $base;
        $i = 2;
        while (isset($used[$slug])) {
            $slug = $base . '-' . $i;
            $i++;
        }
        $used[$slug] = true;
        try {
            DB::query(
                'INSERT INTO locations (parent_id, level, name, slug, sort_order, is_active) VALUES (?, ?, ?, ?, ?, 1)',
                [$parentId, $level, $name, $slug, $sort]
            );
            return (int) DB::lastId();
        } catch (Throwable $e) {
            swapin_debug_log('location_insert_fail', ['level' => $level, 'name' => $name, 'msg' => $e->getMessage()]);
            return 0;
        }
    };

    try {
        $countryId = $insert('country', 'ایران', null, 0, 'iran');

        $sort = 0;

        // مناطق تجمیعی (region) پیش از استان‌ها ساخته می‌شوند تا والد استان‌های عضو باشند
        // (طبق شیت «جدول مکان»: گیلان/مازندران/گلستان زیر «شمال»).
        $regionIds = [];
        $regionByProvince = [];
        foreach (swaapin_location_regions() as $region) {
            $regionIds[(string) $region['slug']] = $insert('region', (string) $region['name'], $countryId, ++$sort, (string) $region['slug']);
            foreach ($region['provinces'] as $regionProvince) {
                $regionByProvince[(string) $regionProvince] = (string) $region['slug'];
            }
        }

        foreach (iran_provinces() as $province) {
            $provinceName = (string) $province;
            $provinceParent = $countryId;
            $regionSlug = $regionByProvince[$provinceName] ?? '';
            if ($regionSlug !== '' && ($regionIds[$regionSlug] ?? 0) > 0) {
                $provinceParent = (int) $regionIds[$regionSlug];
            }
            $pid = $insert('province', $provinceName, $provinceParent, ++$sort);
            if ($pid <= 0) {
                continue;
            }
            $csort = 0;
            foreach (array_values(array_unique(iran_cities_by_province((string) $province))) as $city) {
                $city = trim((string) $city);
                if ($city === '') {
                    continue;
                }
                $cid = $insert('city', $city, $pid, ++$csort);
                if ($cid <= 0) {
                    continue;
                }
                $citySlug = (string) (DB::fetch('SELECT slug FROM locations WHERE id = ?', [$cid])['slug'] ?? '');
                if ($citySlug === '') {
                    continue;
                }
                $nsort = 0;
                foreach (iran_city_neighborhood_names($city) as $neighborhood) {
                    $nsort++;
                    $insert(
                        'neighborhood',
                        (string) $neighborhood,
                        $cid,
                        $nsort,
                        $citySlug . '-' . swaapin_location_slug((string) $neighborhood, 'neighborhood')
                    );
                }
            }
        }

        // توجه: هیچ شهری مستقیماً زیر «کشور» ثبت نمی‌شود. هر شهر باید والدِ استان داشته باشد؛
        // فهرست تخت iran_cities() (که چند محله/شهر اشتباه هم داشت) دیگر مبنای seed نیست
        // و مرجع درست، iran_cities_by_province() است.

        $cachedCount = (int) (DB::fetch('SELECT COUNT(*) AS c FROM locations')['c'] ?? 0);
        swapin_debug_log('locations_seeded', ['count' => $cachedCount]);
    } catch (Throwable $e) {
        swapin_debug_log('locations_seed_fail', ['msg' => $e->getMessage()]);
    }

    return $cachedCount ?? 0;
}

function swaapin_location_by_slug(string $slug): ?array {
    $slug = strtolower(trim($slug));
    if ($slug === '' || !swaapin_locations_table_exists()) {
        return null;
    }
    try {
        $row = DB::fetch('SELECT * FROM locations WHERE slug = ? AND is_active = 1 LIMIT 1', [$slug]);
    } catch (Throwable $e) {
        return null;
    }
    return $row ?: null;
}

/**
 * یافتن مکان بر اساس نام (و در صورت تعیین، سطح مشخص).
 * برای تبدیل نام شهر/استان که در پارامتر ?city= می‌آید به آدرس تمیز /{location}.
 */
function swaapin_location_by_name(string $name, ?string $level = null): ?array {
    $name = trim($name);
    if ($name === '' || !swaapin_locations_table_exists()) {
        return null;
    }
    try {
        if ($level !== null) {
            $row = DB::fetch(
                'SELECT * FROM locations WHERE name = ? AND level = ? AND is_active = 1 LIMIT 1',
                [$name, $level]
            );
        } else {
            $row = DB::fetch(
                'SELECT * FROM locations WHERE name = ? AND is_active = 1 ORDER BY id LIMIT 1',
                [$name]
            );
        }
    } catch (Throwable $e) {
        return null;
    }
    return $row ?: null;
}

function swaapin_location_child_city_names(int $locationId): array {
    if ($locationId <= 0) {
        return [];
    }
    try {
        $rows = DB::fetchAll(
            'SELECT name FROM locations WHERE parent_id = ? AND level = ? AND is_active = 1',
            [$locationId, 'city']
        );
    } catch (Throwable $e) {
        return [];
    }
    return array_column($rows, 'name');
}

/**
 * فیلتر آگهی برای یک مکان: نام شهرهای تحت پوشش + محله (در صورت وجود).
 * خروجی: ['cities' => string[], 'neighborhood' => string]
 */
function swaapin_location_filter(array $location): array {
    $level = (string) ($location['level'] ?? '');
    $name  = (string) ($location['name'] ?? '');
    $out   = ['cities' => [], 'neighborhood' => ''];

    if ($level === 'city') {
        $out['cities'] = $name !== '' ? [$name] : [];
    } elseif ($level === 'neighborhood') {
        try {
            $parent = DB::fetch('SELECT name FROM locations WHERE id = ? LIMIT 1', [(int) ($location['parent_id'] ?? 0)]);
        } catch (Throwable $e) {
            $parent = null;
        }
        if ($parent) {
            $out['cities'] = [(string) $parent['name']];
        }
        $out['neighborhood'] = $name;
    } elseif ($level === 'province') {
        $out['cities'] = swaapin_location_child_city_names((int) ($location['id'] ?? 0));
    } elseif ($level === 'region') {
        $cities = [];
        foreach (swaapin_location_region_provinces((string) ($location['slug'] ?? '')) as $provinceName) {
            try {
                $pid = DB::fetch('SELECT id FROM locations WHERE level = ? AND name = ? LIMIT 1', ['province', $provinceName]);
            } catch (Throwable $e) {
                $pid = null;
            }
            if ($pid) {
                $cities = array_merge($cities, swaapin_location_child_city_names((int) $pid['id']));
            }
        }
        $out['cities'] = array_values(array_unique($cities));
    }

    return $out;
}

/** آدرس کانونیکال یک مکان: /{slug} (بدون پیشوند /s/). */
function swaapin_location_url(array $location): string {
    $slug = trim((string) ($location['slug'] ?? ''));
    return $slug === '' ? APP_URL . '/' : APP_URL . '/' . $slug;
}

/**
 * زنجیرهٔ مکانیِ یک مکان از ریشه تا خودش (سند — بخش ۱۰: بردکرامب).
 * خروجی: آرایهٔ ردیف‌های locations از بالاترین سطح (country) تا خودِ مکان.
 */
function swaapin_location_ancestors(array $location): array {
    $chain  = [];
    $cur    = $location;
    $safety = 6;
    while ($cur && $safety-- > 0) {
        array_unshift($chain, $cur);
        $pid = (int) ($cur['parent_id'] ?? 0);
        if ($pid <= 0) {
            break;
        }
        try {
            $parent = DB::fetch('SELECT * FROM locations WHERE id = ? AND is_active = 1 LIMIT 1', [$pid]);
        } catch (Throwable $e) {
            break;
        }
        if (!$parent) {
            break;
        }
        $cur = $parent;
    }
    return $chain;
}

/**
 * مسیر مکانی برای بردکرامب: زنجیرهٔ والدها بدون سطح کشور و بدون استانِ هم‌نامِ شهر.
 * مثال: شهر «تهران» → [تهران] (نه [استان تهران, تهران]).
 */
function swaapin_location_breadcrumb_trail(array $location): array {
    $chain = [];
    foreach (swaapin_location_ancestors($location) as $node) {
        if ((string) ($node['level'] ?? '') === 'country') {
            continue;
        }
        $chain[] = $node;
    }
    $out   = [];
    $count = count($chain);
    for ($i = 0; $i < $count; $i++) {
        $node = $chain[$i];
        $next = $chain[$i + 1] ?? null;
        if ((string) ($node['level'] ?? '') === 'province' && $next
            && (string) $node['name'] === (string) $next['name']) {
            continue;
        }
        $out[] = $node;
    }
    return $out;
}

/**
 * آدرس نهاییِ مکان-محور برای لینک جستجو/فیلتر: /{location}[/{category}]?{qs}
 * جایگزین لینک‌های پارامتری «/iran?city=…» که یک ریدایرکت ۳۰۱ اضافه ایجاد می‌کردند.
 * اگر مکان قابل شناسایی نباشد null برمی‌گرداند تا فراخوان به مسیر قدیمی برگردد.
 */
function swaapin_location_search_url(string $locationName, string $catSlug = '', array $params = []): ?string {
    $locationName = trim($locationName);
    if ($locationName === '') {
        return null;
    }
    $loc = swaapin_location_by_name($locationName, 'city')
        ?? swaapin_location_by_name($locationName, 'province');
    if (!$loc) {
        return null;
    }
    $url = rtrim(swaapin_location_url($loc), '/');
    $catSlug = trim($catSlug);
    if ($catSlug !== '') {
        try {
            $catRow = DB::fetch('SELECT slug FROM categories WHERE slug = ? AND is_active = 1 LIMIT 1', [strtolower($catSlug)]);
        } catch (Throwable $e) {
            $catRow = null;
        }
        if ($catRow) {
            $url .= '/' . rawurlencode((string) $catRow['slug']);
        }
    }
    $params = array_filter($params, static function ($v): bool {
        return $v !== null && $v !== '' && $v !== '0' && $v !== 0;
    });
    $qs = http_build_query($params);
    return $qs !== '' ? $url . '?' . $qs : $url;
}

/** تعداد آگهی‌های «واقعی» به تفکیک شهر و محله (کش‌شده در طول درخواست). */
function swaapin_location_listing_counts(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $byCity = [];
    $byNb   = [];
    $pub    = swaapin_real_listing_sql('l');
    $key    = swaapin_real_listing_dedup_key_sql('l');
    try {
        $rows = DB::fetchAll(
            "SELECT l.city AS c, COUNT(DISTINCT {$key}) AS n FROM listings l
             WHERE {$pub} AND l.city <> '' GROUP BY l.city"
        );
        foreach ($rows as $r) {
            $byCity[(string) $r['c']] = (int) $r['n'];
        }
    } catch (Throwable $e) {
    }
    try {
        $rows = DB::fetchAll(
            "SELECT l.city AS c, l.neighborhood AS nb, COUNT(DISTINCT {$key}) AS n FROM listings l
             WHERE {$pub} AND l.neighborhood <> '' GROUP BY l.city, l.neighborhood"
        );
        foreach ($rows as $r) {
            $byNb[(string) $r['c'] . "\x1f" . (string) $r['nb']] = (int) $r['n'];
        }
    } catch (Throwable $e) {
    }
    return $cache = ['city' => $byCity, 'neighborhood' => $byNb];
}

/**
 * تعداد آگهی فعال پوشش‌داده‌شده توسط یک مکان (همان منطق فیلتر صفحه مکان).
 * آگهی‌های جایگزین سطح بالاتر در این عدد حساب نمی‌شوند (سند — بخش ۱۰).
 */
function swaapin_location_active_listing_count(array $location): int {
    $counts = swaapin_location_listing_counts();
    $level  = (string) ($location['level'] ?? '');

    if ($level === 'country') {
        return array_sum($counts['city']);
    }

    $filter = swaapin_location_filter($location);

    if ($level === 'neighborhood') {
        $city = (string) ($filter['cities'][0] ?? '');
        $nb   = (string) $filter['neighborhood'];
        if ($city === '' || $nb === '') {
            return 0;
        }
        return (int) ($counts['neighborhood'][$city . "\x1f" . $nb] ?? 0);
    }

    $total = 0;
    foreach ($filter['cities'] as $cityName) {
        $total += (int) ($counts['city'][$cityName] ?? 0);
    }
    return $total;
}

/* ── قاعدهٔ جنرال «تطبیق شهر و متن مکان» (Location Match Maker) ─────────────────
 * هدف: کشف ناسازگاری بین «شهر اعلام‌شدهٔ فروشگاه» (کپشن هدر/عنوان) و متنی که
 * کاربر آزاد نوشته (آدرس و توضیحات). منبع نام‌ها همان دادهٔ واحد کشوری است
 * (iran_provinces / iran_cities_by_province) تا نگاشت دوباره‌ای ساخته نشود.
 * فقط تشخیص می‌دهد؛ هیچ داده‌ای را تغییر نمی‌دهد.
 * ------------------------------------------------------------------------- */

if (!function_exists('swaapin_location_match_normalize')) {
    /**
     * یکسان‌سازی متن برای تطبیق مکان: ی/ک عربی، نیم‌فاصله و NBSP → فاصله،
     * فاصله‌های تکراری حذف و حروف لاتین کوچک می‌شوند تا «اسلام‌شهر» با
     * «اسلام شهر» هم برابر شود.
     */
    function swaapin_location_match_normalize(string $text): string
    {
        $text = str_replace(
            ['ي', 'ك', 'ى', 'ة', "\xE2\x80\x8C", "\xC2\xA0", "\xA0"],
            ['ی', 'ک', 'ی', 'ه', ' ', ' ', ' '],
            $text
        );
        $text = mb_strtolower($text, 'UTF-8');
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }
}

if (!function_exists('swaapin_iran_location_index')) {
    /**
     * فهرست یکتای نام‌های استان/شهر ایران + یک الگوی واحد برای یافتن آن‌ها در متن.
     * (یک regex به‌جای صدها regex برای کارایی بهتر.)
     *
     * @return array{cities:array<string,string>,provinces:array<string,string>,pattern:?string}
     */
    function swaapin_iran_location_index(): array
    {
        static $index = null;
        if ($index !== null) {
            return $index;
        }

        $cities    = []; // نام نرمال‌شدهٔ شهر => استان اصلی
        $provinces = []; // نام نرمال‌شدهٔ استان => نام اصلی
        foreach (iran_provinces() as $prov) {
            $provinces[swaapin_location_match_normalize($prov)] = $prov;
            foreach (iran_cities_by_province($prov) as $city) {
                $cityN = swaapin_location_match_normalize($city);
                if ($cityN !== '' && !isset($cities[$cityN])) {
                    $cities[$cityN] = $prov;
                }
            }
        }

        $names = array_values(array_unique(array_merge(array_keys($provinces), array_keys($cities))));
        // بلندترین نام‌ها اول تا در alternation تقدم داشته باشند (مثلاً «اصفهان» قبل از «ف»).
        usort($names, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $pattern = $names
            ? '/(?<![\p{L}\p{N}])(' . implode('|', array_map(static fn(string $n): string => preg_quote($n, '/'), $names)) . ')(?![\p{L}\p{N}])/u'
            : null;

        return $index = ['cities' => $cities, 'provinces' => $provinces, 'pattern' => $pattern];
    }
}

if (!function_exists('swaapin_location_text_mentions')) {
    /**
     * مکان‌های شناخته‌شده (استان/شهر) را در یک متن آزاد پیدا می‌کند.
     *
     * @return array<int,array{name:string,level:string,province:string}>
     */
    function swaapin_location_text_mentions(string $text): array
    {
        $text = swaapin_location_match_normalize($text);
        if ($text === '') {
            return [];
        }
        $idx = swaapin_iran_location_index();
        if ($idx['pattern'] === null || !preg_match_all($idx['pattern'], $text, $m)) {
            return [];
        }

        $out  = [];
        $seen = [];
        foreach ($m[1] as $hit) {
            if (isset($seen[$hit])) {
                continue;
            }
            $seen[$hit] = true;
            if (isset($idx['cities'][$hit])) {
                $out[] = ['name' => $hit, 'level' => 'city', 'province' => $idx['cities'][$hit]];
            } elseif (isset($idx['provinces'][$hit])) {
                $out[] = ['name' => $hit, 'level' => 'province', 'province' => $idx['provinces'][$hit]];
            }
        }
        return $out;
    }
}

if (!function_exists('swaapin_store_location_conflict')) {
    /**
     * تطبیق «شهر اعلام‌شده» با مکان‌های ذکرشده در متن (آدرس/توضیحات).
     * ناسازگاری یعنی مکان ذکرشده به استانی جز استانِ شهر اعلام‌شده تعلق دارد.
     *
     * @return array{judged:bool,ok:bool,declared:?string,declared_province:?string,mentions:array,conflicts:array}
     */
    function swaapin_store_location_conflict(?string $declaredCity, string $text): array
    {
        $idx      = swaapin_iran_location_index();
        $declared = swaapin_location_match_normalize((string) $declaredCity);

        $declaredProvince = null;
        if ($declared !== '') {
            if (isset($idx['cities'][$declared])) {
                $declaredProvince = $idx['cities'][$declared];
            } elseif (isset($idx['provinces'][$declared])) {
                $declaredProvince = $idx['provinces'][$declared];
            }
        }

        $mentions  = swaapin_location_text_mentions($text);
        $conflicts = [];

        // اگر شهر اعلام‌شده ناشناخته/خالی باشد، قضاوت ممکن نیست.
        $judged = ($declared !== '' && $declaredProvince !== null);
        if ($judged) {
            foreach ($mentions as $mn) {
                if ($mn['province'] !== $declaredProvince) {
                    $conflicts[] = $mn;
                }
            }
        }

        return [
            'judged'            => $judged,
            'ok'                => $conflicts === [],
            'declared'          => $declared !== '' ? $declared : null,
            'declared_province' => $declaredProvince,
            'mentions'          => $mentions,
            'conflicts'         => $conflicts,
        ];
    }
}
