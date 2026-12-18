<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) {http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
if (empty($_SESSION['wn_stage71_csrf'])) $_SESSION['wn_stage71_csrf']=bin2hex(random_bytes(32));
function esc71(string $s): string {return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function call71(string $method,string $key,?array $payload=null): array {
 $ch=curl_init('https://sandbox-merchant.revolut.com/api/webhooks');
 $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: 2026-08-17','Accept: application/json','Content-Type: application/json'],CURLOPT_USERAGENT=>'WebNexus-Stage7.1/1.0'];
 if($method==='POST'){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_THROW_ON_ERROR);}
 else {$opts[CURLOPT_HTTPGET]=true;}
 curl_setopt_array($ch,$opts);$raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
 return [$status,is_string($raw)?json_decode($raw,true):null];
}
function private71(): ?string {
 $root=realpath(dirname(__DIR__));if(!$root || basename(dirname($root))!=='public_html')return null;
 $dir=realpath(dirname(dirname($root)).'/webnexus_private/revolut');
 return $dir && is_dir($dir) && is_writable($dir)?$dir:null;
}
function key71(?string $dir): ?string {
 $env=getenv('WN_REVOLUT_SANDBOX_SECRET_KEY');if(is_string($env)&&strlen(trim($env))>=16)return trim($env);
 if(!$dir)return null;
 $file=realpath($dir.'/sandbox-secret.php');if(!$file || dirname($file)!==$dir)return null;
 $cfg=require $file;$key=is_array($cfg)?($cfg['sandbox_secret_key']??null):null;
 return is_string($key)&&strlen(trim($key))>=16?trim($key):null;
}
$dir=private71();$key=key71($dir);$target=$dir?$dir.'/sandbox-webhook-secret.php':null;
$ready=$dir!==null && $key!==null && function_exists('curl_init') && $target!==null && !file_exists($target) && !is_link($target);
$message='';$state='';
if($_SERVER['REQUEST_METHOD']==='POST') {
 if(!verify_csrf() || !hash_equals((string)$_SESSION['wn_stage71_csrf'],(string)($_POST['stage71_csrf']??''))) {http_response_code(403);exit('Invalid CSRF token');}
 // One-time intent token prevents accidental resubmission from the same page.
 $nonce=(string)($_POST['nonce']??'');
 if(!$ready){$message='Not ready: check private directory, key and existing signing-secret file.';$state='error';}
 elseif(!isset($_SESSION['wn_stage71_nonce']) || !hash_equals((string)$_SESSION['wn_stage71_nonce'],$nonce)){$message='This action was already submitted or expired. Reload page.';$state='error';}
 else {
  unset($_SESSION['wn_stage71_nonce']);
  try {
   [$status,$data]=call71('GET',$key);
   $list=is_array($data)?(array_is_list($data)?$data:($data['webhooks']??$data['data']??null)):null;
   if($status!==200 || !is_array($list) || !array_is_list($list))throw new RuntimeException('Unable to verify existing webhooks. HTTP '.$status.'. No changes made.');
   $url='https://portal.webnexus.gr/api/v1/revolut/sandbox-webhook.php';
   foreach($list as $hook)if(is_array($hook)&&($hook['url']??null)===$url)throw new RuntimeException('Webhook already exists. No duplicate created; signing secret must be reconciled separately.');
   if(count($list)>=10)throw new RuntimeException('Revolut webhook limit reached.');
   // Confirm target can be written before contacting provider.
   $probe=tempnam($dir,'.wn71-check-');if(!$probe)throw new RuntimeException('Private directory not writable.');@unlink($probe);
   [$status,$created]=call71('POST',$key,['url'=>$url,'events'=>['ORDER_COMPLETED']]);
   $secret=is_array($created)?($created['signing_secret']??null):null;
   if(!in_array($status,[200,201],true) || !is_string($secret) || strlen($secret)<16)throw new RuntimeException('Registration response could not be confirmed (HTTP '.$status.'). Check provider before retrying.');
   $body="<?php\nreturn ".var_export(['sandbox_webhook_signing_secret'=>$secret],true).";\n";
   $tmp=tempnam($dir,'.wn71-');
   if(!$tmp || file_put_contents($tmp,$body,LOCK_EX)!==strlen($body)){if($tmp)@unlink($tmp);throw new RuntimeException('Webhook created but secret could not be stored. DO NOT RETRY; contact administrator.');}
   @chmod($tmp,0600);
   if(file_exists($target) || is_link($target) || !rename($tmp,$target)){@unlink($tmp);throw new RuntimeException('Webhook created but signing secret could not be finalized. DO NOT RETRY.');}
   $message='Sandbox webhook registered and signing secret stored outside public_html. Remove this temporary admin file now.';$state='success';$ready=false;
   audit($pdo,'revolut_sandbox_webhook_registered',isset($_SESSION['uid'])?(int)$_SESSION['uid']:null,['stage'=>'7.1']);
  } catch(Throwable $e){$message=$e->getMessage();$state='error';}
 }
}
$_SESSION['wn_stage71_nonce']=bin2hex(random_bytes(20));
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Revolut Sandbox Webhook</title><style>body{font:16px system-ui;background:#091729;color:#f0f6ff;padding:24px}main{max-width:740px;margin:auto;background:#132a42;border-radius:16px;padding:28px}p{line-height:1.6}button{background:#2d9ed7;border:0;border-radius:8px;padding:14px 20px;font-weight:700;cursor:pointer}button:disabled{opacity:.45;cursor:default}a{color:#8cddff}.alert{padding:15px;background:#203f5a;border-radius:8px;overflow-wrap:anywhere}code{overflow-wrap:anywhere}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-payments.php">← Revolut payments</a><h1>Stage 7.1 · Sandbox Webhook</h1><p>Temporary admin-only registration. Never enter keys in this page. No domain or hosting provisioning.</p><p>Private directory: <b><?= $dir?'READY':'UNAVAILABLE' ?></b><br>Sandbox credential: <b><?= $key?'CONFIGURED':'UNAVAILABLE' ?></b><br>Signing-secret target: <b><?= $target && (file_exists($target)||is_link($target))?'ALREADY EXISTS':'NOT PRESENT' ?></b></p><p>URL: <code>https://portal.webnexus.gr/api/v1/revolut/sandbox-webhook.php</code><br>Event: <code>ORDER_COMPLETED</code></p><?php if($message!==''):?><div class="alert" role="status"><?=esc71($message)?></div><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=esc71(csrf())?>"><input type="hidden" name="stage71_csrf" value="<?=esc71((string)$_SESSION['wn_stage71_csrf'])?>"><input type="hidden" name="nonce" value="<?=esc71((string)$_SESSION['wn_stage71_nonce'])?>"><button type="submit" <?= $ready?'':'disabled' ?>>Register Sandbox Webhook</button></form><p><small>After success, delete <code>admin/revolut-stage71-register.php</code> from hosting. If a webhook already exists, this page will not create another or overwrite its secret.</small></p></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
