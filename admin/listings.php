<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/admin_layout.php';
require_once __DIR__ . '/../includes/ai_moderation.php';
require_once __DIR__ . '/../includes/promotion_service.php';
require_once __DIR__ . '/../includes/seo.php';

$admin = require_admin();
admin_require_permission('listings');
$id    = (int)($_GET['id'] ?? 0);
$filter = clean($_GET['filter'] ?? 'pending');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify_or_fail();
    $listingId = (int)($_POST['listing_id'] ?? 0);
    $action    = clean($_POST['action'] ?? '');
    $note      = clean($_POST['note'] ?? '');

    if ($action === 'approve' && $listingId) {
        admin_approve_listing($listingId, $note);
        ai_mod_mark_admin_action($listingId, 'approved', (int)$admin['id'], $note);
        admin_set_flash('آگهی تأیید و منتشر شد.');
    } elseif ($action === 'reject' && $listingId) {
        if (mb_strlen($note) < 5) {
            admin_set_flash('برای رد آگهی، دلیل را بنویسید (حداقل ۵ کاراکتر).', 'error');
        } else {
            admin_reject_listing($listingId, $note);
            ai_mod_mark_admin_action($listingId, 'rejected', (int)$admin['id'], $note);
            admin_set_flash('آگهی رد شد.');
        }
    } elseif ($action === 'delete' && $listingId) {
        admin_delete_listing($listingId);
        admin_set_flash('آگهی حذف شد.');
    } elseif ($action === 'rerun_ai' && $listingId) {
        ai_mod_review_listing($listingId);
        admin_set_flash('بررسی هوش مصنوعی مجدداً انجام شد.');
    } elseif ($action === 'promote' && $listingId) {
        try {
            $plan   = clean($_POST['plan'] ?? 'vip');
            $months = max(1, (int)($_POST['months'] ?? 12));
            $result = admin_apply_listing_promotion($listingId, $plan, $months * 30 * 24);
            admin_set_flash('آگهی با پلن «' . $result['plan_name'] . '» تا ' . persian_date($result['ends_at']) . ' ویژه شد.');
        } catch (Throwable $e) {
            admin_set_flash($e->getMessage(), 'error');
        }
    } elseif ($action === 'save_redirect' && $listingId) {
        // ثبت مقصد ۳۰۱ تأییدشده برای آگهی غیرفعال (سند — Q17).
        // فقط صفحهٔ مشخص مجاز است؛ صفحهٔ اصلی یا آدرس نامعتبر پذیرفته نمی‌شود.
        $target = trim((string)($_POST['target_url'] ?? ''));
        $reason = clean($_POST['reason'] ?? '');
        $path   = trim((string) parse_url($target, PHP_URL_PATH), '/');
        $valid  = $target !== '' && mb_strlen($target) <= 255
            && (str_starts_with($target, '/') || str_starts_with($target, 'http://') || str_starts_with($target, 'https://'))
            && $path !== '';
        if (!$valid) {
            admin_set_flash('مقصد نامعتبر است؛ آدرس باید یک صفحهٔ مشخص (نه صفحهٔ اصلی) و مرتبط باشد.', 'error');
        } else {
            try {
                DB::query(
                    'INSERT INTO listing_redirects (listing_id, target_url, reason, approved_by)
                     VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE target_url = VALUES(target_url), reason = VALUES(reason), approved_by = VALUES(approved_by)',
                    [$listingId, $target, $reason !== '' ? $reason : null, (int)$admin['id']]
                );
                admin_set_flash('مقصد ۳۰۱ برای این آگهی ثبت شد.');
            } catch (Throwable $e) {
                admin_set_flash('ثبت مقصد ممکن نشد.', 'error');
            }
        }
    } elseif ($action === 'delete_redirect' && $listingId) {
        try {
            DB::query('DELETE FROM listing_redirects WHERE listing_id = ?', [$listingId]);
            admin_set_flash('مقصد ۳۰۱ حذف شد؛ آگهی پس از پایان مهلت ۴۱۰ خواهد داد.');
        } catch (Throwable $e) {
            admin_set_flash('حذف مقصد ممکن نشد.', 'error');
        }
    }
    header('Location: ' . APP_URL . '/admin/listings.php' . ($listingId && $action !== 'delete' ? "?id=$listingId" : ''));
    exit;
}

[$flash, $flashType] = admin_flash();

if ($id) {
    $listing = DB::fetch(
        'SELECT l.*, u.name AS seller_name, u.email AS seller_email, c.name AS cat_name,
                r.rule_signals, r.unsafe_flags, r.reason_codes, r.ai_provider, r.human_readable_note
         FROM listings l
         JOIN users u ON u.id = l.user_id
         JOIN categories c ON c.id = l.category_id
         LEFT JOIN listing_ai_reviews r ON r.listing_id = l.id
         WHERE l.id = ?',
        [$id]
    );
    $images = $listing
        ? DB::fetchAll('SELECT * FROM listing_images WHERE listing_id = ? ORDER BY is_primary DESC', [$id])
        : [];
}

$where = match ($filter) {
    'approved' => 'l.review_status = "approved"',
    'rejected' => 'l.review_status = "rejected"',
    default    => 'l.review_status = "pending"',
};

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;

$total = (int)(DB::fetch(
    "SELECT COUNT(*) AS c FROM listings l WHERE {$where} AND l.status != 'deleted'"
)['c'] ?? 0);

$totalPages = max(1, (int)ceil($total / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$list = DB::fetchAll(
    "SELECT l.id, l.title, l.review_status, l.status, l.created_at, l.ai_suggestion, l.ai_confidence, l.ai_reviewed,
            u.name AS seller_name
     FROM listings l JOIN users u ON u.id = l.user_id
     WHERE {$where} AND l.status != 'deleted'
     ORDER BY l.created_at DESC LIMIT {$perPage} OFFSET {$offset}"
);

ob_start();
?>
<?= admin_alert_html($flash, $flashType) ?>

<div class="admin-header">
  <div>
    <h1>مدیریت آگهی‌ها</h1>
    <p class="fs-sm" style="color:var(--text-muted);margin:var(--sp-1) 0 0">تأیید یا رد آگهی‌های ثبت‌شده — مجموع این فهرست: <?= number_format($total) ?></p>
  </div>
  <div class="admin-actions">
    <a href="?filter=pending" class="btn btn-sm <?= $filter === 'pending' ? 'btn-primary' : 'btn-outline' ?>">در انتظار</a>
    <a href="?filter=approved" class="btn btn-sm <?= $filter === 'approved' ? 'btn-primary' : 'btn-outline' ?>">تأیید شده</a>
    <a href="?filter=rejected" class="btn btn-sm <?= $filter === 'rejected' ? 'btn-primary' : 'btn-outline' ?>">رد شده</a>
  </div>
</div>

<?php if ($id && !empty($listing)): ?>
<div class="admin-detail-grid mb-6">
  <div class="card">
    <div class="card-header"><h3 style="margin:0"><?= h($listing['title']) ?></h3></div>
    <div class="card-body">
      <p style="line-height:1.8;white-space:pre-wrap"><?= h($listing['description']) ?></p>
      <hr style="border-color:var(--border);margin:var(--sp-4) 0">
      <div class="fs-sm" style="display:grid;gap:var(--sp-2)">
        <div><strong>دسته:</strong> <?= h($listing['cat_name']) ?></div>
        <div><strong>وضعیت کالا:</strong> <?= condition_label($listing['condition']) ?></div>
        <div><strong>ارزش:</strong> <?= $listing['estimated_value'] > 0 ? fmt_credit((float)$listing['estimated_value']) : '—' ?></div>
        <div><strong>در ازای:</strong> <?= h($listing['want_in_return']) ?></div>
        <div><strong>فروشنده:</strong> <?= h($listing['seller_name']) ?> (<?= h($listing['seller_email']) ?>)</div>
        <div><strong>شهر:</strong> <?= h($listing['city'] ?: '—') ?></div>
        <div><strong>وضعیت بررسی:</strong>
          <span class="badge badge-<?= listing_review_badge($listing['review_status']) ?>">
            <?= listing_review_label($listing['review_status']) ?>
          </span>
        </div>
        <?php if ($listing['review_note']): ?>
        <div><strong>یادداشت قبلی:</strong> <?= h($listing['review_note']) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($images): ?>
      <div style="display:flex;gap:var(--sp-2);flex-wrap:wrap;margin-top:var(--sp-4)">
        <?php foreach ($images as $img): ?>
        <a href="<?= UPLOAD_URL . h($img['filename']) ?>" target="_blank">
          <img src="<?= UPLOAD_URL . h($img['filename']) ?>" alt="" style="width:100px;height:80px;object-fit:cover;border-radius:var(--radius-md);border:1px solid var(--border)">
        </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!empty($listing['ai_reviewed'])): ?>
  <div class="card" style="border-left:4px solid <?= $listing['ai_suggestion'] === 'approve' ? 'var(--success)' : ($listing['ai_suggestion'] === 'reject' ? 'var(--danger)' : 'var(--warning)') ?>">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
      <h3 style="margin:0;font-size:1rem"><i class="bi bi-robot"></i> پیشنهاد هوش مصنوعی سواَپین</h3>
      <form method="POST" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="rerun_ai">
        <button type="submit" class="btn btn-sm btn-outline"><i class="bi bi-arrow-repeat"></i> اجرای مجدد</button>
            <button type="button" class="btn btn-sm btn-info view-ai-details"
                    data-listing='<?= json_encode([
                        'title' => $listing['title'],
                        'ai_decision' => $listing['ai_suggestion'],
                        'ai_confidence' => $listing['ai_confidence'],
                        'ai_provider' => $listing['ai_provider'],
                        'human_readable_note' => $listing['human_readable_note'],
                        'rule_signals' => json_decode($listing['rule_signals'], true),
                        'unsafe_flags' => json_decode($listing['unsafe_flags'], true),
                        'reason_codes' => json_decode($listing['reason_codes'], true),
                    ], JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT | JSON_HEX_APOS) ?>'>
                جزئیات AI
            </button>
      </form>
    </div>
    <div class="card-body">
      <div style="display:flex;align-items:center;gap:var(--sp-3);margin-bottom:var(--sp-3)">
        <?php if ($listing['ai_suggestion'] === 'approve'): ?>
          <span class="badge badge-success" style="font-size:0.95rem;padding:8px 14px"><i class="bi bi-check-lg"></i> پیشنهاد: تأیید خودکار</span>
        <?php elseif ($listing['ai_suggestion'] === 'reject'): ?>
          <span class="badge badge-danger" style="font-size:0.95rem;padding:8px 14px"><i class="bi bi-x-lg"></i> پیشنهاد: رد خودکار</span>
        <?php else: ?>
          <span class="badge badge-warning" style="font-size:0.95rem;padding:8px 14px"><i class="bi bi-person-check"></i> پیشنهاد: بررسی دستی</span>
        <?php endif; ?>
        <div style="flex:1">
          <div style="height:8px;background:var(--surface-2);border-radius:999px;overflow:hidden">
            <div style="height:100%;width:<?= (int)$listing['ai_confidence'] ?>%;background:linear-gradient(90deg,var(--primary),#f5c06a)"></div>
          </div>
          <div class="fs-xs" style="color:var(--text-muted);margin-top:4px">اطمینان: <?= (int)$listing['ai_confidence'] ?>٪</div>
        </div>
      </div>
      <?php if (!empty($listing['ai_note'])): ?>
        <p class="fs-sm" style="margin:0;padding:var(--sp-3);background:var(--surface-1);border-radius:var(--radius-md);line-height:1.8">
          <strong style="color:var(--text-muted)">دلیل AI:</strong> <?= h($listing['ai_note']) ?>
        </p>
      <?php endif; ?>
    </div>
  </div>
  <?php else: ?>
  <div class="card">
    <div class="card-header"><h3 style="margin:0;font-size:1rem"><i class="bi bi-robot"></i> بررسی هوش مصنوعی</h3></div>
    <div class="card-body">
      <p class="fs-sm" style="color:var(--text-muted);margin:0 0 var(--sp-3)">هنوز بررسی هوش مصنوعی برای این آگهی انجام نشده است.</p>
      <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="rerun_ai">
        <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-play-fill"></i> اجرای بررسی AI</button>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <div class="card">
    <div class="card-header"><h3 style="margin:0;font-size:1rem">اقدام مدیر</h3></div>
    <div class="card-body">
      <?php if ($listing['review_status'] === 'pending'): ?>
      <form method="POST" class="mb-4">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="approve">
        <div class="form-group">
          <label class="form-label">یادداشت (اختیاری)</label>
          <textarea class="form-control" name="note" rows="2"></textarea>
        </div>
        <button type="submit" class="btn btn-success w-100"><i class="bi bi-check-lg"></i> تأیید و انتشار</button>
      </form>
      <form method="POST" class="mb-3">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="reject">
        <div class="form-group">
          <label class="form-label">دلیل رد <span class="required">*</span></label>
          <textarea class="form-control" name="note" rows="3" required placeholder="مثلاً: توضیحات ناقص یا نامعتبر"><?= !empty($listing['ai_suggestion']) && $listing['ai_suggestion'] === 'reject' ? h($listing['ai_note']) : '' ?></textarea>
        </div>
        <button type="submit" class="btn btn-danger w-100" onclick="return confirm('آگهی رد شود؟')"><i class="bi bi-x-lg"></i> رد آگهی</button>
      </form>
      <?php else: ?>
      <p class="fs-sm" style="color:var(--text-muted)">این آگهی قبلاً بررسی شده است.</p>
      <?php if ($listing['review_status'] === 'rejected'): ?>
      <form method="POST" class="mt-4">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="approve">
        <button type="submit" class="btn btn-outline w-100">تأیید مجدد</button>
      </form>
      <?php endif; ?>
      <?php endif; ?>
      <form method="POST" onsubmit="return confirm('آگهی به صورت دائمی حذف شود؟ این عملیات قابل بازگشت نیست.');">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="btn btn-ghost w-100 mt-3" style="color:var(--danger);border:1px solid var(--danger)">
          <i class="bi bi-trash-fill"></i> حذف دائمی آگهی
        </button>
      </form>
      <a href="<?= h(listing_url($listing)) ?>" class="btn btn-ghost w-100 mt-3" target="_blank">مشاهده در سایت</a>
    </div>
  </div>

  <?php if (swaapin_listing_is_inactive_status((string) $listing['status'])): ?>
  <?php $currentRedirect = swaapin_listing_redirect_target((int) $listing['id']); ?>
  <div class="card" style="border-left:4px solid var(--warning)">
    <div class="card-header"><h3 style="margin:0;font-size:1rem"><i class="bi bi-signpost-split"></i> مقصد ۳۰۱ (آگهی غیرفعال)</h3></div>
    <div class="card-body">
      <p class="fs-sm" style="color:var(--text-muted);margin:0 0 var(--sp-3);line-height:1.8">
        این آگهی غیرفعال است. تا ۳۰ روز پاسخ ۲۰۰ + noindex می‌دهد و پس از پایان مهلت به‌صورت پیش‌فرض ۴۱۰ خواهد بود.
        تنها در صورتی که این URL سابقهٔ معتبر کلیک، رتبه یا بک‌لینک داشته باشد و مقصد واقعاً مرتبط و ایندکس‌پذیر باشد،
        یک مقصد ۳۰۱ ثبت کنید. صفحهٔ اصلی یا دستهٔ نامرتبط مجاز نیست.
      </p>
      <?php if ($currentRedirect !== null): ?>
        <p class="fs-sm" style="margin:0 0 var(--sp-3)">مقصد فعلی: <code dir="ltr"><?= h($currentRedirect) ?></code></p>
      <?php else: ?>
        <p class="fs-sm" style="color:var(--text-muted);margin:0 0 var(--sp-3)">در حال حاضر مقصدی ثبت نشده است.</p>
      <?php endif; ?>
      <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="save_redirect">
        <div class="form-group">
          <label class="form-label">آدرس مقصد (مثلاً <code>/tehran/motorcycle</code>)</label>
          <input type="text" class="form-control" name="target_url" dir="ltr" required
                 value="<?= $currentRedirect !== null ? h($currentRedirect) : '' ?>" placeholder="/tehran/motorcycle">
        </div>
        <div class="form-group">
          <label class="form-label">دلیل / سابقه (اختیاری)</label>
          <input type="text" class="form-control" name="reason" placeholder="مثلاً: کلیک و رتبهٔ معتبر در سرچ کنسول">
        </div>
        <button type="submit" class="btn btn-primary w-100">ثبت مقصد ۳۰۱</button>
      </form>
      <?php if ($currentRedirect !== null): ?>
      <form method="POST" class="mt-3" onsubmit="return confirm('مقصد ۳۰۱ این آگهی حذف شود؟');">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="delete_redirect">
        <button type="submit" class="btn btn-ghost w-100" style="color:var(--danger);border:1px solid var(--danger)">حذف مقصد</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="card">
    <div class="card-header"><h3 style="margin:0;font-size:1rem"><i class="bi bi-award"></i> ویژه‌سازی آگهی</h3></div>
    <div class="card-body">
      <?php
        $planLabels = ['boost' => 'بازدید بیشتر', 'featured' => 'داغ', 'vip' => 'ویژه', 'targeted' => 'هدفمند', 'ai' => 'هوشمند', 'gold' => 'طلایی'];
        $nowTs = time();
        $activePlans = [];
        foreach ([['vip_until', 'ویژه'], ['featured_until', 'داغ'], ['bump_until', 'بازدید بیشتر'], ['targeted_until', 'هدفمند'], ['ai_promo_until', 'هوشمند']] as $p) {
            if (!empty($listing[$p[0]]) && strtotime($listing[$p[0]]) > $nowTs) {
                $activePlans[] = $p[1] . ' تا ' . persian_date($listing[$p[0]]);
            }
        }
      ?>
      <?php if ($activePlans): ?>
        <p class="fs-sm" style="margin:0 0 var(--sp-3)">وضعیت فعلی: <strong><?= h(implode('، ', $activePlans)) ?></strong></p>
      <?php else: ?>
        <p class="fs-sm" style="color:var(--text-muted);margin:0 0 var(--sp-3)">این آگهی در حال حاضر ویژه نیست.</p>
      <?php endif; ?>
      <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="listing_id" value="<?= $id ?>">
        <input type="hidden" name="action" value="promote">
        <div class="form-group">
          <label class="form-label">پلن</label>
          <select class="form-control" name="plan">
            <?php foreach ($planLabels as $slug => $label): ?>
            <option value="<?= $slug ?>" <?= $slug === 'vip' ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">مدت</label>
          <select class="form-control" name="months">
            <option value="1">۱ ماه</option>
            <option value="3">۳ ماه</option>
            <option value="6">۶ ماه</option>
            <option value="12" selected>۱ سال</option>
          </select>
        </div>
        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-award"></i> ویژه کن</button>
      </form>
    </div>
  </div>
</div>

<!-- Modal for AI Details -->
<div id="aiDetailsModal" class="modal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">جزئیات بررسی AI برای آگهی: <span id="modalListingTitle"></span></h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body">
        <p><strong>تصمیم AI:</strong> <span id="modalAiDecision"></span> (<span id="modalAiConfidence"></span>٪)</p>
        <p><strong>ارائه‌دهنده AI:</strong> <span id="modalAiProvider"></span></p>
        <p><strong>یادداشت قابل فهم انسانی:</strong> <span id="modalHumanReadableNote"></span></p>
        <hr>
        <h6>سیگنال‌های قوانین:</h6>
        <pre id="modalRuleSignals" style="white-space: pre-wrap;"></pre>
        <h6>پرچم‌های ناامن:</h6>
        <pre id="modalUnsafeFlags" style="white-space: pre-wrap;"></pre>
        <h6>کدهای دلیل:</h6>
        <pre id="modalReasonCodes" style="white-space: pre-wrap;"></pre>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-dismiss="modal">بستن</button>
      </div>
    </div>
  </div>
</div>

<?php elseif ($id): ?>
<div class="alert alert-danger">آگهی یافت نشد.</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var aiDetailsModal = document.getElementById('aiDetailsModal');

    // Function to open the modal
    function openModal() {
        aiDetailsModal.classList.add('show');
        aiDetailsModal.style.display = 'block';
        document.body.classList.add('modal-open');
    }

    // Function to close the modal
    function closeModal() {
        aiDetailsModal.classList.remove('show');
        aiDetailsModal.style.display = 'none';
        document.body.classList.remove('modal-open');
    }

    // Event listeners for opening the modal
    document.querySelectorAll('.view-ai-details').forEach(function(button) {
        button.addEventListener('click', function() {
            var listingData = JSON.parse(this.getAttribute('data-listing'));
            
            document.getElementById('modalListingTitle').textContent = listingData.title;
            document.getElementById('modalAiDecision').textContent = listingData.ai_decision;
            document.getElementById('modalAiConfidence').textContent = listingData.ai_confidence;
            document.getElementById('modalAiProvider').textContent = listingData.ai_provider || 'نامشخص';
            document.getElementById('modalHumanReadableNote').textContent = listingData.human_readable_note || '—';

            document.getElementById('modalRuleSignals').textContent = JSON.stringify(listingData.rule_signals, null, 2);
            document.getElementById('modalUnsafeFlags').textContent = JSON.stringify(listingData.unsafe_flags, null, 2);
            document.getElementById('modalReasonCodes').textContent = JSON.stringify(listingData.reason_codes, null, 2);

            openModal();
        });
    });

    // Event listeners for closing the modal
    aiDetailsModal.querySelector('.close').addEventListener('click', closeModal);
    aiDetailsModal.querySelector('.btn-secondary').addEventListener('click', closeModal);
    aiDetailsModal.addEventListener('click', function(e) {
        if (e.target === aiDetailsModal) {
            closeModal();
        }
    });
});
</script>
<?php endif; ?>

<div class="card">
  <table class="admin-table">
    <thead>
      <tr>
        <th>#</th>
        <th>عنوان</th>
        <th>فروشنده</th>
        <th>وضعیت</th>
        <th>پیشنهاد AI</th>
        <th>تاریخ</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($list)): ?>
      <tr><td colspan="7" style="text-align:center;color:var(--text-muted);padding:var(--sp-6)">موردی یافت نشد</td></tr>
      <?php else: foreach ($list as $l): ?>
      <tr>
        <td><?= $l['id'] ?></td>
        <td><?= h(mb_strimwidth($l['title'], 0, 50, '…')) ?></td>
        <td><?= h($l['seller_name']) ?></td>
        <td><span class="badge badge-<?= listing_review_badge($l['review_status']) ?>"><?= listing_review_label($l['review_status']) ?></span></td>
        <td>
          <?php if (empty($l['ai_reviewed'])): ?>
            <span class="fs-xs" style="color:var(--text-muted)">—</span>
          <?php else: ?>
            <?php
              $aiBadge = $l['ai_suggestion'] === 'approve' ? 'success' : ($l['ai_suggestion'] === 'reject' ? 'danger' : 'warning');
              $aiLabel = $l['ai_suggestion'] === 'approve' ? 'تأیید' : ($l['ai_suggestion'] === 'reject' ? 'رد' : 'بررسی دستی');
              $aiIcon  = $l['ai_suggestion'] === 'approve' ? 'bi-check-lg' : ($l['ai_suggestion'] === 'reject' ? 'bi-x-lg' : 'bi-person-check');
            ?>
            <span class="badge badge-<?= $aiBadge ?>" title="اطمینان: <?= (int)$l['ai_confidence'] ?>٪"><i class="bi <?= $aiIcon ?>"></i> <?= $aiLabel ?> · <?= (int)$l['ai_confidence'] ?>٪</span>
          <?php endif; ?>
        </td>
        <td class="fs-xs"><?= persian_date($l['created_at']) ?></td>
        <td style="display:flex;gap:6px;justify-content:flex-end">
          <a href="?id=<?= $l['id'] ?>" class="btn btn-sm btn-outline">بررسی</a>
          <form method="POST" onsubmit="return confirm('آگهی #<?= $l['id'] ?> حذف شود؟');" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="listing_id" value="<?= (int) $l['id'] ?>">
            <input type="hidden" name="action" value="delete">
            <button type="submit" class="btn btn-sm btn-ghost" style="color:var(--danger);border:1px solid var(--danger);padding:4px 8px" title="حذف">
              <i class="bi bi-trash-fill"></i>
            </button>
          </form>
        </td>
      </tr>
      <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
<nav class="admin-actions" style="justify-content:center;flex-wrap:wrap;gap:6px;margin-top:var(--sp-4)" aria-label="صفحه‌بندی">
  <?php for ($p = 1; $p <= $totalPages; $p++): ?>
  <a href="?filter=<?= h($filter) ?>&page=<?= $p ?>" class="btn btn-sm <?= $p === $page ? 'btn-primary' : 'btn-outline' ?>"><?= $p ?></a>
  <?php endfor; ?>
</nav>
<?php endif; ?>

<?php
$content = ob_get_clean();
render_admin_head('آگهی‌ها');
render_admin_shell($admin, 'listings', $content);
render_admin_footer();
