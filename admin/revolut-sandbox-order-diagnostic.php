<?php
declare(strict_types=1);
/** Admin-only read-only diagnostic for one WebNexus Sandbox order. */
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/revolut-sandbox-client.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
function rd_e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function rd_label($state): string {
 if ($state==='completed') return 'COMPLETED — verify settlement separately';
 if (in_array($state,['failed','cancelled'],true)) return 'FINAL — unsuccessful provider order';
 if (in_array($state,['pending','processing','authorised','authorized'],true)) return 'OPEN / IN PROGRESS — do not create a new attempt';
 return 'UNKNOWN — manual review required';
}
if (empty($_SESSION['wn_rd_csrf'])) $_SESSION['wn_rd_csrf']=bin2hex(random_bytes(24));
$orderId=filter_input(INPUT_GET,'order_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 20;
if ($orderId>100000000) $orderId=20;
$errors=[]; $order=null; $attempts=[]; $details=[]; $paymentsDetails=[];
try {
 $q=$pdo->prepare('SELECT id,status,payment_status,provisioning_status,total,currency FROM orders WHERE id=? LIMIT 1');
 $q->execute([$orderId]); $order=$q->fetch(PDO::FETCH_ASSOC) ?: null;
 if (!$order) $errors[]='Η παραγγελία δεν βρέθηκε.';
 else {
  $q=$pdo->prepare('SELECT id,webnexus_order_id,attempt_reference,amount_minor,currency,state,provider_order_id FROM wn_revolut_sandbox_payment_attempts WHERE webnexus_order_id=? ORDER BY id DESC LIMIT 20');
  $q->execute([$orderId]); $attempts=$q->fetchAll(PDO::FETCH_ASSOC);
  if (!$attempts) $errors[]='Δεν υπάρχουν καταγεγραμμένες προσπάθειες Revolut Sandbox.';
 }
} catch (Throwable $e) { $errors[]='Αδυναμία ανάγνωσης βάσης. Έλεγξε τα migrations και τα server logs.'; }
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
 $csrf=(string)($_POST['csrf']??'');
 if ($csrf==='' || !hash_equals((string)$_SESSION['wn_rd_csrf'],$csrf)) { http_response_code(403); exit('Invalid CSRF'); }
 $_SESSION['wn_rd_csrf']=bin2hex(random_bytes(24));
 $requested=filter_var($_POST['attempt_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 $found=null;
 foreach($attempts as $a) if ($requested && (int)$a['id']===$requested) { $found=$a; break; }
 if (!$found) $errors[]='Η προσπάθεια δεν ανήκει στην επιλεγμένη παραγγελία.';
 elseif (empty($found['provider_order_id'])) $errors[]='Δεν υπάρχει αποθηκευμένο provider order ID. Απαιτείται χειροκίνητος έλεγχος.';
 else {
  $remote=WnRevolutSandboxClient::retrieveSandboxOrder((string)$found['provider_order_id']);
  $valid=($remote['ok']??false)===true;
  $amountMatch=$valid && (int)$found['amount_minor']===(int)$remote['amount'];
  $currencyMatch=$valid && hash_equals((string)$found['currency'],(string)$remote['currency']);
  $referenceMatch=$valid && is_string($remote['reference']??null) && hash_equals((string)$found['attempt_reference'],(string)$remote['reference']);
  // Separate documented GET /api/orders/{id}/payments. Never creates or retries a payment.
  if ($valid && $amountMatch && $currencyMatch && $referenceMatch) {
   $paymentsDetails=WnRevolutSandboxClient::retrieveSandboxPaymentSummaries((string)$found['provider_order_id']);
  }
  $details=['http'=>$remote['http']??null,'ok'=>$valid,'state'=>$valid?$remote['state']:null,
   'amount_match'=>$amountMatch,'currency_match'=>$currencyMatch,'reference_match'=>$referenceMatch,
   'verified'=>$valid&&$amountMatch&&$currencyMatch&&$referenceMatch,
   'attempt_id'=>(int)$found['id'],'message'=>$valid?'Provider GET completed. No local data was changed.':($remote['message']??'Provider GET failed.')];
 }
}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WebNexus · Revolut Sandbox Diagnostic</title><style>
:root{color-scheme:dark}*{box-sizing:border-box}body{margin:0;background:radial-gradient(circle at 70% 0%,#173450,#07111e 55%);color:#e9f2fc;font:15px system-ui,-apple-system,Segoe UI,sans-serif}main{max-width:970px;margin:55px auto;padding:0 18px}a{color:#86d7ff;text-decoration:none}.eyebrow{color:#79c6fb;letter-spacing:2px;font-size:11px;font-weight:700}.panel{background:#102338;border:1px solid #294761;border-radius:18px;padding:24px;margin:18px 0;box-shadow:0 12px 30px #0002}.muted{color:#aac0d3}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}.metric{background:#182f47;border:1px solid #284762;padding:15px;border-radius:12px}.metric small{display:block;color:#9cb9ce}.metric strong{display:block;font-size:19px;margin-top:8px;overflow-wrap:anywhere}.warn{color:#ffd88a}.ok{color:#8ce5b9}table{border-collapse:collapse;width:100%}td,th{text-align:left;border-bottom:1px solid #284259;padding:12px 8px}th{font-size:12px;color:#a8c1d7}.scroll{overflow:auto}button{background:linear-gradient(100deg,#177eea,#6554ef);color:#fff;border:0;border-radius:10px;padding:13px 20px;font-weight:700;cursor:pointer}select,input{background:#172f47;color:#fff;border:1px solid #40617a;border-radius:10px;padding:12px;max-width:100%}form{display:flex;flex-wrap:wrap;align-items:center;gap:12px}.tag{display:inline-block;background:#2d3241;color:#ffd88a;border-radius:7px;padding:5px 9px;font-size:12px}p{line-height:1.65}h1{font-size:30px}h2{font-size:20px}
</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><p><a href="/admin/orders.php">← Παραγγελίες</a> · <a href="/admin/revolut-sandbox-e2e.php">Sandbox E2E</a></p><div class="eyebrow">WEBNEXUS · MERCHANT API · READ ONLY</div><h1>Διαγνωστικός έλεγχος Revolut Sandbox</h1><p class="muted">Έλεγχος της αποθηκευμένης προσπάθειας μέσω GET /api/orders/{id}. Χωρίς νέα προσπάθεια, χρέωση, ενημέρωση παραγγελίας ή provisioning.</p><section class="panel"><form method="get"><label>Αριθμός παραγγελίας <input type="number" min="1" max="100000000" name="order_id" value="<?= (int)$orderId ?>" required></label><button type="submit">Εμφάνιση παραγγελίας</button></form></section>
<?php if ($order): ?><section class="panel"><h2>Παραγγελία #<?= (int)$order['id'] ?></h2><div class="grid"><div class="metric"><small>Ποσό</small><strong><?=rd_e(number_format((float)$order['total'],2,',','.'))?> <?=rd_e($order['currency'])?></strong></div><div class="metric"><small>Παραγγελία</small><strong><?=rd_e($order['status'])?></strong></div><div class="metric"><small>Πληρωμή</small><strong><?=rd_e($order['payment_status'])?></strong></div><div class="metric"><small>Provisioning</small><strong><?=rd_e($order['provisioning_status'])?></strong></div></div></section><section class="panel"><h2>Αποθηκευμένες προσπάθειες Sandbox</h2><div class="scroll"><table><thead><tr><th>Attempt</th><th>Ποσό</th><th>Τοπική κατάσταση</th><th>Provider ID</th></tr></thead><tbody><?php foreach($attempts as $a): ?><tr><td>#<?=(int)$a['id']?></td><td><?=rd_e(number_format((int)$a['amount_minor']/100,2,',','.'))?> <?=rd_e($a['currency'])?></td><td><?=rd_e($a['state'])?></td><td><?=empty($a['provider_order_id'])?'Απουσιάζει':'Αποθηκευμένο'?></td></tr><?php endforeach; ?></tbody></table></div><h2>Επαλήθευση απευθείας στη Revolut</h2><form method="post"><input type="hidden" name="csrf" value="<?=rd_e($_SESSION['wn_rd_csrf'])?>"><label>Προσπάθεια <select name="attempt_id" required><?php foreach($attempts as $a): if (empty($a['provider_order_id'])) continue; ?><option value="<?=(int)$a['id']?>">#<?=(int)$a['id']?> · <?=rd_e($a['state'])?></option><?php endforeach; ?></select></label><button type="submit">Έλεγχος Revolut API</button></form></section><?php endif; ?>
<?php if ($details): ?><section class="panel"><h2>Αποτέλεσμα API · Attempt #<?=(int)$details['attempt_id']?></h2><div class="grid"><div class="metric"><small>HTTP</small><strong><?=rd_e($details['http']??'—')?></strong></div><div class="metric"><small>Provider state</small><strong><?=rd_e($details['state']??'—')?></strong></div><div class="metric"><small>Amount</small><strong class="<?=$details['amount_match']?'ok':'warn'?>"><?=$details['amount_match']?'MATCH':'HOLD'?></strong></div><div class="metric"><small>Currency</small><strong class="<?=$details['currency_match']?'ok':'warn'?>"><?=$details['currency_match']?'MATCH':'HOLD'?></strong></div><div class="metric"><small>Reference</small><strong class="<?=$details['reference_match']?'ok':'warn'?>"><?=$details['reference_match']?'MATCH':'HOLD'?></strong></div></div><p class="<?=$details['verified']?'ok':'warn'?>"><strong><?=rd_e($details['verified']?rd_label($details['state']):'HOLD — verification incomplete')?></strong></p><p class="muted"><?=rd_e($details['message'])?></p><p class="warn">Ακόμη και αν το provider state είναι completed, αυτός ο έλεγχος δεν εξοφλεί παραγγελία. Αν είναι processing, δεν επιτρέπεται νέα προσπάθεια. Για στοιχεία επιμέρους card payments απαιτείται ξεχωριστός τεκμηριωμένος έλεγχος.</p></section><?php endif; ?>
<?php if ($paymentsDetails): ?><section class="panel"><h2>Επιμέρους πληρωμές Revolut · Attempt #<?= (int)$details['attempt_id'] ?></h2><p class="muted">Ανεξάρτητος έλεγχος GET /api/orders/{id}/payments. Δεν αλλάζει τίποτα στη βάση ή στη Revolut.</p><div class="grid"><div class="metric"><small>HTTP</small><strong><?=rd_e($paymentsDetails['http']??'—')?></strong></div><div class="metric"><small>Αποτέλεσμα</small><strong class="<?=($paymentsDetails['ok']??false)?'ok':'warn'?>"><?=($paymentsDetails['ok']??false)?'OK':'HOLD'?></strong></div><div class="metric"><small>Αριθμός πληρωμών</small><strong><?=($paymentsDetails['ok']??false)?count($paymentsDetails['payments']):'—'?></strong></div></div>
<?php if (($paymentsDetails['ok']??false) && $paymentsDetails['payments']): ?><div class="scroll"><table><thead><tr><th>#</th><th>Κατάσταση πληρωμής</th><th>Λόγος απόρριψης</th><th>Ποσό</th><th>Τελευταία ενημέρωση (UTC)</th></tr></thead><tbody><?php foreach($paymentsDetails['payments'] as $i=>$pay): ?><tr><td><?=($i+1)?></td><td><?=rd_e($pay['state'])?></td><td><?=rd_e($pay['decline_reason']??'—')?></td><td><?=is_int($pay['amount_minor'])?rd_e(number_format($pay['amount_minor']/100,2,',','.')).' '.rd_e($pay['currency']??''):'—'?></td><td><?=rd_e($pay['updated_at']??'—')?></td></tr><?php endforeach; ?></tbody></table></div>
<?php elseif ($paymentsDetails['ok']??false): ?><p class="warn">Η Revolut επέστρεψε κενή λίστα πληρωμών. Δεν συμπεραίνουμε απόρριψη ή επιτυχία.</p><?php else: ?><p class="warn"><?=rd_e($paymentsDetails['message']??'Payment detail check unavailable.')?></p><?php endif; ?>
<p class="warn">Η κατάσταση της παραγγελίας Revolut παραμένει η κύρια ένδειξη. Μην δημιουργήσεις νέα προσπάθεια όσο η παραγγελία είναι processing ή authorised, ακόμη και αν κάποια επιμέρους πληρωμή είναι declined.</p></section><?php endif; ?>
<?php foreach($errors as $err): ?><section class="panel warn"><?=rd_e($err)?></section><?php endforeach; ?><p class="muted" style="font-size:12px">Sandbox only · Read-only · Δεν εμφανίζονται API secrets, στοιχεία κάρτας ή προσωπικά δεδομένα.</p></main></body></html>
