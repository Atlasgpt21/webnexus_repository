<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';
require_auth();
if (!admin()) { http_response_code(403); exit('Forbidden'); }
require_once __DIR__.'/../includes/r22-money.php';
$message='';$success=false;
if ($_SERVER['REQUEST_METHOD']==='POST') {
 try {
  if (!verify_csrf()) throw new RuntimeException('Η συνεδρία έληξε. Ανανέωσε τη σελίδα.');
  if (($_POST['action']??'')==='cancel_draft') {
   $requestId=filter_var($_POST['request_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if (!$requestId) throw new RuntimeException('Μη έγκυρο αίτημα.');
   $pdo->beginTransaction();
   $q=$pdo->prepare("SELECT r.id,r.payment_id,r.amount_minor,r.status,r.environment,p.mode FROM wn_r22_refund_requests r JOIN payments p ON p.id=r.payment_id WHERE r.id=? FOR UPDATE");
   $q->execute([$requestId]);$draft=$q->fetch(PDO::FETCH_ASSOC);
   if (!$draft || $draft['status']!=='draft' || $draft['environment']!=='sandbox' || $draft['mode']!=='test') throw new RuntimeException('Μόνο πρόχειρα αιτήματα TEST μπορούν να ακυρωθούν.');
   $q=$pdo->prepare("UPDATE wn_r22_refund_requests SET status='cancelled' WHERE id=? AND status='draft' AND environment='sandbox'");
   $q->execute([$requestId]);
   if ($q->rowCount()!==1) throw new RuntimeException('Το αίτημα έχει ήδη αλλάξει κατάσταση.');
   $pdo->commit();
   audit($pdo,'r22.refund.draft.cancelled',(int)$_SESSION['uid'],['refund_request_id'=>$requestId,'payment_id'=>(int)$draft['payment_id'],'amount_minor'=>(int)$draft['amount_minor']]);
   $message='Το δοκιμαστικό draft ακυρώθηκε. Δεν πραγματοποιήθηκε επιστροφή χρημάτων.';$success=true;
  } elseif (($_POST['action']??'')==='create_draft') {

  $paymentId=filter_var($_POST['payment_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $amount=(string)($_POST['amount']??'');
  $reason=trim((string)($_POST['reason']??''));
  if (!$paymentId || mb_strlen($reason)<5 || mb_strlen($reason)>250) throw new RuntimeException('Έλεγξε πληρωμή και αιτιολογία (5–250 χαρακτήρες).');
  $minor=WnR22Money::minor($amount);
  if ($minor<=0) throw new RuntimeException('Το ποσό πρέπει να είναι θετικό.');
  $pdo->beginTransaction();
  $q=$pdo->prepare('SELECT id,mode,status,amount,currency FROM payments WHERE id=? FOR UPDATE');$q->execute([$paymentId]);$payment=$q->fetch(PDO::FETCH_ASSOC);
  if (!$payment || strtolower((string)$payment['mode'])!=='test' || strtolower((string)$payment['status'])!=='paid') throw new RuntimeException('Επιτρέπονται μόνο πρόχειρα αιτήματα για πληρωμές TEST με κατάσταση paid.');
  if (strtoupper((string)$payment['currency'])!=='EUR') throw new RuntimeException('Υποστηρίζονται προς το παρόν μόνο EUR.');
  $gross=WnR22Money::minor((string)$payment['amount']);
  $q=$pdo->prepare("SELECT COALESCE(SUM(amount_minor),0) FROM wn_r22_refund_requests WHERE payment_id=? AND status IN ('draft','awaiting_approval','approved','submitted','succeeded','unknown')");$q->execute([$paymentId]);
  $reserved=(int)$q->fetchColumn();
  if ($minor>$gross-$reserved) throw new RuntimeException('Το ποσό υπερβαίνει το διαθέσιμο υπόλοιπο μετά τα υπάρχοντα αιτήματα.');
  $key=bin2hex(random_bytes(32));
  $q=$pdo->prepare("INSERT INTO wn_r22_refund_requests (payment_id,amount_minor,currency,reason,status,environment,idempotency_key,requested_by) VALUES (?,?,'EUR',?,'draft','sandbox',?,?)");
  $q->execute([$paymentId,$minor,$reason,$key,(int)$_SESSION['uid']]);
  $newId=(int)$pdo->lastInsertId();$pdo->commit();
  audit($pdo,'r22.refund.draft.created',(int)$_SESSION['uid'],['refund_request_id'=>$newId,'payment_id'=>$paymentId,'amount_minor'=>$minor,'environment'=>'sandbox']);
  $message='Το δοκιμαστικό αίτημα καταχωρίστηκε ως draft. Δεν έγινε επιστροφή χρημάτων.';$success=true;
  } else { throw new RuntimeException('Μη επιτρεπτή ενέργεια.'); }
 } catch(Throwable $ex) { if($pdo->inTransaction())$pdo->rollBack();$message=$ex instanceof RuntimeException||$ex instanceof InvalidArgumentException?$ex->getMessage():'Αδυναμία καταχώρισης αιτήματος.'; }
}
$error='';$requests=[];$payments=[];
try {
 $requests=$pdo->query("SELECT r.id,r.payment_id,r.amount_minor,r.currency,r.reason,r.status,r.environment,r.requested_at FROM wn_r22_refund_requests r ORDER BY r.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
 $payments=$pdo->query("SELECT id,amount,currency FROM payments WHERE mode='test' AND status='paid' AND currency='EUR' ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $ex) { $error='Δεν είναι διαθέσιμο το μητρώο refunds. Έλεγξε το R22 migration.'; }
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Refund Requests</title><link rel="stylesheet" href="/assets/css/r22-control.css?v=2"><link rel="stylesheet" href="/assets/css/wn-r22-shared-sidebar.css?v=2203"><style>.r22form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}.r22form label{font-weight:700;color:#19375e;font-size:13px}.r22form input,.r22form select{display:block;width:100%;box-sizing:border-box;margin-top:6px;padding:11px;border:1px solid #cdd8e8;border-radius:9px;color:#132c4e;background:white}.r22form button{padding:12px 18px;border:0;border-radius:9px;background:#165bd0;color:#fff;font-weight:800;cursor:pointer}.r22wide{grid-column:1/-1}.r22note{padding:14px;background:#fff8e8;border:1px solid #ead8a9;border-radius:9px;color:#704c12}.r22-cancel{border:1px solid #d8b4b4;background:#fff5f5;color:#842525;padding:7px 10px;border-radius:8px;font-weight:700;cursor:pointer}.r22ok{color:#12643b}.r22err{color:#a52b2b}table td,table th{color:#173456!important;opacity:1!important}@media(max-width:850px){.r22form{grid-template-columns:1fr}}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><small>WEBNEXUS / R22</small><h1>Refund Requests</h1><p>Ασφαλής καταχώριση δοκιμαστικών αιτημάτων επιστροφής.</p><strong class="pill">DRAFT ONLY · NO PROVIDER CALLS</strong></header><section class="panel"><h2>Νέο δοκιμαστικό αίτημα</h2><p class="r22note">Μόνο TEST πληρωμές. Η καταχώριση δεν καλεί Revolut, δεν επιστρέφει χρήματα και δεν αλλάζει την κατάσταση της πληρωμής.</p><?php if($message):?><p class="<?= $success?'r22ok':'r22err' ?>"><?=e($message)?></p><?php endif; ?><?php if($error):?><p class="r22err"><?=e($error)?></p><?php else: ?><form method="post" class="r22form"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="create_draft"><label>TEST πληρωμή<select name="payment_id" required><option value="">Επίλεξε πληρωμή</option><?php foreach($payments as $p):?><option value="<?=(int)$p['id']?>">#<?=(int)$p['id']?> · <?=e((string)$p['amount'])?> <?=e((string)$p['currency'])?></option><?php endforeach;?></select></label><label>Ποσό EUR (π.χ. 10.00)<input name="amount" required inputmode="decimal" pattern="[0-9]+(\.[0-9]{1,2})?" placeholder="10.00"></label><label>Αιτιολογία<input name="reason" maxlength="250" minlength="5" required placeholder="Αιτία επιστροφής"></label><div class="r22wide"><button type="submit">Αποθήκευση draft (χωρίς επιστροφή)</button></div></form><?php endif;?></section><section class="panel"><h2>Τελευταία αιτήματα</h2><div class="scroll"><table><thead><tr><th>ID</th><th>Πληρωμή</th><th>Ποσό</th><th>Περιβάλλον</th><th>Κατάσταση</th><th>Αιτιολογία</th><th>Ημερομηνία</th><th>Ενέργεια</th></tr></thead><tbody><?php foreach($requests as $r):?><tr><td>#<?=(int)$r['id']?></td><td>#<?=(int)$r['payment_id']?></td><td><?=e(WnR22Money::format((int)$r['amount_minor']))?></td><td><?=e((string)$r['environment'])?></td><td><?=e((string)$r['status'])?></td><td><?=e((string)$r['reason'])?></td><td><?=e((string)$r['requested_at'])?></td><td><?php if($r['status']==='draft' && $r['environment']==='sandbox'):?><form method="post" onsubmit="return confirm('Ακύρωση δοκιμαστικού draft;');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="cancel_draft"><input type="hidden" name="request_id" value="<?=(int)$r['id']?>"><button type="submit" class="r22-cancel">Ακύρωση draft</button></form><?php else:?>—<?php endif;?></td></tr><?php endforeach; ?></tbody></table></div></section></main></body></html>
