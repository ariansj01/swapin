<?php
if (PHP_SAPI !== 'cli') exit(1);
const APP_URL = 'https://test.invalid';
class DB {
    public static array $tables = [];
    static function fetchAll($sql) { return [['id' => 1]]; }
    static function insert($table, $row) {
        self::$tables[] = $table;
        return count(self::$tables);
    }
}
function clean($s) { return $s; }
function h($s) { return $s; }
if (!function_exists('mb_strlen')) { function mb_strlen($s) { return strlen($s); } }
if (!function_exists('mb_strimwidth')) { function mb_strimwidth($s,$start,$len) { return substr($s,$start,$len); } }
function mail_is_enabled() { return true; }
function send_mail_to_admins(...$args) { ++$GLOBALS['calls']; }
$calls = 0;
require __DIR__.'/../includes/support.php';
$result = submit_error_report(null, 'isolated error report', '', '');
if (empty($result['report_id']) || DB::$tables !== ['error_reports', 'notifications'] || $calls !== 0) exit(1);
notify_admins('ordinary ticket', 'test only');
if ($calls !== 1) exit(1);
echo "PASS in-app reports and normal notification routing (mock only)\n";
