<?php
// Execute the actual controller with an isolated bootstrap and a synthetic upload.
if (PHP_SAPI !== 'cli') exit(1);
$case = $argv[1];
$root = sys_get_temp_dir().'/listing-test-'.bin2hex(random_bytes(6));
mkdir($root.'/listings',0700,true);
mkdir($root.'/includes',0700);
define('UPLOAD_DIR',$root.'/uploads');
define('MAX_IMAGES',8);
define('APP_URL','https://fixture.invalid');
copy(__DIR__.'/../listings/create.php',$root.'/listings/create.php');
copy(__DIR__.'/../includes/behavior.php',$root.'/includes/behavior.php');
foreach (['layout','iso','ai_moderation'] as $name) touch("$root/includes/$name.php");
copy(__DIR__.'/../includes/geo.php',$root.'/includes/geo.php');
$config = file_get_contents(__DIR__.'/../includes/config.php');
$start = strpos($config,'function validate_uploaded_image(');
$end = strpos($config,'function upload_private_image(');
file_put_contents("$root/includes/config.php","<?php\n".substr($config,$start,$end-$start));
function auth_user(){return ['id'=>8];}
function is_store_seller(){return false;}
function is_admin_user(){return false;}
function kyc_check_listing_action(){return null;}
function can_create_listing(){return true;}
function swaapin_ensure_category_tree(){}
function swaapin_catalog_table_exists(){return true;}
function csrf_verify_or_fail(){if (($_POST['_csrf']??'')!=='fixture') exit(2);}
function clean($s){return trim($s);}
function mask_contact_numbers($s){return $s;}
function wizard_validate_root_category_id($id){return $id===1;}
function wizard_validate_subcategory_id($id,$root){return $id===2 && $root===1;}
function swaapin_category_slug_by_id(){return 'fixture';}
function category_detail_fields(){return [['key'=>'condition','required'=>true,'column'=>'condition','options'=>['good'=>'good']]];}
function category_detail_attrs_from_input(){return ['attrs'=>[],'condition'=>'good'];}
function iran_cities(){return ['test'];}
function db_has_column(){return true;}
function listing_attrs_from_input(){return [];}
function listing_attrs_db_payload(){return [];}
function swaapin_catalog_selection_from_input(){return ['attrs'=>[]];}
function swaapin_catalog_columns_payload(){return [];}
function ai_match_clear_cache(){}
function ai_mod_review_listing(){throw new Exception('synthetic outage');}
function swapin_debug_log(){}
class DB {
    static array $rows=[];
    static function fetchAll($query){return str_contains($query,'catalog_nodes')?[['category_id'=>1]]:[];}
    static function insert($table,$data){self::$rows[$table][]=$data;return 1;}
    static function query($sql){if(str_starts_with($sql,'DELETE FROM listings')) self::$rows=[];else exit(3);}
}
function render_head(){
    global $errors,$case;
    if (isset($errors[$case]) && !DB::$rows) {echo "PASS rejected $case\n"; exit(0);}
    throw new Exception('Unexpected result: '.implode(',',array_keys($errors)));
}
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['_csrf'=>'fixture','title'=>'test listing','description'=>'synthetic listing test only','category_id'=>1,
    'subcategory_id'=>2,'city'=>'test','latitude'=>35,'longitude'=>51,'neighborhood'=>'sample','deal_type'=>'both',
    'listing_mode'=>'both','want_category_id'=>1,'sell_price'=>25000,'catalog_brand'=>'fixture','catalog_model'=>'abc','cf_condition'=>'good'];
if ($case==='catalog') unset($_POST['catalog_model']);
if ($case==='details') unset($_POST['cf_condition']);
if ($case==='location') $_POST['latitude']=71;
if ($case==='want_category_id') $_POST['want_category_id']='0';
$tmp="$root/test.png";
file_put_contents($tmp,$case==='images'?'invalid':base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZsAAAAASUVORK5CYII='));
$_FILES['images']=['name'=>['test.png'],'tmp_name'=>[$tmp],'size'=>[filesize($tmp)],'error'=>[0]];
if ($case==='ok') register_shutdown_function(function(){
    $row=DB::$rows['listings'][0]??[];
    if (($row['review_status']??'')!=='pending' || $row['subcategory_id']!==2 || count(glob(UPLOAD_DIR.'/*.png'))!==1 ||
        count(DB::$rows['listing_images'])!==1 || http_response_code()!==302) exit(4);
    echo "PASS submit with image and moderation outage\n";
});
require "$root/listings/create.php";
