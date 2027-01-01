# گزارش یکپارچه‌سازی کامیت‌های منتشرنشده (Integration Report)

- **مبنای Integration:** `38d5b1b` (PR #47 — `swaapin/accessibility-contract`)
- **برنچ کاری:** `integration/pr47-design-commits` (مستقل، بدون Merge از staging/برنچ‌های قدیمی، بدون Force Push)
- **قرارداد مرجع:** `docs/DESIGN-CONTRACT.md`
- **فایل مأموریت:** `takhmin.txt`
- **Production/main:** دست‌نخورده (`965795b`) — PR #47 نیز دست‌نخورده باقی مانده است.

> اصل حاکم: هیچ قابلیت جدیدی با بازگرداندن CSS/JS قدیمی منتقل نشده است. هر تغییر با «کوچک‌ترین تطبیق لازم» و بر پایهٔ استانداردهای PR #47 انجام شده است.

---

## ۱) Commit-by-Commit Review

| کامیت | موضوع | وضعیت | توضیح |
|---|---|---|---|
| `3b94de7` | Mobile Filter Toolbar، Sort Sheet، CTA | **Adapted** | پورت‌شده در `04a75ba` |
| `aa6075d` | افزایش عرض Toolbar (`width:120%`) | **Rejected with Evidence** | ناسازگار با قواعد Container؛ با Toolbar فلکس جایگزین شد |
| `71636e9` | Navigation دستیار هوشمند + «ثبت کالا» | **Adapted** | پورت‌شده در `5680a2a` |
| `2e530ca` | مخفی‌سازی Footer و Bottom Nav | **Adapted** | پورت‌شده در `0e6554f` |
| `aff8959` | موقعیت Bottom Action Bar با درصد ثابت | **Rejected with Evidence** | محاسبهٔ پویا (`--pwa-nav-height`) حفظ شد |
| `a7ab7f9` | فیلتر نو/کارکرده + Landing + SEO | **Adapted** | پورت‌شده در `0689638` |
| `b08622b` | یکسان‌سازی شرایط Sitemap فروشگاه | **Adapted** | پورت‌شده در `af6b365` |
| `f868dc1` | اعتبارسنجی مبلغ پیشنهاد + UI | **Adapted** | اعتبارسنجی در `5b1e287`؛ UI در کد فعلی موجود است |
| `ee36b8c` | Visual baseline | **Not applicable** | فقط فایل بَس‌لاین تست؛ بخشی از CI است |
| `37bd442` | نمایش prev/next استوری | **Already Implemented** | `includes/stories.php` هندلر دارد |
| `5ec8470` | Landing `/used` | **Adapted** | معادل `a7ab7f9`؛ پوشش داده شده |
| `30c5cb0` | بازگرداندن `/used` | **Rejected with Evidence** | قابلیت مورد نگه‌داری را حذف می‌کند |
| `085a7d7` | حذف URL بدون موجودی از Sitemap | **Already Implemented** | `swaapin_sitemap_has_inventory` در `sitemap_lib.php` |
| `319a777` | نمایش چهار گام معاوضه + preview | **Superseded** | طراحی PR #47 جایگزین شده؛ بازگرداندن = Regression |
| `009f5fd` | RTL Drawer، اسکرول ویژه، کارت مشترک | **Superseded** | کارت یکپارچهٔ `lc-uni` و Drawer در `app.js` موجود است |
| `7273271` | فاصلهٔ بنر نصب/اعلان از CTAها | **Already Implemented** | keyframe فعلی فقط opacity دارد (بدون transform) |
| `f8c4b40` | بازگرداندن Focus پس از بستن Search | **Already Implemented** | `initSearchModal()` در `app.js` |
| `6c0a891` | اصلاح Blog Sitemap و دستورات Index | **Already Implemented / Superseded** | فقط `Disallow` جستجوی بلاگ اعمال نشده (بلاگ خارجی) |
| `7861935` | عرض داشبورد ۸۲٪ | **Already Implemented** | `dashboard.css` روی ۸۲٪ است |

### دو کامیت محلی (غیرقابل بازیابی از Remote)
Diff واقعی این دو از مخزن محلی استخراج شد:

- **`6c0a891`** (`seo/indexing-fixes-2026-10-25`): `404.php` (noindex,follow)، `includes/seo.php` (پیوند SiteNavigation)، `listings/all.php` (حفظ اسلش `/listings/`)، `listings/map_view.php` (noindex شرطی)، `pwa.php` (noindex,follow)، `robots.txt` (Blog Sitemap)، `sitemap.php` (حذف `/ai/chat`)، `sitemap.xml`.
- **`7861935`** (`agents/scattered-barnacle`): `profile.php` (`margin-top:40px`)، `src/css/dashboard.css` (`max-width: 960px → 82%`).

---

## ۲) Conflict Resolution Matrix

| تعارض | منبع | رفتار درست (بر پایهٔ قرارداد) | تصمیم |
|---|---|---|---|
| عرض Toolbar خارج از Container | `aa6075d` (`width:120%`, `margin-right:-10%`, `gap:10%`) | Grid/Flex سازگار RTL؛ اندازه‌ها از Tokens | شکست فلکس `flex:1 1 0` + `min-height:var(--touch-size)` |
| موقعیت Bottom Bar | `aff8959` (`bottom:0%`) | محاسبهٔ پویا با ارتفاع واقعی نوار و Safe Area یک‌بار | حفظ `bottom: var(--pwa-nav-height)` |
| ارتفاع نوار پایین | `3b94de7` (`--nav-height: 66px → 57px`) | قرارداد بخش ۵: نوار پایین **۶۶** | حفظ **۶۶px** |
| اندازهٔ متن عنوان بخش | `3b94de7` (`clamp(...,1.45rem → 1.2rem)`) | `--type-section` قرارداد (۱۸ تا ۲۲) | حفظ `var(--type-section)` |
| Sort Sheet (مدیریت Focus) | `3b94de7` (اسکریپت inline مستقل) | الگوی Dialog موجود PR #47 + ممنوعیت سیستم مودال موازی (بند ۴.۲) | پیاده‌سازی با `initSortSheet()` بر پایهٔ `inert`/`aria-modal`/Focus-Trap |
| عرض Heading (`106%→104%`) | `3b94de7` | PR #47 این Heading را بازنویسی کرده (`width:100%`) | تغییر اعمال نشد (منسوخ) |

---

## ۳) UI/UX Regression Results

- **Toolbar موبایل:** سه بخش «فیلترها | نقشه | مرتب‌سازی»؛ فلکس سازگار RTL، `min-height: var(--touch-size)`، جداکننده با `border-inline-start`. حالت با/بدون نقشه شرطی (`!empty($mapListings)`).
- **Sort Sheet:** الگوی Dialog (بند ۷ قرارداد): تنظیم `role="dialog"`/`aria-modal` با JS، `inert` روی عناصر پشت، Focus-Trap با Tab/Escape، بازگردانی فوکوس به دکمه بازکننده، قفل/بازیابی `overflow`. حفظ وضعیت مرتب‌سازی با کلاس `is-active`.
- **Bottom Action Bar (CTA):** منطق تصمیم بازنویسی شد بر پایهٔ `$lvBuy/$lvSwap/$lvChat` (جدول بخش ۵).
- **نوار ناوبری دستیار AI:** تک‌گزینه‌ای در یک خط (`--ai`)، برچسب «ثبت کالا» زیر آیکون مرکزی FAB.
- **مخفی‌سازی:** Footer و Bottom Nav در صفحات آگهی/ویزارد/پروفایل/AI.
- **Not TESTED (محیط):** آزمون‌های بصری/رفتاری موبایل و PWA روی دستگاه فیزیکی اجرا نشده‌اند (بدون مرورگر فیزیکی Android/iOS). مراحل Visual در CI موقتاً `if:false`.

---

## ۴) SEO Impact Assessment

- `/new` همچنان **noindex** با کانونیکال به آدرس پایه و لینک‌های `rel="nofollow"`.
- Landingهای `/used` فقط در صورت عبور از آستانهٔ موجودی (۶) ایندکس/فالو می‌شوند؛ در غیر این‌صورت کانونیکال به آدرس پایه.
- Sitemap فروشگاه: تصمیم ایندکس بین Index و Shop Sitemap یکسان‌سازی شد (`swaapin_sitemap_shop_paths`).
- نگاشت قدیمی `6c0a891`: Blog Sitemap (`/blog/sitemap_index.xml`) و `pwa.php`/`map_view.php` already noindex هستند.
- **بدون** Redirect گسترده، کانونیکال جدید، یا تغییر Robots بدون شواهد.

### ۴.۱ جدول تصمیم CTA صفحه آگهی (بند ۵ مأموریت)

متغیرهای تصمیم: `$lvViewerActive = !$isOwner && status==='active'`، `$lvBuy = canBuy && lvViewerActive`، `$lvSwap = isSwappable && canOfferMobile`، `$lvChat = canOfferMobile`.

| حالت آگهی | وضعیت بیننده | دکمهٔ نمایش‌داده‌شده | Action/مقصد |
|---|---|---|---|
| فروش+معاوضه | مهمان/واردشده | «خرید نقدی» + «درخواست معاوضه» | checkout / لینک فروشگاه یا `#lv-open-offer` |
| فروش+چت | مهمان/واردشده | «چت با آگهی‌دهنده» + «خرید نقدی» | chatUrl / checkout |
| فقط فروش | مهمان/واردشده | فقط «خرید نقدی» (مهمان: «ورود برای خرید») | checkout / auth-gate |
| معاوضه/چت | مهمان | «چت» + «درخواست معاوضه» با `data-login-required` | auth-gate |
| معاوضه/چت | کاربر بدون کالای قابل پیشنهاد | «چت» + «ثبت کالا برای معاوضه» | chatUrl / listings/create |
| مالک آگهی | — | هیچ CTA عمومی (فقط اقدامات مالک) | — |
| پیشنهاد فعال / معاملهٔ پذیرفته | — | وضعیت «مشاهده پیشنهاد» / «در انتظار پاسخ» | صفحات offers |
| آگهی غیرفعال/منقضی | — | بدون CTA خرید/چت | — |

هیچ دکمه‌ای بدون `$canBuy`، وضعیت `active`، یا قرارداد Backend صحیح رندر نمی‌شود (شرط `$lvViewerActive`).

## ۵) Backend Contract Tests

- `includes/listing_offer_input.php` + `tests/listing-amount.php`: اعتبارسنجی دقیق مبلغ (`credit_direction`/`credit_amount`) بدون تبدیل float.
- انواع پیشنهاد: فقط پیام / کالا / گروهی. مجازات ورودی نامعتبر: رد در سرور.
- **اجرا نشده (NOT TESTED):** `tests/*.py` به دلیل نبود Python روی سیستم اجرا نشدند؛ `tests/*.php` با `php -l` lint شدند.

## ۶) WCAG/PWA Acceptance

- اهداف لمسی ≥ ۴۴px (دکمه‌های Toolbar با `--touch-size`؛ گزینه‌های Sort Sheet با ارتفاع ≈۴۷px).
- `aria-modal`، نام قابل دسترس (`aria-label="مرتب‌سازی"`)، Focus-Trap و بازگردانی فوکوس.
- Safe Area فقط یک‌بار اعمال می‌شود؛ `--pwa-nav-height` برای نوار و CTA.
- **NOT TESTED:** Zoom ۴۰۰٪ / Text Resize ۲۰۰٪ / PWA Installed روی دستگاه فیزیکی.

## ۷) Files Changed (روی این برنچ)

| کامیت | فایل‌ها |
|---|---|
| `af6b365` | `includes/sitemap_lib.php`, `sitemap-shops.php` |
| `5b1e287` | `includes/listing_offer_input.php`, `listings/view.php`, `tests/listing-amount.php` |
| `0689638` | `includes/ai_category_keywords.php`, `listings/all.php`, `category/index.php`, `services.php`, `exchange.php`, `seo-tasks-test.php`, `src/js/app.js` |
| `0e6554f` | `includes/layout.php`, `src/css/main.css`, `src/js/app.js` |
| `5680a2a` | `includes/layout.php`, `src/css/main.css`, `src/js/app.js`, `tests/pwa-banners-browser.py`, `tests/pwa-interactions.py` |
| `04a75ba` | `listings/all.php`, `listings/view.php`, `src/css/main.css`, `src/js/app.js` |

## ۸) Integration PR

- برنچ: `integration/pr47-design-commits` از `38d5b1b`.
- ۶ کامیت کوچک و مستقل (هر پورت یک کامیت با توضیح روشن).
- آمادهٔ بازکردن PR به‌سمت `swaapin/accessibility-contract` (`38d5b1b`) پس از تأیید.

## ۹) Remaining Risks

- **NOT TESTED:** آزمون‌های فیزیکی PWA/موبایل و Python tests.
- **باز:** `319a777`/`009f5fd` منسوخ در نظر گرفته شدند؛ اگر محصول رسماً بازگشت «چهار گام معاوضه» یا preview قدیمی را بخواهد، باید PR مستقل با طراحی جدید ساخته شود.
- **باز (اختیاری):** `Disallow: /blog/?s=` و `/blog/search/` از `6c0a891` اعمال نشده (بلاگ خارجی/WordPress).
- **پایش:** هر تغییر SEO حساس باید از `scripts/check-seo-analytics.sh` و `tools/seo-production-check.sh` عبور کند (قبل از انتشار Production).
