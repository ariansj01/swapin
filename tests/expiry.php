<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../tools/expire-listings.php';
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE listings(status TEXT,created_at INTEGER,published_at INTEGER)');
$insert=$pdo->prepare('INSERT INTO listings VALUES (?,?,?)');
foreach ([['active',1,null],['active',2,null],['active',3,null],['active',1,5],['reserved',1,null],['expired',1,null]] as $row) {
    $insert->execute($row);
}
// Fixed cutoff substitutes only MariaDB's date arithmetic.
$where=str_replace('DATE_SUB(NOW(), INTERVAL 60 DAY)','2',expiry_due('NOW()'));
if ($pdo->query("SELECT rowid FROM listings WHERE $where")->fetchAll(PDO::FETCH_COLUMN)!==[1]) exit(1);
if (str_contains(file_get_contents(__DIR__.'/../includes/config.php'),'auto_expire_listings(')) exit(2);
echo "PASS expiry cutoff, publication precedence, non-active status and bootstrap isolation\n";
