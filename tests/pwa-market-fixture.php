<?php
// Render real cards without bootstrapping the app or using any user data.
if (PHP_SAPI !== 'cli') exit(1);
const APP_URL = 'https://fixture.invalid';
const UPLOAD_URL = '/images/';
function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function auth_user() { return null; }
function listing_url($l) { return '/item/'.$l['id']; }
function fmt_credit($v) { return number_format($v).' تومان'; }
function timeago($v) { return 'امروز'; }
function db_has_table($table) { return $table === 'store_orders'; }
function db_table_columns($table) { return []; }
class DB {
    static function fetchAll($query, $args) { return []; }
    static function fetch($query, $args) {
        if (str_contains($query, 'seller_type')) return ['seller_type'=>'user'];
        if (str_contains($query, 'store_orders')) return null;
        throw new RuntimeException('Unexpected fixture query');
    }
}
function deal_type_label($v) { return ['swap'=>'معاوضه', 'sell'=>'فروش', 'both'=>'معاوضه یا فروش'][$v]; }
function deal_type_icon($v) { return 'bi-star'; }
function listing_all_promotions_meta($l) {
    return $l['id'] === 1 ? [
        ['label'=>'VIP','badge_class'=>'listing-promo-badge--vip','card_class'=>'listing-plan-vip'],
        ['label'=>'ویژه','badge_class'=>'listing-promo-badge--featured'],
    ] : [];
}
$GLOBALS['lc_mt_rooms'] = [];
$GLOBALS['lc_card_assets_loaded'] = true;
foreach (['premium-horizontal','vertical'] as $cardLayout) {
    ob_start();
    foreach (['swap','sell','both','swap','sell','swap','swap'] as $i => $mode) {
        $user = $i === 6 ? ['id'=>8] : null;
        $l = [
            'id'=>$i+1, 'user_id'=>8, 'category_id'=>1, 'listing_mode'=>$mode, 'status'=>'active',
            'deal_type'=>$i === 3 ? 'sell' : $mode, 'sell_price'=>$i === 1 ? 12000 : 0,
            'estimated_value'=>125000000000, 'city'=>'تهران', 'created_at'=>'2026-01-01',
            'title'=>$i === 0 ? 'دوربین '.str_repeat('QCY2026',20) : 'کتاب داستان',
            'want_in_return'=>$i === 2 ? '' : str_repeat('کالای سالم و تمیز ',15),
        ];
        echo $cardLayout === 'vertical' ? '<div class="all-page-listing-card">' : '<div class="listings-scroll-card">';
        include __DIR__.'/../includes/listing_card.php';
        echo '</div>';
    }
    $cards[$cardLayout] = ob_get_clean();
}
echo json_encode($cards, JSON_THROW_ON_ERROR);
