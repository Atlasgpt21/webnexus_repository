<?php
declare(strict_types=1);
/** R2G.5: consolidated read-only sandbox E2E evidence; no settlement or provider writes. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
require_once __DIR__.'/../includes/revolut-sandbox-receiver-switch.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
function escv($x): string { return htmlspecialchars((string)$x, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
if (empty($_SESSION['wn_e2e_csrf'])) $_SESSION['wn_e2e_csrf']=bin2hex(random_bytes(24));
$results=[]; $attempts=[]; $events=[]; $errors=[];
try {
 $attempts=$pdo->query('SELECT id,webnexus_order_id,amount_minor,currency,state,provider_order_id FROM wn_revolut_sandbox_payment_attempts ORDER BY id DESC LIMIT 15')->fetchAll(PDO::FETCH_ASSOC);
 $events=$pdo->query("SELECT id,event_type,provider_order_id,processing_status,received_at FROM wn_revolut_webhook_events WHERE environment='sandbox' ORDER BY id DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $errors[]='Database audit unavailable. Verify migrations and DB permissions.'; }
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
 $expected=(string)($_SESSION['wn_e2e_csrf']??'');
 if ($expected==='' || !hash_equals($expected,(string)($_POST['csrf']??''))) { http_response_code(403); exit('Invalid CSRF'); }
 $_SESSION['wn_e2e_csrf']=bin2hex(random_bytes(24));
 if (($_POST['action']??'')==='verify') {
  $id=filter_var($_POST['attempt_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $match=null;
  foreach($attempts as $a) if ($id && (int)$a['id']===$id) $match=$a;
  if (!$match || empty($match['provider_order_id'])) $errors[]='Attempt not found or provider ID missing; no remote request made.';
  else {
   $remote=WnRevolutSandboxClient::retrieveSandboxOrder((string)$match['provider_order_id']);
   $valid=($remote['ok']??false)===true && (int)$match['amount_minor']===(int)$remote['amount'] && (string)$match['currency']===(string)$remote['currency'];
   $results=['attempt_id'=>(int)$match['id'],'http'=>$remote['http']??null,'state'=>$remote['state']??'—','amount_currency_match'=>$valid,'reference_checked'=>false];
   // Reference comparison requires the persisted reference, intentionally not exposed by this dashboard.
  }
 }
}
$receiver=WnRevolutSandboxReceiverSwitch::enabled();
$completed=array_filter($events,static fn($e)=>($e['event_type']??'')==='ORDER_COMPLETED');
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Sandbox E2E</title><style>body{background:#081523;color:#eaf3fc;font:15px system-ui;margin:0;padding:28px 15px}main{max-width:1050px;margin:auto}a{color:#80d4ff}.panel{background:#11283b;border:1px solid #294c64;border-radius:16px;padding:23px;margin:18px 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px}.metric{background:#1b3549;border-radius:10px;padding:16px}.metric b{display:block;font-size:21px;margin-top:6px}.muted{color:#afc7d8}.ok{color:#8ce6b2}.warn{color:#ffd08a}table{width:100%;border-collapse:collapse}th,td{padding:12px 8px;border-bottom:1px solid #315168;text-align:left} .scroll{overflow:auto}button,select{background:#136b91;border:1px solid #3685a7;color:white;padding:11px;border-radius:8px}select{background:#203d52}h1{margin-bottom:8px}small{color:#a8c2d4}</style><link rel="stylesheet" href="/assets/css/wn-unified-91.css?v=2242"><link rel="stylesheet" href="/assets/css/wn-unified-92.css?v=920"><link rel="stylesheet" href="/assets/css/wn-visual-fix-93.css?v=930"><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><a href="revolut-payments.php">← Revolut payments</a><h1>Sandbox End-to-End Test</h1><p class="muted">Ενιαίος πίνακας πραγματικών δεδομένων. Μόνο ανάγνωση. Καμία δημιουργία παραγγελίας, χρέωση, settlement ή ενέργεια Pointer.</p><div class="grid"><div class="metric">Receiver<b class="<?= $receiver?'ok':'warn' ?>"><?= $receiver?'ENABLED':'DISABLED' ?></b></div><div class="metric">Αποθηκευμένα Sandbox events<b><?= count($events) ?><?=count($events)===15?'+':''?></b></div><div class="metric">ORDER_COMPLETED (τελευταία 15)<b><?=count($completed)?></b></div><div class="metric">Production / Pointer<b class="warn">LOCKED</b></div></div>
<div class="panel"><h2>1. Υπάρχουσες Sandbox προσπάθειες</h2><p class="muted">Δεν δημιουργούμε δεύτερη προσπάθεια για την ίδια παραγγελία. Η δοκιμαστική πληρωμή πρέπει να ολοκληρωθεί από την ασφαλή ροή checkout της Revolut, εφόσον υπάρχει.</p><div class="scroll"><table><thead><tr><th>Attempt</th><th>WebNexus Order</th><th>Ποσό</th><th>Τοπική κατάσταση</th><th>Provider ID</th></tr></thead><tbody><?php foreach($attempts as $a): ?><tr><td>#<?= (int)$a['id']?></td><td>#<?= (int)$a['webnexus_order_id']?></td><td><?=number_format((int)$a['amount_minor']/100,2)?> <?=escv($a['currency'])?></td><td><?=escv($a['state'])?></td><td><?=empty($a['provider_order_id'])?'—':'PRESENT'?></td></tr><?php endforeach; ?><?php if(!$attempts): ?><tr><td colspan="5">Δεν υπάρχουν προσπάθειες.</td></tr><?php endif; ?></tbody></table></div></div>
<div class="panel"><h2>2. Επαλήθευση παραγγελίας στη Revolut (GET only)</h2><form method="post"><input type="hidden" name="csrf" value="<?=escv($_SESSION['wn_e2e_csrf'])?>"><input type="hidden" name="action" value="verify"><label>Attempt <select name="attempt_id" required><?php foreach($attempts as $a) if(!empty($a['provider_order_id'])): ?><option value="<?= (int)$a['id'] ?>">#<?= (int)$a['id'] ?> · Order #<?= (int)$a['webnexus_order_id']?></option><?php endif; ?></select></label> <button type="submit" <?=!array_filter($attempts,static fn($a)=>!empty($a['provider_order_id']))?'disabled':''?>>Verify provider state</button></form><?php if($results): ?><p>HTTP: <b><?=escv($results['http']??'—')?></b> · Provider state: <b><?=escv($results['state'])?></b> · Amount/currency: <b class="<?=$results['amount_currency_match']?'ok':'warn'?>"><?=$results['amount_currency_match']?'MATCH':'HOLD'?></b></p><p class="muted">Δεν έχει ελεγχθεί εδώ το reference. Η κατάσταση provider δεν αλλάζει την κατάσταση πληρωμής στο WebNexus.</p><?php endif; ?><?php foreach($errors as $error): ?><p class="warn"><?=escv($error)?></p><?php endforeach; ?></div>
<div class="panel"><h2>3. Πραγματικές παραλαβές Sandbox webhooks</h2><p><a href="revolut-sandbox-e2e.php">Ανανέωση καταγραφής</a></p><div class="scroll"><table><thead><tr><th>Audit ID</th><th>Event</th><th>Status</th><th>Παραλαβή (ώρα server)</th></tr></thead><tbody><?php foreach($events as $e): ?><tr><td>#<?= (int)$e['id']?></td><td><?=escv($e['event_type'])?></td><td><?=escv($e['processing_status'])?></td><td><?=escv($e['received_at'])?></td></tr><?php endforeach; ?><?php if(!$events): ?><tr><td colspan="4">0 παραλαβές. Η παράδοση webhook δεν έχει επιβεβαιωθεί.</td></tr><?php endif; ?></tbody></table></div></div><div class="panel"><h2>Τι απομένει για PASS</h2><p>Χρειάζεται μία ολοκληρωμένη δοκιμαστική πληρωμή μέσω επίσημου Sandbox checkout, μία έγκυρα υπογεγραμμένη παραλαβή <code>ORDER_COMPLETED</code> και συσχέτιση provider order ID με την αντίστοιχη προσπάθεια. Η εμφάνιση event δεν αποτελεί εξόφληση της παραγγελίας.</p><p class="warn">Το παρόν πακέτο δεν προσφέρει σύνδεσμο πληρωμής: η υπάρχουσα μέθοδος δημιουργίας Sandbox order επιστρέφει μόνο order ID, όχι επαληθευμένο checkout URL.</p></div></main><script defer src="/assets/js/wn-unified-91.js?v=2242" data-wn-mode="admin"></script><script defer src="/assets/js/wn-status-92.js?v=920"></script><script defer src="/assets/js/wn-visual-fix-93.js?v=930"></script></body></html>
