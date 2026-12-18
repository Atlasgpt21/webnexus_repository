<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/r22-money.php';require_once __DIR__.'/../includes/r22-production-client.php';
$message='';$good=false;
try {
 if($_SERVER['REQUEST_METHOD']==='POST') {
  if(!verify_csrf())throw new RuntimeException('Invalid CSRF');
  $action=(string)($_POST['action']??'');
  if($action==='create') {
   $pid=filter_var($_POST['payment_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   $amount=WnR22Money::minor((string)($_POST['amount']??''));$reason=trim((string)($_POST['reason']??''));
   if(!$pid||$amount<1||mb_strlen($reason)<5||mb_strlen($reason)>250)throw new RuntimeException('Invalid payment, amount or reason');
   if(!WnR22ProductionClient::enabled()||!WnR22ProductionClient::configured())throw new RuntimeException('Production not configured and enabled');
   $pdo->beginTransaction();
   $q=$pdo->prepare('SELECT id,mode,status,amount,currency,gateway,gateway_reference FROM payments WHERE id=? FOR UPDATE');$q->execute([$pid]);$p=$q->fetch(PDO::FETCH_ASSOC);
   if(!$p||!in_array(strtolower((string)$p['mode']),['live','production'],true)||strtolower((string)$p['status'])!=='paid'||strtolower((string)$p['gateway'])!=='revolut'||!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i',(string)$p['gateway_reference']))throw new RuntimeException('Only paid production Revolut orders with saved provider UUID');
   $gross=WnR22Money::minor((string)$p['amount']);
   $q=$pdo->prepare("SELECT COALESCE(SUM(amount_minor),0) FROM wn_r22_refund_requests WHERE payment_id=? AND status IN ('draft','awaiting_approval','approved','submitted','succeeded','unknown')");$q->execute([$pid]);$reserved=(int)$q->fetchColumn();
   if($amount>$gross-$reserved)throw new RuntimeException('Refund exceeds available balance');
   $q=$pdo->prepare("INSERT INTO wn_r22_refund_requests(payment_id,amount_minor,currency,reason,status,environment,idempotency_key,requested_by) VALUES (?,?,?,?, 'awaiting_approval','production',?,?)");
   $q->execute([$pid,$amount,strtoupper((string)$p['currency']),$reason,bin2hex(random_bytes(32)),(int)($_SESSION['uid']??0)]);
   $id=(int)$pdo->lastInsertId();$pdo->commit();audit($pdo,'r22.live_refund.requested',(int)$_SESSION['uid'],['id'=>$id,'payment_id'=>$pid]);
   $message='Production refund request #'.$id.' created; NO money moved.';$good=true;
  } elseif($action==='approve') {
   $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new RuntimeException('Invalid request');
   $pdo->beginTransaction();$q=$pdo->prepare("UPDATE wn_r22_refund_requests SET status='approved',approved_by=?,approved_at=NOW() WHERE id=? AND status='awaiting_approval' AND environment='production'");$q->execute([(int)$_SESSION['uid'],$id]);if($q->rowCount()!==1)throw new RuntimeException('Request cannot be approved');$pdo->commit();audit($pdo,'r22.live_refund.approved',(int)$_SESSION['uid'],['id'=>$id]);$message='Approved; refund NOT sent.';$good=true;
  } elseif($action==='execute') {
   if(!WnR22ProductionClient::refundsEnabled())throw new RuntimeException('Live refund execution locked by environment flags');
   $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id||($_POST['confirmation']??'')!=='REFUND')throw new RuntimeException('Explicit REFUND confirmation required');
   $pdo->beginTransaction();
   $q=$pdo->prepare("SELECT r.*,p.gateway_reference,p.mode,p.status payment_status,p.gateway,p.currency payment_currency,p.amount payment_amount FROM wn_r22_refund_requests r JOIN payments p ON p.id=r.payment_id WHERE r.id=? FOR UPDATE");$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
   if(!$r||$r['status']!=='approved'||$r['environment']!=='production'||!in_array(strtolower((string)$r['mode']),['live','production'],true)||strtolower((string)$r['payment_status'])!=='paid'||strtolower((string)$r['gateway'])!=='revolut'||strtoupper((string)$r['currency'])!==strtoupper((string)$r['payment_currency']))throw new RuntimeException('Refund not eligible');
   $q=$pdo->prepare("UPDATE wn_r22_refund_requests SET status='submitted' WHERE id=? AND status='approved'");$q->execute([$id]);if($q->rowCount()!==1)throw new RuntimeException('Concurrent update');$pdo->commit();
   // Once marked submitted, NEVER retry automatically: network timeout is an unknown remote outcome.
   $check=WnR22ProductionClient::getOrder((string)$r['gateway_reference']);
   if(!($check['ok']??false)||strtolower((string)($check['data']['state']??''))!=='completed'||strtoupper((string)($check['data']['currency']??''))!==strtoupper((string)$r['currency'])||!is_int($check['data']['amount']??null)||!is_int($check['data']['refunded_amount']??null)||((int)$check['data']['amount'])<((int)$r['amount_minor'])+((int)$check['data']['refunded_amount'])) {
    $pdo->prepare("UPDATE wn_r22_refund_requests SET status='unknown' WHERE id=? AND status='submitted'")->execute([$id]);throw new RuntimeException('Provider order verification failed; request locked as UNKNOWN for manual review.');
   }
   $result=WnR22ProductionClient::refund((string)$r['gateway_reference'],(int)$r['amount_minor'],(string)$r['currency'],(string)$r['idempotency_key']);
   $providerId=$result['data']['id']??null;
   $next=($result['ok']??false)&&is_string($providerId)&&preg_match('/^[a-f0-9-]{36}$/i',$providerId)?'submitted':'unknown';
   $pdo->prepare('UPDATE wn_r22_refund_requests SET status=?,provider_refund_id=? WHERE id=? AND status=\'submitted\'')->execute([$next,$next==='submitted'?$providerId:null,$id]);
   audit($pdo,'r22.live_refund.provider_response',(int)$_SESSION['uid'],['id'=>$id,'state'=>$next,'http'=>$result['http']??null]);
   $message=$next==='submitted'?'Refund accepted by provider; awaiting async confirmation.':'Outcome unknown; do NOT resubmit automatically.';$good=$next==='submitted';
  } else throw new RuntimeException('Unknown action');
 }
} catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$message=$e->getMessage();}
$requests=[];$payments=[];$error='';
try{$requests=$pdo->query("SELECT r.id,r.payment_id,r.amount_minor,r.currency,r.reason,r.status,r.provider_refund_id,r.requested_at FROM wn_r22_refund_requests r WHERE r.environment='production' ORDER BY r.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);$payments=$pdo->query("SELECT id,amount,currency,gateway_reference FROM payments WHERE mode IN ('live','production') AND status='paid' AND gateway='revolut' ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){$error='R22 migration missing or database error';}
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Live Refunds</title><link rel="stylesheet" href="/assets/css/r22-control.css"><style>main{min-width:0}input,select{padding:10px;border:1px solid #cbd8e8;border-radius:8px;margin:4px}button{padding:10px 14px;border:0;border-radius:8px;background:#1758c5;color:#fff;font-weight:700;cursor:pointer}table{width:100%;border-collapse:collapse}th,td{padding:12px;border-bottom:1px solid #e3e9f2;color:#173456!important;text-align:left}.scroll{overflow:auto}.warning{background:#fff5e5;padding:15px;color:#80530e}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php'; ?>
<main><header><small>WEBNEXUS / R22</small><h1>Production Refunds</h1><p>Αιτήματα, έγκριση και ελεγχόμενη εκτέλεση επιστροφών.</p><strong class="pill"><?=WnR22ProductionClient::refundsEnabled()?'LIVE REFUNDS GATE OPEN':'LIVE REFUNDS LOCKED'?></strong></header><section class="panel"><p class="warning">Η εκτέλεση επιστρέφει πραγματικά χρήματα. Η κατάσταση SUBMITTED δεν σημαίνει επιτυχία: απαιτείται επιβεβαίωση από τον πάροχο. Τα UNKNOWN δεν επαναλαμβάνονται αυτόματα.</p><?php if($message):?><p style="color:<?=$good?'#15603a':'#9a2626'?>"><?=e($message)?></p><?php endif;?><?php if($error):?><p><?=e($error)?></p><?php endif;?></section><section class="panel"><h2>Νέο αίτημα Production</h2><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="create"><select name="payment_id" required><option value="">Επιλογή live πληρωμής</option><?php foreach($payments as $p):?><option value="<?=(int)$p['id']?>">#<?=(int)$p['id']?> · <?=e((string)$p['amount'])?> <?=e((string)$p['currency'])?></option><?php endforeach;?></select><input name="amount" placeholder="10.00" required><input name="reason" minlength="5" maxlength="250" placeholder="Αιτιολογία" required><button>Δημιουργία αιτήματος</button></form></section><section class="panel"><h2>Αιτήματα</h2><div class="scroll"><table><thead><tr><th>ID</th><th>Payment</th><th>Ποσό</th><th>Κατάσταση</th><th>Αιτιολογία</th><th>Ενέργεια</th></tr></thead><tbody><?php foreach($requests as $r):?><tr><td>#<?=(int)$r['id']?></td><td>#<?=(int)$r['payment_id']?></td><td><?=e(WnR22Money::format((int)$r['amount_minor']))?> <?=e((string)$r['currency'])?></td><td><?=e((string)$r['status'])?></td><td><?=e((string)$r['reason'])?></td><td><?php if($r['status']==='awaiting_approval'):?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button>Έγκριση (χωρίς εκτέλεση)</button></form><?php elseif($r['status']==='approved' && WnR22ProductionClient::refundsEnabled()):?><form method="post" onsubmit="return confirm('ΕΚΤΕΛΕΣΗ ΠΡΑΓΜΑΤΙΚΗΣ ΕΠΙΣΤΡΟΦΗΣ;');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="execute"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input name="confirmation" required placeholder="Πληκτρολόγησε REFUND"><button>Εκτέλεση refund</button></form><?php else:?>—<?php endif;?></td></tr><?php endforeach;?></tbody></table></div></section><section class="panel"><a href="/admin/payments.php">← Πληρωμές</a> · <a href="/admin/r22-production.php">Production</a></section></main></body></html>
