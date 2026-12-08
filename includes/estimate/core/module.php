<?php
/**
 * سواپین — هسته‌ی موتور تخمین: رابط (contract) ماژول زیردسته.
 *
 * هر زیردسته (mobile, laptop, …) یک «ماژول» دارد در:
 *     includes/estimate/modules/<subcategory>/module.php
 * که یک آرایه (manifest) برمی‌گرداند و باید کاملاً با قرارداد `estimate_module_contract()`
 * منطبق باشد. هسته فقط از طریق این قرارداد با ماژول‌ها حرف می‌زند؛ بنابراین افزودن
 * زیردسته‌ی جدید فقط با «یک بلوک config + یک پوشه ماژول» ممکن است، بدون تغییر هسته.
 *
 * قرارداد (manifest):
 *   subcategory : string   اسلاگ زیردسته (مثل «mobile»)
 *   category    : string   اسلاگ دسته (مثل «digital») — باید با config بخواند
 *   schema      : callable (): array              تعریف فیلدهای کانونیک + نقشه‌ی کلیدهای attributes
 *   cleaner     : callable (array $raw): array    پاک‌سازی یک ردیف خام (بدون DB/شبکه)
 *   normalizer  : callable (array $row): array    نرمال‌سازی مقادیر به فیلدهای کانونیک
 *   classifier  : callable (array $row): array    تعیین item_type/accessory_kind/…
 *   adjustments : callable (): array              ضرایب تعدیل (initial_assumption، از config)
 *
 * نکته‌ی مهم بازپردازش (norm_version):
 *   ماژول‌ها هیچ‌وقت ردیف دیتابیس نمی‌سازند/حذف نمی‌کنند. نوشتن در لایه‌ی norm فقط با
 *   UPSERT بر پایه‌ی `raw_id` (کلید یکتا) و به‌روزرسانی `norm_version` انجام می‌شود؛ پس
 *   بازپردازش با نسخه‌ی جدید نرمال‌سازی، ردیف موجود را UPDATE می‌کند، نه اینکه ردیف
 *   تکراری بسازد.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/generic_module.php';

if (!function_exists('estimate_module_contract')) {
    /**
     * قرارداد یک ماژول زیردسته: کلید → نوع موردانتظار (string|callable).
     *
     * @return array<string,string>
     */
    function estimate_module_contract(): array
    {
        return [
            'subcategory' => 'string',
            'category'    => 'string',
            'schema'      => 'callable',
            'cleaner'     => 'callable',
            'normalizer'  => 'callable',
            'classifier'  => 'callable',
            'adjustments' => 'callable',
        ];
    }
}

if (!function_exists('estimate_module_dir')) {
    /** مسیر پوشه‌ی ماژول‌های زیردسته. */
    function estimate_module_dir(): string
    {
        return dirname(__DIR__) . '/modules';
    }
}

if (!function_exists('estimate_module_path')) {
    /** مسیر فایل manifest یک زیردسته. */
    function estimate_module_path(string $subcategory): string
    {
        return estimate_module_dir() . '/' . strtolower(trim($subcategory)) . '/module.php';
    }
}

if (!function_exists('estimate_module_has')) {
    /**
     * آیا برای این زیردسته ماژولی در دسترس است؟
     * ماژول اختصاصی (پوشه) یا «ماژول عمومی» (زیردسته‌ی ثبت‌شده در config با fallback عمومی).
     */
    function estimate_module_has(string $subcategory): bool
    {
        $sub = strtolower(trim($subcategory));
        if ($sub === '') {
            return false;
        }
        if (is_file(estimate_module_path($sub))) {
            return true;
        }
        // زیردسته‌ی ثبت‌شده در config → ماژول عمومی (generic).
        return swaapin_estimate_category_of($sub) !== null;
    }
}

if (!function_exists('estimate_module_supported')) {
    /**
     * فهرست زیردسته‌هایی که ماژول دارند (برای enable/disable و پنل مدیریت).
     *
     * @return array<int,string>
     */
    function estimate_module_supported(): array
    {
        $dir = estimate_module_dir();
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_file($dir . '/' . $entry . '/module.php')) {
                $out[] = $entry;
            }
        }
        sort($out);
        return $out;
    }
}

if (!function_exists('estimate_module_validate')) {
    /**
     * اعتبارسنجی یک manifest در برابر قرارداد و انطباق با config.
     *
     * @param array<string,mixed> $manifest
     * @return array<int,string> فهرست خطاها (خالی = معتبر)
     */
    function estimate_module_validate(string $subcategory, array $manifest): array
    {
        $errors = [];

        foreach (estimate_module_contract() as $key => $kind) {
            if (!array_key_exists($key, $manifest)) {
                $errors[] = "کلید «{$key}» وجود ندارد.";
                continue;
            }
            $val = $manifest[$key];
            if ($kind === 'string') {
                if (!is_string($val) || $val === '') {
                    $errors[] = "کلید «{$key}» باید رشته‌ی غیرخالی باشد.";
                }
            } elseif ($kind === 'callable') {
                if (!is_callable($val)) {
                    $errors[] = "کلید «{$key}» باید callable باشد.";
                }
            }
        }

        // انطباق نام پوشه با نام manifest
        if (isset($manifest['subcategory']) && is_string($manifest['subcategory'])
            && strtolower(trim($manifest['subcategory'])) !== $subcategory) {
            $errors[] = "subcategory در manifest ({$manifest['subcategory']}) با پوشه ({$subcategory}) نمی‌خواند.";
        }

        // انطباق دسته با config (اگر زیردسته در config ثبت شده باشد)
        $cat = swaapin_estimate_category_of($subcategory);
        if ($cat !== null && isset($manifest['category']) && is_string($manifest['category'])
            && strtolower(trim($manifest['category'])) !== $cat) {
            $errors[] = "category در manifest ({$manifest['category']}) با config ({$cat}) نمی‌خواند.";
        }

        return $errors;
    }
}

if (!function_exists('estimate_module_load')) {
    /**
     * بارگذاری و اعتبارسنجی ماژول یک زیردسته (cache شده).
     *
     * @return array<string,mixed> manifest معتبر
     */
    function estimate_module_load(string $subcategory): array
    {
        static $cache = [];
        $slug = strtolower(trim($subcategory));
        if (isset($cache[$slug])) {
            return $cache[$slug];
        }

        $path = estimate_module_path($slug);
        if (!is_file($path)) {
            // بدون ماژول اختصاصی: اگر زیردسته در config ثبت شده باشد، ماژول عمومی می‌سازیم.
            if (swaapin_estimate_category_of($slug) === null) {
                throw new RuntimeException("ماژول زیردسته‌ی «{$slug}» یافت نشد: {$path}");
            }
            $manifest = estimate_generic_manifest($slug);
        } else {
            $manifest = require $path;
            if (!is_array($manifest)) {
                throw new RuntimeException("manifest ماژول «{$slug}» باید آرایه برگرداند: {$path}");
            }
        }

        $errors = estimate_module_validate($slug, $manifest);
        if ($errors !== []) {
            throw new RuntimeException("ماژول «{$slug}» با قرارداد نمی‌خواند: " . implode(' | ', $errors));
        }

        $manifest['subcategory'] = $slug; // یکسان‌سازی با نام پوشه
        $cache[$slug] = $manifest;
        return $manifest;
    }
}

if (!function_exists('estimate_module_process')) {
    /**
     * پایپ‌لاین کامل نرمال‌سازی یک ردیف خام: cleaner → classifier → normalizer.
     * (بدون DB/شبکه؛ همه‌ی مراحل «خالص» هستند.)
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed> ردیف نرمال‌شده (شکل تقریبی جدول listings_norm)
     */
    function estimate_module_process(string $subcategory, array $raw): array
    {
        $m = estimate_module_load($subcategory);
        $clean = ($m['cleaner'])($raw);
        $cls   = ($m['classifier'])(['title' => (string) ($clean['title'] ?? ($raw['title'] ?? ''))]);
        $clean = array_merge($clean, $cls);
        return ($m['normalizer'])($clean);
    }
}
