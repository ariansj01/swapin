<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../includes/listing_offer_input.php';
function expectAmount($value, $expected): void {
    if ($value !== $expected) throw new RuntimeException('Unexpected offer normalization');
}
expectAmount(listing_credit_digits('decimal(10,2)'), 8);
expectAmount(listing_credit_digits('decimal(15,0)'), 15);
expectAmount(listing_credit_digits('decimal(15,0) unsigned'), 0);
$item = ['offer_type'=>'item','offer_listing_id'=>'7'];
foreach (['',null,[],0,'0','۰۰۰','000','+1','-1','1,2','1٬23','1.00','1e2','1 234','123a','۱٬۲۳۴,۵۶۷','100000000'] as $bad) {
    expectAmount(listing_offer_fields($item+['credit_direction'=>'pay','credit_amount'=>$bad],8), null);
}
expectAmount(listing_offer_fields($item+['credit_amount'=>'12'],8), null);
expectAmount(listing_offer_fields($item+['credit_direction'=>'other'],8), null);
expectAmount(listing_offer_fields($item,8), ['item',7,0]);
expectAmount(listing_offer_fields(['offer_type'=>'message','credit_amount'=>'42','offer_listing_id'=>'7'],8), ['message',null,0]);
expectAmount(listing_offer_fields(['offer_type'=>'buy'],8), null);
expectAmount(listing_offer_fields(['offer_type'=>'item','offer_listing_id'=>'7ab'],8),null);
foreach (['123456', '۱۲۳٬۴۵۶ تومان', '١٢٣,٤٥٦','۰۰۱۲۳۴۵۶'] as $v) {
    expectAmount(listing_offer_fields($item+['credit_direction'=>'receive','credit_amount'=>$v],8), ['item',7,-123456]);
}
echo "PASS isolated PHP validation\n";
if (!getenv('LISTING_FIXTURE_PORT')) exit;
$pdo = new PDO('mysql:host=127.0.0.1;port='.getenv('LISTING_FIXTURE_PORT').';dbname=listing_fixture','fixture',getenv('MARIADB_PASSWORD'));
expectAmount($pdo->query('SELECT @@hostname')->fetchColumn(), getenv('LISTING_FIXTURE_HOST'));
foreach (['decimal(10,2)','decimal(15,0)'] as $schema) {
    $pdo->exec("CREATE TEMPORARY TABLE trade_offers (offer_credit $schema NOT NULL)");
    $digits = listing_credit_digits($pdo->query("SHOW COLUMNS FROM trade_offers WHERE Field = 'offer_credit'")->fetch()['Type']);
    $pdo->beginTransaction();
    $max = str_repeat('9',$digits);
    foreach (['pay'=>1,'receive'=>-1] as $direction=>$sign) {
        $base=$item+['credit_direction'=>$direction];
        expectAmount(listing_offer_fields($base+['credit_amount'=>'1'.$max],$digits), null);
        $data=listing_offer_fields($base+['credit_amount'=>$max],$digits);
        $pdo->prepare('INSERT INTO trade_offers VALUES (?)')->execute([$data[2]]);
        expectAmount((int)$pdo->query('SELECT offer_credit FROM trade_offers')->fetchColumn(),$sign*(int)$max);
        $pdo->exec('DELETE FROM trade_offers');
    }
    $pdo->rollBack();
    $pdo->exec('DROP TEMPORARY TABLE trade_offers');
}
echo "PASS signed boundaries and rollback in disposable MariaDB\n";
