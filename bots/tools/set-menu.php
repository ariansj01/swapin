<?php
/**
 * bots/tools/set-menu.php — ثبت فهرست دستورات ربات (CLI).
 *
 *   php bots/tools/set-menu.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/bootstrap.php';

$commands = [
    ['command' => 'start',  'description' => 'شروع و منوی اصلی'],
    ['command' => 'menu',   'description' => 'منوی اصلی'],
    ['command' => 'admin',  'description' => 'پنل مدیریت (فقط مدیران)'],
    ['command' => 'help',   'description' => 'راهنما'],
    ['command' => 'cancel', 'description' => 'لغو عملیات جاری'],
    ['command' => 'id',     'description' => 'نمایش شناسه شما'],
];

$payload = json_encode($commands, JSON_UNESCAPED_UNICODE);

foreach (bot_platforms() as $p) {
    $mq = bot_messenger($p);
    $res = $mq->call('setMyCommands', ['commands' => $payload]);
    if (!empty($res['ok'])) {
        fwrite(STDOUT, "[{$p}] دستورات ثبت شد.\n");
    } else {
        fwrite(STDERR, "[{$p}] ثبت دستورات ناموفق: " . ($res['error'] ?: ('HTTP ' . $res['status'])) . "\n");
    }
}
