<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/geo.php';
require_once __DIR__ . '/../includes/iso.php';
require_once __DIR__ . '/../includes/ai_moderation.php';

$user = auth_user();
$isGuest = !$user;
$isStoreSeller = $user ? is_store_seller($user) : false;
// حالت فروشگاهی فقط از پنل فروشگاه (/store) فعال می‌شود؛ ورود مستقیم به /listings/create = آگهی شخصی
$storeMode = $isStoreSeller && (($_GET['as'] ?? '') === 'store');
$listingProviderType = $isStoreSeller ? user_provider_type($user) : 'normal_store';

if ($user && ($listingErr = kyc_check_listing_action($user))) {
    render_full_page_modal(
        'تکمیل پروفایل لازم است',
        $listingErr,
        'رفتن به پروفایل',
        APP_URL . '/profile/edit',
        'bi-person-fill'
    );
}

// سقف آگهی‌های فعال: کاربران رایگان تا ۲۰ آگهی و مشترکین تا سقف پلن
if ($user && !can_create_listing($user)) {
    $limit     = get_listing_limit($user);
    $activeSub = get_active_subscription($user);
    $limitMsg  = $activeSub
        ? 'شما به سقف ' . fmt_num($limit) . ' آگهی فعال پلن «' . h($activeSub['name']) . '» رسیده‌اید. برای ثبت آگهی بیشتر، یکی از آگهی‌های فعال خود را ببندید یا پلن بالاتری تهیه کنید.'
        : 'شما به سقف ' . fmt_num($limit) . ' آگهی رایگان رسیده‌اید. برای ثبت آگهی جدید، یکی از آگهی‌های فعال خود را ببندید یا یکی از پلن‌های اشتراک را تهیه کنید.';
    render_full_page_modal(
        'سقف آگهی‌های فعال شما تکمیل شده',
        $limitMsg,
        'مشاهده پلن‌های اشتراک',
        APP_URL . '/subscription',
        'bi-gem'
    );
}

$errors = [];
$vals = [
    'title'           => '',
    'description'     => '',
    'category_id'     => 0,
    'subcategory_id'  => 0,
    'condition'       => 'good',
    'city'            => '',
    'latitude'        => '',
    'longitude'       => '',
    'neighborhood'    => '',
    'want_category_id' => 0,
    'want_description' => '',
    'custom_value'    => 0,
    'estimated_value' => 0,
    'sell_price'      => 0,
    'listing_mode'    => '',
    'deal_type'       => 'swap',
];

// بدون مقدار ساختگی: تا زمانی که تخمین واقعی (موتور/دستیار) دریافت شود، خالی می‌ماند.
$suggestedValue = (int)($_POST['suggested_value'] ?? 0);

// کلاب مبدأ (ثبت آگهی از داخل کلاب): پس از انتشار، آگهی به کلاب متصل و بازگشت داده می‌شود
$attachClub = (int)($_POST['attach_club'] ?? $_GET['club'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (isset($_GET['prefill_title'])) {
        $vals['title'] = clean($_GET['prefill_title']);
    }
    if (isset($_GET['prefill_desc'])) {
        $vals['description'] = clean($_GET['prefill_desc']);
    }
    if (isset($_GET['prefill_cat'])) {
        $vals['category_id'] = (int)$_GET['prefill_cat'];
    }
    if (isset($_GET['prefill_sub'])) {
        $vals['subcategory_id'] = (int)$_GET['prefill_sub'];
    }
    if (isset($_GET['prefill_cond'])) {
        $allowedCond = ['new', 'like_new', 'good', 'fair', 'poor'];
        $prefillCond = clean($_GET['prefill_cond']);
        if (in_array($prefillCond, $allowedCond, true)) {
            $vals['condition'] = $prefillCond;
        }
    }
    if (isset($_GET['prefill_value'])) {
        $suggestedValue = max(0, (int)$_GET['prefill_value']);
        $vals['estimated_value'] = $suggestedValue;
    }
}

// Category data
$categories = DB::fetchAll(
    'SELECT c.*, p.name AS parent_name FROM categories c
     LEFT JOIN categories p ON p.id = c.parent_id
     WHERE c.is_active = 1 ORDER BY COALESCE(p.sort_order,c.sort_order), c.sort_order'
);

// Exchange categories for step 4 — از همان درخت واحد دسته‌بندی‌ها (سند — بخش ۱۳)
$exchangeCategories = [];
try {
    swaapin_ensure_category_tree();
} catch (Throwable $e) {
    swapin_debug_log('create_exchange_tree_skip', ['msg' => $e->getMessage()]);
}
$catTreeRows  = DB::fetchAll('SELECT id, name, slug, parent_id, icon FROM categories WHERE is_active = 1 ORDER BY sort_order, id');
$catTreeByPar = [];
foreach ($catTreeRows as $r) {
    $catTreeByPar[(int)($r['parent_id'] ?? 0)][] = $r;
}
foreach ($catTreeByPar[0] ?? [] as $topRow) {
    foreach ($catTreeByPar[(int)$topRow['id']] ?? [] as $l2Row) {
        $icon = trim((string)($l2Row['icon'] ?? ''));
        if ($icon === '') {
            $icon = trim((string)($topRow['icon'] ?? ''));
        }
        $exchangeCategories[] = [
            'name' => category_label((string)$l2Row['slug'], (string)$l2Row['name']),
            'icon' => 'bi ' . preg_replace('/^bi\s+/', '', $icon !== '' ? $icon : 'bi-collection'),
        ];
    }
}

// زیردسته‌ها به‌ازای هر دسته‌ی ریشه (برای انتخابگر زیردسته در ویزارد)
$subcatMap = [];
foreach ($catTreeByPar[0] ?? [] as $topRow) {
    $rootId = (int)$topRow['id'];
    foreach ($catTreeByPar[$rootId] ?? [] as $childRow) {
        $subcatMap[$rootId][] = [
            'id'   => (int)$childRow['id'],
            'slug' => (string)$childRow['slug'],
            'name' => category_label((string)$childRow['slug'], (string)$childRow['name']),
        ];
    }
}

// Required fields must be known before the asynchronous suggestions arrive.
$brandCategories = swaapin_catalog_table_exists() ? array_map('intval', array_column(DB::fetchAll(
    "SELECT DISTINCT category_id FROM catalog_nodes WHERE level='brand' AND parent_id=0 AND is_active=1"
), 'category_id')) : [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();

    // مهمان اجازه انتشار ندارد؛ پس از ورود دوباره تلاش می‌کند
    if (!$user) {
        header('Location: ' . APP_URL . '/auth/login?redirect=' . urlencode('/listings/create'));
        exit;
    }
    
    $vals = [
        'title'           => clean($_POST['title']           ?? ''),
        'description'     => mask_contact_numbers(clean($_POST['description'] ?? '')),
        'category_id'     => (int)($_POST['category_id']     ?? 0),
        'subcategory_id'  => (int)($_POST['subcategory_id']  ?? 0),
        'condition'       => clean($_POST['condition']       ?? 'good'),
        'city'            => clean($_POST['city']            ?? ''),
        'latitude'        => clean($_POST['latitude']        ?? ''),
        'longitude'       => clean($_POST['longitude']       ?? ''),
        'neighborhood'    => clean($_POST['neighborhood']    ?? ''),
        'want_category_id' => (int)($_POST['want_category_id'] ?? 0),
        'want_description' => clean($_POST['want_description'] ?? ''),
        'custom_value'    => (int)($_POST['custom_value']    ?? 0),
        'estimated_value' => 0,
        'sell_price'      => max(0, min((float)($_POST['sell_price']    ?? 0), 99999999999999.00)),
        'listing_mode'    => clean($_POST['listing_mode'] ?? ''),
        'deal_type'       => clean($_POST['deal_type'] ?? ($_POST['listing_mode'] ?? 'swap')),
    ];
    $suggestedValue = (int)($_POST['suggested_value'] ?? $suggestedValue);
    $vals['estimated_value'] = $vals['custom_value'] > 0 ? $vals['custom_value'] : $suggestedValue;
    $vals['estimated_value'] = max(0, min((float)$vals['estimated_value'], 999999999999.99));

    if ($storeMode) {
        $vals['listing_mode'] = 'both';
    }
    if (!$storeMode && !in_array($vals['listing_mode'], ['sell', 'both'], true)) {
        $vals['sell_price'] = 0;
    }

    // Validation
    $errors = [];
    if (mb_strlen($vals['title']) < 5) $errors['title'] = 'عنوان باید حداقل ۵ کاراکتر باشد';
    if (mb_strlen($vals['title']) > 200) $errors['title'] = 'عنوان باید کمتر از ۲۰۰ کاراکتر باشد';
    if (!$vals['category_id']) $errors['category_id'] = 'لطفا دسته‌بندی را انتخاب کنید';
    if ($vals['category_id'] && !wizard_validate_root_category_id($vals['category_id'])) $errors['category_id'] = 'دسته‌بندی انتخاب‌شده نامعتبر است';
    if (!$vals['subcategory_id']) {
        $errors['subcategory_id'] = 'لطفاً زیردسته را انتخاب کنید';
    } elseif (!wizard_validate_subcategory_id($vals['subcategory_id'], (int)$vals['category_id'])) {
        $errors['subcategory_id'] = 'زیردسته انتخاب‌شده نامعتبر است';
    }
    if (mb_strlen($vals['description']) < 20) $errors['description'] = 'توضیحات باید حداقل ۲۰ کاراکتر باشد';
    if (!$storeMode && !in_array($vals['listing_mode'], ['swap', 'sell', 'both'], true)) {
        $errors['listing_mode'] = 'نوع معامله را انتخاب کنید';
    }
    if (empty($vals['deal_type']) || !in_array($vals['deal_type'], ['swap', 'sell', 'both'], true)) {
        $errors['deal_type'] = 'انتخاب نوع معامله (deal_type) الزامی است';
    }
    if ($storeMode && $vals['sell_price'] <= 0)
        $errors['sell_price'] = 'قیمت فروش برای فروشگاه‌ها الزامی است.';
    if (!$storeMode && in_array($vals['listing_mode'], ['sell', 'both'], true) && $vals['sell_price'] <= 0)
        $errors['sell_price'] = 'برای آگهی فروش، وارد کردن قیمت فروش الزامی است.';

    if (in_array((int)$vals['category_id'], $brandCategories, true)
        && (trim((string)($_POST['catalog_brand'] ?? '')) === '' || trim((string)($_POST['catalog_model'] ?? '')) === '')) {
        $errors['catalog'] = 'برند و مدل را وارد کنید.';
    }
    if (empty($errors['subcategory_id'])) {
        foreach (category_detail_fields(swaapin_category_slug_by_id((int)$vals['subcategory_id'])) as $field) {
            if (empty($field['required'])) continue;
            $value = trim((string)($_POST['cf_' . $field['key']] ?? ''));
            if ($value === '' || (($field['column'] ?? '') === 'condition' && !isset($field['options'][$value]))) {
                $errors['details'] = 'مشخصات الزامی کالا را کامل کنید.';
            }
        }
    }

    $location = listing_location_from_request($vals);
    foreach (validate_listing_location($location) as $field => $msg) {
        $errors[$field] = $msg;
    }
    $vals = array_merge($vals, $location);

    if (empty($errors)) {
        $hasImageUpload = false;
        if (!empty($_FILES['images']['name']) && is_array($_FILES['images']['name'])) {
            foreach ($_FILES['images']['name'] as $i => $name) {
                if ($name && ($_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $hasImageUpload = true;
                    break;
                }
            }
        }
        if (!$hasImageUpload) {
            $errors['images'] = 'حداقل یک تصویر الزامی است.';
        }
    }

    if (empty($errors)) {
        // Insert listing
        $listingAttrs = listing_attrs_from_input($listingProviderType, $_POST);
        // برند/مدل/تیپ انتخاب‌شده از فهرست (سند معماری سئو — بخش ۱ و ۲)
        $catalogSel   = swaapin_catalog_selection_from_input((int) $vals['category_id'], $_POST);
        $listingAttrs = array_merge($listingAttrs, $catalogSel['attrs']);
        // جزئیات اختصاصی زیردسته (گام «جزئیات آگهی»)
        $subSlug   = swaapin_category_slug_by_id((int)$vals['subcategory_id']);
        $detail    = category_detail_attrs_from_input($subSlug, $_POST);
        $listingAttrs = array_merge($listingAttrs, $detail['attrs']);
        if ($detail['condition'] !== null) {
            $vals['condition'] = $detail['condition'];
        }
        $listingId = DB::insert('listings', array_merge([
            'user_id'          => $user['id'],
            'category_id'      => $vals['category_id'],
            'subcategory_id'   => $vals['subcategory_id'] ?: null,
            'want_category_id' => $vals['want_category_id'] ?: null,
            'title'            => $vals['title'],
            'description'      => $vals['description'],
            'condition'        => $vals['condition'],
            'estimated_value'  => $vals['estimated_value'] ?: 0,
            'want_in_return'   => $vals['want_description'] ?: '',
            'want_type'        => 'any',
            'listing_mode'     => $vals['listing_mode'],
            'deal_type'        => $vals['deal_type'],
            'sell_price'       => $vals['sell_price'],
            'needs_inspection' => 0,
            'city'             => $vals['city'] ?: null,
            'status'           => 'active',
            // آگهی‌ای که خودِ ادمین ثبت می‌کند بلافاصله منتشر می‌شود و نیازی به بازبینی ندارد.
            'review_status'    => is_admin_user($user) ? 'approved' : 'pending',
        ], listing_location_db_payload($location), listing_attrs_db_payload($listingAttrs), swaapin_catalog_columns_payload($catalogSel)));
        if (is_admin_user($user)) {
            listing_ensure_published_at((int)$listingId);
        }

        // Handle image uploads
        $uploadedImages = 0;
        if (!empty($_FILES['images']['name'][0])) {
            foreach ($_FILES['images']['tmp_name'] as $i => $tmp) {
                if ($uploadedImages >= MAX_IMAGES) break;
                if (empty($tmp) || ($_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                $file = [
                    'name'     => $_FILES['images']['name'][$i],
                    'tmp_name' => $tmp,
                    'error'    => $_FILES['images']['error'][$i],
                    'size'     => $_FILES['images']['size'][$i],
                ];
                $filename = upload_image($file, 'listing');
                if ($filename) {
                    DB::insert('listing_images', [
                        'listing_id' => $listingId,
                        'filename'   => $filename,
                        'is_primary' => $uploadedImages === 0 ? 1 : 0,
                        'sort_order' => $uploadedImages,
                    ]);
                    $uploadedImages++;
                }
            }
        }

        if ($uploadedImages === 0) {
            DB::query('DELETE FROM listings WHERE id = ? AND user_id = ?', [$listingId, $user['id']]);
            $errors['images'] = 'آپلود تصاویر ناموفق بود. لطفاً دوباره تلاش کنید. اگر مشکل ادامه داشت، با پشتیبانی تماس بگیرید.';
        } else {
            require_once __DIR__ . '/../includes/behavior.php';
            behavior_record_business_event('listing_create', (int)$user['id'], 'listing', (int)$listingId, [
                'category_id' => (int)$vals['category_id'],
            ]);
            // Clear cache
            ai_match_clear_cache((int)$user['id']);

            // Process ISO reverse matches + SMS notifications (best-effort, never block flow)
            try {
                if (function_exists('iso_process_new_listing_matches')) {
                    iso_process_new_listing_matches((int)$listingId);
                }
            } catch (Throwable) {
            }

            // AI Moderation (always best-effort — never block user flow)
            // آگهی‌های ادمین مستقیم منتشر می‌شوند؛ بازبینی خودکار نباید آن‌ها را رد کند.
            if (!is_admin_user($user)) {
                try {
                    if (function_exists('ai_mod_review_listing')) {
                        ai_mod_review_listing((int)$listingId);
                    }
                } catch (Throwable $e) {
                    swapin_debug_log('ai-moderation-create-failed', [
                        'listing_id' => $listingId,
                        'err'        => $e->getMessage(),
                    ]);
                }
            }

            // اطلاع‌رسانی به مدیران (پیامک) — best-effort
            try {
                if (function_exists('notify_admin_event')) {
                    $catRow = DB::fetch('SELECT name FROM categories WHERE id = ?', [(int) $vals['category_id']]);
                    notify_admin_event('new_listing', [
                        'title'    => (string) $vals['title'],
                        'category' => (string) ($catRow['name'] ?? ''),
                        'city'     => (string) ($vals['city'] ?? ''),
                        'user'     => (string) ($user['name'] ?? ''),
                        'link'     => listing_url((int) $listingId, (string) $vals['title']),
                    ]);
                }
            } catch (Throwable) {
            }

            // اتصال آگهی به کلاب مبدأ (ثبت آگهی از داخل کلاب)
            if ($attachClub > 0) {
                try {
                    require_once __DIR__ . '/../includes/clubs.php';
                    if (function_exists('clubs_attach_listing')) {
                        clubs_attach_listing($attachClub, (int)$user['id'], (int)$listingId);
                    }
                } catch (Throwable $e) {
                    swapin_debug_log('listing-attach-club-failed', ['msg' => $e->getMessage(), 'club' => $attachClub]);
                }
            }

            // Redirect to success page
            header('Location: ' . APP_URL . '/listings/success?id=' . $listingId . ($attachClub > 0 ? '&club=' . $attachClub : ''));
            exit;
        }
    }
}

render_head('ثبت آگهی جدید', '', ['body_class' => 'page-listing-wizard']);
render_navbar($user);

// تعیین هدف آگهی برای نمایش اولیه (فروشگاه‌ها در پنل خود همیشه «فروش یا معاوضه»)
$dealType = in_array(($vals['deal_type'] ?? 'swap'), ['swap', 'sell', 'both'], true) ? $vals['deal_type'] : 'swap';
if ($storeMode) {
    $dealType = 'both';
}
?>

<div class="wizard-page listing-create-page" data-current-step="1">
  <!-- Stepper Header -->
  <div class="wizard-header">
    <div class="wizard-container" style="padding: var(--wizard-gap) var(--wizard-gap);">
      <div class="stepper">
        <div class="stepper-progress" id="stepper-progress"></div>
        <?php 
        $stepLabels = [
          1 => 'هدف آگهی',
          2 => 'اطلاعات آگهی',
          3 => 'جزئیات آگهی',
          4 => 'جزئیات معامله',
          5 => 'بررسی نهایی',
        ];
        for ($i = 1; $i <= 5; $i++): ?>
          <div class="stepper-step" data-step="<?= $i ?>" id="step-<?= $i ?>-indicator">
            <div class="stepper-circle">
              <i class="bi bi-check-lg" style="display: none;"></i>
            </div>
            <div class="stepper-label"><?= $stepLabels[$i] ?></div>
          </div>
        <?php endfor; ?>
      </div>
    </div>
  </div>

  <div class="wizard-container">
    <?php if (!empty($errors['images'])): ?>
    <div class="wizard-alert wizard-alert--error">
      <i class="bi bi-exclamation-circle"></i> <?= h($errors['images']) ?>
    </div>
    <?php elseif (!empty($errors)): ?>
    <div class="wizard-alert wizard-alert--error">
      <i class="bi bi-exclamation-circle"></i> <?= h((string)reset($errors)) ?>
    </div>
    <?php endif; ?>

    <!-- Step Content Card -->
    <div class="wizard-card">
      <form method="POST" id="wizard-form" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="attach_club" value="<?= (int)$attachClub ?>">

        <!-- File input always in form root (not inside hidden steps) -->
        <input type="file" id="wz-images" name="images[]" multiple accept="image/jpeg,image/png,image/webp"
               class="wizard-file-input" tabindex="-1" aria-hidden="true">

        <!-- Step 1: هدف آگهی -->
        <div class="wizard-step" data-step="1" id="step-1">
          <h2 class="wizard-step-title">می‌خوای با کالای خودت چه کاری انجام بدی؟</h2>
          <p class="wizard-step-subtitle">
            <?= $storeMode ? 'فروشگاه‌ها همیشه هم برای معاوضه و هم برای فروش نقدی آگهی ثبت می‌کنند.' : 'با انتخاب هدف آگهی، مراحل بعدی بر اساس انتخاب شما تنظیم می‌شود.' ?>
          </p>

          <div class="listing-mode-switch">
            <?php if (!$storeMode): ?>
            <label class="listing-mode-option">
              <input type="radio" name="deal_type" value="sell" id="deal-type-sell" <?= $dealType === 'sell' ? 'checked' : '' ?>>
              <span class="listing-mode-option__inner">
                <i class="bi bi-tag-fill"></i>
                <span class="listing-mode-option__copy">
                  <strong>فروش</strong>
                  <small>دریافت پول در ازای کالا</small>
                </span>
                <span class="listing-mode-option__radio" aria-hidden="true"></span>
              </span>
            </label>
            <label class="listing-mode-option">
              <input type="radio" name="deal_type" value="swap" id="deal-type-swap" <?= $dealType === 'swap' ? 'checked' : '' ?>>
              <span class="listing-mode-option__inner">
                <i class="bi bi-arrow-left-right"></i>
                <span class="listing-mode-option__copy">
                  <strong>معاوضه</strong>
                  <small>دریافت کالای دیگر</small>
                </span>
                <span class="listing-mode-option__radio" aria-hidden="true"></span>
              </span>
            </label>
            <?php endif; ?>
            <label class="listing-mode-option">
              <input type="radio" name="deal_type" value="both" id="deal-type-both" <?= $dealType === 'both' ? 'checked' : '' ?>>
              <span class="listing-mode-option__inner">
                <i class="bi bi-tags-fill"></i>
                <span class="listing-mode-option__copy">
                  <strong>فروش یا معاوضه</strong>
                  <small>هر دو پیشنهاد قابل قبول است</small>
                </span>
                <span class="listing-mode-option__radio" aria-hidden="true"></span>
              </span>
            </label>
          </div>
          <input type="hidden" name="listing_mode" id="wz-listing-mode" value="<?= h($dealType) ?>">
          <?php if (isset($errors['deal_type']) || isset($errors['listing_mode'])): ?>
          <div class="invalid-feedback" style="display:block;margin-top:var(--wizard-gap)"><?= h($errors['deal_type'] ?? $errors['listing_mode']) ?></div>
          <?php endif; ?>
        </div>

        <!-- Step 2: اطلاعات اصلی آگهی -->
        <div class="wizard-step" data-step="2" id="step-2" style="display:none">
          <h2 class="wizard-step-title">اطلاعات اصلی آگهی</h2>
          <p class="wizard-step-subtitle">عنوان، توضیحات، تصاویر و جزئیات کالا را وارد کنید.</p>

          <div class="wizard-form-group">
            <div class="wizard-label-row">
              <label class="wizard-form-label" for="wz-title">عنوان آگهی *</label>
              <button type="button" class="ai-improve-btn" data-ai-improve="title">
                <i class="bi bi-stars"></i> بهبود با هوش مصنوعی
              </button>
            </div>
            <input type="text" name="title" id="wz-title" class="wizard-form-input" 
                   placeholder="مثلا آیفون ۱۳ پرو مکس ۲۵۶ گیگ" maxlength="200" value="<?= h($vals['title']) ?>">
            <div class="char-count"><span id="wz-title-count"><?= mb_strlen((string)$vals['title']) ?></span>/200 کاراکتر</div>
          </div>

          <div class="wizard-form-group">
            <div class="wizard-label-row">
              <label class="wizard-form-label" for="wz-desc">توضیحات *</label>
              <button type="button" class="ai-improve-btn" data-ai-improve="description">
                <i class="bi bi-stars"></i> بهبود با هوش مصنوعی
              </button>
            </div>
            <textarea name="description" id="wz-desc" class="wizard-form-textarea" rows="4"
                      placeholder="کالا را با جزئیات توضیح دهید — سن، برند، مشخصات، ایرادات…"><?= h($vals['description']) ?></textarea>
            <div class="char-count"><span id="wz-desc-count"><?= mb_strlen((string)$vals['description']) ?></span> کاراکتر</div>
          </div>

          <div class="wizard-form-group">
            <label class="wizard-form-label" for="wz-images">تصاویر *</label>
            <div class="upload-zone" id="wz-upload-zone">
              <div class="upload-zone-icon">
                <i class="bi bi-cloud-arrow-up"></i>
              </div>
              <p class="upload-zone-text">تصاویر را اینجا رها کنید یا برای آپلود کلیک کنید</p>
              <p class="upload-zone-subtext">JPG، PNG یا WEBP — حداکثر ۵ مگابایت — تا <?= MAX_IMAGES ?> تصویر</p>
            </div>
            <div class="image-previews" id="wz-preview-grid"></div>
          </div>

          <div class="wizard-form-group">
            <label class="wizard-form-label" for="cat-pick-trigger">دسته‌بندی و زیردسته *</label>
            <?= render_wizard_category_picker((int)$vals['category_id'], false, 'category_id', 'cat-pick', 'wz-subcategory', (int)$vals['subcategory_id']) ?>
            <select name="subcategory_id" id="wz-subcategory" class="wizard-form-select" style="display:none" tabindex="-1" aria-hidden="true">
              <option value="">انتخاب زیردسته…</option>
            </select>
            <?php if (isset($errors['category_id'])): ?>
            <div class="invalid-feedback" style="display:block"><?= h($errors['category_id']) ?></div>
            <?php endif; ?>
            <?php if (isset($errors['subcategory_id'])): ?>
            <div class="invalid-feedback" style="display:block"><?= h($errors['subcategory_id']) ?></div>
            <?php endif; ?>
          </div>

          <div class="wizard-form-group">
            <label class="wizard-form-label" for="wz-city">شهر *</label>
            <select name="city" id="wz-city" class="wizard-form-select <?= isset($errors['city']) ? 'is-invalid' : '' ?>">
              <option value="">انتخاب شهر</option>
              <?= render_city_options($vals['city']) ?>
            </select>
            <?php if (isset($errors['city'])): ?>
            <div class="invalid-feedback"><?= h($errors['city']) ?></div>
            <?php endif; ?>
          </div>

          <?php
          $picker = [
              'prefix'    => 'wz',
              'city'      => $vals['city'],
              'latitude'  => $vals['latitude'],
              'longitude' => $vals['longitude'],
              'neighborhood' => $vals['neighborhood'],
              'errors'    => $errors,
              'city_select_id' => 'wz-city',
          ];
          include __DIR__ . '/../includes/listing_location_picker.php';
          ?>

          <?= render_listing_type_fields($listingProviderType, listing_attrs_from_input($listingProviderType, $_POST ?? []), 'wizard', ['brand', 'model']) ?>
        </div>

        <!-- Step 3: جزئیات آگهی (داینامیک بر اساس زیردسته) -->
        <div class="wizard-step" data-step="3" id="step-3" style="display:none">
          <h2 class="wizard-step-title">جزئیات آگهی</h2>
          <p class="wizard-step-subtitle">مشخصات دقیق کالا را وارد کنید؛ این اطلاعات به تخمین دقیق‌تر قیمت کمک می‌کند.</p>
          <div class="wz-cat-autofill" id="wz-cat-autofill" hidden>
            <span class="wz-cat-autofill__spinner" aria-hidden="true"></span>
            <span id="wz-cat-autofill-text">دستیار هوشمند در حال خواندن عنوان و توضیحات و پر کردن جزئیات…</span>
          </div>
          <!-- برند / مدل / تیپ از فهرست (سند معماری سئو — بخش ۱ و ۲) -->
          <div class="wizard-form-group" id="catalog-picker" style="display:none">
            <label class="wizard-form-label" for="catalog-brand">برند *</label>
            <input type="text" name="catalog_brand" id="catalog-brand" class="wizard-form-input"
                   list="catalog-brand-list" autocomplete="off" placeholder="انتخاب کنید یا برند را تایپ کنید…">
            <datalist id="catalog-brand-list"></datalist>
            <label class="wizard-form-label" for="catalog-model" style="margin-top:10px">مدل *</label>
            <input type="text" name="catalog_model" id="catalog-model" class="wizard-form-input"
                   list="catalog-model-list" autocomplete="off" placeholder="انتخاب کنید یا مدل را تایپ کنید…">
            <datalist id="catalog-model-list"></datalist>
            <div id="catalog-trim-wrap" style="display:none">
              <label class="wizard-form-label" for="catalog-trim" style="margin-top:10px">تیپ</label>
              <input type="text" name="catalog_trim" id="catalog-trim" class="wizard-form-input"
                     list="catalog-trim-list" autocomplete="off" placeholder="انتخاب کنید یا تیپ را تایپ کنید…">
              <datalist id="catalog-trim-list"></datalist>
            </div>
          </div>
          <div id="wz-cat-fields" class="wz-cat-fields"></div>
          <p id="wz-cat-fields-empty" class="form-hint" style="display:none;font-size:.8125rem;color:var(--text-muted)">
            برای این زیردسته فیلد ویژه‌ای ثبت نشده است؛ می‌توانید ادامه دهید.
          </p>
        </div>

        <!-- Step 4: جزئیات معامله (داینامیک بر اساس هدف آگهی) -->
        <div class="wizard-step" data-step="4" id="step-4" style="display:none">

          <!-- مسیر فروش: فقط قیمت فروش -->
          <div id="wz-sell-block" style="display:none">
            <h2 class="wizard-step-title">قیمت فروش</h2>
            <p class="wizard-step-subtitle">قیمت نقدی کالای خود را مشخص کنید.</p>

            <div class="price-estimate-card" id="wz-sell-ai-card"<?= $suggestedValue > 0 ? '' : ' hidden' ?>>
              <div style="display:flex;align-items:center;gap:10px;margin-bottom:var(--wizard-gap)">
                <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;background:rgba(8,27,69,.08);color:var(--primary);font-weight:800;font-size:.8125rem">۱</span>
                <h3 style="font-size:1rem;font-weight:800;margin:0;color:var(--primary)">تخمین قیمت با دستیار هوشمند</h3>
              </div>
              <p class="price-estimate-note" style="margin:0 0 var(--wizard-gap) 0">دستیار هوشمند سواپین بر اساس مشخصات کالا یک قیمت پیشنهادی بازار ارائه می‌دهد؛ می‌توانید آن را بپذیرید یا تغییر دهید.</p>
              <div style="display:flex;gap:8px;align-items:center">
                <input type="text" id="wz-sell-suggested-price" class="wizard-form-input"
                       value="<?= $suggestedValue > 0 ? h(number_format($suggestedValue)) : '' ?>" readonly style="flex:1">
                <button type="button" id="wz-use-suggested" class="wizard-btn wizard-btn-secondary" style="white-space:nowrap">استفاده</button>
              </div>
            </div>

            <div class="wz-info-box" id="wz-sell-ai-note"<?= $suggestedValue > 0 ? ' hidden' : '' ?>>
              <span class="wz-info-box__icon"><i class="bi bi-info-circle"></i></span>
              <div class="wz-info-box__body">
                <strong class="wz-info-box__title">قیمت بازار در دسترس نیست</strong>
                <p class="wz-info-box__text">برای این کالا داده‌ی قیمتی کافی در بازار نداریم؛ لطفاً قیمت خودتان را وارد کنید. پس از ثبت آگهی، هوش مصنوعی سواپین قیمت شما را نسبت به بازار رصد می‌کند و در صورت نیاز قیمت جایگزین پیشنهاد می‌دهد.</p>
              </div>
            </div>

            <div class="wizard-form-group" style="margin-top:var(--wizard-gap)">
              <label class="wizard-form-label" for="wz-sell-price">
                قیمت فروش نقدی (تومان) <span style="color:var(--danger)">*</span>
              </label>
              <input type="text" id="wz-sell-price" class="wizard-form-input" inputmode="numeric" autocomplete="off"
                     placeholder="مثلاً ۳۲٬۰۰۰٬۰۰۰ — این مبلغ به‌صورت نقدی قابل خرید خواهد بود"
                     value="<?= $vals['sell_price'] > 0 ? h(number_format($vals['sell_price'])) : '' ?>">
              <input type="hidden" id="wz-sell-price-value" name="sell_price"
                     value="<?= $vals['sell_price'] > 0 ? h((string)$vals['sell_price']) : '' ?>">
              <p class="price-estimate-note" style="margin-top: var(--wizard-gap)">
                <i class="bi bi-bag-check"></i>
                کاربران در صفحه آگهی دکمه «خرید» را می‌بینند و با این مبلغ نقدی خرید می‌کنند.
              </p>
              <?php if (isset($errors['sell_price'])): ?>
              <div class="invalid-feedback" style="display:block"><?= h($errors['sell_price']) ?></div>
              <?php endif; ?>
            </div>
          </div>

          <!-- مسیر معاوضه / فروش یا معاوضه -->
          <div id="wz-swap-block" style="display:none">
            <h2 class="wizard-step-title">اطلاعات کالای مورد نیاز شما</h2>

            <p class="wizard-form-label" style="margin-bottom:10px">توضیحات کالای مورد معامله</p>
            <div class="wizard-form-group">
              <label class="wizard-form-label" for="wz-want-desc">توضیحات</label>
              <textarea name="want_description" id="wz-want-desc" class="wizard-form-textarea" rows="4"
                        placeholder="مثلا فقط آیفون ۱۵ پرو تمیز با سلامت باتری بالای ۹۰ درصد…"><?= h($vals['want_description']) ?></textarea>
            </div>

            <div class="price-estimate-card" id="wz-swap-ai-card"<?= $suggestedValue > 0 ? '' : ' hidden' ?>>
              <div style="display:flex;align-items:center;gap:10px;margin-bottom:var(--wizard-gap)">
                <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;background:rgba(8,27,69,.08);color:var(--primary);font-weight:800;font-size:.8125rem">۱</span>
                <h3 style="font-size:1rem;font-weight:800;margin:0;color:var(--primary)">قیمت معاوضه (تخمین ارزش کالا)</h3>
              </div>
              <p class="price-estimate-note" style="margin:0 0 var(--wizard-gap) 0">این قیمت برای پیشنهاد معاوضه، محاسبه «اختلاف قیمت» و امتیازدهی هوشمند استفاده می‌شود.</p>
              <p class="price-estimate-label">قیمت پیشنهاد سیستم (تومان)</p>
              <input type="text" id="wz-swap-suggested-price" class="wizard-form-input"
                     value="<?= $suggestedValue > 0 ? h(number_format($suggestedValue)) : '' ?>" readonly>
            </div>

            <div class="wz-info-box" id="wz-swap-ai-note"<?= $suggestedValue > 0 ? ' hidden' : '' ?>>
              <span class="wz-info-box__icon"><i class="bi bi-info-circle"></i></span>
              <div class="wz-info-box__body">
                <strong class="wz-info-box__title">قیمت بازار در دسترس نیست</strong>
                <p class="wz-info-box__text">برای این کالا داده‌ی قیمتی کافی در بازار نداریم؛ می‌توانید قیمت دلخواه خود را وارد کنید. پس از ثبت آگهی، هوش مصنوعی سواپین قیمت را نسبت به بازار رصد می‌کند و در صورت نیاز قیمت جایگزین پیشنهاد می‌دهد.</p>
              </div>
            </div>

            <div class="wizard-form-group" style="margin-top:var(--wizard-gap)">
              <label class="wizard-form-label" for="wz-custom-price">
                قیمت دلخواه شما برای معاوضه (اختیاری)
              </label>
              <input type="text" id="wz-custom-price" class="wizard-form-input"
                     placeholder="مثلاً ۲۵٬۰۰۰٬۰۰۰ تومان — اگر خالی بگذارید قیمت پیشنهادی سیستم ثبت می‌شود"
                     value="<?= $vals['custom_value'] > 0 ? h(number_format($vals['custom_value'])) : '' ?>">
            </div>
          </div>
        </div>

        <input type="hidden" id="wz-suggested-value" name="suggested_value" value="<?= h($suggestedValue) ?>">
        <input type="hidden" id="wz-custom-value" name="custom_value" value="<?= h($vals['custom_value']) ?>">
        <input type="hidden" id="wz-estimated-value" name="estimated_value" value="<?= h($vals['estimated_value'] ?: $suggestedValue) ?>">

        <!-- Step 5: Review -->
        <div class="wizard-step" data-step="5" id="step-5" style="display:none">
          <div class="review-header">
            <h2 class="wizard-step-title" style="margin:0">بررسی نهایی</h2>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <button type="button" class="edit-btn" onclick="goToStep(2)">
                <i class="bi bi-pencil"></i> ویرایش اطلاعات
              </button>
              <button type="button" class="edit-btn" onclick="goToStep(3)">
                <i class="bi bi-pencil"></i> ویرایش جزئیات آگهی
              </button>
              <button type="button" class="edit-btn" id="wz-edit-deal-btn" onclick="goToStep(4)">
                <i class="bi bi-pencil"></i> ویرایش جزئیات معامله
              </button>
            </div>
          </div>
          <p class="wizard-step-subtitle">تمام اطلاعات را بررسی کنید.</p>

          <div class="review-grid">
            <div class="review-section review-section--full">
              <p class="review-label"><i class="bi bi-images"></i> تصاویر</p>
              <div class="review-images" id="wz-review-images"></div>
            </div>

            <div class="review-section">
              <p class="review-label"><i class="bi bi-bullseye"></i> هدف آگهی</p>
              <p class="review-value" id="wz-review-goal"></p>
            </div>

            <div class="review-section">
              <p class="review-label"><i class="bi bi-type"></i> عنوان</p>
              <p class="review-value" id="wz-review-title"></p>
            </div>

            <div class="review-section review-section--full">
              <p class="review-label"><i class="bi bi-text-paragraph"></i> توضیحات</p>
              <p class="review-value" id="wz-review-desc"></p>
            </div>

            <div class="review-section">
              <p class="review-label"><i class="bi bi-diagram-3"></i> دسته‌بندی</p>
              <p class="review-value" id="wz-review-category"></p>
            </div>

            <div class="review-section" id="wz-review-condition-section">
              <p class="review-label"><i class="bi bi-patch-check"></i> وضعیت کالا</p>
              <p class="review-value" id="wz-review-condition"></p>
            </div>

            <div class="review-section review-section--full" id="wz-review-details-section">
              <p class="review-label"><i class="bi bi-list-check"></i> جزئیات آگهی</p>
              <p class="review-value" id="wz-review-details"></p>
            </div>

            <div class="review-section">
              <p class="review-label"><i class="bi bi-geo-alt"></i> شهر و موقعیت</p>
              <p class="review-value" id="wz-review-city"></p>
              <p class="review-value fs-sm" id="wz-review-neighborhood" style="color:var(--text-muted)"></p>
            </div>

            <div class="review-section" id="wz-review-sell-section">
              <p class="review-label"><i class="bi bi-cash-coin"></i> قیمت فروش</p>
              <p class="review-value" id="wz-review-sell-price"></p>
            </div>

            <div class="review-section review-section--full" id="wz-review-wantdesc-section">
              <p class="review-label"><i class="bi bi-chat-left-text"></i> توضیحات کالای درخواستی</p>
              <p class="review-value" id="wz-review-want-desc"></p>
            </div>

            <div class="review-section" id="wz-review-swap-section">
              <p class="review-label"><i class="bi bi-calculator"></i> قیمت تخمینی معاوضه</p>
              <p class="review-value" id="wz-review-swap-price"></p>
            </div>
          </div>

          <p class="price-estimate-note" style="margin-top:var(--wizard-gap)">
            <i class="bi bi-robot"></i>
            هوش مصنوعی سواپین قیمت شما را نسبت به بازار رصد می‌کند و در صورت نیاز قیمت جایگزین پیشنهاد می‌دهد.
          </p>
        </div>

        <!-- Wizard Footer -->
        <div class="wizard-footer">
          <div>
            <button type="button" id="wizard-back-btn" class="wizard-btn wizard-btn-secondary" style="display:none">
              بازگشت
            </button>
          </div>
          <div class="wizard-footer-right">
            <button type="button" id="wizard-next-btn" class="wizard-btn wizard-btn-primary">
              ادامه <i class="bi bi-chevron-left" aria-hidden="true"></i>
            </button>
            <button type="submit" id="wizard-submit-btn" class="wizard-btn wizard-btn-primary" style="display:none">
              انتشار آگهی
            </button>
          </div>
        </div>
      </form>
    </div>
  </div>
</div>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-wizard.css?v=<?= filemtime(__DIR__ . '/../src/css/listing-wizard.css') ?>">
<style>
.wizard-category-picker { position: relative; width: 100%; }
.cat-pick-trigger {
  display: flex; align-items: center; gap: 8px;
  width: 100%; min-height: 36px; padding: 6px 12px;
  background: #fff; border: 1.5px solid #e5e7eb; border-radius: 10px;
  cursor: pointer; transition: all .15s ease; user-select: none;
  font: inherit; text-align: right;
}
.cat-pick-trigger:hover { border-color: var(--primary,#0066FF); box-shadow: 0 0 0 3px rgba(0,102,255,.08); }
.cat-pick-trigger[data-empty="1"] .cat-pick-trigger-label { color: #9ca3af; }
.cat-pick-trigger[data-empty="0"] .cat-pick-trigger-label { color: #111827; font-weight: 600; }
.cat-pick-trigger-icon { color: var(--primary,#0066FF); font-size: .9rem; flex-shrink: 0; }
.cat-pick-trigger-label { flex: 1; text-align: right; font-size: .8125rem; }
.cat-pick-trigger-caret { color: #6b7280; font-size: .75rem; }

.cat-modal { position: fixed; inset: 0; z-index: 100000; display: flex; align-items: center; justify-content: center; }
.cat-modal[hidden] { display: none; }
body.cat-modal-open { overflow: hidden; }
.cat-modal__backdrop { position: absolute; inset: 0; background: rgba(10,20,40,.45); }
.cat-modal__dialog {
  position: relative; z-index: 1; width: min(560px, 92vw); max-height: min(80vh, 620px);
  background: #fff; border-radius: 16px; box-shadow: 0 24px 64px rgba(17,24,39,.28);
  display: flex; flex-direction: column; overflow: hidden; direction: rtl;
}
.cat-modal__head { display: flex; align-items: center; gap: 8px; padding: 12px 14px; border-bottom: 1px solid #eef0f3; }
.cat-modal__title { flex: 1; text-align: center; font-weight: 800; font-size: .9375rem; color: #111827; }
.cat-modal__back, .cat-modal__close {
  width: 32px; height: 32px; flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center;
  border: 1px solid #e5e7eb; border-radius: 9px; background: #fff; color: #374151; cursor: pointer; font-size: .8rem;
}
.cat-modal__back:hover, .cat-modal__close:hover { border-color: var(--primary,#0066FF); color: var(--primary,#0066FF); }
.cat-modal__back[hidden] { display: none; }
.cat-modal__body { padding: 12px; overflow-y: auto; }
.cat-modal__grid { display: grid; grid-template-columns: 1fr; gap: 8px; }
.cat-modal__grid[hidden] { display: none; }
.cat-modal__item {
  display: flex; align-items: center; gap: 8px; width: 100%;
  padding: 10px 12px; border: 1.5px solid #eceef1; border-radius: 10px;
  background: #fff; color: #1f2937; cursor: pointer; text-align: right; font: inherit; font-size: .875rem;
  transition: all .12s ease;
}
.cat-modal__item:hover { border-color: var(--primary,#0066FF); background: rgba(0,102,255,.05); color: var(--primary,#0066FF); }
.cat-modal__item.cat-pick-selected { border-color: var(--primary,#0066FF); background: rgba(0,102,255,.1); color: var(--primary,#0066FF); font-weight: 700; }
.cat-modal__item .cat-pick-icon { color: #6b7280; font-size: .95rem; width: 20px; text-align: center; flex-shrink: 0; }
.cat-modal__item:hover .cat-pick-icon, .cat-modal__item.cat-pick-selected .cat-pick-icon { color: inherit; }
.cat-modal__item-label { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cat-modal__chev { margin-inline-start: auto; opacity: .5; font-size: .7rem; }

@media (max-width: 640px) {
  .cat-modal__item { padding: 10px; font-size: .8125rem; }
}

#wz-review-category { padding-right: 0; }
.wizard-form-group.is-invalid .cat-pick-trigger { border-color: var(--danger,#ef4444) !important; box-shadow: 0 0 0 3px rgba(239,68,68,.08); }

.wz-cat-autofill {
  display: flex; align-items: center; gap: 10px;
  padding: 12px 14px; margin-bottom: var(--wizard-gap);
  background: var(--wizard-accent-light, #eef2ff);
  border: 1px solid rgba(0,102,255,.15); border-radius: 12px;
  color: var(--primary, #0066FF); font-size: .8125rem; font-weight: 700;
}
.wz-cat-autofill[hidden] { display: none; }
.wz-cat-autofill__spinner {
  width: 16px; height: 16px; flex: 0 0 auto; border-radius: 50%;
  border: 2px solid rgba(0,102,255,.25); border-top-color: var(--primary, #0066FF);
  animation: ai-improve-spin .8s linear infinite;
}
.wz-cat-autofill.is-done { color: var(--success,#16a34a); background: #f0fdf4; border-color: rgba(22,163,74,.2); }
.wz-cat-autofill.is-done .wz-cat-autofill__spinner { display: none; }

</style>
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-location.css?v=<?= filemtime(__DIR__ . '/../src/css/listing-location.css') ?>">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="<?= APP_URL ?>/src/js/listing-location.js?v=<?= filemtime(__DIR__ . '/../src/js/listing-location.js') ?>"></script>
<script>
const STORE_MODE = <?= $storeMode ? 'true' : 'false' ?>;
const IS_GUEST = <?= $isGuest ? 'true' : 'false' ?>;
const SWAAPIN_SUBCATS = <?= json_encode($subcatMap ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const SWAAPIN_CAT_SCHEMA = <?= json_encode(category_detail_schema(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const BRAND_CATEGORIES = new Set(<?= json_encode($brandCategories) ?>);
const SWAAPIN_SUBCAT_PRESELECT = <?= (int)($vals['subcategory_id'] ?? 0) ?>;
const SWAAPIN_CONDITION_LABELS = <?= json_encode(swaapin_condition_options(), JSON_UNESCAPED_UNICODE) ?>;
let currentStep = 1;
const totalSteps = 5;
let uploadedFiles = [];
let catDetailState = {};
let catDetailsFillKey = '';
let catDetailsFillBusy = false;

function syncUploadedFilesInput() {
  const input = document.getElementById('wz-images');
  if (!input) return 0;
  const dt = new DataTransfer();
  uploadedFiles.filter(Boolean).forEach(f => dt.items.add(f));
  input.files = dt.files;
  return dt.files.length;
}

// ── زیردسته‌ها و جزئیات اختصاصی آن ─────────────────────────────────────────
function currentSubcategory() {
  const sel = document.getElementById('wz-subcategory');
  if (!sel || !sel.value) return null;
  const opt = sel.options[sel.selectedIndex];
  return { id: sel.value, slug: (opt && opt.dataset.slug) ? opt.dataset.slug : '' };
}

function currentDetailsSchema() {
  const sub = currentSubcategory();
  if (!sub || !sub.slug) return [];
  return (SWAAPIN_CAT_SCHEMA || {})[sub.slug] || [];
}

function populateSubcategorySelect(rootId, preselectId) {
  const sel = document.getElementById('wz-subcategory');
  const wrap = document.getElementById('wz-subcategory-group');
  if (!sel) return;
  const items = (SWAAPIN_SUBCATS || {})[String(rootId)] || [];
  sel.innerHTML = '';
  const ph = document.createElement('option');
  ph.value = '';
  ph.textContent = items.length ? 'انتخاب زیردسته…' : 'زیردسته‌ای ثبت نشده';
  sel.appendChild(ph);
  items.forEach((it) => {
    const o = document.createElement('option');
    o.value = String(it.id);
    o.dataset.slug = it.slug;
    o.textContent = it.name;
    sel.appendChild(o);
  });
  if (wrap) wrap.style.display = (items.length ? '' : 'none');
  if (preselectId) sel.value = String(preselectId);
  if (!items.length) catDetailState = {};
  renderCategoryDetails();
}

function renderCategoryDetails() {
  const box = document.getElementById('wz-cat-fields');
  const empty = document.getElementById('wz-cat-fields-empty');
  if (!box) return;
  const schema = currentDetailsSchema();
  box.innerHTML = '';
  if (!schema.length) {
    if (empty) empty.style.display = '';
    updateButtons();
    return;
  }
  if (empty) empty.style.display = 'none';

  schema.forEach((f) => {
    const name = 'cf_' + f.key;
    const group = document.createElement('div');
    group.className = 'wizard-form-group';

    const label = document.createElement('label');
    label.className = 'wizard-form-label';
    label.setAttribute('for', name);
    label.textContent = f.label + (f.required ? ' *' : '');
    group.appendChild(label);

    let input;
    const isCondition = (f.column === 'condition' || f.key === 'condition');
    if (f.type === 'select' && !isCondition) {
      // فیلد انتخابی قابل جست‌وجو و نوشتن: کاربر می‌تواند گزینه را جست‌وجو کند
      // یا اگر مورد دلخواهش در لیست نبود، خودش آن را تایپ کند (datalist).
      input = document.createElement('input');
      input.type = 'text';
      input.className = 'wizard-form-input';
      input.setAttribute('autocomplete', 'off');
      input.setAttribute('list', name + '-list');
      input.placeholder = f.placeholder || 'جست‌وجو یا تایپ کنید…';
      const list = document.createElement('datalist');
      list.id = name + '-list';
      Object.keys(f.options || {}).forEach((v) => {
        const o = document.createElement('option');
        o.value = f.options[v];
        list.appendChild(o);
      });
      // گزینه «سایر» در انتهای فهرست برای مواردی که در لیست نیستند.
      const otherOpt = document.createElement('option');
      otherOpt.value = 'سایر';
      list.appendChild(otherOpt);
      group.appendChild(list);
    } else if (f.type === 'select') {
      input = document.createElement('select');
      input.className = 'wizard-form-select';
      const ph = document.createElement('option');
      ph.value = '';
      ph.textContent = 'انتخاب کنید…';
      input.appendChild(ph);
      Object.keys(f.options || {}).forEach((v) => {
        const o = document.createElement('option');
        o.value = v;
        o.textContent = f.options[v];
        input.appendChild(o);
      });
      const otherOpt = document.createElement('option');
      otherOpt.value = 'سایر';
      otherOpt.textContent = 'سایر';
      input.appendChild(otherOpt);
    } else {
      input = document.createElement('input');
      input.type = (f.type === 'number') ? 'number' : 'text';
      input.className = 'wizard-form-input';
      if (f.placeholder) input.placeholder = f.placeholder;
    }
    input.id = name;
    input.name = name;
    if (f.required) input.required = true;
    let saved = catDetailState[name];
    // مقادیر قدیمیِ ذخیره‌شده ممکن است کلیدِ گزینه باشند؛ برای فیلدهای
    // جست‌وجوپذیر به برچسبِ نمایشی تبدیل می‌شوند.
    if (saved !== undefined && saved !== null && saved !== '' && f.type === 'select' && !isCondition
        && f.options && f.options[saved] !== undefined) {
      saved = f.options[saved];
    }
    if (saved !== undefined && saved !== null && saved !== '') input.value = saved;

    const onChange = () => { catDetailState[name] = input.value; updateButtons(); };
    input.addEventListener('input', onChange);
    input.addEventListener('change', onChange);

    group.appendChild(input);
    box.appendChild(group);
  });
  updateButtons();
}

// ── پرکردن خودکار جزئیات با هوش مصنوعی از روی عنوان و توضیحات ──────────────
function detailsFillSignature() {
  const title = (document.getElementById('wz-title')?.value || '').trim();
  const desc = (document.getElementById('wz-desc')?.value || '').trim();
  const sub = currentSubcategory();
  return [title, desc, sub ? sub.id : ''].join('|');
}

function normaliseDigits(str) {
  return String(str)
    .replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))
    .replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
}

function applyAiDetailValue(field, rawValue) {
  const el = document.getElementById('cf_' + field.key);
  if (!el) return false;
  let value = String(rawValue == null ? '' : rawValue).trim();
  if (value === '') return false;

  if ((field.type || 'text') === 'select') {
    const options = field.options || {};
    const isCondition = (field.column === 'condition' || field.key === 'condition');
    const norm = (s) => normaliseDigits(s).replace(/[\s\u200c\u200f]+/g, '').trim();
    const target = norm(value);
    let matchedKey = '';
    Object.keys(options).forEach((k) => {
      if (k === value || norm(options[k]) === target) matchedKey = k;
    });
    if (matchedKey !== '') {
      // فیلدهای جست‌وجوپذیر مقدار نمایشی (برچسب) را نگه می‌دارند؛ condition کلید را.
      value = isCondition ? matchedKey : String(options[matchedKey]);
    } else if (isCondition) {
      return false;
    }
    // برای فیلدهای جست‌وجوپذیر، مقدار آزادِ نوشته‌شده حفظ می‌شود.
  } else if (field.type === 'number') {
    value = normaliseDigits(value).replace(/[^\d.]/g, '');
    if (value === '' || value === '.') return false;
  }

  el.value = value;
  catDetailState['cf_' + field.key] = value;
  return true;
}

function maybeAutoFillDetails(prevStep) {
  if (prevStep !== 2) return;                       // فقط هنگام عبور از گام اطلاعات به گام جزئیات
  if (IS_GUEST) return;                             // استخراج با هوش مصنوعی نیاز به ورود دارد
  const schema = currentDetailsSchema();
  if (!schema.length) return;
  const title = (document.getElementById('wz-title')?.value || '').trim();
  const desc = (document.getElementById('wz-desc')?.value || '').trim();
  if (title.length < 5 && desc.length < 20) return;
  const sig = detailsFillSignature();
  if (sig === catDetailsFillKey || catDetailsFillBusy) return;
  if (typeof swaapinAiFillDetailsFromBrowser !== 'function') return;

  const sub = currentSubcategory();
  if (!sub) return;

  const appUrl = document.querySelector('meta[name="app-url"]')?.content || '';
  const fd = new FormData();
  fd.append('title', title);
  fd.append('description', desc);
  fd.append('category_id', document.getElementById('cat-pick-hidden')?.value || '');
  fd.append('subcategory_id', sub.id);
  if (typeof appendCsrf === 'function') appendCsrf(fd);

  const box = document.getElementById('wz-cat-autofill');
  const boxText = document.getElementById('wz-cat-autofill-text');
  if (box) { box.hidden = false; box.classList.remove('is-done'); }
  if (boxText) boxText.textContent = 'دستیار هوشمند در حال خواندن عنوان و توضیحات و پر کردن جزئیات…';
  catDetailsFillBusy = true;

  swaapinAiFillDetailsFromBrowser(appUrl, fd).then((fields) => {
    catDetailsFillKey = sig;
    if (!fields || !Object.keys(fields).length) return;
    const applied = [];
    schema.forEach((f) => {
      if (!Object.prototype.hasOwnProperty.call(fields, f.key)) return;
      const el = document.getElementById('cf_' + f.key);
      if (el && String(el.value || '').trim() !== '') return; // مقدار واردشده کاربر را بازنویسی نکن
      if (applyAiDetailValue(f, fields[f.key])) applied.push(f.label || f.key);
    });
    if (applied.length) {
      updateButtons();
      if (typeof showToast === 'function') {
        showToast('دستیار هوشمند ' + applied.length + ' مورد را از روی متن آگهی پر کرد. می‌توانید ویرایش کنید.', 'success');
      }
    }
  }).catch(() => {
    /* بی‌صدا — کاربر می‌تواند دستی پر کند */
  }).finally(() => {
    catDetailsFillBusy = false;
    if (box) box.hidden = true;
  });
}

function initSubcategorySelect() {
  const catHidden = document.getElementById('cat-pick-hidden');
  const sel = document.getElementById('wz-subcategory');
  if (!catHidden || !sel) return;

  catHidden.addEventListener('change', () => {
    catDetailState = {};
    populateSubcategorySelect(catHidden.value, 0);
  });
  sel.addEventListener('change', renderCategoryDetails);

  const rootId = parseInt(catHidden.value || '0', 10);
  if (rootId > 0) {
    populateSubcategorySelect(catHidden.value, SWAAPIN_SUBCAT_PRESELECT);
  }
}

// ── هدف آگهی: معاوضه / فروش / فروش یا معاوضه ─────────────────────────────
function getDealType() {
  return document.querySelector('input[name="deal_type"]:checked')?.value || '';
}

function applyDealType() {
  const mode = STORE_MODE ? 'both' : getDealType();
  const hidden = document.getElementById('wz-listing-mode');
  if (hidden && mode) hidden.value = mode;

  const sellBlock = document.getElementById('wz-sell-block');
  const swapBlock = document.getElementById('wz-swap-block');
  if (sellBlock) sellBlock.style.display = (mode === 'sell' || mode === 'both') ? '' : 'none';
  if (swapBlock) swapBlock.style.display = (mode === 'swap' || mode === 'both') ? '' : 'none';

  updateButtons();
}

// Initialize everything
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('input[name="deal_type"]').forEach((el) => {
    el.addEventListener('change', applyDealType);
  });
  updateStepper();
  initStep2Counters();
  initAiImproveButtons();
  initUpload();
  initInfoFields();
  initCatalogPicker();
  initWizardCategoryPicker('cat-pick');
  initWizardCategoryPicker('want-cat-pick');
  initSubcategorySelect();
  initPriceInputs();
  initWizardSubmit();
  restorePendingListing();
  applyDealType();
});

function initWizardCategoryPicker(prefix) {
  prefix = prefix || 'cat-pick';
  const picker = document.getElementById(prefix + '-picker');
  const trigger = document.getElementById(prefix + '-trigger');
  const modal = document.getElementById(prefix + '-modal');
  const labelEl = document.getElementById(prefix + '-label');
  const hiddenEl = document.getElementById(prefix + '-hidden');
  const rootsWrap = document.getElementById(prefix + '-roots');
  const subsWrap = document.getElementById(prefix + '-subs');
  const backBtn = document.getElementById(prefix + '-back');
  const titleEl = document.getElementById(prefix + '-title');
  if (!trigger || !modal || !rootsWrap) return;

  const twoStep = picker && picker.getAttribute('data-roots-only') === '0';
  const subSelectId = picker ? (picker.getAttribute('data-sub-select') || '') : '';
  const subSel = subSelectId ? document.getElementById(subSelectId) : null;
  const baseTitle = twoStep ? 'انتخاب دسته اصلی' : 'انتخاب دسته‌بندی';

  function openModal() {
    showRoots();
    modal.hidden = false;
    document.body.classList.add('cat-modal-open');
  }
  function closeModal() {
    modal.hidden = true;
    document.body.classList.remove('cat-modal-open');
  }
  function showRoots() {
    if (subsWrap) { subsWrap.hidden = true; subsWrap.innerHTML = ''; }
    rootsWrap.hidden = false;
    if (backBtn) backBtn.hidden = true;
    if (titleEl) titleEl.textContent = baseTitle;
  }
  function showSubs(rootId, rootName) {
    const items = (SWAAPIN_SUBCATS || {})[String(rootId)] || [];
    if (!subsWrap || !items.length) {
      // زیردسته‌ای ثبت نشده؛ همان دسته اصلی انتخاب می‌شود
      applySelection(rootId, rootName, '', '');
      return;
    }
    subsWrap.innerHTML = '';
    items.forEach((it) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'cat-modal__item cat-modal__sub';
      btn.setAttribute('data-sub-id', String(it.id));
      btn.innerHTML = '<span class="cat-modal__item-label"></span>';
      btn.querySelector('.cat-modal__item-label').textContent = it.name;
      btn.addEventListener('click', () => applySelection(rootId, rootName, String(it.id), it.name));
      subsWrap.appendChild(btn);
    });
    rootsWrap.hidden = true;
    subsWrap.hidden = false;
    if (backBtn) backBtn.hidden = false;
    if (titleEl) titleEl.textContent = rootName;
  }
  function applySelection(rootId, rootName, subId, subName) {
    if (hiddenEl) {
      hiddenEl.value = rootId;
      hiddenEl.dispatchEvent(new Event('change', { bubbles: true }));
    }
    // زیردسته در سلکت پنهان ذخیره می‌شود تا سایر منطق‌ها دست‌نخورده بمانند
    if (subSel) {
      subSel.value = subId || '';
      subSel.dispatchEvent(new Event('change', { bubbles: true }));
    }
    const full = subName ? (rootName + ' › ' + subName) : rootName;
    if (labelEl && full) {
      labelEl.textContent = full;
      trigger.setAttribute('data-empty', '0');
    }
    rootsWrap.querySelectorAll('.cat-pick-selected').forEach(el => el.classList.remove('cat-pick-selected'));
    const rootBtn = rootsWrap.querySelector('.cat-modal__root[data-cat-id="' + rootId + '"]');
    if (rootBtn) rootBtn.classList.add('cat-pick-selected');
    closeModal();
    updateButtons();
  }

  // متد سراسری برای بازگردانی پیش‌نویس ذخیره‌شده
  window.__swaapinCatPickers = window.__swaapinCatPickers || {};
  window.__swaapinCatPickers[prefix] = {
    setCategory(rootId, subId) {
      rootId = String(rootId || '');
      subId = String(subId || '');
      if (!rootId) return;
      const rootBtn = rootsWrap.querySelector('.cat-modal__root[data-cat-id="' + rootId + '"]');
      const rootName = rootBtn ? (rootBtn.getAttribute('data-cat-name') || '') : '';
      applySelection(rootId, rootName, subId, '');
      if (subSel && subId) {
        const subName = subSel.selectedOptions?.[0]?.textContent || '';
        if (labelEl && subName) labelEl.textContent = rootName ? (rootName + ' › ' + subName) : subName;
      }
    }
  };

  trigger.addEventListener('click', (e) => {
    e.stopPropagation();
    if (modal.hidden) openModal(); else closeModal();
  });
  modal.querySelectorAll('[data-cat-close]').forEach(el => {
    el.addEventListener('click', (e) => { e.preventDefault(); e.stopPropagation(); closeModal(); });
  });
  if (backBtn) backBtn.addEventListener('click', (e) => { e.preventDefault(); e.stopPropagation(); showRoots(); });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !modal.hidden) closeModal();
  });

  rootsWrap.querySelectorAll('.cat-modal__root').forEach((btn) => {
    btn.addEventListener('click', () => {
      const rootId = btn.getAttribute('data-cat-id');
      const rootName = btn.getAttribute('data-cat-name') || '';
      if (twoStep && btn.getAttribute('data-has-kids') === '1') {
        showSubs(rootId, rootName);
      } else {
        applySelection(rootId, rootName, '', '');
      }
    });
  });
}

// ── قیمت‌ها ────────────────────────────────────────────────────────────────
function initPriceInputs() {
  const customInput = document.getElementById('wz-custom-price');
  const customHiddenInput = document.getElementById('wz-custom-value');
  const selectedHiddenInput = document.getElementById('wz-estimated-value');
  const suggestedHiddenInput = document.getElementById('wz-suggested-value');
  const sellInput = document.getElementById('wz-sell-price');
  const sellHiddenInput = document.getElementById('wz-sell-price-value');
  const useSuggestedBtn = document.getElementById('wz-use-suggested');

  // قیمت فروش: نمایش با جداکننده سه‌رقمی و ذخیرهٔ مقدار خام در فیلد مخفی.
  const formatSellPrice = () => {
    if (!sellInput) return;
    const raw = sellInput.value.replace(/[^\d]/g, '');
    sellInput.value = raw ? Number(raw).toLocaleString('en-US') : '';
    if (sellHiddenInput) sellHiddenInput.value = raw;
    updateButtons();
  };

  if (customInput && customHiddenInput && selectedHiddenInput && suggestedHiddenInput) {
    const syncPriceValue = () => {
      const rawValue = customInput.value.replace(/[^\d]/g, '');
      customInput.value = rawValue ? Number(rawValue).toLocaleString('en-US') : '';
      customHiddenInput.value = rawValue;
      selectedHiddenInput.value = rawValue || suggestedHiddenInput.value;
    };
    customInput.addEventListener('input', syncPriceValue);
    customInput.addEventListener('input', updateButtons);
    syncPriceValue();
  }

  if (sellInput) {
    sellInput.addEventListener('input', formatSellPrice);
  }

  if (useSuggestedBtn && suggestedHiddenInput) {
    useSuggestedBtn.addEventListener('click', () => {
      const value = suggestedHiddenInput.value;
      if (value && sellInput) {
        const raw = String(value).replace(/[^\d]/g, '');
        sellInput.value = raw ? Number(raw).toLocaleString('en-US') : '';
        if (sellHiddenInput) sellHiddenInput.value = raw;
        updateButtons();
      }
    });
  }
}

let aiPricingKey = '';
let aiPricingBusy = false;

function runWizardAiPricing() {
  const titleEl = document.getElementById('wz-title');
  const descEl = document.getElementById('wz-desc');
  const catEl = document.getElementById('cat-pick-hidden');
  const condEl = document.getElementById('cf_condition');
  const sellSuggestedInput = document.getElementById('wz-sell-suggested-price');
  const swapSuggestedInput = document.getElementById('wz-swap-suggested-price');
  const suggestedHiddenInput = document.getElementById('wz-suggested-value');
  const selectedHiddenInput = document.getElementById('wz-estimated-value');
  const customHiddenInput = document.getElementById('wz-custom-value');
  if (!titleEl || !descEl || !catEl || !suggestedHiddenInput) return;
  if (typeof swaapinAiValuateFromBrowser !== 'function') return;

  const sellAiCard = document.getElementById('wz-sell-ai-card');
  const swapAiCard = document.getElementById('wz-swap-ai-card');
  const sellAiNote = document.getElementById('wz-sell-ai-note');
  const swapAiNote = document.getElementById('wz-swap-ai-note');
  // وقتی داده‌ی قیمتی وجود دارد کارت پیشنهاد نمایش داده می‌شود؛ وگرنه کاملاً پنهان می‌شود.
  const showAiCards = (show) => {
    if (sellAiCard) sellAiCard.hidden = !show;
    if (swapAiCard) swapAiCard.hidden = !show;
    if (sellAiNote) sellAiNote.hidden = show;
    if (swapAiNote) swapAiNote.hidden = show;
  };

  const title = titleEl.value.trim();
  const desc = descEl.value.trim();
  const catId = catEl.value;
  const cond = condEl ? (condEl.value || 'good') : 'good';
  const sub = currentSubcategory();
  const details = {};
  currentDetailsSchema().forEach((f) => {
    if (f.key === 'condition' || f.column === 'condition') return;
    const el = document.getElementById('cf_' + f.key);
    if (!el) return;
    const v = String(el.value || '').trim();
    if (v === '') return;
    details[f.label] = (f.type === 'select' && f.options && f.options[v] !== undefined) ? f.options[v] : v;
  });
  const detailsJson = JSON.stringify(details);
  const key = title + '|' + desc + '|' + catId + '|' + (sub ? sub.id : '') + '|' + cond + '|' + detailsJson;
  if (key === aiPricingKey || aiPricingBusy) return;
  if (title.length < 5 || desc.length < 20 || !(Number(catId) > 0)) return;

  const appUrl = document.querySelector('meta[name="app-url"]')?.content || '';
  const fd = new FormData();
  fd.append('title', title);
  fd.append('description', desc);
  fd.append('condition', cond);
  fd.append('category_id', catId);
  if (sub) fd.append('subcategory_id', sub.id);
  fd.append('details', detailsJson);
  if (typeof appendCsrf === 'function') appendCsrf(fd);

  aiPricingBusy = true;
  if (sellSuggestedInput) sellSuggestedInput.value = 'در حال استعلام قیمت بازار…';
  if (swapSuggestedInput) swapSuggestedInput.value = 'در حال استعلام قیمت بازار…';

  swaapinAiValuateFromBrowser(appUrl, fd).then(data => {
    // داده‌ی قیمتی کافی نبود ⇒ کارت پیشنهاد قیمت کاملاً پنهان می‌شود و کاربر خودش قیمت می‌دهد.
    if (data && data.insufficient) {
      if (sellSuggestedInput) sellSuggestedInput.value = '';
      if (swapSuggestedInput) swapSuggestedInput.value = '';
      showAiCards(false);
      return;
    }
    const value = Math.round(Number(data && data.value) || 0);
    if (value <= 0) {
      if (sellSuggestedInput) sellSuggestedInput.value = '';
      if (swapSuggestedInput) swapSuggestedInput.value = '';
      showAiCards(false);
      return;
    }
    aiPricingKey = key;
    const formatted = Number(value).toLocaleString('en-US');
    if (sellSuggestedInput) sellSuggestedInput.value = formatted;
    if (swapSuggestedInput) swapSuggestedInput.value = formatted;
    suggestedHiddenInput.value = String(value);
    if (!customHiddenInput || !String(customHiddenInput.value || '').replace(/[^\d]/g, '')) {
      selectedHiddenInput.value = String(value);
    }
    showAiCards(true);
    // پیش‌پر کردن قیمت فروش در صورت خالی بودن
    const sellInput = document.getElementById('wz-sell-price');
    const sellHiddenInput = document.getElementById('wz-sell-price-value');
    if (sellInput && !String(sellInput.value || '').trim()) {
      sellInput.value = Number(value).toLocaleString('en-US');
      if (sellHiddenInput) sellHiddenInput.value = String(value);
      updateButtons();
    }
  }).catch(() => {
    const raw = String(suggestedHiddenInput.value || '').replace(/[^\d]/g, '');
    const fallback = raw && Number(raw) > 0 ? Number(raw).toLocaleString('en-US') : '';
    if (sellSuggestedInput) sellSuggestedInput.value = fallback;
    if (swapSuggestedInput) swapSuggestedInput.value = fallback;
    showAiCards(!!fallback);
  }).finally(() => {
    aiPricingBusy = false;
  });
}

function initInfoFields() {
  const catHidden = document.getElementById('cat-pick-hidden');
  const cityInput = document.getElementById('wz-city');
  const locationPicker = document.querySelector('.listing-location-picker');
  if (catHidden && typeof MutationObserver !== 'undefined') {
    const obs = new MutationObserver(() => updateButtons());
    obs.observe(catHidden, { attributes: true, attributeFilter: ['value'] });
  }
  document.addEventListener('change', () => updateButtons());
  if (cityInput) cityInput.addEventListener('change', updateButtons);
  locationPicker?.addEventListener('listing-location-change', updateButtons);
}

// ── برند / مدل / تیپ از فهرست (سند معماری سئو — بخش ۱ و ۲) ─────────────────
function initCatalogPicker() {
  const catHidden = document.getElementById('cat-pick-hidden');
  const wrap = document.getElementById('catalog-picker');
  const brandInput = document.getElementById('catalog-brand');
  const modelInput = document.getElementById('catalog-model');
  const trimWrap = document.getElementById('catalog-trim-wrap');
  const trimInput = document.getElementById('catalog-trim');
  if (!catHidden || !wrap || !brandInput || !modelInput) return;

  const baseUrl = (document.querySelector('meta[name="app-url"]')?.content || '').replace(/\/$/, '') + '/api/catalog.php';

  // نقشهٔ «نام → شناسه» برای واکشی مدل‌های همان برند و تیپ‌های همان مدل.
  // مقدارِ فیلدها «نام» است تا کاربر بتواند به‌جای انتخاب، مقدار دلخواه تایپ کند.
  const brandIds = {};
  const modelIds = {};

  function fillDatalist(input, items) {
    const list = document.getElementById(input.getAttribute('list'));
    if (!list) return;
    list.innerHTML = '';
    items.forEach((it) => {
      const opt = document.createElement('option');
      opt.value = String(it.name);
      list.appendChild(opt);
    });
  }

  // تیپ فقط زمانی نمایش داده می‌شود که برای مدل مقدار وارد شده باشد (انتخاب یا تایپ).
  function updateTrim() {
    if (!trimInput || !trimWrap) return;
    const hasModel = (modelInput.value || '').trim() !== '';
    trimWrap.style.display = hasModel ? '' : 'none';
    trimInput.disabled = !hasModel;
    if (!hasModel) {
      trimInput.value = '';
      fillDatalist(trimInput, []);
    }
  }

  function resetModels() {
    modelInput.value = '';
    fillDatalist(modelInput, []);
    fillDatalist(trimInput, []);
    updateTrim();
  }

  async function fetchCatalog(query) {
    const res = await fetch(baseUrl + query, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error('catalog_request_failed');
    return res.json();
  }

  let loadedCatId = 0;
  let revision = 0;
  let lastBrandValue = (brandInput.value || '').trim();

  async function loadBrands(force) {
    const request = ++revision;
    const catId = parseInt(catHidden.value || '0', 10);
    // اگر فهرست همین دسته قبلاً بارگذاری شده، دوباره درخواست نمی‌زنیم
    // تا انتخاب کاربر هنگام رفت‌وبرگشت بین مراحل از دست نرود.
    if (!force && catId > 0 && loadedCatId === catId) {
      updateButtons();
      return;
    }
    brandInput.value = '';
    lastBrandValue = '';
    resetModels();
    loadedCatId = 0;
    if (!catId) {
      wrap.style.display = 'none';
      updateButtons();
      return;
    }
    try {
      const data = await fetchCatalog('?cat=' + catId);
      if (request !== revision) return;
      const brands = data.brands || [];
      if (!brands.length) {
        wrap.style.display = 'none';
        updateButtons();
        return;
      }
      Object.keys(brandIds).forEach((k) => delete brandIds[k]);
      brands.forEach((b) => { brandIds[String(b.name)] = String(b.id); });
      fillDatalist(brandInput, brands);
      wrap.style.display = '';
      loadedCatId = catId;
    } catch (e) {
      wrap.style.display = 'none';
    }
  }

  async function loadModels() {
    const request = ++revision;
    const catId = parseInt(catHidden.value || '0', 10);
    const brandId = brandIds[(brandInput.value || '').trim()] || 0;
    const brandValue = (brandInput.value || '').trim();
    if (brandValue !== lastBrandValue) {
      lastBrandValue = brandValue;
      resetModels();
    }
    fillDatalist(modelInput, []);
    fillDatalist(trimInput, []);
    updateTrim();
    if (!catId || !brandId) {
      // برندِ تایپ‌شده در فهرست نبود؛ مدل را دستی وارد می‌کند.
      updateButtons();
      return;
    }
    try {
      const data = await fetchCatalog('?cat=' + encodeURIComponent(catId) + '&brand=' + encodeURIComponent(brandId));
      if (request !== revision || brandIds[brandInput.value.trim()] !== brandId) return;
      const models = data.models || [];
      Object.keys(modelIds).forEach((k) => delete modelIds[k]);
      models.forEach((m) => { modelIds[String(m.name)] = String(m.id); });
      fillDatalist(modelInput, models);
    } catch (e) {
    }
    updateButtons();
  }

  async function loadTrims() {
    const request = ++revision;
    const catId = parseInt(catHidden.value || '0', 10);
    const brandId = brandIds[(brandInput.value || '').trim()] || 0;
    const modelId = modelIds[(modelInput.value || '').trim()] || 0;
    fillDatalist(trimInput, []);
    updateTrim();
    if (!catId || !brandId || !modelId) {
      updateButtons();
      return;
    }
    try {
      const data = await fetchCatalog('?cat=' + encodeURIComponent(catId) + '&brand=' + encodeURIComponent(brandId) + '&model=' + encodeURIComponent(modelId));
      if (request !== revision) return;
      fillDatalist(trimInput, data.trims || []);
    } catch (e) {
    }
    updateButtons();
  }

  window.swaapinCatalogValid = () => {
    if (wrap.style.display === 'none') return true;
    // برند و مدل الزامی‌اند؛ کاربر می‌تواند از فهرست انتخاب یا خودش تایپ کند.
    return (brandInput.value || '').trim() !== '' && (modelInput.value || '').trim() !== '';
  };

  // هنگام ورود به مرحله ۳ (محل نمایش انتخاب‌گر) فهرست برندها را تضمین می‌کنیم.
  window.swaapinCatalogEnsure = () => loadBrands(false);

  catHidden.addEventListener('change', () => loadBrands(true));
  brandInput.addEventListener('input', () => {
    const brandValue = brandInput.value.trim();
    if (brandValue !== lastBrandValue) {
      lastBrandValue = brandValue;
      resetModels();
    }
    updateButtons();
  });
  modelInput.addEventListener('input', updateButtons);
  brandInput.addEventListener('change', loadModels);
  modelInput.addEventListener('change', loadTrims);

  // فرم پس از خطا دوباره رندر شده و دسته از قبل انتخاب است
  if (parseInt(catHidden.value || '0', 10) > 0) {
    loadBrands(true);
  }
}

function initStep2Counters() {
  const titleInput = document.getElementById('wz-title');
  const descInput = document.getElementById('wz-desc');

  titleInput.addEventListener('input', () => {
    document.getElementById('wz-title-count').textContent = titleInput.value.length;
    updateButtons();
  });
  descInput.addEventListener('input', () => {
    document.getElementById('wz-desc-count').textContent = descInput.value.length;
    updateButtons();
  });
}

function initAiImproveButtons() {
  const buttons = document.querySelectorAll('[data-ai-improve]');
  if (!buttons.length || typeof swaapinAiImproveTextFromBrowser !== 'function') return;

  buttons.forEach((btn) => {
    btn.addEventListener('click', () => {
      if (IS_GUEST) {
        showToast('برای استفاده از دستیار هوش مصنوعی باید وارد حساب کاربری شوید.', 'info');
        return;
      }
      const field = btn.getAttribute('data-ai-improve');
      const isTitle = field === 'title';
      const target = document.getElementById(isTitle ? 'wz-title' : 'wz-desc');
      if (!target) return;

      const value = target.value.trim();
      if (value.length < 3) {
        showToast(
          isTitle
            ? 'ابتدا یک عنوان کوتاه بنویسید، سپس آن را بهبود دهید.'
            : 'ابتدا توضیح کوتاهی بنویسید، سپس آن را بهبود دهید.',
          'info'
        );
        return;
      }

      const appUrl = document.querySelector('meta[name="app-url"]')?.content || '';
      const fd = new FormData();
      fd.append('field', field);
      fd.append('text', value);
      fd.append('title', document.getElementById('wz-title')?.value.trim() || '');
      fd.append('condition', document.getElementById('cf_condition')?.value || 'good');
      const catLabelEl = document.getElementById('cat-pick-label');
      const catLabelText = catLabelEl ? (catLabelEl.textContent || '').trim() : '';
      if (catLabelText && !catLabelText.includes('انتخاب دسته‌بندی')) {
        fd.append('category_label', catLabelText);
      }
      if (typeof appendCsrf === 'function') appendCsrf(fd);

      btn.disabled = true;
      btn.classList.add('is-loading');

      swaapinAiImproveTextFromBrowser(appUrl, fd).then((improved) => {
        if (target.value.trim() !== value) return;
        if (!improved) throw new Error('دستیار نتوانست متن را بازنویسی کند.');
        target.value = improved;
        target.dispatchEvent(new Event('input', {bubbles:true}));
        const counter = document.getElementById(isTitle ? 'wz-title-count' : 'wz-desc-count');
        if (counter) counter.textContent = target.value.length;
        updateButtons();
        showToast('متن با هوش مصنوعی بازنویسی شد. می‌توانید آن را ویرایش کنید.', 'success');
      }).catch((err) => {
        showToast(/[آ-ی]/.test(err?.message || '') ? err.message : 'ارتباط با دستیار برقرار نشد. می‌توانید دستی ادامه دهید.', 'error');
      }).finally(() => {
        btn.disabled = false;
        btn.classList.remove('is-loading');
      });
    });
  });
}

function initUpload() {
  const zone = document.getElementById('wz-upload-zone');
  const input = document.getElementById('wz-images');
  const grid = document.getElementById('wz-preview-grid');
  if (!zone || !input || !grid) return;

  zone.addEventListener('click', () => input.click());

  input.addEventListener('change', () => addFiles(input.files));

  zone.addEventListener('dragover', e => {
    e.preventDefault();
    zone.classList.add('dragover');
  });

  zone.addEventListener('dragleave', () => zone.classList.remove('dragover'));

  zone.addEventListener('drop', e => {
    e.preventDefault();
    zone.classList.remove('dragover');
    addFiles(e.dataTransfer.files);
  });

  function addFiles(newFiles) {
    for (const f of newFiles) {
      if (uploadedFiles.filter(Boolean).length >= <?= MAX_IMAGES ?>) break;
      if (!['image/jpeg','image/webp','image/png'].includes(f.type) || !f.size || f.size > 5 * 1024 * 1024) {
        showWizardError('تصویر باید JPG، PNG یا WebP و حداکثر ۵ مگابایت باشد.');
        continue;
      }
      uploadedFiles.push(f);
      const reader = new FileReader();
      const idx = uploadedFiles.length - 1;
      reader.onload = e => { if (uploadedFiles[idx] === f) renderPreview(e.target.result, idx); };
      reader.readAsDataURL(f);
    }
    syncUploadedFilesInput();
    updateButtons();
  }

  function renderPreview(src, idx) {
    const wrap = document.createElement('div');
    wrap.className = 'image-preview';
    wrap.id = 'wz-preview-' + idx;
    wrap.innerHTML = `<img src="${src}"><button type="button" class="image-preview-remove" onclick="removeImg(${idx})"><i class="bi bi-x-lg"></i></button>`;
    if (idx === 0) {
      wrap.style.borderColor = 'var(--wizard-primary)';
    }
    grid.appendChild(wrap);
  }

  window.removeImg = function(idx) {
    uploadedFiles[idx] = null;
    const el = document.getElementById('wz-preview-' + idx);
    if (el) el.remove();
    syncUploadedFilesInput();
    updateButtons();
  }
}

function readWizardDraft() {
  const form = document.getElementById('wizard-form');
  if (!form) return null;
  const data = {};
  form.querySelectorAll('input, select, textarea').forEach(el => {
    const name = el.name;
    if (!name || name === '_csrf' || el.type === 'file' || el.type === 'submit' || el.type === 'button') return;
    if (el.type === 'radio') {
      if (el.checked) data[name] = el.value;
      else if (!(name in data)) data[name] = '';
    } else if (el.type === 'checkbox') {
      data[name] = el.checked ? (el.value || '1') : '';
    } else {
      data[name] = el.value;
    }
  });
  return data;
}

// ── تداوم داده پس از ورود ─────────────────────────────────────────────────
// بخش پیش‌نویس (ذخیره پایدار) غیرفعال است. فقط برای اینکه کاربر مهمان پس از
// ورود، اطلاعات و مرحله‌ی فعلی را از دست ندهد، داده به‌صورت موقت در sessionStorage
// نگه داشته و بلافاصله پس از بازگشت بازیابی می‌شود.
const PENDING_KEY = 'swaapin_listing_pending';

function savePendingListing() {
  const data = readWizardDraft();
  if (!data) return;
  try {
    data._step = currentStep;
    data._ts = Date.now();
    sessionStorage.setItem(PENDING_KEY, JSON.stringify(data));
  } catch (e) {}
}

function readPendingListing() {
  let raw = null;
  try { raw = sessionStorage.getItem(PENDING_KEY); } catch (e) {}
  if (!raw) return null;
  try {
    const data = JSON.parse(raw);
    return (data && typeof data === 'object') ? data : null;
  } catch (e) { return null; }
}

function clearPendingListing() {
  try { sessionStorage.removeItem(PENDING_KEY); } catch (e) {}
}

function restorePendingListing() {
  const data = readPendingListing();
  if (!data) return;
  clearPendingListing();

  const form = document.getElementById('wizard-form');
  if (!form) return;

  form.querySelectorAll('input, select, textarea').forEach(el => {
    const name = el.name;
    if (!name || name === '_csrf' || el.type === 'file') return;
    if (!(name in data)) return;
    if (el.type === 'radio') {
      el.checked = (String(el.value) === String(data[name]));
    } else if (el.type === 'checkbox') {
      el.checked = !!data[name];
    } else {
      el.value = data[name];
    }
  });

  // بازسازی برچسب و انتخاب دسته‌بندی‌ها
  [['cat-pick', 'category_id', 'subcategory_id'], ['want-cat-pick', 'want_category_id', '']].forEach(([prefix, field, subField]) => {
    const catId = String(data[field] || '').replace(/["\\]/g, '');
    if (!catId) return;
    const subId = subField ? String(data[subField] || '').replace(/["\\]/g, '') : '';
    const picker = window.__swaapinCatPickers && window.__swaapinCatPickers[prefix];
    if (picker) picker.setCategory(catId, subId);
  });

  // جزئیات اختصاصی زیردسته
  const rootId = String(data['category_id'] || '').replace(/["\\]/g, '');
  if (rootId) {
    catDetailState = {};
    Object.keys(data).forEach((k) => {
      if (k.indexOf('cf_') === 0 && data[k] !== undefined) catDetailState[k] = data[k];
    });
    renderCategoryDetails();
  }

  ['wz-title', 'wz-desc'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.dispatchEvent(new Event('input', { bubbles: true }));
  });

  applyDealType();

  // بازگشت به همان مرحله‌ای که کاربر مهمان در آن بود
  const step = parseInt(data._step || '1', 10);
  if (step > 1) goToStep(step);
}

function initWizardSubmit() {
  const form = document.getElementById('wizard-form');
  const submitBtn = document.getElementById('wizard-submit-btn');
  if (!form) return;

  form.addEventListener('submit', function(e) {
    if (currentStep !== totalSteps || submitBtn?.disabled) {
      e.preventDefault();
      return;
    }
    for (let step = 1; step < totalSteps; step++) {
      if (!validateCurrentStep(step)) {
        e.preventDefault();
        goToStep(step);
        validateCurrentStepWithMessage();
        return;
      }
    }
    // مهمان: پیش از انتشار باید وارد حساب کاربری شود؛ داده‌های فرم حفظ می‌شود
    if (IS_GUEST) {
      e.preventDefault();
      savePendingListing();
      if (submitBtn) {
        submitBtn.dataset.submitting = '1';
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner" style="width:18px;height:18px;border-width:2px"></span> انتقال به صفحه ورود…';
      }
      const appUrl = document.querySelector('meta[name="app-url"]')?.content || '';
      window.location.href = appUrl + '/auth/login?redirect=' + encodeURIComponent('/listings/create');
      return;
    }

    const count = syncUploadedFilesInput();
    if (count === 0) {
      e.preventDefault();
      goToStep(2);
      showWizardError('لطفاً حداقل یک تصویر برای آگهی انتخاب کنید.');
      return;
    }

    if (submitBtn) {
      submitBtn.dataset.submitting = '1';
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span class="spinner" style="width:18px;height:18px;border-width:2px"></span> در حال انتشار…';
    }
  });
}

function showWizardError(msg) {
  if (typeof showToast === 'function') {
    showToast(msg, 'error');
    return;
  }
  alert(msg);
}

function clearWizardFieldErrors() {
  const root = document.getElementById('step-' + currentStep);
  if (!root) return;
  root.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
  root.querySelectorAll('.wizard-field-error').forEach(el => el.remove());
}

function markGroupError(groupEl, msg, alsoInvalidEl) {
  const host = groupEl || alsoInvalidEl;
  if (!host) return;
  if (groupEl) groupEl.classList.add('is-invalid');
  if (alsoInvalidEl && alsoInvalidEl !== groupEl) alsoInvalidEl.classList.add('is-invalid');
  if (host.querySelector && host.querySelector('.wizard-field-error')) return;
  const err = document.createElement('div');
  err.className = 'invalid-feedback wizard-field-error';
  err.style.cssText = 'display:block;margin-top:6px';
  err.textContent = msg;
  host.appendChild(err);
}

// هر فیلد مشکل‌دار را با پیام دقیق مشخص می‌کند تا کاربر بفهمد چه چیزی را باید اصلاح کند.
function collectStepErrors() {
  const errs = [];
  const add = (el, msg, groupEl) => {
    const group = groupEl || (el && el.closest ? el.closest('.wizard-form-group') : null);
    errs.push({ el, group, msg });
  };

  switch (currentStep) {
    case 1: {
      if (!STORE_MODE && !getDealType()) {
        const sw = document.querySelector('#step-1 .listing-mode-switch');
        add(sw, 'هدف آگهی را انتخاب کنید.', sw);
      }
      break;
    }

    case 2: {
      const title = document.getElementById('wz-title');
      if (!title || title.value.trim().length < 5) add(title, 'عنوان باید حداقل ۵ کاراکتر باشد.');
      const desc = document.getElementById('wz-desc');
      if (!desc || desc.value.trim().length < 20) add(desc, 'توضیحات باید حداقل ۲۰ کاراکتر باشد.');
      if (uploadedFiles.filter(Boolean).length === 0) {
        const zone = document.getElementById('wz-upload-zone');
        add(zone, 'حداقل یک تصویر انتخاب کنید.', zone && zone.closest('.wizard-form-group'));
      }
      const catId = document.getElementById('cat-pick-hidden')?.value || '';
      const catTrigger = document.getElementById('cat-pick-trigger');
      if (!catId) add(catTrigger, 'دسته‌بندی را انتخاب کنید.', catTrigger && catTrigger.closest('.wizard-form-group'));
      const subSel = document.getElementById('wz-subcategory');
      if (catId && subSel && !subSel.value) add(subSel, 'زیردسته را انتخاب کنید.');
      const city = document.getElementById('wz-city');
      if (!city || !city.value.trim()) add(city, 'شهر را انتخاب کنید.');
      const lat = (document.getElementById('wz-latitude')?.value || '').trim();
      const lng = (document.getElementById('wz-longitude')?.value || '').trim();
      if (!lat || !lng) {
        const picker = document.querySelector('#step-2 .listing-location-picker');
        add(picker, 'موقعیت دقیق را روی نقشه مشخص کنید.', picker);
      }
      const nb = (document.getElementById('wz-neighborhood-hidden')?.value
        || document.getElementById('wz-neighborhood')?.value
        || document.getElementById('wz-neighborhood-text')?.value || '').trim();
      if (!nb) {
        const nbGroup = document.querySelector('#step-2 .listing-location-picker__neighborhood');
        add(document.getElementById('wz-neighborhood'), 'محله را انتخاب کنید.', nbGroup);
      }
      break;
    }

    case 3: {
      if (typeof window.swaapinCatalogValid === 'function' && !window.swaapinCatalogValid()) {
        const cp = document.getElementById('catalog-picker');
        add(document.getElementById('catalog-brand'), 'برند و مدل را کامل کنید.', cp);
      }
      currentDetailsSchema().forEach((f) => {
        if (!f.required) return;
        const el = document.getElementById('cf_' + f.key);
        if (!el || !String(el.value || '').trim()) add(el, 'این فیلد الزامی است.');
      });
      break;
    }

    case 4: {
      const mode = STORE_MODE ? 'both' : getDealType();
      const needSell = (mode === 'sell' || mode === 'both');
      const needSwap = (mode === 'swap' || mode === 'both');
      if (needSell) {
        const sp = document.getElementById('wz-sell-price');
        const spRaw = String(document.getElementById('wz-sell-price-value')?.value || '').replace(/[^\d]/g, '');
        if (!sp || !(parseInt(spRaw || '0', 10) > 0)) add(sp, 'قیمت فروش را وارد کنید.');
      }
      break;
    }
  }

  return errs;
}

function validateCurrentStepWithMessage() {
  clearWizardFieldErrors();
  const errs = collectStepErrors();
  if (!errs.length) return true;

  errs.forEach((e) => markGroupError(e.group, e.msg, e.el));

  const first = document.querySelector('#step-' + currentStep + ' .is-invalid');
  if (first && first.scrollIntoView) {
    first.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  return false;
}

function markGroupError(groupEl, msg, alsoInvalidEl) {
  const host = groupEl || alsoInvalidEl;
  if (!host) return;
  if (groupEl) groupEl.classList.add('is-invalid');
  if (alsoInvalidEl && alsoInvalidEl !== groupEl) alsoInvalidEl.classList.add('is-invalid');
  if (host.querySelector && host.querySelector('.wizard-field-error')) return;
  const err = document.createElement('div');
  err.className = 'invalid-feedback wizard-field-error';
  err.style.cssText = 'display:block;margin-top:6px';
  err.textContent = msg;
  host.appendChild(err);
}

// هر فیلد مشکل‌دار را با پیام دقیق مشخص می‌کند تا کاربر بفهمد چه چیزی را باید اصلاح کند.
function collectStepErrors() {
  const errs = [];
  const add = (el, msg, groupEl) => {
    const group = groupEl || (el && el.closest ? el.closest('.wizard-form-group') : null);
    errs.push({ el, group, msg });
  };

  switch (currentStep) {
    case 1: {
      if (!STORE_MODE && !getDealType()) {
        const sw = document.querySelector('#step-1 .listing-mode-switch');
        add(sw, 'هدف آگهی را انتخاب کنید.', sw);
      }
      break;
    }

    case 2: {
      const title = document.getElementById('wz-title');
      const titleLen = title ? [...title.value.trim()].length : 0;
      if (!title || titleLen < 5) add(title, 'عنوان باید حداقل ۵ کاراکتر باشد.');
      else if (titleLen > 200) add(title, 'عنوان نباید بیشتر از ۲۰۰ کاراکتر باشد.');
      const desc = document.getElementById('wz-desc');
      if (!desc || desc.value.trim().length < 20) add(desc, 'توضیحات باید حداقل ۲۰ کاراکتر باشد.');
      if (uploadedFiles.filter(Boolean).length === 0) {
        const zone = document.getElementById('wz-upload-zone');
        add(zone, 'حداقل یک تصویر انتخاب کنید.', zone && zone.closest('.wizard-form-group'));
      }
      const catId = document.getElementById('cat-pick-hidden')?.value || '';
      const catTrigger = document.getElementById('cat-pick-trigger');
      if (!catId) add(catTrigger, 'دسته‌بندی را انتخاب کنید.', catTrigger && catTrigger.closest('.wizard-form-group'));
      const subSel = document.getElementById('wz-subcategory');
      if (catId && subSel && !subSel.value) add(subSel, 'زیردسته را انتخاب کنید.');
      const city = document.getElementById('wz-city');
      if (!city || !city.value.trim()) add(city, 'شهر را انتخاب کنید.');
      const lat = (document.getElementById('wz-latitude')?.value || '').trim();
      const lng = (document.getElementById('wz-longitude')?.value || '').trim();
      if (!lat || !lng) {
        const picker = document.querySelector('#step-2 .listing-location-picker');
        add(picker, 'موقعیت دقیق را روی نقشه مشخص کنید.', picker);
      } else if (Number(lat) < 24 || Number(lat) > 40.5 || Number(lng) < 44 || Number(lng) > 64) {
        const picker = document.querySelector('#step-2 .listing-location-picker');
        add(picker, 'موقعیت انتخاب‌شده خارج از محدوده مجاز است.', picker);
      }
      const nb = (document.getElementById('wz-neighborhood-hidden')?.value
        || document.getElementById('wz-neighborhood')?.value
        || document.getElementById('wz-neighborhood-text')?.value || '').trim();
      const nbGroup = document.querySelector('#step-2 .listing-location-picker__neighborhood');
      if (!nb) {
        add(document.getElementById('wz-neighborhood'), 'محله را انتخاب کنید.', nbGroup);
      } else if ([...nb].length > 120) {
        add(document.getElementById('wz-neighborhood'), 'نام محله نباید بیشتر از ۱۲۰ کاراکتر باشد.', nbGroup);
      }
      break;
    }

    case 3: {
      if (typeof window.swaapinCatalogValid === 'function' && !window.swaapinCatalogValid()) {
        const cp = document.getElementById('catalog-picker');
        add(document.getElementById('catalog-brand'), 'برند و مدل را کامل کنید.', cp);
      }
      currentDetailsSchema().forEach((f) => {
        if (!f.required) return;
        const el = document.getElementById('cf_' + f.key);
        if (!el || !String(el.value || '').trim()) add(el, 'این فیلد الزامی است.');
      });
      break;
    }

    case 4: {
      const mode = STORE_MODE ? 'both' : getDealType();
      const needSell = (mode === 'sell' || mode === 'both');
      const needSwap = (mode === 'swap' || mode === 'both');
      if (needSell) {
        const sp = document.getElementById('wz-sell-price');
        if (!sp || !(parseFloat(sp.value || '0') > 0)) {
          add(sp, 'قیمت فروش را وارد کنید.');
        } else if (!sp.validity.valid) {
          add(sp, 'قیمت فروش وارد‌شده معتبر نیست.');
        }
      }
      break;
    }
  }

  return errs;
}

function validateCurrentStepWithMessage() {
  clearWizardFieldErrors();
  const errs = collectStepErrors();
  if (!errs.length) return true;

  errs.forEach((e) => markGroupError(e.group, e.msg, e.el));

  const first = document.querySelector('#step-' + currentStep + ' .is-invalid');
  if (first && first.scrollIntoView) {
    first.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  return false;
}

function validateCurrentStep(step) {
  const activeStep = currentStep;
  currentStep = step;
  try {
    return collectStepErrors().length === 0;
  } finally {
    currentStep = activeStep;
  }
}

function goToStep(step) {
  if (step < 1 || step > totalSteps) return;
  clearWizardFieldErrors();
  const prevStep = currentStep;

  if (step === 2) {
    setTimeout(() => {
      document.querySelectorAll('.listing-location-picker .listing-location-picker__map')
        .forEach(() => window.dispatchEvent(new Event('resize')));
    }, 120);
  }
  
  // Hide all steps
  document.querySelectorAll('.wizard-step').forEach(el => el.style.display = 'none');
  
  // Show target
  document.getElementById('step-' + step).style.display = 'block';
  currentStep = step;
  document.querySelector('.listing-create-page')?.setAttribute('data-current-step', String(step));
  
  updateStepper();
  updateButtons();
  
  if (step === 3) {
    if (typeof window.swaapinCatalogEnsure === 'function') window.swaapinCatalogEnsure();
    renderCategoryDetails();
    maybeAutoFillDetails(prevStep);
  }

  if (step === 4) {
    applyDealType();
    runWizardAiPricing();
  }

  if (step === 5) {
    populateReview();
  }
}

function updateStepper() {
  // Update the progress line
  const progressEl = document.getElementById('stepper-progress');
  const percentage = ((currentStep - 1) / (totalSteps - 1)) * 100;
  progressEl.style.width = percentage + '%';

  // Update each step indicator
  for (let i = 1; i <= totalSteps; i++) {
    const indicator = document.getElementById('step-' + i + '-indicator');
    const circle = indicator.querySelector('.stepper-circle');
    const icon = circle.querySelector('i');
    
    indicator.classList.remove('active', 'completed');
    
    if (i < currentStep) {
      indicator.classList.add('completed');
      // Show check icon
      icon.style.display = 'flex';
      circle.textContent = '';
      circle.appendChild(icon);
    } else if (i === currentStep) {
      indicator.classList.add('active');
      // Hide check icon
      icon.style.display = 'none';
    } else {
      // Hide check icon
      icon.style.display = 'none';
    }
  }
}

function updateButtons() {
  const backBtn = document.getElementById('wizard-back-btn');
  const nextBtn = document.getElementById('wizard-next-btn');
  const submitBtn = document.getElementById('wizard-submit-btn');

  backBtn.style.display = currentStep > 1 ? 'inline-block' : 'none';
  nextBtn.disabled = !validateCurrentStep(currentStep);
  if (submitBtn.dataset.submitting !== '1') {
    submitBtn.disabled = currentStep !== totalSteps ||
      ![1, 2, 3, 4].every(validateCurrentStep);
  }
  
  if (currentStep === totalSteps) {
    nextBtn.style.display = 'none';
    submitBtn.style.display = 'inline-block';
  } else {
    nextBtn.style.display = 'inline-block';
    submitBtn.style.display = 'none';
  }
}

function populateReview() {
  const mode = STORE_MODE ? 'both' : getDealType();
  const needSell = (mode === 'sell' || mode === 'both');
  const needSwap = (mode === 'swap' || mode === 'both');

  const goalLabels = { swap: 'معاوضه', sell: 'فروش', both: 'فروش یا معاوضه' };
  document.getElementById('wz-review-goal').textContent = goalLabels[mode] || 'نامشخص';

  // اطلاعات اصلی
  document.getElementById('wz-review-title').textContent = document.getElementById('wz-title').value;
  document.getElementById('wz-review-desc').textContent = document.getElementById('wz-desc').value;

  const catLabel = document.getElementById('cat-pick-label');
  const catHidden = document.getElementById('cat-pick-hidden');
  const catText = (catHidden?.value && catLabel?.textContent) ? catLabel.textContent.trim() : '';
  document.getElementById('wz-review-category').textContent =
    (catText && !catText.includes('انتخاب')) ? catText : 'انتخاب نشده';

  const schema = currentDetailsSchema();
  const condField = schema.find((f) => (f.column === 'condition') || f.key === 'condition');
  const condSection = document.getElementById('wz-review-condition-section');
  const condEl = document.getElementById('cf_condition');
  if (condField && condEl && condEl.value) {
    condSection.style.display = '';
    document.getElementById('wz-review-condition').textContent =
      (SWAAPIN_CONDITION_LABELS && SWAAPIN_CONDITION_LABELS[condEl.value]) || condEl.value;
  } else {
    condSection.style.display = 'none';
  }

  const detailsSection = document.getElementById('wz-review-details-section');
  const detailsEl = document.getElementById('wz-review-details');
  const parts = [];
  schema.forEach((f) => {
    if (f.key === 'condition' || f.column === 'condition') return;
    const el = document.getElementById('cf_' + f.key);
    if (!el) return;
    const val = String(el.value || '').trim();
    if (val === '') return;
    const display = (f.type === 'select' && f.options && f.options[val] !== undefined) ? f.options[val] : val;
    parts.push(f.label + ': ' + display);
  });
  if (parts.length) {
    detailsSection.style.display = '';
    detailsEl.textContent = parts.join(' • ');
  } else {
    detailsSection.style.display = 'none';
    detailsEl.textContent = '';
  }

  const cityVal = document.getElementById('wz-city').value;
  document.getElementById('wz-review-city').textContent = cityVal || 'نامشخص';
  const neighborhoodVal = document.getElementById('wz-neighborhood-hidden')?.value
    || document.getElementById('wz-neighborhood')?.value
    || document.getElementById('wz-neighborhood-text')?.value
    || '';
  const latVal = document.getElementById('wz-latitude')?.value || '';
  const lngVal = document.getElementById('wz-longitude')?.value || '';
  document.getElementById('wz-review-neighborhood').textContent = neighborhoodVal
    ? `محله ${neighborhoodVal}${latVal && lngVal ? ` — ${latVal}, ${lngVal}` : ''}`
    : 'موقعیت روی نقشه انتخاب نشده';

  // قیمت فروش
  const sellSection = document.getElementById('wz-review-sell-section');
  sellSection.style.display = needSell ? '' : 'none';
  if (needSell) {
    const sellVal = String(document.getElementById('wz-sell-price-value')?.value || '0').replace(/[^\d]/g, '');
    document.getElementById('wz-review-sell-price').textContent =
      new Intl.NumberFormat('fa-IR').format(parseInt(sellVal || '0', 10)) + ' تومان';
  }

  // کالای موردنظر
  const wantDescSection = document.getElementById('wz-review-wantdesc-section');
  const wantDesc = document.getElementById('wz-want-desc')?.value || '';
  wantDescSection.style.display = needSwap ? '' : 'none';
  if (needSwap) {
    const wantDescEl = document.getElementById('wz-review-want-desc');
    if (wantDescEl) wantDescEl.textContent = wantDesc || 'نوشته نشده';
  }

  // قیمت تخمینی معاوضه
  const swapSection = document.getElementById('wz-review-swap-section');
  swapSection.style.display = needSwap ? '' : 'none';
  if (needSwap) {
    const customRaw = (document.getElementById('wz-custom-value')?.value || '').replace(/[^\d]/g, '');
    const finalPrice = customRaw || document.getElementById('wz-estimated-value')?.value || '0';
    document.getElementById('wz-review-swap-price').textContent =
      new Intl.NumberFormat('fa-IR').format(parseInt(finalPrice || '0', 10)) + ' تومان';
  }

  // تصاویر
  const imgGrid = document.getElementById('wz-review-images');
  imgGrid.innerHTML = '';
  uploadedFiles.forEach((file, idx) => {
    if (!file) return;
    const preview = document.getElementById('wz-preview-' + idx);
    if (preview) {
      const img = preview.querySelector('img');
      if (img) {
        const clone = document.createElement('img');
        clone.src = img.src;
        imgGrid.appendChild(clone);
      }
    }
  });
}

// Event listeners for buttons
document.getElementById('wizard-back-btn').addEventListener('click', () => {
  if (currentStep > 1) {
    goToStep(currentStep - 1);
  }
});

document.getElementById('wizard-next-btn').addEventListener('click', () => {
  if (!validateCurrentStepWithMessage()) {
    return;
  }

  if (currentStep < totalSteps) {
    goToStep(currentStep + 1);
  }
});
</script>

<?php render_footer(); ?>
