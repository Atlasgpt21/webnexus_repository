<?php
declare(strict_types=1);
/** R2G.6: read-only recovery of Revolut-hosted Sandbox checkout URL. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
function r2g6h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
if (empty($_SESSION['r2g6_csrf'])) $_SESSION['r2g6_csrf']=bin2hex(random_bytes(24));
$attempts=[];$result=null;$error=null;
try {
 $attempts=$pdo->query("SELECT id,webnexus_order_id,amount_minor,currency,state,provider_order_id FROM wn_revolut_sandbox_payment_attempts WHERE provider_order_id IS NOT NULL ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) { $error='Database read unavailable.'; }
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
 if (!hash_equals((string)$_SESSION['r2g6_csrf'],(string)($_POST['csrf']??''))) { http_response_code(403); exit('Invalid CSRF'); }
 $_SESSION['r2g6_csrf']=bin2hex(random_bytes(24));
 $id=filter_var($_POST['attempt_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 $selected=null;
 foreach($attempts as $a) if ($id!==false && $id!==null && (int)$a['id']===$id) { $selected=$a; break; }
 if (!$selected) $error='Attempt not found. No provider request performed.';
 else {
  $provider=WnRevolutSandboxClient::retrieveSandboxCheckout((string)$selected['provider_order_id']);
  $match=($provider['ok']??false) && (int)$selected['amount_minor']===(int)($provider['amount']??-1) && (string)$selected['currency']===(string)($provider['currency']??'');
  $state=(string)($provider['state']??'');
  $result=['attempt'=>$selected,'http'=>$provider['http']??null,'state'=>$state,'match'=>$match,'checkout_url'=>null,'message'=>$provider['message']??''];
  if ($match && $state==='pending' && is_string($provider['checkout_url']??null)) $result['checkout_url']=$provider['checkout_url'];
  if (!$match) $error='HOLD: Provider ID, amount or currency not verified. No checkout link displayed.';
  elseif ($state!=='pending') $error='HOLD: Provider order is not pending. No checkout link displayed.';
  elseif ($result['checkout_url']===null) $error='No validated hosted checkout URL returned for this existing order. Do not create a duplicate automatically.';
 }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · R2G.6 Sandbox Checkout</title><style>body{margin:0;padding:30px 16px;background:#091522;color:#edf5ff;font:15px system-ui}main{max-width:900px;margin:auto}.panel{background:#14293b;border:1px solid #31546b;border-radius:15px;padding:24px;margin:18px 0}h1{margin-bottom:5px}a{color:#8ddcff}button,select{border:1px solid #4385a9;border-radius:8px;padding:12px;color:#fff;background:#205674}.pay{display:inline-block;padding:14px 18px;background:#166c93;border-radius:9px;color:#fff;text-decoration:none;font-weight:bold}.warn{color:#ffce8c}.ok{color:#90edb8}.muted{color:#b5cbd9}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-sandbox-e2e.php">← Sandbox End-to-End</a><h1>R2G.6 — Hosted Sandbox Checkout</h1><p class="muted">Ανάκτηση επίσημου συνδέσμου πληρωμής από υπάρχουσα Revolut Sandbox παραγγελία. Μόνο GET στη Revolut. Δεν δημιουργεί παραγγελία και δεν αλλάζει κατάσταση πληρωμής ή Pointer.</p><div class="panel"><h2>Existing Sandbox attempt</h2><form method="post"><input type="hidden" name="csrf" value="<?=r2g6h($_SESSION['r2g6_csrf'])?>"><select name="attempt_id" required><?php foreach($attempts as $a): ?><option value="<?=(int)$a['id']?>">Attempt #<?=(int)$a['id']?> · WebNexus #<?=(int)$a['webnexus_order_id']?> · <?=r2g6h(number_format((int)$a['amount_minor']/100,2))?> <?=r2g6h($a['currency'])?></option><?php endforeach; ?></select> <button type="submit" <?=!$attempts?'disabled':''?>>Retrieve hosted checkout (GET only)</button></form><?php if($result): ?><p>HTTP: <strong><?=r2g6h($result['http']??'—')?></strong> · Provider state: <strong><?=r2g6h($result['state']?:'—')?></strong> · Amount/currency: <strong class="<?=$result['match']?'ok':'warn'?>"><?=$result['match']?'MATCH':'HOLD'?></strong></p><?php if($result['checkout_url']): ?><p class="ok">Verified hosted checkout link available for this existing Sandbox order.</p><p><a class="pay" rel="noopener noreferrer" referrerpolicy="no-referrer" href="<?=r2g6h($result['checkout_url'])?>">Open Revolut Sandbox checkout ↗</a></p><p class="muted">Ολοκλήρωσε πληρωμή μόνο με επίσημη δοκιμαστική κάρτα της Revolut. Μετά έλεγξε το R2G.5 για provider state και webhook audit. Μη χρησιμοποιήσεις πραγματική κάρτα.</p><?php endif; ?><?php endif; ?><?php if($error): ?><p class="warn"><?=r2g6h($error)?></p><?php endif; ?></div><div class="panel"><h2>Safety gates</h2><p>Sandbox-only · Read-only provider lookup · No order creation · No settlement · No Pointer provisioning.</p><p class="warn">Το R2G.6 δεν επιβεβαιώνει εξόφληση. Μόνο η επαλήθευση της ολοκληρωμένης συναλλαγής και του webhook μπορεί να κλείσει το E2E test.</p></div></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
