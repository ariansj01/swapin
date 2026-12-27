<?php
/**
 * کش صفحه سمت سرور (PHP / فایل) — برای کاهش زمان پاسخ به Googlebot
 *
 * دامنهٔ کش: صفحهٔ خانه، صفحه‌های دسته و صفحهٔ آگهی (که خودشان این ماژول را
 * صدا می‌زنند). کش فقط برای درخواست‌های GET و بازدیدکنندهٔ بدون سشن اعمال
 * می‌شود؛ کاربر لاگین‌شده یا بازگشتی با سشن هرگز نسخهٔ کش‌شده نمی‌گیرد.
 *
 * امنیت: توکن CSRF هنگام ذخیره با یک جای‌نگهدار (placeholder) عوض می‌شود و
 * هنگام سرو، توکن تازهٔ همان درخواست جای‌گذاری می‌گردد؛ بنابراین فرم‌های
 * صفحه پس از سرو از کش هم معتبر می‌مانند.
 *
 * فعال‌سازی: به‌طور پیش‌فرض فقط در APP_ENV=production. برای روشن/خاموش کردن
 * دستی، متغیر محیطی SWAPIN_PAGE_CACHE=1|0 را تنظیم کنید.
 */

if (!defined('SWAPIN_PAGE_CACHE_CSRF_PLACEHOLDER')) {
    define('SWAPIN_PAGE_CACHE_CSRF_PLACEHOLDER', '__SWAPIN_PAGE_CACHE_CSRF__');
}
if (!defined('SWAPIN_PAGE_CACHE_VERSION')) {
    // با تغییر این نسخه، کل کش قبلی بی‌اعتبار می‌شود.
    define('SWAPIN_PAGE_CACHE_VERSION', '2');
}

if (!function_exists('page_cache_enabled')) {
    /** آیا کش صفحه فعال است؟ */
    function page_cache_enabled(): bool {
        static $enabled = null;
        if ($enabled !== null) {
            return $enabled;
        }
        $env = getenv('SWAPIN_PAGE_CACHE');
        if ($env !== false && $env !== '') {
            $enabled = ($env === '1' || strtolower((string)$env) === 'true');
            return $enabled;
        }
        $enabled = (defined('APP_ENV') && APP_ENV === 'production');
        return $enabled;
    }
}

if (!function_exists('page_cache_dir')) {
    /** مسیر پوشهٔ کش (داخل storage که از دسترسی وب بسته است). */
    function page_cache_dir(): string {
        $dir = (defined('STORAGE_DIR') ? STORAGE_DIR : sys_get_temp_dir()) . '/page_cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }
}

if (!function_exists('page_cache_request_key')) {
    /** کلید یکتای درخواست (نوع صفحه + هاست + مسیر و پارامترها). */
    function page_cache_request_key(string $type): string {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $uri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
        // A release changes the key without deleting in-flight or unrelated files.
        // Old entries expire through the normal page-cache garbage collector.
        $release = @file_get_contents(page_cache_dir() . '/.release');
        $release = is_string($release) ? trim($release) : '';
        $version = preg_match('/\A[0-9a-f]{40}\z/D', $release) ? $release : SWAPIN_PAGE_CACHE_VERSION;
        return sha1($version . '|' . $type . '|' . $host . '|' . $uri);
    }
}

if (!function_exists('page_cache_is_eligible')) {
    /** آیا این درخواست واجد شرایط استفاده/ذخیرهٔ کش است؟ */
    function page_cache_is_eligible(): bool {
        if (!page_cache_enabled()) {
            return false;
        }
        if (PHP_SAPI === 'cli') {
            return false;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return false;
        }
        if (empty($_SERVER['HTTP_HOST'])) {
            return false;
        }
        // کاربر لاگین‌شده هرگز کش نمی‌شود.
        if (!empty($_SESSION['user_id'])) {
            return false;
        }
        // فقط بازدیدکنندهٔ بدون کوکی سشن (ربات/تازه‌وارد). بازگشتی‌ها ممکن است
        // داده شخصی (flash/پیام) داشته باشند، پس از کش خارج می‌شوند.
        $sessName = function_exists('session_name') ? session_name() : '';
        if ($sessName !== '' && !empty($_COOKIE[$sessName])) {
            return false;
        }
        // مسیرهای مدیریتی/خصوصی هرگز کش نشوند (لایهٔ ایمنی).
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        foreach (['/admin', '/dashboard', '/profile', '/auth', '/store', '/payment_callback', '/api/', '/ops'] as $bad) {
            if (strpos($uri, $bad) !== false) {
                return false;
            }
        }
        if (isset($_GET['migrate'])) {
            return false;
        }
        return true;
    }
}

if (!function_exists('page_cache_inject_csrf')) {
    /** جای‌گذاری توکن تازهٔ CSRF در HTML کش‌شده. */
    function page_cache_inject_csrf(string $html): string {
        if (!function_exists('csrf_token')) {
            return $html;
        }
        $token = csrf_token();
        if ($token === '') {
            return $html;
        }
        return str_replace(SWAPIN_PAGE_CACHE_CSRF_PLACEHOLDER, $token, $html);
    }
}

if (!function_exists('page_cache_try_serve')) {
    /**
     * اگر نسخهٔ کش‌شدهٔ تازه وجود دارد، آن را سرو کن و خارج شو.
     * در غیر این صورت، بافر خروجی را برای ذخیره در پایان درخواست آغاز کن.
     *
     * @param string $type نوع صفحه (home|category|listing) — برای کلید کش
     * @param int    $ttl  مدت اعتبار کش به ثانیه
     */
    function page_cache_try_serve(string $type, int $ttl = 300): void {
        if (!page_cache_is_eligible()) {
            return;
        }

        $file = page_cache_dir() . '/' . page_cache_request_key($type) . '.html';

        if (is_file($file)) {
            $age = time() - (int)@filemtime($file);
            if ($age >= 0 && $age < $ttl) {
                $html = @file_get_contents($file);
                if (is_string($html) && $html !== '') {
                    // حفظ شناسهٔ ناشناس برای ادامهٔ ردیابی رفتار (ربات‌ها رد می‌شوند).
                    if (function_exists('behavior_is_bot') && function_exists('behavior_anon_id') && !behavior_is_bot()) {
                        behavior_anon_id();
                    }
                    if (!headers_sent()) {
                        header('Content-Type: text/html; charset=utf-8');
                        header('X-Swapin-Cache: HIT');
                        header('Age: ' . $age);
                    }
                    echo page_cache_inject_csrf($html);
                    exit;
                }
            }
        }

        // MISS → بافر خروجی و ثبت ذخیره در پایان درخواست.
        ob_start();
        $GLOBALS['_page_cache_ctx'] = [
            'file'  => $file,
            'level' => ob_get_level(),
        ];
        if (!headers_sent()) {
            header('X-Swapin-Cache: MISS');
        }
        register_shutdown_function('page_cache_shutdown');
    }
}

if (!function_exists('page_cache_shutdown')) {
    /** پایان درخواست: اگر پاسخ ۲۰۰ و HTML بود، نسخهٔ کش‌شده را ذخیره کن. */
    function page_cache_shutdown(): void {
        $ctx = $GLOBALS['_page_cache_ctx'] ?? null;
        if (!$ctx) {
            return;
        }
        $GLOBALS['_page_cache_ctx'] = null;

        // فقط پاسخ موفق و HTML کش می‌شود (ریدایرکت/۴۰۴/۴۱۰/۵۰۰ نه).
        if (http_response_code() !== 200) {
            return;
        }
        if (page_cache_current_content_type() !== 'text/html') {
            return;
        }
        if (ob_get_level() !== $ctx['level']) {
            return; // بافرهای تودرتوی بازمانده — برای احتیاط کش نمی‌کنیم.
        }
        $html = ob_get_contents();
        if (!is_string($html) || strlen($html) < 512) {
            return;
        }

        if (function_exists('csrf_token')) {
            $token = csrf_token();
            if ($token !== '') {
                $html = str_replace($token, SWAPIN_PAGE_CACHE_CSRF_PLACEHOLDER, $html);
            }
        }

        $file = (string)$ctx['file'];
        $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $html, LOCK_EX) !== false) {
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }

        page_cache_gc();
    }
}

if (!function_exists('page_cache_current_content_type')) {
    /** نوع محتوای تنظیم‌شدهٔ پاسخ (پیش‌فرض: text/html). */
    function page_cache_current_content_type(): string {
        foreach (headers_list() as $h) {
            if (stripos($h, 'content-type:') === 0) {
                $val = strtolower(trim(substr($h, strlen('content-type:'))));
                return strpos($val, 'text/html') !== false ? 'text/html' : $val;
            }
        }
        return 'text/html';
    }
}

if (!function_exists('page_cache_flush')) {
    /**
     * پاک‌کردن کل کش صفحه. هنگام تغییر محتوای عمومی (مثل تأیید/انتشار/حذف آگهی)
     * صدا زده می‌شود تا نسخهٔ تازهٔ صفحات فوراً به بازدیدکننده‌ها نمایش داده شود؛
     * در غیر این صورت صفحهٔ کش‌شده تا انقضای TTL (۵ تا ۱۰ دقیقه) قدیمی می‌ماند.
     */
    function page_cache_flush(): void {
        $dir = page_cache_dir();
        foreach ((array)@glob($dir . '/*.html') as $f) {
            @unlink($f);
        }
        foreach ((array)@glob($dir . '/*.tmp') as $f) {
            @unlink($f);
        }
    }
}

if (!function_exists('page_cache_gc')) {
    /** پاک‌سازی گاه‌به‌گاه فایل‌های منقضی و موقت. */
    function page_cache_gc(): void {
        if (mt_rand(1, 100) !== 1) {
            return;
        }
        $dir = page_cache_dir();
        $cut = time() - 3600;
        foreach ((array)@glob($dir . '/*.html') as $f) {
            if ((int)@filemtime($f) < $cut) {
                @unlink($f);
            }
        }
        foreach ((array)@glob($dir . '/*.tmp') as $f) {
            if ((int)@filemtime($f) < $cut) {
                @unlink($f);
            }
        }
    }
}
