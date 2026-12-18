<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) {http_response_code(403);exit('Forbidden');}
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
function h72(string $s): string {return htmlspecialchars($s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');}
function private72(): ?string {
 $root=realpath(dirname(__DIR__));
 if (!$root || basename(dirname($root))!=='public_html') return null;
 $dir=realpath(dirname(dirname($root)).'/webnexus_private/revolut');
 return $dir && is_dir($dir) ? $dir : null;
}
function key72(?string $dir): ?string {
 $env=getenv('WN_REVOLUT_SANDBOX_SECRET_KEY');
 if (is_string($env) && strlen(trim($env))>=16) return trim($env);
 if (!$dir) return null;
 $path=realpath($dir.'/sandbox-secret.php');
 if (!$path || dirname($path)!==$dir || !is_file($path)) return null;
 $settings=require $path;
 $key=is_array($settings)?($settings['sandbox_secret_key']??null):null;
 return is_string($key)&&strlen(trim($key))>=16 ? trim($key) : null;
}
$dir=private72();$key=key72($dir);
$secretFile=$dir ? $dir.'/sandbox-webhook-secret.php' : null;
$secretState=$secretFile && is_file($secretFile) && !is_link($secretFile) ? 'PRESENT (not validated)' : 'MISSING / NOT VERIFIED';
$expected='https://portal.webnexus.gr/api/v1/revolut/sandbox-webhook.php';
$result='Not checked';$status='—';$matches=[];$total=null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
 if (!verify_csrf()) {http_response_code(403);exit('Invalid CSRF');}
 if (!$key) {$result='Sandbox credential unavailable';}
 elseif (!function_exists('curl_init')) {$result='PHP cURL unavailable';}
 else {
  $ch=curl_init('https://sandbox-merchant.revolut.com/api/webhooks');
  curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: 2026-08-17','Accept: application/json'],CURLOPT_USERAGENT=>'WebNexus-Stage7.2-ReadOnly/1.0']);
  $raw=curl_exec($ch);$status=(string)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
  $data=is_string($raw)?json_decode($raw,true):null;
  $list=is_array($data)?(array_is_list($data)?$data:($data['webhooks']??$data['data']??null)):null;
  if ($status!=='200' || !is_array($list) || !array_is_list($list)) $result='Could not verify provider webhook list. No changes made.';
  else {
   $total=count($list);
   foreach($list as $hook) {
    if (!is_array($hook) || ($hook['url']??null)!==$expected)continue;
    $events=$hook['events']??[];
    $events=is_array($events)?array_values(array_filter($events,'is_string')):[];
    $matches[]=['events'=>implode(', ',array_map(fn($s)=>substr($s,0,80),array_slice($events,0,20))), 'has_completed'=>in_array('ORDER_COMPLETED',$events,true)];
   }
   $result=count($matches)===0?'No matching webhook URL found':(count($matches)===1?'One matching webhook URL found':'Multiple matching webhook URLs found');
  }
 }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Stage 7.2</title><style>body{font:16px system-ui;background:#091729;color:#f0f6ff;padding:24px}main{max-width:760px;margin:auto;background:#132a42;border-radius:16px;padding:28px}p{line-height:1.65}button{background:#2d9ed7;color:#071522;border:0;border-radius:8px;padding:13px 20px;font-weight:700;cursor:pointer}a{color:#8cddff}code{overflow-wrap:anywhere}.panel{padding:14px;background:#203f5a;border-radius:9px}small{color:#b8c9d9}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-payments.php">← Revolut payments</a><h1>Stage 7.2 · Webhook diagnostics</h1><p>Read-only Revolut Sandbox API check. No webhook registration, deletion, payment or provisioning.</p><p>Private directory: <b><?= $dir?'READY':'UNAVAILABLE' ?></b><br>Sandbox credential: <b><?= $key?'CONFIGURED':'UNAVAILABLE' ?></b><br>Local signing-secret file: <b><?=h72($secretState)?></b></p><p>Expected URL: <code><?=h72($expected)?></code></p><form method="post"><input type="hidden" name="csrf" value="<?=h72(csrf())?>"><button type="submit">Check Revolut Sandbox Webhooks (read-only)</button></form><div class="panel" role="status"><p><b>Result:</b> <?=h72($result)?><br><b>HTTP:</b> <?=h72($status)?></p><?php if($total!==null):?><p>Provider webhook entries: <b><?= $total ?></b><br>Matching URL entries: <b><?= count($matches) ?></b></p><?php foreach($matches as $i=>$m):?><p>Match <?= $i+1 ?> — events: <b><?=h72($m['events']?:'(none reported)')?></b><br>ORDER_COMPLETED: <b><?= $m['has_completed']?'YES':'NO' ?></b></p><?php endforeach; endif;?></div><p><small>Important: local signing-secret presence does NOT prove it belongs to the remote webhook. The API list cannot reveal the original signing secret. Do not delete or replace it based on this check. Remove this temporary diagnostics page after troubleshooting.</small></p></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
