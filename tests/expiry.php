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
function expiry_has_bootstrap_call(string $source): bool {
    $tokens = token_get_all($source);
    foreach ($tokens as $index => $token) {
        if (!is_array($token) || $token[0] !== T_STRING || strcasecmp($token[1], 'auto_expire_listings') !== 0) {
            continue;
        }
        $next = $index + 1;
        while (isset($tokens[$next]) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $next++;
        }
        if (($tokens[$next] ?? null) !== '(') {
            continue;
        }
        $previous = $index - 1;
        while ($previous >= 0 && is_array($tokens[$previous]) && in_array($tokens[$previous][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $previous--;
        }
        if ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_FUNCTION) {
            continue;
        }
        return true;
    }
    return false;
}
$config = file_get_contents(__DIR__.'/../includes/config.php');
if (expiry_has_bootstrap_call($config)) exit(2);
if (!expiry_has_bootstrap_call('<?php function auto_expire_listings(): int { return 0; } auto_expire_listings();')) exit(3);
echo "PASS expiry cutoff, publication precedence, non-active status and bootstrap isolation\n";
