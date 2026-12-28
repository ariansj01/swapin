<?php
// CLI only. Render the real presentation layer with no application bootstrap or network.
if (PHP_SAPI !== 'cli') exit(1);
const APP_URL = 'https://fixture.invalid';
const APP_NAME = 'سواپین';
const UPLOAD_URL = '/images/';
const CREDIT_UNIT = 'تومان';
const INSPECTION_KBC = 1;
function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
function auth_user() {return null;}
function mask_contact_numbers($v) {return $v;}
function render_footer(){echo '<nav class="mobile-bottom-nav" style="min-height:78px"><a class="mobile-bottom-nav__item"><i class="bi bi-house"></i>خانه</a></nav>
<div class="support-widget"><button class="support-widget__toggle" aria-label="پشتیبانی"><i class="bi bi-headset"></i></button></div>
<script src="/src/js/app.js"></script>';}
function csrf_field(){return '';}
function fmt_num($v){return (string)$v;}
function fmt_credit($v){return number_format($v).' تومان';}
function timeago($v){return 'امروز';}
function multi_trade_enabled(){return true;}
function listing_card_prefetch($rows){}
function db_table_columns($table){return [];}
function listing_url($l){return '/item/'.$l['id'];}
function condition_label($v){return 'سالم';}
function deal_type_label($v){return 'معاوضه';}
function deal_type_icon($v){return 'bi-star';}
function listing_all_promotions_meta($l){return [['label'=>'ویژه'],['label'=>'پربازدید']];}
function listing_nearby_default_radius_km(){return 5;}
function listing_nearby_max_radius_km(){return 50;}
function render_listing_specs($row) {
    return '<div class="lv-specs"><div class="lv-specs__row"><span class="lv-specs__label">ارزش</span>
      <span class="lv-specs__value">۱۲۵٬۰۰۰٬۰۰۰٬۰۰۰ تومان</span></div></div>';
}
if (!function_exists('mb_strimwidth')) {function mb_strimwidth($s,...$args){return $s;}}
class DB {static function fetchAll(...$args){return [];}}
$GLOBALS['lc_mt_rooms']=[];
$id=1;
$reviewStatus='approved';
$creditDigits=8;
$listing=['id'=>1,'user_id'=>2,'status'=>'active','listing_mode'=>'swap','created_at'=>'2025-01-01',
    'seller_name'=>'فروشنده نمونه','title'=>str_repeat('کالای سالم با بسته‌بندی اصلی ',4),'city'=>'شیراز',
    'description'=>str_repeat('توضیحات آگهی برای آزمون نمایش متن و فاصله‌ها. ',22),
    'want_in_return'=>str_repeat('خواسته بلند فروشنده ',18).'پایان','want_cat_name'=>'گوشی','estimated_value'=>125000000000,
    'condition'=>'new','category_id'=>2,'category_name'=>'دیجیتال','inspection_status'=>'approved','views'=>1];
$isOwner=$argv[1]==='owner';
$user=$argv[1]==='guest'?null:['id'=>$isOwner?2:3];
$myListings=$user && $argv[1]!=='empty' ? [['id'=>4,'condition'=>'new','title'=>'کالای من','thumb'=>null,'estimated_value'=>10,'city'=>'شیراز']] : [];
$related=[['id'=>5,'title'=>'کالای مشابه','want_in_return'=>'آزمون','thumb'=>'one.svg']+$listing];
$images=$isOwner?[]:[['filename'=>'one.svg'],['filename'=>'two.svg']];
$canOfferMobile=!$isOwner;
$showNearbySection=true;
$showSwapSuggestions=$listingIsReserved=$isSaved=$isStoreSwappable=$tradeAccepted=$canBuy=false;
$relatedTarget=$myOffer=$myStoreOffer=$_listingLoc=$mtListingRoom=null;
$isoReverseMatches=$myIsoForListing=$swapLandingLinks=[];
$offerError=$offerSuccess='';
$chatUrl='/chat';
$_breadcrumbItems=[['name'=>'خانه','url'=>'/']];
echo '<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="app-url" content="'.APP_URL.'">';
$layout=file_get_contents('includes/layout.php');
preg_match_all('~<link rel="stylesheet" href="[^"]+?(/src/(?:css/(?:fonts|main)|vendor/bootstrap-icons/bootstrap-icons)\.css)~',$layout,$matches);
foreach (array_unique($matches[1]) as $file) echo '<link rel="stylesheet" href="'.$file.'">';
echo '<body><button type="button" id="nav-hamburger" class="navbar-hamburger">منو</button>
<div id="mobile-nav-overlay"></div>
<div id="mobile-drawer" class="mobile-drawer"><button id="nav-hamburger-close">بستن</button><button id="mobile-search-link">جستجو</button></div>
<div id="search-modal" class="modal-overlay"><div class="modal-box">
<button id="search-modal-close">بستن</button>
<form id="search-modal-form"><input id="search-modal-input"><button type="submit">جستجو</button></form>
</div></div>
';
require $argv[2];
