<?php
declare(strict_types=1);
// Fixed, CLI-only release step. Never load config.php (it runs unrelated CLI migrations).
if (PHP_SAPI !== 'cli' || count($argv) !== 2) exit(1);
ini_set('display_errors','0');
$phase = 'preconditions';
try {
    $root = '/var/www/swapin';
    if (getcwd() !== $root || !in_array($argv[1],['--prepare','--activate'],true)) exit(2);
    require_once __DIR__.'/../includes/load_env.php';
    load_env($root.'/.env');
    if (getenv('SWAPIN_ENV') !== 'production' || getenv('SWAPIN_DB_NAME') !== 'swapin'
        || !getenv('SWAPIN_DB_USER') || strtolower(getenv('SWAPIN_DB_USER')) === 'root'
        || !getenv('SWAPIN_DB_HOST') || !getenv('SWAPIN_DB_PASS')) exit(3);
    $phase = 'application database connection';
    $db = new PDO('mysql:host='.getenv('SWAPIN_DB_HOST').';dbname=swapin;charset=utf8mb4',
        getenv('SWAPIN_DB_USER'),getenv('SWAPIN_DB_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'swapin') exit(4);
    $db->exec('SET SESSION lock_wait_timeout=5');
    $db->query('SELECT id,is_active,role FROM users LIMIT 0');
    $tables = [
        'remembered_devices'=>'family,user_id,verifier,issued_at,idle_end,absolute_end,revoked_at',
        'remembered_spent'=>'verifier,family',
    ];
    $inspect = static function (bool $initial) use ($db,$tables): void {
        foreach ($tables as $table=>$columns) {
            $engine = $db->query("SELECT ENGINE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'")->fetchColumn();
            if (!$engine && $initial) {echo "$table absent before migration\n";continue;}
            if ($engine !== 'InnoDB') throw new RuntimeException();
            $fields = $db->query("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION)
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'")->fetchColumn();
            if ($fields !== $columns || $db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
                throw new RuntimeException();
            }
            $keys = $db->query("SELECT INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
                FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'
                AND NON_UNIQUE=0 GROUP BY INDEX_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!in_array('verifier',$keys,true) || ($keys['PRIMARY'] ?? '') !==
                ($table==='remembered_devices' ? 'family' : 'verifier')) throw new RuntimeException();
            echo "$table empty and verified\n";
        }
    };
    if ($argv[1] === '--prepare') {
        $phase='verify empty baseline';
        $inspect(true);
        $phase='create device tables';
        $sql = file_get_contents(__DIR__.'/../database/migrations/20261228_remember_device.sql');
        foreach (explode(';',$sql) as $statement) {
            if (trim($statement)==='') continue;
            if (!preg_match('/^CREATE TABLE IF NOT EXISTS remembered_(devices|spent) \(/',trim($statement))) exit(5);
            $db->exec($statement);
        }
    }
    $phase='verify schema and permissions';
    $inspect(false);
    $db->beginTransaction();
    $db->exec('UPDATE remembered_devices SET revoked_at=NULL WHERE 1=0');
    $db->exec('DELETE FROM remembered_devices WHERE 1=0');
    foreach ($tables as $table=>$columns) {
        $db->exec("INSERT INTO $table ($columns) SELECT $columns FROM $table WHERE 1=0");
    }
    $db->rollBack();
    echo "DEVICE_SCHEMA_PASS\n";
    if ($argv[1] === '--activate') {
        $phase='activate';
        if (realpath(__DIR__.'/..') !== $root) exit(6);
        $dir = $root.'/storage/auth';
        if (realpath($dir) !== $dir || is_file($dir.'/remember.disabled')) exit(7);
        umask(0077);
        $tmp = tempnam($dir,'pending-');
        try {
            if (dirname($tmp) !== $dir || file_put_contents($tmp,random_bytes(32)) !== 32
                || !link($tmp,$dir.'/remember.key')) throw new RuntimeException();
        } finally {
            unlink($tmp);
        }
        echo "DEVICE_ACTIVATED\n";
    }
} catch (Throwable $e) {
    $state = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
    fwrite(STDERR,"Device migration stopped at $phase (database status $state)\n");
    exit(8);
}
