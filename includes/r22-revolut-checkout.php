<?php
declare(strict_types=1);
require_once __DIR__.'/r22-pilot17-activation.php';
require_once __DIR__.'/r22-production-client.php';
require_once __DIR__.'/r22-production-checkout-policy.php';
require_once __DIR__.'/revolut-r2h5-settlement-coordinator.php';
require_once __DIR__.'/r22-production-storage.php';
require_once __DIR__.'/live-order-authorization.php';
require_once __DIR__.'/pointer-manual-paid.php';
final class WnR22RevolutCheckout {
 public static function gate(PDO $pdo): bool {
  // Pilot is a separate, explicit switch. The global Production Gate stays CLOSED.
  // Never allow a pilot alongside general live payments.
  if (!WnR22ProductionClient::configured()) return false;
  if (!WnR2H54SettlementCoordinator::checkoutSettlementEnabled()) return false;
  $general = WnR22ProductionClient::enabled() && getenv('WN_R22_GENERAL_CHECKOUT_ENABLED') === 'yes' && getenv('WN_REVOLUT_SETTLEMENT_APPROVED') === 'yes' && !WnR22Pilot17Activation::requested();
  $pilot = WnR22Pilot17Activation::enabled() && !WnR22ProductionClient::enabled();
  return ($general || $pilot) && WnR22ProductionStorage::inspect($pdo)['ok'];
 }
 public static function start(PDO $pdo,int $uid,int $oid):array {
  if (!self::gate($pdo)) return ['ok'=>false,'error'=>'production_closed'];
  // Pilot is restricted to one explicitly configured order and exactly EUR 1.00.
  if (WnR22Pilot17Activation::enabled() && $oid !== WnR22Pilot17Activation::orderId()) return ['ok'=>false,'error'=>'pilot_order_only'];
  $pdo->beginTransaction();
  try {
   $s=$pdo->prepare('SELECT id,user_id,total,currency,payment_status,status,provisioning_status,order_source FROM orders WHERE id=? AND user_id=? FOR UPDATE');$s->execute([$oid,$uid]);$o=$s->fetch(PDO::FETCH_ASSOC);
   if (!$o) { $pdo->rollBack();return ['ok'=>false,'error'=>'order_not_found']; }
   if (WnR22Pilot17Activation::enabled() && $o['order_source']!=='revolut_live_pilot') { $pdo->rollBack();return ['ok'=>false,'error'=>'pilot_order_only']; }
   if ($o['order_source']==='pointer_manual') WnPointerManualPaid::assertStorage($pdo);
   $v=WnR22ProductionCheckoutPolicy::validate($o,$uid);
   if (!$v['ok'] || (WnR22Pilot17Activation::enabled() && !WnR22Pilot17Activation::allows($oid,$v['amount_minor']))) { $pdo->rollBack(); return ['ok'=>false,'error'=>'amount_invalid']; }
   if (!$v['ok'] || $o['payment_status']!=='unpaid' || $o['status']!=='pending_payment' || $o['provisioning_status']!=='not_started') { $pdo->rollBack();return ['ok'=>false,'error'=>'order_not_eligible']; }
   if (!WnLiveOrderAuthorization::matches($pdo,$o,true)) { $pdo->rollBack();return ['ok'=>false,'error'=>'live_order_not_authorized']; }
   $s=$pdo->prepare("SELECT * FROM wn_revolut_checkout_attempts WHERE order_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE");$s->execute([$oid]);$a=$s->fetch(PDO::FETCH_ASSOC);
   if ($a && ($a['status']??'')==='creating') { $pdo->rollBack(); return ['ok'=>false,'error'=>'checkout_outcome_requires_reconciliation']; }
   if ($a && ($a['status']??'')==='paid') { $pdo->rollBack(); return ['ok'=>false,'error'=>'previous_attempt_already_paid']; }
   if ($a && ($a['status']??'')==='pending') {
    // An accepted provider order must NEVER be created a second time.
    if ((int)$a['user_id']!==$uid || (int)$a['amount_minor']!==$v['amount_minor'] || $a['currency']!=='EUR') { $pdo->rollBack(); return ['ok'=>false,'error'=>'existing_attempt_mismatch']; }
    if (empty($a['provider_order_id']) || empty($a['checkout_url'])) { $pdo->rollBack(); return ['ok'=>false,'error'=>'checkout_outcome_requires_reconciliation']; }
    $pdo->commit(); return ['ok'=>true,'checkout_url'=>(string)$a['checkout_url']];
   }
   if ($a && !in_array((string)$a['status'],['failed','cancelled'],true)) { $pdo->rollBack(); return ['ok'=>false,'error'=>'previous_attempt_requires_review']; }
   $key=bin2hex(random_bytes(32));
   $s=$pdo->prepare("INSERT INTO wn_revolut_checkout_attempts(order_id,user_id,attempt_key,amount_minor,currency) VALUES(?,?,?,?,'EUR')");$s->execute([$oid,$uid,$key,$v['amount_minor']]);$id=(int)$pdo->lastInsertId();$pdo->commit();
   return self::resume($pdo,['id'=>$id,'attempt_key'=>$key,'user_id'=>$uid,'order_id'=>$oid,'amount_minor'=>$v['amount_minor'],'currency'=>'EUR','status'=>'creating']);
  } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();error_log('WN Revolut start: '.get_class($e));return ['ok'=>false,'error'=>'checkout_storage_error'];}
 }
 private static function resume(PDO $pdo,array $a):array {
  if ($a['currency'] !== 'EUR' || (WnR22Pilot17Activation::enabled() && !WnR22Pilot17Activation::allows((int)$a['order_id'],(int)$a['amount_minor']))) return ['ok'=>false,'error'=>'scope_rejected'];
  if (!self::gate($pdo)) return ['ok'=>false,'error'=>'production_closed'];
  if (($a['status']??'')==='pending') {
   if (!empty($a['checkout_url']) && !empty($a['provider_order_id'])) return ['ok'=>true,'checkout_url'=>$a['checkout_url']];
   return ['ok'=>false,'error'=>'checkout_outcome_requires_reconciliation'];
  }
  if (($a['status']??'')!=='creating') return ['ok'=>false,'error'=>'attempt_not_creating'];
  $result=WnR22ProductionClient::createCheckoutOrder((int)$a['amount_minor'],'EUR','WN-'.(int)$a['order_id'],(string)$a['attempt_key']);
  if (!$result['ok']) {
   // Never start another provider order after an ambiguous POST.
   if (!($result['uncertain']??false)) {
    $s=$pdo->prepare("UPDATE wn_revolut_checkout_attempts SET status='failed' WHERE id=? AND status='creating'"); $s->execute([(int)$a['id']]);
   }
   return ['ok'=>false,'error'=>($result['uncertain']??false)?'provider_outcome_uncertain':'provider_checkout_failed'];
  }
  try {
   $s=$pdo->prepare("UPDATE wn_revolut_checkout_attempts SET provider_order_id=?,checkout_url=?,status='pending' WHERE id=? AND attempt_key=? AND status='creating' AND (provider_order_id IS NULL OR provider_order_id=?)");
   $s->execute([$result['id'],$result['checkout_url'],(int)$a['id'],$a['attempt_key'],$result['id']]);
   if ($s->rowCount()!==1) return ['ok'=>false,'error'=>'attempt_changed'];
  } catch(Throwable $e){error_log('WN Revolut attempt persist: '.get_class($e));return ['ok'=>false,'error'=>'provider_outcome_uncertain'];}
  // The order can change while the provider request is in flight. Reacquire
  // the order and authorization locks before exposing the new checkout URL.
  return self::start($pdo,(int)$a['user_id'],(int)$a['order_id']);
 }
 public static function reconcile(PDO $pdo,string $providerId):array {
  // Single settlement entry point: checkout never writes paid state directly.
  require_once __DIR__.'/revolut-r2h5-settlement-coordinator.php';
  if (!WnR2H54SettlementCoordinator::reconciliationExecutionEnabled()) return ['ok'=>false,'error'=>'production_settlement_locked','committed'=>false];
  return WnR2H54SettlementCoordinator::settleCheckoutAttempt($pdo,$providerId);
 }
}
