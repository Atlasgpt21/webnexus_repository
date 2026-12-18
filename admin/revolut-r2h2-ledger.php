<?php
declare(strict_types=1);
/** R2H.2 sandbox-only ledger; NEVER sets paid, creates provisioning jobs, or calls Pointer. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
require_once __DIR__.'/../includes/revolut-readonly-reconciliation.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function r2h2e($v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
if (empty($_SESSION['r2h2_csrf'])) $_SESSION['r2h2_csrf']=bin2hex(random_bytes(24));
$msg=''; $kind='hold';
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
 if (!hash_equals((string)$_SESSION['r2h2_csrf'],(string)($_POST['csrf']??''))) {http_response_code(403);exit('Invalid CSRF');}
 $_SESSION['r2h2_csrf']=bin2hex(random_bytes(24));
 $id=filter_var($_POST['attempt_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 $confirmed=($_POST['confirm']??'')==='sandbox_only';
 if (!$id || !$confirmed) $msg='HOLD: explicit Sandbox confirmation required.';
 else {
  try {
   $q=$pdo->prepare('SELECT id,webnexus_order_id,attempt_reference,amount_minor,currency,provider_order_id FROM wn_revolut_sandbox_payment_attempts WHERE id=? LIMIT 1');
   $q->execute([$id]);$a=$q->fetch(PDO::FETCH_ASSOC);
   if (!$a || !preg_match('/^[0-9a-f-]{36}$/iD',(string)$a['provider_order_id'])) throw new RuntimeException('Missing or invalid provider order.');
   $remote=WnRevolutSandboxClient::retrieveSandboxOrder((string)$a['provider_order_id']);
   if (($remote['ok']??false)!==true || ($remote['state']??'')!=='completed') throw new RuntimeException('Provider order not verified completed.');
   if ((string)($remote['amount']??'')!==(string)$a['amount_minor'] || (string)($remote['currency']??'')!==(string)$a['currency']) throw new RuntimeException('Provider amount/currency mismatch.');
   if (!is_string($remote['reference']??null) || !hash_equals((string)$a['attempt_reference'],$remote['reference'])) throw new RuntimeException('Provider reference mismatch.');
   $corr=WnRevolutReadonlyReconciliation::inspect($pdo,'sandbox',(string)$a['provider_order_id']);
   if (($corr['decision']??'')!=='MATCH' || (int)($corr['order_id']??0)!==(int)$a['webnexus_order_id']) throw new RuntimeException('Local order correlation failed.');
   $pdo->beginTransaction();
   $lock=$pdo->prepare('SELECT id,webnexus_order_id,provider_order_id,amount_minor,currency,attempt_reference FROM wn_revolut_sandbox_payment_attempts WHERE id=? FOR UPDATE');
   $lock->execute([$id]);$locked=$lock->fetch(PDO::FETCH_ASSOC);
   if (!$locked || (string)$locked['provider_order_id']!==(string)$a['provider_order_id'] || (string)$locked['amount_minor']!==(string)$a['amount_minor'] || (string)$locked['currency']!==(string)$a['currency'] || (string)$locked['attempt_reference']!==(string)$a['attempt_reference'] || (int)$locked['webnexus_order_id']!==(int)$a['webnexus_order_id']) throw new RuntimeException('Attempt changed during verification.');
   $existing=$pdo->prepare('SELECT id,attempt_id,webnexus_order_id,amount_minor,currency,provider_reference FROM wn_revolut_sandbox_settlement_ledger WHERE provider_order_id=? OR attempt_id=? FOR UPDATE');
   $existing->execute([$a['provider_order_id'],$id]);$rows=$existing->fetchAll(PDO::FETCH_ASSOC);
   if ($rows) {
    if (count($rows)!==1 || (int)$rows[0]['attempt_id']!==(int)$id || (int)$rows[0]['webnexus_order_id']!==(int)$a['webnexus_order_id'] || (string)$rows[0]['amount_minor']!==(string)$a['amount_minor'] || (string)$rows[0]['currency']!==(string)$a['currency'] || !hash_equals((string)$rows[0]['provider_reference'],(string)$a['attempt_reference'])) throw new RuntimeException('Existing ledger conflict: manual review required.');
    $pdo->commit();$msg='ALREADY RECORDED — idempotency PASS. No second ledger entry.';$kind='pass';
   } else {
    $ev=$pdo->prepare("SELECT id FROM wn_revolut_webhook_events WHERE environment='sandbox' AND provider_order_id=? AND event_type='ORDER_COMPLETED' ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $ev->execute([$a['provider_order_id']]);$eventId=$ev->fetchColumn();
    if (!$eventId) throw new RuntimeException('Matching signed webhook audit missing.');
    $ins=$pdo->prepare('INSERT INTO wn_revolut_sandbox_settlement_ledger (attempt_id,webnexus_order_id,provider_order_id,amount_minor,currency,provider_reference,webhook_event_id) VALUES (?,?,?,?,?,?,?)');
    $ins->execute([(int)$id,(int)$a['webnexus_order_id'],(string)$a['provider_order_id'],(int)$a['amount_minor'],(string)$a['currency'],(string)$a['attempt_reference'],(int)$eventId]);
    $pdo->commit();$msg='SANDBOX LEDGER RECORDED — no payment/order/provisioning state changed.';$kind='pass';
   }
  } catch(Throwable $e) {if ($pdo->inTransaction())$pdo->rollBack();$msg='HOLD: verification or ledger transaction failed. Check server logs and schema; do not retry blindly.';error_log('R2H2 sandbox ledger failure: '.$e->getMessage());}
 }
}
try {$attempts=$pdo->query('SELECT id,webnexus_order_id FROM wn_revolut_sandbox_payment_attempts WHERE provider_order_id IS NOT NULL ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);$ledger=$pdo->query('SELECT id,attempt_id,webnexus_order_id,amount_minor,currency,verified_at FROM wn_revolut_sandbox_settlement_ledger ORDER BY id DESC LIMIT 15')->fetchAll(PDO::FETCH_ASSOC);$ready=true;}catch(Throwable $e){$attempts=[];$ledger=[];$ready=false;}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus R2H.2</title><style>body{font:15px system-ui;background:#091522;color:#edf6ff;padding:28px 15px}main{max-width:940px;margin:auto}.panel{background:#12283a;border:1px solid #33556d;border-radius:14px;padding:22px;margin:16px 0}a{color:#88d9ff}button,select{padding:11px;border-radius:8px;background:#176b91;color:white;border:1px solid #568eab}button:disabled{opacity:.45}table{width:100%;border-collapse:collapse}td,th{text-align:left;padding:10px;border-bottom:1px solid #33556d}.pass{color:#92edb9}.hold{color:#ffcf8a}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-r2h-settlement-gate.php">← R2H.1 Evidence Gate</a><h1>R2H.2 — Sandbox Settlement Ledger</h1><p>Provider verification + atomic, idempotent Sandbox ledger. No actual settlement, order paid status, payment update, Pointer or production actions.</p><section class="panel"><h2>Deployment</h2><p>Ledger schema: <strong class="<?=$ready?'pass':'hold'?>"><?=$ready?'READY':'MISSING — install SQL migration first'?></strong></p><?php if($msg):?><p class="<?=r2h2e($kind)?>"><?=r2h2e($msg)?></p><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=r2h2e($_SESSION['r2h2_csrf'])?>"><select name="attempt_id"><?php foreach($attempts as $a):?><option value="<?=(int)$a['id']?>">Attempt #<?=(int)$a['id']?> · Order #<?=(int)$a['webnexus_order_id']?></option><?php endforeach;?></select><p><label><input type="checkbox" name="confirm" value="sandbox_only" required> Εγκρίνω μόνο την καταχώριση στο Sandbox ledger, όχι εξόφληση ή provisioning.</label></p><button type="submit" <?=!$ready||!$attempts?'disabled':''?>>Verify and record Sandbox evidence</button></form></section><section class="panel"><h2>Last 15 ledger entries</h2><table><thead><tr><th>Ledger</th><th>Attempt</th><th>Order</th><th>Amount</th><th>Verified (server)</th></tr></thead><tbody><?php foreach($ledger as $r):?><tr><td>#<?=(int)$r['id']?></td><td>#<?=(int)$r['attempt_id']?></td><td>#<?=(int)$r['webnexus_order_id']?></td><td><?=r2h2e(number_format((int)$r['amount_minor']/100,2,'.','').' '.$r['currency'])?></td><td><?=r2h2e($r['verified_at'])?></td></tr><?php endforeach;?></tbody></table></section><p>PAYMENT STATUS: UNCHANGED · POINTER: LOCKED · PRODUCTION: LOCKED</p></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
