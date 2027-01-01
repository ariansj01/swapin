<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/geo.php';

$user = require_auth();
$uid  = $user['id'];
$id   = (int)($_GET['id'] ?? 0);
$listingProviderType = is_store_seller($user) ? user_provider_type($user) : 'normal_store';

// Load listing and verify ownership
$listing = DB::fetch(
    'SELECT * FROM listings WHERE id = ? AND user_id = ? AND status = "active"',
    [$id, $uid]
);

if (!$listing) {
    header('Location: ' . APP_URL . '/listings/my');
    exit;
}

// Existing images
$images = DB::fetchAll(
    'SELECT * FROM listing_images WHERE listing_id = ? ORDER BY is_primary DESC, sort_order',
    [$id]
);

$categories = DB::fetchAll(
    'SELECT c.*, p.name AS parent_name FROM categories c
     LEFT JOIN categories p ON p.id = c.parent_id
     WHERE c.is_active = 1 ORDER BY COALESCE(p.sort_order, c.sort_order), c.sort_order'
);

$errors = [];
$vals   = [
    'title'           => $listing['title'],
    'category_id'     => $listing['category_id'],
    'description'     => $listing['description'],
    'condition'       => $listing['condition'],
    'estimated_value' => $listing['estimated_value'],
    'want_in_return'  => $listing['want_in_return'],
    'want_type'       => $listing['want_type'],
    'listing_mode'    => $listing['listing_mode'] ?? 'swap',
    'deal_type'       => $listing['deal_type'] ?? ($listing['listing_mode'] ?? 'swap'),
    'sell_price'      => $listing['sell_price'] ?? 0,
    'city'            => $listing['city'] ?? '',
    'latitude'        => $listing['latitude'] ?? '',
    'longitude'       => $listing['longitude'] ?? '',
    'neighborhood'    => $listing['neighborhood'] ?? '',
];
$listingAttrValues = listing_attrs_decode($listing['listing_attrs'] ?? null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    $vals['title']           = clean($_POST['title']           ?? '');
    $vals['category_id']     = (int)($_POST['category_id']     ?? 0);
    $vals['want_category_id'] = (int)($_POST['want_category_id'] ?? 0);
    $vals['description']     = mask_contact_numbers(clean($_POST['description'] ?? ''));
    $vals['condition']       = clean($_POST['condition']       ?? 'good');
    $vals['estimated_value'] = (float)($_POST['estimated_value'] ?? 0);
    $vals['estimated_value'] = max(0, min($vals['estimated_value'], 999999999999.99));
    $vals['want_in_return']  = clean($_POST['want_in_return']  ?? '');
    $vals['want_type']       = clean($_POST['want_type']       ?? 'any');
    $vals['deal_type']       = clean($_POST['deal_type']       ?? ($_POST['listing_mode'] ?? 'swap'));
    $vals['listing_mode']    = clean($_POST['listing_mode'] ?? $vals['deal_type']);
    $vals['sell_price']      = max(0, min((float)($_POST['sell_price']    ?? 0), 99999999999999.00));
    $vals['city']            = clean($_POST['city']            ?? '');
    $vals['latitude']        = clean($_POST['latitude']        ?? '');
    $vals['longitude']       = clean($_POST['longitude']       ?? '');
    $vals['neighborhood']    = clean($_POST['neighborhood']    ?? '');

    // Validate (same rules as create.php)
    if (mb_strlen($vals['title']) < 5)
        $errors['title'] = 'عنوان باید حداقل ۵ کاراکتر باشد.';
    if (mb_strlen($vals['title']) > 200)
        $errors['title'] = 'عنوان باید کمتر از ۲۰۰ کاراکتر باشد.';
    if (!$vals['category_id'])
        $errors['category_id'] = 'لطفاً دسته‌بندی را انتخاب کنید.';
    if ($vals['category_id'] && !wizard_validate_category_id($vals['category_id']))
        $errors['category_id'] = 'دسته‌بندی انتخاب‌شده نامعتبر است.';
    if (!$vals['want_category_id'] && in_array($vals['listing_mode'], ['swap', 'both'], true))
        $errors['want_category_id'] = 'لطفاً دسته‌بندی درخواستی را انتخاب کنید.';
    if (mb_strlen($vals['description']) < 20)
        $errors['description'] = 'توضیحات باید حداقل ۲۰ کاراکتر باشد.';
    if (!in_array($vals['condition'], ['new','like_new','good','fair','poor'], true))
        $errors['condition'] = 'وضعیت نامعتبر است.';
    if (mb_strlen($vals['want_in_return']) < 10)
        $errors['want_in_return'] = 'لطفاً بنویسید چه چیزی می‌خواهید (حداقل ۱۰ کاراکتر).';
    if (!in_array($vals['want_type'], ['item','service','credit','any'], true))
        $errors['want_type'] = 'نوع معامله نامعتبر است.';
    if (is_store_seller($user) && $vals['sell_price'] <= 0)
        $errors['sell_price'] = 'قیمت فروش برای فروشگاه‌ها الزامی است.';

    $location = listing_location_from_request($vals);
    foreach (validate_listing_location($location) as $field => $msg) {
        $errors[$field] = $msg;
    }
    $vals = array_merge($vals, $location);

    $contentErrors = validate_listing_content([
        'title'           => $vals['title'],
        'description'     => $vals['description'],
        'want_in_return'  => $vals['want_in_return'],
    ]);
    foreach ($contentErrors as $field => $msg) {
        if (!isset($errors[$field])) $errors[$field] = $msg;
    }

    if (empty($errors)) {
        $reviewUpdate = ($listing['review_status'] ?? 'approved') === 'approved'
            ? ['review_status' => 'pending', 'review_note' => null]
            : [];

        $listingAttrs = listing_attrs_from_input($listingProviderType, $_POST);
        DB::update('listings', array_merge([
            'category_id'     => $vals['category_id'],
            'want_category_id' => $vals['want_category_id'] ?: null,
            'title'           => $vals['title'],
            'description'     => $vals['description'],
            'condition'       => $vals['condition'],
            'estimated_value' => $vals['estimated_value'] ?: 0,
            'want_in_return'  => $vals['want_in_return'],
            'want_type'       => $vals['want_type'],
            'listing_mode'    => $vals['listing_mode'],
            'deal_type'       => $vals['deal_type'],
            'sell_price'      => in_array($vals['listing_mode'], ['sell','both'], true) ? $vals['sell_price'] : 0,
            'city'            => $vals['city'] ?: null,
        ], listing_location_db_payload($location), listing_attrs_db_payload($listingAttrs), $reviewUpdate), 'id = ? AND user_id = ?', [$id, $uid]);

        // Handle image deletions
        $deleteIds = $_POST['delete_images'] ?? [];
        foreach ($deleteIds as $imgId) {
            $imgId = (int)$imgId;
            $img   = DB::fetch('SELECT filename FROM listing_images WHERE id = ? AND listing_id = ?', [$imgId, $id]);
            if ($img) {
                $path = UPLOAD_DIR . $img['filename'];
                if (file_exists($path)) unlink($path);
                DB::query('DELETE FROM listing_images WHERE id = ?', [$imgId]);
            }
        }

        // Handle new image uploads
        $currentCount = (int)(DB::fetch('SELECT COUNT(*) AS c FROM listing_images WHERE listing_id = ?', [$id])['c'] ?? 0);
        if (!empty($_FILES['images']['name'][0])) {
            foreach ($_FILES['images']['tmp_name'] as $i => $tmp) {
                if ($currentCount >= MAX_IMAGES) break;
                $file = [
                    'name'     => $_FILES['images']['name'][$i],
                    'tmp_name' => $tmp,
                    'error'    => $_FILES['images']['error'][$i],
                    'size'     => $_FILES['images']['size'][$i],
                ];
                $filename = upload_image($file, 'listing');
                if ($filename) {
                    $isPrimary = ($currentCount === 0) ? 1 : 0;
                    DB::insert('listing_images', [
                        'listing_id' => $id,
                        'filename'   => $filename,
                        'is_primary' => $isPrimary,
                        'sort_order' => $currentCount,
                    ]);
                    $currentCount++;
                }
            }
        }

        // Ensure at least one image is marked primary
        $primaryCheck = DB::fetch('SELECT id FROM listing_images WHERE listing_id = ? AND is_primary = 1 LIMIT 1', [$id]);
        if (!$primaryCheck) {
            $firstImg = DB::fetch('SELECT id FROM listing_images WHERE listing_id = ? ORDER BY sort_order LIMIT 1', [$id]);
            if ($firstImg) {
                DB::query('UPDATE listing_images SET is_primary = 1 WHERE id = ?', [$firstImg['id']]);
            }
        }

        require_once __DIR__ . '/../includes/behavior.php';
        behavior_record_business_event('listing_edit', (int)$uid, 'listing', $id, [
            'category_id' => (int)$vals['category_id'],
        ]);

        header('Location: ' . listing_url($id, (string)($vals['title'] ?? '')) . '?edited=1');
        exit;
    }

    // Reload images after possible deletions on validation fail
    $images = DB::fetchAll(
        'SELECT * FROM listing_images WHERE listing_id = ? ORDER BY is_primary DESC, sort_order',
        [$id]
    );
}

render_head('ویرایش آگهی — ' . $listing['title'], '', ['body_class' => 'page-listing-wizard']);
render_navbar($user);
?>

<?php if (isset($_GET['edited'])): ?>
<div class="alert alert-success" style="border-radius:0;border-inline-start:0;border-inline-end:0">
  <div class="container"><i class="bi bi-check-circle-fill"></i> آگهی با موفقیت به‌روزرسانی شد!</div>
</div>
<?php endif; ?>

<div class="section-sm">
  <div class="container-md">

    <div class="mb-6">
      <a href="<?= h(listing_url($id, (string)($listing['title'] ?? ''))) ?>" style="color:var(--text-muted);font-size:.875rem">
        <i class="bi bi-arrow-right"></i> بازگشت به آگهی
      </a>
      <h2 class="mt-3">ویرایش آگهی</h2>
      <p style="color:var(--text-muted)">جزئیات آگهی خود را به‌روزرسانی کنید</p>
    </div>

    <?php if (!empty($errors)): ?>
    <div class="alert alert-danger mb-6">
      <i class="bi bi-exclamation-circle"></i>
      <div>لطفاً <strong><?= count($errors) ?></strong> خطای زیر را قبل از ذخیره برطرف کنید.</div>
    </div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data" id="edit-form" novalidate>
    <?= csrf_field() ?>

      <!-- ── Step 1: Listing Details ── -->
      <div class="card mb-5">
        <div class="card-header">
          <h3 style="margin:0;font-size:1.0625rem">
            <i class="bi bi-info-circle" style="color:var(--primary)"></i> جزئیات آگهی
          </h3>
        </div>
        <div class="card-body">

          <div class="form-group">
            <label class="form-label" for="title">عنوان <span class="required">*</span></label>
            <input type="text" class="form-control <?= isset($errors['title']) ? 'is-invalid' : '' ?>"
                   id="title" name="title" value="<?= h($vals['title']) ?>"
                   placeholder="مثلاً آیفون ۱۳ پرو مکس ۲۵۶ گیگ" maxlength="200" required>
            <?php if (isset($errors['title'])): ?>
            <div class="invalid-feedback"><?= h($errors['title']) ?></div>
            <?php endif; ?>
            <div class="form-hint"><span id="title-count"><?= mb_strlen($vals['title']) ?></span>/200 کاراکتر</div>
          </div>

          <div style="display:grid;grid-template-columns:1fr 1fr;gap:var(--sp-5)">
            <div class="form-group">
              <label class="form-label" for="category_id">دسته‌بندی <span class="required">*</span></label>
              <select class="form-control <?= isset($errors['category_id']) ? 'is-invalid' : '' ?>"
                      id="category_id" name="category_id" required>
                <option value="">انتخاب دسته‌بندی…</option>
                <?= render_wizard_category_options($categories, (int)$vals['category_id']) ?>
              </select>
              <?php if (isset($errors['category_id'])): ?>
              <div class="invalid-feedback"><?= h($errors['category_id']) ?></div>
              <?php endif; ?>
            </div>

            <div class="form-group">
              <label class="form-label" for="condition">وضعیت <span class="required">*</span></label>
              <select class="form-control" id="condition" name="condition">
                <?php foreach (['new','like_new','good','fair','poor'] as $v): ?>
                <option value="<?= $v ?>" <?= $vals['condition'] === $v ? 'selected' : '' ?>><?= condition_label($v) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label" for="description">توضیحات <span class="required">*</span></label>
            <textarea class="form-control <?= isset($errors['description']) ? 'is-invalid' : '' ?>"
                      id="description" name="description" rows="5"
                      placeholder="کالا را با جزئیات توضیح دهید…" required><?= h($vals['description']) ?></textarea>
            <?php if (isset($errors['description'])): ?>
            <div class="invalid-feedback"><?= h($errors['description']) ?></div>
            <?php endif; ?>
            <div class="form-hint"><span id="desc-count"><?= mb_strlen($vals['description']) ?></span> کاراکتر</div>
          </div>

          <div style="display:grid;grid-template-columns:1fr;gap:var(--sp-5)">
            <div class="form-group">
              <label class="form-label" for="estimated_value">ارزش تقریبی (<?= CREDIT_UNIT ?>)</label>
              <input type="number" class="form-control" id="estimated_value" name="estimated_value"
                     value="<?= h((string)(int)$vals['estimated_value']) ?>"
                     placeholder="0" min="0" step="1">
              <div class="form-hint">برای تطبیق هوشمند کمک می‌کند</div>
            </div>

            <div class="form-group">
              <label class="form-label" for="city">شهر <span class="required">*</span></label>
              <select id="city" name="city" class="form-control <?= isset($errors['city']) ? 'is-invalid' : '' ?>">
                <option value="">انتخاب شهر</option>
                <?= render_city_options($vals['city']) ?>
              </select>
              <?php if (isset($errors['city'])): ?>
              <div class="invalid-feedback"><?= h($errors['city']) ?></div>
              <?php endif; ?>
            </div>

            <?php
            $picker = [
                'prefix'         => 'edit',
                'city'           => $vals['city'],
                'latitude'       => $vals['latitude'],
                'longitude'      => $vals['longitude'],
                'neighborhood'   => $vals['neighborhood'],
                'errors'         => $errors,
                'city_select_id' => 'city',
                'control_class'  => 'form-control',
                'label_class'    => 'form-label',
                'input_class'    => 'form-control',
            ];
            include __DIR__ . '/../includes/listing_location_picker.php';
            ?>

            <?= render_listing_type_fields($listingProviderType, array_merge($listingAttrValues, listing_attrs_from_input($listingProviderType, $_POST ?? [])), 'form') ?>
          </div>

        </div>
      </div>

      <!-- ── Step 2: Photos ── -->
      <div class="card mb-5">
        <div class="card-header">
          <h3 style="margin:0;font-size:1.0625rem">
            <i class="bi bi-images" style="color:var(--primary)"></i> تصاویر
          </h3>
        </div>
        <div class="card-body">

          <!-- Existing images -->
          <?php if ($images): ?>
          <div class="mb-5">
            <p class="fs-sm" style="color:var(--text-muted);margin-bottom:var(--sp-3)">
              تصاویر فعلی — برای حذف تیک بزنید:
            </p>
            <div style="display:flex;flex-wrap:wrap;gap:var(--sp-3)">
              <?php foreach ($images as $img): ?>
              <div style="position:relative;width:96px">
                <img src="<?= UPLOAD_URL . h($img['filename']) ?>" alt="تصویر آگهی"
                     style="width:96px;height:88px;object-fit:cover;border-radius:var(--radius-md);border:2px solid <?= $img['is_primary'] ? 'var(--primary)' : 'var(--border)' ?>">
                <?php if ($img['is_primary']): ?>
                <span style="position:absolute;top:4px;inset-inline-start:4px;font-size:.6rem;background:var(--primary);color:#fff;padding:2px 5px;border-radius:3px;font-weight:700">اصلی</span>
                <?php endif; ?>
                <label style="display:flex;align-items:center;gap:4px;margin-top:var(--sp-1);font-size:.75rem;color:var(--danger);cursor:pointer">
                  <input type="checkbox" name="delete_images[]" value="<?= $img['id'] ?>">
                  حذف
                </label>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endif; ?>

          <!-- Upload new -->
          <?php $remaining = MAX_IMAGES - count($images); ?>
          <?php if ($remaining > 0): ?>
          <div class="upload-zone" id="upload-zone" onclick="document.getElementById('images').click()">
            <i class="bi bi-cloud-upload"></i>
            <p style="font-weight:600;color:var(--text-secondary);margin-bottom:var(--sp-1)">
              افزودن تصویر
            </p>
            <p class="fs-sm" style="color:var(--text-muted)">
              تا <?= $remaining ?> تصویر دیگر — JPG، PNG یا WEBP، حداکثر ۵ مگابایت
            </p>
            <input type="file" id="images" name="images[]" multiple accept="image/*" style="display:none">
          </div>
          <div class="image-preview-grid" id="preview-grid"></div>
          <?php else: ?>
          <div class="alert alert-info">
            <i class="bi bi-info-circle"></i>
            حداکثر <?= MAX_IMAGES ?> تصویر مجاز است. برای افزودن تصویر جدید، ابتدا تصاویر فعلی را حذف کنید.
          </div>
          <?php endif; ?>

        </div>
      </div>

      <!-- ── Step 3: Trade Terms ── -->
      <div class="card mb-6">
        <div class="card-header">
          <h3 style="margin:0;font-size:1.0625rem">
            <i class="bi bi-arrow-left-right" style="color:var(--primary)"></i> شرایط معامله
          </h3>
        </div>
        <div class="card-body">

          <div class="form-group">
            <label class="form-label">نوع معامله <span class="required">*</span></label>
            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:var(--sp-3)">
              <?php
              $modes = [
                  'swap' => ['bi-arrow-left-right', 'معاوضه'],
                  'sell' => ['bi-cash-coin', 'فروش'],
                  'both' => ['bi-arrow-repeat', 'معاوضه یا فروش']
              ];
              foreach ($modes as $m => [$icon, $label]):
                $sel = $vals['deal_type'] === $m;
              ?>
              <label style="cursor:pointer">
                <input type="radio" name="deal_type" value="<?= $m ?>" <?= $sel ? 'checked' : '' ?> style="display:none" onchange="document.getElementsByName('listing_mode')[0].value='<?= $m ?>'">
                <div class="trade-type-btn <?= $sel ? 'selected' : '' ?>"
                     style="text-align:center;padding:var(--sp-4);border:2px solid <?= $sel ? 'var(--primary)' : 'var(--border)' ?>;border-radius:var(--radius-md);background:<?= $sel ? 'rgba(26,107,74,.05)' : '' ?>;transition:all var(--duration)">
                  <i class="bi <?= $icon ?>" style="font-size:1.5rem;color:<?= $sel ? 'var(--primary)' : 'var(--text-muted)' ?>;display:block;margin-bottom:var(--sp-2)"></i>
                  <span style="font-size:.8125rem;font-weight:600;color:<?= $sel ? 'var(--primary)' : 'var(--text-secondary)' ?>"><?= $label ?></span>
                </div>
              </label>
              <?php endforeach; ?>
            </div>
            <input type="hidden" name="listing_mode" value="<?= h($vals['listing_mode']) ?>">
          </div>

          <div class="form-group" id="edit-sell-price">
            <label class="form-label" for="sell_price">قیمت فروش (تومان)</label>
            <input type="number" name="sell_price" id="sell_price" class="form-control"
                   value="<?= h((string)$vals['sell_price']) ?>" min="0" step="1000">
            <?php if (is_store_seller($user)): ?>
            <div class="form-hint">فروشگاه‌ها باید قیمت فروش را مشخص کنند تا کاربران بتوانند نقدی خرید کنند.</div>
            <?php else: ?>
            <div class="form-hint">اختیاری — اگر می‌خواهید امکان خرید نقدی هم برای کاربران فعال باشد، قیمت را وارد کنید.</div>
            <?php endif; ?>
          </div>

          <div class="form-group">
            <label class="form-label">به دنبال چه چیزی هستید؟ <span class="required">*</span></label>
            <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:var(--sp-3);margin-bottom:var(--sp-4)">
              <?php
              $types = ['any'=>['bi-stars','هر معامله‌ای'],'item'=>['bi-box','یک کالا'],'service'=>['bi-tools','یک خدمت'],'credit'=>['bi-wallet2','اعتبار ' . CREDIT_UNIT]];
              foreach ($types as $v => [$icon, $label]):
                $sel = $vals['want_type'] === $v;
              ?>
              <label style="cursor:pointer">
                <input type="radio" name="want_type" value="<?= $v ?>" <?= $sel ? 'checked' : '' ?> style="display:none" class="want-radio">
                <div class="trade-type-btn <?= $sel ? 'selected' : '' ?>"
                     style="text-align:center;padding:var(--sp-4);border:2px solid <?= $sel ? 'var(--primary)' : 'var(--border)' ?>;border-radius:var(--radius-md);background:<?= $sel ? 'rgba(26,107,74,.05)' : '' ?>;transition:all var(--duration)">
                  <i class="bi <?= $icon ?>" style="font-size:1.5rem;color:<?= $sel ? 'var(--primary)' : 'var(--text-muted)' ?>;display:block;margin-bottom:var(--sp-2)"></i>
                  <span style="font-size:.8125rem;font-weight:600;color:<?= $sel ? 'var(--primary)' : 'var(--text-secondary)' ?>"><?= $label ?></span>
                </div>
              </label>
              <?php endforeach; ?>
            </div>

            <div id="want-category-select-wrapper" style="<?= in_array($vals['want_type'], ['item', 'any']) ? '' : 'display:none' ?>">
                <label class="form-label" for="want_category_id">دسته‌بندی درخواستی <span class="required">*</span></label>
                <select class="form-control <?= isset($errors['want_category_id']) ? 'is-invalid' : '' ?>"
                        id="want_category_id" name="want_category_id">
                    <option value="">انتخاب دسته‌بندی درخواستی…</option>
                    <?= render_wizard_category_options([], (int)$vals['want_category_id']) ?>
                </select>
                <?php if (isset($errors['want_category_id'])): ?>
                <div class="invalid-feedback"><?= h($errors['want_category_id']) ?></div>
                <?php endif; ?>
                <div class="form-hint">انتخاب دقیق دسته‌بندی به تطبیق هوشمند آگهی شما کمک می‌کند</div>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label" for="want_in_return">
              توضیح آنچه می‌خواهید <span class="required">*</span>
            </label>
            <textarea class="form-control <?= isset($errors['want_in_return']) ? 'is-invalid' : '' ?>"
                      id="want_in_return" name="want_in_return" rows="3"
                      placeholder="مثلاً لپ‌تاپ خوب، هدست گیمینگ یا اعتبار <?= CREDIT_UNIT ?>…"
                      required><?= h($vals['want_in_return']) ?></textarea>
            <?php if (isset($errors['want_in_return'])): ?>
            <div class="invalid-feedback"><?= h($errors['want_in_return']) ?></div>
            <?php endif; ?>
            <div class="form-hint">هرچه دقیق‌تر بنویسید، پیشنهادهای مرتبط‌تری دریافت می‌کنید</div>
          </div>

        </div>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:var(--sp-3)">
        <a href="<?= h(listing_url($id, (string)($listing['title'] ?? ''))) ?>" class="btn btn-ghost">
          <i class="bi bi-x"></i> انصراف
        </a>
        <button type="submit" class="btn btn-primary btn-lg" id="submit-btn">
          <i class="bi bi-check-circle"></i>
          <span id="btn-text">ذخیره تغییرات</span>
          <span id="btn-spinner" class="spinner" style="display:none;width:18px;height:18px;border-width:2px;border-color:rgba(255,255,255,.3);border-top-color:#fff"></span>
        </button>
      </div>

    </form>
  </div>
</div>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<link rel="stylesheet" href="<?= APP_URL ?>/src/css/listing-location.css?v=<?= filemtime(__DIR__ . '/../src/css/listing-location.css') ?>">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="<?= APP_URL ?>/src/js/listing-location.js?v=<?= filemtime(__DIR__ . '/../src/js/listing-location.js') ?>"></script>

<script>
// Character counters
const titleInput = document.getElementById('title');
const descInput  = document.getElementById('description');
if (titleInput) titleInput.addEventListener('input', () => {
  document.getElementById('title-count').textContent = titleInput.value.length;
});
if (descInput) descInput.addEventListener('input', () => {
  document.getElementById('desc-count').textContent = descInput.value.length;
});

// New image preview (same as create.php)
const zone  = document.getElementById('upload-zone');
const input = document.getElementById('images');
const grid  = document.getElementById('preview-grid');
let newFiles = [];

if (input) {
  input.addEventListener('change', () => addFiles(input.files));
}
if (zone) {
  zone.addEventListener('dragover',  e => { e.preventDefault(); zone.classList.add('dragging'); });
  zone.addEventListener('dragleave', () => zone.classList.remove('dragging'));
  zone.addEventListener('drop', e => {
    e.preventDefault();
    zone.classList.remove('dragging');
    addFiles(e.dataTransfer.files);
  });
}

function addFiles(files) {
  const remaining = <?= $remaining ?? 0 ?>;
  for (const f of files) {
    if (newFiles.length >= remaining) break;
    if (!f.type.match('image.*')) continue;
    newFiles.push(f);
    const reader = new FileReader();
    const idx = newFiles.length - 1;
    reader.onload = e => renderPreview(e.target.result, idx);
    reader.readAsDataURL(f);
  }
  syncInput();
}

function renderPreview(src, idx) {
  if (!grid) return;
  const wrap = document.createElement('div');
  wrap.className = 'preview-img-wrap';
  wrap.id = 'prev-' + idx;
  wrap.innerHTML = `<img src="${src}"><button type="button" class="preview-img-remove" onclick="removeImg(${idx})"><i class="bi bi-x"></i></button>`;
  grid.appendChild(wrap);
}

function removeImg(idx) {
  newFiles[idx] = null;
  const el = document.getElementById('prev-' + idx);
  if (el) el.remove();
  syncInput();
}

function syncInput() {
  if (!input) return;
  const dt = new DataTransfer();
  newFiles.filter(Boolean).forEach(f => dt.items.add(f));
  input.files = dt.files;
}

// Trade type selection highlight
document.querySelectorAll('.want-radio').forEach(radio => {
  radio.addEventListener('change', () => {
    document.querySelectorAll('.trade-type-btn').forEach(btn => {
      btn.style.borderColor = 'var(--border)';
      btn.style.background  = '';
      btn.querySelector('i').style.color = 'var(--text-muted)';
      btn.querySelector('span').style.color = 'var(--text-secondary)';
    });
    const btn = radio.nextElementSibling;
    btn.style.borderColor = 'var(--primary-light)';
    btn.style.background  = 'rgba(0,174,239,.05)';
    btn.querySelector('i').style.color = 'var(--primary-light)';
    btn.querySelector('span').style.color = 'var(--primary-light)';

    // Show/hide category select based on want_type
    const wrapper = document.getElementById('want-category-select-wrapper');
    if (wrapper) {
      wrapper.style.display = (radio.value === 'item' || radio.value === 'any') ? 'block' : 'none';
    }
  });
});

// Loading state on submit
document.getElementById('edit-form').addEventListener('submit', function() {
  document.getElementById('btn-text').style.display    = 'none';
  document.getElementById('btn-spinner').style.display = 'inline-block';
  document.getElementById('submit-btn').disabled = true;
});
</script>

<?php render_footer(); ?>
