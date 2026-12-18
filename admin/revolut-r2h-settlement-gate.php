<?php
declare(strict_types=1);
/** R2H.1: sandbox settlement evidence gate. READ ONLY: no DB or provider writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
require_once __DIR__.'/../includes/revolut-readonly-reconciliation.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function r2hesc($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
if (empty($_SESSION['r2h_csrf'])) $_SESSION['r2h_csrf']=bin2hex(random_bytes(24));
$report=null; $error=null;
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
 if (!hash_equals((string)$_SESSION['r2h_csrf'], (string)($_POST['csrf']??''))) { http_response_code(403); exit('Invalid CSRF'); }
 $_SESSION['r2h_csrf']=bin2hex(random_bytes(24));
 $attemptId=filter_var($_POST['attempt_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 if (!$attemptId) $error='Invalid attempt.';
 else try {
  $q=$pdo->prepare('SELECT id,webnexus_order_id,attempt_reference,amount_minor,currency,state,provider_order_id FROM wn_revolut_sandbox_payment_attempts WHERE id=? LIMIT 1');
  $q->execute([$attemptId]); $a=$q->fetch(PDO::FETCH_ASSOC);
  if (!$a || empty($a['provider_order_id'])) throw new RuntimeException('Attempt or provider order missing.');
  $remote=WnRevolutSandboxClient::retrieveSandboxOrder((string)$a['provider_order_id']);
  $local=WnRevolutReadonlyReconciliation::inspect($pdo,'sandbox',(string)$a['provider_order_id']);
  $q=$pdo->prepare("SELECT id,event_type,processing_status FROM wn_revolut_webhook_events WHERE environment='sandbox' AND provider_order_id=? ORDER BY id DESC LIMIT 50");
  $q->execute([$a['provider_order_id']]); $events=$q->fetchAll(PDO::FETCH_ASSOC);
  $completed=array_values(array_filter($events,static fn($e)=>$e['event_type']==='ORDER_COMPLETED'));
  $checks=[
   'Provider GET succeeded'=>($remote['ok']??false)===true,
   'Provider state completed'=>($remote['state']??null)==='completed',
   'Provider amount and currency match'=>($remote['ok']??false)===true && (int)$remote['amount']===(int)$a['amount_minor'] && (string)$remote['currency']===(string)$a['currency'],
   'Provider reference matches local attempt'=>is_string($remote['reference']??null) && $remote['reference']!=='' && hash_equals((string)$a['attempt_reference'],$remote['reference']),
   'Local order, intent and amount consistent'=>($local['decision']??null)==='MATCH' && (int)($local['order_id']??0)===(int)$a['webnexus_order_id'],
   'Signed webhook audit recorded for provider order'=>count($completed)>=1,
  ];
  $report=['attempt'=>(int)$a['id'],'order'=>(int)$a['webnexus_order_id'],'http'=>$remote['http']??null,'provider_state'=>$remote['state']??'unavailable','local_state'=>$a['state'],'checks'=>$checks,'events'=>array_slice($completed,0,5),'evidence_ready'=>!in_array(false,$checks,true)];
 } catch (Throwable $e) { $error='Unable to complete read-only verification. Check the installed schema and server logs.'; }
}
try { $attempts=$pdo->query('SELECT id,webnexus_order_id FROM wn_revolut_sandbox_payment_attempts WHERE provider_order_id IS NOT NULL ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $attempts=[]; $error='Cannot read sandbox attempts.'; }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · R2H Settlement Gate</title><style>body{background:#081523;color:#eaf3fc;font:15px system-ui;margin:0;padding:28px 16px}main{max-width:960px;margin:auto}a{color:#85d9ff}.panel{background:#11283b;border:1px solid #294c64;border-radius:15px;padding:24px;margin:18px 0}table{width:100%;border-collapse:collapse}th,td{padding:12px 8px;border-bottom:1px solid #315168;text-align:left}button,select{background:#176f94;border:1px solid #4b95b2;border-radius:8px;color:white;padding:10px}.pass{color:#8ce6b2}.hold{color:#ffd08a}.muted{color:#b3c9d9}h1{margin-bottom:6px}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-sandbox-e2e.php">← Sandbox End-to-End</a><h1>R2H.1 — Settlement Evidence Gate</h1><p class="muted">Sandbox only · Provider GET + database SELECT · No settlement, no Pointer, no production actions.</p><section class="panel"><h2>Επαλήθευση υπάρχουσας προσπάθειας</h2><form method="post"><input type="hidden" name="csrf" value="<?=r2hesc($_SESSION['r2h_csrf'])?>"><select name="attempt_id" required><?php foreach($attempts as $a): ?><option value="<?=(int)$a['id']?>">Attempt #<?=(int)$a['id']?> · Order #<?=(int)$a['webnexus_order_id']?></option><?php endforeach; ?></select> <button type="submit" <?=!$attempts?'disabled':''?>>Verify settlement evidence (GET only)</button></form><?php if($error): ?><p class="hold"><?=r2hesc($error)?></p><?php endif; ?></section><?php if($report): ?><section class="panel"><h2>Attempt #<?=$report['attempt']?> · WebNexus Order #<?=$report['order']?></h2><p>Provider HTTP: <b><?=r2hesc($report['http']??'—')?></b> · Provider: <b><?=r2hesc($report['provider_state'])?></b> · Local attempt: <b><?=r2hesc($report['local_state'])?></b></p><table><thead><tr><th>Security gate</th><th>Result</th></tr></thead><tbody><?php foreach($report['checks'] as $label=>$passed): ?><tr><td><?=r2hesc($label)?></td><td class="<?=$passed?'pass':'hold'?>"><?=$passed?'PASS':'HOLD'?></td></tr><?php endforeach; ?></tbody></table><h2 class="<?=$report['evidence_ready']?'pass':'hold'?>"><?=$report['evidence_ready']?'EVIDENCE MATCH — NOT SETTLED':'HOLD — INCOMPLETE EVIDENCE'?></h2><p class="muted">This page never marks an order paid. Audit rows alone are not sufficient to settle; a separate idempotent transaction and strict webhook/provider correlation must be reviewed and tested before enabling settlement.</p></section><?php endif; ?><section class="panel"><b>PAYMENT SETTLEMENT: LOCKED · POINTER: LOCKED · PRODUCTION: LOCKED</b></section></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
