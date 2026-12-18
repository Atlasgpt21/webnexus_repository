<?php
declare(strict_types=1);
require __DIR__.'/../includes/bootstrap.php';require_auth();if(!admin()){http_response_code(403);exit('Forbidden');}
require_once __DIR__.'/../includes/r22-production-client.php';
$message='';$ok=false;
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  if(!verify_csrf())throw new RuntimeException('Invalid CSRF');
  $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new RuntimeException('Invalid ID');
  $q=$pdo->prepare("SELECT id,provider_refund_id,status,amount_minor,currency FROM wn_r22_refund_requests WHERE id=? AND environment='production'");$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
  if(!$r||!in_array($r['status'],['submitted','unknown'],true)||!is_string($r['provider_refund_id'])||$r['provider_refund_id']==='')throw new RuntimeException('No saved refund order to verify; investigate UNKNOWN manually');
  $result=WnR22ProductionClient::getOrder($r['provider_refund_id']);
  if(!($result['ok']??false))throw new RuntimeException('Provider verification unavailable; no state changed');
  $d=$result['data'];
  if(strtolower((string)($d['type']??''))!=='refund'||(int)($d['amount']??-1)!==(int)$r['amount_minor']||strtoupper((string)($d['currency']??''))!==strtoupper((string)$r['currency']))throw new RuntimeException('Refund order identity/amount mismatch');
  $state=strtolower((string)($d['state']??''));
  if($state==='completed'){
   $pdo->beginTransaction();
   $lock=$pdo->prepare("SELECT r.id,r.payment_id,r.amount_minor,r.currency,p.order_id,p.mode,p.gateway,p.status payment_status FROM wn_r22_refund_requests r JOIN payments p ON p.id=r.payment_id WHERE r.id=? FOR UPDATE");
   $lock->execute([$id]);$locked=$lock->fetch(PDO::FETCH_ASSOC);
   if(!$locked||!in_array($locked['mode'],['live','production'],true)||$locked['gateway']!=='revolut'||$locked['payment_status']!=='paid')throw new RuntimeException('Refund payment is not eligible for order synchronization');
   $u=$pdo->prepare("UPDATE wn_r22_refund_requests SET status='succeeded',completed_at=NOW() WHERE id=? AND status IN ('submitted','unknown')");$u->execute([$id]);
   if($u->rowCount()!==1)throw new RuntimeException('Refund status changed concurrently');
   $orderId=(int)$locked['order_id'];
   $pay=$pdo->prepare("SELECT id,amount,currency,mode,gateway,status FROM payments WHERE order_id=? AND status='paid' FOR UPDATE");$pay->execute([$orderId]);$paidRows=$pay->fetchAll(PDO::FETCH_ASSOC);
   $paidMinor=0;$safe=true;$currency=strtoupper((string)$locked['currency']);
   foreach($paidRows as $pr){
    if(!in_array($pr['mode'],['live','production'],true)||$pr['gateway']!=='revolut'||strtoupper((string)$pr['currency'])!==$currency){$safe=false;break;}
    $paidMinor+=(int)round((float)$pr['amount']*100);
   }
   $rs=$pdo->prepare("SELECT COALESCE(SUM(r.amount_minor),0) FROM wn_r22_refund_requests r JOIN payments p ON p.id=r.payment_id WHERE p.order_id=? AND r.environment='production' AND r.status='succeeded'");$rs->execute([$orderId]);$refundedMinor=(int)$rs->fetchColumn();
   // Only exact full refunds update the order. Partial/ambiguous totals require manual review.
   if($safe&&$paidMinor>0&&$refundedMinor===$paidMinor){
    $upd=$pdo->prepare("UPDATE orders SET payment_status='refunded',status='refunded' WHERE id=? AND payment_status='paid' AND provisioning_status='not_started' AND status='processing'");
    $upd->execute([$orderId]);
    $message=$upd->rowCount()===1?'Provider confirmed full refund; order marked refunded.':'Provider confirmed full refund; order requires manual status review (provisioning/status).';
   }else{
    $message='Provider confirmed refund; partial or mixed payment history. Order status unchanged; manual review required.';
   }
   $pdo->commit();$ok=true;
  }
  elseif(in_array($state,['failed','cancelled'],true)){$pdo->prepare("UPDATE wn_r22_refund_requests SET status='failed',completed_at=NOW() WHERE id=? AND status IN ('submitted','unknown')")->execute([$id]);$message='Provider confirmed refund failed/cancelled.';}
  else $message='Provider state: '.$state.'. Pending; no local state change.';
  audit($pdo,'r22.live_refund.sync',(int)$_SESSION['uid'],['id'=>$id,'provider_state'=>$state]);
 }catch(Throwable $e){$message=$e->getMessage();}
}
$rows=$pdo->query("SELECT id,payment_id,provider_refund_id,amount_minor,currency,status FROM wn_r22_refund_requests WHERE environment='production' AND status IN ('submitted','unknown') ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
?><!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>R22 · Refund Status</title><link rel="stylesheet" href="/assets/css/r22-control.css"><style>td,th{padding:12px;color:#173456!important;border-bottom:1px solid #e3e9f2}button{padding:9px;background:#1556bf;color:white;border:0;border-radius:8px}</style><link rel="stylesheet" href="/assets/css/wn-r22-approved-sidebar.css?v=2301"></head><body>
<?php require __DIR__.'/../includes/admin-sidebar-r22.php';?><main><header><small>WEBNEXUS / R22</small><h1>Refund Status Verification</h1><p>Επαλήθευση μόνο με το αποθηκευμένο provider refund order ID.</p></header><section class="panel"><?php if($message):?><p><?=e($message)?></p><?php endif;?><p>Η λειτουργία αυτή δεν υποβάλλει νέα επιστροφή.</p><table><thead><tr><th>Request</th><th>Provider Refund ID</th><th>Status</th><th>Action</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td>#<?=(int)$r['id']?></td><td><?=e((string)($r['provider_refund_id']??'—'))?></td><td><?=e((string)$r['status'])?></td><td><?php if($r['provider_refund_id']):?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button>Verify</button></form><?php else:?>Manual investigation<?php endif;?></td></tr><?php endforeach;?></tbody></table></section><section class="panel"><a href="/admin/r22-live-refunds.php">← Live Refunds</a></section></main></body></html>
