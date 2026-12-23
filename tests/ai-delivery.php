<?php
if (PHP_SAPI !== 'cli') exit;
define('GEMINI_API_KEY', 'private-fixture');
define('STORAGE_DIR', sys_get_temp_dir());
require __DIR__.'/../includes/ai.php';
require __DIR__.'/../includes/ai_delivery.php';
$req = ['ok'=>true,'messages'=>[['role'=>'user','content'=>'fixture']], 'temperature'=>0.1,'max_tokens'=>70];
foreach ([200,401,403,429,500,0,502,204,302] as $status) {
    $calls = 0;
    $send = function($url,$headers,$body,$provider,$timeout) use ($status,&$calls) {
        $calls++;
        if ($timeout>12 || !$headers || empty($body['contents'])) exit(1);
        return ['code'=>$status,'body'=>['candidates'=>[['content'=>['parts'=>[['text'=>'{"text":"ok"}']]]]]]];
    };
    $r=ai_delivery($req,false,$send);
    if ($r['ok']!==($status===200) || $calls!==($status===0||$status>=500?2:1)
        || isset($r['messages']) || str_contains(json_encode($r),GEMINI_API_KEY)) exit(2);
    if ($status===429 && http_response_code()!==429) exit(3);
}
$r=ai_delivery($req+['fallback'=>['min'=>1]],true,fn()=>['code'=>200,'body'=>null]);
if (!$r['ok'] || $r['completion'] || $r['ai_error']!=='invalid_response') exit(4);
echo "PASS Gemini transport, quota, fallback, malformed data and privacy\n";
