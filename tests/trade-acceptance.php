<?php
if (PHP_SAPI !== 'cli') exit;
// Ephemeral in-memory fixture, with no production bootstrap or mail transport.
require __DIR__.'/../includes/v2.php';
require __DIR__.'/../includes/store_swap_offers.php';
function db_has_column(...$args) {return true;}
function db_has_table(...$args) {return true;}
function is_admin_user($u) {return false;}
function kyc_trade_value_from_listings(...$args) {return 0;}
function kyc_check_trade(...$args) {return null;}
function swapin_debug_log($label,$ctx) {throw new Exception($ctx['msg']);}
function check($ok) {if (!$ok) throw new Exception('Failed at '.debug_backtrace()[0]['line']);}
class DB {
    static PDO $db;
    static function pdo(){return self::$db;}
    static function query($sql,$p=[]){
        $q=self::$db->prepare(str_replace([' FOR UPDATE','NOW()'],['','CURRENT_TIMESTAMP'],$sql));
        $q->execute($p); return $q;
    }
    static function fetch($s,$p=[]){return self::query($s,$p)->fetch(PDO::FETCH_ASSOC) ?: null;}
    static function fetchAll($s,$p=[]){return self::query($s,$p)->fetchAll(PDO::FETCH_ASSOC);}
    static function insert($t,$data){
        self::query("INSERT INTO $t (".implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')',array_values($data));
        return self::lastId();
    }
    static function lastId(){return (int)self::$db->lastInsertId();}
    static function update($t,$data,$where,$p){
        self::query("UPDATE $t SET ".implode('=?,',array_keys($data))."=? WHERE $where",array_merge(array_values($data),$p));
    }
}
DB::$db=new PDO('sqlite::memory:');
DB::$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,name,store_name,store_slug,avatar,seller_type);
CREATE TABLE categories(id,name);
CREATE TABLE listing_images(listing_id,is_primary,filename);
CREATE TABLE listings(id INTEGER PRIMARY KEY,user_id INTEGER,status,review_status,title,estimated_value,sell_price,category_id);
CREATE TABLE trade_offers(id INTEGER PRIMARY KEY,listing_id INTEGER,offer_listing_id INTEGER,from_user_id INTEGER,offer_type,flow_type,offer_credit,counter_offer_credit,status,message,updated_at);
CREATE TABLE store_offer_messages(id INTEGER PRIMARY KEY,offer_id,user_id,type,body,meta,created_at);
CREATE TABLE messages(thread_id,from_user_id,to_user_id,offer_id,body);
CREATE TABLE secure_room_messages(trade_id,user_id,type,body);
CREATE TABLE trades(id INTEGER PRIMARY KEY,offer_id,user_a_id,user_b_id,listing_a_id,listing_b_id,credit_diff,status,step,fee_paid);
INSERT INTO users VALUES(1,'store','','','','store'),(2,'buyer','','','','user');
INSERT INTO listings VALUES(10,1,'active','approved','A',0,0,1),(20,2,'active','approved','B',0,0,1);");
$owner=['id'=>1]; $buyer=['id'=>2]; $other=['id'=>3];
$id=store_swap_offer_create(2,10,20,0,'test')['offer_id'];
check(isset(store_swap_offer_send_message($id,$other,'no')['error']));
check(store_swap_offer_send_message($id,$owner,'question')['ok']);
check(store_swap_offer_reject($id,$buyer,'decline')['ok']);
check(isset(store_swap_offer_store_accept($id,$owner)['error']));
$id=store_swap_offer_create(2,10,20,0,'test')['offer_id'];
DB::query("UPDATE listings SET status='expired' WHERE id=10");
check(isset(store_swap_offer_store_accept($id,$owner)['error']));
DB::query("UPDATE listings SET status='active' WHERE id=10");
check(store_swap_offer_send_counter($id,$owner,0,'counter')['ok']);
check(isset(store_swap_offer_accept_counter($id,$other)['error']));
check(store_swap_offer_accept_counter($id,$buyer)['ok']);
check(isset(store_swap_offer_finalize($id,$buyer)['trade_id']));
check(count(store_swap_offer_messages($id))>=4);
DB::query("UPDATE listings SET status='active'");
$id=DB::insert('trade_offers',['listing_id'=>10,'offer_listing_id'=>20,'from_user_id'=>2,'flow_type'=>'user_to_user','offer_credit'=>0,'status'=>'pending']);
check(isset(accept_trade_offer($id,3,'no')['error']));
foreach (['expired','reserved','deleted','paused'] as $status) {
    foreach ([10,20] as $listing) {
        DB::query('UPDATE listings SET status=? WHERE id=?',[$status,$listing]);
        check(isset(accept_trade_offer($id,1,'no')['error']));
        DB::query("UPDATE listings SET status='active'");
    }
}
check(DB::fetch('SELECT status FROM trade_offers WHERE id=?',[$id])['status']==='pending');
DB::query("CREATE TRIGGER broken BEFORE INSERT ON trades BEGIN SELECT RAISE(ABORT,'fixture'); END");
try {accept_trade_offer($id,1,'rollback');exit(2);} catch(PDOException $e) {}
check(DB::fetch("SELECT COUNT(*) n FROM listings WHERE status='active'")['n']===2);
DB::query('DROP TRIGGER broken');
check(isset(accept_trade_offer($id,1,'yes')['trade_id']));
check(count(DB::fetchAll('SELECT * FROM trades'))===2);
check(count(DB::fetchAll('SELECT * FROM secure_room_messages'))===2);
echo "PASS offers, negotiation, rejection, ownership, expiry, reservations, rollback and message history\n";
