<?php
declare(strict_types=1);
/** R2G.2: explicitly approved, one-time Sandbox-only webhook registration. No settlement. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-webhook-secret.php';
require_once __DIR__.'/../includes/revolut-webhook-verifier.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if (empty($_SESSION['wn_r2g2_csrf'])) $_SESSION['wn_r2g2_csrf']=bin2hex(random_bytes(32));
$token=$_SESSION['wn_r2g2_csrf'];
$result=null;
$enabled=getenv('WN_REVOLUT_SANDBOX_WEBHOOK_RECEIVER_ENABLED')==='1';
$secretPresent=WnSandboxWebhookSecret::read()!==null;
$root=realpath(dirname(__DIR__));
$public=$root?dirname($root):'';
$private=($root && basename($public)==='public_html')?dirname($public).'/webnexus_private/revolut':null;
$privateReady=$private!==null && is_dir($private) && is_writable($private) && realpath($private)=== $private;
$secretPath=$privateReady?$private.'/sandbox-webhook-secret.php':null;
$endpoint='https://portal.webnexus.gr/api/v1/revolut/sandbox-webhook.php';
function wn_r2g2_key(): ?string {
    $env=getenv('WN_REVOLUT_SANDBOX_SECRET_KEY');
    if (is_string($env) && strlen(trim($env))>=16) return trim($env);
    $root=realpath(dirname(__DIR__));
    if (!$root || basename(dirname($root))!=='public_html') return null;
    $dir=realpath(dirname(dirname($root)).'/webnexus_private/revolut');
    if (!$dir) return null;
    $file=realpath($dir.'/sandbox-secret.php');
    if (!$file || dirname($file)!==$dir) return null;
    $cfg=require $file;
    $key=is_array($cfg)?($cfg['sandbox_secret_key']??null):null;
    return is_string($key)&&strlen(trim($key))>=16?trim($key):null;
}
function wn_r2g2_request(string $method,string $url,string $key,?array $payload=null): array {
    if (!function_exists('curl_init')) return [null,null];
    $ch=curl_init($url);
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>18,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Revolut-Api-Version: 2026-08-17','Accept: application/json','Content-Type: application/json'],CURLOPT_USERAGENT=>'WebNexus-R2G2-Sandbox-Webhook/1.0'];
    if ($method==='POST') {$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_THROW_ON_ERROR);}
    else $opts[CURLOPT_HTTPGET]=true;
    curl_setopt_array($ch,$opts);
    $raw=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    return [$raw===false?null:$raw,$http?:null];
}
function wn_r2g2_list($decoded): ?array {
    if (is_array($decoded)&&array_is_list($decoded)) return $decoded;
    if (is_array($decoded)&&isset($decoded['webhooks'])&&is_array($decoded['webhooks'])&&array_is_list($decoded['webhooks'])) return $decoded['webhooks'];
    return null;
}
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if (!hash_equals($token,(string)($_POST['csrf']??''))) {http_response_code(403);exit('Invalid CSRF');}
    // One-use CSRF prevents browser replays. Also refuse if any webhook already exists.
    unset($_SESSION['wn_r2g2_csrf']);
    $key=wn_r2g2_key();
    if ((string)($_POST['approval']??'')!=='SANDBOX_ONLY') $result='HOLD: Explicit Sandbox approval required.';
    elseif ($enabled) $result='HOLD: Receiver must remain disabled during registration.';
    elseif ($secretPresent || !$privateReady || $secretPath===null || file_exists($secretPath)) $result='HOLD: Private secret destination unavailable or already configured.';
    elseif ($key===null) $result='HOLD: Active Sandbox credential unavailable.';
    else {
        // A cross-request filesystem lock prevents concurrent registration.
        $lock=fopen($private.'/.r2g2-webhook-create.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) $result='HOLD: Registration already running.';
        else {
            try {
                if (file_exists($secretPath)) throw new RuntimeException('Signing secret already exists.');
                [$raw,$http]=wn_r2g2_request('GET','https://sandbox-merchant.revolut.com/api/webhooks',$key);
                if ($http!==200 || $raw===null) throw new RuntimeException('Webhook inventory could not be verified. HTTP '.($http??'transport_error'));
                $items=wn_r2g2_list(json_decode($raw,true));
                if ($items===null) throw new RuntimeException('Unrecognized webhook inventory.');
                if (count($items)!==0) throw new RuntimeException('Existing Sandbox webhooks found; refusing duplicate creation.');
                [$created,$status]=wn_r2g2_request('POST','https://sandbox-merchant.revolut.com/api/webhooks',$key,[
                    'url'=>$endpoint,
                    'events'=>['ORDER_COMPLETED'],
                ]);
                if ($created===null) throw new RuntimeException('POST transport uncertain. Check Revolut webhook inventory before retrying.');
                if ($status!==200) throw new RuntimeException('Provider rejected Sandbox registration. HTTP '.$status.'. No secret stored.');
                $data=json_decode($created,true);
                $signing=is_array($data)?($data['signing_secret']??null):null;
                if (!is_string($signing)||strlen($signing)<16 || strlen($signing)>2048) throw new RuntimeException('Remote webhook may exist but signing secret was not returned. Do not retry; inspect provider dashboard.');
                $php="<?php\nreturn ".var_export(['sandbox_webhook_signing_secret'=>$signing],true).";\n";
                $fh=@fopen($secretPath,'x');
                if (!$fh) throw new RuntimeException('Remote webhook created but private secret file could not be opened. Do not retry.');
                @chmod($secretPath,0600);
                $written=fwrite($fh,$php);fflush($fh);fclose($fh);
                if ($written!==strlen($php)) { @unlink($secretPath); throw new RuntimeException('Remote webhook created but secret storage failed. Do not retry.'); }
                $result='CREATED: Sandbox webhook registered; signing secret stored privately. Receiver remains DISABLED. No payment or domain actions.';
            } catch(Throwable $e) { $result='HOLD: '.$e->getMessage(); }
            finally {flock($lock,LOCK_UN);fclose($lock);}
        }
    }
}
function wn_r2g2_escape(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus R2G.2</title><style>body{background:#0a1728;color:#eaf4ff;font:16px system-ui;margin:0;padding:32px 16px}.wrap{max-width:800px;margin:auto}.card{background:#142b41;border:1px solid #38536b;padding:24px;border-radius:16px;margin-top:20px}p{line-height:1.6;color:#bed1e1}a{color:#8dd5ff}button{padding:14px 22px;background:#1594c2;border:0;border-radius:10px;color:white;font-weight:700;cursor:pointer}button:disabled{opacity:.45}.warn{color:#ffd48a}li{padding:6px 0}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main class="wrap"><a href="revolut-payments.php">← Revolut payments</a><h1>R2G.2 — Sandbox Webhook Registration</h1><div class="card"><h2>Έλεγχος πριν τη δημιουργία</h2><ul><li>Active Sandbox key: <?= wn_r2g2_key()?'CONFIGURED':'MISSING' ?></li><li>Private writable directory: <?= $privateReady?'READY':'NOT READY' ?></li><li>Signing secret: <?= WnSandboxWebhookSecret::read()?'CONFIGURED':'NOT CONFIGURED' ?></li><li>Receiver: <?= $enabled?'ENABLED (HOLD)':'DISABLED (SAFE)' ?></li><li>Payment settlement / Pointer: LOCKED</li></ul><p>Target: <code><?=wn_r2g2_escape($endpoint)?></code></p><?php if($result!==null):?><p class="warn"><strong><?=wn_r2g2_escape($result)?></strong></p><?php endif;?><p>Creates at most one webhook in the Revolut Sandbox account, only after your click. Its signing secret is written outside public_html and never displayed. If the request times out or storage fails, do NOT click again before inspecting the provider inventory.</p><form method="post"><input type="hidden" name="csrf" value="<?=wn_r2g2_escape($_SESSION['wn_r2g2_csrf']??'')?>"><label><input type="checkbox" name="approval" value="SANDBOX_ONLY" required> Εγκρίνω δημιουργία ΜΟΝΟ στο Sandbox.</label><p><button type="submit" <?=(!$privateReady||$enabled||$secretPresent||wn_r2g2_key()===null)?'disabled':''?>>Create Sandbox webhook (one-time)</button></p></form></div></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
