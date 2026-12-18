<?php
declare(strict_types=1);
require dirname(__DIR__,3).'/includes/bootstrap.php';
require_once dirname(__DIR__,3).'/includes/revolut-order-mutation-guard.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Vary: Origin');
function wn52_out(int $code,array $body):never {http_response_code($code);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
$origin=(string)($_SERVER['HTTP_ORIGIN']??'');
$allowed=['https://portal.webnexus.gr','https://webnexus.gr','https://www.webnexus.gr'];
if($origin!==''&&!in_array($origin,$allowed,true))wn52_out(403,['ok'=>false,'error'=>'origin_not_allowed']);
if($origin!==''){header('Access-Control-Allow-Origin: '.$origin);header('Access-Control-Allow-Credentials: true');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST, OPTIONS');}
if($_SERVER['REQUEST_METHOD']==='OPTIONS'){http_response_code(204);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST')wn52_out(405,['ok'=>false,'error'=>'method_not_allowed']);
$uid=(int)($_SESSION['uid']??0);
if($uid<1||!empty($_SESSION['preauth_uid']))wn52_out(401,['ok'=>false,'error'=>'login_required']);
$last=(int)($_SESSION['last_activity']??0);
if(($last>0&&time()-$last>1800)||!touch_session($pdo,$uid))wn52_out(401,['ok'=>false,'error'=>'session_expired']);
$s=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='client' AND status='active' LIMIT 1");$s->execute([$uid]);
if(!$s->fetch())wn52_out(403,['ok'=>false,'error'=>'client_required']);
if(!paypal_configured($pdo)||paypal_mode($pdo)!=='sandbox')wn52_out(503,['ok'=>false,'error'=>'sandbox_required']);
$d=json_decode(file_get_contents('php://input')?:'',true);
if(!is_array($d))wn52_out(422,['ok'=>false,'error'=>'invalid_json']);
$oid=filter_var($d['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$pp=trim((string)($d['paypal_order_id']??''));
if(!$oid||!preg_match('/^[A-Z0-9]{8,40}$/i',$pp))wn52_out(422,['ok'=>false,'error'=>'invalid_payment']);
$s=$pdo->prepare("SELECT p.id,p.status,p.amount,p.currency,p.mode,o.total,o.currency AS order_currency,o.payment_status FROM payments p JOIN orders o ON o.id=p.order_id WHERE p.order_id=? AND p.user_id=? AND o.user_id=? AND p.gateway='paypal' AND p.gateway_reference=? ORDER BY p.id DESC LIMIT 1");
$s->execute([(int)$oid,$uid,$uid,$pp]);$payment=$s->fetch();
if(!$payment)wn52_out(404,['ok'=>false,'error'=>'payment_not_found']);
if($payment['status']==='paid'&&$payment['payment_status']==='paid')wn52_out(200,['ok'=>true,'status'=>'COMPLETED','already_processed'=>true,'provisioning'=>'disabled']);
if($payment['status']!=='pending'||$payment['payment_status']!=='unpaid')wn52_out(409,['ok'=>false,'error'=>'payment_not_pending']);
if($payment['mode']!=='test'||$payment['currency']!=='EUR'||$payment['order_currency']!=='EUR'||abs((float)$payment['amount']-(float)$payment['total'])>0.001)wn52_out(409,['ok'=>false,'error'=>'payment_mismatch']);
try {
 WnRevolutOrderMutationGuard::checkTestPayment($pdo,(int)$oid);
} catch (Throwable $e) {
 error_log('WN sandbox capture guard: '.get_class($e));
 if ($e instanceof RuntimeException && !($e instanceof PDOException)) wn52_out(409,['ok'=>false,'error'=>'live_order_not_sandbox_eligible']);
 wn52_out(500,['ok'=>false,'error'=>'payment_guard_unavailable']);
}
// Provider order must belong to this merchant, have matching purchase-unit reference and exact amount.
[$readOk,$order]=paypal_request($pdo,'GET','/v2/checkout/orders/'.rawurlencode($pp));
if(!$readOk||($order['id']??'')!==$pp)wn52_out(502,['ok'=>false,'error'=>'provider_order_unavailable']);
$unit=$order['purchase_units'][0]??[];
$amt=$unit['amount']??[];
if(($unit['custom_id']??'')!==(string)$oid||($amt['currency_code']??'')!=='EUR'||!isset($amt['value'])||abs((float)$amt['value']-(float)$payment['total'])>0.001)wn52_out(409,['ok'=>false,'error'=>'provider_amount_mismatch']);
if(($order['status']??'')==='COMPLETED'){
  $captured=$unit['payments']['captures'][0]??[];
} else {
  if(($order['status']??'')!=='APPROVED'){
    $providerStatus=(string)($order['status']??'UNKNOWN');
    error_log('WN sandbox payment not approved: order_id='.(int)$oid.' provider_status='.$providerStatus);
    wn52_out(409,['ok'=>false,'error'=>'payment_not_approved','provider_status'=>$providerStatus,'hint'=>'PayPal approval/3DS has not completed. Do not capture a CREATED order.']);
  }
  [$captureOk,$capture]=paypal_request($pdo,'POST','/v2/checkout/orders/'.rawurlencode($pp).'/capture',null,['PayPal-Request-Id: WN-CAPTURE-'.hash('sha256',$pp)]);
  if(!$captureOk)wn52_out(502,['ok'=>false,'error'=>'provider_capture_failed']);
  $captured=$capture['purchase_units'][0]['payments']['captures'][0]??[];
}
if(($captured['status']??'')!=='COMPLETED')wn52_out(409,['ok'=>false,'error'=>'capture_not_completed']);
$gross=$captured['amount']??[];
if(($gross['currency_code']??'')!=='EUR'||!isset($gross['value'])||abs((float)$gross['value']-(float)$payment['total'])>0.001)wn52_out(409,['ok'=>false,'error'=>'capture_amount_mismatch']);
$fee=(float)($captured['seller_receivable_breakdown']['paypal_fee']['value']??0);
try {
 $pdo->beginTransaction();
 $guardedOrder=WnRevolutOrderMutationGuard::lock($pdo,(int)$oid);
 WnRevolutOrderMutationGuard::assertTestSimulationAllowed($pdo,$guardedOrder);
 $lock=$pdo->prepare("SELECT p.status AS payment_state,o.payment_status AS order_state FROM payments p JOIN orders o ON o.id=p.order_id WHERE p.id=? AND o.id=? AND o.user_id=? FOR UPDATE");
 $lock->execute([(int)$payment['id'],(int)$oid,$uid]);$state=$lock->fetch();
 if(!$state){$pdo->rollBack();wn52_out(409,['ok'=>false,'error'=>'payment_changed']);}
 if($state['payment_state']==='paid'&&$state['order_state']==='paid'){$pdo->commit();wn52_out(200,['ok'=>true,'status'=>'COMPLETED','already_processed'=>true,'provisioning'=>'disabled']);}
 if($state['payment_state']!=='pending'||$state['order_state']!=='unpaid'){$pdo->rollBack();wn52_out(409,['ok'=>false,'error'=>'payment_changed']);}
 $pdo->prepare("UPDATE payments SET status='paid',fee_amount=?,paid_at=NOW() WHERE id=? AND status='pending'")->execute([$fee,(int)$payment['id']]);
 // Explicitly NO provisioning jobs, NO provider API calls, NO activation.
 $pdo->prepare("UPDATE orders SET status='processing',payment_status='paid',provisioning_status='not_started' WHERE id=? AND user_id=? AND payment_status='unpaid'")->execute([(int)$oid,$uid]);
 $pdo->commit();
} catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('WN R5.2 capture DB error: '.get_class($e));if($e instanceof RuntimeException && !($e instanceof PDOException))wn52_out(409,['ok'=>false,'error'=>'live_order_not_sandbox_eligible']);wn52_out(500,['ok'=>false,'error'=>'settlement_record_failed']);}
audit($pdo,'payment.paypal.sandbox_captured',$uid,['order_id'=>(int)$oid,'payment_id'=>(int)$payment['id'],'provisioning'=>'disabled']);
wn52_out(200,['ok'=>true,'status'=>'COMPLETED','provisioning'=>'disabled']);
