<?php
// Business Plan v2 — feature helpers (requires migration_v2.sql)

const BUMP_PRICE_KBC    = ['bump' => 50, 'feature' => 150];
const BUMP_DURATION_H   = ['bump' => 24, 'feature' => 72];
const INSPECTION_KBC    = 300;
const FREE_LISTING_MAX  = 20;

const CATEGORY_COMMISSION_MAP = [
    'real-estate'        => 0.0075,
    'vehicles'           => 0.0125,
    'electronics'        => 0.035,
    'home-kitchen'       => 0.030,
    'personal-items'     => 0.030,
    'leisure-hobbies'    => 0.030,
    'tools-equipment'    => 0.0275,
    'jobs-services'      => 0.025,
    'services'           => 0.050,
    'jobs'               => 0.025,
];

const STORE_COMMISSION_RATE = 0.025;

function category_ancestor_slugs(int $categoryId): array {
    static $cache = [];
    $cid = $categoryId;
    if (isset($cache[$cid])) return $cache[$cid];

    $chain = [];
    $cur = DB::fetch('SELECT id, slug, parent_id FROM categories WHERE id = ? LIMIT 1', [$cid]);
    if (!$cur) { $cache[$cid] = []; return []; }

    $safety = 10;
    while ($cur && $safety-- > 0) {
        $chain[] = (string)$cur['slug'];
        $pid = (int)($cur['parent_id'] ?? 0);
        if ($pid <= 0) break;
        $cur = DB::fetch('SELECT id, slug, parent_id FROM categories WHERE id = ? LIMIT 1', [$pid]);
    }
    $chain = array_reverse($chain);
    $cache[$cid] = $chain;
    return $chain;
}

function get_commission_rate_for(int $categoryId, ?string $providerType = null): float {
    $chain = category_ancestor_slugs($categoryId);
    $rate = (float)PLATFORM_FEE_RATE;
    foreach (CATEGORY_COMMISSION_MAP as $slug => $r) {
        if (in_array($slug, $chain, true)) {
            $rate = (float)$r;
            break;
        }
    }
    $pt = is_string($providerType) ? trim($providerType) : '';
    if ($pt !== '' && $pt !== 'normal' && $pt !== 'user' && $pt !== 'normal_store') {
        $storeRate = (float)STORE_COMMISSION_RATE;
        if ($storeRate > $rate) {
            $rate = $storeRate;
        }
    }
    return $rate;
}

function get_commission_rate_for_listing(array $listing, ?array $user = null): float {
    $cid = (int)($listing['category_id'] ?? 0);
    $pt = null;
    if (is_array($user) && !empty($user['provider_type'])) {
        $pt = (string)$user['provider_type'];
    } elseif (is_array($listing) && !empty($listing['user_id'])) {
        $u = DB::fetch('SELECT provider_type FROM users WHERE id = ? LIMIT 1', [(int)$listing['user_id']]);
        if ($u && !empty($u['provider_type'])) $pt = (string)$u['provider_type'];
    }
    return get_commission_rate_for($cid, $pt);
}

function commission_rate_label(float $rate): string {
    $pct = round($rate * 100, 2);
    $s = (string)$pct;
    if (strpos($s, '.') === false) {
        return $s . '٪';
    }
    return rtrim(rtrim($s, '0'), '.') . '٪';
}

/**
 * جدول عمومی کارمزد — تنها منبع نمایش کارمزد در صفحات عمومی (قوانین، مبادلهٔ قسطی).
 * نرخ هر دسته از همان منطق محاسبهٔ کارمزدِ سیستم (get_commission_rate_for) خوانده
 * می‌شود تا متن صفحات همیشه با مبلغ واقعیِ کسرشده از کیف پول یکسان بماند.
 */
function commission_public_table(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $slugs = [
        'vehicles'        => 'وسایل نقلیه (خودرو، موتورسیکلت)',
        'real-estate'     => 'املاک و مستغلات',
        'electronics'     => 'کالای دیجیتال (موبایل، لپ‌تاپ، کنسول)',
        'home-kitchen'    => 'لوازم خانه و آشپزخانه',
        'personal-items'  => 'وسایل شخصی (پوشاک، ساعت، زیورآلات)',
        'leisure-hobbies' => 'سرگرمی و فراغت (بازی، کتاب، ورزشی)',
        'tools-equipment' => 'مصالح، ابزار و تجهیزات',
        'jobs-services'   => 'استخدام و خدمات',
    ];
    $rows = [];
    foreach ($slugs as $slug => $label) {
        $row  = DB::fetch('SELECT id FROM categories WHERE slug = ? AND (parent_id IS NULL OR parent_id = 0) LIMIT 1', [$slug]);
        $rows[] = [
            'slug'  => $slug,
            'label' => $label,
            'rate'  => $row ? get_commission_rate_for((int) $row['id']) : (float) PLATFORM_FEE_RATE,
        ];
    }
    $rows[] = ['slug' => '', 'label' => 'سایر دسته‌ها', 'rate' => (float) PLATFORM_FEE_RATE];
    return $cache = $rows;
}

function validate_national_id(string $nid): bool {
    if (!preg_match('/^\d{10}$/', $nid)) return false;
    $check = (int)$nid[9];
    $sum   = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (int)$nid[$i] * (10 - $i);
    }
    $rem = $sum % 11;
    return ($rem < 2 && $check === $rem) || ($rem >= 2 && $check === 11 - $rem);
}

function submit_kyc(int $userId, array $data): array {
    return kyc_submit($userId, $data);
}

function user_kyc_approved(array $user): bool {
    return ($user['kyc_status'] ?? 'none') === 'approved';
}

/**
 * قاعدهٔ مشترک «ترتیب جایگاه ویژه» (General rule).
 *
 * هر جای سایت که می‌خواهد آگهی‌های ویژه/VIP/فوری بالاتر دیده شوند، باید از همین
 * یک تابع استفاده کند تا اولویت نمایش در همه‌جا یکسان بماند (ویژه فقط داخل
 * همان دسته/فیلتری که کوئری در آن اجرا می‌شود، چون ORDER BY است نه فیلتر دسته).
 */
function listing_promotion_order_sql(string $alias = 'l'): string {
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias);
    if ($a === null || $a === '') {
        $a = 'l';
    }
    return "({$a}.vip_until > NOW()) DESC, ({$a}.featured_until > NOW()) DESC, ({$a}.bump_until > NOW()) DESC";
}

function listing_is_featured(array $l): bool {
    return !empty($l['featured_until']) && strtotime($l['featured_until']) > time();
}

function listing_is_bumped(array $l): bool {
    return !empty($l['bump_until']) && strtotime($l['bump_until']) > time();
}

function listing_is_vip(array $l): bool {
    return !empty($l['vip_until']) && strtotime($l['vip_until']) > time();
}

function listing_all_promotions_meta(array $l): array {
    $badges = [];

    if (listing_is_vip($l)) {
        $badges[] = [
            'label'       => 'VIP',
            'icon'        => 'bi-crown-fill',
            'badge_class' => 'listing-promo-badge--vip',
            'card_class'  => 'listing-plan-vip',
            'tooltip'     => 'آگهی ویژه و VIP با بالاترین اولویت نمایش.',
        ];
    }

    if (listing_is_featured($l)) {
        $badges[] = [
            'label'       => 'ویژه',
            'icon'        => 'bi-star-fill',
            'badge_class' => 'listing-promo-badge--featured',
            'card_class'  => 'listing-plan-featured',
            'tooltip'     => 'این پلن آگهی را ویژه و پررنگ‌تر نمایش می‌دهد.',
        ];
    }

    if (listing_is_bumped($l)) {
        $badges[] = [
            'label'       => 'فوری',
            'icon'        => 'bi-arrow-up-circle-fill',
            'badge_class' => 'listing-promo-badge--bumped',
            'card_class'  => 'listing-plan-bumped',
            'tooltip'     => 'این پلن آگهی را موقتاً بالاتر از بقیه نشان می‌دهد.',
        ];
    }

    return $badges;
}

function listing_active_promotion_meta(array $l): ?array {
    $all = listing_all_promotions_meta($l);
    return $all[0] ?? null;
}

function listing_promotion_badges_html(array $l): string {
    $all = listing_all_promotions_meta($l);
    if (empty($all)) {
        return '';
    }

    $html = '';
    foreach ($all as $meta) {
        $html .= '<span class="listing-promo-badge ' . $meta['badge_class'] . '">'
            . '<i class="bi ' . $meta['icon'] . '"></i> '
            . h($meta['label'])
            . '<span class="lc-badge-help" aria-hidden="true"><span class="lc-badge-q"><i class="bi bi-question"></i></span></span>'
            . '<span class="lc-badge-tip" role="tooltip">' . h($meta['tooltip']) . '</span>'
            . '</span>';
    }
    return $html;
}

function get_active_subscription(array $user): ?array {
    $plan = $user['subscription_plan'] ?? 'none';
    if ($plan === 'none') return null;
    if (!empty($user['subscription_until']) && strtotime($user['subscription_until']) < time()) {
        return null;
    }
    return DB::fetch('SELECT * FROM subscription_plans WHERE slug = ?', [$plan]);
}

function is_store_seller(array $user): bool {
    return ($user['seller_type'] ?? 'personal') === 'store';
}

function store_panel_account(array $user): bool {
    if (($user['role'] ?? 'user') === 'admin') {
        return false;
    }
    if (is_store_seller($user)) {
        return true;
    }
    $name = trim((string)($user['store_name'] ?? ''));
    return $name !== '';
}

function generate_store_panel_password(int $length = 10): string {
    $length = max(8, min(16, $length));
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    $max = strlen($chars) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $chars[random_int(0, $max)];
    }
    return $out;
}

function store_login_from_slug(string $slug, int $userId): string {
    $login = preg_replace('/[^a-zA-Z0-9_\-]+/', '', $slug);
    $login = trim((string)$login, '-_');
    if ($login === '' || strlen($login) < 3) {
        $login = 'store' . $userId;
    }
    if (strlen($login) > 60) {
        $login = substr($login, 0, 60);
    }
    return $login;
}

function ensure_user_store_login(int $userId, ?string $storeSlug = null): string {
    if (!db_has_column('users', 'store_login')) {
        return store_login_from_slug((string)$storeSlug, $userId);
    }
    $row = DB::fetch('SELECT store_login, store_slug FROM users WHERE id = ?', [$userId]);
    if (!$row) {
        return 'store' . $userId;
    }
    $existing = trim((string)($row['store_login'] ?? ''));
    if ($existing !== '') {
        return $existing;
    }
    $base = store_login_from_slug(trim((string)($storeSlug ?? $row['store_slug'] ?? '')), $userId);
    $final = $base;
    $suffix = 1;
    while (true) {
        $exists = DB::fetch('SELECT id FROM users WHERE store_login = ? AND id != ?', [$final, $userId]);
        if (!$exists) {
            break;
        }
        $final = $base . '-' . (++$suffix);
        if ($suffix > 1000) {
            $final = 'store' . $userId . '-' . random_int(1000, 9999);
            break;
        }
    }
    DB::update('users', ['store_login' => $final], 'id = ?', [$userId]);
    return $final;
}

function find_user_by_store_panel_login(string $login): ?array {
    $login = trim($login);
    if ($login === '') {
        return null;
    }
    if (db_has_column('users', 'store_login')) {
        $user = DB::fetch(
            'SELECT * FROM users WHERE is_active = 1 AND store_login = ? LIMIT 1',
            [$login]
        );
        if ($user) {
            return $user;
        }
    }
    if (db_has_column('users', 'store_slug')) {
        return DB::fetch(
            'SELECT * FROM users WHERE is_active = 1 AND store_slug = ? LIMIT 1',
            [$login]
        );
    }
    return null;
}

/** @return array{login:string,password:string}|null */
function issue_store_panel_password(int $userId, ?string $storeSlug = null): ?array {
    if (!db_has_column('users', 'password_hash')) {
        return null;
    }
    $login = ensure_user_store_login($userId, $storeSlug);
    $plain = generate_store_panel_password();
    DB::update('users', ['password_hash' => password_hash($plain, PASSWORD_BCRYPT)], 'id = ?', [$userId]);
    return ['login' => $login, 'password' => $plain];
}

function get_listing_limit(array $user): int {
    $sub  = get_active_subscription($user);
    $base = $sub ? (int)$sub['listings_max'] : FREE_LISTING_MAX;
    return is_store_seller($user) ? $base + STORE_LISTING_BONUS : $base;
}

function can_create_listing(array $user): bool {
    return can_create_listing_count($user) < get_listing_limit($user);
}

function can_create_listing_count(array $user): int {
    return (int)(DB::fetch(
        'SELECT COUNT(*) AS c FROM listings WHERE user_id = ? AND status = "active"',
        [$user['id']]
    )['c'] ?? 0);
}

function escrow_hold(int $tradeId, int $userId, float $amount, string $note = ''): void {
    if ($amount <= 0) return;
    $trade = DB::fetch('SELECT listing_a_id, listing_b_id, user_a_id, user_b_id FROM trades WHERE id = ?', [$tradeId]);
    credit_transact($userId, 'trade_debit', -$amount, $note ?: "نگهداری امانی معامله #$tradeId", [
        'ref_type'   => 'trade',
        'ref_id'     => $tradeId,
        'trade_id'   => $tradeId,
        'listing_id' => $trade ? wallet_listing_for_trade_user($trade, $userId) : null,
    ]);
    DB::insert('escrow_transactions', [
        'trade_id' => $tradeId,
        'user_id'  => $userId,
        'amount'   => $amount,
        'type'     => 'hold',
        'note'     => $note ?: 'مبلغ در حساب امانی نگهداری شد',
    ]);
    DB::update('trades', [
        'escrow_status' => 'held',
        'escrow_amount' => $amount,
    ], 'id = ?', [$tradeId]);
}

function escrow_release(int $tradeId): void {
    $trade = DB::fetch('SELECT * FROM trades WHERE id = ?', [$tradeId]);
    if (!$trade || $trade['escrow_status'] !== 'held') return;

    $amount = (float)$trade['escrow_amount'];
    if ($amount > 0) {
        credit_transact((int)$trade['user_a_id'], 'trade_credit', $amount,
            "آزادسازی امانی معامله #$tradeId", [
                'ref_type'   => 'trade',
                'ref_id'     => $tradeId,
                'trade_id'   => $tradeId,
                'listing_id' => wallet_listing_for_trade_user($trade, (int)$trade['user_a_id']),
            ]);
        DB::insert('escrow_transactions', [
            'trade_id' => $tradeId,
            'user_id'  => $trade['user_a_id'],
            'amount'   => $amount,
            'type'     => 'release',
            'note'     => 'آزادسازی پس از تکمیل معامله',
        ]);
    }
    DB::update('trades', ['escrow_status' => 'released'], 'id = ?', [$tradeId]);
}

function escrow_refund(int $tradeId): void {
    $trade = DB::fetch('SELECT * FROM trades WHERE id = ?', [$tradeId]);
    if (!$trade || $trade['escrow_status'] !== 'held') return;

    $amount = (float)$trade['escrow_amount'];
    if ($amount > 0) {
        credit_transact((int)$trade['user_b_id'], 'trade_credit', $amount,
            "بازگشت امانی معامله #$tradeId", [
                'ref_type'   => 'trade',
                'ref_id'     => $tradeId,
                'trade_id'   => $tradeId,
                'listing_id' => wallet_listing_for_trade_user($trade, (int)$trade['user_b_id']),
            ]);
        DB::insert('escrow_transactions', [
            'trade_id' => $tradeId,
            'user_id'  => $trade['user_b_id'],
            'amount'   => $amount,
            'type'     => 'refund',
            'note'     => 'بازگشت وجه به‌دلیل اختلاف/لغو',
        ]);
    }
    DB::update('trades', ['escrow_status' => 'refunded'], 'id = ?', [$tradeId]);
}

function create_trade_contract(int $tradeId): int {
    $existing = DB::fetch('SELECT id FROM trade_contracts WHERE trade_id = ?', [$tradeId]);
    if ($existing) return (int)$existing['id'];

    $trade = DB::fetch(
        'SELECT t.*, la.title AS la_title, lb.title AS lb_title
         FROM trades t
         JOIN listings la ON la.id = t.listing_a_id
         LEFT JOIN listings lb ON lb.id = t.listing_b_id
         WHERE t.id = ?',
        [$tradeId]
    );
    if (!$trade) return 0;

    $terms = "قرارداد دیجیتال معامله #{$tradeId}\n";
    $terms .= "طرف اول: {$trade['la_title']}\n";
    if ($trade['lb_title']) $terms .= "طرف دوم: {$trade['lb_title']}\n";
    if ((float)$trade['credit_diff'] > 0) {
        $terms .= "مابه‌التفاوت اعتبار: " . fmt_credit((float)$trade['credit_diff']) . "\n";
    }
    $terms .= "هر دو طرف متعهد به تحویل کالا/خدمت مطابق توضیحات و تأیید دریافت در پلتفرم هستند.";

    return DB::insert('trade_contracts', [
        'trade_id'        => $tradeId,
        'user_a_id'       => $trade['user_a_id'],
        'user_b_id'       => $trade['user_b_id'],
        'listing_a_title' => $trade['la_title'],
        'listing_b_title' => $trade['lb_title'],
        'diff_amount'     => $trade['credit_diff'] ?? 0,
        'bnpl_months'     => $trade['bnpl_months'] ?? 0,
        'terms'           => $terms,
    ]);
}

function sign_trade_contract(int $tradeId, int $userId): bool {
    $contract = DB::fetch('SELECT * FROM trade_contracts WHERE trade_id = ?', [$tradeId]);
    if (!$contract) return false;

    if ((int)$userId === (int)$contract['user_a_id']) {
        DB::update('trade_contracts', [
            'user_a_signed'    => 1,
            'user_a_signed_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$contract['id']]);
    } elseif ((int)$userId === (int)$contract['user_b_id']) {
        DB::update('trade_contracts', [
            'user_b_signed'    => 1,
            'user_b_signed_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$contract['id']]);
    } else {
        return false;
    }

    $updated = DB::fetch('SELECT * FROM trade_contracts WHERE id = ?', [$contract['id']]);
    if ($updated['user_a_signed'] && $updated['user_b_signed']) {
        DB::update('trades', ['contract_signed_at' => date('Y-m-d H:i:s')], 'id = ?', [$tradeId]);
        require_once __DIR__ . '/behavior.php';
        behavior_record_business_event('agreement_reached', (int)$contract['user_a_id'], 'trade', $tradeId);
        behavior_record_business_event('agreement_reached', (int)$contract['user_b_id'], 'trade', $tradeId);
    }
    return true;
}

function contract_fully_signed(int $tradeId): bool {
    $c = DB::fetch('SELECT user_a_signed, user_b_signed FROM trade_contracts WHERE trade_id = ?', [$tradeId]);
    return $c && $c['user_a_signed'] && $c['user_b_signed'];
}

function get_trade_contract(int $tradeId): ?array {
    return DB::fetch('SELECT * FROM trade_contracts WHERE trade_id = ?', [$tradeId]);
}

// Serialize acceptance with listing expiry and other reservations. Store checkout
// alone can use its own already-reserved target and an offer-only source.
function with_available_offer(array $offer, int $ownerId, callable $accept): array {
    $db = DB::pdo();
    $db->beginTransaction();
    try {
        $fresh = DB::fetch('SELECT * FROM trade_offers WHERE id = ? FOR UPDATE', [$offer['id']]);
        foreach (['status', 'listing_id', 'offer_listing_id', 'from_user_id', 'flow_type', 'offer_credit', 'counter_offer_credit', 'group_requested_by'] as $key) {
            if ((string)($fresh[$key] ?? '') !== (string)($offer[$key] ?? '')) {
                $db->rollBack();
                return ['error' => 'پیشنهاد تغییر کرده است. صفحه را تازه کنید.'];
            }
        }
        $store = ($offer['flow_type'] ?? '') === 'user_to_store';
        $reserved = $store && $offer['status'] === 'accepted';
        $target = (int)$offer['listing_id'];
        $source = (int)($offer['offer_listing_id'] ?? 0);
        $rows = DB::fetchAll('SELECT id,user_id,status,review_status FROM listings
            WHERE id IN (?,?) ORDER BY id FOR UPDATE', [$target, $source]);
        $rows = array_column($rows, null, 'id');
        if ((int)$offer['from_user_id'] === $ownerId ||
            ($rows[$target]['status'] ?? '') !== ($reserved ? 'reserved' : 'active') ||
            (int)$rows[$target]['user_id'] !== $ownerId || $rows[$target]['review_status'] !== 'approved' ||
            ($source && (($rows[$source]['status'] ?? '') !== 'active' ||
                (int)$rows[$source]['user_id'] !== (int)$offer['from_user_id'] ||
                !in_array($rows[$source]['review_status'], $store ? ['approved','offer_only'] : ['approved'], true)))) {
            $db->rollBack();
            return ['error' => 'آگهی منقضی شده یا دیگر برای معامله در دسترس نیست.'];
        }
        $result = $accept();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function accept_trade_offer(int $offerId, int $ownerId, string $message): array {
    if (function_exists('db_ensure_enum_values')) {
        db_ensure_enum_values(
            'listings',
            'status',
            ['active', 'reserved', 'expired', 'traded', 'deleted', 'inactive', 'sold', 'paused', 'draft'],
            'active'
        );
        db_ensure_enum_values(
            'trades',
            'status',
            ['pending', 'in_progress', 'user_a_confirmed', 'user_b_confirmed', 'completed', 'cancelled', 'canceled', 'disputed'],
            'in_progress'
        );
    }
    $flowCol = db_has_column('trade_offers', 'flow_type') ? ', o.flow_type' : '';
    $offer = DB::fetch(
        'SELECT o.*, l.user_id AS listing_owner, l.title AS listing_title, l.estimated_value AS listing_a_value,
                ol.estimated_value AS listing_b_value' . $flowCol . '
         FROM trade_offers o
         JOIN listings l ON l.id = o.listing_id
         LEFT JOIN listings ol ON ol.id = o.offer_listing_id
         WHERE o.id = ? AND l.user_id = ?
           AND (o.status = "pending"
                OR (o.flow_type = "user_to_store" AND o.status = "accepted"))',
        [$offerId, $ownerId]
    );
    if (!$offer) {
        return ['error' => 'پیشنهاد یافت نشد یا دسترسی ندارید.'];
    }

    $owner = DB::fetch('SELECT * FROM users WHERE id = ?', [$ownerId]);
    $buyer = DB::fetch('SELECT * FROM users WHERE id = ?', [(int)$offer['from_user_id']]);
    $tradeValue = kyc_trade_value_from_listings(
        ['estimated_value' => $offer['listing_a_value'] ?? 0],
        $offer['offer_listing_id'] ? ['estimated_value' => $offer['listing_b_value'] ?? 0] : null
    );
    if ($owner && ($err = kyc_check_trade($owner, $tradeValue))) {
        return ['error' => $err];
    }
    if ($buyer && ($err = kyc_check_trade($buyer, $tradeValue))) {
        return ['error' => 'طرف مقابل: ' . $err];
    }

    $existing = DB::fetch('SELECT id FROM trades WHERE offer_id = ?', [$offerId]);
    if ($existing) {
        return ['trade_id' => (int)$existing['id']];
    }

    $valueA     = (float)($offer['listing_a_value'] ?? 0);
    $valueB     = (float)($offer['listing_b_value'] ?? 0);
    $creditDiff = round($valueA - ($valueB + (float)$offer['offer_credit']), 0);
    $creditDiff = max(-999999999999999, min(999999999999999, $creditDiff));

    $asGroup = function_exists('multi_trade_enabled') && multi_trade_enabled()
        && ((int)($offer['group_requested_by'] ?? 0) > 0);

    if (function_exists('db_ensure_signed_money_column')) {
        db_ensure_signed_money_column('trades', 'credit_diff', 'مابه‌التفاوت ارزش آگهی‌ها (تومان)');
    }

    $result = with_available_offer($offer, $ownerId, static function () use (
        $offerId, $ownerId, $offer, $message, $creditDiff, $asGroup
    ): array {
        DB::query('UPDATE trade_offers SET status = "accepted" WHERE id = ?', [$offerId]);
        if (!$asGroup) {
            DB::update('listings', ['status' => 'reserved'], 'id = ? AND status = "active"', [(int)$offer['listing_id']]);
            if (!empty($offer['offer_listing_id'])) {
                DB::update('listings', ['status' => 'reserved'], 'id = ? AND status = "active"', [(int)$offer['offer_listing_id']]);
            }
        }

        $tradeId = DB::insert('trades', [
            'offer_id'     => $offerId,
            'user_a_id'    => $ownerId,
            'user_b_id'    => $offer['from_user_id'],
            'listing_a_id' => $offer['listing_id'],
            'listing_b_id' => $offer['offer_listing_id'] ?: null,
            'credit_diff'  => $creditDiff,
            'status'       => 'in_progress',
            'step'         => 1,
            'fee_paid'     => 0,
        ]);

        if ($message !== '') {
            DB::insert('secure_room_messages', [
                'trade_id' => $tradeId,
                'user_id'  => $ownerId,
                'type'     => 'text',
                'body'     => $message,
            ]);
            DB::insert('messages', [
                'thread_id'    => 'trade_' . $tradeId,
                'from_user_id' => $ownerId,
                'to_user_id'   => $offer['from_user_id'],
                'offer_id'     => $offerId,
                'body'         => $message,
            ]);
        }

        return ['trade_id' => $tradeId];
    });
    if (isset($result['error'])) return $result;
    $tradeId = $result['trade_id'];

    if (function_exists('multi_trade_create_from_accepted_offer')) {
        try {
            multi_trade_create_from_accepted_offer($offerId, $tradeId, $ownerId);
        } catch (Throwable $e) {
            swapin_debug_log('multi-trade-from-accepted-offer', ['msg' => $e->getMessage(), 'offer_id' => $offerId]);
        }
    }

    require_once __DIR__ . '/behavior.php';
    behavior_record_business_event('offer_accept', $ownerId, 'offer', $offerId);
    behavior_record_business_event('transaction_start', $ownerId, 'trade', (int)$tradeId, [
        'meta' => ['offer_id' => $offerId, 'role' => 'listing_owner'],
    ]);
    behavior_record_business_event('transaction_start', (int)$offer['from_user_id'], 'trade', (int)$tradeId, [
        'meta' => ['offer_id' => $offerId, 'role' => 'offer_sender'],
    ]);

    return ['trade_id' => $tradeId];
}

function trade_user_fee_amount(array $trade, bool $isUserA): float {
    $value = $isUserA
        ? (float)($trade['listing_a_val'] ?? $trade['listing_a_value'] ?? 0)
        : (float)($trade['listing_b_val'] ?? $trade['listing_b_value'] ?? 0);
    $listingId = $isUserA
        ? (int)($trade['listing_a_id'] ?? 0)
        : (int)($trade['listing_b_id'] ?? 0);
    $userId = $isUserA
        ? (int)($trade['user_a_id'] ?? 0)
        : (int)($trade['user_b_id'] ?? 0);
    $rate = (float)PLATFORM_FEE_RATE;
    if ($listingId > 0) {
        $row = DB::fetch(
            'SELECT l.category_id, u.provider_type
             FROM listings l
             LEFT JOIN users u ON u.id = ?
             WHERE l.id = ? LIMIT 1',
            [$userId, $listingId]
        );
        if ($row) {
            $rate = get_commission_rate_for(
                (int)($row['category_id'] ?? 0),
                isset($row['provider_type']) ? (string)$row['provider_type'] : null
            );
        }
    }
    return $value * $rate;
}

function trade_user_fee_paid(array $trade, bool $isUserA): bool {
    $col = $isUserA ? 'user_a_fee_paid' : 'user_b_fee_paid';
    if (!empty($trade[$col])) {
        return true;
    }
    // معاملات قدیمی: قبل از ستون‌های جداگانه فقط fee_paid داشتند
    return !empty($trade['fee_paid'])
        && empty($trade['user_a_fee_paid'])
        && empty($trade['user_b_fee_paid']);
}

function trade_fees_fully_paid(array $trade): bool {
    return trade_user_fee_paid($trade, true) && trade_user_fee_paid($trade, false);
}

function trade_shipping_fully_scheduled(array $trade): bool {
    $aReady = !empty($trade['user_a_shipping_date'])
        && !empty($trade['user_a_shipping_time']);
    $bReady = !empty($trade['user_b_shipping_date'])
        && !empty($trade['user_b_shipping_time']);
    $shippingSelected = !empty($trade['selected_shipping_method']);
    return $aReady && $bReady && $shippingSelected;
}

if (!function_exists('mask_tracking_code')) {
    /** چند رقم آخر کد رهگیری را برای نمایش با ستاره مخفی می‌کند. */
    function mask_tracking_code(string $code, int $maskCount = 4): string {
        $code = trim($code);
        $len  = mb_strlen($code);
        if ($len === 0) {
            return '';
        }
        if ($len <= $maskCount) {
            return str_repeat('*', $len);
        }
        return mb_substr($code, 0, $len - $maskCount) . str_repeat('*', $maskCount);
    }
}

function maybe_advance_trade_after_fees(int $tradeId): void {
    $trade = DB::fetch('SELECT * FROM trades WHERE id = ?', [$tradeId]);
    if (!$trade || !trade_fees_fully_paid($trade)) {
        return;
    }

    if (empty($trade['fee_paid'])) {
        DB::query('UPDATE trades SET fee_paid = 1, step = 2 WHERE id = ?', [$tradeId]);
    }

    if (!empty($trade['diff_paid'])) {
        create_trade_contract($tradeId);
        return;
    }

    $creditDiff = (float)($trade['credit_diff'] ?? 0);
    if ($creditDiff > 0) {
        $userToPayId = (int)$trade['user_b_id'];
        $amountToPay = $creditDiff;
    } elseif ($creditDiff < 0) {
        $userToPayId = (int)$trade['user_a_id'];
        $amountToPay = abs($creditDiff);
    } else {
        $userToPayId = 0;
        $amountToPay = 0;
    }

    if ($userToPayId && $amountToPay > 0) {
        $payerUser = DB::fetch('SELECT credit_balance FROM users WHERE id = ?', [$userToPayId]);
        if ((float)($payerUser['credit_balance'] ?? 0) >= $amountToPay) {
            escrow_hold($tradeId, $userToPayId, $amountToPay, 'سپرده مابه‌التفاوت معامله #' . $tradeId);
            DB::query('UPDATE trades SET diff_paid = 1, step = 3 WHERE id = ?', [$tradeId]);
        }
    } else {
        DB::query('UPDATE trades SET diff_paid = 1, step = 3 WHERE id = ?', [$tradeId]);
    }

    create_trade_contract($tradeId);
}

function pay_trade_user_fee(int $tradeId, int $userId): array {
    $trade = DB::fetch(
        'SELECT t.*, la.estimated_value AS listing_a_value, lb.estimated_value AS listing_b_value
         FROM trades t
         JOIN listings la ON la.id = t.listing_a_id
         LEFT JOIN listings lb ON lb.id = t.listing_b_id
         WHERE t.id = ?',
        [$tradeId]
    );
    if (!$trade) {
        return ['error' => 'معامله یافت نشد.'];
    }

    $isUserA = (int)$trade['user_a_id'] === $userId;
    $isUserB = (int)$trade['user_b_id'] === $userId;
    if (!$isUserA && !$isUserB) {
        return ['error' => 'دسترسی به این معامله ندارید.'];
    }

    if (trade_user_fee_paid($trade, $isUserA)) {
        return ['ok' => true, 'already_paid' => true];
    }

    $fee = trade_user_fee_amount($trade, $isUserA);

    if ($fee <= 0) {
        if ($isUserA) {
            DB::query('UPDATE trades SET user_a_fee_paid = 1 WHERE id = ?', [$tradeId]);
        } else {
            DB::query('UPDATE trades SET user_b_fee_paid = 1 WHERE id = ?', [$tradeId]);
        }
        maybe_advance_trade_after_fees($tradeId);
        return ['ok' => true];
    }

    $payer = DB::fetch('SELECT credit_balance FROM users WHERE id = ?', [$userId]);
    $balance = (float)($payer['credit_balance'] ?? 0);

    if ($balance < $fee) {
        return [
            'error'           => 'موجودی کیف پول شما برای پرداخت کارمزد کافی نیست. لطفاً ' . fmt_credit($fee - $balance) . ' به کیف پول خود اضافه کنید.',
            'user_id'         => $userId,
            'required_amount' => $fee - $balance,
        ];
    }

    credit_transact($userId, 'fee', -$fee, 'کارمزد پلتفرم برای معامله #' . $tradeId, [
        'ref_type' => 'trade',
        'ref_id'   => $tradeId,
        'trade_id' => $tradeId,
    ]);

    if ($isUserA) {
        DB::query('UPDATE trades SET user_a_fee_paid = 1 WHERE id = ?', [$tradeId]);
    } else {
        DB::query('UPDATE trades SET user_b_fee_paid = 1 WHERE id = ?', [$tradeId]);
    }

    maybe_advance_trade_after_fees($tradeId);

    return ['ok' => true];
}

/** @deprecated Use pay_trade_user_fee() — kept for backward compatibility */
function pay_trade_platform_fee(int $tradeId): array {
    $trade = DB::fetch('SELECT user_a_id, user_b_id FROM trades WHERE id = ?', [$tradeId]);
    if (!$trade) {
        return ['error' => 'معامله یافت نشد.'];
    }
    $resultA = pay_trade_user_fee($tradeId, (int)$trade['user_a_id']);
    if (isset($resultA['error'])) {
        return $resultA;
    }
    return pay_trade_user_fee($tradeId, (int)$trade['user_b_id']);
}

function request_bnpl(int $tradeId, int $userId, float $amount, int $months = 3): array {
    $months = max(3, min(12, $months));
    if ($amount <= 0) return ['error' => 'مبلغ BNPL باید بیشتر از صفر باشد'];

    $existing = DB::fetch(
        'SELECT id FROM bnpl_requests WHERE trade_id = ? AND user_id = ? AND status IN ("pending","approved","active")',
        [$tradeId, $userId]
    );
    if ($existing) return ['error' => 'درخواست BNPL قبلاً ثبت شده'];

    $monthly = (int)ceil($amount / $months * 1.05);
    $id = DB::insert('bnpl_requests', [
        'trade_id'    => $tradeId,
        'user_id'     => $userId,
        'amount'      => $amount,
        'months'      => $months,
        'monthly_fee' => $monthly,
        'status'      => 'pending',
    ]);
    return ['success' => true, 'id' => $id, 'monthly_fee' => $monthly];
}

function approve_bnpl(int $requestId): void {
    $req = DB::fetch('SELECT * FROM bnpl_requests WHERE id = ?', [$requestId]);
    if (!$req || $req['status'] !== 'pending') return;

    DB::update('bnpl_requests', [
        'status'      => 'active',
        'approved_at' => date('Y-m-d H:i:s'),
        'lendtech_ref'=> 'LT-' . strtoupper(substr(md5((string)$requestId), 0, 8)),
    ], 'id = ?', [$requestId]);

    DB::update('trades', [
        'bnpl_active' => 1,
        'bnpl_months' => $req['months'],
    ], 'id = ?', [$req['trade_id']]);
}

function subscribe_to_plan(int $userId, string $planSlug, int $months = 1, bool $paidByGateway = false, ?int $paymentId = null): array {
    $plan = DB::fetch('SELECT * FROM subscription_plans WHERE slug = ?', [$planSlug]);
    if (!$plan) return ['error' => 'پلن نامعتبر'];

    $months = max(1, min(12, $months));
    $user   = DB::fetch('SELECT * FROM users WHERE id = ?', [$userId]);
    $cost   = (float)$plan['price_month'] * $months;

    if (!$paidByGateway && (float)$user['credit_balance'] < $cost) {
        return ['error' => 'موجودی ' . CREDIT_UNIT . ' کافی نیست — نیاز: ' . fmt_credit($cost)];
    }

    $starts = date('Y-m-d H:i:s');
    $ends   = date('Y-m-d H:i:s', strtotime("+{$months} months"));

    $orderId = DB::insert('subscription_orders', [
        'user_id'     => $userId,
        'plan'        => $planSlug,
        'months'      => $months,
        'amount_paid' => $cost,
        'starts_at'   => $starts,
        'ends_at'     => $ends,
        'status'      => 'active',
    ]);

    // ثبت خرید اشتراک در تاریخچه تراکنش‌های کیف پول.
    // پرداخت درگاهی فقط در دفتر ثبت می‌شود و موجودی کیف پول دست نمی‌خورد.
    credit_transact($userId, 'subscription', -$cost, "خرید اشتراک {$plan['name']} ({$months} ماه)", [
        'ref_type'       => 'subscription_order',
        'ref_id'         => $orderId,
        'payment_id'     => $paymentId,
        'affect_balance' => !$paidByGateway,
    ]);

    $userUpdate = [
        'subscription_plan'  => $planSlug,
        'subscription_until' => $ends,
    ];
    // اعتبار ارتقای رایگان آگهی متناسب با پلن و مدت خریداری‌شده
    if (db_has_column('users', 'bump_credits')) {
        $userUpdate['bump_credits'] = (int)$plan['bump_credits'] * $months;
    }
    DB::update('users', $userUpdate, 'id = ?', [$userId]);

    return ['success' => true, 'ends_at' => $ends, 'plan' => $plan['name'], 'order_id' => $orderId];
}

function promote_listing(int $listingId, int $userId, string $type): array {
    if (!isset(BUMP_PRICE_KBC[$type])) return ['error' => 'نوع ارتقا نامعتبر'];

    $listing = DB::fetch(
        'SELECT * FROM listings WHERE id = ? AND user_id = ? AND status = "active"',
        [$listingId, $userId]
    );
    if (!$listing) return ['error' => 'آگهی یافت نشد'];

    $price = BUMP_PRICE_KBC[$type];
    $hours = BUMP_DURATION_H[$type];
    $user  = DB::fetch('SELECT * FROM users WHERE id = ?', [$userId]);

    if ($price > 0 && (float)$user['credit_balance'] < $price) {
        return ['error' => 'موجودی ' . CREDIT_UNIT . ' کافی نیست — نیاز: ' . fmt_credit($price)];
    }

    $ends = date('Y-m-d H:i:s', strtotime("+{$hours} hours"));
    $bumpId = DB::insert('listing_bumps', [
        'listing_id'  => $listingId,
        'user_id'     => $userId,
        'type'        => $type,
        'duration_h'  => $hours,
        'amount_paid' => $price,
        'starts_at'   => date('Y-m-d H:i:s'),
        'ends_at'     => $ends,
    ]);

    if ($price > 0) {
        credit_transact($userId, 'fee', -$price, ucfirst($type) . " listing #$listingId", [
            'ref_type'   => 'listing_bump',
            'ref_id'     => $bumpId,
            'listing_id' => $listingId,
        ]);
    }

    DB::update('listings',
        $type === 'feature' ? ['featured_until' => $ends] : ['bump_until' => $ends],
        'id = ?',
        [$listingId]
    );

    return ['success' => true, 'ends_at' => $ends, 'type' => $type];
}

function request_expert_inspection(int $listingId, int $userId, ?int $tradeId = null, string $type = 'self_request'): array {
    $listing = DB::fetch('SELECT * FROM listings WHERE id = ?', [$listingId]);
    if (!$listing) return ['error' => 'آگهی یافت نشد'];

    $user = DB::fetch('SELECT credit_balance FROM users WHERE id = ?', [$userId]);
    if ((float)$user['credit_balance'] < INSPECTION_KBC) {
        return ['error' => 'موجودی ' . CREDIT_UNIT . ' کافی نیست — هزینه بازرسی: ' . fmt_credit(INSPECTION_KBC)];
    }

    $id = DB::insert('inspection_requests', [
        'listing_id' => $listingId,
        'user_id'    => $userId,
        'trade_id'   => $tradeId,
        'type'       => $type,
        'status'     => 'pending',
        'price'      => INSPECTION_KBC * 1000,
    ]);

    credit_transact($userId, 'fee', -INSPECTION_KBC, "بازرسی کارشناس آگهی #$listingId", [
        'ref_type'   => 'inspection_request',
        'ref_id'     => $id,
        'listing_id' => $listingId,
    ]);

    DB::update('listings', [
        'needs_inspection'   => 1,
        'inspection_status'  => 'requested',
    ], 'id = ?', [$listingId]);

    return ['success' => true, 'id' => $id];
}

function listing_mode_label(string $mode): string {
    return match ($mode) {
        'sell' => 'فروش',
        'both' => 'معاوضه یا فروش',
        default => 'معاوضه',
    };
}

/** آیکون بوت‌استرپ مربوط به نوع معامله. */
function listing_mode_icon(string $mode): string {
    return match ($mode) {
        'sell' => 'bi-cash-coin',
        'both' => 'bi-arrow-left-right',
        default => 'bi-arrow-left-right',
    };
}

/** برچسب فارسی برای نوع معامله (deal_type) */
function deal_type_label(?string $type): string {
    return match ($type) {
        'sell' => 'فروش',
        'both' => 'معاوضه یا فروش',
        default => 'معاوضه',
    };
}

/** آیکون مربوط به نوع معامله (deal_type) */
function deal_type_icon(?string $type): string {
    return match ($type) {
        'sell' => 'bi-cash-coin',
        'both' => 'bi-arrow-repeat',
        default => 'bi-arrow-left-right',
    };
}

// Legacy kyc_status (none/pending/approved/rejected) + tier labels when available
function kyc_status_label(string $status): string {
    if (function_exists('kyc_status_labels') && isset(kyc_status_labels()[$status])) {
        return kyc_tier_status_label($status);
    }
    return match ($status) {
        'pending'  => 'در انتظار بررسی',
        'approved' => 'تأیید شده',
        'rejected' => 'رد شده',
        default    => 'ثبت نشده',
    };
}

// ─── Platform fee & trade completion ─────────────────────────────────────

function complete_trade(int $tradeId): array {
    $pdo = DB::pdo();
    if ($pdo->inTransaction()) {
        return ['error' => 'تکمیل معامله در وضعیت فعلی ممکن نیست.'];
    }
    $pdo->beginTransaction();
    try {
        // Lock the trade before checking its state so concurrent confirmations
        // cannot release escrow or grant completion rewards twice.
        $trade = DB::fetch('SELECT * FROM trades WHERE id = ? FOR UPDATE', [$tradeId]);
        if (!$trade) {
            $pdo->rollBack();
            return ['error' => 'معامله یافت نشد'];
        }
        if ($trade['status'] !== 'user_b_confirmed') {
            $pdo->rollBack();
            return ['error' => 'این معامله در وضعیت قابل تکمیل نیست.'];
        }

        $fee = 0.0;
        if ($trade['escrow_status'] === 'held') {
            $listingA = DB::fetch('SELECT id, category_id, estimated_value FROM listings WHERE id = ?', [$trade['listing_a_id']]);
            $listingB = $trade['listing_b_id'] ? DB::fetch('SELECT id, category_id, estimated_value FROM listings WHERE id = ?', [$trade['listing_b_id']]) : null;
            $lockedUsers = DB::fetchAll('SELECT id, provider_type, credit_balance FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE', [(int)$trade['user_a_id'], (int)$trade['user_b_id']]);
            $usersById = array_column($lockedUsers, null, 'id');
            $userA = $usersById[(int)$trade['user_a_id']] ?? null;
            $userB = $usersById[(int)$trade['user_b_id']] ?? null;
            if (!$userA || !$userB) {
                throw new RuntimeException('trade participant missing');
            }

            $valueA = (float)($listingA['estimated_value'] ?? 0);
            $valueB = (float)($listingB['estimated_value'] ?? 0);

            $rateA = get_commission_rate_for((int)($listingA['category_id'] ?? 0), (string)($userA['provider_type'] ?? null));
            $rateB = $listingB ? get_commission_rate_for((int)($listingB['category_id'] ?? 0), (string)($userB['provider_type'] ?? null)) : (float)PLATFORM_FEE_RATE;

            $feeA = $valueA > 0 ? max(1, (int)round($valueA * $rateA)) : 0;
            $feeB = $valueB > 0 ? max(1, (int)round($valueB * $rateB)) : 0;

            if ($feeA > 0 && (float)($userA['credit_balance'] ?? 0) < $feeA) {
                $pdo->rollBack();
                return ['error' => 'موجودی شما برای پرداخت کارمزد پلتفرم کافی نیست. نیاز به ' . fmt_credit($feeA - (float)($userA['credit_balance'] ?? 0)) . ' دارید.', 'required_amount' => $feeA - (float)($userA['credit_balance'] ?? 0), 'user_id' => (int)$trade['user_a_id']];
            }
            if ($feeB > 0 && (float)($userB['credit_balance'] ?? 0) < $feeB) {
                $pdo->rollBack();
                return ['error' => 'موجودی طرف مقابل برای پرداخت کارمزد پلتفرم کافی نیست. نیاز به ' . fmt_credit($feeB - (float)($userB['credit_balance'] ?? 0)) . ' دارید.', 'required_amount' => $feeB - (float)($userB['credit_balance'] ?? 0), 'user_id' => (int)$trade['user_b_id']];
            }

            $fee = escrow_release_with_fee($tradeId);
        }

        credit_transact((int)$trade['user_a_id'], 'trade_credit', 10, 'پاداش تکمیل معامله #' . $tradeId, [
            'ref_type'   => 'trade',
            'ref_id'     => $tradeId,
            'trade_id'   => $tradeId,
            'listing_id' => wallet_listing_for_trade_user($trade, (int)$trade['user_a_id']),
        ]);
        credit_transact((int)$trade['user_b_id'], 'trade_credit', 10, 'پاداش تکمیل معامله #' . $tradeId, [
            'ref_type'   => 'trade',
            'ref_id'     => $tradeId,
            'trade_id'   => $tradeId,
            'listing_id' => wallet_listing_for_trade_user($trade, (int)$trade['user_b_id']),
        ]);

        $updated = DB::query('UPDATE trades SET status = "completed", completed_at = NOW() WHERE id = ? AND status = "user_b_confirmed"', [$tradeId]);
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('trade completion state changed');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (function_exists('swapin_debug_log')) {
            try {
                swapin_debug_log('trade-completion-failed', ['trade_id' => $tradeId, 'type' => get_class($e)]);
            } catch (Throwable) {
                // Logging must not hide the transaction result.
            }
        }
        return ['error' => 'تکمیل معامله انجام نشد. دوباره تلاش کنید.'];
    }

    behavior_record_business_event('transaction_complete', (int)$trade['user_a_id'], 'trade', $tradeId);
    behavior_record_business_event('transaction_complete', (int)$trade['user_b_id'], 'trade', $tradeId);
    return ['success' => true, 'fee' => $fee];
}

function escrow_release_with_fee(int $tradeId): float {
    $trade = DB::fetch('SELECT * FROM trades WHERE id = ?', [$tradeId]);
    if (!$trade) return 0.0;

    $listingA = DB::fetch('SELECT id, category_id, estimated_value FROM listings WHERE id = ?', [$trade['listing_a_id']]);
    $listingB = $trade['listing_b_id'] ? DB::fetch('SELECT id, category_id, estimated_value FROM listings WHERE id = ?', [$trade['listing_b_id']]) : null;
    $userA = DB::fetch('SELECT provider_type FROM users WHERE id = ?', [(int)$trade['user_a_id']]);
    $userB = DB::fetch('SELECT provider_type FROM users WHERE id = ?', [(int)$trade['user_b_id']]);

    $valueA = (float)($listingA['estimated_value'] ?? 0);
    $valueB = (float)($listingB['estimated_value'] ?? 0);

    $rateA = get_commission_rate_for((int)($listingA['category_id'] ?? 0), (string)($userA['provider_type'] ?? null));
    $rateB = $listingB ? get_commission_rate_for((int)($listingB['category_id'] ?? 0), (string)($userB['provider_type'] ?? null)) : (float)PLATFORM_FEE_RATE;

    $feeA = $valueA > 0 ? max(1, (int)round($valueA * $rateA)) : 0;
    $feeB = $valueB > 0 ? max(1, (int)round($valueB * $rateB)) : 0;
    $totalFee = $feeA + $feeB;
    $rateALabel = commission_rate_label($rateA);
    $rateBLabel = commission_rate_label($rateB);

    if ($feeA > 0) {
        credit_transact(
            (int)$trade['user_a_id'],
            'fee',
            -$feeA,
            'کارمزد پلتفرم ' . $rateALabel . ' — معامله #' . $tradeId,
            [
                'ref_type'   => 'trade',
                'ref_id'     => $tradeId,
                'trade_id'   => $tradeId,
                'listing_id' => $trade['listing_a_id'],
            ]
        );
        DB::insert('escrow_transactions', [
            'trade_id' => $tradeId,
            'user_id'  => $trade['user_a_id'],
            'amount'   => $feeA,
            'type'     => 'fee_deduct',
            'note'     => 'کارمزد پلتفرم ' . $rateALabel . ' — معامله #' . $tradeId,
        ]);
    }
    
    if ($feeB > 0) {
        credit_transact(
            (int)$trade['user_b_id'],
            'fee',
            -$feeB,
            'کارمزد پلتفرم ' . $rateBLabel . ' — معامله #' . $tradeId,
            [
                'ref_type'   => 'trade',
                'ref_id'     => $tradeId,
                'trade_id'   => $tradeId,
                'listing_id' => $trade['listing_b_id'],
            ]
        );
        DB::insert('escrow_transactions', [
            'trade_id' => $tradeId,
            'user_id'  => $trade['user_b_id'],
            'amount'   => $feeB,
            'type'     => 'fee_deduct',
            'note'     => 'کارمزد پلتفرم ' . $rateBLabel . ' — معامله #' . $tradeId,
        ]);
    }

    // Release any remaining escrow amount to the correct user
    if ($trade['escrow_status'] === 'held' && (float)$trade['escrow_amount'] > 0) {
        $escrowAmount = (float)$trade['escrow_amount'];
        
        // Determine who should receive the escrow
        if ((float)$trade['credit_diff'] > 0) {
            // User A should receive (escrow was from user B)
            credit_transact(
                (int)$trade['user_a_id'],
                'trade_credit',
                $escrowAmount,
                'دریافت معامله #' . $tradeId,
                [
                    'ref_type'   => 'trade',
                    'ref_id'     => $tradeId,
                    'trade_id'   => $tradeId,
                    'listing_id' => $trade['listing_a_id'],
                ]
            );
        } elseif ((float)$trade['credit_diff'] < 0) {
            // User B should receive (escrow was from user A)
            credit_transact(
                (int)$trade['user_b_id'],
                'trade_credit',
                $escrowAmount,
                'دریافت معامله #' . $tradeId,
                [
                    'ref_type'   => 'trade',
                    'ref_id'     => $tradeId,
                    'trade_id'   => $tradeId,
                    'listing_id' => $trade['listing_b_id'],
                ]
            );
        }
        
        DB::insert('escrow_transactions', [
            'trade_id' => $tradeId,
            'user_id'  => (float)$trade['credit_diff'] > 0 ? $trade['user_a_id'] : $trade['user_b_id'],
            'amount'   => $escrowAmount,
            'type'     => 'release',
            'note'     => 'آزادسازی پس از تکمیل معامله',
        ]);
        
        DB::update('trades', ['escrow_status' => 'released'], 'id = ?', [$tradeId]);
    } else {
        DB::update('trades', ['escrow_status' => 'released'], 'id = ?', [$tradeId]);
    }

    return $totalFee;
}

// ─── Swap Score ───────────────────────────────────────────────────────────

function swap_score_label(int $score): string {
    return match (true) {
        $score >= 80 => 'عالی',
        $score >= 60 => 'خوب',
        $score >= 40 => 'متوسط',
        default      => 'تازه‌کار',
    };
}

function compute_swap_score(int $userId): array {
    static $cache = [];
    if (isset($cache[$userId])) return $cache[$userId];

    $user = DB::fetch(
        'SELECT kyc_status, rating, rating_count FROM users WHERE id = ?',
        [$userId]
    ) ?: ['kyc_status' => 'none', 'rating' => 0];

    $breakdown = [];
    $score     = 0;

    $kycPts = ($user['kyc_status'] ?? '') === 'approved' ? 20 : 0;
    $breakdown['kyc'] = ['label' => 'احراز هویت', 'points' => $kycPts, 'max' => 20];
    $score += $kycPts;

    $trades   = (int)(DB::fetch(
        'SELECT COUNT(*) AS c FROM trades WHERE (user_a_id = ? OR user_b_id = ?) AND status = "completed"',
        [$userId, $userId]
    )['c'] ?? 0);
    $tradePts = min(10, $trades) * 3;
    $breakdown['trades'] = ['label' => 'معاملات موفق', 'points' => $tradePts, 'max' => 30, 'count' => $trades];
    $score += $tradePts;

    $rating    = (float)($user['rating'] ?? 0);
    $ratingPts = $rating > 0 ? (int)round(($rating / 5) * 30) : 0;
    $breakdown['rating'] = ['label' => 'رضایت کاربران', 'points' => $ratingPts, 'max' => 30];
    $score += $ratingPts;

    $openDisputes = (int)(DB::fetch(
        'SELECT COUNT(*) AS c FROM disputes WHERE against = ? AND status IN ("open","reviewing")',
        [$userId]
    )['c'] ?? 0);
    $trustPts = $openDisputes === 0 ? 20 : max(0, 20 - $openDisputes * 10);
    $breakdown['trust'] = ['label' => 'بدون شکایت فعال', 'points' => $trustPts, 'max' => 20];
    $score += $trustPts;

    $score = min(100, $score);
    $cache[$userId] = [
        'score'     => $score,
        'breakdown' => $breakdown,
        'label'     => swap_score_label($score),
    ];
    return $cache[$userId];
}

// ─── Match engine (swap / multi-swap) ─────────────────────────────────────

function text_matches_want(string $want, string $title, string $catName = ''): bool {
    $wantLower  = mb_strtolower(trim($want));
    $titleLower = mb_strtolower(trim($title));
    $catLower   = mb_strtolower(trim($catName));

    if ($wantLower === '' || $titleLower === '') return false;
    if (mb_strpos($titleLower, $wantLower) !== false || mb_strpos($wantLower, $titleLower) !== false) {
        return true;
    }

    foreach (preg_split('/[\/،,\+\-\|]+/u', $want) ?: [] as $part) {
        $part = trim(mb_strtolower($part));
        if (mb_strlen($part) < 2) continue;
        if (mb_strpos($titleLower, $part) !== false) return true;
        if ($catLower && mb_strpos($catLower, $part) !== false) return true;
    }
    return false;
}

function listing_wants_item(array $listing, array $target): bool {
    if (empty($listing['want_in_return'])) return false;
    return text_matches_want(
        $listing['want_in_return'],
        $target['title'] ?? '',
        $target['cat_name'] ?? ''
    );
}

/**
 * Numeric "needs match" score (0–100) — how well listing's want_in_return matches target listing.
 */
function listing_wants_score(array $listing, array $target): int {
    $want = trim((string)($listing['want_in_return'] ?? ''));
    if ($want === '') return 0;

    $title = mb_strtolower((string)($target['title'] ?? ''));
    $cat   = mb_strtolower((string)($target['cat_name'] ?? ''));
    $wantL = mb_strtolower($want);

    $exactHit = text_matches_want($want, $target['title'] ?? '', $target['cat_name'] ?? '');
    if ($exactHit) return 92;

    $score = 12;

    if ($cat !== '' && mb_strpos($wantL, $cat) !== false) {
        $score += 28;
    }
    $titleWords = preg_split('/\s+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $hits = 0;
    foreach ($titleWords as $w) {
        if (mb_strlen($w) >= 3 && mb_strpos($wantL, $w) !== false) {
            $hits++;
        }
    }
    if ($hits > 0) {
        $score += min(40, 14 * $hits);
    }
    $wantWords = preg_split('/\s+/u', $wantL, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $revHits = 0;
    foreach ($wantWords as $w) {
        if (mb_strlen($w) >= 3 && mb_strpos($title, $w) !== false) {
            $revHits++;
        }
    }
    if ($revHits > 0) {
        $score += min(30, 10 * $revHits);
    }
    return max(0, min(100, $score));
}

/** Category match score (0–100). Same category = 96, shared parent = 44–58. */
function listing_category_score(array $a, array $b): int {
    $aCat = (int)($a['category_id'] ?? 0);
    $bCat = (int)($b['category_id'] ?? 0);
    if ($aCat <= 0 || $bCat <= 0) {
        return 0;
    }
    if ($aCat === $bCat) {
        return 96;
    }
    $aParent = (int)($a['cat_parent_id'] ?? 0);
    $bParent = (int)($b['cat_parent_id'] ?? 0);
    if ($aParent > 0 && $aParent === $bCat) {
        return 58;
    }
    if ($bParent > 0 && $bParent === $aCat) {
        return 58;
    }
    if ($aParent > 0 && $bParent > 0 && $aParent === $bParent) {
        return 44;
    }
    return 0;
}

/** Value proximity score (0–100) — closer estimated values get higher scores, wide gap still gets floor. */
function listing_value_score(array $a, array $b): int {
    $va = (float)($a['estimated_value'] ?? 0);
    $vb = (float)($b['estimated_value'] ?? 0);
    if ($va <= 0 || $vb <= 0) return 40;
    $max = max($va, $vb);
    $min = min($va, $vb);
    if ($max <= 0) return 40;
    $ratio = $min / $max;
    if ($ratio >= 0.95) return 95;
    if ($ratio >= 0.85) return 85;
    if ($ratio >= 0.70) return 72;
    if ($ratio >= 0.55) return 58;
    if ($ratio >= 0.38) return 42;
    if ($ratio >= 0.22) return 28;
    return 18;
}

/**
 * Success probability estimate (0–100) derived from seller stats + mutual match + category demand.
 */
function listing_success_probability_score(array $candidate, array $mine, bool $mutual, bool $theyWant, bool $iWant): int {
    $base = 30;

    if ($mutual) $base += 32;
    elseif ($theyWant && $iWant) $base += 28;
    elseif ($theyWant || $iWant) $base += 14;

    $verified = $candidate['seller_verified'] ?? null;
    $rating   = (float)($candidate['seller_rating'] ?? 0);
    $trades   = (int)($candidate['seller_completed_trades'] ?? 0);
    if ($verified === 'approved' || $verified === 'verified' || $verified === 'full' || !empty($candidate['is_verified'])) {
        $base += 10;
    }
    if ($rating >= 4.5) $base += 8;
    elseif ($rating >= 4.0) $base += 5;
    elseif ($rating >= 3.0) $base += 2;
    if ($trades >= 10) $base += 7;
    elseif ($trades >= 3) $base += 4;

    $daysOld = max(0, (time() - (int)strtotime($candidate['created_at'] ?? 'now')) / 86400);
    if ($daysOld <= 3) $base += 6;
    elseif ($daysOld <= 10) $base += 4;
    elseif ($daysOld <= 30) $base += 2;

    return max(0, min(100, $base));
}

/** Loose match: same category or meaningful keyword overlap in want text */
function listing_loose_match(array $a, array $b): bool {
    if (listing_wants_item($a, $b) || listing_wants_item($b, $a)) {
        return true;
    }
    if (!empty($a['category_id']) && (int)$a['category_id'] === (int)($b['category_id'] ?? 0)) {
        return !empty(trim((string)($a['want_in_return'] ?? ''))) || !empty(trim((string)($b['want_in_return'] ?? '')));
    }
    $stopWords = ['برای', 'با', 'یک', 'عدد', 'نو', 'خوب', 'عالی', 'مدل', 'اصل', 'و'];
    $words = preg_split('/\s+/u', mb_strtolower($b['title'] ?? '')) ?: [];
    foreach ($words as $w) {
        if (mb_strlen($w) < 3 || in_array($w, $stopWords, true)) {
            continue;
        }
        if (mb_strpos(mb_strtolower($a['want_in_return'] ?? ''), $w) !== false) {
            return true;
        }
    }
    return false;
}

/** Minimum quality bar so weak/irrelevant pairs are not shown as swap suggestions. */
function swap_match_passes_quality_filter(
    int $weightedScore,
    bool $mutual,
    bool $theyWantMine,
    bool $iWantTheirs,
    int $scoreNeed,
    int $scoreCat,
    int $scoreValue
): bool {
    if ($weightedScore < 40) {
        return false;
    }
    if ($mutual) {
        return $weightedScore >= 42;
    }
    if ($theyWantMine || $iWantTheirs) {
        return $weightedScore >= 45 && $scoreNeed >= 18;
    }
    // Loose match only — require stronger category/value alignment
    return $weightedScore >= 52
        && ($scoreCat >= 44 || $scoreNeed >= 22)
        && $scoreValue >= 35;
}

function find_swap_matches(int $userId, int $limit = 6): array {
    $myListings = DB::fetchAll(
        'SELECT l.*, c.name AS cat_name, c.slug AS cat_slug, c.parent_id AS cat_parent_id
         FROM listings l
         JOIN categories c ON c.id = l.category_id
         WHERE l.user_id = ? AND l.status = "active"
           AND (l.review_status = "approved" OR l.review_status IS NULL)',
        [$userId]
    );
    if (empty($myListings)) {
        return [];
    }

    $pool = DB::fetchAll(
        'SELECT l.*, u.name AS seller_name, c.name AS cat_name, c.slug AS cat_slug, c.parent_id AS cat_parent_id,
                u.kyc_status AS seller_verified,
                COALESCE(u.rating, 0) AS seller_rating,
                (SELECT COUNT(*) FROM trades WHERE (user_a_id = u.id OR user_b_id = u.id) AND status = "completed") AS seller_completed_trades,
                (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb
         FROM listings l
         JOIN users u ON u.id = l.user_id
         JOIN categories c ON c.id = l.category_id
         WHERE l.status = "active" AND l.review_status = "approved" AND l.user_id != ?
         ORDER BY l.created_at DESC LIMIT 150',
        [$userId]
    );

    $matches = [];
    foreach ($myListings as $mine) {
        foreach ($pool as $c) {
            $theyWantMine = listing_wants_item($c, $mine);
            $iWantTheirs  = listing_wants_item($mine, $c);
            $loose        = !$theyWantMine && !$iWantTheirs && listing_loose_match($mine, $c);

            if (!$theyWantMine && !$iWantTheirs && !$loose) continue;
            $mutual = $theyWantMine && $iWantTheirs;

            $score_need     = max(listing_wants_score($c, $mine), listing_wants_score($mine, $c));
            $score_cat      = listing_category_score($mine, $c);
            $score_value    = listing_value_score($mine, $c);
            $score_success  = listing_success_probability_score($c, $mine, $mutual, $theyWantMine, $iWantTheirs);

            $WEIGHT_NEED    = 0.34;
            $WEIGHT_CAT     = 0.22;
            $WEIGHT_VALUE   = 0.24;
            $WEIGHT_SUCCESS = 0.20;

            $weightedScore = (int)round(
                $score_need    * $WEIGHT_NEED  +
                $score_cat     * $WEIGHT_CAT   +
                $score_value   * $WEIGHT_VALUE +
                $score_success * $WEIGHT_SUCCESS
            );
            if ($mutual) {
                $weightedScore = min(100, $weightedScore + 8);
            }
            $weightedScore = max(0, min(100, $weightedScore));

            if (!swap_match_passes_quality_filter(
                $weightedScore,
                $mutual,
                $theyWantMine,
                $iWantTheirs,
                $score_need,
                $score_cat,
                $score_value
            )) {
                continue;
            }

            $matches[] = array_merge($c, [
                'match_score'       => $weightedScore,
                'score_need'        => $score_need,
                'score_category'    => $score_cat,
                'score_value'       => $score_value,
                'score_success'     => $score_success,
                'match_listing_id'  => $mine['id'],
                'match_title'       => $mine['title'],
                'mutual'            => $mutual,
            ]);
        }
    }

    usort($matches, fn($a, $b) => $b['match_score'] <=> $a['match_score']);

    $seen = [];
    $out  = [];
    foreach ($matches as $m) {
        if (isset($seen[$m['id']])) continue;
        $seen[$m['id']] = true;
        $out[] = $m;
        if (count($out) >= $limit) break;
    }
    return $out;
}

function find_triangular_swaps(int $userId, int $limit = 4): array {
    $myListings = DB::fetchAll(
        'SELECT l.*, c.name AS cat_name, c.slug AS cat_slug, c.parent_id AS cat_parent_id
         FROM listings l
         JOIN categories c ON c.id = l.category_id
         WHERE l.user_id = ? AND l.status = "active"
           AND (l.review_status = "approved" OR l.review_status IS NULL)',
        [$userId]
    );
    if (empty($myListings)) return [];

    $pool = DB::fetchAll(
        'SELECT l.*, u.name AS seller_name, c.name AS cat_name,
                (SELECT filename FROM listing_images WHERE listing_id = l.id AND is_primary = 1 LIMIT 1) AS thumb
         FROM listings l
         JOIN users u ON u.id = l.user_id
         JOIN categories c ON c.id = l.category_id
         WHERE l.status = "active" AND l.review_status = "approved"
         ORDER BY l.created_at DESC LIMIT 120'
    );

    $chains = [];
    foreach ($myListings as $mine) {
        foreach ($pool as $a) {
            if ((int)$a['user_id'] === $userId) continue;
            if (!listing_wants_item($a, $mine)) continue;

            foreach ($pool as $b) {
                if ($b['id'] === $a['id'] || (int)$b['user_id'] === $userId || (int)$b['user_id'] === (int)$a['user_id']) continue;
                if (!listing_wants_item($b, $a)) continue;

                foreach ($pool as $c) {
                    if ($c['id'] === $a['id'] || $c['id'] === $b['id']) continue;
                    if ((int)$c['user_id'] === $userId) continue;
                    if ((int)$c['user_id'] === (int)$a['user_id'] || (int)$c['user_id'] === (int)$b['user_id']) continue;
                    if (!listing_wants_item($c, $b)) continue;
                    if (!listing_wants_item($mine, $c)) continue;

                    $key = implode('-', [(int)$mine['id'], (int)$a['id'], (int)$b['id'], (int)$c['id']]);
                    $chains[$key] = [
                        'mine'  => $mine,
                        'chain' => [$a, $b, $c],
                    ];
                    if (count($chains) >= $limit) return array_values($chains);
                }
            }
        }
    }
    return array_values($chains);
}
