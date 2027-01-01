<?php

function content_page_nav_links(): array {
    try {
        return DB::fetchAll(
            'SELECT title, slug FROM content_pages
             WHERE status = "published" AND show_in_nav = 1
             ORDER BY id ASC LIMIT 20'
        );
    } catch (Throwable $e) {
        return [];
    }
}

function content_page_footer_links(): array {
    try {
        return DB::fetchAll(
            'SELECT title, slug FROM content_pages
             WHERE status = "published" AND show_in_footer = 1
             ORDER BY id ASC LIMIT 20'
        );
    } catch (Throwable $e) {
        return [];
    }
}


function content_page_nav_links_html(): string {
    $html = '';
    foreach (content_page_nav_links() as $page) {
        $html .= '<a href="' . APP_URL . '/page/' . h($page['slug']) . '" class="navbar-nav__link">' . h($page['title']) . '</a>';
    }
    return $html;
}

function content_page_footer_links_html(): string {
    $html = '';
    foreach (content_page_footer_links() as $page) {
        $html .= '<a href="' . APP_URL . '/page/' . h($page['slug']) . '">' . h($page['title']) . '</a>';
    }
    return $html;
}

function render_content_page_nav_links(): void {
    foreach (content_page_nav_links() as $page) {
        echo '<a href="' . APP_URL . '/page/' . h($page['slug']) . '">' . h($page['title']) . '</a>';
    }
}

function render_content_page_footer_links(): void {
    foreach (content_page_footer_links() as $page) {
        echo '<a href="' . APP_URL . '/page/' . h($page['slug']) . '">' . h($page['title']) . '</a>';
    }
}

// includes/layout.php — shared header/footer helpers
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/content_manager.php';
require_once __DIR__ . '/seo.php';
require_once __DIR__ . '/dashboard_layout.php';
require_once __DIR__ . '/behavior.php';
require_once __DIR__ . '/search.php';

function render_head(string $title = '', string $desc = '', array $seo = []): void {
    // ثبت شناسه ناشناس بازدیدکننده پیش از ارسال هدرها (برای پیوند رفتار مهمان به کاربر پس از ورود)
    if (function_exists('behavior_anon_id') && function_exists('behavior_is_bot') && !behavior_is_bot()) {
        behavior_anon_id();
    }
    // سئو: تایتل طبق الگوی هر صفحه ساخته می‌شود و نام برند در انتهای آن نمی‌آید
    // (شیت «قالب تایتل و H1»). بریدن خودکار تایتل با «…» هم انجام نمی‌شود.
    $t         = $title !== '' ? h($title) : APP_NAME . ' — بازار تعویض هوشمند';
    $d         = $desc  ? h($desc)  : 'کالا و خدمات را مستقیم در سواَپین مبادله کنید — بازار تعویض هوشمند.';
    $url       = APP_URL;
    $canonical = h(seo_resolve_canonical($seo['canonical'] ?? null));
    $ogImage   = h($seo['og_image'] ?? LOGO_URL);
    $ogType    = h($seo['og_type'] ?? 'website');
    $requestHost = strtolower((string)preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    $robotsValue = $requestHost === 'staging.swaapin.ir'
        ? 'noindex, nofollow, noarchive'
        : ($seo['robots'] ?? 'index, follow');
    $robots    = h($robotsValue);
    $ogTitle   = h($seo['og_title'] ?? ($title ?: APP_NAME . ' — بازار تعویض هوشمند'));
    $favicon   = $url . '/src/img/logo.png';
    $appName    = h(APP_NAME);
    $creditUnit = h(CREDIT_UNIT);
    $csrf       = h(csrf_token());

    $keywords = '';
    if (!empty($seo['keywords'])) {
        $keywords = '<meta name="keywords" content="' . h($seo['keywords']) . '">' . "\n";
    }

    $jsonLd = '';
    if (!empty($seo['json_ld'])) {
        $blocks = $seo['json_ld'];
        if (isset($blocks['@context'])) {
            $blocks = [$blocks];
        }
        foreach ($blocks as $block) {
            if (!is_array($block) || $block === []) {
                continue;
            }
            $jsonLd .= '<script type="application/ld+json">'
                . json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . "</script>\n";
        }
    }

    $enableAnalytics = true;

    $requestUri = $_SERVER['REQUEST_URI'] ?? '';
    $bodyClass = '';
    if (!empty($seo['body_class'])) {
        $bodyClass = ' class="' . h((string)$seo['body_class']) . '"';
    }

    if (
        str_contains($requestUri, '/admin') ||
        str_contains($requestUri, '/dashboard') ||
        str_contains($requestUri, '/store') ||
        str_contains($requestUri, '/auth') ||
        str_contains($requestUri, '/profile') ||
        str_contains($requestUri, '/payment_callback')
    ) {
        $enableAnalytics = false;
    }

    $analytics = '';
    $gtm = '';
    $gtm_noscript = '';
    $clarity = '';

    if ($enableAnalytics) {

        $gtm_noscript = <<<NOSCRIPT
<!-- Google Tag Manager (noscript) -->
<noscript>
<iframe src="https://www.googletagmanager.com/ns.html?id=GTM-M9CJP9RT"
height="0"
width="0"
style="display:none;visibility:hidden"></iframe>
</noscript>
<!-- End Google Tag Manager (noscript) -->
NOSCRIPT;

        $gtm = <<<GTM
<!-- Google Tag Manager -->
<script>
(function(w,d,s,l,i){
w[l]=w[l]||[];
w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});
var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),
dl=l!='dataLayer'?'&l='+l:'';
j.async=true;
j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;
f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','GTM-M9CJP9RT');
</script>
<!-- End Google Tag Manager -->
GTM;


        $analytics = <<<GA

GA;

        $clarity = <<<CLARITY
<!-- Microsoft Clarity -->
<script type="text/javascript">
(function(c,l,a,r,i,t,y){
    c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
    t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
    y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
})(window, document, "clarity", "script", "zl87hdm6yw");
</script>
<!-- End Microsoft Clarity -->
CLARITY;
    }

    $fontsCssVer    = @filemtime(__DIR__ . '/../src/css/fonts.css') ?: time();
    $biCssVer       = @filemtime(__DIR__ . '/../src/vendor/bootstrap-icons/bootstrap-icons.css') ?: time();
    $mainCssVer     = @filemtime(__DIR__ . '/../src/css/main.css') ?: time();

    echo <<<HTML
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="{$csrf}">
<title>{$t}</title>
<meta name="description" content="{$d}">
<meta name="robots" content="{$robots}">
<meta name="app-url" content="{$url}">
<meta name="credit-unit" content="{$creditUnit}">
<link rel="canonical" href="{$canonical}">
<meta property="og:locale" content="fa_IR">
<meta property="og:site_name" content="{$appName}">
<meta property="og:title" content="{$ogTitle}">
<meta property="og:description" content="{$d}">
<meta property="og:url" content="{$canonical}">
<meta property="og:type" content="{$ogType}">
<meta property="og:image" content="{$ogImage}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{$ogTitle}">
<meta name="twitter:description" content="{$d}">
<meta name="twitter:image" content="{$ogImage}">
<meta name="theme-color" content="#0a2540">
{$keywords}{$jsonLd}
<link rel="preconnect" href="https://www.googletagmanager.com" crossorigin>
<link rel="dns-prefetch" href="https://www.google-analytics.com">
<link rel="preload" as="font" type="font/woff2" href="{$url}/src/fonts/iransans/fonts/woff2/IRANSansX-Medium.woff2" crossorigin>
<link rel="stylesheet" href="{$url}/src/css/fonts.css?v={$fontsCssVer}">
<link rel="stylesheet" href="{$url}/src/vendor/bootstrap-icons/bootstrap-icons.css?v={$biCssVer}">
<link rel="stylesheet" href="{$url}/src/css/main.css?v={$mainCssVer}">
<link rel="icon" type="image/svg+xml" href="{$url}/src/img/fav_icon/favicon.svg">
<link rel="icon" type="image/x-icon" href="{$url}/src/img/fav_icon/favicon.ico">
<link rel="icon" type="image/png" sizes="32x32" href="{$url}/src/img/fav_icon/web-app-manifest-512x512.png">
<link rel="icon" type="image/png" sizes="16x16" href="{$url}/src/img/fav_icon/web-app-manifest-192x192.png">
<link rel="apple-touch-icon" href="{$url}/src/img/fav_icon/apple-touch-icon.png">

{$gtm}
{$analytics}
{$clarity}
<script>
(function () {
  function detectPlatform() {
    var ua = (navigator.userAgent || '').toLowerCase();
    if (/iphone|ipad|ipod/.test(ua)) return 'ios';
    if (/mac/.test((navigator.platform || '').toLowerCase()) && 'ontouchend' in document) return 'ios';
    if (/ipad.*mac os x/.test(ua)) return 'ios';
    if (/android/.test(ua)) return 'android';
    return 'other';
  }
  var p = detectPlatform();
  var m = document.createElement('link');
  m.rel = 'manifest';
  m.crossOrigin = 'use-credentials';
  if (p === 'ios') m.href = '{$url}/src/img/fav_icon/site-ios.webmanifest';
  else if (p === 'android') m.href = '{$url}/src/img/fav_icon/site-android.webmanifest';
  else m.href = '{$url}/src/img/fav_icon/site.webmanifest';
  document.write(m.outerHTML);
  document.documentElement.setAttribute('data-swaapin-platform', p);
})();
</script>
</head>
<body{$bodyClass}>
{$gtm_noscript}


<a href="#main-content" class="skip-link">رفتن به محتوای اصلی</a>
HTML;
}

function render_navbar(?array $user = null): void {
    require_once __DIR__ . '/panel_nav.php';
    $url        = APP_URL;
    $logoUrl    = APP_URL . '/src/img/swapin-light-png.png';
    $appName    = APP_NAME;
    $creditUnit = h(CREDIT_UNIT);
    $unread     = 0;
    $pendOffers = 0;
    if ($user) {
        $pendOffers = (int)(DB::fetch(
            'SELECT COUNT(*) as c FROM trade_offers o JOIN listings l ON l.id = o.listing_id WHERE l.user_id = ? AND o.status = "pending"',
            [$user['id']]
        )['c'] ?? 0);
    }
    $notifTotal = $pendOffers;
    $notifClass = $notifTotal > 0 ? 'notif-dot' : '';
    $navAvatar  = $user ? avatar_html($user['avatar'] ?? null, (string)($user['name'] ?? ''), 'sm') : '';
    $loggedIn   = $user !== null;
    $GLOBALS['_nav_user'] = $user;

    $city      = clean($_GET['city']      ?? '');
    $search    = clean($_GET['q']         ?? '');

    // Build full hierarchical category tree for multi-level dropdown
    $_allCats = DB::fetchAll('SELECT * FROM categories WHERE is_active = 1 ORDER BY sort_order, name');
    $_byParent = [];
    foreach ($_allCats as $_c) {
        $_pid = (int)($_c['parent_id'] ?? 0);
        $_byParent[$_pid][] = $_c;
    }
    $_catMap = [];
    foreach ($_allCats as $_c) { $_catMap[(int)$_c['id']] = $_c; }
    $categories = $_byParent[0] ?? [];
    $currentCatSlug = $_GET['cat'] ?? '';
    $_renderCatLevel = function (array $nodes, int $depth, &$renderer) use (&$_byParent, $currentCatSlug): string {
        $html = '';
        foreach ($nodes as $cat) {
            $catId    = (int)$cat['id'];
            $catLabel = category_label($cat['slug'], $cat['name']);
            $catUrl   = category_url($cat['slug']);
            $isActive = $currentCatSlug === $cat['slug'] ? 'active' : '';
            $kids     = $_byParent[$catId] ?? [];
            $icon     = $depth === 0 ? '<i class="' . ($cat['icon'] ?? 'bi bi-collection') . '"></i> ' : '';
            if (empty($kids)) {
                $html .= "<a href=\"{$catUrl}\" class=\"dropdown-item {$isActive}\">{$icon}{$catLabel}</a>";
            } else {
                $childrenHtml = $renderer($kids, $depth + 1, $renderer);
                $chevron = '<i class="bi bi-chevron-left" style="font-size:.7rem;opacity:.6;margin-inline-start:auto"></i>';
                $html .= "<div class=\"dropdown-submenu\">";
                $html .= "<a href=\"{$catUrl}\" class=\"dropdown-item dropdown-item--parent {$isActive}\">{$icon}{$catLabel} {$chevron}</a>";
                $html .= "<div class=\"dropdown-menu dropdown-menu--sub\">{$childrenHtml}</div>";
                $html .= "</div>";
            }
        }
        return $html;
    };

    $navItems = [
        ['/trades', 'اتاق امن', 'bi-shield-lock', ''],
        // ['/about', 'درباره ما', 'bi-question-circle', ''],
        // ['/contact', 'تماس با ما', 'bi-envelope', ''],
    ];

    // نام مکان هدر باید با صفحهٔ جاری هماهنگ باشد. ابتدا پارامتر ?city= و در نبود آن
    // مسیر تمیز مکان (loc_slug) خوانده می‌شود؛ صفحهٔ کشور «همه شهرها» نمایش داده می‌شود.
    $cityLabel = '';
    if ($city === '' && !empty($_GET['loc_slug']) && function_exists('swaapin_location_by_slug')) {
        $navLocRow = swaapin_location_by_slug(clean((string) $_GET['loc_slug']));
        if ($navLocRow) {
            if ((string) ($navLocRow['level'] ?? '') === 'country') {
                $cityLabel = 'همه شهرها';
            } else {
                $city = (string) $navLocRow['name'];
            }
        }
    }
    if ($city === '') {
        $city = 'تهران';
    }

    $cityDisplay = $cityLabel !== '' ? $cityLabel : h($city);

    // جستجوی هدر (ساختار فاز ۲): مکان و دسته از مسیر تمیز گرفته می‌شود و پارامتر ?city=/?cat=
    // تولید نمی‌شود. اگر در صفحهٔ تمیز مکان/دسته باشیم، مقصد جستجو همان مسیر است تا «q» روی
    // URL تمیز دسته بماند (مثال: /iran/mobile-phones?q=…)؛ در غیر این صورت جستجوی سراسری.
    $navSearchAction = "{$url}/";
    $navLocSlug      = clean((string) ($_GET['loc_slug'] ?? ''));
    if ($navLocSlug !== '' && function_exists('swaapin_location_by_slug')) {
        $navLocRow = swaapin_location_by_slug($navLocSlug);
        if ($navLocRow) {
            $navSearchAction = rtrim(swaapin_location_url($navLocRow), '/');
            $navCatSlug      = clean((string) ($_GET['cat'] ?? ''));
            if ($navCatSlug !== '') { $navSearchAction .= '/' . rawurlencode($navCatSlug); }
            foreach (['brand', 'model', 'trim'] as $navNodeKey) {
                $navNodeVal = clean((string) ($_GET[$navNodeKey] ?? ''));
                if ($navNodeVal !== '') { $navSearchAction .= '/' . rawurlencode($navNodeVal); }
            }
            if (clean((string) ($_GET['used'] ?? '')) === '1') { $navSearchAction .= '/used'; }
            elseif (clean((string) ($_GET['new'] ?? '')) === '1') { $navSearchAction .= '/new'; }
        }
    }

    $cities_list = iran_provinces();
    $allCitiesActive = ($cityLabel === 'همه شهرها') ? 'active' : '';
    $allCitiesHref   = "{$url}/iran";
    $cityOptionsHtml = '';
    foreach ($cities_list as $c) {
        $cname = h($c);
        $active = ($cityLabel === '' && $city === $c) ? 'active' : '';
        // آدرس تمیز مکان (/{location}) به‌جای پارامتر ?city= تا صفحه‌ی استانی قابل ایندکس باشد.
        $provSlug = function_exists('swaapin_location_slug') ? swaapin_location_slug($c, 'province') : '';
        if ($provSlug === '' && function_exists('swaapin_location_by_name')) {
            // فال‌بک: اسلاگ از جدول مکان‌ها (بدون تولید پارامتر ?city=).
            $provRow  = swaapin_location_by_name($c, 'province');
            $provSlug = $provRow ? (string) ($provRow['slug'] ?? '') : '';
        }
        if ($provSlug === '') { continue; } // بدون اسلاگ معتبر، گزینه‌ی لینک‌دار ساخته نمی‌شود.
        $href = "{$url}/" . rawurlencode($provSlug);
        // گزینه‌ها باید کنترل انتخاب دسترس‌پذیر (button) باشند، نه لینک HTML؛ ناوبری با JS انجام می‌شود.
        // مسیر لینک‌دار قابل‌کراول مکان‌ها در فوتر سایت (render_footer) برقرار است.
        $cityOptionsHtml .= "<button type=\"button\" class=\"dropdown-item navbar-city-select__item {$active}\" data-href=\"{$href}\" data-city=\"{$cname}\">{$cname}</button>";
    }

    $contentPageNavLinks = content_page_nav_links_html();
    echo <<<HTML
<header class="site-header" role="banner">
<nav class="navbar" aria-label="ناوبری اصلی">
  <div class="navbar-top">
    <div class="navbar-inner navbar-top-inner">
      <button type="button" class="navbar-hamburger" id="nav-hamburger" aria-label="منو">
        <i class="bi bi-list"></i>
      </button>
      
      <div class="navbar-city-search-wrapper">
        <div class="navbar-city-select">
          <i class="bi bi-geo-alt navbar-city-select__icon"></i>
          <button type="button" class="navbar-city-select__btn" id="city-select-btn" aria-haspopup="true" aria-expanded="false" aria-controls="city-select-menu">
            <span class="navbar-city-select__label">{$cityDisplay}</span>
            <i class="bi bi-chevron-down navbar-city-select__chev"></i>
          </button>
          <div class="dropdown-menu navbar-city-select__menu" id="city-select-menu">
            <button type="button" class="dropdown-item navbar-city-select__item {$allCitiesActive}" data-href="{$allCitiesHref}" data-city="">همه شهرها</button>
            {$cityOptionsHtml}
          </div>
        </div>

        <form class="navbar-searchbar-form" action="{$navSearchAction}" method="get">
          <button type="submit" class="navbar-searchbar-form__submit" aria-label="جستجو">
            <i class="bi bi-search" aria-hidden="true"></i>
          </button>
          <input type="search" class="navbar-searchbar-form__input"
                 name="q" aria-label="جستجوی کالا" placeholder="دنبال چه کالایی می‌گردی؟"
                 value="{$search}">
        </form>
      </div>

      <a href="{$url}/" class="navbar-brand">
        <img src="{$logoUrl}" alt="{$appName}" class="brand-logo">
      </a>

      <div class="navbar-actions">
HTML;
    if ($loggedIn) {
        $credFmt = number_format((float)$user['credit_balance'], 0);
        echo <<<HTML
        <div class="dropdown hide-mobile">
          <button class="btn btn-ghost d-flex align-center gap-2" id="user-menu-btn">
            {$navAvatar}
            <span class="hide-mobile" style="font-size:.875rem;font-weight:600">{$credFmt} {$creditUnit}</span>
            <i class="bi bi-chevron-down" style="font-size:.75rem"></i>
          </button>
          <div class="dropdown-menu" id="user-menu">
HTML;
        foreach (panel_nav_items($user) as [$href, $label, $icon, $badge]) {
            echo "<a href=\"{$href}\" class=\"dropdown-item\"><i class=\"bi {$icon}\"></i> " . h($label) . "</a>";
        }
        echo <<<HTML
            <div class="dropdown-divider"></div>
HTML;
        $logoutCsrf = csrf_field();
        echo <<<HTML
            <form method="POST" action="{$url}/auth/logout" style="margin:0">
              {$logoutCsrf}
              <button type="submit" class="dropdown-item" style="color:var(--danger);width:100%;border:0;background:none;text-align:inherit;cursor:pointer;font:inherit">
                <i class="bi bi-box-arrow-right"></i> خروج
              </button>
            </form>
          </div>
        </div>
HTML;
        if (is_store_seller($user)) {
            echo <<<HTML
        <a href="{$url}/store" class="btn btn-outline hide-mobile">
          <i class="bi bi-shop"></i> فروشگاه
        </a>
HTML;
        }
        echo <<<HTML
        <button type="button" class="btn btn-ghost btn-icon navbar-notif-btn {$notifClass}" id="notif-bell-btn" title="اعلان‌ها" aria-label="اعلان‌ها">
          <i class="bi bi-bell"></i>
        </button>
        <a href="{$url}/listings/create" class="btn btn-accent hide-mobile">
          <i class="bi bi-plus"></i> ثبت آگهی
        </a>
HTML;
    } else {
        echo <<<HTML
        <a href="{$url}/auth/login" class="btn btn-ghost navbar-login-link hide-mobile">
          <i class="bi bi-person"></i> ورود / ثبت‌نام
        </a>
        <button type="button" class="btn btn-ghost btn-icon navbar-notif-btn {$notifClass}" id="notif-bell-btn" title="اعلان‌ها" aria-label="اعلان‌ها">
          <i class="bi bi-bell"></i>
        </button>
        <a href="{$url}/listings/create" class="btn btn-accent">
          <i class="bi bi-plus"></i> ثبت آگهی
        </a>
HTML;
    }
    echo <<<HTML
      </div>
    </div>
  </div>

  <div class="navbar-bottom hide-mobile">
    <div class="navbar-bottom-inner">
      <div class="navbar-nav navbar-bottom__primary">
        <div class="dropdown">
          <button class="navbar-nav__link" id="categories-dropdown-btn" style="border:none;background:none;cursor:pointer">
            <i class="bi bi-grid"></i> دسته‌بندی‌ها <i class="bi bi-chevron-down" style="font-size:.75rem"></i>
          </button>
          <div class="dropdown-menu categories-dropdown" id="categories-dropdown">
            <a href="{$url}/iran" class="dropdown-item"><i class="bi bi-grid"></i> همه</a>
HTML;
    echo $_renderCatLevel($categories, 0, $_renderCatLevel);
    echo <<<HTML
          </div>
        </div>

        <div class="dropdown">
          <button class="navbar-nav__link" id="shops-dropdown-btn" style="border:none;background:none;cursor:pointer">
            <i class="bi bi-shop"></i> فروشگاه‌ها
          </button>
          <div class="dropdown-menu" id="shops-dropdown">
            <a href="{$url}/shops" class="dropdown-item"><i class="bi bi-grid-fill"></i> همه فروشگاه‌ها</a>
            <a href="{$url}/shops/physical" class="dropdown-item"><i class="bi bi-building-check"></i> فروشگاه‌های حضوری</a>
            <a href="{$url}/shops/online" class="dropdown-item"><i class="bi bi-globe2"></i> فروشگاه‌های آنلاین</a>
          </div>
        </div>

HTML;
    if (swaapin_feature_enabled('clubs')) {
        echo <<<HTML
        <a href="{$url}/clubs" class="navbar-nav__link">
          <i class="bi bi-people"></i> کلاب‌
        </a>
HTML;
    }
    echo <<<HTML

        <div class="dropdown">
          <button class="navbar-nav__link navbar-nav__link--ai" id="ai-dropdown-btn" style="border:none;background:none;cursor:pointer">
            <i class="bi bi-stars"></i> دستیار هوشمند
          </button>
          <div class="dropdown-menu" id="ai-dropdown">
            <a href="{$url}/search/ai" class="dropdown-item"><i class="bi bi-search-heart"></i> جستجوی هوشمند</a>
            <a href="{$url}/ai/chat" class="dropdown-item"><i class="bi bi-chat-dots-fill"></i> چت با دستیار</a>
            <a href="{$url}/ai-assistant" class="dropdown-item"><i class="bi bi-info-circle-fill"></i> دستیار هوشمند چیست؟</a>
          </div>
        </div>
      </div>

      <div class="navbar-nav navbar-bottom__secondary">
        <div class="dropdown">
          <button class="navbar-nav__link" id="how-swapin-dropdown-btn" style="border:none;background:none;cursor:pointer">
            <i class="bi bi-question-circle"></i> سواَپین چگونه کار می‌کند <i class="bi bi-chevron-down" style="font-size:.75rem"></i>
          </button>
          <div class="dropdown-menu" id="how-swapin-dropdown">
            <a href="{$url}/how-swapin-works" class="dropdown-item"><i class="bi bi-diagram-3"></i>سواَپین چگونه کار می‌کند</a>
            <a href="{$url}/installment-swap" class="dropdown-item"><i class="bi bi-calendar-check"></i> مبادله قسطی</a>
          </div>
        </div>
HTML;
    foreach ($navItems as [$href, $label, $icon, $extraClass]) {
        $fullHref = str_starts_with($href, '/#') ? $url . $href : $url . $href;
        $cls = 'navbar-nav__link' . ($extraClass ? ' ' . $extraClass : '');
        echo "<a href=\"{$fullHref}\" class=\"{$cls}\"><i class=\"bi {$icon}\"></i> {$label}</a>";
    }
    if ($contentPageNavLinks !== '') {
        echo $contentPageNavLinks;
    }
    echo <<<HTML
      </div>
    </div>
  </div>
</nav>
</header>

<div class="mobile-nav-overlay" id="mobile-nav-overlay"></div>
<aside class="mobile-drawer" id="mobile-drawer">
  <div class="mobile-drawer__header">
    <strong>منو</strong>
    <button type="button" id="nav-hamburger-close" aria-label="بستن"><i class="bi bi-x-lg"></i></button>
  </div>
  <nav class="mobile-drawer__nav">
HTML;
    echo '<button type="button" class="mobile-drawer__link" id="mobile-search-link" aria-controls="search-modal" style="width:100%;min-height:44px;border:0;background:transparent;text-align:inherit;font:inherit;cursor:pointer"><i class="bi bi-search" aria-hidden="true"></i> جستجو در آگهی‌ها</button>';
    echo "<a href=\"{$url}/ai/chat\" class=\"mobile-drawer__link\"><i class=\"bi bi-chat-dots-fill\"></i> چت با دستیار AI</a>";
    echo "<a href=\"{$url}/ai-assistant\" class=\"mobile-drawer__link\"><i class=\"bi bi-info-circle-fill\"></i> دستیار هوشمند چیست؟</a>";
    echo "<div class=\"mobile-drawer__divider\"></div>";
    echo "<a href=\"{$url}/shops\" class=\"mobile-drawer__link\"><i class=\"bi bi-shop\"></i> فروشگاه‌ها</a>";
    if (swaapin_feature_enabled('clubs')) {
        echo "<a href=\"{$url}/clubs\" class=\"mobile-drawer__link\"><i class=\"bi bi-people\"></i> کلاب‌ها</a>";
    }
    echo "<div class=\"mobile-drawer__divider\"></div>";
    // echo "<a href=\"{$url}/#home-steps\" class=\"mobile-drawer__link\"><i class=\"bi bi-diagram-3\"></i> سواَپین چگونه کار می‌کند؟</a>";
    echo "<div class=\"mobile-drawer__group-title\"><i class=\"bi bi-question-circle\"></i> سواَپین چگونه کار می‌کند</div>";
    echo "<a href=\"{$url}/#home-steps\" class=\"mobile-drawer__link mobile-drawer__link--sub\"><i class=\"bi bi-diagram-3\"></i> مراحل معامله در سواَپین</a>";
    echo "<a href=\"{$url}/installment-swap\" class=\"mobile-drawer__link mobile-drawer__link--sub\"><i class=\"bi bi-calendar-check\"></i> مبادله قسطی</a>";
    echo "<div class=\"mobile-drawer__divider\"></div>";
    foreach ($navItems as [$href, $label, $icon, $extraClass]) {
        $fullHref = str_starts_with($href, '/#') ? $url . $href : $url . $href;
        echo "<a href=\"{$fullHref}\" class=\"mobile-drawer__link\"><i class=\"bi {$icon}\"></i> {$label}</a>";
    }
    if (!$loggedIn) {
        echo "<a href=\"{$url}/auth/login\" class=\"mobile-drawer__link\"><i class=\"bi bi-box-arrow-in-right\"></i> ورود / ثبت‌نام</a>";
    } else {
        echo "<div class=\"mobile-drawer__divider\"></div>";
        $logoutCsrf = csrf_field();
        echo <<<HTML
          <form method="POST" action="{$url}/auth/logout" style="margin:0">
            {$logoutCsrf}
            <button type="submit" class="mobile-drawer__link" style="color:var(--danger);width:100%;border:0;background:none;text-align:inherit;cursor:pointer;font:inherit">
              <i class="bi bi-box-arrow-right"></i> خروج
            </button>
          </form>
HTML;
    }
    echo <<<HTML
  </nav>
</aside>

<div id="toast-container"></div>
HTML;
    render_notifications_modal($user);
    render_search_modal();
}

function render_search_modal() {
    $url = APP_URL;
    $contentPageNavLinks = content_page_nav_links_html();
    $searchValue = isset($_GET['q']) ? h($_GET['q']) : '';
    echo <<<HTML
<div class="modal-overlay" id="search-modal" role="dialog" aria-modal="true" aria-labelledby="search-modal-title">
  <div class="modal-box search-modal-box">
    <div class="modal-header">
      <p id="search-modal-title" style="margin:0;font-size:1.0625rem;font-weight:700;color:var(--text-primary)"><i class="bi bi-search"></i> جستجوی آگهی‌ها</p>
      <button type="button" class="modal-close" id="search-modal-close" aria-label="بستن">&times;</button>
    </div>
    <div class="modal-body search-modal-body">
      <form id="search-modal-form" action="{$url}/" method="get">
        <div style="position:relative">
          <i class="bi bi-search" style="position:absolute;left:14px;top:50%;transform:translateY(-50%);color:var(--text-muted)" aria-hidden="true"></i>
          <input type="search" class="form-control" style="padding-left:40px;height:48px;font-size:1rem"
                 id="search-modal-input" name="q" aria-label="جستجوی کالا" placeholder="جستجوی کالا"
                 value="{$searchValue}" autocomplete="off" autofocus>
        </div>
        <button type="submit" class="btn btn-accent search-modal-submit"><i class="bi bi-search" aria-hidden="true"></i> جستجو</button>
      </form>
    </div>
  </div>
</div>
HTML;
}

function render_notifications_modal(?array $user = null): void {
    $url      = APP_URL;
    $loggedIn = $user !== null;
    echo <<<HTML
<div class="modal-overlay" id="notif-modal">
  <div class="modal-box notif-modal-box">
    <div class="modal-header">
      <p style="margin:0;font-size:1.0625rem;font-weight:700;color:var(--text-primary)"><i class="bi bi-bell"></i> اعلان‌ها</p>
      <button type="button" class="modal-close" id="notif-modal-close" aria-label="بستن">&times;</button>
    </div>
    <div class="modal-body notif-modal-body" id="notif-modal-body">
HTML;
    if (!$loggedIn) {
        echo <<<HTML
      <div class="notif-empty">
        <i class="bi bi-bell"></i>
        <p>برای مشاهده اعلان‌ها وارد حساب خود شوید.</p>
        <a href="{$url}/auth/login" class="btn btn-accent btn-sm">ورود / ثبت‌نام</a>
      </div>
HTML;
    } else {
        echo <<<HTML
      <div class="notif-loading" id="notif-loading" aria-live="polite" aria-busy="true">
HTML;
        require_once __DIR__ . '/skeleton.php';
        echo skeleton_notif_items(4);
        echo <<<HTML
      </div>
      <div id="notif-list" style="display:none"></div>
HTML;
    }
    echo <<<HTML
    </div>
HTML;
    if ($loggedIn) {
        echo <<<HTML
    <div class="modal-footer">
      <a href="{$url}/trades" class="btn btn-primary btn-sm">اتاق معامله</a>
    </div>
HTML;
    }
    echo <<<HTML
  </div>
</div>
HTML;
}

function render_mobile_bottom_nav(?array $user = null): void {
    $url      = APP_URL;
    $user     = $user ?? ($GLOBALS['_nav_user'] ?? null);
    $profile  = $user ? $url . '/my' : $url . '/auth/login';
    $trades   = $user ? $url . '/trades' : $url . '/auth/login';
    $aiChat   = $url . '/ai/chat';
    echo <<<HTML
<nav class="mobile-bottom-nav" aria-label="ناوبری موبایل">
  <a href="{$url}/" class="mobile-bottom-nav__item">
    <i class="bi bi-house"></i>
    <span>خانه</span>
  </a>
  <div class="mobile-bottom-nav__item mobile-bottom-nav__item--dropdown" id="mobile-ai-dropdown-wrapper">
    <button type="button" class="mobile-bottom-nav__btn" id="mobile-ai-dropdown-btn" aria-expanded="false" aria-controls="mobile-ai-submenu" onclick="toggleMobileAiDropdown()">
      <i class="bi bi-stars"></i>
      <span>دستیار هوشمند</span>
      <i class="bi bi-chevron-up mobile-ai-chevron"></i>
    </button>
    <div class="mobile-ai-submenu" id="mobile-ai-submenu" role="menu">
      <a href="{$url}/ai-assistant" class="mobile-ai-submenu__item" role="menuitem">
        <i class="bi bi-info-circle-fill"></i>
        <span>آشنایی با دستیار</span>
      </a>
      <a href="{$url}/search/ai" class="mobile-ai-submenu__item" role="menuitem">
        <i class="bi bi-search-heart"></i>
        <span>جستجوی هوشمند</span>
      </a>
      <a href="{$aiChat}" class="mobile-ai-submenu__item" role="menuitem">
        <i class="bi bi-chat-dots-fill"></i>
        <span>گفتگو با دستیار</span>
      </a>
    </div>
  </div>
  <a href="{$url}/listings/create" class="mobile-bottom-nav__item mobile-bottom-nav__item--fab" aria-label="ثبت کالا">
    <span class="mobile-bottom-nav__fab"><i class="bi bi-plus-lg"></i></span>
  </a>
  <a href="{$trades}" class="mobile-bottom-nav__item">
    <i class="bi bi-shield-lock"></i>
    <span>اتاق گفتگو</span>
  </a>
  <a href="{$profile}" class="mobile-bottom-nav__item">
    <i class="bi bi-person"></i>
    <span>پروفایل</span>
  </a>
</nav>
HTML;
}

/**
 * هشدار احتمالیِ استفاده از فیلترشکن/VPN.
 * تشخیص بر پایهٔ کشور خروجی کاربر انجام می‌شود (نه فقط منطقهٔ زمانی) تا کاربری که
 * داخل ایران است و فیلترشکن روشن کرده هم شناسایی شود:
 *   ۱) هدر CF-IPCountry کلودفلر (سمت سرور) — وقتی سایت پشت کلودفلر باشد.
 *   ۲) نتیجهٔ همین نشست (sessionStorage) — جلوگیری از استعلام تکراری در هر صفحه.
 *   ۳) استعلام سمت مرورگر از سرویس موقعیت جغرافیایی — پوشش محیط‌های بدون کلودفلر.
 *   ۴) منطقهٔ زمانی مرورگر — آخرین گزینه.
 * برای کاربرانی که در ایران و بدون فیلترشکن هستند هیچ پیامی نمایش داده نمی‌شود.
 */
function render_vpn_notice(): void {
    $cfCountry = preg_replace('/[^A-Z]/', '', strtoupper((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
    $serverCountry = (strlen((string)$cfCountry) === 2 && !in_array($cfCountry, ['XX', 'T1'], true)) ? $cfCountry : '';
    echo <<<HTML
<script>
(function () {
  var serverCountry = "{$serverCountry}";

  function isNonIran(code) {
    return !!code && code !== 'IR' && code !== 'XX' && code !== 'T1';
  }

  function show() {
    if (document.getElementById('vpn-notice')) return;
    var el = document.createElement('div');
    el.id = 'vpn-notice';
    el.setAttribute('role', 'alert');
    el.style.cssText = 'position:relative;z-index:60;display:flex;align-items:center;gap:10px;justify-content:center;padding:10px 44px 10px 16px;background:#fff4e5;color:#7a4b00;border-bottom:1px solid #ffcf8f;font-size:.9rem;line-height:1.8;direction:rtl;';
    el.innerHTML = '<i class="bi bi-shield-exclamation" style="font-size:1.05rem;flex-shrink:0"></i>'
      + '<span>برای نمایش دقیق‌تر آگهی‌های نزدیک به شما، لطفاً فیلترشکن(VPN) خود را خاموش کنید.</span>'
      + '<button type="button" aria-label="بستن" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);border:0;background:transparent;color:#7a4b00;font-size:1.25rem;line-height:1;cursor:pointer">&times;</button>';
    document.body.insertBefore(el, document.body.firstChild);
    var b = el.querySelector('button');
    if (b) b.addEventListener('click', function () { el.remove(); });
  }

  function remember(code) {
    if (/^[A-Z]{2}$/.test(code)) { try { sessionStorage.setItem('swaapin_vpn_country', code); } catch (e) {} }
  }

  function decide(code) {
    code = (code || '').toUpperCase();
    remember(code);
    if (isNonIran(code)) show();
  }

  // ۱) اگر سرور (کلودفلر) کشور را مشخص کرده باشد، همان مبنا است.
  if (serverCountry) { if (isNonIran(serverCountry)) show(); return; }

  // ۲) اگر در همین نشست قبلاً کشور غیرایران تشخیص داده شد، فوری نمایش بده.
  //    مقدار «IR» عمداً کوتاه‌قطع نمی‌شود تا روشن‌کردن VPN در همین نشست هم شناسایی شود.
  var cached = '';
  try { cached = sessionStorage.getItem('swaapin_vpn_country') || ''; } catch (e) {}
  if (isNonIran(cached)) { show(); }

  function timezoneFallback() {
    var tz = '';
    try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    if (tz && tz !== 'Asia/Tehran') show();
  }

  // ۳) استعلام سمت مرورگر روی اتصال خودِ کاربر (کاربر داخل ایران با فیلترشکن هم شناسایی می‌شود).
  //    چند منبع با CORS باز تا در صورت در‌دسترس‌نبودن یک منبع، بقیه پاسخ دهند.
  var sources = [
    { url: 'https://ipwho.is/', json: 'country_code' },
    { url: 'https://api.country.is/', json: 'country' },
    { url: 'https://get.geojs.io/v1/ip/country.json', json: 'country' }
  ];

  var answered = false;

  function trySource(i) {
    if (answered) { return; }
    if (i >= sources.length) { timezoneFallback(); return; }
    var s = sources[i];
    var done = false;
    function finish(code) {
      if (done || answered) { return; }
      done = true;
      code = (code || '').toUpperCase();
      if (/^[A-Z]{2}$/.test(code)) { answered = true; decide(code); } else { trySource(i + 1); }
    }
    try {
      fetch(s.url, { cache: 'no-store' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          var code = '';
          try { code = (j && j[s.json]) ? String(j[s.json]) : ''; } catch (e) {}
          finish(code);
        })
        .catch(function () { finish(''); });
    } catch (e) { finish(''); }
    setTimeout(function () { finish(''); }, 4000);
  }

  function run() { trySource(0); }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run);
  else run();
})();
</script>
HTML;
}

function render_footer(): void {
    $url      = APP_URL;
    $appName  = APP_NAME;
    $user     = $GLOBALS['_nav_user'] ?? null;
    render_mobile_bottom_nav($user);
    $contentPageFooterLinks = content_page_footer_links_html();

    echo <<<HTML
<footer class="site-footer site-footer--compact">
  <div class="site-footer--compact-child">
    <div class="site-footer__compact-row">
      <div class="site-footer__compact-col site-footer__compact-col--text">
        <p>سواَپین بستری امن و آسان برای معاوضه‌ی کالاها و خدمات در سراسر ایران</p>
      </div>
      <div class="site-footer__compact-col site-footer__compact-col--links">
        <a href="{$url}/app">دانلود اپلیکیشن</a>
        <span>|</span>
        <a href="{$url}/fraud-prevention">راهنمای امنیت</a>
        <span>|</span>
        <a href="{$url}/terms">قوانین و مقررات</a>
        <span>|</span>
        <a href="{$url}/privacy">حریم خصوصی</a>
      </div>
      <div class="site-footer__compact-col site-footer__compact-col--links site-footer__compact-col--links-left">
        <a href="{$url}/store/request">ثبت فروشگاه</a>
        <span>|</span>
        <a href="{$url}/auth/store-login">پنل فروشگاه</a>
      </div>
       <!-- <div class="site-footer__compact-col site-footer__compact-col--links site-footer__compact-col--links-left">
        <a href="#">معاوضه کالا به کالا</a>
        <span>|</span>
        <a href="#">معاوضه گوشی</a>
        <span>|</span>
        <a href="#">معاوضه خانه</a>
         <span>|</span>
        <a href="#">وسایل نقلیه</a>
      </div> -->
    </div>
    <p class="site-footer__compact-copy">
      2026 | تمامی حقوق این وبسایت متعلق به سواَپین می‌باشد.
    </p>
  </div>
  {$contentPageFooterLinks}
</footer>
HTML;
    render_support_widget($user);
    if ($user) {
        echo '<script defer src="' . $url . '/src/js/push-alerts.js?v=' . (@filemtime(__DIR__ . '/../src/js/push-alerts.js') ?: time()) . '"></script>';
    }
    $appJsVer = @filemtime(__DIR__ . '/../src/js/app.js') ?: time();
    $estimatePublicVer = @filemtime(__DIR__ . '/../src/js/estimate-public.js') ?: time();
    $pwaDetVer = @filemtime(__DIR__ . '/../src/js/pwa/platform-detector.js') ?: time();
    $pwaCoreVer = @filemtime(__DIR__ . '/../src/js/pwa/pwa-core.js') ?: time();
    $pwaAndroidVer = @filemtime(__DIR__ . '/../src/js/pwa/pwa-android.js') ?: time();
    $pwaIosVer = @filemtime(__DIR__ . '/../src/js/pwa/pwa-ios.js') ?: time();
    echo <<<HTML
<script defer src="{$url}/src/js/app.js?v={$appJsVer}"></script>
<script defer src="{$url}/src/js/estimate-public.js?v={$estimatePublicVer}"></script>
<script defer src="{$url}/src/js/pwa/platform-detector.js?v={$pwaDetVer}"></script>
<script defer src="{$url}/src/js/pwa/pwa-core.js?v={$pwaCoreVer}"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  if (!window.SwaapinPWA || !window.SwaapinPlatform) return;
  var platform = window.SwaapinPlatform.getPlatform();
  window.SwaapinPWA.init();
  if (platform === 'android') {
    var s = document.createElement('script');
    s.src = '{$url}/src/js/pwa/pwa-android.js?v={$pwaAndroidVer}';
    s.onload = function () { if (window.SwaapinPWAAndroid) window.SwaapinPWAAndroid.init(); };
    document.head.appendChild(s);
  } else if (platform === 'ios') {
    var s2 = document.createElement('script');
    s2.src = '{$url}/src/js/pwa/pwa-ios.js?v={$pwaIosVer}';
    s2.onload = function () { if (window.SwaapinPWAIos) window.SwaapinPWAIos.init(); };
    document.head.appendChild(s2);
  }
});
</script>
<script>
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.site-footer__toggle').forEach(function (button) {
      const group = button.closest('.footer-accordion');
      if (!group) return;

      const setState = function (expanded) {
        group.classList.toggle('is-open', expanded);
        button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      };

      setState(button.getAttribute('aria-expanded') === 'true');

      button.addEventListener('click', function () {
        const nextState = !group.classList.contains('is-open');
        setState(nextState);
      });
    });

    var cityBtn = document.getElementById('city-select-btn');
    var cityMenu = document.getElementById('city-select-menu');
    if (cityBtn && cityMenu) {
      var setCityMenu = function (open) {
        cityMenu.style.display = open ? 'block' : 'none';
        cityBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      };
      setCityMenu(false);
      cityBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        setCityMenu(cityMenu.style.display === 'none');
      });
      document.addEventListener('click', function () {
        setCityMenu(false);
      });
      // گزینه‌ها button هستند (بدون تگ a)؛ ناوبری با دادهٔ data-href انجام می‌شود.
      // کلیک با ماوس و فشردن Enter/Space روی دکمه هر دو رویداد click تولید می‌کنند.
      cityMenu.addEventListener('click', function (e) {
        e.stopPropagation();
        var item = e.target.closest('.navbar-city-select__item');
        if (item && item.getAttribute('data-href')) {
          window.location.href = item.getAttribute('data-href');
        }
      });
    }
  });
</script>
HTML;
    render_vpn_notice();
    behavior_render_client();
    echo "</body>\n</html>\n";
}

function render_listing_simple_footer(): void {
    $url      = APP_URL;
    $appName  = APP_NAME;
    $logoUrl  = $url . '/src/img/swapin-light-png.png';
    $user     = $GLOBALS['_nav_user'] ?? null;
    render_mobile_bottom_nav($user);

    $footerLinks = [
        [$url . '/',                   'صفحه اصلی',  'bi-house'],
        [$url . '/iran',               'آگهی‌ها',    'bi-grid'],
        [$url . '/shops',              'فروشگاه‌ها', 'bi-shop'],
        [$url . '/search/ai',          'دستیار AI',  'bi-stars'],
        [$url . '/trades',             'اتاق امن',   'bi-shield-lock'],
        [$url . '/about',              'درباره ما',  'bi-info-circle'],
        [$url . '/contact',            'تماس با ما', 'bi-envelope'],
    ];

    $linksHtml = '';
    foreach ($footerLinks as [$href, $label, $icon]) {
        $linksHtml .= '<a href="' . h($href) . '" class="listing-footer__link">'
                   .   '<i class="bi ' . $icon . '"></i> '
                   .   h($label)
                   . '</a>';
    }

    echo <<<HTML
<footer class="listing-footer">
  <div class="container listing-footer__inner">
    <a href="{$url}/" class="listing-footer__brand" aria-label="{$appName}">
      <img src="{$logoUrl}" alt="{$appName}" class="listing-footer__logo">
    </a>
    <nav class="listing-footer__nav" aria-label="لینک‌های فوتر">
      {$linksHtml}
    </nav>
    <div class="listing-footer__social" aria-label="شبکه‌های اجتماعی">
      <a href="https://www.instagram.com/swaapin_official" class="listing-footer__social-link" target="_blank" rel="noopener" aria-label="اینستاگرام"><i class="bi bi-instagram"></i></a>
      <a href="https://t.me/swaapin" class="listing-footer__social-link" target="_blank" rel="noopener" aria-label="تلگرام"><i class="bi bi-telegram"></i></a>
      <a href="#" class="listing-footer__social-link" target="_blank" rel="noopener" aria-label="توییتر"><i class="bi bi-twitter-x"></i></a>
      <a href="https://www.linkedin.com/company/swaapin" class="listing-footer__social-link" target="_blank" rel="noopener" aria-label="لینکدین"><i class="bi bi-linkedin"></i></a>
    </div>
  </div>
</footer>
HTML;

    render_support_widget($user);
    if ($user) {
        echo '<script defer src="' . $url . '/src/js/push-alerts.js?v=' . (@filemtime(__DIR__ . '/../src/js/push-alerts.js') ?: time()) . '"></script>';
    }
    $appJsVer = @filemtime(__DIR__ . '/../src/js/app.js') ?: time();
    $estimatePublicVer = @filemtime(__DIR__ . '/../src/js/estimate-public.js') ?: time();
    $pwaDetVer = @filemtime(__DIR__ . '/../src/js/pwa/platform-detector.js') ?: time();
    $pwaCoreVer = @filemtime(__DIR__ . '/../src/js/pwa/pwa-core.js') ?: time();
    $pwaAndroidVer = @filemtime(__DIR__ . '/../src/js/pwa/pwa-android.js') ?: time();
    $pwaIosVer = @filemtime(__DIR__ . '/../src/js/pwa/pwa-ios.js') ?: time();
    echo <<<HTML
<script defer src="{$url}/src/js/app.js?v={$appJsVer}"></script>
<script defer src="{$url}/src/js/estimate-public.js?v={$estimatePublicVer}"></script>
<script defer src="{$url}/src/js/pwa/platform-detector.js?v={$pwaDetVer}"></script>
<script defer src="{$url}/src/js/pwa/pwa-core.js?v={$pwaCoreVer}"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  if (!window.SwaapinPWA || !window.SwaapinPlatform) return;
  var platform = window.SwaapinPlatform.getPlatform();
  window.SwaapinPWA.init();
  if (platform === 'android') {
    var s = document.createElement('script');
    s.src = '{$url}/src/js/pwa/pwa-android.js?v={$pwaAndroidVer}';
    s.onload = function () { if (window.SwaapinPWAAndroid) window.SwaapinPWAAndroid.init(); };
    document.head.appendChild(s);
  } else if (platform === 'ios') {
    var s2 = document.createElement('script');
    s2.src = '{$url}/src/js/pwa/pwa-ios.js?v={$pwaIosVer}';
    s2.onload = function () { if (window.SwaapinPWAIos) window.SwaapinPWAIos.init(); };
    document.head.appendChild(s2);
  }
});
</script>
HTML;
    render_vpn_notice();
    behavior_render_client();
    echo "</body>\n</html>\n";
}

function render_full_page_modal(string $title, string $message, string $buttonText, string $buttonUrl, string $icon): void {
    render_head($title);
    render_navbar(auth_user());
    echo <<<HTML
    <div style="display: flex; align-items: center; justify-content: center; min-height: 70vh; text-align: center;">
        <div class="card" style="max-width: 450px; padding: 2rem;">
            <div class="card-body">
                <i class="bi {$icon}" style="font-size: 3rem; color: var(--primary); margin-bottom: 1rem; display: block;"></i>
                <h2 style="margin-bottom: 1rem;">{$title}</h2>
                <p style="color: var(--text-secondary); margin-bottom: 2rem;">{$message}</p>
                <a href="{$buttonUrl}" class="btn btn-primary btn-lg">{$buttonText}</a>
            </div>
        </div>
    </div>
HTML;
    render_footer();
    exit;
}

function render_support_widget(?array $user = null): void {
    $url    = APP_URL;
    $csrf   = h(csrf_token());
    $name   = $user ? h(trim((string)($user['name'] ?? ''))) : '';

    $supQuestions = [
        'چطور در سواَپین ثبت‌نام کنم؟',
        'چطور کالایم را برای معاوضه ثبت کنم؟',
        'معاوضه در سواَپین چطور انجام می‌شود؟',
    ];
    $qHtml = '';
    foreach ($supQuestions as $q) {
        $qe = h($q);
        $qHtml .= "<button type=\"button\" class=\"support-chat__qbtn\" data-topic=\"{$qe}\">{$qe}</button>";
    }

    echo <<<HTML
<div class="support-widget" id="support-widget" data-user-name="{$name}">
  <button type="button" class="support-widget__toggle" id="support-widget-toggle" aria-label="پشتیبانی" aria-expanded="false">
    <i class="bi bi-headset"></i>
  </button>
  <div class="support-chat" id="support-chat" hidden>
    <div class="support-chat__header">
      <button type="button" class="support-chat__close" id="support-chat-close" aria-label="بستن">
        <i class="bi bi-x-lg"></i>
      </button>
      <div class="support-chat__head-info">
        <span class="support-chat__title">پشتیبانی سواَپین</span>
        <span class="support-chat__subtitle">سلام! برای شروع، نام خود را وارد کنید</span>
      </div>
      <div class="support-chat__head-avatars">
        <div class="support-chat__head-avatar"><i class="bi bi-headset"></i></div>
        <div class="support-chat__head-avatar"><i class="bi bi-person-badge"></i></div>
      </div>
    </div>

    <div class="support-chat__body" id="support-chat-body">
      <input type="hidden" name="_csrf" value="{$csrf}">

      <!-- نمای فرم (مشابه عکس) -->
      <div class="support-chat__form-view" id="support-chat-form-view">
        <div class="support-chat__msg support-chat__msg--ai">
          <div class="support-chat__bubble">
            <p class="support-chat__lead">چگونه می‌توانیم کمکتان کنیم؟</p>
            <div class="support-chat__qbuttons">{$qHtml}</div>
          </div>
        </div>

        <div class="support-chat__msg support-chat__msg--ai">
          <div class="support-chat__bubble">
            <p>کاربر گرامی ؛ ساعت پاسخ دهی به سوالات و پیگیری مسائل شما در گفتگوی آنلاین از ساعت ۹ تا ۲۱ می‌باشد.</p>
          </div>
        </div>

        <div class="support-chat__msg support-chat__msg--ai">
          <div class="support-chat__bubble support-chat__bubble--form">
            <p class="support-chat__lead">برای شروع گفتگو لطفا فرم زیر را تکمیل کنید</p>
            <form id="support-chat-start-form" novalidate>
              <input type="hidden" name="topic" id="support-chat-topic" value="">
              <div class="support-chat__field">
                <input type="text" id="support-chat-name" name="name" class="support-chat__line-input" placeholder="نام و نام خانوادگی" autocomplete="name" required>
              </div>
              <div class="support-chat__field">
                <input type="tel" id="support-chat-phone" name="phone" class="support-chat__line-input" placeholder="تلفن همراه" autocomplete="tel" maxlength="11" required>
              </div>
              <button type="submit" class="support-chat__start-btn" id="support-chat-start-btn">شروع</button>
            </form>
          </div>
        </div>
      </div>

      <!-- نمای گفتگو -->
      <div class="support-chat__messages" id="support-chat-messages" hidden></div>
    </div>

    <div class="support-chat__form" id="support-chat-form" hidden>
      <div class="support-chat__composer" id="support-chat-composer">
        <input type="text" class="support-chat__input" id="support-chat-msg" placeholder="یا پیام خود را بنویسید…" autocomplete="off">
        <button type="button" class="support-chat__send" id="support-chat-send" aria-label="ارسال">
          <i class="bi bi-send-fill"></i>
        </button>
      </div>
    </div>
  </div>
</div>
HTML;
}

function render_categories_strip(?int $active = null): void {
    $cats = DB::fetchAll('SELECT * FROM categories WHERE (parent_id IS NULL OR parent_id = 0) AND is_active = 1 ORDER BY sort_order');
    echo '<div class="category-strip">';
    $cls  = $active === null ? ' active' : '';
    $categoryImages = [
        'real-estate' => APP_URL . '/src/img/category/real-estate.png',
        'vehicles' => APP_URL . '/src/img/category/vehicles.png',
        'electronics' => APP_URL . '/src/img/category/electronic-devices.png',
        'home-kitchen' => APP_URL . '/src/img/category/home-kitchen.png',
        'personal-items' => APP_URL . '/src/img/category/personal.png',
        'leisure-hobbies' => APP_URL . '/src/img/category/leisure-hobbies.png',
        'tools-equipment' => APP_URL . '/src/img/category/tools-materials-equipment.png',
        'jobs-services' => APP_URL . '/src/img/category/jobs.png',
    ];

    echo "<a href='" . APP_URL . "/iran' class='cat-pill{$cls}'><div class='cat-pill__icon'><i class='bi bi-grid'></i></div><span class='cat-pill__label'>همه</span></a>";
    foreach ($cats as $c) {
        $cls = $active == $c['id'] ? ' active' : '';
        $catUrl = category_url($c['slug']);
        $imageHtml = '';
        if (isset($categoryImages[$c['slug']])) {
            $imageHtml = "<img src='{$categoryImages[$c['slug']]}' alt='" . h($c['name']) . "' />";
        } else {
            $imageHtml = "<i class='{$c['icon']}'></i>";
        }
        echo "<a href='{$catUrl}' class='cat-pill{$cls}'><div class='cat-pill__icon'>{$imageHtml}</div><span class='cat-pill__label'>" . category_label($c['slug'], $c['name']) . "</span></a>";
    }
    echo '</div>';
}
